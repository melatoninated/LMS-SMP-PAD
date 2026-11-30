<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 60)->index();
            $table->string('title');
            $table->text('message');
            $table->json('data')->nullable();
            $table->string('entity_type', 120)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->boolean('is_read')->default(false)->index();
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();

            $table->index(['user_id', 'is_read', 'created_at'], 'user_notif_inbox_idx');
            $table->index(['user_id', 'type', 'entity_type', 'entity_id'], 'user_notif_dedup_idx');
        });

        Schema::create('notification_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_id')->nullable()
                ->constrained('user_notifications')->nullOnDelete();
            $table->foreignId('user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->foreignId('triggered_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->string('channel', 30)->default('in_app')->index();
            $table->string('event', 60)->index();
            $table->string('status', 20)->default('sent')->index();
            $table->string('title');
            $table->text('message')->nullable();
            $table->string('entity_type', 120)->nullable();
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->text('error_message')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['entity_type', 'entity_id'], 'notif_logs_entity_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_logs');
        Schema::dropIfExists('user_notifications');
    }
};
