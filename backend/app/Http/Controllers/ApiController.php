<?php

namespace App\Http\Controllers;

use App\Models\{Attendance, Expense, Group, Lesson, Payment, Schedule, Student, StudentSubject, Subscription, Teacher, TeacherDue, TeacherLessonDue, TeacherStudentSubject, Supervisor, SupervisorDue, User};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApiController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $user = User::whereRaw('LOWER(email) = ?', [strtolower(trim($data['email']))])->first();
        if (!$user || !Hash::check($data['password'], $user->password)) return response()->json(['message' => 'بيانات الدخول غير صحيحة'], 401);
        return response()->json(['token' => $user->createToken('management')->plainTextToken, 'user' => $user]);
    }

    public function logout(Request $request) { $request->user()->currentAccessToken()?->delete(); return ['message' => 'تم تسجيل الخروج']; }

    private function studentHasOutstandingSubscriptionBalance(int $studentId): bool
    {
        return Subscription::with(['payments', 'lessonUsages'])->where('student_id', $studentId)->get()
            ->contains(function ($subscription) {
                $paid = (float) $subscription->payments->sum('amount');
                $gross = ($subscription->billing_type ?? 'monthly') === 'per_lesson'
                    ? (float) ($subscription->lesson_price ?? $subscription->amount) * ((int) ($subscription->lesson_count ?? 0) > 0 ? intdiv($subscription->lessonUsages->count(), (int) $subscription->lesson_count) * (int) $subscription->lesson_count : $subscription->lessonUsages->count())
                    : (float) $subscription->amount;
                return ($gross - $paid) > 0.009;
            });
    }

    private function studentsWithOutstandingSubscriptionBalance(): int
    {
        $subscriptions = Subscription::with(['payments', 'lessonUsages'])->get();
        return $subscriptions->filter(function ($subscription) {
            $paid = (float) $subscription->payments->sum('amount');
            $gross = ($subscription->billing_type ?? 'monthly') === 'per_lesson'
                ? (float) ($subscription->lesson_price ?? $subscription->amount) * ((int) ($subscription->lesson_count ?? 0) > 0 ? intdiv($subscription->lessonUsages->count(), (int) $subscription->lesson_count) * (int) $subscription->lesson_count : $subscription->lessonUsages->count())
                : (float) $subscription->amount;
            return ($gross - $paid) > 0.009;
        })->pluck('student_id')->unique()->count();
    }

    public function dashboard(Request $request)
    {
        $admin = in_array($request->user()->role, ['admin', 'super_admin', 'owner'], true);
        if (!$admin) return ['academy_name' => 'Online School Academy', 'role' => $request->user()->role];
        $data = [
            'academy_name' => 'Online School Academy',
            'students' => Student::count(),
            'active_students' => Student::where('status', 'active')->count(),
            'teachers' => Teacher::where('status', 'active')->count(),
            'today_classes' => Schedule::whereDate('starts_at', now())->where(fn($q) => $q->whereNull('status')->orWhere('status', '!=', 'cancelled'))->count(),
            'students_without_month_payment' => $this->studentsWithOutstandingSubscriptionBalance(),
            'today_attendance' => Attendance::whereDate('date', today())->count(),
            'expiring_7_days' => Subscription::whereBetween('ends_on', [today(), today()->addDays(7)])->where('status', 'active')->count(),
        ];
        if ($admin) {
            $data['monthly_income'] = Payment::whereBetween('paid_on', [now()->startOfMonth(), now()->endOfMonth()])->sum('amount');
            $data['monthly_expenses'] = Expense::whereBetween('spent_on', [now()->startOfMonth(), now()->endOfMonth()])->sum('amount');
        }
        return $data;
    }

    public function subjects()
    {
        $defaults = ['العربية','اللغة الإنجليزية','مستوى إنجليزي','إنجليزي لغات','الرياضيات','الرياضيات (إنجليزي)','العلوم','العلوم (إنجليزي)','الدراسات الاجتماعية','الفرنسية','Math (English)','Science (English)','English Level','German','French','Spanish','Quran','Chemistry','Physics','Biology','History','Geography','Philosophy'];
        $stored = collect()
            ->merge(StudentSubject::query()->pluck('subject'))
            ->merge(Subscription::query()->pluck('subject'))
            ->merge(Group::query()->pluck('subject'))
            ->merge(TeacherStudentSubject::query()->pluck('subject'))
            ->filter(fn($v) => is_string($v) && trim($v) !== '')
            ->map(fn($v) => trim($v));
        return response()->json(['success' => true, 'data' => $stored->merge($defaults)->unique()->values()]);
    }

    public function index()
    {
        return Student::with(['subjects','teachers','groups.supervisor','teacherAssignments.supervisor'])->latest()->paginate(25);
    }

    private function syncStudentAssignments(Student $student, array $assignments): void
    {
        $desiredBySubject = [];

        foreach ($assignments as $assignment) {
            $subject = trim($assignment['subject']);
            $teacherId = (int) $assignment['teacher_id'];
            $desiredBySubject[$subject] = $teacherId;

            $existing = TeacherStudentSubject::where('student_id', $student->id)
                ->where('teacher_id', $teacherId)
                ->where('subject', $subject)
                ->lockForUpdate()
                ->first();

            TeacherStudentSubject::where('student_id', $student->id)
                ->where('subject', $subject)
                ->where('status', 'active')
                ->where('teacher_id', '!=', $teacherId)
                ->update(['status' => 'inactive']);

            $gross = round((float) $assignment['lesson_price'], 2);
            $percentage = (float) $assignment['academy_percentage'];
            $teacherRate = round($gross * (1 - $percentage / 100), 2);
            if ($teacherRate <= 0) {
                throw ValidationException::withMessages([
                    'assignments' => 'يجب أن يكون مستحق المدرس أكبر من صفر لكل إسناد.',
                ]);
            }
            $attributes = [
                'lesson_price' => $gross,
                'teacher_rate' => $teacherRate,
                'academy_percentage' => $percentage,
                'supervisor_id' => $assignment['supervisor_id'] ?? null,
                'status' => 'active',
            ];

            if ($existing) {
                $existing->update($attributes);
            } else {
                TeacherStudentSubject::create(array_merge($attributes, [
                    'teacher_id' => $teacherId,
                    'student_id' => $student->id,
                    'subject' => $subject,
                ]));
            }
        }

        // Keep history, but never leave an assignment active when it was removed
        // or replaced in the student's submitted assignment list.
        TeacherStudentSubject::where('student_id', $student->id)
            ->where('status', 'active')
            ->get()
            ->each(function (TeacherStudentSubject $assignment) use ($desiredBySubject) {
                if (($desiredBySubject[$assignment->subject] ?? null) !== (int) $assignment->teacher_id) {
                    $assignment->update(['status' => 'inactive']);
                }
            });
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name'=>'required','phone'=>'nullable','parent_name'=>'nullable','parent_phone'=>'nullable','email'=>'nullable|email','grade'=>'nullable','curriculum'=>'nullable','status'=>'nullable','allow_lessons_with_debt'=>'nullable|boolean','notes'=>'nullable',
            'subjects'=>'nullable|array','subjects.*'=>'required|string|max:150',
            'assignments'=>'sometimes|array',
            'assignments.*.teacher_id'=>'required|exists:teachers,id',
            'assignments.*.subject'=>'required|string|max:150|distinct',
            'assignments.*.lesson_price'=>'required|numeric|min:0.01',
            'assignments.*.academy_percentage'=>'required|numeric|min:0|max:99.99',
            'assignments.*.supervisor_id'=>'nullable|exists:supervisors,id',
        ]);

        $subjects = collect($data['subjects'] ?? [])->map(fn($v) => trim($v))->filter()->unique()->values()->all();
        $assignments = collect($data['assignments'] ?? [])->map(function ($assignment) {
            $assignment['subject'] = trim($assignment['subject']);
            return $assignment;
        })->values()->all();

        if (array_key_exists('assignments', $data)) {
            $assignedSubjects = collect($assignments)->pluck('subject')->all();
            if (count($assignedSubjects) !== count(array_unique($assignedSubjects)) || array_diff($assignedSubjects, $subjects)) {
                return response()->json([
                    'success' => false,
                    'message' => 'تأكد من عدم تكرار المادة، وأن كل إسناد يخص مادة مضافة للطالب.',
                ], 422);
            }
        }

        unset($data['subjects'], $data['assignments']);
        $student = DB::transaction(function () use ($data, $subjects, $assignments) {
            $student = Student::create($data);
            foreach ($subjects as $subject) {
                StudentSubject::create(['student_id' => $student->id, 'subject' => $subject, 'status' => 'active']);
            }
            if ($assignments) {
                $this->syncStudentAssignments($student, $assignments);
            }
            return $student;
        });

        return response()->json([
            'success' => true,
            'data' => $student->fresh()->load(['subjects','teachers','groups','teacherAssignments.supervisor','teacherAssignments.teacher']),
        ], 201);
    }

    public function show(Student $student)
    {
        return response()->json(['success'=>true,'data'=>$student->load([
            'subjects','teachers','groups','teacherAssignments.teacher','teacherAssignments.supervisor',
            'lessons.teacher','lessons.group','lessons.supervisor','subscriptions','subscriptions.payments','payments.subscription'
        ])]);
    }

    public function update(Request $request, Student $student)
    {
        $data = $request->validate([
            'name'=>'sometimes|required','phone'=>'nullable','parent_name'=>'nullable','parent_phone'=>'nullable','email'=>'nullable|email','grade'=>'nullable','curriculum'=>'nullable','status'=>'nullable','allow_lessons_with_debt'=>'nullable|boolean','notes'=>'nullable',
            'subjects'=>'sometimes|array','subjects.*'=>'required|string|max:150',
            'assignments'=>'sometimes|array',
            'assignments.*.teacher_id'=>'required|exists:teachers,id',
            'assignments.*.subject'=>'required|string|max:150|distinct',
            'assignments.*.lesson_price'=>'required|numeric|min:0.01',
            'assignments.*.academy_percentage'=>'required|numeric|min:0|max:99.99',
            'assignments.*.supervisor_id'=>'nullable|exists:supervisors,id',
        ]);

        $hasSubjects = array_key_exists('subjects', $data);
        $hasAssignments = array_key_exists('assignments', $data);
        $subjects = $hasSubjects
            ? collect($data['subjects'])->map(fn($v) => trim($v))->filter()->unique()->values()->all()
            : StudentSubject::where('student_id', $student->id)->where('status', 'active')->pluck('subject')->all();
        $assignments = collect($data['assignments'] ?? [])->map(function ($assignment) {
            $assignment['subject'] = trim($assignment['subject']);
            return $assignment;
        })->values()->all();

        if ($hasAssignments) {
            $assignedSubjects = collect($assignments)->pluck('subject')->all();
            if (count($assignedSubjects) !== count(array_unique($assignedSubjects)) || array_diff($assignedSubjects, $subjects)) {
                return response()->json([
                    'success' => false,
                    'message' => 'تأكد من عدم تكرار المادة، وأن كل إسناد يخص مادة مضافة للطالب.',
                ], 422);
            }
        }

        unset($data['subjects'], $data['assignments']);
        DB::transaction(function () use ($student, $data, $hasSubjects, $subjects, $hasAssignments, $assignments) {
            $student->update($data);
            if ($hasSubjects) {
                $existing = StudentSubject::where('student_id', $student->id)->get()->keyBy('subject');
                foreach ($subjects as $subject) {
                    if ($existing->has($subject)) {
                        $existing[$subject]->update(['status' => 'active']);
                    } else {
                        StudentSubject::create(['student_id' => $student->id, 'subject' => $subject, 'status' => 'active']);
                    }
                }
                // Never physically delete a subject: retain its plan/history and archive it.
                StudentSubject::where('student_id', $student->id)
                    ->whereNotIn('subject', $subjects)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);
            }
            if ($hasAssignments) {
                $this->syncStudentAssignments($student, $assignments);
            } elseif ($hasSubjects) {
                TeacherStudentSubject::where('student_id', $student->id)
                    ->whereNotIn('subject', $subjects)
                    ->where('status', 'active')
                    ->update(['status' => 'inactive']);
            }
        });

        return response()->json([
            'success'=>true,
            'data'=>$student->fresh()->load(['subjects','teachers','groups','teacherAssignments.supervisor','teacherAssignments.teacher']),
        ]);
    }

    public function destroy(Student $student)
    {
        DB::transaction(function () use ($student) {
            $student->update(['status' => 'inactive']);
            // End active teacher links, but retain every assignment row as history.
            TeacherStudentSubject::where('student_id', $student->id)
                ->where('status', 'active')
                ->update(['status' => 'inactive']);
        });
        return response()->json(['success'=>true,'message'=>'تمت أرشفة الطالب وإنهاء روابطه النشطة مع الاحتفاظ بكل السجلات والحصص والمدفوعات والمستحقات.','data'=>$student->fresh()]);
    }

    public function assignStudentTeacher(Request $request, Student $student)
    {
        $data = $request->validate([
            'teacher_id'=>'required|exists:teachers,id',
            'subject'=>'required|string|max:150',
            'teacher_rate'=>'required|numeric|min:0.01',
            'supervisor_id'=>'nullable|exists:supervisors,id',
            'status'=>['nullable', Rule::in(['active','inactive'])],
        ]);
        if (!StudentSubject::where('student_id',$student->id)->where('subject',$data['subject'])->where('status','active')->exists()) {
            return response()->json(['success'=>false,'message'=>'المادة غير مضافة إلى مواد الطالب.'],422);
        }
        $assignment = TeacherStudentSubject::updateOrCreate(
            ['teacher_id'=>$data['teacher_id'],'student_id'=>$student->id,'subject'=>$data['subject']],
            ['teacher_rate'=>$data['teacher_rate'],'supervisor_id'=>$data['supervisor_id'] ?? null,'status'=>$data['status'] ?? 'active']
        );
        return response()->json(['success'=>true,'data'=>$assignment->load(['teacher','student','supervisor'])],201);
    }

    public function removeStudentTeacher(Student $student, TeacherStudentSubject $assignment)
    {
        abort_unless($assignment->student_id === $student->id, 404);
        $assignment->update(['status' => 'inactive']);
        return response()->json(['success'=>true,'message'=>'تم إنهاء الإسناد مع الاحتفاظ بسجله.']);
    }

    public function teachers() { return Teacher::withCount(['schedules','students'])->latest()->paginate(25); }

    public function storeTeacher(Request $request)
    {
        return Teacher::create($request->validate(['name'=>'required','phone'=>'nullable','email'=>'nullable|email','specialization'=>'nullable','hourly_rate'=>'nullable|numeric|min:0','status'=>'nullable']));
    }

    public function teacherDetails(Teacher $teacher)
    {
        $teacher->load(['lessons.student','lessons.group.students','lessons.supervisor','lessonDues.lesson','assignments.student','assignments.supervisor','groups.students','groups.supervisor']);
        $dues = $teacher->lessonDues;
        $privateLessons = $teacher->lessons->where('type','private')->values();
        $groupLessons = $teacher->lessons->where('type','group')->values();
        return response()->json(['success'=>true,'data'=>[
            'teacher'=>$teacher,
            'students'=>$teacher->students()->distinct()->get(),
            'groups'=>$teacher->groups,
            'assignments'=>$teacher->assignments,
            'private_lessons'=>$privateLessons,
            'group_lessons'=>$groupLessons,
            'lessons'=>$teacher->lessons,
            'due'=>$dues->sum('amount'),'paid'=>$dues->sum('paid_amount'),'remaining'=>max(0,$dues->sum('amount')-$dues->sum('paid_amount')),
        ]]);
    }

    public function supervisors() { return Supervisor::withCount(['lessons'])->latest()->paginate(50); }

    public function supervisorDetails(Supervisor $supervisor)
    {
        $lessons = $supervisor->lessons()->with(['teacher','student','group'])->orderByDesc('starts_at')->get();
        $dues = $supervisor->dues;
        $bonuses = DB::table('bonuses')->where('recipient_type','supervisor')->where('recipient_id',$supervisor->id)->orderByDesc('bonus_date')->get();
        return response()->json(['success'=>true,'data'=>[
            'supervisor'=>$supervisor,
            'private_lessons'=>$lessons->where('type','private')->values(),
            'group_lessons'=>$lessons->where('type','group')->values(),
            'lessons'=>$lessons,
            'lessons_count'=>$lessons->count(),
            'due'=>$dues->sum('amount'),'paid'=>$dues->sum('paid_amount'),'remaining'=>max(0,$dues->sum('amount')-$dues->sum('paid_amount')),
            'bonuses'=>$bonuses,'bonus_total'=>$bonuses->sum('amount'),
        ]]);
    }

    public function storeSupervisor(Request $request) { return Supervisor::create($request->validate(['name'=>'required','phone'=>'nullable','email'=>'nullable|email','status'=>'nullable','user_id'=>'nullable|exists:users,id'])); }

    public function updateSupervisor(Request $request, Supervisor $supervisor)
    {
        $supervisor->update($request->validate(['name'=>'sometimes|required','phone'=>'nullable','email'=>'nullable|email','status'=>'nullable','user_id'=>'nullable|exists:users,id']));
        return response()->json(['success'=>true,'data'=>$supervisor->fresh()]);
    }

    public function destroySupervisor(Supervisor $supervisor) { $supervisor->delete(); return response()->json(['success'=>true]); }

    public function groups()
    {
        return response()->json(['success'=>true,'data'=>Group::withCount('students')->with(['students:id,name','teacher:id,name','supervisor:id,name'])->latest()->get()]);
    }

    public function storeGroup(Request $request)
    {
        $data = $request->validate([
            'name'=>'required|string|max:255','grade'=>'nullable|string|max:100','subject'=>'required|string|max:100','teacher_id'=>'required|exists:teachers,id','supervisor_id'=>'nullable|exists:supervisors,id','teacher_rate'=>'required|numeric|min:0.01','status'=>'nullable|string|max:50','notes'=>'nullable|string',
            'student_ids'=>'nullable|array','student_ids.*'=>'integer|exists:students,id'
        ]);
        $studentIds = $data['student_ids'] ?? [];
        unset($data['student_ids']);
        $invalid = StudentSubject::whereIn('student_id', $studentIds)->where('subject', $data['subject'])->where('status', 'active')->pluck('student_id')->unique();
        $missing = array_values(array_diff($studentIds, $invalid->all()));
        if ($missing) return response()->json(['success'=>false,'message'=>'كل طالب في المجموعة يجب أن يكون مشتركًا في مادة المجموعة.','student_ids'=>$missing],422);
        $group = DB::transaction(function () use ($data, $studentIds) { $group=Group::create($data); if($studentIds)$group->students()->sync($studentIds); return $group; });
        return response()->json(['success'=>true,'data'=>$group->load(['students:id,name','teacher:id,name','supervisor:id,name'])],201);
    }

    public function updateGroup(Request $request, Group $group)
    {
        $data = $request->validate([
            'name'=>'sometimes|required|string|max:255','grade'=>'nullable|string|max:100','subject'=>'required|string|max:100','teacher_id'=>'required|exists:teachers,id','supervisor_id'=>'nullable|exists:supervisors,id','teacher_rate'=>'required|numeric|min:0.01','status'=>'nullable|string|max:50','notes'=>'nullable|string','student_ids'=>'nullable|array','student_ids.*'=>'integer|exists:students,id'
        ]);
        $studentIds=$data['student_ids'] ?? null;
        if ($studentIds !== null) {
            $invalid = StudentSubject::whereIn('student_id', $studentIds)->where('subject', $data['subject'])->pluck('student_id')->unique();
            $missing = array_values(array_diff($studentIds, $invalid->all()));
            if ($missing) return response()->json(['success'=>false,'message'=>'كل طالب في المجموعة يجب أن يكون مشتركًا في مادة المجموعة.','student_ids'=>$missing],422);
        }
        DB::transaction(function () use ($group,$data,$studentIds) { unset($data['student_ids']); $group->update($data); if($studentIds!==null)$group->students()->sync($studentIds); });
        return response()->json(['success'=>true,'data'=>$group->fresh()->load(['students:id,name','teacher:id,name','supervisor:id,name'])]);
    }

    public function destroyGroup(Group $group) { $group->delete(); return response()->json(['success'=>true,'message'=>'تم حذف المجموعة']); }
    public function addStudentToGroup(Request $request, Group $group) {
        $data=$request->validate(['student_id'=>'required|integer|exists:students,id']);
        if (!StudentSubject::where('student_id',$data['student_id'])->where('subject',$group->subject)->where('status','active')->exists())
            return response()->json(['success'=>false,'message'=>'الطالب غير مشترك في مادة المجموعة.'],422);
        $group->students()->syncWithoutDetaching([$data['student_id']]);
        return response()->json(['success'=>true,'data'=>$group->fresh()->load('students:id,name')]);
    }
    public function removeStudentFromGroup(Group $group, Student $student) { $group->students()->detach($student->id); return response()->json(['success'=>true,'data'=>$group->fresh()->load('students:id,name')]); }

    public function schedules(Request $request)
    {
        $query=Schedule::with(['teacher','student'])->orderBy('starts_at');
        if($request->filled('from'))$query->whereDate('starts_at','>=',$request->date('from'));
        if($request->filled('to'))$query->whereDate('starts_at','<=',$request->date('to'));
        return $query->paginate(50);
    }

    public function storeSchedule(Request $request)
    {
        $data=$request->validate(['teacher_id'=>'required|exists:teachers,id','student_id'=>'nullable|exists:students,id','group_name'=>'nullable','subject'=>'required','starts_at'=>'required|date','ends_at'=>'required|date|after:starts_at','zoom_url'=>'nullable|url']);
        $conflict=Schedule::where('teacher_id',$data['teacher_id'])->where(fn($q)=>$q->whereNull('status')->orWhere('status','!=','cancelled'))->where('starts_at','<',$data['ends_at'])->where('ends_at','>',$data['starts_at'])->exists();
        abort_if($conflict,422,'يوجد تعارض في جدول المدرس.');
        return Schedule::create($data);
    }

    public function attendance(Request $request)
    {
        $query=Attendance::with(['student','teacher','schedule','lesson.group'])->latest('date');
        if($request->filled('from'))$query->whereDate('date','>=',$request->date('from'));
        if($request->filled('to'))$query->whereDate('date','<=',$request->date('to'));
        return $query->paginate(100);
    }

    public function storeAttendance(Request $request)
    {
        $data=$request->validate(['student_id'=>'required|exists:students,id','teacher_id'=>'nullable|exists:teachers,id','schedule_id'=>'nullable|exists:schedules,id','lesson_id'=>'nullable|exists:lessons,id','date'=>'required|date','status'=>['required',Rule::in(['present','absent','late','excused'])],'notes'=>'nullable']);
        if(in_array($data['status'],['present','late'],true)){$student=Student::findOrFail($data['student_id']);$alreadyCompleted=!empty($data['lesson_id'])&&Lesson::whereKey($data['lesson_id'])->value('status')==='completed';if(!$alreadyCompleted&&!$student->allow_lessons_with_debt&&$this->studentHasOutstandingSubscriptionBalance((int)$student->id))return response()->json(['success'=>false,'message'=>'لا يمكن تسجيل حضور لحصة جديدة مع وجود مديونية وفق سياسة الطالب.'],422);}
        if(!empty($data['lesson_id'])){$lesson=Lesson::with('group.students')->findOrFail($data['lesson_id']);if($lesson->type==='private'&&(int)$lesson->student_id!==(int)$data['student_id'])return response()->json(['message'=>'الطالب لا يخص هذه الحصة الخاصة.'],422);if($lesson->type==='group'&&(!$lesson->group||!$lesson->group->students->contains('id',(int)$data['student_id'])))return response()->json(['message'=>'الطالب ليس ضمن طلاب مجموعة هذه الحصة.'],422);if(!empty($data['teacher_id'])&&(int)$data['teacher_id']!==(int)$lesson->teacher_id)return response()->json(['message'=>'المدرس لا يطابق مدرس الحصة.'],422);$data['teacher_id']=$lesson->teacher_id;$lessonDate=$lesson->starts_at?->toDateString();if($lessonDate)$data['date']=$lessonDate;}
        $data['marked_at']=now(); return Attendance::updateOrCreate(['student_id'=>$data['student_id'],'date'=>$data['date'],'schedule_id'=>$data['schedule_id']??null,'lesson_id'=>$data['lesson_id']??null],$data);
    }

    public function subscriptions(Request $request)
    {
        $query=Subscription::with(['student','group.teacher','group.students','payments','lessonUsages'])->withCount('lessonUsages')->latest();
        if($request->filled('from'))$query->whereDate('starts_on','>=',$request->date('from'));
        if($request->filled('to'))$query->whereDate('starts_on','<=',$request->date('to'));
        if($request->boolean('debtors_only')) {
            $query->whereRaw("((CASE WHEN subscriptions.billing_type = 'per_lesson' THEN COALESCE(subscriptions.lesson_price, subscriptions.amount) * (CASE WHEN COALESCE(subscriptions.lesson_count, 0) > 0 THEN FLOOR((SELECT COUNT(*) FROM subscription_lesson_usages slu WHERE slu.subscription_id = subscriptions.id) / subscriptions.lesson_count) * subscriptions.lesson_count ELSE (SELECT COUNT(*) FROM subscription_lesson_usages slu WHERE slu.subscription_id = subscriptions.id) END) ELSE subscriptions.amount END) - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.subscription_id = subscriptions.id), 0)) > 0.009");
            return $query->get();
        }
        return $query->paginate(min(100, max(1, $request->integer('per_page', 50))));
    }

    public function storeSubscription(Request $request)
    {
        $data = $request->validate([
            'student_id'=>'required|exists:students,id',
            'group_id'=>'nullable|exists:groups,id',
            'subject'=>'required|string|max:150',
            'amount'=>'required|numeric|min:0',
            'starts_on'=>'required|date',
            'ends_on'=>'required|date|after_or_equal:starts_on',
            'status'=>'nullable|in:active,inactive,expired',
            'service_type'=>'nullable|in:private,group',
            'billing_type'=>'nullable|in:per_lesson,monthly',
            'lesson_price'=>'nullable|numeric|min:0',
            'lesson_count'=>'nullable|integer|min:1|max:100',
        ]);
        $serviceType = $data['service_type'] ?? 'group';
        if ($serviceType === 'private') {
            $data['group_id'] = null;
            $data['billing_type'] = $data['billing_type'] ?? 'per_lesson';
            $data['lesson_price'] = $data['lesson_price'] ?? $data['amount'];
            if (($data['billing_type'] ?? 'per_lesson') !== 'monthly') { $data['billing_type'] = 'per_lesson'; $data['amount'] = $data['lesson_price']; } else { $data['lesson_count'] = $data['lesson_count'] ?? 8; }
        } else {
            $data['service_type'] = 'group'; $data['billing_type'] = 'monthly';
            if (empty($data['group_id'])) return response()->json(['message'=>'اختر المجموعة المرتبط بها الطالب.'],422);
            $group=Group::with('students')->findOrFail($data['group_id']);
            if ((string)$group->subject !== (string)$data['subject']) return response()->json(['message'=>'مادة الاشتراك يجب أن تطابق مادة المجموعة.'],422);
            if (!$group->students->contains('id',(int)$data['student_id'])) return response()->json(['message'=>'أضف الطالب إلى المجموعة أولًا.'],422);
            $data['lesson_price'] = null; $data['lesson_count'] = $data['lesson_count'] ?? 8;
        }
        return DB::transaction(fn()=>response()->json([
            'success'=>true,
            'data'=>Subscription::create($data)->load(['student','group.teacher','group.students','payments'])
        ],201));
    }

    public function payments(Request $request)
    {
        $query=Payment::with(['student','subscription'])->latest('paid_on');
        if($request->filled('from'))$query->whereDate('paid_on','>=',$request->date('from'));
        if($request->filled('to'))$query->whereDate('paid_on','<=',$request->date('to'));
        if($request->filled('supervisor_id')) { $sid=$request->integer('supervisor_id'); $query->whereHas('student', function($student) use ($sid) { $student->whereHas('teacherAssignments', fn($a)=>$a->where('supervisor_id',$sid)->where('status','active'))->orWhereHas('groups', fn($g)=>$g->where('supervisor_id',$sid)); }); }
        return $query->paginate(50);
    }

    public function storePayment(Request $request)
    {
        $data=$request->validate(['student_id'=>'required|exists:students,id','subscription_id'=>'nullable|exists:subscriptions,id','amount'=>'required|numeric|min:0.01','paid_on'=>'required|date','method'=>'nullable','collector'=>'nullable|string|max:255','reference'=>'nullable','notes'=>'nullable']);
        if(!empty($data['subscription_id']) && !Subscription::where('id',$data['subscription_id'])->where('student_id',$data['student_id'])->exists()) return response()->json(['message'=>'الاشتراك المحدد لا يخص هذا الطالب.'],422);
        return DB::transaction(fn()=>Payment::create($data));
    }

    public function expenses(Request $request)
    {
        $query=Expense::latest('spent_on');
        if($request->filled('from'))$query->whereDate('spent_on','>=',$request->date('from'));
        if($request->filled('to'))$query->whereDate('spent_on','<=',$request->date('to'));
        return $query->paginate(50);
    }
    public function storeExpense(Request $request) { $data=$request->validate(['category'=>'required','amount'=>'required|numeric|min:0.01','spent_on'=>'required|date','description'=>'nullable']); $data['created_by']=$request->user()->id; return Expense::create($data); }
    public function teacherDues(Request $request) { return TeacherDue::with('teacher')->latest()->paginate(50); }

    public function financialReport(Request $request)
    {
        if($request->filled('month')){ $month=$request->string('month'); $from=now()->setDate((int)substr($month,0,4),(int)substr($month,5,2),1)->startOfDay(); $to=$from->copy()->endOfMonth()->endOfDay(); }
        else { $from=$request->date('from')?->startOfDay()??now()->startOfYear()->startOfDay(); $to=$request->date('to')?->endOfDay()??now()->endOfMonth()->endOfDay(); }
        $income=Payment::whereBetween('paid_on',[$from,$to])->sum('amount');
        $expenses=Expense::whereBetween('spent_on',[$from->toDateString(),$to->toDateString()])->sum('amount');
        $teacherDue=TeacherLessonDue::whereHas('lesson',fn($q)=>$q->where('status','completed')->whereBetween('starts_at',[$from,$to]))->sum('amount');
        $teacherPaid=TeacherLessonDue::whereHas('lesson',fn($q)=>$q->where('status','completed')->whereBetween('starts_at',[$from,$to]))->sum('paid_amount');
        $supervisorDue=SupervisorDue::whereHas('lesson',fn($q)=>$q->where('status','completed')->whereBetween('starts_at',[$from,$to]))->sum('amount');
        $supervisorPaid=SupervisorDue::whereHas('lesson',fn($q)=>$q->where('status','completed')->whereBetween('starts_at',[$from,$to]))->sum('paid_amount');
        return ['from'=>$from->toDateString(),'to'=>$to->toDateString(),'month'=>$from->format('Y-m'),'income'=>$income,'expenses'=>$expenses,'teacher_dues'=>$teacherDue,'teacher_paid'=>$teacherPaid,'supervisor_dues'=>$supervisorDue,'supervisor_paid'=>$supervisorPaid,'net_operation'=>$income-$expenses];
    }
}
