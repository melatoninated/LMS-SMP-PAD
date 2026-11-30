<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Material extends Model
{
    protected $fillable = [
        'section_id', 'title', 'description', 'type', 'body', 'file_path', 'target_grade', 'target_classes',
        'is_published',
    ];

    protected function casts(): array
    {
        return [
            'target_classes' => 'array',
            'is_published' => 'boolean',
        ];
    }

    public function section() { return $this->belongsTo(Section::class); }
}
