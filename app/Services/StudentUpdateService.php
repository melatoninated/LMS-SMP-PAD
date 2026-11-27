<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Semester;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Monitoring of students that still have to update their class (rombel)
 * after the academic year changed. A student "needs update" when the grade of
 * the recorded class differs from the grade expected for their cohort in the
 * active academic year (same rule as AcademicYearService::classUpdateRequired).
 */
class StudentUpdateService
{
    private const ROMAN = [7 => 'VII', 8 => 'VIII', 9 => 'IX'];

    public function __construct(private AcademicYearService $years) {}

    public function validateFilters(Request $request): array
    {
        return $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'pending', 'updated'])],
            'expected_grade' => ['nullable', 'integer', 'in:7,8,9'],
            'class_room_id' => ['nullable', 'integer', 'exists:class_rooms,id'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
    }

    public function report(array $filters): array
    {
        $year = $this->years->active();
        if ($year === null) {
            return [
                'summary' => ['total' => 0, 'pending' => 0, 'updated' => 0, 'active_period' => null],
                'tab_counts' => ['all' => 0, 'pending' => 0, 'updated' => 0],
                'data' => [],
                'meta' => null,
                'message' => 'Belum ada tahun ajaran aktif.',
            ];
        }

        $paginator = $this->filtered($year, $filters)
            ->when(($filters['status'] ?? 'all') === 'pending', fn ($q) => $this->wherePending($q, $year))
            ->when(($filters['status'] ?? 'all') === 'updated', fn ($q) => $this->whereUpdated($q, $year))
            ->select('students.*')
            ->selectRaw('(? - students.cohort_year) as expected_grade', [$year->start_year + 7])
            ->selectSub(
                fn ($q) => $q->from('student_class_histories')
                    ->selectRaw('max(updated_at)')
                    ->whereColumn('student_class_histories.student_id', 'students.id')
                    ->where('student_class_histories.academic_year_id', $year->id),
                'class_updated_at'
            )
            ->orderByRaw($this->pendingCase().' desc', [$year->start_year + 7])
            ->orderBy('users.name')
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString();

        $paginator->getCollection()->load(['user:id,name,username', 'classRoom.homeroomTeacher.user:id,name']);

        $tabPending = $this->wherePending($this->filtered($year, $filters), $year)->count();
        $tabAll = $this->filtered($year, $filters)->count();
        $pending = $this->wherePending($this->base($year), $year)->count();
        $total = $this->base($year)->count();

        return [
            'summary' => [
                'total' => $total,
                'pending' => $pending,
                'updated' => $total - $pending,
                'active_period' => $this->activePeriod($year),
            ],
            'tab_counts' => ['all' => $tabAll, 'pending' => $tabPending, 'updated' => $tabAll - $tabPending],
            'data' => $paginator->getCollection()->map(fn (Student $student) => $this->format($student))->values(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    public function pendingCount(): int
    {
        $year = $this->years->active();

        return $year ? $this->wherePending($this->base($year), $year)->count() : 0;
    }

    public function activePeriod(?AcademicYear $year = null): ?array
    {
        $year ??= $this->years->active();
        if ($year === null) {
            return null;
        }

        $semester = Semester::where('is_active', true)->where('is_deleted', false)
            ->orderByRaw('case when academic_year_id = ? then 0 else 1 end', [$year->id])
            ->first();
        $semesterLabel = $semester ? ($semester->semester_number === 1 ? 'Ganjil' : 'Genap') : null;

        return [
            'academic_year' => ['id' => $year->id, 'name' => $year->name, 'start_year' => $year->start_year],
            'semester' => $semester ? [
                'id' => $semester->id,
                'name' => $semester->name,
                'semester_number' => $semester->semester_number,
                'label' => $semesterLabel,
            ] : null,
            'label' => trim($year->name.' '.($semesterLabel ?? '')),
        ];
    }

    /** Active SMP students (expected grade 7–9) for the active year, with users and class rooms joined. */
    private function base(AcademicYear $year): Builder
    {
        return Student::query()
            ->join('users', 'users.id', '=', 'students.user_id')
            ->leftJoin('class_rooms', 'class_rooms.id', '=', 'students.class_room_id')
            ->where('students.is_deleted', false)
            ->whereRaw('(? - students.cohort_year) between 7 and 9', [$year->start_year + 7]);
    }

    private function filtered(AcademicYear $year, array $filters): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return $this->base($year)
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.$search.'%';
                $q->where(fn ($q) => $q->where('users.name', 'like', $like)->orWhere('students.nisn', 'like', $like));
            })
            ->when($filters['expected_grade'] ?? null, fn ($q, $grade) => $q->where('students.cohort_year', $year->start_year + 7 - (int) $grade))
            ->when($filters['class_room_id'] ?? null, fn ($q, $id) => $q->where('students.class_room_id', $id));
    }

    private function pendingCase(): string
    {
        return 'case when class_rooms.id is null or class_rooms.grade_level <> (? - students.cohort_year) then 1 else 0 end';
    }

    private function wherePending(Builder $query, AcademicYear $year): Builder
    {
        return $query->where(fn ($q) => $q->whereNull('class_rooms.id')
            ->orWhereRaw('class_rooms.grade_level <> (? - students.cohort_year)', [$year->start_year + 7]));
    }

    private function whereUpdated(Builder $query, AcademicYear $year): Builder
    {
        return $query->whereNotNull('class_rooms.id')
            ->whereRaw('class_rooms.grade_level = (? - students.cohort_year)', [$year->start_year + 7]);
    }

    private function format(Student $student): array
    {
        $class = $student->classRoom;
        $expected = (int) $student->expected_grade;
        $recorded = $class?->grade_level;
        $needsUpdate = $class === null || (int) $recorded !== $expected;
        $homeroom = $class?->homeroomTeacher;

        return [
            'id' => $student->id,
            'user_id' => $student->user_id,
            'name' => $student->user?->name,
            'nisn' => $student->nisn,
            'cohort_year' => $student->cohort_year,
            'recorded_grade' => $recorded,
            'recorded_grade_label' => $recorded ? 'Kelas '.(self::ROMAN[$recorded] ?? $recorded) : null,
            'class_room' => $class ? ['id' => $class->id, 'name' => $class->name, 'grade_level' => $class->grade_level] : null,
            'expected_grade' => $expected,
            'expected_grade_label' => 'Kelas '.(self::ROMAN[$expected] ?? $expected),
            'needs_update' => $needsUpdate,
            'status' => $needsUpdate ? 'pending' : 'updated',
            'status_label' => $needsUpdate ? 'Seharusnya '.(self::ROMAN[$expected] ?? $expected) : 'Sudah Diperbarui',
            'homeroom_teacher' => $homeroom ? [
                'id' => $homeroom->id,
                'name' => $homeroom->user?->name,
                'employee_no' => $homeroom->employee_no,
            ] : null,
            'class_updated_at' => $student->class_updated_at
                ? \Illuminate\Support\Carbon::parse($student->class_updated_at)->toIso8601String()
                : null,
        ];
    }
}
