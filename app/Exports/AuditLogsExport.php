<?php

namespace App\Exports;

use App\Services\ActivityReportService;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;

class AuditLogsExport implements FromQuery, ShouldAutoSize, WithHeadings, WithMapping
{
    public function __construct(private array $filters = []) {}

    public function query(): Builder
    {
        return app(ActivityReportService::class)->query($this->filters);
    }

    public function headings(): array
    {
        return ['Waktu (WIB)', 'Pengguna', 'Identitas', 'Peran', 'Modul', 'Deskripsi Aktivitas', 'Status', 'Alamat IP'];
    }

    public function map($log): array
    {
        $row = app(ActivityReportService::class)->format($log);
        $identity = $row['user'] && $row['user']['identity_number']
            ? $row['user']['identity_label'].': '.$row['user']['identity_number']
            : '-';

        return [
            $log->created_at?->format('d/m/Y H:i:s') ?? '-',
            $row['user']['name'] ?? 'Sistem / Tidak dikenal',
            $identity,
            $row['role_label'] ?? '-',
            $row['module_label'] ?? '-',
            $row['description'],
            $row['status_label'],
            $row['ip_address'] ?? '-',
        ];
    }
}
