<?php

namespace App\Http\Controllers\Api;

use App\Exports\GradesExport;
use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\Material;
use App\Models\Question;
use App\Models\Section;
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

        return response()->json([
            'data' => [
                'courses' => $teacher->courses()->where('is_deleted', false)->withCount('students')->get(),
                'need_grading' => Submission::whereHas(
                    'assessment.section.course',
                    fn ($q) => $q->where('teacher_id', $teacher->id)
                )
                    ->where('status', 'submitted')
                    ->count(),
                'alerts' => [
                    'submissions_need_grading' => Submission::whereHas(
                        'assessment.section.course', fn ($q) => $q->where('teacher_id', $teacher->id)
                    )->where('status', 'submitted')->count(),
                ],
            ],
        ]);
    }

    public function courses(Request $request)
    {
        return response()->json([
            'data' => $request->user()->teacher
                ->courses()->where('is_deleted', false)
                ->withCount('students')
                ->get(),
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

        return response()->json([
            'data' => $course->load(
                'sections.materials',
                'sections.assessments.questions.options'
            ),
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
                'position' => $assessment->questions()->count() + 1,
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
            $question->update([
                'type' => $data['type'],
                'prompt' => $data['prompt'],
                'points' => $data['points'],
                'correct_answer' => $data['correct_answer'] ?? null,
            ]);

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
        ]);

        $submission->loadMissing('assessment.questions');

        $maximumScore = (float) $submission->assessment
            ->questions
            ->sum('points');

        if ((float) $data['score'] > min(100, $maximumScore)) {
            throw ValidationException::withMessages([
                'score' => [
                    'Nilai tidak boleh melebihi 100 atau total poin soal.',
                ],
            ]);
        }

        $service->manualGrade(
            $submission,
            (float) $data['score'],
            $data['feedback'] ?? null
        );

        return response()->json([
            'data' => $submission->fresh(),
        ]);
    }

    private function validatedMaterialPayload(Request $request, UploadPolicy $uploads, ?string $existingFilePath = null): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:text,pdf,video,audio,file'],
            'body' => ['nullable', 'string'],
            'file_path' => ['nullable', 'string', 'max:2048'],
            'file' => ['nullable', 'file', 'max:51200'],
            'target_grade' => ['required', 'integer', 'in:7,8,9'],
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
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'start_at' => ['nullable', 'date'],
            'end_at' => $endAtRules,
            'maximum_attempt' => ['nullable', 'integer', 'min:1'],
            'passing_score' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
    }

    private function validatedQuestionPayload(Request $request): array
    {
        $data = $request->validate([
            'type' => ['required', 'in:multiple_choice,true_false,essay,file_upload'],
            'prompt' => ['required', 'string'],
            'points' => ['required', 'numeric', 'min:0', 'max:100'],
            'correct_answer' => ['nullable', 'string'],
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
}
