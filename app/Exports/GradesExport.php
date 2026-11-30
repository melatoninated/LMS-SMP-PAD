<?php

namespace App\Exports;

use App\Models\Submission;
use App\Models\Teacher;
use App\Services\GradeReportService;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class GradesExport implements FromCollection, WithHeadings
{
    public function __construct(
        private ?Teacher $teacher = null,
        private array $filters = [],
    ) {}

    public function headings(): array
    {
        return [
            'Nama Siswa',
            'NISN',
            'Rombel',
            'Mata Pelajaran',
            'Course',
            'Guru',
            'Assessment',
            'Nilai',
            'KKTP',
            'Ketuntasan',
            'Status',
        ];
    }

    public function collection()
    {
        $service = app(GradeReportService::class);

        return $service->query($this->filters, $this->teacher)
            ->get()
            ->map(function (Submission $submission) use ($service) {
                $row = $service->formatRow($submission);
                $isDraft = $row['is_draft_grade'];

                return [
                    $row['student_name'],
                    $row['nisn'],
                    $row['class_room_name'],
                    $row['subject_name'],
                    $row['course_name'],
                    $row['teacher_name'],
                    $row['assessment_title'],
                    $isDraft ? '-' : ($row['score'] ?? '-'),
                    $row['kktp'] ?? '-',
                    $isDraft ? 'Draf (belum final)' : match ($row['kktp_status']) {
                        'tuntas' => 'Tuntas',
                        'belum_tuntas' => 'Belum Tuntas',
                        'tidak_ada_kktp' => 'Tidak Ada KKTP',
                        default => 'Belum Dinilai',
                    },
                    $row['status'],
                ];
            });
    }
}
