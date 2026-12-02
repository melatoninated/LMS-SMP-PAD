<?php

namespace App\Models\Concerns;

use App\Models\Scopes\SemesterScope;
use App\Models\Semester;
use App\Services\AcademicYearService;
use App\Support\SchemaColumns;

/**
 * Content that belongs to the semester in which it was created. New rows are
 * tagged automatically; reads in the teacher/student portal are filtered by
 * SemesterScope. Using models implement semesterAcademicYearId().
 */
trait BelongsToSemester
{
    public static function bootBelongsToSemester(): void
    {
        static::addGlobalScope(new SemesterScope);

        static::creating(function (self $model) {
            if ($model->getAttribute('semester_id') !== null || ! SchemaColumns::has($model->getTable(), 'semester_id')) {
                return;
            }

            $model->setAttribute(
                'semester_id',
                app(AcademicYearService::class)->semesterIdForYear($model->semesterAcademicYearId())
            );
        });
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    /** Academic year the row belongs to (via its course / rombel). */
    abstract public function semesterAcademicYearId(): ?int;
}
