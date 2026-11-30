<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Material extends Model
{
    protected $fillable = [
        'section_id', 'title', 'description', 'type', 'body', 'file_path', 'target_grade', 'target_classes',
    ];

    protected function casts(): array
    {
        return [
            'target_classes' => 'array',
        ];
    }

    public function section() { return $this->belongsTo(Section::class); }
}
