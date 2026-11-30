<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Question extends Model
{
    protected $fillable = ['assessment_id', 'type', 'prompt', 'points', 'correct_answer', 'explanation', 'position'];

    protected function casts(): array
    {
        return ['points' => 'float'];
    }

    public function assessment() { return $this->belongsTo(Assessment::class); }
    public function options() { return $this->hasMany(QuestionOption::class)->orderBy('id'); }
}
