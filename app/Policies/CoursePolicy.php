<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\User;

class CoursePolicy
{
    public function manage(User $user, Course $course): bool
    {
        // Soft-deleted courses can no longer be modified (GURU-021).
        if ($course->is_deleted) {
            return false;
        }

        return $user->role === 'admin' || ($user->role === 'teacher' && $user->teacher?->id === $course->teacher_id);
    }
}
