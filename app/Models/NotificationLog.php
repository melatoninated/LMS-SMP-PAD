<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotificationLog extends Model
{
    public const CHANNEL_IN_APP = 'in_app';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUSES = [
        self::STATUS_SENT => 'Terkirim',
        self::STATUS_FAILED => 'Gagal',
        self::STATUS_SKIPPED => 'Dilewati',
    ];

    public const EVENTS = [
        UserNotification::TYPE_NEW_ASSIGNMENT => 'Tugas Baru',
        UserNotification::TYPE_ASSIGNMENT_REMINDER => 'Pengingat Tugas',
        UserNotification::TYPE_GRADES_PUBLISHED => 'Nilai Dipublikasikan',
        UserNotification::TYPE_SUBMISSION_RECEIVED => 'Pengumpulan Baru',
        UserNotification::TYPE_TEACHING_ASSIGNMENT => 'Penugasan Mengajar',
    ];

    public $timestamps = false;

    protected $fillable = [
        'notification_id',
        'user_id',
        'triggered_by_user_id',
        'channel',
        'event',
        'status',
        'title',
        'message',
        'entity_type',
        'entity_id',
        'error_message',
        'meta',
        'sent_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function notification()
    {
        return $this->belongsTo(UserNotification::class, 'notification_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function triggeredBy()
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }
}
