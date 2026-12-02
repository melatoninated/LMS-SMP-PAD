<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Split teacher/student content per semester (Ganjil / Genap).
 *
 *  - sections (Bab; its materials, assessments and submissions follow it),
 *    class_agendas and grade_ledger_entries get a nullable semester_id;
 *  - existing rows are backfilled from their academic year's semesters: the
 *    semester whose dates contain the row's created_at (Ganjil first when
 *    ranges overlap), else the year's active semester, else its first one.
 *    Rows whose course/rombel has no academic year or no semesters stay NULL
 *    (visible in every semester);
 *  - the grade ledger unique key gains semester_id so Ganjil and Genap keep
 *    separate scores.
 *
 * Additive only: no rows are deleted.
 */
return new class extends Migration
{
    private const TABLES = ['sections', 'class_agendas', 'grade_ledger_entries'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'semester_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->foreignId('semester_id')->nullable()->constrained('semesters')->nullOnDelete();
                });
            }
        }

        $semestersByYear = DB::table('semesters')
            ->where('is_deleted', false)
            ->orderBy('semester_number')
            ->get(['id', 'academic_year_id', 'semester_number', 'start_date', 'end_date', 'is_active'])
            ->groupBy('academic_year_id');

        $this->backfill('sections', DB::table('sections as t')
            ->join('courses as c', 'c.id', '=', 't.course_id')
            ->whereNull('t.semester_id')
            ->get(['t.id', 't.created_at', 'c.academic_year_id']), $semestersByYear);

        $this->backfill('class_agendas', DB::table('class_agendas as t')
            ->join('class_rooms as r', 'r.id', '=', 't.class_room_id')
            ->leftJoin('courses as c', 'c.id', '=', 't.course_id')
            ->whereNull('t.semester_id')
            ->get(['t.id', 't.created_at', DB::raw('COALESCE(r.academic_year_id, c.academic_year_id) as academic_year_id')]), $semestersByYear);

        $this->backfill('grade_ledger_entries', DB::table('grade_ledger_entries as t')
            ->join('courses as c', 'c.id', '=', 't.course_id')
            ->whereNull('t.semester_id')
            ->get(['t.id', 't.created_at', 'c.academic_year_id']), $semestersByYear);

        // Add the new unique key before dropping the old one: the old index
        // also backs the course_id foreign key on MySQL.
        if (! Schema::hasIndex('grade_ledger_entries', 'grade_ledger_semester_unique')) {
            Schema::table('grade_ledger_entries', function (Blueprint $table) {
                $table->unique(['course_id', 'student_id', 'semester_id', 'component_key'], 'grade_ledger_semester_unique');
            });
        }
        if (Schema::hasIndex('grade_ledger_entries', 'grade_ledger_unique')) {
            Schema::table('grade_ledger_entries', function (Blueprint $table) {
                $table->dropUnique('grade_ledger_unique');
            });
        }
    }

    public function down(): void
    {
        // Fails if Ganjil and Genap already hold scores for the same
        // course/student/component; resolve those rows before rolling back.
        if (! Schema::hasIndex('grade_ledger_entries', 'grade_ledger_unique')) {
            Schema::table('grade_ledger_entries', function (Blueprint $table) {
                $table->unique(['course_id', 'student_id', 'component_key'], 'grade_ledger_unique');
            });
        }
        if (Schema::hasIndex('grade_ledger_entries', 'grade_ledger_semester_unique')) {
            Schema::table('grade_ledger_entries', function (Blueprint $table) {
                $table->dropUnique('grade_ledger_semester_unique');
            });
        }

        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'semester_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropConstrainedForeignId('semester_id');
                });
            }
        }
    }

    private function backfill(string $table, Collection $rows, Collection $semestersByYear): void
    {
        $rows
            ->map(fn ($row) => [$row->id, $this->pick($semestersByYear->get($row->academic_year_id, collect()), $row->created_at)])
            ->filter(fn ($pair) => $pair[1] !== null)
            ->groupBy(fn ($pair) => $pair[1])
            ->each(function ($pairs, $semesterId) use ($table) {
                foreach ($pairs->pluck(0)->chunk(500) as $ids) {
                    DB::table($table)->whereIn('id', $ids->all())->update(['semester_id' => (int) $semesterId]);
                }
            });
    }

    private function pick(Collection $semesters, ?string $createdAt): ?int
    {
        if ($semesters->isEmpty()) {
            return null;
        }

        $date = $createdAt ? substr($createdAt, 0, 10) : null;
        $containing = $date === null ? null : $semesters->first(
            fn ($s) => $s->start_date !== null && $s->end_date !== null
                && substr($s->start_date, 0, 10) <= $date && substr($s->end_date, 0, 10) >= $date
        );

        return (int) ($containing ?? $semesters->firstWhere('is_active', true) ?? $semesters->first())->id;
    }
};
