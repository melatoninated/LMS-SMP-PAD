<?php

namespace App\Services;

use App\Models\Submission;
use App\Models\Teacher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class GradeReportService
{
    public function validateFilters(Request $request, bool $allowTeacherFilter = false): array
    {
        $rules = [
            'class_room_id' => ['nullable', 'integer', 'exists:class_rooms,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'assessment_id' => ['nullable', 'integer', 'exists:assessments,id'],
            'status' => ['nullable', 'string', 'in:in_progress,submitted,graded,auto_submitted'],
        ];

        if ($allowTeacherFilter) {
            $rules['teacher_id'] = ['nullable', 'integer', 'exists:teachers,id'];
        }

        return $request->validate($rules);
    }

    public function query(array $filters = [], ?Teacher $teacher = null): Builder
    {
        $teacherId = $teacher?->id ?? ($filters['teacher_id'] ?? null);

        return Submission::query()
            ->with([
                'student.user',
                'student.classRoom',
                'assessment.section.course.teacher.user',
                'assessment.section.course.classRoom',
                'assessment.section.course.teachingAssignment.subject',
                'assessment.section.course.academicYear',
                'answers.question',
            ])
            ->whereHas('student', fn (Builder $q) => $q->where('is_deleted', false))
            ->whereHas('assessment.section.course', function (Builder $q) use ($teacherId, $filters) {
                $q->where('is_deleted', false);

                if ($teacherId !== null) {
                    $q->where('teacher_id', $teacherId);
                }

                if (! empty($filters['course_id'])) {
                    $q->where('id', $filters['course_id']);
                }

                if (! empty($filters['academic_year_id'])) {
                    $q->where('academic_year_id', $filters['academic_year_id']);
                }

                if (! empty($filters['subject_id'])) {
                    $q->whereHas('teachingAssignment', fn (Builder $ta) => $ta->where('subject_id', $filters['subject_id']));
                }
            })
            ->when(! empty($filters['assessment_id']), fn (Builder $q) => $q->where('assessment_id', $filters['assessment_id']))
            ->when(! empty($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(! empty($filters['class_room_id']), function (Builder $q) use ($filters) {
                $classRoomId = (int) $filters['class_room_id'];
                $q->where(function (Builder $sub) use ($classRoomId) {
                    $sub->whereHas('assessment.section.course', fn (Builder $c) => $c->where('class_room_id', $classRoomId))
                        ->orWhere(function (Builder $fallback) use ($classRoomId) {
                            $fallback->whereHas('assessment.section.course', fn (Builder $c) => $c->whereNull('class_room_id'))
                                ->whereHas('student', fn (Builder $s) => $s->where('class_room_id', $classRoomId));
                        });
                });
            })
            ->latest('submitted_at')
            ->latest('id');
    }

    public function buildReport(array $filters = [], ?Teacher $teacher = null): array
    {
        $submissions = $this->query($filters, $teacher)->get();

        $rows = $submissions->map(fn (Submission $submission) => $this->formatRow($submission));

        $recapByClass = $rows
            ->groupBy(fn (array $row) => $row['class_room_id'] ?? 0)
            ->map(function (Collection $group) {
                $first = $group->first();
                $graded = $group->filter(fn (array $row) => $row['score'] !== null);
                $withKktp = $graded->filter(fn (array $row) => $row['kktp'] !== null);
                $passedCount = $withKktp->where('kktp_status', 'tuntas')->count();
                $failedCount = $withKktp->where('kktp_status', 'belum_tuntas')->count();

                return [
                    'class_room_id' => $first['class_room_id'],
                    'class_room_name' => $first['class_room_name'],
                    'grade_level' => $first['grade_level'],
                    'total_submissions' => $group->count(),
                    'graded_count' => $graded->count(),
                    'pending_grading_count' => $group->whereIn('status', ['submitted', 'auto_submitted'])->whereNull('score')->count(),
                    'average_score' => $graded->isNotEmpty() ? round($graded->avg('score'), 2) : null,
                    'highest_score' => $graded->isNotEmpty() ? (float) $graded->max('score') : null,
                    'lowest_score' => $graded->isNotEmpty() ? (float) $graded->min('score') : null,
                    'passed_count' => $passedCount,
                    'failed_count' => $failedCount,
                    'pass_rate_percent' => $withKktp->isNotEmpty() ? round($passedCount / $withKktp->count() * 100, 2) : null,
                ];
            })
            ->sortBy([['grade_level', 'asc'], ['class_room_name', 'asc']])
            ->values();

        return [
            'summary' => [
                'total_submissions' => $rows->count(),
                'graded_count' => $rows->whereNotNull('score')->count(),
                'passed_count' => $rows->where('kktp_status', 'tuntas')->count(),
                'failed_count' => $rows->where('kktp_status', 'belum_tuntas')->count(),
            ],
            'recap_by_class' => $recapByClass,
            'submissions' => $rows->values(),
        ];
    }

    public function formatRow(Submission $submission): array
    {
        $assessment = $submission->assessment;
        $course = $assessment?->section?->course;
        $classRoom = $course?->classRoom ?? $submission->student?->classRoom;
        $subject = $course?->teachingAssignment?->subject;
        $score = $submission->score !== null ? (float) $submission->score : null;
        $kktp = $assessment?->passing_score !== null ? (float) $assessment->passing_score : null;
        $kktpStatus = $this->resolveKktpStatus($score, $kktp);

        return [
            'submission_id' => $submission->id,
            'student_id' => $submission->student_id,
            'student_name' => $submission->student?->user?->name,
            'nisn' => $submission->student?->nisn,
            'class_room_id' => $classRoom?->id,
            'class_room_name' => $classRoom?->name ?? 'Tanpa Rombel',
            'grade_level' => $classRoom?->grade_level ?? $course?->target_grade,
            'academic_year_id' => $course?->academic_year_id,
            'academic_year_name' => $course?->academicYear?->name,
            'subject_id' => $subject?->id,
            'subject_name' => $subject?->name ?? $course?->name,
            'course_id' => $course?->id,
            'course_name' => $course?->name,
            'teacher_id' => $course?->teacher_id,
            'teacher_name' => $course?->teacher?->user?->name,
            'assessment_id' => $assessment?->id,
            'assessment_title' => $assessment?->title,
            'assessment_type' => $assessment?->assessment_type,
            'attempt_no' => $submission->attempt_no,
            'submitted_at' => $submission->submitted_at?->toIso8601String(),
            'score' => $score,
            'kktp' => $kktp,
            'kktp_status' => $kktpStatus,
            'is_passed' => $kktpStatus === 'tuntas' ? true : ($kktpStatus === 'belum_tuntas' ? false : null),
            'status' => $submission->status,
            'feedback' => $submission->feedback,
        ];
    }

    public function resolveKktpStatus(?float $score, ?float $kktp): string
    {
        if ($score === null) {
            return 'belum_dinilai';
        }

        if ($kktp === null) {
            return 'tidak_ada_kktp';
        }

        return $score >= $kktp ? 'tuntas' : 'belum_tuntas';
    }
}
