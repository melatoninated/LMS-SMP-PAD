<?php

namespace App\Http\Controllers\Api;

use App\Exports\TeacherSchedulesExport;
use App\Http\Controllers\Controller;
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
use App\Models\TeachingSchedule;
use App\Models\UserNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        $courses = $teacher->courses()
            ->where('is_deleted', false)
            ->whereNotNull('class_room_id')
            ->where(function ($q) {
                $q->whereNull('teaching_assignment_id')
                    ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
            })
            ->with([
                'classRoom.homeroomTeacher.user',
                'classRoom.academicYear',
                'teachingAssignment.subject',
                'teachingSchedules',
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
            $schedules = $classCourses->flatMap(fn (Course $c) => $c->teachingSchedules)
                ->sortBy(['day_of_week', 'start_time'])
                ->map(fn (TeachingSchedule $s) => array_merge($s->toArray(), [
                    'day_name' => self::DAY_NAMES[$s->day_of_week] ?? (string) $s->day_of_week,
                ]))
                ->values();

            return [
                'id' => $classRoom?->id,
                'name' => $classRoom?->name,
                'grade_level' => $classRoom?->grade_level,
                'room_name' => $classRoom?->room_name ?? $schedules->first()['room_name'] ?? null,
                'academic_year' => $classRoom?->academicYear?->only(['id', 'name', 'start_year']),
                'homeroom_teacher' => $classRoom?->homeroomTeacher ? [
                    'id' => $classRoom->homeroomTeacher->id,
                    'nip' => $classRoom->homeroomTeacher->nip,
                    'name' => $classRoom->homeroomTeacher->user?->name,
                ] : null,
                'students_count' => (int) ($studentCounts[$classRoomId] ?? 0),
                'courses' => $classCourses->map(fn (Course $c) => [
                    'id' => $c->id,
                    'name' => $c->name,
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
            ->map(fn (TeachingSchedule $s) => array_merge($s->toArray(), [
                'day_name' => self::DAY_NAMES[$s->day_of_week] ?? (string) $s->day_of_week,
            ]));

        return response()->json(['data' => $schedules]);
    }

    public function storeSchedule(Request $request)
    {
        $teacher = $request->user()->teacher;

        $data = $request->validate([
            'course_id' => ['required', 'exists:courses,id'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'string', 'max:10'],
            'end_time' => ['required', 'string', 'max:10'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $course = Course::where('id', $data['course_id'])->where('is_deleted', false)->firstOrFail();
        $this->authorize('manage', $course);

        $classRoomId = $data['class_room_id'] ?? $course->class_room_id;
        abort_unless($classRoomId !== null, 422, 'Rombel wajib dipilih.');

        $schedule = TeachingSchedule::create([
            'course_id' => $course->id,
            'teacher_id' => $teacher->id,
            'class_room_id' => $classRoomId,
            'day_of_week' => $data['day_of_week'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'room_name' => $data['room_name'] ?? $course->classRoom?->room_name,
            'notes' => $data['notes'] ?? null,
        ]);

        return response()->json([
            'data' => array_merge($schedule->load('classRoom', 'course.teachingAssignment.subject')->toArray(), [
                'day_name' => self::DAY_NAMES[$schedule->day_of_week] ?? (string) $schedule->day_of_week,
            ]),
        ], 201);
    }

    public function updateSchedule(Request $request, TeachingSchedule $teachingSchedule)
    {
        abort_unless($teachingSchedule->teacher_id === $request->user()->teacher->id, 403);

        $data = $request->validate([
            'day_of_week' => ['sometimes', 'required', 'integer', 'between:1,7'],
            'start_time' => ['sometimes', 'required', 'string', 'max:10'],
            'end_time' => ['sometimes', 'required', 'string', 'max:10'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $teachingSchedule->update($data);

        return response()->json([
            'data' => array_merge($teachingSchedule->fresh('classRoom', 'course.teachingAssignment.subject')->toArray(), [
                'day_name' => self::DAY_NAMES[$teachingSchedule->day_of_week] ?? (string) $teachingSchedule->day_of_week,
            ]),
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
            $course = Course::findOrFail($data['course_id']);
            $this->authorize('manage', $course);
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
            'end_at' => ['nullable', 'date', 'after_or_equal:scheduled_at'],
            'room_name' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:upcoming,completed,cancelled'],
        ]);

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

    public function saveGradeLedger(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $data = $request->validate([
            'entries' => ['required', 'array', 'min:1'],
            'entries.*.student_id' => ['required', 'exists:students,id'],
            'entries.*.component_key' => ['required', 'string', 'max:50'],
            'entries.*.component_label' => ['nullable', 'string', 'max:100'],
            'entries.*.score' => ['nullable', 'numeric', 'between:0,100'],
            'entries.*.notes' => ['nullable', 'string', 'max:255'],
        ]);

        $defaultLabels = [
            'tp_01' => 'TP 01',
            'tp_02' => 'TP 02',
            'tp_03' => 'TP 03',
            'quiz_cbt_1' => 'Kuis CBT 1',
            'sts' => 'STS',
            'sas' => 'SAS',
        ];

        DB::transaction(function () use ($course, $data, $defaultLabels, $request) {
            foreach ($data['entries'] as $entry) {
                $key = $entry['component_key'];
                GradeLedgerEntry::updateOrCreate(
                    [
                        'course_id' => $course->id,
                        'student_id' => $entry['student_id'],
                        'component_key' => $key,
                    ],
                    [
                        'component_label' => $entry['component_label'] ?? $defaultLabels[$key] ?? strtoupper(str_replace('_', ' ', $key)),
                        'score' => $entry['score'],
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

        $course->load(['sections.materials', 'sections.assessments', 'classRoom']);
        $students = $this->studentsForCourse($course);
        $totalStudents = $students->count();
        $studentIds = $students->pluck('id');

        $materials = $course->sections->flatMap(fn ($s) => $s->materials->map(fn ($m) => ['section' => $s, 'material' => $m]));
        $materialIds = $materials->map(fn ($x) => $x['material']->id);

        $completedByMaterial = $materialIds->isEmpty() || $studentIds->isEmpty()
            ? collect()
            : DB::table('material_progress')
                ->whereIn('material_id', $materialIds)
                ->whereIn('student_id', $studentIds)
                ->selectRaw('material_id, COUNT(DISTINCT student_id) as total')
                ->groupBy('material_id')
                ->pluck('total', 'material_id');

        $materialDiagnostics = $materials->map(function ($item) use ($completedByMaterial, $totalStudents) {
            $m = $item['material'];
            $completed = (int) ($completedByMaterial[$m->id] ?? 0);
            $rate = $totalStudents > 0 ? round(($completed / $totalStudents) * 100, 1) : 0;

            return [
                'type' => 'material',
                'id' => $m->id,
                'title' => $m->title,
                'section_title' => $item['section']->title,
                'completed_students_count' => $completed,
                'total_students_count' => $totalStudents,
                'completion_rate' => $rate,
                'needs_attention' => $totalStudents > 0 && $rate < 60,
            ];
        })->values();

        $assessments = $course->sections->flatMap(fn ($s) => $s->assessments->map(fn ($a) => ['section' => $s, 'assessment' => $a]));
        $assessmentIds = $assessments->map(fn ($x) => $x['assessment']->id);

        $submissionsByAssessment = $assessmentIds->isEmpty()
            ? collect()
            : Submission::whereIn('assessment_id', $assessmentIds)
                ->whereIn('student_id', $studentIds)
                ->get()
                ->groupBy('assessment_id');

        $assessmentDiagnostics = $assessments->map(function ($item) use ($submissionsByAssessment, $totalStudents) {
            /** @var Assessment $a */
            $a = $item['assessment'];
            $subs = $submissionsByAssessment->get($a->id, collect());
            $uniqueStudents = $subs->pluck('student_id')->unique()->count();
            $submissionRate = $totalStudents > 0 ? round(($uniqueStudents / $totalStudents) * 100, 1) : 0;

            $graded = $subs->filter(fn (Submission $s) => $s->score !== null);
            $avgScore = $graded->isNotEmpty() ? round((float) $graded->avg('score'), 1) : null;
            $kktp = (float) ($a->passing_score ?? 75);
            $passed = $graded->filter(fn (Submission $s) => (float) $s->score >= $kktp)->count();
            $passingRate = $graded->isNotEmpty() ? round(($passed / $graded->count()) * 100, 1) : null;

            $needsAttention = ($totalStudents > 0 && $submissionRate < 60)
                || ($passingRate !== null && $passingRate < 70);

            return [
                'type' => 'assessment',
                'id' => $a->id,
                'title' => $a->title,
                'section_title' => $item['section']->title,
                'submitted_students_count' => $uniqueStudents,
                'total_students_count' => $totalStudents,
                'submission_rate' => $submissionRate,
                'average_score' => $avgScore,
                'kktp' => $kktp,
                'passing_rate' => $passingRate,
                'needs_attention' => $needsAttention,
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
            ->with('answers')
            ->get();

        $allAnswers = $submissions->flatMap(fn (Submission $s) => $s->answers)->groupBy('question_id');

        $questionAnalytics = $assessment->questions->map(function ($question) use ($allAnswers) {
            $answers = $allAnswers->get($question->id, collect());
            $totalAnswered = $answers->count();
            $maxPoints = (float) $question->points;
            $correctCount = $answers->filter(function ($ans) use ($maxPoints) {
                if ($ans->score === null) {
                    return false;
                }

                return $maxPoints > 0 ? ((float) $ans->score >= $maxPoints * 0.75) : ((float) $ans->score > 0);
            })->count();

            $avgScore = $totalAnswered > 0 ? round((float) $answers->avg('score'), 2) : 0;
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
                'correct_count' => $correctCount,
                'average_score' => $avgScore,
                'mastery_percent' => $masteryPercent,
                'difficulty_level' => $difficulty,
            ];
        })->values();

        $graded = $submissions->filter(fn (Submission $s) => $s->score !== null);
        $kktp = (float) ($assessment->passing_score ?? 75);
        $passed = $graded->filter(fn (Submission $s) => (float) $s->score >= $kktp)->count();

        return response()->json([
            'data' => [
                'assessment_id' => $assessment->id,
                'title' => $assessment->title,
                'grades_published' => (bool) $assessment->grades_published,
                'grades_published_at' => $assessment->grades_published_at?->toIso8601String(),
                'summary' => [
                    'total_submissions' => $submissions->count(),
                    'graded_count' => $graded->count(),
                    'average_score' => $graded->isNotEmpty() ? round((float) $graded->avg('score'), 1) : null,
                    'kktp' => $kktp,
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
            $submissions = Submission::where('assessment_id', $assessment->id)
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
        $students = $this->studentsForCourse($course);

        if (! empty($data['student_ids'])) {
            $students = $students->whereIn('id', $data['student_ids'])->values();
        } else {
            $submittedIds = Submission::where('assessment_id', $assessment->id)->pluck('student_id')->all();
            $students = $students->reject(fn (Student $s) => in_array($s->id, $submittedIds, true))->values();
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

    private function studentsForCourse(Course $course)
    {
        return Student::query()
            ->with('user', 'classRoom')
            ->where('is_deleted', false)
            ->where(function ($query) use ($course) {
                if ($course->class_room_id !== null) {
                    $query->where('class_room_id', $course->class_room_id)
                        ->orWhereHas('courses', fn ($c) => $c->whereKey($course->id));
                } else {
                    $query->whereHas('courses', fn ($c) => $c->whereKey($course->id));
                }
            })
            ->get()
            ->sortBy(fn (Student $s) => sprintf('%05d-%s', $s->attendance_number ?? 99999, strtolower($s->user?->name ?? '')))
            ->values();
    }

    private function buildGradeLedger(Course $course): array
    {
        $students = $this->studentsForCourse($course);
        $entries = GradeLedgerEntry::where('course_id', $course->id)->get();
        $entriesByStudent = $entries->groupBy('student_id');

        $defaultComponents = [
            ['key' => 'tp_01', 'label' => 'TP 01'],
            ['key' => 'tp_02', 'label' => 'TP 02'],
            ['key' => 'tp_03', 'label' => 'TP 03'],
            ['key' => 'quiz_cbt_1', 'label' => 'Kuis CBT 1'],
            ['key' => 'sts', 'label' => 'STS'],
        ];

        $extraComponents = $entries
            ->reject(fn (GradeLedgerEntry $e) => in_array($e->component_key, array_column($defaultComponents, 'key'), true))
            ->unique('component_key')
            ->map(fn (GradeLedgerEntry $e) => ['key' => $e->component_key, 'label' => $e->component_label])
            ->values()
            ->all();

        $components = array_merge($defaultComponents, $extraComponents);

        $rows = $students->values()->map(function (Student $student, int $index) use ($entriesByStudent, $components) {
            $studentEntries = $entriesByStudent->get($student->id, collect())->keyBy('component_key');
            $scoresMap = [];
            $filledScores = [];

            foreach ($components as $comp) {
                $entry = $studentEntries->get($comp['key']);
                $score = $entry?->score !== null ? (float) $entry->score : null;
                $scoresMap[$comp['key']] = [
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
                'average_score' => $average,
                'predicate' => $predicate,
            ];
        })->all();

        return [
            'course_id' => $course->id,
            'course_name' => $course->name,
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
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'payload' => $data,
            'sent_at' => now(),
        ]);
    }
}
