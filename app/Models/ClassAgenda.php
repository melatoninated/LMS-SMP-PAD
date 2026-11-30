<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassAgenda extends Model
{
    protected $fillable = [
        'course_id',
        'class_room_id',
        'teacher_id',
        'title',
        'description',
        'agenda_type',
        'scheduled_at',
        'end_at',
        'room_name',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'end_at' => 'datetime',
        ];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function classRoom()
    {
        return $this->belongsTo(ClassRoom::class);
    }

    public function teacher()
    {
        return $this->belongsTo(Teacher::class);
    }
}
