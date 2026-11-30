<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit Guru LMS-SMP (GURU-007, GURU-009):
 * - materials.is_published (draft materials)
 * - assessments.target_classes / show_explanation_after_submission / shuffle_questions / shuffle_options
 * - questions.explanation
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            if (! Schema::hasColumn('materials', 'is_published')) {
                $table->boolean('is_published')->default(true)->after('target_classes');
            }
        });

        Schema::table('assessments', function (Blueprint $table) {
            if (! Schema::hasColumn('assessments', 'target_classes')) {
                $table->json('target_classes')->nullable()->after('target_grade');
            }
            if (! Schema::hasColumn('assessments', 'show_explanation_after_submission')) {
                $table->boolean('show_explanation_after_submission')->default(false)->after('anti_copy_paste');
            }
            if (! Schema::hasColumn('assessments', 'shuffle_questions')) {
                $table->boolean('shuffle_questions')->default(false)->after('show_explanation_after_submission');
            }
            if (! Schema::hasColumn('assessments', 'shuffle_options')) {
                $table->boolean('shuffle_options')->default(false)->after('shuffle_questions');
            }
        });

        Schema::table('questions', function (Blueprint $table) {
            if (! Schema::hasColumn('questions', 'explanation')) {
                $table->text('explanation')->nullable()->after('correct_answer');
            }
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            if (Schema::hasColumn('questions', 'explanation')) {
                $table->dropColumn('explanation');
            }
        });

        Schema::table('assessments', function (Blueprint $table) {
            foreach (['shuffle_options', 'shuffle_questions', 'show_explanation_after_submission', 'target_classes'] as $column) {
                if (Schema::hasColumn('assessments', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('materials', function (Blueprint $table) {
            if (Schema::hasColumn('materials', 'is_published')) {
                $table->dropColumn('is_published');
            }
        });
    }
};
