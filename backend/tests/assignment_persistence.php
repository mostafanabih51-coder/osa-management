<?php

declare(strict_types=1);

use App\Http\Controllers\ApiController;
use App\Http\Controllers\TeacherAssignmentController;
use App\Http\Controllers\ManagementCrudController;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\TeacherStudentSubject;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function expect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

putenv('APP_ENV=testing');
putenv('APP_KEY=base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=:memory:');
putenv('CACHE_STORE=array');
putenv('SESSION_DRIVER=array');
putenv('QUEUE_CONNECTION=sync');

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'cache.default' => 'array',
    'session.driver' => 'array',
]);
DB::purge('sqlite');

Schema::create('students', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->string('phone')->nullable();
    $table->string('parent_name')->nullable();
    $table->string('parent_phone')->nullable();
    $table->string('email')->nullable();
    $table->string('grade')->nullable();
    $table->string('curriculum')->nullable();
    $table->string('status')->default('active');
    $table->boolean('allow_lessons_with_debt')->nullable();
    $table->text('notes')->nullable();
    $table->timestamps();
});
Schema::create('teachers', function (Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->string('phone')->nullable();
    $table->string('email')->nullable();
    $table->string('specialization')->nullable();
    $table->string('hourly_rate')->nullable();
    $table->string('status')->default('active');
    $table->timestamps();
});
Schema::create('supervisors', function (Blueprint $table) {
    $table->id();
    $table->string('name')->nullable();
    $table->timestamps();
});
Schema::create('student_subjects', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('student_id');
    $table->string('subject', 150);
    $table->string('status', 20)->default('active');
    $table->timestamps();
    $table->unique(['student_id', 'subject']);
});
Schema::create('teacher_student_subjects', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('teacher_id');
    $table->unsignedBigInteger('student_id');
    $table->string('subject', 150);
    $table->decimal('lesson_price', 10, 2)->nullable();
    $table->decimal('teacher_rate', 10, 2);
    $table->decimal('academy_percentage', 5, 2);
    $table->unsignedBigInteger('supervisor_id')->nullable();
    $table->string('status', 50);
    $table->timestamps();
    $table->unique(['teacher_id', 'student_id', 'subject']);
});
Schema::create('groups', function (Blueprint $table) {
    $table->id();
    $table->string('name')->nullable();
    $table->timestamps();
});
Schema::create('group_students', function (Blueprint $table) {
    $table->unsignedBigInteger('group_id');
    $table->unsignedBigInteger('student_id');
    $table->timestamps();
});
Schema::create('lessons', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('teacher_id')->nullable();
    $table->unsignedBigInteger('student_id')->nullable();
    $table->unsignedBigInteger('group_id')->nullable();
    $table->unsignedBigInteger('supervisor_id')->nullable();
    $table->timestamps();
});
Schema::create('subscriptions', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('student_id');
    $table->timestamps();
});
Schema::create('payments', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('student_id')->nullable();
    $table->unsignedBigInteger('subscription_id')->nullable();
    $table->timestamps();
});

$teacherA = DB::table('teachers')->insertGetId(['name' => 'Teacher A', 'status' => 'active']);
$teacherB = DB::table('teachers')->insertGetId(['name' => 'Teacher B', 'status' => 'active']);
$teacherC = DB::table('teachers')->insertGetId(['name' => 'Teacher C', 'status' => 'active']);

$api = app(ApiController::class);
$createResponse = $api->store(Request::create('/api/students', 'POST', [
    'name' => 'Assignment Test Student',
    'subjects' => ['Math', 'English'],
    'assignments' => [
        ['teacher_id' => $teacherA, 'subject' => 'Math', 'lesson_price' => 200, 'academy_percentage' => 20],
        ['teacher_id' => $teacherB, 'subject' => 'English', 'lesson_price' => 250, 'academy_percentage' => 10],
    ],
]));
expect($createResponse->getStatusCode() === 201, 'Student create with assignments did not return 201.');
$created = $createResponse->getData(true)['data'] ?? [];
$studentId = (int) ($created['id'] ?? 0);
expect($studentId > 0, 'Student create did not return a student id.');

$mathAssignment = TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'Math')->where('status', 'active')->first();
$englishAssignment = TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'English')->where('status', 'active')->first();
expect($mathAssignment && (int) $mathAssignment->teacher_id === $teacherA, 'Math teacher assignment was not persisted.');
expect($englishAssignment && (int) $englishAssignment->teacher_id === $teacherB, 'English teacher assignment was not persisted.');
expect((float) $mathAssignment->lesson_price === 200.0, 'Student lesson price was not persisted.');
expect((float) $mathAssignment->teacher_rate === 160.0, 'Teacher net rate was not calculated correctly.');

$student = Student::findOrFail($studentId);
$showResponse = $api->show($student);
$showData = $showResponse->getData(true)['data'] ?? [];
$showAssignments = $showData['teacher_assignments'] ?? [];
expect(count(array_filter($showAssignments, fn ($assignment) => ($assignment['status'] ?? null) === 'active')) === 2, 'Student read-back endpoint did not expose both active assignments.');
expect($student->teachers()->count() === 2, 'Student teachers relationship did not return both active teachers.');

$updateResponse = $api->update(Request::create('/api/students/' . $studentId, 'PUT', [
    'name' => 'Assignment Test Student Updated',
    'subjects' => ['Math', 'English'],
    'assignments' => [
        ['teacher_id' => $teacherC, 'subject' => 'Math', 'lesson_price' => 300, 'academy_percentage' => 25],
        ['teacher_id' => $teacherB, 'subject' => 'English', 'lesson_price' => 250, 'academy_percentage' => 10],
    ],
]), $student);
expect($updateResponse->getStatusCode() === 200, 'Student update with assignments did not return 200.');
expect(TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'Math')->where('teacher_id', $teacherA)->where('status', 'inactive')->exists(), 'Replaced assignment history was not retained as inactive.');
expect(TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'Math')->where('teacher_id', $teacherC)->where('status', 'active')->exists(), 'Replacement teacher assignment was not activated.');

$zeroPriceRejected = false;
try {
    app(TeacherAssignmentController::class)->store(Request::create('/api/teacher-assignments', 'POST', [
        'teacher_id' => $teacherA,
        'student_id' => $studentId,
        'subject' => 'Math',
        'lesson_price' => 0,
        'academy_percentage' => 20,
    ]));
} catch (\\Illuminate\\Validation\\ValidationException $exception) {
    $zeroPriceRejected = true;
}
expect($zeroPriceRejected, 'A zero gross lesson price was accepted for a teacher assignment.');

$directResponse = app(TeacherAssignmentController::class)->store(Request::create('/api/teacher-assignments', 'POST', [
    'teacher_id' => $teacherA,
    'student_id' => $studentId,
    'subject' => 'Math',
    'lesson_price' => 320,
    'academy_percentage' => 20,
]));
expect($directResponse->getStatusCode() === 201, 'Direct teacher assignment endpoint did not return 201.');
expect(TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'Math')->where('teacher_id', $teacherA)->where('status', 'active')->exists(), 'Direct teacher assignment was not persisted.');
expect(TeacherStudentSubject::where('student_id', $studentId)->where('subject', 'Math')->where('teacher_id', $teacherC)->where('status', 'inactive')->exists(), 'Previous active teacher was not retained as inactive.');
expect(Teacher::findOrFail($teacherA)->students()->where('students.id', $studentId)->exists(), 'Teacher active-students relationship did not expose the current assignment.');
expect(!Teacher::findOrFail($teacherC)->students()->where('students.id', $studentId)->exists(), 'Teacher active-students relationship still exposes the replaced inactive assignment.');

$assignmentToUnlink = TeacherStudentSubject::where('student_id', $studentId)
    ->where('teacher_id', $teacherA)
    ->where('subject', 'Math')
    ->where('status', 'active')
    ->firstOrFail();
$assignmentCountBeforeUnlink = TeacherStudentSubject::where('student_id', $studentId)->count();
app(TeacherAssignmentController::class)->destroy($assignmentToUnlink);
expect(TeacherStudentSubject::whereKey($assignmentToUnlink->id)->where('status', 'inactive')->exists(), 'Unlink did not mark the assignment inactive.');
expect(Student::whereKey($studentId)->exists(), 'Unlink unexpectedly deleted the student.');
expect(TeacherStudentSubject::where('student_id', $studentId)->count() === $assignmentCountBeforeUnlink, 'Unlink unexpectedly deleted assignment history.');

$emptyAssignmentsResponse = $api->update(Request::create('/api/students/' . $studentId, 'PUT', [
    'assignments' => [],
]), $student);
expect($emptyAssignmentsResponse->getStatusCode() === 200, 'Empty assignment reconciliation did not return 200.');
$activeLinkResponse = app(TeacherAssignmentController::class)->store(Request::create('/api/teacher-assignments', 'POST', [
    'teacher_id' => $teacherA,
    'student_id' => $studentId,
    'subject' => 'Math',
    'lesson_price' => 320,
    'academy_percentage' => 20,
]));
expect($activeLinkResponse->getStatusCode() === 201, 'Could not create active link before student archival.');
$assignmentRowsBeforeArchive = TeacherStudentSubject::where('student_id', $studentId)->count();
$api->destroy($student);
expect(Student::whereKey($studentId)->where('status', 'inactive')->exists(), 'Student archive physically deleted the student.');
expect(TeacherStudentSubject::where('student_id', $studentId)->where('status', 'active')->count() === 0, 'Student archive left active teacher links.');
expect(TeacherStudentSubject::where('student_id', $studentId)->count() === $assignmentRowsBeforeArchive, 'Student archive deleted assignment history.');

expect(TeacherStudentSubject::where('student_id', $studentId)->where('status', 'active')->count() === 0, 'Removed assignments were not marked inactive.');
$subjectArchiveResponse = $api->update(Request::create('/api/students/' . $studentId, 'PUT', ['subjects' => []]), $student);
expect($subjectArchiveResponse->getStatusCode() === 200, 'Student subject archival update did not return 200.');
expect(DB::table('student_subjects')->where('student_id', $studentId)->where('subject', 'Math')->where('status', 'inactive')->exists(), 'Removed Math subject was deleted instead of archived.');
expect(DB::table('student_subjects')->where('student_id', $studentId)->where('subject', 'English')->where('status', 'inactive')->exists(), 'Removed English subject was deleted instead of archived.');
expect(DB::table('student_subjects')->where('student_id', $studentId)->count() === 2, 'Student archive removed subject history.');
$teacherToArchive = Teacher::findOrFail($teacherA);
app(ManagementCrudController::class)->destroyTeacher($teacherToArchive);
expect(Teacher::whereKey($teacherA)->where('status', 'inactive')->exists(), 'Teacher archive physically deleted the teacher.');
expect(TeacherStudentSubject::where('teacher_id', $teacherA)->exists(), 'Teacher archive removed assignment history.');

$invalidResponse = $api->store(Request::create('/api/students', 'POST', [
    'name' => 'Invalid Assignment Student',
    'subjects' => ['Math'],
    'assignments' => [
        ['teacher_id' => $teacherA, 'subject' => 'Science', 'lesson_price' => 100, 'academy_percentage' => 0],
    ],
]));
expect($invalidResponse->getStatusCode() === 422, 'Assignment for a subject not registered to the student was not rejected.');

echo "PASS: assignment persistence, read-back, reassignment history, subject archival, student archival, and validation.\n";
