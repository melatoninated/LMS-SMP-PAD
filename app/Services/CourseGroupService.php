<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\Material;
use App\Models\Student;
use App\Support\SchemaColumns;
use Illuminate\Support\Collection;

/**
 * Multi-rombel ("grouped") courses.
 *
 * Admin creates one course per rombel (teaching assignment). The teacher portal
 * groups sibling courses that share teacher, subject, academic year and grade,
 * and teachers author content once on the primary course with a
 * `target_classes` list (class names such as "7A", "7B").
 *
 * Visibility rule for a piece of content (material/assessment) owned by course
 * O and viewed through sibling course V (V may be O itself):
 *  - O and V must be siblings (same group).
 *  - target_classes empty/null  -> only the owner course (legacy behaviour).
 *  - target_classes recognised  -> V's class name must be listed.
 *  - target_classes not matching any class of the group -> owner course only.
 */
class CourseGroupService
{
    /** @var array<int, Collection<int, Course>> */
    private array $siblingCache = [];

    public static function normalizeClassName(?string $name): string
    {
        $name = preg_replace('/^kelas\s+/i', '', trim((string) $name));

        return strtoupper(preg_replace('/\s+/', '', (string) $name));
    }

    /**
     * All courses of the same group, including the course itself.
     *
     * @return Collection<int, Course>
     */
    public function siblings(Course $course): Collection
    {
        if (isset($this->siblingCache[$course->id])) {
            return $this->siblingCache[$course->id];
        }

        $course->loadMissing('teachingAssignment', 'classRoom');
        $subjectId = $course->teachingAssignment?->subject_id;

        if ($subjectId === null || $course->is_deleted) {
            $result = collect([$course]);
        } else {
            $result = Course::query()
                ->where('is_deleted', false)
                ->where('teacher_id', $course->teacher_id)
                ->where('academic_year_id', $course->academic_year_id)
                ->where('target_grade', $course->target_grade)
                ->whereHas('teachingAssignment', fn ($ta) => $ta->where('is_deleted', false)->where('subject_id', $subjectId))
                ->with('classRoom', 'teachingAssignment')
                ->get();

            if (! $result->contains('id', $course->id)) {
                $result->push($course);
            }

            $result = $result->sortBy(fn (Course $item) => $item->classRoom?->name ?? '')->values();
        }

        foreach ($result as $item) {
            $this->siblingCache[$item->id] = $result;
        }

        return $result;
    }

    /**
     * Is content owned by $owner with $targets visible in sibling course $viewer?
     */
    public function isVisibleInCourse(Course $owner, ?array $targets, Course $viewer): bool
    {
        $siblings = $this->siblings($owner);
        if (! $siblings->contains('id', $viewer->id)) {
            return false;
        }

        $normalizedTargets = collect($targets ?? [])
            ->filter(fn ($value) => is_string($value) && trim($value) !== '')
            ->map(fn (string $value) => self::normalizeClassName($value))
            ->unique()
            ->values();

        if ($normalizedTargets->isEmpty()) {
            return $owner->id === $viewer->id;
        }

        $groupClassNames = $siblings
            ->map(fn (Course $item) => self::normalizeClassName($item->classRoom?->name))
            ->filter()
            ->values();

        $recognized = $normalizedTargets->intersect($groupClassNames);
        if ($recognized->isEmpty()) {
            return $owner->id === $viewer->id;
        }

        $viewerName = self::normalizeClassName($viewer->classRoom?->name);

        return $viewerName !== '' && $recognized->contains($viewerName);
    }

    /**
     * Courses (from the owner's group) through which the content is visible.
     *
     * @return Collection<int, Course>
     */
    public function audienceCourses(Course $owner, ?array $targets): Collection
    {
        return $this->siblings($owner)
            ->filter(fn (Course $viewer) => $this->isVisibleInCourse($owner, $targets, $viewer))
            ->values();
    }

    public function materialTargets(Material $material): ?array
    {
        return is_array($material->target_classes) ? $material->target_classes : null;
    }

    public function assessmentTargets(Assessment $assessment): ?array
    {
        if (! SchemaColumns::has('assessments', 'target_classes')) {
            return null;
        }

        $targets = $assessment->target_classes;

        return is_array($targets) ? $targets : null;
    }

    /**
     * Sibling course (owner included) through which the student can see the content.
     */
    public function viewerCourseForStudent(Student $student, Course $owner, ?array $targets): ?Course
    {
        $access = app(AssessmentService::class);

        foreach ($this->audienceCourses($owner, $targets) as $viewer) {
            if ($access->canStudentViewCourse($student, $viewer)) {
                return $viewer;
            }
        }

        return null;
    }

    public function materialIsPublished(Material $material): bool
    {
        if (! SchemaColumns::has('materials', 'is_published')) {
            return true;
        }

        return $material->is_published !== false;
    }

    /**
     * Materials visible in $viewer (own + sibling content), keyed by id.
     *
     * @return Collection<int, Material>
     */
    public function visibleMaterials(Course $viewer, bool $publishedOnly = true): Collection
    {
        $siblingIds = $this->siblings($viewer)->pluck('id');

        $query = Material::query()
            ->whereHas('section', fn ($q) => $q->whereIn('course_id', $siblingIds))
            ->with('section.course');

        if ($publishedOnly && SchemaColumns::has('materials', 'is_published')) {
            $query->where('is_published', true);
        }

        return $query->get()
            ->filter(fn (Material $material) => $material->section?->course
                && $this->isVisibleInCourse($material->section->course, $this->materialTargets($material), $viewer))
            ->keyBy('id');
    }

    /**
     * Assessments visible in $viewer (own + sibling content), keyed by id.
     *
     * @return Collection<int, Assessment>
     */
    public function visibleAssessments(Course $viewer, bool $publishedOnly = true): Collection
    {
        $siblingIds = $this->siblings($viewer)->pluck('id');

        return Assessment::query()
            ->whereHas('section', fn ($q) => $q->whereIn('course_id', $siblingIds))
            ->when($publishedOnly, fn ($q) => $q->where('is_published', true))
            ->with('section.course')
            ->get()
            ->filter(fn (Assessment $assessment) => $assessment->section?->course
                && $this->isVisibleInCourse($assessment->section->course, $this->assessmentTargets($assessment), $viewer))
            ->keyBy('id');
    }

    /**
     * Active students who are the audience of a piece of content.
     *
     * @return Collection<int, Student>
     */
    public function audienceStudents(Course $owner, ?array $targets): Collection
    {
        return $this->audienceCourses($owner, $targets)
            ->flatMap(fn (Course $course) => $this->studentsForCourse($course))
            ->unique('id')
            ->values();
    }

    /**
     * Students of a single course (rombel members + explicit enrolments).
     *
     * @return Collection<int, Student>
     */
    public function studentsForCourse(Course $course): Collection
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
}
