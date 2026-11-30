<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LearningObjective extends Model
{
    protected $fillable = [
        'course_id',
        'code',
        'title',
        'description',
        'jp_hours',
        'semester_number',
        'position',
        'status',
    ];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }
}
