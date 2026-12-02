<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Align the teacher portal (courses) with admin "Penugasan Guru"
 * (teaching_assignments):
 *  1. course name follows the assigned subject name (a teacher had renamed
 *     Kimia 7A to "SENI -ufa");
 *  2. demo courses linked to an assignment get the assignment's rombel and
 *     academic year (they showed no rombel and 0 students);
 *  3. courses whose assignment was deleted are soft-deleted too.
 *
 * Data-only and idempotent; down() is a no-op.
 */
return new class extends Migration
{
    public function up(): void
    {
        $courses = DB::table('courses as c')
            ->join('teaching_assignments as ta', 'ta.id', '=', 'c.teaching_assignment_id')
            ->join('subjects as s', 's.id', '=', 'ta.subject_id')
            ->where('c.is_deleted', false)
            ->get([
                'c.id', 'c.name', 'c.description', 'c.class_room_id', 'c.academic_year_id', 'c.target_grade',
                'ta.is_deleted as ta_deleted', 'ta.class_room_id as ta_class_room_id',
                'ta.academic_year_id as ta_academic_year_id', 'ta.grade_level as ta_grade_level',
                's.name as subject_name',
            ]);

        foreach ($courses as $course) {
            if ($course->ta_deleted) {
                DB::table('courses')->where('id', $course->id)->update([
                    'is_deleted' => true,
                    'is_active' => false,
                    'updated_at' => now(),
                ]);

                continue;
            }

            $changes = [];
            if ($course->name !== $course->subject_name) {
                $changes['name'] = $course->subject_name;
                // The description was overwritten with the same custom name.
                if ($course->description === $course->name) {
                    $changes['description'] = null;
                }
            }
            if ($course->class_room_id === null) {
                $changes['class_room_id'] = $course->ta_class_room_id;
            }
            if ($course->academic_year_id === null) {
                $changes['academic_year_id'] = $course->ta_academic_year_id;
            }
            if ((int) $course->target_grade !== (int) $course->ta_grade_level) {
                $changes['target_grade'] = $course->ta_grade_level;
            }

            if ($changes !== []) {
                DB::table('courses')->where('id', $course->id)->update($changes + ['updated_at' => now()]);
            }
        }
    }

    public function down(): void
    {
        // Data correction only; previous values are not restorable.
    }
};
