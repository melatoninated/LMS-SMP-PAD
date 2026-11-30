<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Assessment extends Model
{
    protected $fillable = [
        'section_id', 'title', 'description', 'assessment_type', 'target_grade',
        'is_exam', 'is_published', 'require_fullscreen', 'anti_copy_paste',
        'allow_late_submission', 'late_penalty_per_day',
        'duration_minutes', 'start_at', 'end_at', 'maximum_attempt', 'passing_score',
        'grades_published', 'grades_published_at',
    ];

    protected function casts(): array
    {
        return [
            'is_exam' => 'boolean', 'is_published' => 'boolean',
            'require_fullscreen' => 'boolean', 'anti_copy_paste' => 'boolean',
            'allow_late_submission' => 'boolean', 'late_penalty_per_day' => 'float',
            'grades_published' => 'boolean', 'grades_published_at' => 'datetime',
            'start_at' => 'datetime', 'end_at' => 'datetime',
        ];
    }

    public function section() { return $this->belongsTo(Section::class); }
    public function questions() { return $this->hasMany(Question::class)->orderBy('position'); }
}
