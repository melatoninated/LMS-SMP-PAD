<?php

namespace App\Http\Controllers\Api;

use App\Exports\GradeLedgerExport;
use App\Exports\TeacherSchedulesExport;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Answer;
use App\Models\Assessment;
use App\Models\ClassAgenda;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\CourseSyllabus;
use App\Models\GradeLedgerEntry;
use App\Models\LearningObjective;
use App\Models\NotificationLog;
use App\Models\Student;
use App\Models\Submission;
use App\Models\Teacher;
use App\Models\TeachingSchedule;
use App\Models\UserNotification;
use App\Services\AcademicYearService;
use App\Services\CourseGroupService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class TeacherFeatureController extends Controller
{
    private const DAY_NAMES = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    /** HH:MM or HH:MM:SS (24h). */
    private const TIME_REGEX = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

    private const DEFAULT_LEDGER_COMPONENTS = [
        ['key' => 'tp_01', 'label' => 'TP 01'],
        ['key' => 'tp_02', 'label' => 'TP 02'],
        ['key' => 'tp_03', 'label' => 'TP 03'],
        ['key' => 'quiz_cbt_1', 'label' => 'Kuis CBT 1'],
        ['key' => 'sts', 'label' => 'STS'],
    ];

    /** Component key aliases sent by older clients. */
    private const LEDGER_KEY_ALIASES = [
        'kuis_cbt_1' => 'quiz_cbt_1',
    ];

    private const DEFAULT_KKTP = 75.0;

    public function __construct(private CourseGroupService $groups) {}

    // ─── CP & ATP (Silabus) ──────────────────────────────────────

    public function syllabus(Course $course)
    {
        $this->authorize('manage', $course);

        return response()->json([
            'data' => [
                'course_id' => $course->id,
                'syllabus' => $course->syllabus,
                'learning_objectives' => $course->learningObjectives()->get(),
            ],
        ]);
    }

    public function upsertSyllabus(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'cp_code' => ['nullable', 'string', 'max:50'],
            'cp_description' => ['required', 'string'],
            'phase' => ['nullable', 'string', 'max:20'],
        ]);

        $syllabus = CourseSyllabus::updateOrCreate(
            ['course_id' => $course->id],
            [
                'cp_code' => $data['cp_code'] ?? null,
                'cp_description' => $data['cp_description'],
                'phase' => $data['phase'] ?? 'D',
                'updated_by' => $request->user()->id,
            ]
        );

        return response()->json(['data' => $syllabus]);
    }

    public function storeLearningObjective(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'code' => ['required', 'string', 'max:30'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'jp_hours' => ['nullable', 'integer', 'min:1', 'max:200'],
            'semester_number' => ['nullable', 'integer', 'in:1,2'],
            'position' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:planned,in_progress,completed'],
        ]);

        $objective = $course->learningObjectives()->create([
            'code' => $data['code'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'jp_hours' => $data['jp_hours'] ?? 2,
            'semester_number' => $data['semester_number'] ?? null,
            'position' => $data['position'] ?? ($course->learningObjectives()->count() + 1),
            'status' => $data['status'] ?? 'planned',
        ]);

        return response()->json(['data' => $objective], 201);
    }

    public function updateLearningObjective(Request $request, LearningObjective $learningObjective)
    {
        $this->authorize('manage', $learningObjective->course);

        $data = $request->validate([
            'code' => ['sometimes', 'required', 'string', 'max:30'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'jp_hours' => ['nullable', 'integer', 'min:1', 'max:200'],
            'semester_number' => ['nullable', 'integer', 'in:1,2'],
            'position' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'in:planned,in_progress,completed'],
        ]);

        $learningObjective->update($data);

        return response()->json(['data' => $learningObjective->fresh()]);
    }

    public function destroyLearningObjective(LearningObjective $learningObjective)
    {
        $this->authorize('manage', $learningObjective->course);
        $learningObjective->delete();

        return response()->noContent();
    }

    // ─── Daftar Kelas, Jadwal Mengajar, & Rekap Jadwal ───────────

    public function classes(Request $request)
    {
        $teacher = $request->user()->teacher;
        $yearId = $this->resolveAcademicYearId($request);

        $courses = $teacher->courses()
            ->where('is_deleted', false)
            ->whereNotNull('class_room_id')
            ->where(function ($q) {
                $q->whereNull('teaching_assignment_id')
                    ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
            })
            ->when($yearId !== null, fn ($q) => $q->where(
                fn ($y) => $y->where('academic_year_id', $yearId)->orWhereNull('academic_year_id')
            ))
            ->with([
                'classRoom.homeroomTeacher.user',
                'classRoom.academicYear',
                'teachingAssignment.subject',
                'teachingSchedules.classRoom',
            ])
            ->get();

        $classRoomIds = $courses->pluck('class_room_id')->unique()->values();

        $studentCounts = $classRoomIds->isEmpty()
            ? collect()
            : Student::where('is_deleted', false)
                ->whereIn('class_room_id', $classRoomIds)
                ->selectRaw('class_room_id, COUNT(*) as total')
                ->groupBy('class_room_id')
                ->pluck('total', 'class_room_id');

        $nextAgendas = $classRoomIds->isEmpty()
            ? collect()
            : ClassAgenda::where('teacher_id', $teacher->id)
                ->whereIn('class_room_id', $classRoomIds)
                ->where('status', 'upcoming')
                ->where('scheduled_at', '>=', now())
                ->orderBy('scheduled_at')
                ->get()
                ->groupBy('class_room_id')
                ->map(fn ($items) => $items->first());

        $result = $courses->groupBy('class_room_id')->map(function ($classCourses, $classRoomId) use ($studentCounts, $nextAgendas) {
            /** @var Course $first */
            $first = $classCourses->first();
            $classRoom = $first->classRoom;
            $schedules = $classCourses
                ->flatMap(fn (Course $c) => $c->teachingSchedules->map(fn (TeachingSchedule $s) => $this->formatSchedule($s, $c)))
                ->sortBy([['day_of_week', 'asc'], ['start_time', 'asc']])
                ->values();
            $homeroom = $classRoom?->homeroomTeacher;

            return [
                'id' => $classRoom?->id,
                'name' => $classRoom?->name,
                'grade_level' => $classRoom?->grade_level,
                'room_name' => $classRoom?->room_name ?? $schedules->first()['room_name'] ?? null,
                'academic_year' => $classRoom?->academicYear?->only(['id', 'name', 'start_year']),
                'homeroom_teacher' => $homeroom ? [
                    'id' => $homeroom->id,
                    'nip' => $homeroom->employee_no,
                    'employee_no' => $homeroom->employee_no,
                    'name' => $homeroom->user?->name,
                ] : null,
                'students_count' => (int) ($studentCounts[$classRoomId] ?? 0),
                'courses' => $classCourses->map(fn (Course $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'subject_id' => $c->teachingAssignment?->subject?->id,
                    'subject_code' => $c->teachingAssignment?->subject?->code,
                    'subject_name' => $c->teachingAssignment?->subject?->name,
                    'subject' => $c->teachingAssignment?->subject?->only(['id', 'code', 'name']),
                ])->values()->all(),
                'schedules' => $schedules->all(),
                'next_agenda' => $nextAgendas->get($classRoomId),
            ];
        })->sortBy('name')->values();

        return response()->json(['data' => $result]);
    }

    public function schedules(Request $request)
    {
        $teacher = $request->user()->teacher;

        $schedules = TeachingSchedule::where('teacher_id', $teacher->id)
            ->when($request->filled('class_room_id'), fn ($q) => $q->where('class_room_id', $request->integer('class_room_id')))
            ->when($request->filled('course_id'), fn ($q) => $q->where('course_id', $request->integer('course_id')))
            ->with(['classRoom.homeroomTeacher.user', 'course.teachingAssignment.subject'])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get()
            ->map(fn (TeachingSchedule $s) => $this->formatSchedule($s));

        return response()->json(['data' => $schedules]);
    }

    public function storeSchedule(Request $request)
    {
        $teacher = $request->user()->teacher;

        $data = $request->validate([
            'course_id' => ['required', 'exists:courses,id'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'string', 'regex:'.self::TIME_REGEX],
            'end_time' => ['required', 'string', 'regex:'.self::TIME_REGEX],
            'room_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $course = Course::where('id', $data['course_id'])->where('is_deleted', false)->firstOrFail();
        $this->authorize('manage', $course);

        $classRoomId = $data['class_room_id'] ?? $course->class_room_id;
        abort_unless($classRoomId !== null, 422, 'Rombel wajib dipilih.');

        if ($course->class_room_id !== null && (int) $classRoomId !== (int) $course->class_room_id) {
            throw ValidationException::withMessages(['class_room_id' => ['Rombel harus sesuai dengan rombel mata pelajaran.']]);
        }

        [$start, $end] = $this->validatedTimeRange($data['start_time'], $data['end_time']);

        $schedule = TeachingSchedule::create([
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'class_room_id' => $classRoomId,
            'day_of_week' => $data['day_of_week'],
            'start_time' => $start,
            'end_time' => $end,
            'room_name' => $data['room_name'] ?? $course->classRoom?->room_name,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json([
            'data' => $this->formatSchedule($schedule->load('classRoom', 'course.teachingAssignment.subject')),
        ], 201);
    }

    public function updateSchedule(Request $request, TeachingSchedule $teachingSchedule)
    {
        abort_unless($teachingSchedule->teacher_id === $request->user()->teacher->id, 403);

        $data = $request->validate([
            'day_of_week' => ['sometimes', 'required', 'integer', 'between:1,7'],
            'start_time' => ['sometimes', 'required', 'string', 'regex:'.self::TIME_REGEX],
            'end_time' => ['sometimes', 'required', 'string', 'regex:'.self::TIME_REGEX],
            'room_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('start_time', $data) || array_key_exists('end_time', $data)) {
            [$data['start_time'], $data['end_time']] = $this->validatedTimeRange(
                $data['start_time'] ?? $teachingSchedule->start_time,
                $data['end_time'] ?? $teachingSchedule->end_time
            );
        }

        $teachingSchedule->update($data);

        return response()->json([
            'data' => $this->formatSchedule($teachingSchedule->fresh('classRoom', 'course.teachingAssignment.subject')),
        ]);
    }

    public function destroySchedule(Request $request, TeachingSchedule $teachingSchedule)
    {
        abort_unless($teachingSchedule->teacher_id === $request->user()->teacher->id, 403);
        $teachingSchedule->delete();

        return response()->noContent();
    }

    public function exportSchedules(Request $request)
    {
        return Excel::download(
            new TeacherSchedulesExport($request->user()->teacher),
            'rekap_jadwal_mengajar.xlsx'
        );
    }

    // ─── Agenda Belajar Kelas ────────────────────────────────────

    public function classAgendas(Request $request, ClassRoom $classRoom)
    {
        $teacher = $request->user()->teacher;
        $this->ensureTeacherCanAccessClassRoom($teacher, $classRoom);
        $status = $request->query('status', 'all');

        $agendas = ClassAgenda::where('teacher_id', $teacher->id)
            ->where('class_room_id', $classRoom->id)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->with(['course:id,name', 'classRoom:id,name,room_name'])
            ->orderBy('scheduled_at')
            ->get();

        return response()->json(['data' => $agendas]);
    }

    public function storeClassAgenda(Request $request, ClassRoom $classRoom)
    {
        $teacher = $request->user()->teacher;
        $this->ensureTeacherCanAccessClassRoom($teacher, $classRoom);

        $data = $request->validate([
            'course_id' => ['nullable', 'exists:courses,id'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'agenda_type' => ['nullable', 'in:learning,exam,assignment,event'],
            'scheduled_at' => ['required', 'date'],
            'end_at' => ['nullable', 'date', 'after_or_equal:scheduled_at'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:upcoming,completed,cancelled'],
        ]);

        if (! empty($data['course_id'])) {
            $this->ensureCourseBelongsToClassRoom(Course::findOrFail($data['course_id']), $classRoom);
        }

        $agenda = ClassAgenda::create([
            'course_id' => $data['course_id'] ?? null,
            'class_room_id' => $classRoom->id,
            'teacher_id' => $teacher->id,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'agenda_type' => $data['agenda_type'] ?? 'learning',
            'scheduled_at' => $data['scheduled_at'],
            'end_at' => $data['end_at'] ?? null,
            'room_name' => $data['room_name'] ?? $classRoom->room_name,
            'status' => $data['status'] ?? 'upcoming',
        ]);

        return response()->json(['data' => $agenda->load('course:id,name', 'classRoom:id,name,room_name')], 201);
    }

    public function updateClassAgenda(Request $request, ClassAgenda $classAgenda)
    {
        abort_unless($classAgenda->teacher_id === $request->user()->teacher->id, 403);

        $data = $request->validate([
            'course_id' => ['nullable', 'exists:courses,id'],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'agenda_type' => ['nullable', 'in:learning,exam,assignment,event'],
            'scheduled_at' => ['sometimes', 'required', 'date'],
            'end_at' => ['nullable', 'date'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:upcoming,completed,cancelled'],
        ]);

        if (! empty($data['course_id'])) {
            $this->ensureCourseBelongsToClassRoom(Course::findOrFail($data['course_id']), $classAgenda->classRoom);
        }

        $scheduledAt = $data['scheduled_at'] ?? $classAgenda->scheduled_at;
        $endAt = array_key_exists('end_at', $data) ? $data['end_at'] : $classAgenda->end_at;
        if ($endAt !== null && $scheduledAt !== null && strtotime((string) $endAt) < strtotime((string) $scheduledAt)) {
            throw ValidationException::withMessages(['end_at' => ['Waktu selesai harus sama atau setelah waktu mulai.']]);
        }

        $classAgenda->update($data);

        return response()->json(['data' => $classAgenda->fresh('course:id,name', 'classRoom:id,name,room_name')]);
    }

    public function destroyClassAgenda(Request $request, ClassAgenda $classAgenda)
    {
        abort_unless($classAgenda->teacher_id === $request->user()->teacher->id, 403);
        $classAgenda->delete();

        return response()->noContent();
    }

    // ─── Buku Nilai Ledger ───────────────────────────────────────

    public function gradeLedger(Course $course)
    {
        $this->authorize('manage', $course);

        return response()->json([
            'data' => $this->buildGradeLedger($course),
        ]);
    }

    public function exportGradeLedger(Course $course)
    {
        $this->authorize('manage', $course);

        $ledger = $this->buildGradeLedger($course);
        $filename = 'buku_nilai_'.Str::slug($course->name.' '.($course->classRoom?->name ?? ''), '_').'.xlsx';

        return Excel::download(new GradeLedgerExport($ledger), $filename);
    }

    public function saveGradeLedger(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'integer', 'exists:students,id'],
            'entries.*.component_key' => ['required', 'string', 'max:50'],
            'entries.*.component_label' => ['nullable', 'string', 'max:100'],
            'entries.*.score' => ['nullable', 'numeric', 'between:0,100'],
            'entries.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        // Only students of this course may receive ledger scores (GURU-021).
        $allowedStudentIds = $this->studentsForCourse($course)->pluck('id')->map(fn ($id) => (int) $id)->all();
        foreach ($data['entries'] as $index => $entry) {
            if (! in_array((int) $entry['student_id'], $allowedStudentIds, true)) {
                throw ValidationException::withMessages([
                    "entries.{$index}.student_id" => ['Siswa tidak terdaftar pada mata pelajaran/rombel ini.'],
                ]);
            }
        }

        $defaultLabels = array_column(self::DEFAULT_LEDGER_COMPONENTS, 'label', 'key') + ['sas' => 'SAS'];

        DB::transaction(function () use ($course, $data, $defaultLabels, $request) {
            foreach ($data['entries'] as $entry) {
                $key = $this->normalizeLedgerKey($entry['component_key']);
                GradeLedgerEntry::updateOrCreate(
                    [
                        'course_id' => $course->id,
                        'student_id' => $entry['student_id'],
                        'component_key' => $key,
                    ],
                    [
                        'component_label' => $entry['component_label'] ?? $defaultLabels[$key] ?? strtoupper(str_replace('_', ' ', $key)),
                        'score' => $entry['score'] ?? null,
                        'notes' => $entry['notes'] ?? null,
                        'updated_by' => $request->user()->id,
                    ]
                );
            }
        });

        return response()->json([
            'data' => $this->buildGradeLedger($course),
            'message' => 'Buku nilai berhasil disimpan.',
        ]);
    }

    // ─── Diagnostik Modul & Butir Soal ───────────────────────────

    public function courseDiagnostics(Course $course)
    {
        $this->authorize('manage', $course);

        $students = $this->studentsForCourse($course);
        $totalStudents = $students->count();
        $studentIds = $students->pluck('id');

        // Content visible in this rombel (own + grouped sibling content), drafts excluded.
        $materials = $this->groups->visibleMaterials($course)->values();
        $materialIds = $materials->pluck('id');

        $completedByMaterial = $materialIds->isEmpty() || $studentIds->isEmpty()
            ? collect()
            : DB::table('material_progress')
                ->whereIn('material_id', $materialIds)
                ->whereIn('student_id', $studentIds)
                ->selectRaw('material_id, COUNT(DISTINCT student_id) as total')
                ->groupBy('material_id')
                ->pluck('total', 'material_id');

        $materialDiagnostics = $materials->map(function ($m) use ($completedByMaterial, $totalStudents) {
            $completed = (int) ($completedByMaterial[$m->id] ?? 0);
            $rate = $totalStudents > 0 ? round(($completed / $totalStudents) * 100, 1) : 0;
            $needsAttention = $totalStudents > 0 && $rate < 60;

            return [
                'type' => 'material',
                'id' => $m->id,
                'title' => $m->title,
                'section_title' => $m->section?->title,
                'completed_students_count' => $completed,
                'total_students_count' => $totalStudents,
                'completion_rate' => $rate,
                'completion_percent' => $rate,
                'average_score' => null,
                'pass_rate_percent' => null,
                'troubled_students_count' => max(0, $totalStudents - $completed),
                'needs_attention' => $needsAttention,
                'reason' => $needsAttention
                    ? "Baru {$rate}% siswa menyelesaikan materi (target minimal 60%)."
                    : null,
            ];
        })->values();

        $assessments = $this->groups->visibleAssessments($course)->values();
        $assessmentIds = $assessments->pluck('id');

        $submissionsByAssessment = $assessmentIds->isEmpty()
            ? collect()
            : Submission::whereIn('assessment_id', $assessmentIds)
                ->whereIn('student_id', $studentIds)
                ->whereIn('status', ['submitted', 'graded', 'auto_submitted'])
                ->get()
                ->groupBy('assessment_id');

        $assessmentDiagnostics = $assessments->map(function (Assessment $a) use ($submissionsByAssessment, $totalStudents) {
            $subs = $submissionsByAssessment->get($a->id, collect());
            $uniqueStudents = $subs->pluck('student_id')->unique()->count();
            $submissionRate = $totalStudents > 0 ? round(($uniqueStudents / $totalStudents) * 100, 1) : 0;

            // Best final (non-draft) score per student.
            $bestScores = $subs
                ->filter(fn (Submission $s) => $s->score !== null && ! $s->is_draft_grade)
                ->groupBy('student_id')
                ->map(fn (Collection $items) => (float) $items->max('score'));
            $avgScore = $bestScores->isNotEmpty() ? round((float) $bestScores->avg(), 1) : null;
            $kktp = $a->passing_score !== null ? (float) $a->passing_score : self::DEFAULT_KKTP;
            $passed = $bestScores->filter(fn (float $score) => $score >= $kktp)->count();
            $failed = $bestScores->count() - $passed;
            $passingRate = $bestScores->isNotEmpty() ? round(($passed / $bestScores->count()) * 100, 1) : null;

            $lowSubmission = $totalStudents > 0 && $submissionRate < 60;
            $lowPassing = $passingRate !== null && $passingRate < 70;
            $reasons = [];
            if ($lowSubmission) {
                $reasons[] = "Baru {$submissionRate}% siswa mengumpulkan";
            }
            if ($lowPassing) {
                $reasons[] = "Ketuntasan {$passingRate}% di bawah target 70% (KKTP {$kktp})";
            }

            return [
                'type' => 'assessment',
                'id' => $a->id,
                'title' => $a->title,
                'section_title' => $a->section?->title,
                'submitted_students_count' => $uniqueStudents,
                'total_students_count' => $totalStudents,
                'submission_rate' => $submissionRate,
                'completion_percent' => $submissionRate,
                'average_score' => $avgScore,
                'kktp' => $kktp,
                'passing_rate' => $passingRate,
                'pass_rate_percent' => $passingRate,
                'troubled_students_count' => max(0, $totalStudents - $uniqueStudents) + $failed,
                'needs_attention' => $lowSubmission || $lowPassing,
                'reason' => $reasons ? implode('; ', $reasons).'.' : null,
            ];
        })->values();

        $troubledModules = $materialDiagnostics
            ->concat($assessmentDiagnostics)
            ->filter(fn ($row) => $row['needs_attention'])
            ->values();

        return response()->json([
            'data' => [
                'course_id' => $course->id,
                'total_students' => $totalStudents,
                'materials' => $materialDiagnostics,
                'assessments' => $assessmentDiagnostics,
                'troubled_modules' => $troubledModules,
            ],
        ]);
    }

    public function assessmentDiagnostics(Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $assessment->load(['questions' => fn ($q) => $q->orderBy('position'), 'section.course']);
        $submissions = Submission::where('assessment_id', $assessment->id)
            ->whereIn('status', ['submitted', 'graded', 'auto_submitted'])
            ->whereHas('student', fn ($q) => $q->where('is_deleted', false))
            ->with('answers')
            ->get();

        // Draft grades are excluded from analytics (GURU-023).
        $finalSubmissions = $submissions->reject(fn (Submission $s) => (bool) $s->is_draft_grade);
        $allAnswers = $finalSubmissions->flatMap(fn (Submission $s) => $s->answers)->groupBy('question_id');

        $questionAnalytics = $assessment->questions->map(function ($question) use ($allAnswers) {
            $answers = $allAnswers->get($question->id, collect());
            // Only answers that already have points (auto-graded or graded by the teacher).
            $scored = $answers->filter(fn (Answer $ans) => $ans->points_awarded !== null);
            $totalAnswered = $scored->count();
            $maxPoints = (float) $question->points;
            $isObjective = in_array($question->type, ['multiple_choice', 'true_false'], true);

            $correctCount = $scored->filter(function (Answer $ans) use ($maxPoints, $isObjective) {
                if ($isObjective && $ans->is_correct !== null) {
                    return (bool) $ans->is_correct;
                }

                $points = (float) $ans->points_awarded;

                return $maxPoints > 0 ? $points >= $maxPoints * 0.75 : $points > 0;
            })->count();

            $avgScore = $totalAnswered > 0 ? round((float) $scored->avg('points_awarded'), 2) : 0;
            $masteryPercent = $totalAnswered > 0 ? round(($correctCount / $totalAnswered) * 100, 1) : 0;

            $difficulty = match (true) {
                $totalAnswered === 0 => 'Belum Ada Data',
                $masteryPercent >= 80 => 'Mudah',
                $masteryPercent >= 50 => 'Sedang',
                default => 'Sulit',
            };

            return [
                'question_id' => $question->id,
                'position' => $question->position,
                'type' => $question->type,
                'prompt' => $question->prompt,
                'points' => $maxPoints,
                'total_answered' => $totalAnswered,
                'ungraded_count' => $answers->count() - $totalAnswered,
                'correct_count' => $correctCount,
                'average_score' => $avgScore,
                'mastery_percent' => $masteryPercent,
                'difficulty_level' => $difficulty,
            ];
        })->values();

        $graded = $finalSubmissions->filter(fn (Submission $s) => $s->score !== null);
        $kktp = $assessment->passing_score !== null ? (float) $assessment->passing_score : self::DEFAULT_KKTP;
        $passed = $graded->filter(fn (Submission $s) => (float) $s->score >= $kktp)->count();
        $audienceCount = $this->groups->audienceStudents(
            $assessment->section->course,
            $this->groups->assessmentTargets($assessment)
        )->count();

        return response()->json([
            'data' => [
                'assessment_id' => $assessment->id,
                'title' => $assessment->title,
                'grades_published' => (bool) $assessment->grades_published,
                'grades_published_at' => $assessment->grades_published_at?->toIso8601String(),
                'summary' => [
                    'total_students' => $audienceCount,
                    'total_submissions' => $submissions->count(),
                    'submitted_students_count' => $submissions->pluck('student_id')->unique()->count(),
                    'graded_count' => $graded->count(),
                    'draft_count' => $submissions->count() - $finalSubmissions->count(),
                    'pending_grading_count' => $submissions->filter(fn (Submission $s) => $s->score === null || $s->is_draft_grade)->count(),
                    'average_score' => $graded->isNotEmpty() ? round((float) $graded->avg('score'), 1) : null,
                    'kktp' => $kktp,
                    'passed_count' => $passed,
                    'failed_count' => $graded->count() - $passed,
                    'passing_rate' => $graded->isNotEmpty() ? round(($passed / $graded->count()) * 100, 1) : null,
                ],
                'questions' => $questionAnalytics,
            ],
        ]);
    }

    public function publishAssessmentGrades(Request $request, Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $data = $request->validate([
            'grades_published' => ['required', 'boolean'],
        ]);

        $wasPublished = (bool) $assessment->grades_published;
        $publish = (bool) $data['grades_published'];

        $assessment->update([
            'grades_published' => $publish,
            'grades_published_at' => $publish ? now() : null,
        ]);

        $notifiedCount = 0;
        if (! $wasPublished && $publish) {
            // Only students with a final (non-draft) grade are notified.
            $submissions = Submission::where('assessment_id', $assessment->id)
                ->whereNotNull('score')
                ->where('is_draft_grade', false)
                ->with('student.user', 'student.parents.user')
                ->get();

            $notifiedUserIds = [];
            foreach ($submissions as $submission) {
                $targets = collect([$submission->student?->user])
                    ->merge($submission->student?->parents?->map(fn ($p) => $p->user) ?? collect())
                    ->filter();

                foreach ($targets as $recipient) {
                    if (in_array($recipient->id, $notifiedUserIds, true)) {
                        continue;
                    }
                    $notifiedUserIds[] = $recipient->id;
                    $this->sendInAppNotification(
                        $recipient->id,
                        $request->user()->id,
                        UserNotification::TYPE_GRADES_PUBLISHED,
                        'Nilai Dipublikasikan: '.$assessment->title,
                        "Nilai untuk asesmen \"{$assessment->title}\" telah dipublikasikan oleh guru.",
                        'assessment',
                        $assessment->id,
                        ['assessment_id' => $assessment->id, 'course_id' => $assessment->section->course_id]
                    );
                    $notifiedCount++;
                }
            }
        }

        return response()->json([
            'data' => $assessment->fresh(),
            'meta' => ['notified_users' => $notifiedCount],
            'message' => $publish ? 'Nilai berhasil dipublikasikan ke siswa dan orang tua.' : 'Publikasi nilai dibatalkan.',
        ]);
    }

    // ─── Pengingat Tugas ke Siswa ────────────────────────────────

    public function remindAssessmentStudents(Request $request, Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $data = $request->validate([
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer', 'exists:students,id'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $course = $assessment->section->course;
        // Audience of the assessment (all targeted rombel for grouped content).
        $students = $this->groups->audienceStudents($course, $this->groups->assessmentTargets($assessment));

        if (! empty($data['student_ids'])) {
            $students = $students->whereIn('id', $data['student_ids'])->values();
        } else {
            // Students with an in-progress attempt have not submitted yet (GURU-023).
            $submittedIds = Submission::where('assessment_id', $assessment->id)
                ->whereIn('status', ['submitted', 'graded', 'auto_submitted'])
                ->pluck('student_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $students = $students->reject(fn (Student $s) => in_array((int) $s->id, $submittedIds, true))->values();
        }

        $body = $data['message']
            ?? "Pengingat: Anda belum mengumpulkan \"{$assessment->title}\" pada mata pelajaran {$course->name}.";

        $sent = 0;
        foreach ($students as $student) {
            if (! $student->user_id) {
                continue;
            }
            $this->sendInAppNotification(
                $student->user_id,
                $request->user()->id,
                UserNotification::TYPE_ASSIGNMENT_REMINDER,
                'Pengingat Tugas: '.$assessment->title,
                $body,
                'assessment',
                $assessment->id,
                ['assessment_id' => $assessment->id, 'course_id' => $course->id]
            );
            $sent++;
        }

        return response()->json([
            'message' => "Pengingat berhasil dikirim ke {$sent} siswa.",
            'meta' => ['sent_count' => $sent],
        ]);
    }

    public function remindCourseStudents(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer', 'exists:students,id'],
            'title' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:500'],
        ]);

        $students = $this->studentsForCourse($course);
        if (! empty($data['student_ids'])) {
            $students = $students->whereIn('id', $data['student_ids'])->values();
        }

        $title = $data['title'] ?? 'Pengingat Belajar: '.$course->name;
        $body = $data['message'] ?? "Pengingat dari guru: Mohon selesaikan materi dan tugas pada mata pelajaran {$course->name}.";

        $sent = 0;
        foreach ($students as $student) {
            if (! $student->user_id) {
                continue;
            }
            $this->sendInAppNotification(
                $student->user_id,
                $request->user()->id,
                UserNotification::TYPE_ASSIGNMENT_REMINDER,
                $title,
                $body,
                'course',
                $course->id,
                ['course_id' => $course->id]
            );
            $sent++;
        }

        return response()->json([
            'message' => "Pengingat berhasil dikirim ke {$sent} siswa.",
            'meta' => ['sent_count' => $sent],
        ]);
    }

    // ─── Internal Helpers ────────────────────────────────────────

    private function studentsForCourse(Course $course): Collection
    {
        return $this->groups->studentsForCourse($course)
            ->sortBy(fn (Student $s) => sprintf('%05d-%s', $s->attendance_number ?? 99999, strtolower($s->user?->name ?? '')))
            ->values();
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
     * The teacher must teach (active course) or be the homeroom teacher of the rombel.
     */
    private function ensureTeacherCanAccessClassRoom(Teacher $teacher, ClassRoom $classRoom): void
    {
        $allowed = (int) $classRoom->homeroom_teacher_id === (int) $teacher->id
            || $teacher->courses()
                ->where('is_deleted', false)
                ->where('class_room_id', $classRoom->id)
                ->exists();

        abort_unless($allowed, 403, 'Anda tidak mengajar di rombel ini.');
    }

    /**
     * Agenda course must be managed by the teacher and belong to the rombel
     * (directly, or through its multi-rombel group).
     */
    private function ensureCourseBelongsToClassRoom(Course $course, ?ClassRoom $classRoom): void
    {
        $this->authorize('manage', $course);

        if ($classRoom === null || $course->class_room_id === null || (int) $course->class_room_id === (int) $classRoom->id) {
            return;
        }

        $inGroup = $this->groups->siblings($course)->contains(fn (Course $c) => (int) $c->class_room_id === (int) $classRoom->id);
        if (! $inGroup) {
            throw ValidationException::withMessages(['course_id' => ['Mata pelajaran tidak terkait dengan rombel ini.']]);
        }
    }

    /**
     * @return array{0: string, 1: string} normalised HH:MM start / end
     */
    private function validatedTimeRange(string $start, string $end): array
    {
        $start = substr($start, 0, 5);
        $end = substr($end, 0, 5);

        if (! preg_match(self::TIME_REGEX, $start) || ! preg_match(self::TIME_REGEX, $end)) {
            throw ValidationException::withMessages(['start_time' => ['Format jam harus HH:MM.']]);
        }

        if (strcmp($end, $start) <= 0) {
            throw ValidationException::withMessages(['end_time' => ['Jam selesai harus setelah jam mulai.']]);
        }

        return [$start, $end];
    }

    private function formatSchedule(TeachingSchedule $schedule, ?Course $course = null): array
    {
        $course ??= $schedule->relationLoaded('course') ? $schedule->course : null;
        $subject = $course?->teachingAssignment?->subject;

        return array_merge($schedule->toArray(), [
            'day_name' => self::DAY_NAMES[$schedule->day_of_week] ?? (string) $schedule->day_of_week,
            'course_name' => $course?->name,
            'subject_name' => $subject?->name,
            'subject_code' => $subject?->code,
            'class_room_name' => $schedule->classRoom?->name,
        ]);
    }

    private function normalizeLedgerKey(string $key): string
    {
        $key = strtolower(trim($key));

        return self::LEDGER_KEY_ALIASES[$key] ?? $key;
    }

    private function buildGradeLedger(Course $course): array
    {
        $course->loadMissing('classRoom');
        $students = $this->studentsForCourse($course);
        $entries = GradeLedgerEntry::where('course_id', $course->id)->get();
        $entriesByStudent = $entries->groupBy('student_id');

        $defaultComponents = self::DEFAULT_LEDGER_COMPONENTS;
        $defaultKeys = array_column($defaultComponents, 'key');

        $extraComponents = $entries
            ->reject(fn (GradeLedgerEntry $e) => in_array($e->component_key, $defaultKeys, true))
            ->unique('component_key')
            ->map(fn (GradeLedgerEntry $e) => ['key' => $e->component_key, 'label' => $e->component_label])
            ->values()
            ->all();

        $components = array_merge($defaultComponents, $extraComponents);

        $rows = $students->values()->map(function (Student $student, int $index) use ($entriesByStudent, $components) {
            $studentEntries = $entriesByStudent->get($student->id, collect())->keyBy('component_key');
            $scoresMap = [];
            $details = [];
            $filledScores = [];

            foreach ($components as $comp) {
                $entry = $studentEntries->get($comp['key']);
                $score = $entry?->score !== null ? (float) $entry->score : null;
                // Flat map key => number|null, as consumed by the teacher UI (GURU-003).
                $scoresMap[$comp['key']] = $score;
                $details[$comp['key']] = [
                    'component_key' => $comp['key'],
                    'component_label' => $entry?->component_label ?? $comp['label'],
                    'score' => $score,
                    'notes' => $entry?->notes,
                ];
                if ($score !== null) {
                    $filledScores[] = $score;
                }
            }

            $average = count($filledScores) > 0
                ? round(array_sum($filledScores) / count($filledScores), 1)
                : null;

            $predicate = match (true) {
                $average === null => null,
                $average >= 90 => 'A',
                $average >= 80 => 'B',
                $average >= 70 => 'C',
                default => 'D',
            };

            return [
                'student_id' => $student->id,
                'attendance_number' => $student->attendance_number ?? ($index + 1),
                'nisn' => $student->nisn,
                'name' => $student->user?->name,
                'gender' => $student->gender,
                'class_room_name' => $student->classRoom?->name,
                'components' => $scoresMap,
                'component_details' => $details,
                'average_score' => $average,
                'predicate' => $predicate,
            ];
        })->all();

        return [
            'course_id' => $course->id,
            'course_name' => $course->name,
            'class_room_name' => $course->classRoom?->name,
            'kktp' => self::DEFAULT_KKTP,
            'components' => $components,
            'students' => $rows,
        ];
    }

    private function sendInAppNotification(
        int $recipientUserId,
        int $triggeredByUserId,
        string $type,
        string $title,
        string $message,
        string $entityType,
        int $entityId,
        array $data = []
    ): void {
        $notification = UserNotification::create([
            'user_id' => $recipientUserId,
            'type' => $type,
            'title' => $title,
            'message' => $message,
            'data' => $data,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'is_read' => false,
        ]);

        NotificationLog::create([
            'notification_id' => $notification->id,
            'user_id' => $recipientUserId,
            'triggered_by_user_id' => $triggeredByUserId,
            'channel' => NotificationLog::CHANNEL_IN_APP,
            'event' => $type,
            'status' => NotificationLog::STATUS_SENT,
            'title' => $title,
            'message' => $message,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'meta' => $data,
            'sent_at' => now(),
            'created_at' => now(),
        ]);
    }
}
