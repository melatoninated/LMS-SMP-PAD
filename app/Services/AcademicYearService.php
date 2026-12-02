<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Student;
use App\Support\SemesterContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademicYearService
{
    public function active(): ?AcademicYear
    {
        return AcademicYear::where('is_active', true)->where('is_deleted', false)->first();
    }

    public function activeSemester(): ?Semester
    {
        return Semester::where('is_active', true)->where('is_deleted', false)->first();
    }

    /**
     * Semester picked in the teacher/student period selector. The frontend
     * appends ?selected_semester_id= to every teacher/student request; an
     * unknown or deleted id falls back to the active semester.
     */
    public function selectedSemester(?Request $request = null): ?Semester
    {
        $request ??= request();
        $id = $request?->query('selected_semester_id');

        if (is_scalar($id) && ctype_digit((string) $id)) {
            $semester = Semester::where('is_deleted', false)
                ->whereHas('academicYear', fn ($q) => $q->where('is_deleted', false))
                ->find((int) $id);
            if ($semester !== null) {
                return $semester;
            }
        }

        return $this->activeSemester();
    }

    /**
     * Academic year of the selected semester, falling back to the active year.
     */
    public function selectedYearId(?Request $request = null): ?int
    {
        return $this->selectedSemester($request)?->academic_year_id ?? $this->active()?->id;
    }

    /**
     * Semester that new content of the given academic year is tagged with:
     * the semester selected in the portal when it belongs to that year,
     * otherwise the year's active semester, the one whose dates contain
     * today, or the first one. Null when the year has no semesters.
     */
    public function semesterIdForYear(?int $academicYearId): ?int
    {
        if ($academicYearId === null) {
            return null;
        }

        $selected = app(SemesterContext::class)->semester();
        if ($selected !== null && (int) $selected->academic_year_id === $academicYearId) {
            return $selected->id;
        }

        $semesters = Semester::where('academic_year_id', $academicYearId)
            ->where('is_deleted', false)
            ->orderBy('semester_number')
            ->get();
        $today = now()->toDateString();

        return ($semesters->firstWhere('is_active', true)
            ?? $semesters->first(fn (Semester $s) => $s->start_date && $s->end_date
                && $s->start_date->toDateString() <= $today && $s->end_date->toDateString() >= $today)
            ?? $semesters->first())?->id;
    }

    public function expectedGrade(int $cohortYear, ?AcademicYear $year = null): ?int
    {
        $year ??= $this->active();
        if (! $year) {
            return null;
        }

        $grade = 7 + ($year->start_year - $cohortYear);

        return $grade >= 7 && $grade <= 9 ? $grade : null;
    }

    public function studentExpectedGrade(Student $student): ?int
    {
        return $this->expectedGrade($student->cohort_year);
    }

    public function classUpdateRequired(Student $student): bool
    {
        $expected = $this->studentExpectedGrade($student);

        return $expected !== null && $student->classRoom?->grade_level !== $expected;
    }

    public function activate(AcademicYear $academicYear): void
    {
        DB::transaction(function () use ($academicYear) {
            AcademicYear::where('is_deleted', false)->update(['is_active' => false]);
            $academicYear->update(['is_active' => true]);

            $activeSemester = Semester::where('is_deleted', false)->where('is_active', true)->first();
            if (! $activeSemester || $activeSemester->academic_year_id !== $academicYear->id) {
                Semester::where('is_deleted', false)->update(['is_active' => false]);
                $targetSemester = Semester::where('academic_year_id', $academicYear->id)
                    ->where('is_deleted', false)
                    ->orderBy('semester_number')
                    ->first();
                $targetSemester?->update(['is_active' => true]);
            }

            Student::where('is_deleted', false)->each(function (Student $student) use ($academicYear) {
                $grade = $this->expectedGrade($student->cohort_year, $academicYear);
                $student->update([
                    'is_graduated' => $grade === null,
                    'is_active' => $grade !== null,
                ]);
            });

            app(AuditLogger::class)->log('academic_year_activated', [
                'module' => 'master_data',
                'description' => 'Mengaktifkan tahun ajaran '.$academicYear->name,
                'entity' => $academicYear,
            ]);
        });
    }

    public function studentsNeedingClassUpdate()
    {
        return Student::where('is_deleted', false)->get()->filter(
            fn (Student $student) => $this->classUpdateRequired($student)
        );
    }
}
