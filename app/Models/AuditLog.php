<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_SUCCESS => 'Berhasil',
        self::STATUS_FAILED => 'Gagal',
    ];

    public const MODULES = [
        'auth' => 'Autentikasi',
        'user_management' => 'Manajemen Pengguna',
        'master_data' => 'Master Data',
        'student_update' => 'Update Data',
        'learning' => 'Pembelajaran',
        'assessment' => 'Asesmen & Nilai',
        'exam' => 'Ujian',
        'report' => 'Laporan',
    ];

    public const ROLES = [
        'admin' => 'Admin',
        'teacher' => 'Guru',
        'student' => 'Siswa',
        'parent' => 'Orang Tua',
    ];

    public $timestamps = false;

    protected $fillable = [
        'user_id', 'role', 'event', 'module', 'status', 'description',
        'entity_type', 'entity_id', 'detail', 'ip_address', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
