<?php

namespace App\Exports;

use App\Models\Teacher;
use App\Models\TeachingSchedule;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;

class TeacherSchedulesExport implements FromCollection, WithHeadings
{
    private const DAY_NAMES = [
        1 => 'Senin',
        2 => 'Selasa',
        3 => 'Rabu',
        4 => 'Kamis',
        5 => 'Jumat',
        6 => 'Sabtu',
        7 => 'Minggu',
    ];

    public function __construct(
        private Teacher $teacher,
    ) {}

    public function headings(): array
    {
        return [
            'Hari',
            'Jam Mulai',
            'Jam Selesai',
            'Rombel',
            'Mata Pelajaran',
            'Ruang Kelas',
            'Wali Kelas',
            'Catatan',
        ];
    }

    public function collection()
    {
        return TeachingSchedule::where('teacher_id', $this->teacher->id)
            ->with([
                'classRoom.homeroomTeacher.user',
                'course.teachingAssignment.subject',
            ])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get()
            ->map(fn (TeachingSchedule $s) => [
                self::DAY_NAMES[$s->day_of_week] ?? (string) $s->day_of_week,
                $s->start_time,
                $s->end_time,
                $s->classRoom?->name ?? '-',
                $s->course?->teachingAssignment?->subject?->name ?? $s->course?->name ?? '-',
                $s->room_name ?? $s->classRoom?->room_name ?? '-',
                $s->classRoom?->homeroomTeacher?->user?->name ?? '-',
                $s->notes ?? '-',
            ]);
    }
}
