<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClassRoom extends Model
{
    protected $fillable = [
        'name',
        'grade_level',
        'capacity',
        'is_active',
        'academic_year_id',
        'homeroom_teacher_id',
        'room_name',
        'is_deleted',
    ];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'is_active' => 'boolean',
            'is_deleted' => 'boolean',
        ];
    }

    public function students()
    {
        return $this->hasMany(Student::class);
    }

    /** Active students currently in this rombel. */
    public function activeStudentsCount(): int
    {
        return $this->students()->where('is_deleted', false)->count();
    }

    /** False when a capacity is set and adding $extra students would exceed it. */
    public function hasRoomFor(int $extra = 1): bool
    {
        $capacity = $this->getAttribute('capacity');

        return $capacity === null || $this->activeStudentsCount() + $extra <= (int) $capacity;
    }

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function homeroomTeacher()
    {
        return $this->belongsTo(Teacher::class, 'homeroom_teacher_id');
    }

    public function studentClassHistories()
    {
        return $this->hasMany(StudentClassHistory::class);
    }

    public function teachingAssignments()
    {
        return $this->hasMany(TeachingAssignment::class);
    }
}
