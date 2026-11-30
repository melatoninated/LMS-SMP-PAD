<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GradeLedgerEntry extends Model
{
    protected $fillable = [
        'course_id',
        'student_id',
        'component_key',
        'component_label',
        'score',
        'notes',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'score' => 'float',
        ];
    }

    public function course()
    {
        return $this->belongsTo(Course::class);
    }

    public function student()
    {
        return $this->belongsTo(Student::class);
    }
}
