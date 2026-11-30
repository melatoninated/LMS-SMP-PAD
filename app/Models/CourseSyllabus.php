<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CourseSyllabus extends Model
{
    protected $table = 'course_syllabi';

    protected $fillable = [
        'course_id',
        'cp_code',
        'cp_description',
        'phase',
        'updated_by',
    ];

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
