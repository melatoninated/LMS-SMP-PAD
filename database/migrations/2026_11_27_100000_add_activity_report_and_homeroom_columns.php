<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legacy audit events written before module/description columns existed.
     * event => [module, description]
     */
    private const LEGACY_EVENTS = [
        'login' => ['auth', 'Masuk ke sistem'],
        'api_login' => ['auth', 'Masuk ke sistem'],
        'logout' => ['auth', 'Keluar dari sistem'],
        'api_logout' => ['auth', 'Keluar dari sistem'],
        'password_changed' => ['auth', 'Mengubah kata sandi'],
        'student_password_reset' => ['user_management', 'Mereset sandi siswa'],
        'teacher_password_reset' => ['user_management', 'Mereset sandi guru'],
        'parent_password_reset' => ['user_management', 'Mereset sandi orang tua'],
        'academic_year_activated' => ['master_data', 'Mengaktifkan tahun ajaran'],
        'assessment_submitted' => ['assessment', 'Mengumpulkan asesmen'],
        'exam_auto_submitted' => ['exam', 'Ujian dikumpulkan otomatis oleh sistem'],
    ];

    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('role', 20)->nullable()->index()->after('user_id');
            $table->string('module', 50)->nullable()->index()->after('event');
            $table->string('status', 20)->default('success')->index()->after('module');
            $table->string('description', 500)->nullable()->after('status');
            $table->string('ip_address', 45)->nullable()->after('detail');
            $table->index('created_at');
        });

        DB::table('audit_logs')->whereNull('role')->whereNotNull('user_id')->update([
            'role' => DB::raw('(select users.role from users where users.id = audit_logs.user_id)'),
        ]);

        foreach (self::LEGACY_EVENTS as $event => [$module, $description]) {
            DB::table('audit_logs')->where('event', $event)->whereNull('module')->update([
                'module' => $module,
                'description' => $description,
            ]);
        }

        Schema::table('class_rooms', function (Blueprint $table) {
            $table->foreignId('homeroom_teacher_id')->nullable()->after('academic_year_id')
                ->constrained('teachers')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('class_rooms', function (Blueprint $table) {
            $table->dropConstrainedForeignId('homeroom_teacher_id');
        });

        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['created_at']);
            $table->dropIndex(['role']);
            $table->dropIndex(['module']);
            $table->dropIndex(['status']);
            $table->dropColumn(['role', 'module', 'status', 'description', 'ip_address']);
        });
    }
};
