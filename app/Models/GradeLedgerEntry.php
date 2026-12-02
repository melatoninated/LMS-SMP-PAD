<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSemester;
use Illuminate\Database\Eloquent\Model;

/**
 * One manual score per course, student, component and semester (Ganjil and
 * Genap each keep their own ledger).
 */
class GradeLedgerEntry extends Model
{
    use BelongsToSemester;

    protected $fillable = [
        'course_id',
        'student_id',
        'component_key',
        'component_label',
        'score',
        'notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'float',
        ];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }

    public function semesterAcademicYearId(): ?int
    {
        $yearId = $this->course?->academic_year_id;

        return $yearId !== null ? (int) $yearId : null;
    }
}
