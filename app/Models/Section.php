<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSemester;
use Illuminate\Database\Eloquent\Model;

class Section extends Model
{
    use BelongsToSemester;

    protected $fillable = ['course_id', 'title', 'position'];

    public function course() { return $this->belongsTo(Course::class); }
    public function materials() { return $this->hasMany(Material::class); }
    public function assessments() { return $this->hasMany(Assessment::class); }

    public function semesterAcademicYearId(): ?int
    {
        $yearId = $this->course?->academic_year_id;

        return $yearId !== null ? (int) $yearId : null;
    }
}
