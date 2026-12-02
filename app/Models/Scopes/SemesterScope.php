<?php

namespace App\Models\Scopes;

use App\Support\SchemaColumns;
use App\Support\SemesterContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Hides rows created in the other semester (Ganjil/Genap) of the same
 * academic year as the semester selected in the teacher/student portal.
 */
class SemesterScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $excluded = app(SemesterContext::class)->excludedSemesterIds();
        if ($excluded === [] || ! SchemaColumns::has($model->getTable(), 'semester_id')) {
            return;
        }

        $column = $model->qualifyColumn('semester_id');
        $builder->where(fn (Builder $q) => $q->whereNull($column)->orWhereNotIn($column, $excluded));
    }
}
