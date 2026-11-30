<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class UserNotification extends Model
{
    public const TYPE_NEW_ASSIGNMENT = 'new_assignment';
    public const TYPE_ASSIGNMENT_REMINDER = 'assignment_reminder';
    public const TYPE_GRADES_PUBLISHED = 'grades_published';

    protected $table = 'user_notifications';

    protected $fillable = [
        'user_id',
        'type',
        'title',
        'message',
        'data',
        'entity_type',
        'entity_id',
        'is_read',
        'read_at',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'is_read' => 'boolean',
            'read_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function logs()
    {
        return $this->hasMany(NotificationLog::class, 'notification_id');
    }
}
