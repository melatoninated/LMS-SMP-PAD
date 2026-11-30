<?php

namespace App\Services;

use App\Models\Answer;
use App\Models\Assessment;
use App\Models\AssessmentDraft;
use App\Models\Course;
use App\Models\ExamSession;
use App\Models\Material;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Student;
use App\Models\Submission;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Services\AuditLogger;

class AssessmentService
{
    public function canStudentViewCourse(Student $student, Course $course): bool
    {
        $year = app(AcademicYearService::class)->active();
        if (! $year || ! $course->is_active || $course->is_deleted) return false;
        if ($course->academic_year_id !== null && $course->class_room_id !== null) {
            if ($course->academic_year_id === $year->id) return $student->class_room_id === $course->class_room_id;
            return $student->classHistories()->where('academic_year_id', $course->academic_year_id)->where('class_room_id', $course->class_room_id)->exists();
        }
        $grade = app(AcademicYearService::class)->studentExpectedGrade($student);
        return $grade !== null && $course->target_grade <= $grade;
    }

    /**
     * Course (the owner course or a sibling rombel course of the same group)
     * through which the student sees the assessment. Null when not visible.
     */
    public function studentViewerCourseForAssessment(Student $student, Assessment $assessment): ?Course
    {
        $course = $assessment->section?->course;
        if (! $course) {
            return null;
        }

        $groups = app(CourseGroupService::class);

        return $groups->viewerCourseForStudent($student, $course, $groups->assessmentTargets($assessment));
    }

    public function canStudentViewMaterial(Student $student, Material $material): bool
    {
        $groups = app(CourseGroupService::class);
        $course = $material->section?->course;

        if (! $course || ! $groups->materialIsPublished($material)) {
            return false;
        }

        return $groups->viewerCourseForStudent($student, $course, $groups->materialTargets($material)) !== null;
    }

    public function canStudentAccess(Student $student, Assessment $assessment): bool
    {
        if (! $assessment->is_published) {
            return false;
        }

        // New courses are bound to a specific rombel and academic year. A
        // historical course remains readable only if the student was enrolled
        // in that rombel for the course year. Grouped (multi-rombel) content
        // is visible through the student's own sibling course (target_classes).
        return $this->studentViewerCourseForAssessment($student, $assessment) !== null;
    }

    public function canStudentAttempt(Student $student, Assessment $assessment): bool
    {
        if (! $assessment->is_published) {
            return false;
        }

        $viewer = $this->studentViewerCourseForAssessment($student, $assessment);
        if ($viewer === null) {
            return false;
        }

        $activeYear = app(AcademicYearService::class)->active();
        if ($viewer->academic_year_id !== null) {
            return $viewer->academic_year_id === $activeYear?->id
                && $viewer->class_room_id === $student->class_room_id;
        }

        return $assessment->target_grade === app(AcademicYearService::class)->studentExpectedGrade($student);
    }

    /**
     * Memeriksa apakah assessment sedang berada dalam jadwal pengerjaan.
     */
    public function assertWithinSchedule(Assessment $assessment): void
    {
        $now = now();

        if ($assessment->start_at !== null) {
            abort_if(
                $now->lt($assessment->start_at),
                403,
                'Assessment belum dimulai.'
            );
        }

        if ($assessment->end_at !== null) {
            abort_if(
                $now->gte($assessment->end_at),
                403,
                'Waktu pengerjaan assessment sudah berakhir.'
            );
        }
    }

    /**
     * Mengumpulkan jawaban siswa.
     *
     * Untuk ujian, submission harus memiliki sesi ujian aktif.
     * Parameter session digunakan oleh proses auto-submit.
     */
    public function submit(
        Student $student,
        Assessment $assessment,
        array $payload,
        bool $auto = false,
        ?ExamSession $session = null
    ): Submission {
        abort_unless(
            $this->canStudentAttempt($student, $assessment),
            403,
            'Siswa tidak dapat mengerjakan assessment ini.'
        );

        if (! $auto) {
            $this->assertWithinSchedule($assessment);
        }

        return DB::transaction(function () use (
            $student,
            $assessment,
            $payload,
            $auto,
            $session
        ) {
            $answers = $payload['answers'] ?? [];
            if ($auto) {
                $answers = AssessmentDraft::where('assessment_id', $assessment->id)
                    ->where('student_id', $student->id)
                    ->first()?->answers ?? $answers;
            }

            if ($assessment->is_exam) {
                $session = $session
                    ? ExamSession::whereKey($session->id)
                        ->lockForUpdate()
                        ->firstOrFail()
                    : ExamSession::where('assessment_id', $assessment->id)
                        ->where('student_id', $student->id)
                        ->where('status', 'active')
                        ->lockForUpdate()
                        ->first();

                abort_unless(
                    $session !== null
                    && $session->assessment_id === $assessment->id
                    && $session->student_id === $student->id
                    && $session->status === 'active',
                    403,
                    'Tidak ada sesi ujian aktif.'
                );

                if (! $auto) {
                    abort_if(
                        now()->gte($session->expires_at),
                        403,
                        'Waktu ujian sudah habis.'
                    );
                }

                $attemptNo = $session->attempt_no;
            } else {
                $attemptNo = (
                    Submission::where('assessment_id', $assessment->id)
                        ->where('student_id', $student->id)
                        ->max('attempt_no') ?? 0
                ) + 1;
            }

            $maximumAttempt = max(1, (int) ($assessment->maximum_attempt ?? 1));

            abort_if(
                $attemptNo > $maximumAttempt,
                403,
                'Batas maksimal percobaan assessment sudah tercapai.'
            );

            $alreadySubmitted = Submission::where('assessment_id', $assessment->id)
                ->where('student_id', $student->id)
                ->where('attempt_no', $attemptNo)
                ->exists();

            abort_if(
                $alreadySubmitted,
                409,
                'Percobaan ini sudah dikumpulkan.'
            );

            $submission = Submission::create([
                'assessment_id' => $assessment->id,
                'student_id' => $student->id,
                'attempt_no' => $attemptNo,
                'submitted_at' => now(),
                'status' => $auto ? 'auto_submitted' : 'submitted',
            ]);

            $score = 0;
            $needsManual = false;

            $assessment->questions()
                ->with('options')
                ->get()
                ->each(function (Question $question) use (
                    $submission,
                $answers,
                $payload,
                    &$score,
                    &$needsManual
                ) {
                    $answer = $answers[$question->id] ?? null;
                    $uploadedFile = ($payload['files'][$question->id] ?? null);

                    $isCorrect = null;
                    $points = null;

                    if ($question->type === 'multiple_choice') {
                        $option = QuestionOption::where(
                            'question_id',
                            $question->id
                        )
                            ->whereKey($answer)
                            ->first();

                        $isCorrect = (bool) $option?->is_correct;
                        $points = $isCorrect ? $question->points : 0;
                    } elseif ($question->type === 'true_false') {
                        $isCorrect = strtolower((string) $answer)
                            === strtolower((string) $question->correct_answer);

                        $points = $isCorrect ? $question->points : 0;
                    } else {
                        $needsManual = true;
                    }

                    $filePath = null;
                    if ($question->type === 'file_upload' && $uploadedFile instanceof UploadedFile) {
                        app(UploadPolicy::class)->validate($uploadedFile, "files.{$question->id}");
                        $filePath = $uploadedFile->store('assessment-answers', 'public');
                    }

                    if ($points !== null) {
                        $score += $points;
                    }

                    Answer::create([
                        'submission_id' => $submission->id,
                        'question_id' => $question->id,
                        'answer_text' => is_scalar($answer)
                            ? (string) $answer
                            : null,
                        'file_path' => $filePath,
                        'is_correct' => $isCorrect,
                        'points_awarded' => $points,
                    ]);
                });

            if ($needsManual) {
                $submission->update([
                    'status' => $auto ? 'auto_submitted' : 'submitted',
                    'score' => null,
                ]);
            } else {
                $submission->update([
                    'status' => 'graded',
                    'score' => $score,
                ]);

                DB::table('grades')->insert([
                    'submission_id' => $submission->id,
                    'score' => $score,
                    'status' => 'final',
                    'graded_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            if ($assessment->is_exam && $session !== null) {
                $session->update([
                    'status' => $auto ? 'expired' : 'submitted',
                    'submitted_at' => now(),
                ]);
            }

            AssessmentDraft::where('assessment_id', $assessment->id)
                ->where('student_id', $student->id)
                ->delete();

            $course = $assessment->loadMissing('section.course')->section?->course?->name;
            $label = trim($assessment->title.($course ? " {$course}" : ''));
            app(AuditLogger::class)->log($auto ? 'exam_auto_submitted' : 'assessment_submitted', [
                'user' => $student->user,
                'module' => $auto ? 'exam' : 'assessment',
                'description' => $auto
                    ? "Ujian {$label} dikumpulkan otomatis oleh sistem"
                    : "Mengumpulkan asesmen {$label}",
                'entity' => $assessment,
            ]);

            $fresh = $submission->fresh();

            DB::afterCommit(function () use ($fresh, $assessment) {
                app(NotificationService::class)->notifyTeacherSubmission($fresh, $assessment);
            });

            return $fresh;
        });
    }

    /**
     * Memberikan nilai secara manual (final atau draf) kepada submission.
     *
     * - Skor per soal dari rubric_scores disinkronkan ke answers.points_awarded.
     * - Draf: is_draft_grade = true, status "graded" diturunkan kembali ke
     *   "submitted", dan baris tabel grades ditandai "draft".
     * - Final: status "graded", is_draft_grade = false, grades.status = "final".
     */
    public function manualGrade(
        Submission $submission,
        float $score,
        ?string $feedback,
        ?array $rubricScores = null,
        bool $isDraft = false
    ): void {
        DB::transaction(function () use ($submission, $score, $feedback, $rubricScores, $isDraft) {
            $attributes = [
                'score' => $score,
                'feedback' => $feedback,
                'is_draft_grade' => $isDraft,
            ];

            if ($rubricScores !== null) {
                $attributes['rubric_scores'] = $rubricScores;
            }

            if (! $isDraft) {
                $attributes['status'] = 'graded';
            } elseif ($submission->status === 'graded') {
                $attributes['status'] = 'submitted';
            }

            $submission->update($attributes);

            $this->syncRubricScoresToAnswers($submission, $rubricScores ?? []);

            $teacherId = Auth::user()?->teacher?->id;

            if ($isDraft) {
                DB::table('grades')
                    ->where('submission_id', $submission->id)
                    ->update([
                        'teacher_id' => $teacherId,
                        'score' => $score,
                        'feedback' => $feedback,
                        'status' => 'draft',
                        'updated_at' => now(),
                    ]);

                return;
            }

            DB::table('grades')->updateOrInsert(
                ['submission_id' => $submission->id],
                [
                    'teacher_id' => $teacherId,
                    'score' => $score,
                    'feedback' => $feedback,
                    'status' => 'final',
                    'graded_at' => now(),
                    'updated_at' => now(),
                    'created_at' => now(),
                ]
            );
        });
    }

    /**
     * @param  array<int, array{question_id?: int|null, score?: float|int|null}>  $rubricScores
     */
    private function syncRubricScoresToAnswers(Submission $submission, array $rubricScores): void
    {
        $questions = $submission->assessment->questions()->get()->keyBy('id');
        $answers = $submission->answers()->get()->keyBy('question_id');

        foreach ($rubricScores as $item) {
            $questionId = isset($item['question_id']) ? (int) $item['question_id'] : null;
            if (! $questionId || ! array_key_exists('score', $item) || $item['score'] === null) {
                continue;
            }

            $question = $questions->get($questionId);
            if (! $question) {
                continue;
            }

            $points = max(0.0, min((float) $item['score'], (float) $question->points));
            $answer = $answers->get($questionId);

            $values = ['points_awarded' => $points];

            if ($answer) {
                $answer->update($values);
            } else {
                Answer::create($values + [
                    'submission_id' => $submission->id,
                    'question_id' => $questionId,
                ]);
            }
        }
    }
}
