<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AssessmentDraft;
use App\Models\AuditLog;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\ExamSession;
use App\Models\Material;
use App\Models\ProfilingQuestion;
use App\Models\Submission;
use App\Services\AcademicYearService;
use App\Services\AssessmentService;
use App\Services\AuditLogger;
use App\Services\ExamService;
use App\Services\GradeReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentController extends Controller
{
    public function dashboard(Request $request, AcademicYearService $years)
    {
        $student = $request->user()->student;

        return response()->json([
            'data' => [
                'student' => $student->load('classRoom'),
                'expected_grade' => $years->studentExpectedGrade($student),
                'class_update_required' => $years->classUpdateRequired($student),
                'courses' => Course::where('is_deleted', false)->where('is_active', true)->get()
                    ->filter(fn (Course $course) => app(AssessmentService::class)->canStudentViewCourse($student, $course))->values(),
            ],
        ]);
    }

    public function courses(Request $request, AcademicYearService $years)
    {
        $grade = $years->studentExpectedGrade($request->user()->student);

        return response()->json([
            'data' => Course::where('is_active', true)->where('is_deleted', false)->orderBy('target_grade')->get()
                ->filter(fn (Course $course) => app(AssessmentService::class)->canStudentViewCourse($request->user()->student, $course))->values(),
            'expected_grade' => $grade,
        ]);
    }

    public function enroll(Request $request, Course $course, AcademicYearService $years)
    {
        $student = $request->user()->student;

        abort_unless(app(AssessmentService::class)->canStudentViewCourse($student, $course), 403);

        abort_unless($course->is_active, 403, 'Mata pelajaran tidak aktif.');

        $student->courses()->syncWithoutDetaching($course);

        return response()->json([
            'message' => 'Berhasil enroll mata pelajaran.',
        ]);
    }

    public function showCourse(Request $request, Course $course, AcademicYearService $years)
    {
        $student = $request->user()->student;

        abort_unless(app(AssessmentService::class)->canStudentViewCourse($student, $course), 403);

        $course->load([
                'sections.materials',
                'sections.assessments' => fn ($query) => $query->where('is_published', true),
            ]);
        $completedMaterialIds = DB::table('material_progress')
            ->where('student_id', $student->id)
            ->pluck('material_id')
            ->all();
        $totalMaterials = 0;
        $completedCount = 0;
        foreach ($course->sections as $section) {
            foreach ($section->materials as $material) {
                $totalMaterials++;
                $isCompleted = in_array($material->id, $completedMaterialIds, true);
                if ($isCompleted) {
                    $completedCount++;
                }
                $material->setAttribute('is_completed', $isCompleted);
            }
        }
        $course->setAttribute('completed_material_ids', $completedMaterialIds);
        $course->setAttribute('progress_percent', $totalMaterials === 0 ? 0 : round($completedCount / $totalMaterials * 100, 2));
        $course->setAttribute('is_read_only', $course->academic_year_id !== null
            && $course->academic_year_id !== $years->active()?->id);

        return response()->json([
            'data' => $course,
        ]);
    }

    public function submissions(Request $request, GradeReportService $reports)
    {
        $student = $request->user()->student;
        $submissions = Submission::with([
            'assessment.section.course.teachingAssignment.subject',
            'assessment.section.course.classRoom',
            'assessment.section.course.academicYear',
        ])
            ->where('student_id', $student->id)
            ->latest('submitted_at')
            ->latest('id')
            ->get()
            ->map(fn (Submission $submission) => $reports->formatRow($submission));

        return response()->json(['data' => $submissions]);
    }

    public function gradeReport(Request $request, GradeReportService $reports)
    {
        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
        ]);

        $student = $request->user()->student;
        $rows = Submission::with([
            'assessment.section.course.teachingAssignment.subject',
            'assessment.section.course.classRoom',
            'assessment.section.course.academicYear',
            'assessment.section.course.teacher.user',
        ])
            ->where('student_id', $student->id)
            ->latest('submitted_at')
            ->latest('id')
            ->get()
            ->map(fn (Submission $submission) => $reports->formatRow($submission))
            ->when(! empty($filters['academic_year_id']), fn ($c) => $c->where('academic_year_id', (int) $filters['academic_year_id']))
            ->when(! empty($filters['subject_id']), fn ($c) => $c->where('subject_id', (int) $filters['subject_id']))
            ->values();

        $byAcademicYear = $rows
            ->groupBy(fn (array $row) => $row['academic_year_id'] ?? 0)
            ->map(function ($yearRows) {
                $first = $yearRows->first();
                $subjects = $yearRows
                    ->groupBy(fn (array $row) => ($row['subject_id'] ?? 'c_'.$row['course_id']))
                    ->map(function ($subjectRows) {
                        $subFirst = $subjectRows->first();
                        $graded = $subjectRows->whereNotNull('score');
                        $tasks = $subjectRows->where('assessment_type', 'practice')->values();
                        $exams = $subjectRows->whereIn('assessment_type', ['daily_exam', 'midterm', 'final'])->values();
                        $gradedTasks = $tasks->whereNotNull('score');
                        $gradedExams = $exams->whereNotNull('score');
                        $avg = $graded->isNotEmpty() ? round($graded->avg('score'), 2) : null;

                        return [
                            'subject_id' => $subFirst['subject_id'],
                            'subject_name' => $subFirst['subject_name'],
                            'course_id' => $subFirst['course_id'],
                            'course_name' => $subFirst['course_name'],
                            'tasks' => $tasks,
                            'exams' => $exams,
                            'tasks_average' => $gradedTasks->isNotEmpty() ? round($gradedTasks->avg('score'), 2) : null,
                            'exams_average' => $gradedExams->isNotEmpty() ? round($gradedExams->avg('score'), 2) : null,
                            'average_score' => $avg,
                            'final_score' => $avg,
                            'items' => $subjectRows->values(),
                        ];
                    })
                    ->values();

                $yearGraded = $yearRows->whereNotNull('score');

                return [
                    'academic_year_id' => $first['academic_year_id'],
                    'academic_year_name' => $first['academic_year_name'] ?? 'Lainnya',
                    'average_score' => $yearGraded->isNotEmpty() ? round($yearGraded->avg('score'), 2) : null,
                    'subjects' => $subjects,
                ];
            })
            ->values();

        $allGraded = $rows->whereNotNull('score');

        return response()->json([
            'data' => [
                'summary' => [
                    'total_submissions' => $rows->count(),
                    'graded_count' => $allGraded->count(),
                    'overall_average' => $allGraded->isNotEmpty() ? round($allGraded->avg('score'), 2) : null,
                    'passed_count' => $rows->where('kktp_status', 'tuntas')->count(),
                    'failed_count' => $rows->where('kktp_status', 'belum_tuntas')->count(),
                ],
                'by_academic_year' => $byAcademicYear,
            ],
        ]);
    }

    public function activities(Request $request)
    {
        $filters = $request->validate([
            'type' => ['nullable', 'string', 'in:auth,material,assessment'],
        ]);

        $user = $request->user();
        $student = $user->student;
        $activities = collect();

        if (empty($filters['type']) || $filters['type'] === 'auth') {
            $authLabels = [
                'api_login' => 'Login ke sistem',
                'login' => 'Login ke sistem',
                'api_logout' => 'Logout dari sistem',
                'logout' => 'Logout dari sistem',
                'password_changed' => 'Mengubah password',
            ];

            AuditLog::where('user_id', $user->id)
                ->whereIn('event', array_keys($authLabels))
                ->latest('id')
                ->limit(100)
                ->get()
                ->each(function (AuditLog $log) use ($activities, $authLabels) {
                    $timestamp = \Carbon\Carbon::parse($log->created_at);
                    $activities->push([
                        'type' => 'auth',
                        'event' => $log->event,
                        'title' => $authLabels[$log->event] ?? $log->event,
                        'description' => $log->detail,
                        'occurred_at' => $timestamp->toIso8601String(),
                        'date' => $timestamp->toDateString(),
                        'time' => $timestamp->format('H:i:s'),
                    ]);
                });
        }

        if (empty($filters['type']) || $filters['type'] === 'material') {
            DB::table('material_progress')
                ->join('materials', 'materials.id', '=', 'material_progress.material_id')
                ->join('sections', 'sections.id', '=', 'materials.section_id')
                ->join('courses', 'courses.id', '=', 'sections.course_id')
                ->where('material_progress.student_id', $student->id)
                ->select(
                    'materials.id as material_id',
                    'materials.title as material_title',
                    'courses.id as course_id',
                    'courses.name as course_name',
                    'material_progress.completed_at'
                )
                ->get()
                ->each(function (object $row) use ($activities) {
                    $timestamp = \Carbon\Carbon::parse($row->completed_at);
                    $activities->push([
                        'type' => 'material',
                        'event' => 'material_completed',
                        'title' => "Menyelesaikan materi: {$row->material_title}",
                        'description' => $row->course_name,
                        'course_id' => $row->course_id,
                        'material_id' => $row->material_id,
                        'occurred_at' => $timestamp->toIso8601String(),
                        'date' => $timestamp->toDateString(),
                        'time' => $timestamp->format('H:i:s'),
                    ]);
                });
        }

        if (empty($filters['type']) || $filters['type'] === 'assessment') {
            Submission::with('assessment.section.course')
                ->where('student_id', $student->id)
                ->latest('submitted_at')
                ->get()
                ->each(function (Submission $submission) use ($activities) {
                    $timestamp = $submission->submitted_at ?? $submission->created_at;
                    $assessment = $submission->assessment;
                    $course = $assessment?->section?->course;

                    $activities->push([
                        'type' => 'assessment',
                        'event' => $submission->status === 'auto_submitted' ? 'exam_auto_submitted' : 'assessment_submitted',
                        'title' => 'Mengumpulkan '.($assessment?->title ?? 'Assessment'),
                        'description' => $course?->name,
                        'course_id' => $course?->id,
                        'assessment_id' => $assessment?->id,
                        'submission_id' => $submission->id,
                        'score' => $submission->score !== null ? (float) $submission->score : null,
                        'status' => $submission->status,
                        'occurred_at' => $timestamp?->toIso8601String(),
                        'date' => $timestamp?->toDateString(),
                        'time' => $timestamp?->format('H:i:s'),
                    ]);
                });
        }

        return response()->json([
            'data' => $activities->sortByDesc('occurred_at')->values(),
        ]);
    }

    public function academicYears(Request $request, AcademicYearService $years)
    {
        $student = $request->user()->student->load('classRoom');
        $histories = $student->classHistories()->with('classRoom')->get()->keyBy('academic_year_id');
        $activeYear = $years->active();

        $items = AcademicYear::where('is_deleted', false)
            ->orderByDesc('start_year')
            ->get()
            ->map(function (AcademicYear $year) use ($student, $histories, $years) {
                $historyClass = $histories->get($year->id)?->classRoom;
                $fallbackClass = $year->is_active && $student->classRoom?->academic_year_id === $year->id
                    ? $student->classRoom
                    : null;
                $classRoom = $historyClass ?? $fallbackClass;

                return [
                    'id' => $year->id,
                    'name' => $year->name,
                    'start_year' => $year->start_year,
                    'is_active' => $year->is_active,
                    'expected_grade' => $years->expectedGrade($student->cohort_year, $year),
                    'class_room' => $classRoom ? [
                        'id' => $classRoom->id,
                        'name' => $classRoom->name,
                        'grade_level' => $classRoom->grade_level,
                    ] : null,
                ];
            })
            ->values();

        return response()->json([
            'data' => [
                'active_year' => $activeYear,
                'current_class' => $student->classRoom,
                'academic_years' => $items,
            ],
        ]);
    }

    public function completeMaterial(
        Request $request,
        Material $material,
        AcademicYearService $years
    ) {
        $student = $request->user()->student;

        abort_unless(app(AssessmentService::class)->canStudentViewCourse($student, $material->section->course), 403);

        DB::table('material_progress')->updateOrInsert(
            [
                'material_id' => $material->id,
                'student_id' => $student->id,
            ],
            [
                'completed_at' => now(),
            ]
        );

        return response()->json([
            'message' => 'Materi ditandai selesai.',
        ]);
    }

    public function showAssessment(
        Request $request,
        Assessment $assessment,
        AssessmentService $service,
        ExamService $exams
    ) {
        $student = $request->user()->student;

        abort_unless(
            $service->canStudentAccess($student, $assessment),
            403
        );

        $assessment->load('questions.options');

        // Jangan pernah mengirim kunci jawaban kepada siswa.
        foreach ($assessment->questions as $question) {
            $question->options->makeHidden('is_correct');
        }

        $canAttempt = $service->canStudentAttempt($student, $assessment);
        $session = $assessment->is_exam && $canAttempt
            ? $exams->start($student, $assessment)
            : null;

        return response()->json([
            'data' => [
                'assessment' => $assessment,
                'can_attempt' => $canAttempt,
                'exam_session' => $session,
                'remaining_seconds' => $session
                    ? $exams->remainingSeconds($session)
                    : null,
            ],
        ]);
    }

    public function submit(
        Request $request,
        Assessment $assessment,
        AssessmentService $service
    ) {
        $request->validate([
            'answers' => ['nullable', 'array'],
            'files' => ['nullable', 'array'],
            'files.*' => ['file', 'max:51200'],
        ]);

        $submission = $service->submit(
            $request->user()->student,
            $assessment,
            [
                'answers' => $request->input('answers', []),
                'files' => $request->file('files', []),
            ]
        );

        return response()->json([
            'data' => $submission,
        ], 201);
    }

    public function saveAssessmentDraft(Request $request, Assessment $assessment, AssessmentService $service)
    {
        abort_unless($service->canStudentAttempt($request->user()->student, $assessment), 403);
        $data = $request->validate(['answers' => ['required', 'array']]);
        AssessmentDraft::updateOrCreate(
            ['assessment_id' => $assessment->id, 'student_id' => $request->user()->student->id],
            ['answers' => $data['answers']]
        );
        return response()->noContent();
    }

    public function log(Request $request, ExamSession $examSession)
    {
        abort_unless(
            $examSession->student_id === $request->user()->student?->id,
            403
        );

        abort_unless(
            $examSession->status === 'active'
            && now()->lt($examSession->expires_at),
            403,
            'Sesi ujian sudah tidak aktif.'
        );

        $data = $request->validate([
            'event' => ['required', 'string', 'max:100'],
            'detail' => ['nullable', 'string'],
        ]);

        $examSession->logs()->create($data);

        return response()->noContent();
    }

    public function profile(Request $request, AcademicYearService $years)
    {
        $student = $request->user()->student;
        $grade = $years->studentExpectedGrade($student);

        return response()->json([
            'data' => [
                'classes' => ClassRoom::where('grade_level', $grade)
                    ->where('academic_year_id', $years->active()?->id)
                    ->where('is_active', true)->where('is_deleted', false)->get(),
                'questions' => ProfilingQuestion::all(),
                'saved_answers' => DB::table('profiling_answers')
                    ->where('student_id', $student->id)
                    ->pluck('answer_value', 'profiling_question_id'),
                'recommendations' => DB::table('profiling_answers')
                    ->join(
                        'profiling_questions',
                        'profiling_questions.id',
                        '=',
                        'profiling_answers.profiling_question_id'
                    )
                    ->where('student_id', $student->id)
                    ->where('answer_value', '<=', 2)
                    ->pluck('material_keyword'),
            ],
        ]);
    }

    public function updateClass(Request $request, AcademicYearService $years)
    {
        $data = $request->validate([
            'class_room_id' => ['required', 'exists:class_rooms,id'],
        ]);

        $student = $request->user()->student;
        $class = ClassRoom::where('is_active', true)->where('is_deleted', false)->findOrFail($data['class_room_id']);
        abort_unless($class->academic_year_id === $years->active()?->id && $class->grade_level === $years->studentExpectedGrade($student), 422, 'Rombel harus sesuai tingkat dan tahun ajaran aktif.');
        $previousClass = $student->classRoom?->name;
        DB::transaction(function () use ($student, $class, $years, $previousClass) {
            $student->update(['class_room_id' => $class->id]);
            $student->classHistories()->updateOrCreate(
                ['academic_year_id' => $years->active()->id],
                ['class_room_id' => $class->id]
            );
            app(AuditLogger::class)->log('student_class_updated', [
                'module' => 'student_update',
                'description' => 'Memperbarui rombel menjadi '.$class->name
                    .($previousClass ? " (sebelumnya {$previousClass})" : ''),
                'entity' => $student,
                'detail' => ['from' => $previousClass, 'to' => $class->name, 'academic_year_id' => $years->active()->id],
            ]);
        });

        return response()->json([
            'data' => $request->user()->student->fresh('classRoom'),
        ]);
    }

    public function saveProfiling(Request $request)
    {
        $data = $request->validate([
            'answers' => ['required', 'array'],
            'answers.*' => ['integer', 'between:1,5'],
        ]);

        $questionIds = array_map('intval', array_keys($data['answers']));
        $validCount = ProfilingQuestion::whereIn('id', $questionIds)->count();
        if ($validCount !== count(array_unique($questionIds))) {
            throw ValidationException::withMessages(['answers' => ['Terdapat ID pertanyaan profiling yang tidak valid.']]);
        }

        foreach ($data['answers'] as $questionId => $value) {
            DB::table('profiling_answers')->updateOrInsert(
                [
                    'profiling_question_id' => $questionId,
                    'student_id' => $request->user()->student->id,
                ],
                [
                    'answer_value' => $value,
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        }

        return response()->json([
            'message' => 'Profiling tersimpan.',
        ]);
    }
}
