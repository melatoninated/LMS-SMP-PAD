<?php

namespace App\Support;

use App\Models\Semester;

/**
 * Semester a teacher/student request is working in (set by the
 * ApplySemesterContext middleware). Outside those requests (admin, parent,
 * console) it stays empty and semester-tagged data is not filtered.
 */
class SemesterContext
{
    private ?Semester $semester = null;

    /** @var array<int>|null */
    private ?array $excludedIds = null;

    public function set(?Semester $semester): void
    {
        $this->semester = $semester;
        $this->excludedIds = null;
    }

    public function semester(): ?Semester
    {
        return $this->semester;
    }

    /**
     * The other semesters of the selected semester's academic year. Rows tagged
     * with one of these are hidden; rows of other academic years are left to
     * the existing academic-year filters, and untagged rows stay visible.
     *
     * @return array<int>
     */
    public function excludedSemesterIds(): array
    {
        if ($this->semester === null) {
            return [];
        }

        return $this->excludedIds ??= Semester::where('academic_year_id', $this->semester->academic_year_id)
            ->where('id', '!=', $this->semester->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
