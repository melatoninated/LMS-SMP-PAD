<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_rooms', function (Blueprint $table) {
            if (! Schema::hasColumn('class_rooms', 'room_name')) {
                $table->string('room_name', 100)->nullable()->after('homeroom_teacher_id');
            }
        });

        Schema::table('students', function (Blueprint $table) {
            if (! Schema::hasColumn('students', 'gender')) {
                $table->string('gender', 10)->nullable()->after('birth_date');
            }
            if (! Schema::hasColumn('students', 'attendance_number')) {
                $table->unsignedSmallInteger('attendance_number')->nullable()->after('gender');
            }
        });

        Schema::table('materials', function (Blueprint $table) {
            if (! Schema::hasColumn('materials', 'description')) {
                $table->text('description')->nullable()->after('title');
            }
            if (! Schema::hasColumn('materials', 'target_classes')) {
                $table->json('target_classes')->nullable()->after('target_grade');
            }
        });

        Schema::table('assessments', function (Blueprint $table) {
            if (! Schema::hasColumn('assessments', 'allow_late_submission')) {
                $table->boolean('allow_late_submission')->default(false)->after('anti_copy_paste');
            }
            if (! Schema::hasColumn('assessments', 'late_penalty_per_day')) {
                $table->decimal('late_penalty_per_day', 5, 2)->default(5.00)->after('allow_late_submission');
            }
            if (! Schema::hasColumn('assessments', 'grades_published')) {
                $table->boolean('grades_published')->default(false)->after('passing_score');
            }
            if (! Schema::hasColumn('assessments', 'grades_published_at')) {
                $table->timestamp('grades_published_at')->nullable()->after('grades_published');
            }
        });

        Schema::table('submissions', function (Blueprint $table) {
            if (! Schema::hasColumn('submissions', 'is_draft_grade')) {
                $table->boolean('is_draft_grade')->default(false)->after('status');
            }
            if (! Schema::hasColumn('submissions', 'rubric_scores')) {
                $table->json('rubric_scores')->nullable()->after('feedback');
            }
        });

        Schema::create('course_syllabi', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('cp_code', 50)->nullable();
            $table->text('cp_description');
            $table->string('phase', 20)->nullable()->default('D');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('learning_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('jp_hours')->default(2);
            $table->unsignedTinyInteger('semester_number')->nullable();
            $table->unsignedInteger('position')->default(1);
            $table->string('status', 30)->default('planned');
            $table->timestamps();
        });

        Schema::create('teaching_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_room_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('day_of_week');
            $table->string('start_time', 10);
            $table->string('end_time', 10);
            $table->string('room_name', 100)->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('class_agendas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('class_room_id')->constrained()->cascadeOnDelete();
            $table->foreignId('teacher_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('agenda_type', 30)->default('learning');
            $table->dateTime('scheduled_at');
            $table->dateTime('end_at')->nullable();
            $table->string('room_name', 100)->nullable();
            $table->string('status', 30)->default('upcoming');
            $table->timestamps();
        });

        Schema::create('grade_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('course_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('component_key', 50);
            $table->string('component_label', 100);
            $table->decimal('score', 5, 2)->nullable();
            $table->string('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['course_id', 'student_id', 'component_key'], 'grade_ledger_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_ledger_entries');
        Schema::dropIfExists('class_agendas');
        Schema::dropIfExists('teaching_schedules');
        Schema::dropIfExists('learning_objectives');
        Schema::dropIfExists('course_syllabi');

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn(['is_draft_grade', 'rubric_scores']);
        });

        Schema::table('assessments', function (Blueprint $table) {
            $table->dropColumn([
                'allow_late_submission',
                'late_penalty_per_day',
                'grades_published',
                'grades_published_at',
            ]);
        });

        Schema::table('materials', function (Blueprint $table) {
            $table->dropColumn(['description', 'target_classes']);
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropColumn(['gender', 'attendance_number']);
        });

        Schema::table('class_rooms', function (Blueprint $table) {
            $table->dropColumn(['room_name']);
        });
    }
};
