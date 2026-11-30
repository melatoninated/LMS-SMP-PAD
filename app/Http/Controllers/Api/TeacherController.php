<?php

namespace App\Http\Controllers\Api;

use App\Exports\GradesExport;
use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\Material;
use App\Models\Question;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Submission;
use App\Models\TeachingAssignment;
use App\Services\AssessmentService;
use App\Services\AuditLogger;
use App\Services\GradeReportService;
use App\Services\UploadPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class TeacherController extends Controller
{
    public function dashboard(Request $request)
    {
        $teacher = $request->user()->teacher;
        $activeYear = AcademicYear::where('is_active', true)->where('is_deleted', false)->first();
        $activeSemester = Semester::where('is_active', true)
            ->where('is_deleted', false)
            ->with('academicYear:id,name,start_year')
            ->first();
        $needGrading = Submission::whereHas(
            'assessment.section.course',
            fn ($q) => $q->where('teacher_id', $teacher->id)
        )
            ->where('status', 'submitted')
            ->count();

        return response()->json([
            'data' => [
                'courses' => $this->groupTeacherCourses($this->activeTeacherCourses($teacher)),
                'scheduled_exams' => $this->teacherExamsQuery($teacher, 'scheduled', true),
                'academic_year' => $activeYear,
                'semester' => $activeSemester,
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
            'data' => $this->teacherExamsQuery($request->user()->teacher, $status, $publishedOnly),
        ]);
    }

    public function courses(Request $request)
    {
        $teacher = $request->user()->teacher;
        $activeYear = AcademicYear::where('is_active', true)->where('is_deleted', false)->first();
        $activeSemester = Semester::where('is_active', true)
            ->where('is_deleted', false)
            ->with('academicYear:id,name,start_year')
            ->first();

        return response()->json([
            'data' => $this->groupTeacherCourses($this->activeTeacherCourses($teacher)),
            'academic_year' => $activeYear,
            'semester' => $activeSemester,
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
        $course = $request->user()->teacher->courses()->create([
            'teaching_assignment_id' => $assignment->id,
            'academic_year_id' => $assignment->academic_year_id,
            'class_room_id' => $assignment->class_room_id,
            'name' => $data['name'] ?? $assignment->subject->name,
            'description' => $data['description'] ?? null,
            'target_grade' => $assignment->grade_level,
        ]);

        return response()->json([
            'data' => $course,
        ], 201);
    }

    public function showCourse(Course $course)
    {
        $this->authorize('manage', $course);
        abort_if($course->is_deleted || ($course->teachingAssignment && $course->teachingAssignment->is_deleted), 404);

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

        foreach ($course->sections as $section) {
            foreach ($section->materials as $material) {
                $completed = (int) ($readCounts[$material->id] ?? 0);
                $material->setAttribute('completed_students_count', $completed);
                $material->setAttribute('total_students_count', $totalStudents);
            }
        }

        $siblings = $this->siblingCoursesFor($course);
        $classRooms = $siblings->map(fn (Course $item) => $item->classRoom)->filter()->values();

        $payload = array_merge($course->toArray(), [
            'total_students_count' => $totalStudents,
            'course_ids' => $siblings->pluck('id')->values()->all(),
            'class_room_ids' => $classRooms->pluck('id')->values()->all(),
            'class_rooms' => $classRooms->all(),
            'class_room_names' => $classRooms->pluck('name')->implode(', '),
            'course_classes' => $siblings->map(fn (Course $item) => [
                'course_id' => $item->id,
                'class_room_id' => $item->class_room_id,
                'class_room_name' => $item->classRoom?->name,
                'students_count' => (int) ($item->students_count ?? 0),
            ])->values()->all(),
        ]);

        return response()->json([
            'data' => $payload,
        ]);
    }

    public function updateCourse(Request $request, Course $course)
    {
        $this->authorize('manage', $course);

        $course->update(
            $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
                'is_active' => ['sometimes', 'boolean'],
            ])
        );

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

        return response()->json([
            'data' => Material::create($data + [
                'section_id' => $section->id,
            ]),
        ], 201);
    }

    public function updateMaterial(Request $request, Material $material, UploadPolicy $uploads)
    {
        $this->authorize('manage', $material->section->course);

        $data = $this->validatedMaterialPayload($request, $uploads, $material->file_path);
        $material->update($data);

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
        $isExam = $request->boolean('is_exam');

        $assessment = $section->assessments()->create($data + [
            'is_exam' => $isExam,
            'maximum_attempt' => $data['maximum_attempt'] ?? 1,
        ]);

        if ($assessment->is_published) {
            app(\App\Services\NotificationService::class)->notifyNewAssignment($assessment, $request->user());
        }

        return response()->json([
            'data' => $assessment,
        ], 201);
    }

    public function updateAssessment(Request $request, Assessment $assessment)
    {
        $this->authorize('manage', $assessment->section->course);

        $data = $this->validatedAssessmentPayload($request, false);
        $wasPublished = (bool) $assessment->is_published;
        $assessment->update($data + [
            'is_exam' => $request->has('is_exam') ? $request->boolean('is_exam') : $assessment->is_exam,
            'maximum_attempt' => $data['maximum_attempt'] ?? $assessment->maximum_attempt,
        ]);

        if ($wasPublished !== (bool) $data['is_published']) {
            $course = $assessment->loadMissing('section.course')->section?->course?->name;
            app(AuditLogger::class)->log($data['is_published'] ? 'assessment_published' : 'assessment_unpublished', [
                'module' => 'assessment',
                'description' => ($data['is_published'] ? 'Mempublikasikan' : 'Membatalkan publikasi').' asesmen '
                    .trim($assessment->title.($course ? " {$course}" : '')),
                'entity' => $assessment,
            ]);

            if (! $wasPublished && (bool) $data['is_published']) {
                app(\App\Services\NotificationService::class)->notifyNewAssignment($assessment->fresh(), $request->user());
            }
        }

        return response()->json(['data' => $assessment->fresh()]);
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

        $data = $this->validatedQuestionPayload($request);

        $question = DB::transaction(function () use ($assessment, $data) {
            $question = $assessment->questions()->create([
                'type' => $data['type'],
                'prompt' => $data['prompt'],
                'points' => $data['points'],
                'correct_answer' => $data['correct_answer'] ?? null,
                'position' => $data['position'] ?? ($assessment->questions()->count() + 1),
            ]);

            $this->syncQuestionOptions($question, $data);

            return $question;
        });

        return response()->json([
            'data' => $question->load('options'),
        ], 201);
    }

    public function updateQuestion(Request $request, Question $question)
    {
        $this->authorize('manage', $question->assessment->section->course);

        $data = $this->validatedQuestionPayload($request);

        DB::transaction(function () use ($question, $data) {
            $payload = [
                'type' => $data['type'],
                'prompt' => $data['prompt'],
                'points' => $data['points'],
                'correct_answer' => $data['correct_answer'] ?? null,
            ];
            if (array_key_exists('position', $data)) {
                $payload['position'] = $data['position'];
            }
            $question->update($payload);

            $this->syncQuestionOptions($question, $data, true);
        });

        return response()->json(['data' => $question->fresh('options')]);
    }

    public function destroyQuestion(Question $question)
    {
        $this->authorize('manage', $question->assessment->section->course);
        $question->delete();

        return response()->noContent();
    }

    public function courseProgress(Course $course)
    {
        $this->authorize('manage', $course);

        $materialIds = $course->sections()->with('materials:id,section_id')->get()
            ->flatMap(fn ($section) => $section->materials->pluck('id'));
        $assessmentIds = $course->sections()->with('assessments:id,section_id')->get()
            ->flatMap(fn ($section) => $section->assessments->pluck('id'));

        $students = Student::query()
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
            ->get();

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
                ->get()
                ->groupBy('student_id');

        $totalMaterials = $materialIds->count();

        return response()->json([
            'data' => [
                'course_id' => $course->id,
                'course_name' => $course->name,
                'materials_total' => $totalMaterials,
                'assessments_total' => $assessmentIds->count(),
                'students' => $students->map(function (Student $student) use ($completedCounts, $submissionStats, $totalMaterials) {
                    $completed = (int) ($completedCounts[$student->id] ?? 0);
                    $studentSubmissions = $submissionStats->get($student->id, collect());

                    return [
                        'student_id' => $student->id,
                        'name' => $student->user?->name,
                        'nisn' => $student->nisn,
                        'class_room' => $student->classRoom?->name,
                        'materials_completed' => $completed,
                        'progress_percent' => $totalMaterials === 0 ? 0 : round($completed / $totalMaterials * 100, 2),
                        'submissions_count' => $studentSubmissions->count(),
                        'graded_count' => $studentSubmissions->where('status', 'graded')->count(),
                    ];
                })->values(),
            ],
        ]);
    }

    public function submissions(Request $request, GradeReportService $reports)
    {
        $teacher = $request->user()->teacher;
        $filters = $reports->validateFilters($request);

        $submissions = $reports->query($filters, $teacher)->get()->each(function (Submission $submission) use ($reports) {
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

        $maximumScore = (float) $submission->assessment
            ->questions
            ->sum('points');

        if ($maximumScore > 0 && (float) $data['score'] > min(100, $maximumScore)) {
            throw ValidationException::withMessages([
                'score' => [
                    'Nilai tidak boleh melebihi 100 atau total poin soal.',
                ],
            ]);
        }

        $isDraft = (bool) ($data['is_draft'] ?? false);

        if ($isDraft) {
            $submission->update([
                'score' => (float) $data['score'],
                'feedback' => $data['feedback'] ?? null,
                'rubric_scores' => $data['rubric_scores'] ?? $submission->rubric_scores,
                'is_draft_grade' => true,
            ]);
        } else {
            $service->manualGrade(
                $submission,
                (float) $data['score'],
                $data['feedback'] ?? null
            );

            $submission->update([
                'rubric_scores' => $data['rubric_scores'] ?? $submission->rubric_scores,
                'is_draft_grade' => false,
            ]);
        }

        return response()->json([
            'data' => $submission->fresh(),
        ]);
    }

    private function validatedMaterialPayload(Request $request, UploadPolicy $uploads, ?string $existingFilePath = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'type' => ['required', 'in:text,pdf,video,audio,file'],
            'body' => ['nullable', 'string'],
            'file_path' => ['nullable', 'string', 'max:2048'],
            'file' => ['nullable', 'file', 'max:51200'],
            'target_grade' => ['required', 'integer', 'in:7,8,9'],
            'target_classes' => ['nullable', 'array'],
        ]);

        if ($request->hasFile('file')) {
            $category = $uploads->validate($request->file('file'));
            if (($data['type'] === 'pdf' && $category !== 'pdf')
                || ($data['type'] === 'audio' && $category !== 'audio')
                || ($data['type'] === 'video' && $category !== 'video')) {
                throw ValidationException::withMessages(['file' => ['Jenis file tidak sesuai dengan tipe materi.']]);
            }
            $data['file_path'] = $request->file('file')->store('materials', 'public');
        } elseif (empty($data['file_path']) && $existingFilePath !== null) {
            $data['file_path'] = $existingFilePath;
        }

        if ($data['type'] !== 'text' && empty($data['file_path'])) {
            throw ValidationException::withMessages(['file' => ['Materi non-teks wajib memiliki file atau URL file.']]);
        }

        unset($data['file']);

        return $data;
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

        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'assessment_type' => ['required', 'in:practice,midterm,final,daily_exam'],
            'target_grade' => ['required', 'integer', 'in:7,8,9'],
            'is_exam' => ['nullable', 'boolean'],
            'is_published' => ['required', 'boolean'],
            'require_fullscreen' => ['sometimes', 'boolean'],
            'anti_copy_paste' => ['sometimes', 'boolean'],
            'allow_late_submission' => ['sometimes', 'boolean'],
            'late_penalty_per_day' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'start_at' => ['nullable', 'date'],
            'end_at' => $endAtRules,
            'maximum_attempt' => ['nullable', 'integer', 'min:1'],
            'passing_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'grades_published' => ['sometimes', 'boolean'],
        ]);
    }

    private function validatedQuestionPayload(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:multiple_choice,true_false,essay,file_upload'],
            'prompt' => ['required', 'string'],
            'points' => ['required', 'numeric', 'min:0', 'max:100'],
            'correct_answer' => ['nullable', 'string'],
            'position' => ['sometimes', 'integer', 'min:1'],
            'options' => ['nullable', 'array'],
            'options.*.text' => ['required_with:options', 'string'],
            'options.*.is_correct' => ['sometimes', 'boolean'],
        ]);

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

    private function syncQuestionOptions(Question $question, array $data, bool $replace = false): void
    {
        if ($replace) {
            $question->options()->delete();
        }

        if ($data['type'] !== 'multiple_choice') {
            return;
        }

        foreach ($data['options'] ?? [] as $option) {
            $question->options()->create([
                'option_text' => $option['text'],
                'is_correct' => $option['is_correct'] ?? false,
            ]);
        }
    }

    private function activeTeacherCourses($teacher)
    {
        return $teacher->courses()
            ->where('is_deleted', false)
            ->where(function ($query) {
                $query->whereNull('teaching_assignment_id')
                    ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
            })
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
            ->get();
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
                        'homeroom_teacher' => $item->classRoom?->homeroomTeacher?->user?->only(['id', 'name']),
                        'students_count' => $item->class_room_id !== null
                            ? max((int) ($studentCountByClass[$item->class_room_id] ?? 0), (int) ($item->students_count ?? 0))
                            : (int) ($item->students_count ?? 0),
                    ])->values()->all(),
                ]);
            })
            ->values()
            ->all();
    }

    private function siblingCoursesFor(Course $course): \Illuminate\Support\Collection
    {
        $subjectId = $course->teachingAssignment?->subject_id;
        if ($subjectId === null) {
            return collect([$course->loadCount('students')]);
        }

        return Course::where('is_deleted', false)
            ->where('teacher_id', $course->teacher_id)
            ->where('academic_year_id', $course->academic_year_id)
            ->where('target_grade', $course->target_grade)
            ->whereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false)->where('subject_id', $subjectId))
            ->with('classRoom')
            ->withCount('students')
            ->get()
            ->sortBy(fn (Course $item) => $item->classRoom?->name ?? '')
            ->values();
    }

    private function teacherExamsQuery($teacher, string $status = 'scheduled', bool $publishedOnly = false): array
    {
        $now = now();

        $query = Assessment::query()
            ->where(function ($q) {
                $q->where('is_exam', true)
                    ->orWhereIn('assessment_type', ['midterm', 'final', 'daily_exam']);
            })
            ->whereHas('section.course', function ($q) use ($teacher) {
                $q->where('teacher_id', $teacher->id)
                    ->where('is_deleted', false)
                    ->where(function ($taQuery) {
                        $taQuery->whereNull('teaching_assignment_id')
                            ->orWhereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false));
                    });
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

        return $query
            ->orderByRaw('COALESCE(start_at, end_at) ASC')
            ->get()
            ->map(function (Assessment $assessment) use ($now) {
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

                $classRooms = $classRoom ? [$classRoom->only(['id', 'name', 'grade_level'])] : [];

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
                    'class_room_names' => $classRoom?->name ?? '',
                ];
            })
            ->values()
            ->all();
    }
}
