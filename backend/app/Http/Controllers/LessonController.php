<?php
namespace App\Http\Controllers;

use App\Models\{Attendance,Group,Lesson,LessonSetting,Student,StudentSubject,Subscription,SubscriptionLessonUsage,SupervisorDue,TeacherLessonDue,TeacherStudentSubject};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Services\SubscriptionUsageRecorder;

class LessonController extends Controller
{
    private function relations(array $d): void
    {
        if ($d['type'] === 'private') {
            if (empty($d['student_id'])) throw ValidationException::withMessages(['student_id' => 'الطالب مطلوب للحصة الخاصة.']);
            $assignment = TeacherStudentSubject::where(['teacher_id'=>$d['teacher_id'],'student_id'=>$d['student_id'],'subject'=>$d['subject'],'status'=>'active'])->first();
            // A free trial may be delivered by a teacher before a permanent student assignment exists.
            if (empty($d['is_trial']) && !$assignment) throw ValidationException::withMessages(['relation'=>'اربط الطالب بالمدرس والمادة وحدد سعر المدرس أولًا من صفحة المدرسين.']);
        } else {
            if (empty($d['group_id'])) throw ValidationException::withMessages(['group_id'=>'المجموعة مطلوبة لحصة الجروب.']);
            $g = Group::withCount('students')->find($d['group_id']);
            if (!$g) throw ValidationException::withMessages(['group_id'=>'المجموعة غير موجودة.']);
            if ((int)$g->teacher_id !== (int)$d['teacher_id']) throw ValidationException::withMessages(['teacher_id'=>'مدرس الحصة يجب أن يكون مدرس المجموعة.']);
            if ((string)$g->subject !== (string)$d['subject']) throw ValidationException::withMessages(['subject'=>'مادة الحصة يجب أن تطابق مادة المجموعة.']);
            if (!$g->students_count) throw ValidationException::withMessages(['group_id'=>'أضف طلابًا إلى المجموعة قبل إنشاء الحصة.']);
        }
    }

    public function index(Request $r)
    {
        $q=Lesson::with(['teacher','supervisor','group.teacher','group.supervisor','group.students','student','teacherDueRecord','supervisorDueRecord']);
        foreach(['teacher_id','supervisor_id','group_id','student_id','type','status'] as $f) if($r->filled($f)) $q->where($f,$r->{$f});
        if($r->filled('date')) $q->whereDate('starts_at',$r->date('date'));
        return response()->json(['success'=>true,'data'=>$q->orderBy('starts_at')->get()]);
    }

    public function store(Request $r)
    {
        $d=$r->validate(['type'=>['required',Rule::in(['group','private'])],'teacher_id'=>'required|integer|exists:teachers,id','supervisor_id'=>'nullable|integer|exists:supervisors,id','group_id'=>'nullable|integer|exists:groups,id','student_id'=>'nullable|integer|exists:students,id','subject'=>'required|string|max:255','starts_at'=>'required|date','ends_at'=>'required|date|after:starts_at','zoom_url'=>'nullable|string','status'=>['nullable',Rule::in(['scheduled','cancelled'])],'teacher_rate'=>'nullable|numeric|min:0','supervisor_rate'=>'nullable|numeric|min:0','is_trial'=>'sometimes|boolean','notes'=>'nullable|string']);
        $d['is_trial']=(bool)($d['is_trial']??false);
        if($d['is_trial'] && $d['type']!=='private') return response()->json(['success'=>false,'message'=>'الحصة التجريبية المجانية متاحة للحصص الخاصة فقط.'],422);
        $this->relations($d);
        if(!$d['is_trial'] && $d['type']==='private' && !Student::whereKey($d['student_id'])->value('allow_lessons_with_debt') && $this->studentOutstandingBalance((int)$d['student_id']) > 0.009) return response()->json(['success'=>false,'message'=>'تم إيقاف الحصص الجديدة لهذا الطالب بسبب وجود مديونية؛ سجّل السداد أو غيّر سياسة الطالب أولًا.'],422);
        if($d['type']==='group') $d['student_id']=null; else $d['group_id']=null;
        $assignment=$d['type']==='private'?TeacherStudentSubject::where(['teacher_id'=>$d['teacher_id'],'student_id'=>$d['student_id'],'subject'=>$d['subject'],'status'=>'active'])->first():null;
        $g=$d['type']==='group'?Group::find($d['group_id']):null;
        if($d['is_trial']) { $d['teacher_rate']=0; $d['supervisor_rate']=0; }
        elseif(!array_key_exists('teacher_rate',$d)||$d['teacher_rate']===null) $d['teacher_rate']=$assignment?->teacher_rate??$g?->teacher_rate;
        if(!array_key_exists('supervisor_rate',$d)||$d['supervisor_rate']===null) $d['supervisor_rate']=LessonSetting::where('lesson_type',$d['type'])->where('active',true)->value('supervisor_rate')??0;
        $d['status']=$d['status']??'scheduled'; $d['teacher_rate']=$d['teacher_rate']??0; $d['supervisor_rate']=$d['supervisor_rate']??0; if(!$d['is_trial'] && (float)$d['teacher_rate']<=0) return response()->json(['success'=>false,'message'=>'لا يمكن حفظ حصة غير تجريبية دون تحديد مستحق موجب للمدرس. راجع سعر المدرس في الربط أو المجموعة.'],422); $d['teacher_due']=$d['teacher_rate']; $d['supervisor_due']=$d['supervisor_rate'];
        $lesson=DB::transaction(function()use($d){
            // A scheduled lesson is not earned yet. Create financial dues only when completion is confirmed.
            $l=Lesson::create($d);
            if($l->status==='completed' && !$l->is_trial) {
                $month=$l->starts_at?->format('Y-m');
                if($l->type==='private' && $l->student_id)$this->countPlanLesson((int)$l->student_id,(string)$l->subject,false,$month);
                if($l->type==='group'){$ids=Attendance::where('lesson_id',$l->id)->whereIn('status',['present','late'])->pluck('student_id');foreach($ids as $studentId)$this->countPlanLesson((int)$studentId,(string)$l->subject,true,$month);}
                $this->recordSubscriptionUsage($l);
                $this->ensureCompletedLessonDues($l);
            }
            return $l;
        });
        return response()->json(['success'=>true,'data'=>$lesson->fresh()->load(['teacher','supervisor','group.teacher','group.students','student','teacherDueRecord','supervisorDueRecord'])],201);
    }

    public function show(Lesson $lesson){return response()->json(['success'=>true,'data'=>$lesson->load(['teacher','supervisor','group.teacher','group.students','student','teacherDueRecord','supervisorDueRecord'])]);}

    public function update(Request $r,Lesson $lesson)
    {
        $d=$r->validate(['type'=>['sometimes',Rule::in(['group','private'])],'teacher_id'=>'sometimes|integer|exists:teachers,id','supervisor_id'=>'nullable|integer|exists:supervisors,id','group_id'=>'nullable|integer|exists:groups,id','student_id'=>'nullable|integer|exists:students,id','subject'=>'sometimes|string|max:255','starts_at'=>'sometimes|date','ends_at'=>'sometimes|date','zoom_url'=>'nullable|string','status'=>['sometimes',Rule::in(['scheduled','cancelled'])],'teacher_rate'=>'sometimes|numeric|min:0','supervisor_rate'=>'sometimes|numeric|min:0','notes'=>'nullable|string']);
        if($lesson->is_trial) { $d['teacher_rate']=0; $d['supervisor_rate']=0; $d['teacher_due']=0; $d['supervisor_due']=0; }
        $td=TeacherLessonDue::where('lesson_id',$lesson->id)->first(); $sd=SupervisorDue::where('lesson_id',$lesson->id)->first();
        $financiallyPaid=(($td&&(float)$td->paid_amount>0)||($sd&&(float)$sd->paid_amount>0));
        $financialFields=['type','teacher_id','supervisor_id','group_id','student_id','subject','teacher_rate','supervisor_rate'];
        if($financiallyPaid) foreach($financialFields as $f) if(array_key_exists($f,$d) && (string)$d[$f] !== (string)$lesson->{$f}) return response()->json(['success'=>false,'message'=>'لا يمكن تغيير بيانات الحصة المالية بعد صرف المستحق.'],422);
        if(isset($d['status']) && $d['status']==='completed' && $lesson->status!=='completed') return response()->json(['success'=>false,'message'=>'تأكيد إتمام الحصة يجب أن يتم من زر «تأكيد إتمام الحصة» المخصص؛ لن يتم احتساب الحصة من شاشة التعديل.'],422);
        if($lesson->status==='completed' && isset($d['status']) && $d['status']!=='completed') return response()->json(['success'=>false,'message'=>'لا يمكن إعادة فتح حصة مكتملة.'],422);
        if($lesson->status==='completed') {
            $completedAccountingFields=['type','teacher_id','supervisor_id','group_id','student_id','subject','teacher_rate','supervisor_rate'];
            foreach($completedAccountingFields as $f) {
                if(array_key_exists($f,$d) && (string)($d[$f] ?? '') !== (string)($lesson->{$f} ?? '')) return response()->json(['success'=>false,'message'=>'لا يمكن تعديل بيانات الحصة المرتبطة بالاشتراك أو المستحقات بعد اكتمالها. أنشئ إجراء تصحيح منفصلًا للحفاظ على السجلات المالية.'],422);
            }
            if(array_key_exists('starts_at',$d) && strtotime((string)$d['starts_at']) !== strtotime((string)$lesson->starts_at)) return response()->json(['success'=>false,'message'=>'لا يمكن تغيير تاريخ بداية حصة مكتملة لأنه يؤثر على عداد الحصص والاشتراك.'],422);
        }
        $e=array_merge(['type'=>$lesson->type,'teacher_id'=>$lesson->teacher_id,'group_id'=>$lesson->group_id,'student_id'=>$lesson->student_id,'subject'=>$lesson->subject,'is_trial'=>(bool)$lesson->is_trial],$d); if($e['type']==='group')$e['student_id']=null;else$e['group_id']=null; $this->relations($e);
        if(strtotime($d['ends_at']??$lesson->ends_at)<=strtotime($d['starts_at']??$lesson->starts_at)) return response()->json(['success'=>false,'message'=>'نهاية الحصة يجب أن تكون بعد البداية.'],422);
        if($e['type']==='group')$d['student_id']=null;else$d['group_id']=null;
        if(isset($d['teacher_rate']))$d['teacher_due']=$d['teacher_rate']; if(isset($d['supervisor_rate']))$d['supervisor_due']=$d['supervisor_rate']; $effectiveTeacherRate=(float)($d['teacher_rate']??$lesson->teacher_rate??0); if(!$lesson->is_trial && $effectiveTeacherRate<=0) return response()->json(['success'=>false,'message'=>'لا يمكن حفظ حصة غير تجريبية دون مستحق موجب للمدرس. راجع سعر المدرس في الربط أو المجموعة.'],422);
        DB::transaction(function()use($lesson,$d,$e){
            // Serialize concurrent edits/completion requests against the persisted lesson state.
            $lesson=Lesson::whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            $transitionedToCompleted=$lesson->status!=='completed' && (($d['status']??$lesson->status)==='completed');
            $td=TeacherLessonDue::where('lesson_id',$lesson->id)->lockForUpdate()->first();
            $sd=SupervisorDue::where('lesson_id',$lesson->id)->lockForUpdate()->first();

            // Re-check protected fields against the locked, current database state.
            // The earlier request-level checks alone can become stale during a race.
            $financialFields=['type','teacher_id','supervisor_id','group_id','student_id','subject','teacher_rate','supervisor_rate'];
            $financiallyPaid=(($td&&(float)$td->paid_amount>0)||($sd&&(float)$sd->paid_amount>0));
            if($financiallyPaid) foreach($financialFields as $f) {
                if(array_key_exists($f,$d) && (string)($d[$f] ?? '') !== (string)($lesson->{$f} ?? '')) {
                    throw ValidationException::withMessages(['lesson'=>'لا يمكن تغيير بيانات الحصة المالية بعد صرف المستحق.']);
                }
            }
            if($lesson->status==='completed') {
                if(isset($d['status']) && $d['status']!=='completed') {
                    throw ValidationException::withMessages(['lesson'=>'لا يمكن إعادة فتح حصة مكتملة.']);
                }
                foreach($financialFields as $f) {
                    if(array_key_exists($f,$d) && (string)($d[$f] ?? '') !== (string)($lesson->{$f} ?? '')) {
                        throw ValidationException::withMessages(['lesson'=>'لا يمكن تعديل بيانات الحصة المرتبطة بالاشتراك أو المستحقات بعد اكتمالها. أنشئ إجراء تصحيح منفصلًا للحفاظ على السجلات المالية.']);
                    }
                }
                if(array_key_exists('starts_at',$d) && strtotime((string)$d['starts_at']) !== strtotime((string)$lesson->starts_at)) {
                    throw ValidationException::withMessages(['lesson'=>'لا يمكن تغيير تاريخ بداية حصة مكتملة لأنه يؤثر على عداد الحصص والاشتراك.']);
                }
            }
            $lesson->update($d);
            if($td){$td->teacher_id=$lesson->teacher_id;if((float)$td->paid_amount===0&&array_key_exists('teacher_rate',$d))$td->amount=$lesson->teacher_due;$td->status=(float)$td->paid_amount>=(float)$td->amount?'paid':'unpaid';$td->save();}
            if($lesson->supervisor_id){if(!$sd && $lesson->status==='completed')SupervisorDue::firstOrCreate(['lesson_id'=>$lesson->id],['supervisor_id'=>$lesson->supervisor_id,'amount'=>$lesson->supervisor_due,'paid_amount'=>0,'status'=>'unpaid']);elseif($sd && (float)$sd->paid_amount===0){$sd->supervisor_id=$lesson->supervisor_id;if(array_key_exists('supervisor_rate',$d))$sd->amount=$lesson->supervisor_due;$sd->save();}}elseif($sd && (float)$sd->paid_amount===0){$sd->delete();}
            $lesson->refresh();
            if($transitionedToCompleted && $lesson->status==='completed' && !$lesson->is_trial) {
                $month=$lesson->starts_at?->format('Y-m');
                if($lesson->type==='private' && $lesson->student_id) $this->countPlanLesson((int)$lesson->student_id,(string)$lesson->subject,false,$month);
                if($lesson->type==='group') {
                    $ids=Attendance::where('lesson_id',$lesson->id)->whereIn('status',['present','late'])->pluck('student_id');
                    foreach($ids as $studentId) $this->countPlanLesson((int)$studentId,(string)$lesson->subject,true,$month);
                }
                $this->recordSubscriptionUsage($lesson);
            }
            if($lesson->status==='completed' && !$lesson->is_trial)$this->ensureCompletedLessonDues($lesson);
        });
        return response()->json(['success'=>true,'data'=>$lesson->fresh()->load(['teacher','supervisor','group.teacher','group.students','student','teacherDueRecord','supervisorDueRecord'])]);
    }

    public function destroy(Lesson $lesson)
    {
        if(SubscriptionLessonUsage::where('lesson_id',$lesson->id)->exists())return response()->json(['success'=>false,'message'=>'لا يمكن حذف حصة تم احتسابها ضمن رصيد اشتراك؛ ألغِ الحصة أو صحح سجل الاشتراك أولًا.'],422);
        $paid=TeacherLessonDue::where('lesson_id',$lesson->id)->where('paid_amount','>',0)->exists()||SupervisorDue::where('lesson_id',$lesson->id)->where('paid_amount','>',0)->exists();
        if($paid)return response()->json(['success'=>false,'message'=>'لا يمكن حذف حصة تم صرف مستحقاتها.'],422);
        DB::transaction(function()use($lesson){TeacherLessonDue::where('lesson_id',$lesson->id)->delete();SupervisorDue::where('lesson_id',$lesson->id)->delete();$lesson->delete();});
        return ['success'=>true];
    }

    private function studentOutstandingBalance(int $studentId): float
    {
        return Subscription::with(['payments', 'lessonUsages'])->where('student_id', $studentId)->get()
            ->sum(function ($subscription) {
                $paid = (float) $subscription->payments->sum('amount');
                $gross = ($subscription->billing_type ?? 'monthly') === 'per_lesson'
                    ? (float) ($subscription->lesson_price ?? $subscription->amount) * ((int) ($subscription->lesson_count ?? 0) > 0 ? intdiv($subscription->lessonUsages->count(), (int) $subscription->lesson_count) * (int) $subscription->lesson_count : $subscription->lessonUsages->count())
                    : (float) $subscription->amount;
                return max(0, $gross - $paid);
            });
    }

    private function countPlanLesson(int $studentId, string $subject, bool $resetOnMonthChange = false, ?string $planMonth = null): void
    {
        // Lock the plan row so concurrent lesson completions cannot lose counter increments.
        $plan=StudentSubject::where('student_id',$studentId)->where('subject',$subject)->lockForUpdate()->first();
        if(!$plan)return;
        $type=$plan->plan_type??'monthly';$month=$planMonth ?? now()->format('Y-m');
        if($type==='monthly' && $plan->plan_month!==$month && ($resetOnMonthChange || empty($plan->plan_month) || (int)$plan->completed_lessons >= (int)$plan->monthly_lessons)){$plan->plan_month=$month;$plan->completed_lessons=0;}
        if((int)$plan->completed_lessons < (int)$plan->monthly_lessons){$plan->completed_lessons=(int)$plan->completed_lessons+1;$plan->save();}
    }

    /**
     * Attach each completed lesson to the subscription whose lesson balance it consumes.
     * Private monthly packages carry forward until their lesson count is used; group
     * lessons are charged against the matching month's group subscription for every
     * enrolled student, including students marked absent.
     */
    private function recordSubscriptionUsage(Lesson $lesson): void
    {
        app(SubscriptionUsageRecorder::class)->record($lesson);
    }

    /**
     * Create dues idempotently only for a completed lesson.
     * The lesson_id relationship is the de-duplication key for this workflow.
     */
    private function ensureCompletedLessonDues(Lesson $lesson): void
    {
        if ($lesson->is_trial) return;
        $teacherAmount=(float)($lesson->teacher_due ?? 0); if($teacherAmount<=0)$teacherAmount=(float)($lesson->teacher_rate ?? 0);
        if($teacherAmount<=0) throw ValidationException::withMessages(['teacher_rate'=>'لا يمكن تأكيد الحصة؛ مستحق المدرس غير محدد أو يساوي صفرًا. راجع سعر المدرس في ربط الطالب أو إعدادات المجموعة.']);

        $teacherDue = TeacherLessonDue::firstOrCreate(
            ['lesson_id' => $lesson->id],
            ['teacher_id' => $lesson->teacher_id, 'amount' => $teacherAmount, 'paid_amount' => 0, 'status' => 'unpaid']
        );
        // Repair a legacy zero-value due only when nothing has been paid against it.
        // Never overwrite a positive amount or a payment/history record.
        if ((float)$teacherDue->amount <= 0 && (float)$teacherDue->paid_amount <= 0) {
            $teacherDue->update([
                'teacher_id' => $lesson->teacher_id,
                'amount' => $teacherAmount,
                'status' => 'unpaid',
            ]);
        }

        if ($lesson->supervisor_id) {
            SupervisorDue::firstOrCreate(
                ['lesson_id' => $lesson->id],
                ['supervisor_id' => $lesson->supervisor_id, 'amount' => $lesson->supervisor_due ?? $lesson->supervisor_rate ?? 0, 'paid_amount' => 0, 'status' => 'unpaid']
            );
        }
    }

    public function complete(Lesson $lesson)
    {
        if($lesson->status==='cancelled')return response()->json(['success'=>false,'message'=>'لا يمكن إكمال حصة ملغاة.'],422);
        if($lesson->status==='completed') {
            // Repair a missing due record on legacy completed lessons without duplicating existing dues.
            DB::transaction(fn() => $this->ensureCompletedLessonDues($lesson));
            return ['success'=>true,'data'=>$lesson->fresh()->load(['teacherDueRecord','supervisorDueRecord']),'message'=>'الحصة مكتملة بالفعل؛ لم يتم احتسابها مرتين.'];
        }
        DB::transaction(function()use($lesson){
            $lesson = Lesson::whereKey($lesson->id)->lockForUpdate()->firstOrFail();
            if($lesson->status==='completed') {
                $this->ensureCompletedLessonDues($lesson);
                return;
            }
            if(!$lesson->is_trial && $lesson->type==='private' && $lesson->student_id)$this->countPlanLesson((int)$lesson->student_id,(string)$lesson->subject,false,$lesson->starts_at?->format('Y-m'));
            if(!$lesson->is_trial && $lesson->type==='group'){$ids=Attendance::where('lesson_id',$lesson->id)->whereIn('status',['present','late'])->pluck('student_id');foreach($ids as $studentId)$this->countPlanLesson((int)$studentId,(string)$lesson->subject,true,$lesson->starts_at?->format('Y-m'));}
            $lesson->update(['status'=>'completed','completed_at'=>now()]);
            if(!$lesson->is_trial) {
                $this->recordSubscriptionUsage($lesson->fresh());
                $this->ensureCompletedLessonDues($lesson->fresh());
            }
        });
        return ['success'=>true,'data'=>$lesson->fresh()->load(['teacherDueRecord','supervisorDueRecord'])];
    }

    public function cancel(Lesson $lesson)
    {
        if($lesson->status==='completed')return response()->json(['success'=>false,'message'=>'لا يمكن إلغاء حصة مكتملة.'],422);
        $paid=TeacherLessonDue::where('lesson_id',$lesson->id)->where('paid_amount','>',0)->exists()||SupervisorDue::where('lesson_id',$lesson->id)->where('paid_amount','>',0)->exists();
        if($paid)return response()->json(['success'=>false,'message'=>'لا يمكن إلغاء حصة تم صرف مستحقاتها.'],422);
        DB::transaction(function()use($lesson){TeacherLessonDue::where('lesson_id',$lesson->id)->delete();SupervisorDue::where('lesson_id',$lesson->id)->delete();$lesson->update(['status'=>'cancelled']);});
        return ['success'=>true,'data'=>$lesson->fresh()];
    }
}