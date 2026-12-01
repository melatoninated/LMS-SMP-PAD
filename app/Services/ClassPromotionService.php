<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * "Proses Kenaikan Kelas" (class promotion) for an academic year.
 *
 * Grade per student follows the existing cohort rule
 * (AcademicYearService::expectedGrade: 7 + start_year - cohort_year).
 * For each active student the target rombel is the class in the target year
 * with the expected grade and the same parallel suffix as the current class,
 * e.g. "VII A" -> "VIII A", "7B" -> "8B", "Kelas 8 C" -> "Kelas 9 C".
 *
 * Students whose suffix has no unique match (or whose target class is full)
 * are reported as "unmatched" and keep using the self-service class update
 * (PUT student/profile/class) or manual admin edit.
 * Students past grade 9 are reported as graduated (handled by year activation).
 */
class ClassPromotionService
{
    private const GRADE_TOKENS = '/\b(kelas|class|vii|viii|ix|7|8|9)\b/u';

    public function __construct(private AcademicYearService $years) {}

    public function run(AcademicYear $year, bool $dryRun = true): array
    {
        $targetClasses = ClassRoom::where('academic_year_id', $year->id)
            ->where('is_deleted', false)
            ->where('is_active', true)
            ->get();
        $byGradeAndSuffix = $targetClasses->groupBy(fn (ClassRoom $c) => $c->grade_level.'|'.$this->suffix($c->name, $year));
        $plannedPerClass = [];

        $students = Student::where('is_deleted', false)->with('user:id,name', 'classRoom.academicYear')->get();

        $promoted = collect();
        $alreadyPlaced = 0;
        $graduated = 0;
        $unmatched = collect();

        foreach ($students as $student) {
            $expected = $this->years->expectedGrade((int) $student->cohort_year, $year);
            if ($expected === null) {
                if ((int) $year->start_year - (int) $student->cohort_year >= 3) {
                    $graduated++;
                }

                continue;
            }

            $current = $student->classRoom;
            if ($current !== null && (int) $current->academic_year_id === (int) $year->id && (int) $current->grade_level === $expected) {
                $alreadyPlaced++;

                continue;
            }

            $base = [
                'student_id' => $student->id,
                'name' => $student->user?->name,
                'nisn' => $student->nisn,
                'from_class' => $current?->name,
                'expected_grade' => $expected,
            ];

            if ($current === null) {
                $unmatched->push($base + ['reason' => 'Siswa belum memiliki rombel asal.']);

                continue;
            }

            $candidates = $byGradeAndSuffix->get($expected.'|'.$this->suffix($current->name, $current->academicYear ?? null), collect());
            if ($candidates->count() !== 1) {
                $unmatched->push($base + ['reason' => $candidates->isEmpty()
                    ? "Tidak ada rombel kelas {$expected} yang paralel dengan {$current->name} di tahun ajaran {$year->name}."
                    : "Lebih dari satu rombel kelas {$expected} cocok dengan {$current->name}."]);

                continue;
            }

            /** @var ClassRoom $target */
            $target = $candidates->first();
            $plannedPerClass[$target->id] = ($plannedPerClass[$target->id] ?? 0) + 1;
            if (! $target->hasRoomFor($plannedPerClass[$target->id])) {
                $plannedPerClass[$target->id]--;
                $unmatched->push($base + ['reason' => "Rombel {$target->name} sudah penuh (kapasitas {$target->capacity})."]);

                continue;
            }

            $promoted->push($base + ['to_class_id' => $target->id, 'to_class' => $target->name, '_student' => $student]);
        }

        if (! $dryRun && $promoted->isNotEmpty()) {
            DB::transaction(function () use ($promoted, $year) {
                foreach ($promoted as $row) {
                    /** @var Student $student */
                    $student = $row['_student'];
                    $student->update(['class_room_id' => $row['to_class_id']]);
                    $student->classHistories()->updateOrCreate(
                        ['academic_year_id' => $year->id],
                        ['class_room_id' => $row['to_class_id']]
                    );
                }

                app(AuditLogger::class)->log('class_promotion_processed', [
                    'module' => 'student_update',
                    'description' => 'Memproses kenaikan kelas tahun ajaran '.$year->name.' ('.$promoted->count().' siswa)',
                    'entity' => $year,
                    'detail' => ['promoted' => $promoted->count()],
                ]);
            });
        }

        return [
            'dry_run' => $dryRun,
            'academic_year' => ['id' => $year->id, 'name' => $year->name, 'is_active' => (bool) $year->is_active],
            'summary' => [
                'promoted' => $promoted->count(),
                'already_placed' => $alreadyPlaced,
                'graduated' => $graduated,
                'unmatched' => $unmatched->count(),
            ],
            'promoted' => $promoted->map(fn (array $row) => collect($row)->except('_student')->all())->values(),
            'unmatched' => $unmatched->values(),
        ];
    }

    /**
     * Parallel suffix of a class name: grade tokens, the year's name and
     * punctuation removed ("VIII-A 2026/2027" -> "a").
     */
    private function suffix(string $name, ?AcademicYear $year): string
    {
        $value = mb_strtolower($name);
        if ($year !== null) {
            $value = str_replace(mb_strtolower($year->name), ' ', $value);
        }
        $value = preg_replace('/\b\d{4}\s*[\/\-]\s*\d{4}\b/u', ' ', $value);
        // Split digits glued to letters ("7a" -> "7 a") so grade tokens match.
        $value = preg_replace('/(\d)([a-z])/u', '$1 $2', $value);
        $value = preg_replace(self::GRADE_TOKENS, ' ', $value);

        return preg_replace('/[^a-z0-9]+/u', '', $value) ?? '';
    }
}
