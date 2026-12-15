<?php
namespace App\Http\Controllers;
use App\Models\StudentSubject;
use App\Models\TeacherStudentSubject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
class TeacherAssignmentController extends Controller
{
 public function store(Request $request)
 {
  $d=$request->validate(['teacher_id'=>'required|exists:teachers,id','student_id'=>'required|exists:students,id','subject'=>'required|string|max:150','lesson_price'=>'required|numeric|min:0.01','academy_percentage'=>'required|numeric|min:0|max:99.99','supervisor_id'=>'nullable|exists:supervisors,id','status'=>'nullable|in:active,inactive']);
  if(!StudentSubject::where(['student_id'=>$d['student_id'],'subject'=>$d['subject'],'status'=>'active'])->exists())return response()->json(['message'=>'المادة غير مضافة إلى مواد الطالب.'],422);
  $teacherRate=round((float)$d['lesson_price']*(1-(float)$d['academy_percentage']/100),2);
  if($teacherRate<=0)return response()->json(['success'=>false,'message'=>'يجب أن يكون مستحق المدرس أكبر من صفر.'],422);
  $a=DB::transaction(function() use ($d,$teacherRate) {
   $existing=TeacherStudentSubject::where(['student_id'=>$d['student_id'],'subject'=>$d['subject'],'teacher_id'=>$d['teacher_id']])->lockForUpdate()->first();
   TeacherStudentSubject::where(['student_id'=>$d['student_id'],'subject'=>$d['subject']])->where('status','active')->update(['status'=>'inactive']);
   $attributes=['lesson_price'=>$d['lesson_price'],'teacher_rate'=>$teacherRate,'academy_percentage'=>$d['academy_percentage'],'supervisor_id'=>$d['supervisor_id']??null,'status'=>$d['status']??'active'];
   if($existing){$existing->update($attributes);return $existing->fresh();}
   return TeacherStudentSubject::create(array_merge($attributes,['teacher_id'=>$d['teacher_id'],'student_id'=>$d['student_id'],'subject'=>$d['subject']]));
  });
  return response()->json(['success'=>true,'data'=>$a->load(['teacher','student','supervisor'])],201);
 }
 public function update(Request $request,TeacherStudentSubject $assignment){$d=$request->validate(['lesson_price'=>'sometimes|required|numeric|min:0.01','academy_percentage'=>'sometimes|required|numeric|min:0|max:99.99','supervisor_id'=>'nullable|exists:supervisors,id','status'=>'nullable|in:active,inactive']);if(array_key_exists('lesson_price',$d)||array_key_exists('academy_percentage',$d)){ $gross=array_key_exists('lesson_price',$d)?(float)$d['lesson_price']:(float)$assignment->lesson_price; $pct=array_key_exists('academy_percentage',$d)?(float)$d['academy_percentage']:(float)$assignment->academy_percentage; $d['lesson_price']=round($gross,2); $d['teacher_rate']=round($gross*(1-$pct/100),2); if($d['teacher_rate']<=0)return response()->json(['success'=>false,'message'=>'يجب أن يكون مستحق المدرس أكبر من صفر.'],422); } $assignment->update($d);return response()->json(['success'=>true,'data'=>$assignment->fresh()->load(['teacher','student','supervisor'])]);}
 public function destroy(TeacherStudentSubject $assignment){$assignment->update(['status'=>'inactive']);return['success'=>true,'message'=>'تم إنهاء الإسناد مع الاحتفاظ بسجله.'];}
}
