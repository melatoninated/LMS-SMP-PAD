<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * Excel export of the teacher's grade ledger (Buku Nilai): the component
 * scores (TP 01–03, Kuis CBT 1, STS, …) that the teacher edits in the ledger.
 */
class GradeLedgerExport implements FromArray, WithHeadings
{
    /**
     * @param  array{components: array<int, array{key: string, label: string}>, students: array<int, array<string, mixed>>}  $ledger
     */
    public function __construct(private array $ledger) {}

    public function headings(): array
    {
        return array_merge(
            ['No. Absen', 'NISN', 'Nama Siswa', 'L/P', 'Rombel'],
            array_map(fn (array $component) => $component['label'], $this->ledger['components']),
            ['Nilai Rapor', 'Predikat', 'Status KKTP']
        );
    }

    public function array(): array
    {
        $kktp = (float) ($this->ledger['kktp'] ?? 75);

        return array_map(function (array $row) use ($kktp) {
            $scores = array_map(
                fn (array $component) => $row['components'][$component['key']] ?? '-',
                $this->ledger['components']
            );
            $average = $row['average_score'];

            return array_merge(
                [
                    $row['attendance_number'] ?? '-',
                    $row['nisn'] ?? '-',
                    $row['name'] ?? '-',
                    $row['gender'] ?? '-',
                    $row['class_room_name'] ?? '-',
                ],
                $scores,
                [
                    $average ?? '-',
                    $row['predicate'] ?? '-',
                    $average === null ? '-' : ($average >= $kktp ? 'Tuntas' : 'Remedial'),
                ]
            );
        }, $this->ledger['students']);
    }
}
