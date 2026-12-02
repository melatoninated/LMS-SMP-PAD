<?php

namespace App\Http\Controllers\Api;

use App\Exports\GradesExport;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\Course;
use App\Models\Material;
use App\Models\Question;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Submission;
use App\Models\TeachingAssignment;
use App\Services\AcademicYearService;
use App\Services\AssessmentService;
use App\Services\AuditLogger;
use App\Services\CourseGroupService;
use App\Services\GradeReportService;
use App\Services\NotificationService;
use App\Services\UploadPolicy;
use App\Support\SchemaColumns;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class TeacherController extends Controller
{
    /** Assessment columns added by the 2026_11_30 migration (ignored until migrated). */
    private const OPTIONAL_ASSESSMENT_COLUMNS = ['target_classes', 'show_explanation_after_submission', 'shuffle_questions', 'shuffle_options'];

    public function dashboard(Request $request)
    {
        $teacher = $request->user()->teacher;
        $yearId = $this->resolveAcademicYearId($request);
        [$activeYear, $activeSemester] = $this->periodFor($yearId);

        // Pending manual grading: submitted / auto-submitted without a final grade
        // (score still null or only a draft), on active courses of this teacher.
        $needGrading = Submission::query()
            ->whereHas('assessment.section.course', function (Builder $q) use ($teacher, $yearId) {
                $q->where('teacher_id', $teacher->id)->where('is_deleted', false);
                $this->scopeAcademicYear($q, $yearId);
            })
            ->whereHas('student', fn (Builder $q) => $q->where('is_deleted', false))
            ->whereIn('status', ['submitted', 'auto_submitted'])
            ->where(fn (Builder $q) => $q->whereNull('score')->orWhere('is_draft_grade', true))
            ->count();

        return response()->json([
            'data' => [
                'courses' => $this->groupTeacherCourses($this->activeTeacherCourses($teacher, $yearId)),
                'scheduled_exams' => $this->teacherExamsQuery($teacher, 'scheduled', true, $yearId),
                'academic_year' => $activeYear,
                'semester' => $activeSemester,
                'selected_academic_year_id' => $yearId,
                'need_grading' => $needGrading,
                'alerts' => [
                    'submissions_need_grading' => $needGrading,
                ],
            ],
            'academic_year' => $activeYear,
            'semester' => $activeSemester,
        ]);
    }

    public function exams(Request $request)
    {
        $data = $request->validate([
            'status' => ['nullable', 'in:scheduled,upcoming,ongoing,ended,all'],
            'published_only' => ['nullable', 'boolean'],
        ]);

        $status = $data['status'] ?? 'scheduled';
        $publishedOnly = array_key_exists('published_only', $data)
            ? (bool) $data['published_only']
            : ($status === 'scheduled');

        return response()->json([
            'data' => $this->teacherExamsQuery(
                $request->user()->teacher,
                $status,
                $publishedOnly,
                $this->resolveAcademicYearId($request)
            ),
        ]);
    }

    public function courses(Request $request)
    {
        $teacher = $request->user()->teacher;
        $yearId = $this->resolveAcademicYearId($request);
        [$activeYear, $activeSemester] = $this->periodFor($yearId);

        return response()->json([
            'data' => $this->groupTeacherCourses($this->activeTeacherCourses($teacher, $yearId)),
            'academic_year' => $activeYear,
            'semester' => $activeSemester,
            'selected_academic_year_id' => $yearId,
        ]);
    }

    /**
     * GET /api/teacher/academic-years — periods available to the teacher.
     */
    public function academicYears(Request $request)
    {
        $teacher = $request->user()->teacher;
        $courseCounts = Course::where('teacher_id', $teacher->id)
            ->where('is_deleted', false)
            ->whereNotNull('academic_year_id')
            ->selectRaw('academic_year_id, COUNT(*) as total')
            ->groupBy('academic_year_id')
            ->pluck('total', 'academic_year_id');

        $years = AcademicYear::where('is_deleted', false)
            ->with(['semesters' => fn ($q) => $q->where('is_deleted', false)->orderBy('semester_number')])
            ->orderByDesc('start_year')
            ->get()
            ->map(fn (AcademicYear $year) => [
                'id' => $year->id,
                'name' => $year->name,
                'start_year' => $year->start_year,
                'is_active' => (bool) $year->is_active,
                'courses_count' => (int) ($courseCounts[$year->id] ?? 0),
                'semesters' => $year->semesters->map(fn (Semester $semester) => [
                    'id' => $semester->id,
                    'name' => $semester->name,
                    'semester_number' => $semester->semester_number,
                    'start_date' => $semester->start_date?->toDateString(),
                    'end_date' => $semester->end_date?->toDateString(),
                    'is_active' => (bool) $semester->is_active,
                ])->values(),
            ])
            ->values();

        $activeYear = $years->firstWhere('is_active', true);
        $activeSemester = $activeYear ? collect($activeYear['semesters'])->firstWhere('is_active', true) : null;

        return response()->json([
            'data' => [
                'active_academic_year_id' => $activeYear['id'] ?? null,
                'active_semester' => $activeSemester,
                'academic_years' => $years,
            ],
        ]);
    }

    /**
     * GET /api/teacher/activities — the teacher's own activity history (audit log).
     */
    public function activities(Request $request)
    {
        $filters = $request->validate([
            'module' => ['nullable', 'string', 'in:'.implode(',', array_keys(AuditLog::MODULES))],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $logs = AuditLog::where('user_id', $request->user()->id)
            ->when(! empty($filters['module']), fn ($q) => $q->where('module', $filters['module']))
            ->when(! empty($filters['date_from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['date_from']))
            ->when(! empty($filters['date_to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['date_to']))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 25);

        return response()->json([
            'data' => collect($logs->items())->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'event' => $log->event,
                'module' => $log->module,
                'module_label' => AuditLog::MODULES[$log->module] ?? $log->module,
                'status' => $log->status,
                'status_label' => AuditLog::STATUSES[$log->status] ?? $log->status,
                'description' => $log->description,
                'entity_type' => $log->entity_type ? class_basename($log->entity_type) : null,
                'entity_id' => $log->entity_id,
                'occurred_at' => $log->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    public function storeCourse(Request $request)
    {
        $data = $request->validate([
            'teaching_assignment_id' => ['required', 'exists:teaching_assignments,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
        ]);
        $assignment = TeachingAssignment::where('is_deleted', false)
            ->where('teacher_id', $request->user()->teacher->id)
            ->with('subject')
            ->findOrFail($data['teaching_assignment_id']);
        // One course per teaching assignment (admin creates it automatically).
        abort_if(
            Course::where('teaching_assignment_id', $assignment->id)->where('is_deleted', false)->exists(),
            422,
            'Course untuk penugasan ini sudah ada.'
        );
        $course = $request->user()->teacher->courses()->create([
            'teaching_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'class_room_id' => $assignment->class_room_id,
            'name' => $assignment->subject->name,
            'description' => $data['description'] ?? null,
            'target_grade' => $assignment->grade_level,
        ]);

        return response()->json([
            'data' => $course,
        ], 201);
    }

    public function showCourse(Course $course, CourseGroupService $groups)
    {
        abort_if($course->is_deleted || ($course->teachingAssignment && $course->teachingAssignment->is_deleted), 404);
        $this->authorize('manage', $course);

        $course->load(
            'classRoom.homeroomTeacher.user',
            'teachingAssignment.subject',
            'academicYear',
            'syllabus',
            'learningObjectives',
            'teachingSchedules.classRoom',
            'sections.materials',
            'sections.assessments.questions.options'
        );

        $siblings = $groups->siblings($course);
        $siblings->loadMissing('classRoom.homeroomTeacher.user');
        $studentCountByCourse = $this->studentCountsByCourse($siblings);

        $materialIds = $course->sections
            ->flatMap(fn ($section) => $section->materials->pluck('id'))
            ->values();

        $totalStudents = $this->studentsForCourse($course)->count();
        $readCounts = $materialIds->isEmpty()
            ? collect()
            : DB::table('material_progress')
                ->whereIn('material_id', $materialIds)
                ->selectRaw('material_id, COUNT(DISTINCT student_id) as total')
                ->groupBy('material_id')
                ->pluck('total', 'material_id');

        $audienceCount = fn (?array $targets) => $groups->audienceCourses($course, $targets)
            ->sum(fn (Course $item) => (int) ($studentCountByCourse[$item->id] ?? 0));

        foreach ($course->sections as $section) {
            foreach ($section->materials as $material) {
                $completed = (int) ($readCounts[$material->id] ?? 0);
                $material->setAttribute('completed_students_count', $completed);
                // Audience = every rombel targeted by the material (grouped courses).
                $material->setAttribute('total_students_count', $audienceCount($groups->materialTargets($material)));
            }
            foreach ($section->assessments as $assessment) {
                $assessment->setAttribute('audience_students_count', $audienceCount($groups->assessmentTargets($assessment)));
                $assessment->setAttribute('audience_class_room_names', $groups->audienceCourses($course, $groups->assessmentTargets($assessment))
                    ->map(fn (Course $item) => $item->classRoom?->name)->filter()->values()->all());
            }
        }

        $classRooms = $siblings->map(fn (Course $item) => $item->classRoom)->filter()->values();
        $courseClasses = $siblings->map(fn (Course $item) => [
            'course_id' => $item->id,
            'class_room_id' => $item->class_room_id,
            'class_room_name' => $item->classRoom?->name,
            'room_name' => $item->classRoom?->room_name,
            'homeroom_teacher' => $item->classRoom?->homeroomTeacher ? [
                'id' => $item->classRoom->homeroomTeacher->user?->id,
                'teacher_id' => $item->classRoom->homeroomTeacher->id,
                'name' => $item->classRoom->homeroomTeacher->user?->name,
                'employee_no' => $item->classRoom->homeroomTeacher->employee_no,
                'nip' => $item->classRoom->homeroomTeacher->employee_no,
            ] : null,
            'students_count' => (int) ($studentCountByCourse[$item->id] ?? 0),
        ])->values();

        $payload = array_merge($course->toArray(), [
            'students_count' => (int) $courseClasses->sum('students_count'),
            'total_students_count' => $totalStudents,
            'course_ids' => $siblings->pluck('id')->values()->all(),
            'class_room_ids' => $classRooms->pluck('id')->values()->all(),
            'class_rooms' => $classRooms->all(),
            'class_room_names' => $classRooms->pluck('name')->implode(', '),
            'course_classes' => $courseClasses->all(),
        ]);

        return response()->json([
            'data' => $payload,
        ]);
    }

    public function updateCourse(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        // Courses created from an admin teaching assignment keep the subject
        // name so the teacher portal stays aligned with "Penugasan Guru".
        $subjectName = $course->teachingAssignment?->subject?->name;
        if ($subjectName !== null) {
            $data['name'] = $subjectName;
        }

        $course->update($data);

        return response()->json([
            'data' => $course->fresh(),
        ]);
    }

    public function destroyCourse(Course $course)
    {
        $this->authorize('manage', $course);

        $course->update(['is_deleted' => true, 'is_active' => false]);

        return response()->noContent();
    }

    public function storeSection(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $section = $course->sections()->create(
            $request->validate([
                'title' => ['required', 'string', 'max:255'],
            ]) + [
                'position' => $course->sections()->count() + 1,
            ]
        );

        return response()->json([
            'data' => $section,
        ], 201);
    }

    public function updateSection(Request $request, Section $section)
    {
        $this->authorize('manage', $section->course);

        $section->update(
            $request->validate([
                'title' => ['required', 'string', 'max:255'],
                'position' => ['sometimes', 'integer', 'min:1'],
            ])
        );

        return response()->json(['data' => $section->fresh()]);
    }

    public function destroySection(Section $section)
    {
        $this->authorize('manage', $section->course);
        $section->delete();

        return response()->noContent();
    }

    public function storeMaterial(Request $request, Section $section, UploadPolicy $uploads)
    {
        $this->authorize('manage', $section->course);

        $data = $this->validatedMaterialPayload($request, $uploads);

        $material = Material::create($data + [
            'section_id' => $section->id,
        ]);

        return response()->json([
            'data' => $material->fresh(),
        ], 201);
    }

    public function updateMaterial(Request $request, Material $material, UploadPolicy $uploads)
    {
        $this->authorize('manage', $material->section->course);

        $previousFile = $material->file_path;
        $data = $this->validatedMaterialPayload($request, $uploads, $material);
        $material->update($data);

        if ($previousFile && $previousFile !== $material->file_path) {
            $this->deleteStoredFileIfUnused($previousFile);
        }

        return response()->json(['data' => $material->fresh()]);
    }

    public function destroyMaterial(Material $material)
    {
        $this->authorize('manage', $material->section->course);
        $material->delete();

        return response()->noContent();
    }

    public function storeAssessment(Request $request, Section $section)
    {
        $this->authorize('manage', $section->course);

        $data = $this->validatedAssessmentPayload($request);
        $questions = $this->validatedBulkQuestions($request);
        $isExam = $request->boolean('is_exam');

        $assessment = DB::transaction(function () use ($section, $data, $questions, $isExam) {
            $assessment = $section->assessments()->create($data + [
                'is_exam' => $isExam,
                'maximum_attempt' => $data['maximum_attempt'] ?? 1,
            ]);

            if ($questions !== null) {
                $this->syncAssessmentQuestions($assessment, $questions);
            }

            return $assessment;
        });

        // Students are notified only after the assessment and all its questions are committed.
        if ($assessment->is_published) {
            app(NotificationService::class)->notifyNewAssignment($assessment->fresh(), $request->user());
        }

        return response()->json([
            'data' => $questions !== null ? $assessment->fresh('questions.options') : $assessment->fresh(),
        ], 201);
    }

    public function updateAssessment(Request $request, Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $data = $this->validatedAssessmentPayload($request, false);
        $questions = $this->validatedBulkQuestions($request);
        $wasPublished = (bool) $assessment->is_published;

        DB::transaction(function () use ($assessment, $data, $questions, $request) {
            $assessment->update($data + [
                'is_exam' => $request->has('is_exam') ? $request->boolean('is_exam') : $assessment->is_exam,
                'maximum_attempt' => $data['maximum_attempt'] ?? $assessment->maximum_attempt,
            ]);

            if ($questions !== null) {
                $this->syncAssessmentQuestions($assessment, $questions, true);
            }
        });

        if ($wasPublished !== (bool) $data['is_published']) {
            $course = $assessment->loadMissing('section.course')->section?->course?->name;
            app(AuditLogger::class)->log($data['is_published'] ? 'assessment_published' : 'assessment_unpublished', [
                'module' => 'assessment',
                'description' => ($data['is_published'] ? 'Mempublikasikan' : 'Membatalkan publikasi').' asesmen '
                    .trim($assessment->title.($course ? " {$course}" : '')),
                'entity' => $assessment,
            ]);

            if (! $wasPublished && (bool) $data['is_published']) {
                app(NotificationService::class)->notifyNewAssignment($assessment->fresh(), $request->user());
            }
        }

        return response()->json([
            'data' => $questions !== null ? $assessment->fresh('questions.options') : $assessment->fresh(),
        ]);
    }

    public function destroyAssessment(Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);
        $assessment->delete();

        return response()->noContent();
    }

    public function storeQuestion(Request $request, Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $data = $this->validatedQuestionPayload($request->all());

        $question = DB::transaction(fn () => $this->createQuestion($assessment, $data));

        return response()->json([
            'data' => $question->load('options'),
        ], 201);
    }

    public function updateQuestion(Request $request, Question $question)
    {
        $this->authorize('manage', $question->assessment->section->course);

        $data = $this->validatedQuestionPayload($request->all());

        DB::transaction(fn () => $this->updateQuestionRecord($question, $data));

        return response()->json(['data' => $question->fresh('options')]);
    }

    public function destroyQuestion(Question $question)
    {
        $this->authorize('manage', $question->assessment->section->course);
        $question->delete();

        return response()->noContent();
    }

    public function courseProgress(Course $course, CourseGroupService $groups)
    {
        $this->authorize('manage', $course);

        // Content visible in this rombel: own content + grouped content of sibling
        // rombel courses that targets this rombel (drafts excluded).
        $materialIds = $groups->visibleMaterials($course)->keys()->values();
        $assessmentIds = $groups->visibleAssessments($course)->keys()->values();

        $students = $this->studentsForCourse($course);

        $completedCounts = $materialIds->isEmpty()
            ? collect()
            : DB::table('material_progress')
                ->whereIn('material_id', $materialIds)
                ->whereIn('student_id', $students->pluck('id'))
                ->selectRaw('student_id, COUNT(*) as total')
                ->groupBy('student_id')
                ->pluck('total', 'student_id');

        $submissionStats = $assessmentIds->isEmpty()
            ? collect()
            : Submission::whereIn('assessment_id', $assessmentIds)
                ->whereIn('student_id', $students->pluck('id'))
                ->whereIn('status', ['submitted', 'graded', 'auto_submitted'])
                ->get()
                ->groupBy('student_id');

        $totalMaterials = $materialIds->count();
        $totalAssessments = $assessmentIds->count();

        return response()->json([
            'data' => [
                'course_id' => $course->id,
                'course_name' => $course->name,
                'materials_total' => $totalMaterials,
                'assessments_total' => $totalAssessments,
                'students' => $students->map(function (Student $student) use ($completedCounts, $submissionStats, $totalMaterials, $totalAssessments) {
                    $completed = (int) ($completedCounts[$student->id] ?? 0);
                    $studentSubmissions = $submissionStats->get($student->id, collect());
                    // Unique assessments (multiple attempts on one assessment count once).
                    $submittedAssessments = $studentSubmissions->pluck('assessment_id')->unique()->count();
                    $gradedAssessments = $studentSubmissions
                        ->filter(fn (Submission $s) => $s->status === 'graded' && ! $s->is_draft_grade)
                        ->pluck('assessment_id')
                        ->unique()
                        ->count();

                    return [
                        'student_id' => $student->id,
                        'name' => $student->user?->name,
                        'nisn' => $student->nisn,
                        'class_room' => $student->classRoom?->name,
                        'materials_completed' => $completed,
                        'progress_percent' => $totalMaterials === 0 ? 0 : round($completed / $totalMaterials * 100, 2),
                        'submissions_count' => $submittedAssessments,
                        'attempts_count' => $studentSubmissions->count(),
                        'graded_count' => $gradedAssessments,
                        'assessment_progress_percent' => $totalAssessments === 0 ? 0 : round($submittedAssessments / $totalAssessments * 100, 2),
                    ];
                })->values(),
            ],
        ]);
    }

    public function submissions(Request $request, GradeReportService $reports)
    {
        $teacher = $request->user()->teacher;
        $filters = $reports->validateFilters($request);

        $submissions = $reports->query($filters, $teacher)
            ->with('assessment.questions.options')
            ->get()
            ->each(function (Submission $submission) use ($reports) {
                $score = $submission->score !== null ? (float) $submission->score : null;
                $kktp = $submission->assessment?->passing_score !== null ? (float) $submission->assessment->passing_score : null;
                $submission->setAttribute('kktp_status', $reports->resolveKktpStatus($score, $kktp));
            });

        return response()->json([
            'data' => $submissions,
        ]);
    }

    public function gradeReport(Request $request, GradeReportService $reports)
    {
        $filters = $reports->validateFilters($request);

        return response()->json([
            'data' => $reports->buildReport($filters, $request->user()->teacher),
        ]);
    }

    public function exportGrades(Request $request, GradeReportService $reports)
    {
        $filters = $reports->validateFilters($request);

        return Excel::download(
            new GradesExport($request->user()->teacher, $filters),
            'rekap_nilai.xlsx'
        );
    }

    public function grade(
        Request $request,
        Submission $submission,
        AssessmentService $service
    ) {
        $this->authorize('view', $submission);

        $data = $request->validate([
            'score' => ['required', 'numeric', 'between:0,100'],
            'feedback' => ['nullable', 'string'],
            'is_draft' => ['sometimes', 'boolean'],
            'rubric_scores' => ['nullable', 'array'],
            'rubric_scores.*.question_id' => ['nullable', 'integer'],
            'rubric_scores.*.criteria' => ['nullable', 'string', 'max:255'],
            'rubric_scores.*.score' => ['nullable', 'numeric', 'min:0'],
            'rubric_scores.*.max_score' => ['nullable', 'numeric', 'min:0'],
            'rubric_scores.*.comment' => ['nullable', 'string'],
        ]);

        $submission->loadMissing('assessment.questions');
        $questions = $submission->assessment->questions->keyBy('id');

        $maximumScore = (float) $questions->sum('points');

        if ($maximumScore > 0 && (float) $data['score'] > min(100, $maximumScore)) {
            throw ValidationException::withMessages([
                'score' => [
                    'Nilai tidak boleh melebihi 100 atau total poin soal.',
                ],
            ]);
        }

        foreach ($data['rubric_scores'] ?? [] as $index => $item) {
            $question = isset($item['question_id']) ? $questions->get((int) $item['question_id']) : null;
            if (! empty($item['question_id']) && ! $question) {
                throw ValidationException::withMessages([
                    "rubric_scores.{$index}.question_id" => ['Soal tidak termasuk dalam asesmen ini.'],
                ]);
            }
            if ($question && isset($item['score']) && (float) $item['score'] > (float) $question->points) {
                throw ValidationException::withMessages([
                    "rubric_scores.{$index}.score" => ["Skor soal tidak boleh melebihi bobot soal ({$question->points})."],
                ]);
            }
        }

        $service->manualGrade(
            $submission,
            (float) $data['score'],
            $data['feedback'] ?? null,
            array_key_exists('rubric_scores', $data) ? $data['rubric_scores'] : null,
            (bool) ($data['is_draft'] ?? false)
        );

        return response()->json([
            'data' => $submission->fresh('answers'),
        ]);
    }

    // ─── Validation & persistence helpers ───────────────────────

    private function validatedMaterialPayload(Request $request, UploadPolicy $uploads, ?Material $existing = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['required', 'in:text,pdf,video,audio,file'],
            'body' => ['nullable', 'string'],
            'file_path' => ['nullable', 'string', 'max:2048'],
            'file' => ['nullable', 'file', 'max:51200'],
            'remove_file' => ['sometimes', 'boolean'],
            'target_grade' => ['required', 'integer', 'in:7,8,9'],
            'target_classes' => ['nullable', 'array'],
            'target_classes.*' => ['nullable', 'string', 'max:50'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $removeFile = (bool) ($data['remove_file'] ?? false);

        if ($request->hasFile('file')) {
            $category = $uploads->validate($request->file('file'));
            if (($data['type'] === 'pdf' && $category !== 'pdf')
                || ($data['type'] === 'audio' && $category !== 'audio')
                || ($data['type'] === 'video' && $category !== 'video')) {
                throw ValidationException::withMessages(['file' => ['Jenis file tidak sesuai dengan tipe materi.']]);
            }
            $data['file_path'] = $request->file('file')->store('materials', 'public');
        } elseif ($existing !== null && empty($data['file_path'])) {
            // Edit without a new file: a text material (or explicit remove_file)
            // drops the old attachment; otherwise the existing file is kept.
            $data['file_path'] = ($data['type'] === 'text' || $removeFile) ? null : $existing->file_path;
        }

        if ($data['type'] !== 'text' && empty($data['file_path'])) {
            throw ValidationException::withMessages(['file' => ['Materi non-teks wajib memiliki file atau URL file.']]);
        }

        if (isset($data['target_classes'])) {
            $data['target_classes'] = collect($data['target_classes'])
                ->filter(fn ($value) => is_string($value) && trim($value) !== '')
                ->map(fn (string $value) => trim($value))
                ->unique()
                ->values()
                ->all();
        }

        // PUT is a full replacement (the teacher UI omits empty multipart fields),
        // so optional fields that are not sent are cleared. PATCH stays partial.
        if ($existing !== null && $request->isMethod('PUT')) {
            foreach (['description', 'body', 'target_classes'] as $field) {
                if (! array_key_exists($field, $data)) {
                    $data[$field] = null;
                }
            }
        }

        unset($data['file'], $data['remove_file']);

        return SchemaColumns::filter('materials', $data, ['is_published']);
    }

    private function deleteStoredFileIfUnused(string $path): void
    {
        if (preg_match('/^https?:\/\//i', $path) || ! str_starts_with($path, 'materials/')) {
            return;
        }

        if (Material::where('file_path', $path)->exists()) {
            return;
        }

        try {
            Storage::disk('public')->delete($path);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function validatedAssessmentPayload(Request $request, bool $requireFutureEnd = true): array
    {
        $endAtRules = ['required', 'date'];
        if ($requireFutureEnd) {
            $endAtRules[] = 'after:now';
        }
        if ($request->filled('start_at')) {
            $endAtRules[] = 'after:start_at';
        }

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'assessment_type' => ['required', 'in:practice,midterm,final,daily_exam'],
            'target_grade' => ['required', 'integer', 'in:7,8,9'],
            'target_classes' => ['nullable', 'array'],
            'target_classes.*' => ['nullable', 'string', 'max:50'],
            'is_exam' => ['nullable', 'boolean'],
            'is_published' => ['required', 'boolean'],
            'require_fullscreen' => ['sometimes', 'boolean'],
            'anti_copy_paste' => ['sometimes', 'boolean'],
            'show_explanation_after_submission' => ['sometimes', 'boolean'],
            'shuffle_questions' => ['sometimes', 'boolean'],
            'shuffle_options' => ['sometimes', 'boolean'],
            'allow_late_submission' => ['sometimes', 'boolean'],
            'late_penalty_per_day' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'start_at' => ['nullable', 'date'],
            'end_at' => $endAtRules,
            'maximum_attempt' => ['nullable', 'integer', 'min:1'],
            'passing_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'grades_published' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('target_classes', $data)) {
            $data['target_classes'] = $data['target_classes'] === null ? null : collect($data['target_classes'])
                ->filter(fn ($value) => is_string($value) && trim($value) !== '')
                ->map(fn (string $value) => trim($value))
                ->unique()
                ->values()
                ->all();
        }

        // late_penalty_per_day column is NOT NULL.
        if (array_key_exists('late_penalty_per_day', $data) && $data['late_penalty_per_day'] === null) {
            unset($data['late_penalty_per_day']);
        }

        return SchemaColumns::filter('assessments', $data, self::OPTIONAL_ASSESSMENT_COLUMNS);
    }

    /**
     * Optional `questions` array on store/update assessment (atomic save).
     * Returns null when the request does not contain `questions`.
     */
    private function validatedBulkQuestions(Request $request): ?array
    {
        if (! $request->has('questions')) {
            return null;
        }

        $questions = $request->input('questions');
        if (! is_array($questions)) {
            throw ValidationException::withMessages(['questions' => ['Daftar soal harus berupa array.']]);
        }

        return collect(array_values($questions))
            ->map(function ($question, int $index) {
                try {
                    $data = $this->validatedQuestionPayload(is_array($question) ? $question : [], true);
                } catch (ValidationException $e) {
                    $messages = collect($e->errors())
                        ->mapWithKeys(fn ($errors, $key) => ["questions.{$index}.{$key}" => $errors])
                        ->all();
                    throw ValidationException::withMessages($messages);
                }

                $data['position'] = $data['position'] ?? ($index + 1);

                return $data;
            })
            ->all();
    }

    private function validatedQuestionPayload(array $input, bool $allowId = false): array
    {
        $rules = [
            'type' => ['required', 'in:multiple_choice,true_false,essay,file_upload'],
            'prompt' => ['required', 'string'],
            'points' => ['required', 'numeric', 'min:0', 'max:100'],
            'correct_answer' => ['nullable', 'string'],
            'explanation' => ['nullable', 'string'],
            'position' => ['sometimes', 'integer', 'min:1'],
            'options' => ['nullable', 'array'],
            'options.*.id' => ['sometimes', 'nullable', 'integer'],
            'options.*.text' => ['required_with:options', 'string'],
            'options.*.is_correct' => ['sometimes', 'boolean'],
        ];
        if ($allowId) {
            $rules['id'] = ['sometimes', 'nullable', 'integer'];
        }

        $data = Validator::make($input, $rules)->validate();

        if ($data['type'] === 'multiple_choice') {
            $correctOptions = collect($data['options'] ?? [])->filter(fn (array $option) => (bool) ($option['is_correct'] ?? false));
            if (count($data['options'] ?? []) < 2 || $correctOptions->count() !== 1) {
                throw ValidationException::withMessages(['options' => ['Pilihan ganda wajib memiliki minimal dua opsi dan tepat satu jawaban benar.']]);
            }
        }

        if ($data['type'] === 'true_false' && ! in_array(strtolower((string) ($data['correct_answer'] ?? '')), ['true', 'false'], true)) {
            throw ValidationException::withMessages(['correct_answer' => ['Kunci jawaban benar/salah wajib true atau false.']]);
        }

        return $data;
    }

    private function questionAttributes(array $data): array
    {
        $attributes = [
            'type' => $data['type'],
            'prompt' => $data['prompt'],
            'points' => $data['points'],
            'correct_answer' => $data['correct_answer'] ?? null,
        ];

        if (array_key_exists('explanation', $data)) {
            $attributes['explanation'] = $data['explanation'];
        }

        return SchemaColumns::filter('questions', $attributes, ['explanation']);
    }

    private function createQuestion(Assessment $assessment, array $data): Question
    {
        $question = $assessment->questions()->create($this->questionAttributes($data) + [
            'position' => $data['position'] ?? ($assessment->questions()->count() + 1),
        ]);

        $this->syncQuestionOptions($question, $data);

        return $question;
    }

    private function updateQuestionRecord(Question $question, array $data): void
    {
        $payload = $this->questionAttributes($data);
        if (array_key_exists('position', $data)) {
            $payload['position'] = $data['position'];
        }
        $question->update($payload);

        $this->syncQuestionOptions($question, $data);
    }

    /**
     * Create/update/delete the questions of an assessment from a bulk payload.
     * Questions with a known `id` are updated in place; others are created.
     * With $removeMissing, existing questions absent from the payload are deleted.
     */
    private function syncAssessmentQuestions(Assessment $assessment, array $questions, bool $removeMissing = false): void
    {
        $existing = $assessment->questions()->get()->keyBy('id');
        $keptIds = [];

        foreach ($questions as $data) {
            $id = isset($data['id']) ? (int) $data['id'] : null;
            if ($id !== null && $existing->has($id)) {
                $this->updateQuestionRecord($existing->get($id), $data);
                $keptIds[] = $id;
            } else {
                $keptIds[] = $this->createQuestion($assessment, $data)->id;
            }
        }

        if ($removeMissing) {
            $assessment->questions()->whereNotIn('id', $keptIds)->get()->each->delete();
        }
    }

    /**
     * Keep question_options IDs stable on edit (answers store the selected option
     * ID). Options are matched by `options[].id` when given, otherwise by order;
     * only options that were really removed are deleted.
     */
    private function syncQuestionOptions(Question $question, array $data): void
    {
        $existing = $question->options()->orderBy('id')->get();

        if ($data['type'] !== 'multiple_choice') {
            if ($existing->isNotEmpty()) {
                $question->options()->delete();
            }

            return;
        }

        $incoming = array_values($data['options'] ?? []);
        $claimed = [];

        // First pass: explicit IDs.
        $targets = [];
        foreach ($incoming as $index => $option) {
            $id = isset($option['id']) ? (int) $option['id'] : null;
            if ($id !== null && $existing->contains('id', $id) && ! in_array($id, $claimed, true)) {
                $targets[$index] = $existing->firstWhere('id', $id);
                $claimed[] = $id;
            }
        }

        // Second pass: positional matching against unclaimed existing options.
        $unclaimed = $existing->reject(fn ($option) => in_array($option->id, $claimed, true))->values();
        foreach ($incoming as $index => $option) {
            if (isset($targets[$index])) {
                continue;
            }
            $match = $unclaimed->shift();
            if ($match !== null) {
                $targets[$index] = $match;
                $claimed[] = $match->id;
            }
        }

        $keepIds = [];
        foreach ($incoming as $index => $option) {
            $attributes = [
                'option_text' => $option['text'],
                'is_correct' => (bool) ($option['is_correct'] ?? false),
            ];

            if (isset($targets[$index])) {
                $targets[$index]->update($attributes);
                $keepIds[] = $targets[$index]->id;
            } else {
                $keepIds[] = $question->options()->create($attributes)->id;
            }
        }

        // Only options that were really removed by the teacher are deleted.
        $question->options()->whereNotIn('id', $keepIds)->delete();
    }

    // ─── Query helpers ───────────────────────────────────────────

    /**
     * Academic year used to scope teacher data: `?academic_year_id=` when given,
     * otherwise the active academic year (null = no scoping, e.g. none active).
     */
    /**
     * Academic year + semester shown in the period badges: the semester picked
     * in the selector when it belongs to the resolved year, otherwise that
     * year's active (or first) semester.
     *
     * @return array{0: ?AcademicYear, 1: ?Semester}
     */
    private function periodFor(?int $yearId): array
    {
        $years = app(AcademicYearService::class);
        $year = $yearId !== null
            ? AcademicYear::where('is_deleted', false)->find($yearId)
            : $years->active();

        $semester = $years->selectedSemester();
        if ($year !== null && $semester?->academic_year_id !== $year->id) {
            $semester = Semester::where('academic_year_id', $year->id)
                ->where('is_deleted', false)
                ->orderByDesc('is_active')
                ->orderBy('semester_number')
                ->first();
        }

        return [$year, $semester?->load('academicYear:id,name,start_year')];
    }

    private function resolveAcademicYearId(Request $request): ?int
    {
        $data = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
        ]);

        if (! empty($data['academic_year_id'])) {
            return (int) $data['academic_year_id'];
        }

        // Follow the semester picked in the period selector (falls back to the
        // active semester / active year).
        return app(AcademicYearService::class)->selectedYearId($request);
    }

    /**
     * Restrict a courses query to an academic year. Legacy courses without an
     * academic year stay visible.
     */
    private function scopeAcademicYear($query, ?int $yearId): void
    {
        if ($yearId === null) {
            return;
        }

        $query->where(fn ($q) => $q->where('academic_year_id', $yearId)->orWhereNull('academic_year_id'));
    }

    private function activeTeacherCourses($teacher, ?int $yearId = null)
    {
        $query = $teacher->courses()
            ->where('is_deleted', false)
            ->where(function ($query) {
                $query->whereNull('teaching_assignment_id')
                    ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
            });

        $this->scopeAcademicYear($query, $yearId);

        return $query
            ->with([
                'classRoom.homeroomTeacher.user',
                'teachingAssignment.subject',
                'academicYear',
                'teachingSchedules',
                'sections.materials:id,section_id,updated_at',
                'sections.assessments:id,section_id,updated_at',
            ])
            ->withCount('students')
            ->get();
    }

    private function studentsForCourse(Course $course)
    {
        return app(CourseGroupService::class)->studentsForCourse($course);
    }

    /**
     * Student count per course: max(rombel members, explicit enrolments).
     *
     * @return array<int, int>
     */
    private function studentCountsByCourse(\Illuminate\Support\Collection $courses): array
    {
        $classRoomIds = $courses->pluck('class_room_id')->filter()->unique()->values();
        $byClass = $classRoomIds->isEmpty()
            ? collect()
            : Student::where('is_deleted', false)
                ->whereIn('class_room_id', $classRoomIds)
                ->selectRaw('class_room_id, COUNT(*) as total')
                ->groupBy('class_room_id')
                ->pluck('total', 'class_room_id');

        $pivot = Course::whereIn('id', $courses->pluck('id'))->withCount('students')->pluck('students_count', 'id');

        $counts = [];
        foreach ($courses as $course) {
            $enrolled = (int) ($pivot[$course->id] ?? 0);
            $counts[$course->id] = $course->class_room_id !== null
                ? max((int) ($byClass[$course->class_room_id] ?? 0), $enrolled)
                : $enrolled;
        }

        return $counts;
    }

    private function groupTeacherCourses(\Illuminate\Support\Collection $courses): array
    {
        $allMaterialIds = $courses
            ->flatMap(fn (Course $course) => $course->sections->flatMap(fn ($section) => $section->materials->pluck('id')))
            ->unique()
            ->values();

        $progressByMaterial = $allMaterialIds->isEmpty()
            ? collect()
            : DB::table('material_progress')
                ->whereIn('material_id', $allMaterialIds)
                ->selectRaw('material_id, COUNT(DISTINCT student_id) as total')
                ->groupBy('material_id')
                ->pluck('total', 'material_id');

        $classRoomIds = $courses->pluck('class_room_id')->filter()->unique()->values();
        $studentCountByClass = $classRoomIds->isEmpty()
            ? collect()
            : Student::where('is_deleted', false)
                ->whereIn('class_room_id', $classRoomIds)
                ->selectRaw('class_room_id, COUNT(*) as total')
                ->groupBy('class_room_id')
                ->pluck('total', 'class_room_id');

        return $courses
            ->groupBy(function (Course $course) {
                $subjectId = $course->teachingAssignment?->subject_id;
                if ($subjectId !== null) {
                    return "{$course->teacher_id}-{$subjectId}-{$course->academic_year_id}-{$course->target_grade}";
                }

                return "course-{$course->id}";
            })
            ->map(function (\Illuminate\Support\Collection $group) use ($progressByMaterial, $studentCountByClass) {
                $sorted = $group->sortBy(fn (Course $item) => $item->classRoom?->name ?? '')->values();
                /** @var Course $primary */
                $primary = $sorted->first();
                $classRooms = $sorted->map(fn (Course $item) => $item->classRoom)->filter()->values();

                $materialIds = $sorted
                    ->flatMap(fn (Course $item) => $item->sections->flatMap(fn ($s) => $s->materials->pluck('id')))
                    ->unique()
                    ->values();

                $totalStudents = $sorted->sum(function (Course $item) use ($studentCountByClass) {
                    if ($item->class_room_id !== null) {
                        return max((int) ($studentCountByClass[$item->class_room_id] ?? 0), (int) ($item->students_count ?? 0));
                    }

                    return (int) ($item->students_count ?? 0);
                });

                $materialsCount = $materialIds->count();
                $completedPairs = $materialIds->sum(fn ($id) => (int) ($progressByMaterial[$id] ?? 0));
                $maxPairs = $materialsCount * $totalStudents;
                $materialProgressPercent = $maxPairs > 0
                    ? min(100, round(($completedPairs / $maxPairs) * 100, 1))
                    : 0;

                $timestamps = collect();
                foreach ($sorted as $item) {
                    if ($item->updated_at) {
                        $timestamps->push($item->updated_at);
                    }
                    foreach ($item->sections as $section) {
                        if ($section->updated_at) {
                            $timestamps->push($section->updated_at);
                        }
                        foreach ($section->materials as $m) {
                            if ($m->updated_at) {
                                $timestamps->push($m->updated_at);
                            }
                        }
                        foreach ($section->assessments as $a) {
                            if ($a->updated_at) {
                                $timestamps->push($a->updated_at);
                            }
                        }
                    }
                }
                $lastUpdatedAt = $timestamps->max();

                $schedules = $sorted->flatMap(fn (Course $item) => $item->teachingSchedules)->values();

                $base = $primary->toArray();
                unset($base['sections']);

                return array_merge($base, [
                    'course_ids' => $sorted->pluck('id')->values()->all(),
                    'class_room_ids' => $classRooms->pluck('id')->values()->all(),
                    'class_rooms' => $classRooms->all(),
                    'class_room_names' => $classRooms->pluck('name')->implode(', '),
                    'students_count' => (int) $totalStudents,
                    'materials_count' => $materialsCount,
                    'material_progress_percent' => $materialProgressPercent,
                    'last_updated_at' => $lastUpdatedAt?->toIso8601String(),
                    'teaching_schedules' => $schedules->all(),
                    'course_classes' => $sorted->map(fn (Course $item) => [
                        'course_id' => $item->id,
                        'class_room_id' => $item->class_room_id,
                        'class_room_name' => $item->classRoom?->name,
                        'room_name' => $item->classRoom?->room_name,
                        'homeroom_teacher' => $item->classRoom?->homeroomTeacher ? [
                            'id' => $item->classRoom->homeroomTeacher->user?->id,
                            'teacher_id' => $item->classRoom->homeroomTeacher->id,
                            'name' => $item->classRoom->homeroomTeacher->user?->name,
                            'employee_no' => $item->classRoom->homeroomTeacher->employee_no,
                            'nip' => $item->classRoom->homeroomTeacher->employee_no,
                        ] : null,
                        'students_count' => $item->class_room_id !== null
                            ? max((int) ($studentCountByClass[$item->class_room_id] ?? 0), (int) ($item->students_count ?? 0))
                            : (int) ($item->students_count ?? 0),
                    ])->values()->all(),
                ]);
            })
            ->values()
            ->all();
    }

    private function teacherExamsQuery($teacher, string $status = 'scheduled', bool $publishedOnly = false, ?int $yearId = null): array
    {
        $now = now();

        $query = Assessment::query()
            ->where(function ($q) {
                $q->where('is_exam', true)
                    ->orWhereIn('assessment_type', ['midterm', 'final', 'daily_exam']);
            })
            ->whereHas('section.course', function ($q) use ($teacher, $yearId) {
                $q->where('teacher_id', $teacher->id)
                    ->where('is_deleted', false)
                    ->where(function ($taQuery) {
                        $taQuery->whereNull('teaching_assignment_id')
                            ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
                    });
                $this->scopeAcademicYear($q, $yearId);
            })
            ->with([
                'section:id,course_id,title',
                'section.course:id,teacher_id,teaching_assignment_id,academic_year_id,class_room_id,name,target_grade',
                'section.course.classRoom:id,name,grade_level',
                'section.course.teachingAssignment:id,subject_id',
                'section.course.teachingAssignment.subject:id,code,name',
            ])
            ->withCount('questions');

        if ($publishedOnly) {
            $query->where('is_published', true);
        }

        if ($status === 'scheduled') {
            $query->where(function ($q) use ($now) {
                $q->whereNull('end_at')->orWhere('end_at', '>=', $now);
            });
        } elseif ($status === 'upcoming') {
            $query->whereNotNull('start_at')->where('start_at', '>', $now);
        } elseif ($status === 'ongoing') {
            $query->where(function ($q) use ($now) {
                $q->whereNull('start_at')->orWhere('start_at', '<=', $now);
            })->where(function ($q) use ($now) {
                $q->whereNull('end_at')->orWhere('end_at', '>=', $now);
            });
        } elseif ($status === 'ended') {
            $query->whereNotNull('end_at')->where('end_at', '<', $now);
        }

        $groups = app(CourseGroupService::class);

        return $query
            ->orderByRaw('COALESCE(start_at, end_at) ASC')
            ->get()
            ->map(function (Assessment $assessment) use ($now, $groups) {
                $course = $assessment->section?->course;
                $classRoom = $course?->classRoom;
                $subject = $course?->teachingAssignment?->subject;

                if (! $assessment->is_published) {
                    $examStatus = 'draft';
                    $statusLabel = 'Draft';
                } elseif ($assessment->end_at && $assessment->end_at->lt($now)) {
                    $examStatus = 'ended';
                    $statusLabel = 'Selesai';
                } elseif ($assessment->start_at && $assessment->start_at->gt($now)) {
                    $examStatus = 'upcoming';
                    $statusLabel = 'Terjadwal';
                } else {
                    $examStatus = 'ongoing';
                    $statusLabel = 'Berlangsung';
                }

                // Grouped content may target several rombel.
                $audienceRooms = $course
                    ? $groups->audienceCourses($course, $groups->assessmentTargets($assessment))
                        ->map(fn (Course $item) => $item->classRoom)
                        ->filter()
                        ->values()
                    : collect();
                if ($audienceRooms->isEmpty() && $classRoom) {
                    $audienceRooms = collect([$classRoom]);
                }
                $classRooms = $audienceRooms->map(fn ($room) => $room->only(['id', 'name', 'grade_level']))->values()->all();

                return [
                    'id' => $assessment->id,
                    'title' => $assessment->title,
                    'description' => $assessment->description,
                    'assessment_type' => $assessment->assessment_type,
                    'is_exam' => (bool) $assessment->is_exam,
                    'is_published' => (bool) $assessment->is_published,
                    'target_grade' => $assessment->target_grade,
                    'duration_minutes' => $assessment->duration_minutes,
                    'start_at' => $assessment->start_at?->toIso8601String(),
                    'end_at' => $assessment->end_at?->toIso8601String(),
                    'status' => $examStatus,
                    'status_label' => $statusLabel,
                    'questions_count' => (int) ($assessment->questions_count ?? 0),
                    'course_id' => $course?->id,
                    'course_name' => $course?->name,
                    'section_id' => $assessment->section_id,
                    'section_title' => $assessment->section?->title,
                    'subject' => $subject?->only(['id', 'code', 'name']),
                    'class_room' => $classRoom?->only(['id', 'name', 'grade_level']),
                    'class_rooms' => $classRooms,
                    'class_room_names' => collect($classRooms)->pluck('name')->implode(', '),
                ];
            })
            ->values()
            ->all();
    }
}
