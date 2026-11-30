<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Audit Guru LMS-SMP (GURU-006).
 *
 * Student/parent views now hide scores until the teacher publishes them
 * (assessments.grades_published). Before this fix the flag had no effect, so
 * students could already see every final score. To avoid scores that students
 * have already seen suddenly disappearing, assessments that already have final
 * (non-draft) graded submissions are marked as published. New assessments
 * follow the publish workflow. No notifications are sent by this backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        $assessmentIds = DB::table('submissions')
            ->where('status', 'graded')
            ->whereNotNull('score')
            ->where('is_draft_grade', false)
            ->distinct()
            ->pluck('assessment_id');

        if ($assessmentIds->isEmpty()) {
            return;
        }

        foreach ($assessmentIds->chunk(500) as $chunk) {
            DB::table('assessments')
                ->whereIn('id', $chunk->all())
                ->where('grades_published', false)
                ->update([
                    'grades_published' => true,
                    'grades_published_at' => now(),
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
        // Irreversible data backfill: we cannot tell which rows were changed.
    }
};
