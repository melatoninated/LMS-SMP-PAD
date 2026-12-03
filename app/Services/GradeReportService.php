<?php

namespace App\Services;

use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\Scopes\SemesterScope;
use App\Models\Semester;
use App\Models\Submission;
use App\Models\Teacher;
use App\Support\SchemaColumns;
use App\Support\SemesterContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class GradeReportService
{
    public function validateFilters(Request $request, bool $allowTeacherFilter = false): array
    {
        $rules = [
            'class_room_id' => ['nullable', 'integer', 'exists:class_rooms,id'],
            'class_room_ids' => ['nullable', 'array'],
            'class_room_ids.*' => ['integer', 'exists:class_rooms,id'],
            'grade_level' => ['nullable', 'integer', 'in:7,8,9'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'course_id' => ['nullable', 'integer', 'exists:courses,id'],
            'course_ids' => ['nullable', 'array'],
            'course_ids.*' => ['integer', 'exists:courses,id'],
            'assessment_id' => ['nullable', 'integer', 'exists:assessments,id'],
            'status' => ['nullable', 'string', 'in:in_progress,submitted,graded,auto_submitted'],
        ];

        if ($allowTeacherFilter) {
            $rules['teacher_id'] = ['nullable', 'integer', 'exists:teachers,id'];
        }

        $filters = $request->validate($rules);

        // Normalise single + array filters into one list each.
        foreach (['class_room' => 'class_room_ids', 'course' => 'course_ids'] as $single => $plural) {
            $ids = collect($filters[$plural] ?? [])
                ->when(! empty($filters["{$single}_id"]), fn (Collection $c) => $c->push($filters["{$single}_id"]))
                ->map(fn ($id) => (int) $id)
                ->filter()
                ->unique()
                ->values()
                ->all();

            $filters[$plural] = $ids;
        }

        return $filters;
    }

    public function query(array $filters = [], ?Teacher $teacher = null): Builder
    {
        $teacherId = $teacher?->id ?? ($filters['teacher_id'] ?? null);
        $courseIds = $filters['course_ids'] ?? (! empty($filters['course_id']) ? [(int) $filters['course_id']] : []);
        $classRoomIds = $filters['class_room_ids'] ?? (! empty($filters['class_room_id']) ? [(int) $filters['class_room_id']] : []);
        $semester = ! empty($filters['semester_id']) ? Semester::find((int) $filters['semester_id']) : null;
        $gradeLevel = ! empty($filters['grade_level']) ? (int) $filters['grade_level'] : null;

        return Submission::query()
            ->with([
                'student.user',
                'student.classRoom',
                'assessment.section' => function ($q) use ($semester) {
                    if ($semester !== null) {
                        $q->withoutGlobalScope(SemesterScope::class);
                    }
                    $q->with([
                        'semester:id,name,semester_number',
                        'course.teacher.user',
                        'course.classRoom',
                        'course.teachingAssignment.subject',
                        'course.academicYear',
                    ]);
                },
                'answers.question',
            ])
            ->whereHas('student', fn (Builder $q) => $q->where('is_deleted', false))
            ->when($courseIds !== [], fn (Builder $q) => $this->applyCourseFilter($q, $courseIds, $semester))
            ->tap(function (Builder $q) use ($teacherId, $filters, $semester) {
                $this->whereSection($q, $semester, function (Builder $s) use ($teacherId, $filters, $semester) {
                    if ($semester !== null && SchemaColumns::has('sections', 'semester_id')) {
                        $s->where(fn (Builder $sem) => $sem->whereNull('sections.semester_id')->orWhere('sections.semester_id', $semester->id));
                    }

                    $s->whereHas('course', function (Builder $c) use ($teacherId, $filters, $semester) {
                        $c->where('is_deleted', false);

                        if ($teacherId !== null) {
                            $c->where('teacher_id', $teacherId);
                        }

                        if (! empty($filters['academic_year_id'])) {
                            $c->where('academic_year_id', (int) $filters['academic_year_id']);
                        }

                        if ($semester !== null) {
                            $c->where('academic_year_id', $semester->academic_year_id);
                        }

                        if (! empty($filters['subject_id'])) {
                            $c->whereHas('teachingAssignment', fn (Builder $ta) => $ta->where('subject_id', $filters['subject_id']));
                        }
                    });
                });
            })
            ->when(! empty($filters['assessment_id']), fn (Builder $q) => $q->where('assessment_id', $filters['assessment_id']))
            ->when(! empty($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when($gradeLevel !== null, function (Builder $q) use ($gradeLevel, $semester) {
                $q->where(function (Builder $sub) use ($gradeLevel, $semester) {
                    $this->whereSection($sub, $semester, function (Builder $s) use ($gradeLevel) {
                        $s->whereHas('course.classRoom', fn (Builder $c) => $c->where('grade_level', $gradeLevel));
                    });

                    $sub->orWhere(function (Builder $legacy) use ($gradeLevel, $semester) {
                        $this->whereSection($legacy, $semester, function (Builder $s) {
                            $s->whereHas('course', fn (Builder $c) => $c->whereNull('class_room_id'));
                        });

                        $legacy->where(function (Builder $fallback) use ($gradeLevel, $semester) {
                            $fallback->whereHas('student.classRoom', fn (Builder $c) => $c->where('grade_level', $gradeLevel))
                                ->orWhere(function (Builder $noStudentClass) use ($gradeLevel, $semester) {
                                    $noStudentClass->whereHas('student', fn (Builder $s) => $s->whereNull('class_room_id'));
                                    $this->whereSection($noStudentClass, $semester, function (Builder $s) use ($gradeLevel) {
                                        $s->whereHas('course', fn (Builder $c) => $c->where('target_grade', $gradeLevel));
                                    });
                                });
                        });
                    });
                });
            })
            ->when($classRoomIds !== [], function (Builder $q) use ($classRoomIds, $semester) {
                $classYears = ClassRoom::whereIn('id', $classRoomIds)->pluck('academic_year_id', 'id');

                $q->where(function (Builder $sub) use ($classRoomIds, $classYears, $semester) {
                    // Course bound to the rombel.
                    $this->whereSection($sub, $semester, function (Builder $s) use ($classRoomIds) {
                        $s->whereHas('course', fn (Builder $c) => $c->whereIn('class_room_id', $classRoomIds));
                    });

                    // Legacy course without rombel, or grouped (multi-rombel)
                    // content owned by a sibling course: use the student's rombel
                    // for the same academic year.
                    foreach ($classRoomIds as $classRoomId) {
                        $yearId = $classYears[$classRoomId] ?? null;
                        $sub->orWhere(function (Builder $fallback) use ($classRoomId, $yearId, $semester) {
                            $fallback->whereHas('student', fn (Builder $s) => $s->where('class_room_id', $classRoomId));
                            $this->whereSection($fallback, $semester, function (Builder $s) use ($yearId) {
                                $s->whereHas('course', function (Builder $c) use ($yearId) {
                                    $c->where(function (Builder $cc) use ($yearId) {
                                        $cc->whereNull('class_room_id');
                                        if ($yearId !== null) {
                                            $cc->orWhere('academic_year_id', $yearId);
                                        }
                                    });
                                });
                            });
                        });
                    }
                });
            })
            ->latest('submitted_at')
            ->latest('id');
    }

    private function whereSection(Builder $query, ?Semester $semester, callable $callback): void
    {
        $query->whereHas('assessment', function (Builder $a) use ($semester, $callback) {
            $a->whereHas('section', function (Builder $s) use ($semester, $callback) {
                if ($semester !== null) {
                    $s->withoutGlobalScope(SemesterScope::class);
                }
                $callback($s);
            });
        });
    }

    /**
     * Course filter that also covers grouped (multi-rombel) content: submissions
     * to an assessment owned by a sibling course count for course X when the
     * student belongs to X's rombel.
     */
    private function applyCourseFilter(Builder $query, array $courseIds, ?Semester $semester = null): void
    {
        $groups = app(CourseGroupService::class);
        $courses = Course::whereIn('id', $courseIds)->get();

        $query->where(function (Builder $sub) use ($courses, $courseIds, $groups, $semester) {
            $this->whereSection($sub, $semester, fn (Builder $s) => $s->whereIn('course_id', $courseIds));

            foreach ($courses as $course) {
                if ($course->class_room_id === null) {
                    continue;
                }

                $siblingIds = $groups->siblings($course)->pluck('id')->reject(fn ($id) => (int) $id === (int) $course->id)->values()->all();
                if ($siblingIds === []) {
                    continue;
                }

                $sub->orWhere(function (Builder $grouped) use ($course, $siblingIds, $semester) {
                    $this->whereSection($grouped, $semester, fn (Builder $s) => $s->whereIn('course_id', $siblingIds));
                    $grouped->whereHas('student', fn (Builder $s) => $s->where('class_room_id', $course->class_room_id));
                });
            }
        });
    }

    public function buildReport(array $filters = [], ?Teacher $teacher = null): array
    {
        $submissions = $this->query($filters, $teacher)->get();

        $rows = $submissions->map(fn (Submission $submission) => $this->formatRow($submission));
        // Draft grades are not final: they are excluded from graded/average/KKTP figures.
        $isFinal = fn (array $row) => $row['score'] !== null && ! $row['is_draft_grade'];

        $recapByClass = $rows
            ->groupBy(fn (array $row) => $row['class_room_id'] ?? 0)
            ->map(function (Collection $group) use ($isFinal) {
                $first = $group->first();
                $graded = $group->filter($isFinal);
                $withKktp = $graded->filter(fn (array $row) => $row['kktp'] !== null);
                $passedCount = $withKktp->where('kktp_status', 'tuntas')->count();
                $failedCount = $withKktp->where('kktp_status', 'belum_tuntas')->count();

                return [
                    'class_room_id' => $first['class_room_id'],
                    'class_room_name' => $first['class_room_name'],
                    'grade_level' => $first['grade_level'],
                    'total_submissions' => $group->count(),
                    'graded_count' => $graded->count(),
                    'pending_grading_count' => $group
                        ->filter(fn (array $row) => in_array($row['status'], ['submitted', 'auto_submitted'], true)
                            && ($row['score'] === null || $row['is_draft_grade']))
                        ->count(),
                    'draft_count' => $group->where('is_draft_grade', true)->count(),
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

        $finalRows = $rows->filter($isFinal);

        return [
            'summary' => [
                'total_submissions' => $rows->count(),
                'graded_count' => $finalRows->count(),
                'draft_count' => $rows->where('is_draft_grade', true)->count(),
                'passed_count' => $finalRows->where('kktp_status', 'tuntas')->count(),
                'failed_count' => $finalRows->where('kktp_status', 'belum_tuntas')->count(),
            ],
            'recap_by_class' => $recapByClass,
            'submissions' => $rows->values(),
        ];
    }

    /**
     * Per-course learning summary for the admin "Ringkasan Pembelajaran per
     * Mata Pelajaran" table: published materials ("modul"), active assessments,
     * average material progress of the course's students, teacher NIP.
     */
    public function courseSummaries(array $filters = []): Collection
    {
        $groups = app(CourseGroupService::class);
        $classRoomIds = $filters['class_room_ids'] ?? [];
        $courseIds = $filters['course_ids'] ?? [];
        $gradeLevel = ! empty($filters['grade_level']) ? (int) $filters['grade_level'] : null;
        $semester = ! empty($filters['semester_id']) ? Semester::find((int) $filters['semester_id']) : null;
        $now = now();

        $semesterContext = app(SemesterContext::class);
        $previousSemester = $semesterContext->semester();

        if ($semester !== null) {
            $semesterContext->set($semester);
        }

        try {
            $courses = Course::query()
                ->where('is_deleted', false)
                ->with(['teacher.user:id,name', 'classRoom:id,name,grade_level', 'teachingAssignment.subject:id,name', 'academicYear:id,name'])
                ->when(! empty($filters['academic_year_id']), fn (Builder $q) => $q->where('academic_year_id', (int) $filters['academic_year_id']))
                ->when($semester !== null, fn (Builder $q) => $q->where('academic_year_id', $semester->academic_year_id))
                ->when($gradeLevel !== null, function (Builder $q) use ($gradeLevel) {
                    $q->where(function (Builder $sub) use ($gradeLevel) {
                        $sub->whereHas('classRoom', fn (Builder $c) => $c->where('grade_level', $gradeLevel))
                            ->orWhere(fn (Builder $legacy) => $legacy->whereNull('class_room_id')->where('target_grade', $gradeLevel));
                    });
                })
                ->when(! empty($filters['teacher_id']), fn (Builder $q) => $q->where('teacher_id', $filters['teacher_id']))
                ->when(! empty($filters['subject_id']), fn (Builder $q) => $q->whereHas('teachingAssignment', fn (Builder $ta) => $ta->where('subject_id', $filters['subject_id'])))
                ->when($classRoomIds !== [], fn (Builder $q) => $q->whereIn('class_room_id', $classRoomIds))
                ->when($courseIds !== [], fn (Builder $q) => $q->whereIn('id', $courseIds))
                ->get();

            return $courses->map(function (Course $course) use ($groups, $now) {
                $materialIds = $groups->visibleMaterials($course)->keys();
                $assessments = $groups->visibleAssessments($course);
                $activeAssessments = $assessments->filter(fn ($a) => ($a->start_at === null || $a->start_at <= $now)
                    && ($a->end_at === null || $a->end_at >= $now));
                $studentIds = $groups->studentsForCourse($course)->pluck('id');

                $averageProgress = null;
                if ($studentIds->isNotEmpty() && $materialIds->isNotEmpty()) {
                    $completed = \Illuminate\Support\Facades\DB::table('material_progress')
                        ->whereIn('student_id', $studentIds)
                        ->whereIn('material_id', $materialIds)
                        ->selectRaw('student_id, count(*) as done')
                        ->groupBy('student_id')
                        ->pluck('done', 'student_id');
                    $total = $materialIds->count();
                    $averageProgress = round($studentIds->avg(fn ($id) => min(100, ((int) ($completed[$id] ?? 0)) / $total * 100)), 2);
                }

                $subject = $course->teachingAssignment?->subject;

                return [
                    'course_id' => $course->id,
                    'course_name' => $course->name,
                    'subject_id' => $subject?->id,
                    'subject_name' => $subject?->name ?? $course->name,
                    'class_room_id' => $course->classRoom?->id,
                    'class_room_name' => $course->classRoom?->name,
                    'grade_level' => $course->classRoom?->grade_level ?? $course->target_grade,
                    'academic_year_id' => $course->academic_year_id,
                    'academic_year_name' => $course->academicYear?->name,
                    'teacher_id' => $course->teacher_id,
                    'teacher_name' => $course->teacher?->user?->name,
                    'teacher_employee_no' => $course->teacher?->employee_no,
                    'modules_count' => $materialIds->count(),
                    'assessments_count' => $assessments->count(),
                    'active_assessments_count' => $activeAssessments->count(),
                    'students_count' => $studentIds->count(),
                    'average_progress_percent' => $averageProgress,
                ];
            })
                ->sortBy([['grade_level', 'asc'], ['class_room_name', 'asc'], ['subject_name', 'asc']])
                ->values();
        } finally {
            if ($semester !== null) {
                $semesterContext->set($previousSemester);
            }
        }
    }

    public function formatRow(Submission $submission): array
    {
        $assessment = $submission->assessment;
        $section = $assessment?->section;
        $course = $section?->course;
        $classRoom = $this->resolveClassRoom($submission);
        $rombelCourse = $this->resolveRombelCourse($course, $classRoom);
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
            'semester_id' => $section?->semester_id,
            'semester_name' => $section?->semester?->name,
            'subject_id' => $subject?->id,
            'subject_name' => $subject?->name ?? $course?->name,
            // course_id = course of the student's rombel; owner_course_id = course
            // that owns the assessment (differs only for grouped multi-rombel content).
            'course_id' => $rombelCourse?->id,
            'course_name' => $rombelCourse?->name,
            'owner_course_id' => $course?->id,
            'teacher_id' => $course?->teacher_id,
            'teacher_name' => $course?->teacher?->user?->name,
            'teacher_employee_no' => $course?->teacher?->employee_no,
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
            'is_draft_grade' => (bool) $submission->is_draft_grade,
            'feedback' => $submission->feedback,
        ];
    }

    /**
     * Whether students/parents may see the score of this submission.
     *
     * Hidden while the grade is a draft, or while the teacher has not published
     * the assessment's grades (assessments.grades_published).
     */
    public function isGradeVisibleToStudent(Submission $submission): bool
    {
        if ((bool) $submission->is_draft_grade) {
            return false;
        }

        return (bool) ($submission->assessment?->grades_published ?? false);
    }

    /**
     * Row for student/parent consumers: grade data is masked until published.
     */
    public function formatRowForStudent(Submission $submission): array
    {
        $row = $this->formatRow($submission);
        unset($row['is_draft_grade']);

        $visible = $this->isGradeVisibleToStudent($submission);
        $row['grade_visible'] = $visible;
        $row['grades_published'] = (bool) ($submission->assessment?->grades_published ?? false);

        if (! $visible) {
            $row['score'] = null;
            $row['feedback'] = null;
            $row['kktp_status'] = $row['score'] === null && $submission->score !== null
                ? 'menunggu_publikasi'
                : 'belum_dinilai';
            $row['is_passed'] = null;
            if ($submission->status === 'graded') {
                // Do not reveal that a final grade exists before publication.
                $row['status'] = 'submitted';
            }
        }

        return $row;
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

    private function resolveRombelCourse(?Course $course, ?ClassRoom $classRoom): ?Course
    {
        if ($course === null || $classRoom === null || $course->class_room_id === null
            || (int) $course->class_room_id === (int) $classRoom->id) {
            return $course;
        }

        return app(CourseGroupService::class)->siblings($course)
            ->first(fn (Course $item) => (int) $item->class_room_id === (int) $classRoom->id) ?? $course;
    }

    /**
     * Rombel of the submission. For grouped (multi-rombel) content owned by a
     * sibling course, the student's own rombel of the same academic year is used.
     */
    private function resolveClassRoom(Submission $submission): ?ClassRoom
    {
        $course = $submission->assessment?->section?->course;
        $courseClass = $course?->classRoom;
        $studentClass = $submission->student?->classRoom;

        if ($courseClass === null) {
            return $studentClass;
        }

        if ($studentClass !== null
            && $studentClass->id !== $courseClass->id
            && $course->academic_year_id !== null
            && $studentClass->academic_year_id === $course->academic_year_id) {
            return $studentClass;
        }

        return $courseClass;
    }
}
