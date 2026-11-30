<?php

namespace App\Http\Middleware;

use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\ClassAgenda;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\LearningObjective;
use App\Models\Material;
use App\Models\ParentProfile;
use App\Models\Question;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Submission;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\TeachingSchedule;
use App\Services\AuditLogger;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records authenticated API write actions (and selected exports) in audit_logs.
 *
 * Actions that already wrote an explicit, richer log through AuditLogger during
 * the request are skipped. Noisy endpoints (draft autosave, exam activity
 * pings) are intentionally absent from ACTIONS.
 */
class RecordApiActivity
{
    /**
     * "Controller@method" => definition.
     *  - module: AuditLog::MODULES key
     *  - noun:   entity name used in the description ("siswa", "guru", ...)
     *  - event:  base event; CRUD suffix (_created/_updated/_deleted) is added unless "verb" is set
     *  - verb:   fixed verb for non-CRUD actions (event is then used as-is)
     *  - model:  model class used to describe the record created by a POST
     *  - get:    also log GET requests (exports)
     */
    private const ACTIONS = [
        // Admin – user management
        'AdminController@teachers' => ['module' => 'user_management', 'noun' => 'guru', 'event' => 'teacher', 'model' => Teacher::class],
        'AdminController@teacher' => ['module' => 'user_management', 'noun' => 'guru', 'event' => 'teacher'],
        'AdminController@resetTeacherPassword' => ['module' => 'user_management', 'noun' => 'guru', 'event' => 'teacher_password_reset', 'verb' => 'Mereset sandi'],
        'AdminController@students' => ['module' => 'user_management', 'noun' => 'siswa', 'event' => 'student', 'model' => Student::class],
        'AdminController@student' => ['module' => 'user_management', 'noun' => 'siswa', 'event' => 'student'],
        'AdminController@resetStudentPassword' => ['module' => 'user_management', 'noun' => 'siswa', 'event' => 'student_password_reset', 'verb' => 'Mereset sandi'],
        'AdminController@importStudents' => ['module' => 'user_management', 'noun' => null, 'event' => 'students_imported', 'verb' => 'Mengimpor data siswa dari Excel'],
        'AdminController@parents' => ['module' => 'user_management', 'noun' => 'orang tua', 'event' => 'parent', 'model' => ParentProfile::class],
        'AdminController@parent' => ['module' => 'user_management', 'noun' => 'orang tua', 'event' => 'parent'],
        'AdminController@resetParentPassword' => ['module' => 'user_management', 'noun' => 'orang tua', 'event' => 'parent_password_reset', 'verb' => 'Mereset sandi'],
        // Admin – master data
        'AdminController@classes' => ['module' => 'master_data', 'noun' => 'rombel', 'event' => 'class_room', 'model' => ClassRoom::class],
        'AdminController@classRoom' => ['module' => 'master_data', 'noun' => 'rombel', 'event' => 'class_room'],
        'AdminController@academicYears' => ['module' => 'master_data', 'noun' => 'tahun ajaran', 'event' => 'academic_year', 'model' => AcademicYear::class],
        'AdminController@academicYear' => ['module' => 'master_data', 'noun' => 'tahun ajaran', 'event' => 'academic_year'],
        'AdminController@activate' => ['module' => 'master_data', 'noun' => 'tahun ajaran', 'event' => 'academic_year_activated', 'verb' => 'Mengaktifkan'],
        'AdminController@semesters' => ['module' => 'master_data', 'noun' => 'semester', 'event' => 'semester', 'model' => Semester::class],
        'AdminController@semester' => ['module' => 'master_data', 'noun' => 'semester', 'event' => 'semester'],
        'AdminController@activateSemester' => ['module' => 'master_data', 'noun' => 'semester', 'event' => 'semester_activated', 'verb' => 'Mengaktifkan'],
        'AdminController@subjects' => ['module' => 'master_data', 'noun' => 'mata pelajaran', 'event' => 'subject', 'model' => Subject::class],
        'AdminController@subject' => ['module' => 'master_data', 'noun' => 'mata pelajaran', 'event' => 'subject'],
        'AdminController@teachingAssignments' => ['module' => 'master_data', 'noun' => 'penugasan mengajar', 'event' => 'teaching_assignment', 'model' => TeachingAssignment::class],
        'AdminController@teachingAssignment' => ['module' => 'master_data', 'noun' => 'penugasan mengajar', 'event' => 'teaching_assignment'],
        // Admin – reports
        'AdminController@exportGrades' => ['module' => 'report', 'noun' => null, 'event' => 'grades_exported', 'verb' => 'Mengekspor rekap nilai', 'get' => true],
        'AdminController@exportAuditLogs' => ['module' => 'report', 'noun' => null, 'event' => 'audit_logs_exported', 'verb' => 'Mengekspor log aktivitas', 'get' => true],
        // Teacher
        'TeacherController@storeCourse' => ['module' => 'learning', 'noun' => 'course', 'event' => 'course', 'model' => Course::class],
        'TeacherController@updateCourse' => ['module' => 'learning', 'noun' => 'course', 'event' => 'course'],
        'TeacherController@destroyCourse' => ['module' => 'learning', 'noun' => 'course', 'event' => 'course'],
        'TeacherController@storeSection' => ['module' => 'learning', 'noun' => 'bagian materi', 'event' => 'section', 'model' => Section::class],
        'TeacherController@updateSection' => ['module' => 'learning', 'noun' => 'bagian materi', 'event' => 'section'],
        'TeacherController@destroySection' => ['module' => 'learning', 'noun' => 'bagian materi', 'event' => 'section'],
        'TeacherController@storeMaterial' => ['module' => 'learning', 'noun' => 'materi', 'event' => 'material', 'model' => Material::class],
        'TeacherController@updateMaterial' => ['module' => 'learning', 'noun' => 'materi', 'event' => 'material'],
        'TeacherController@destroyMaterial' => ['module' => 'learning', 'noun' => 'materi', 'event' => 'material'],
        'TeacherController@storeAssessment' => ['module' => 'assessment', 'noun' => 'asesmen', 'event' => 'assessment', 'model' => Assessment::class],
        'TeacherController@updateAssessment' => ['module' => 'assessment', 'noun' => 'asesmen', 'event' => 'assessment'],
        'TeacherController@destroyAssessment' => ['module' => 'assessment', 'noun' => 'asesmen', 'event' => 'assessment'],
        'TeacherController@storeQuestion' => ['module' => 'assessment', 'noun' => 'soal', 'event' => 'question', 'model' => Question::class],
        'TeacherController@updateQuestion' => ['module' => 'assessment', 'noun' => 'soal', 'event' => 'question'],
        'TeacherController@destroyQuestion' => ['module' => 'assessment', 'noun' => 'soal', 'event' => 'question'],
        'TeacherController@grade' => ['module' => 'assessment', 'noun' => null, 'event' => 'submission_graded', 'verb' => 'Menilai pengumpulan'],
        'TeacherController@exportGrades' => ['module' => 'report', 'noun' => null, 'event' => 'grades_exported', 'verb' => 'Mengekspor rekap nilai', 'get' => true],
        // Teacher – portal features (TeacherFeatureController)
        'TeacherFeatureController@upsertSyllabus' => ['module' => 'learning', 'noun' => 'CP/silabus course', 'event' => 'syllabus_saved', 'verb' => 'Menyimpan'],
        'TeacherFeatureController@storeLearningObjective' => ['module' => 'learning', 'noun' => 'ATP', 'event' => 'learning_objective', 'model' => LearningObjective::class],
        'TeacherFeatureController@updateLearningObjective' => ['module' => 'learning', 'noun' => 'ATP', 'event' => 'learning_objective'],
        'TeacherFeatureController@destroyLearningObjective' => ['module' => 'learning', 'noun' => 'ATP', 'event' => 'learning_objective'],
        'TeacherFeatureController@storeSchedule' => ['module' => 'learning', 'noun' => 'jadwal mengajar', 'event' => 'teaching_schedule', 'model' => TeachingSchedule::class],
        'TeacherFeatureController@updateSchedule' => ['module' => 'learning', 'noun' => 'jadwal mengajar', 'event' => 'teaching_schedule'],
        'TeacherFeatureController@destroySchedule' => ['module' => 'learning', 'noun' => 'jadwal mengajar', 'event' => 'teaching_schedule'],
        'TeacherFeatureController@exportSchedules' => ['module' => 'report', 'noun' => null, 'event' => 'schedules_exported', 'verb' => 'Mengekspor rekap jadwal mengajar', 'get' => true],
        'TeacherFeatureController@storeClassAgenda' => ['module' => 'learning', 'noun' => 'agenda kelas', 'event' => 'class_agenda', 'model' => ClassAgenda::class],
        'TeacherFeatureController@updateClassAgenda' => ['module' => 'learning', 'noun' => 'agenda kelas', 'event' => 'class_agenda'],
        'TeacherFeatureController@destroyClassAgenda' => ['module' => 'learning', 'noun' => 'agenda kelas', 'event' => 'class_agenda'],
        'TeacherFeatureController@saveGradeLedger' => ['module' => 'assessment', 'noun' => 'buku nilai course', 'event' => 'grade_ledger_saved', 'verb' => 'Menyimpan'],
        'TeacherFeatureController@exportGradeLedger' => ['module' => 'report', 'noun' => 'buku nilai course', 'event' => 'grade_ledger_exported', 'verb' => 'Mengekspor', 'get' => true],
        'TeacherFeatureController@publishAssessmentGrades' => ['module' => 'assessment', 'noun' => 'nilai asesmen', 'event' => 'assessment_grades_publication', 'verb' => 'Mengubah publikasi'],
        'TeacherFeatureController@remindAssessmentStudents' => ['module' => 'assessment', 'noun' => 'pengingat asesmen', 'event' => 'assessment_reminder_sent', 'verb' => 'Mengirim'],
        'TeacherFeatureController@remindCourseStudents' => ['module' => 'learning', 'noun' => 'pengingat course', 'event' => 'course_reminder_sent', 'verb' => 'Mengirim'],
        // Student
        'StudentController@enroll' => ['module' => 'learning', 'noun' => 'course', 'event' => 'course_enrolled', 'verb' => 'Bergabung ke'],
        'StudentController@completeMaterial' => ['module' => 'learning', 'noun' => 'materi', 'event' => 'material_completed', 'verb' => 'Menyelesaikan'],
        'StudentController@submit' => ['module' => 'assessment', 'noun' => 'asesmen', 'event' => 'assessment_submitted', 'verb' => 'Mengumpulkan'],
        'StudentController@updateClass' => ['module' => 'student_update', 'noun' => null, 'event' => 'student_class_updated', 'verb' => 'Memperbarui rombel'],
        'StudentController@saveProfiling' => ['module' => 'student_update', 'noun' => null, 'event' => 'profiling_saved', 'verb' => 'Menyimpan jawaban profiling'],
    ];

    private const CRUD = [
        'POST' => ['Menambahkan', 'created'],
        'PUT' => ['Memperbarui', 'updated'],
        'PATCH' => ['Memperbarui', 'updated'],
        'DELETE' => ['Menghapus', 'deleted'],
    ];

    public function __construct(private AuditLogger $logger) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $this->record($request, $response);
        } catch (Throwable $e) {
            report($e);
        }

        return $response;
    }

    private function record(Request $request, Response $response): void
    {
        $route = $request->route();
        $user = $request->user();
        if ($route === null || $user === null || $request->attributes->get(AuditLogger::REQUEST_FLAG)) {
            return;
        }

        $action = $route->getActionName();
        $definition = self::ACTIONS[class_basename(Str::before($action, '@')).'@'.Str::after($action, '@')] ?? null;
        if ($definition === null) {
            return;
        }

        $method = $request->method();
        $isRead = in_array($method, ['GET', 'HEAD'], true);
        if ($isRead && empty($definition['get'])) {
            return;
        }
        if (! $isRead && ! isset(self::CRUD[$method])) {
            return;
        }

        [$verb, $event] = isset($definition['verb'])
            ? [$definition['verb'], $definition['event']]
            : [self::CRUD[$method][0], $definition['event'].'_'.self::CRUD[$method][1]];

        $entity = $this->resolveEntity($request, $response, $definition);
        $label = $entity ? $this->describe($entity) : null;
        $failed = $response->getStatusCode() >= 400;

        $description = trim(implode(' ', array_filter([$verb, $definition['noun'], $label])));
        if ($failed) {
            $description = 'Gagal: '.Str::lcfirst($description);
        }

        $this->logger->log($event, [
            'user' => $user,
            'module' => $definition['module'],
            'status' => $failed ? AuditLog::STATUS_FAILED : AuditLog::STATUS_SUCCESS,
            'description' => $description,
            'entity' => $entity,
            'detail' => $failed ? $this->failureDetail($response) : $this->successDetail($definition['event'], $request),
        ]);
    }

    private function resolveEntity(Request $request, Response $response, array $definition): ?Model
    {
        if ($request->isMethod('POST') && isset($definition['model'])) {
            $id = $response instanceof JsonResponse ? data_get($response->getData(true), 'data.id') : null;

            return $id ? $definition['model']::find($id) : null;
        }

        foreach ($request->route()->parameters() as $parameter) {
            if ($parameter instanceof Model) {
                return $parameter;
            }
        }

        return null;
    }

    private function describe(Model $model): ?string
    {
        return match (true) {
            $model instanceof Student => $model->loadMissing('user', 'classRoom')->user?->name
                .($model->classRoom ? " ({$model->classRoom->name})" : ''),
            $model instanceof Teacher, $model instanceof ParentProfile => $model->loadMissing('user')->user?->name,
            $model instanceof ClassRoom, $model instanceof AcademicYear, $model instanceof Subject => $model->name,
            $model instanceof Semester => trim($model->name.' '.$model->loadMissing('academicYear')->academicYear?->name),
            $model instanceof TeachingAssignment => implode(' – ', array_filter([
                $model->loadMissing('teacher.user', 'subject', 'classRoom')->teacher?->user?->name,
                trim(($model->subject?->name ?? '').' '.($model->classRoom?->name ?? '')),
            ])),
            $model instanceof Course => $model->name,
            $model instanceof Section, $model instanceof Material, $model instanceof ClassAgenda => $model->title,
            $model instanceof LearningObjective => trim($model->code.' '.$model->title),
            $model instanceof TeachingSchedule => trim(($model->loadMissing('course', 'classRoom')->course?->name ?? '')
                .' '.($model->classRoom?->name ?? '').' ('.$model->start_time.'-'.$model->end_time.')'),
            $model instanceof Assessment => $this->assessmentLabel($model),
            $model instanceof Question => '"'.Str::limit(strip_tags((string) $model->prompt), 60).'"',
            $model instanceof Submission => trim($this->assessmentLabel($model->loadMissing('assessment', 'student.user')->assessment)
                .' – '.$model->student?->user?->name, ' –'),
            default => null,
        };
    }

    private function assessmentLabel(?Assessment $assessment): string
    {
        if ($assessment === null) {
            return '';
        }

        $course = $assessment->loadMissing('section.course')->section?->course?->name;

        return trim($assessment->title.($course ? " {$course}" : ''));
    }

    private function successDetail(string $event, Request $request): ?array
    {
        return match ($event) {
            'submission_graded' => ['score' => $request->input('score'), 'is_draft' => $request->boolean('is_draft')],
            'assessment_grades_publication' => ['grades_published' => $request->boolean('grades_published')],
            'grade_ledger_saved' => ['entries_count' => count((array) $request->input('entries', []))],
            default => null,
        };
    }

    private function failureDetail(Response $response): array
    {
        $body = $response instanceof JsonResponse ? $response->getData(true) : [];

        return array_filter([
            'http_status' => $response->getStatusCode(),
            'message' => $body['message'] ?? null,
        ]);
    }
}
