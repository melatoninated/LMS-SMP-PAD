<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\Section;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private function seedCourseContext(): array
    {
        $year = AcademicYear::create([
            'name' => '2026/2027',
            'start_year' => 2026,
            'is_active' => true,
        ]);

        $classA = ClassRoom::create([
            'name' => '7A',
            'grade_level' => 7,
            'academic_year_id' => $year->id,
        ]);

        $classB = ClassRoom::create([
            'name' => '7B',
            'grade_level' => 7,
            'academic_year_id' => $year->id,
        ]);

        $adminUser = User::create([
            'name' => 'Admin',
            'username' => 'admin_test',
            'email' => 'admin@test.local',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'must_change_password' => false,
            'is_active' => true,
        ]);

        $teacherUser = User::create([
            'name' => 'Bu Sari',
            'username' => 'guru_sari',
            'email' => 'sari@test.local',
            'password' => Hash::make('password123'),
            'role' => 'teacher',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $teacher = Teacher::create(['user_id' => $teacherUser->id, 'nip' => '198801012020012001']);

        $studentAUser = User::create([
            'name' => 'Siswa A',
            'username' => '1000000001',
            'email' => 'siswa_a@test.local',
            'password' => Hash::make('password123'),
            'role' => 'student',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $studentA = Student::create([
            'user_id' => $studentAUser->id,
            'nisn' => '1000000001',
            'birth_date' => '2013-05-01',
            'cohort_year' => 2026,
            'class_room_id' => $classA->id,
            'is_active' => true,
        ]);

        $studentBUser = User::create([
            'name' => 'Siswa B',
            'username' => '1000000002',
            'email' => 'siswa_b@test.local',
            'password' => Hash::make('password123'),
            'role' => 'student',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $studentB = Student::create([
            'user_id' => $studentBUser->id,
            'nisn' => '1000000002',
            'birth_date' => '2013-06-01',
            'cohort_year' => 2026,
            'class_room_id' => $classB->id,
            'is_active' => true,
        ]);

        $subject = Subject::create(['code' => 'MTK', 'name' => 'Matematika']);
        $assignment = TeachingAssignment::create([
            'teacher_id' => $teacher->id,
            'subject_id' => $subject->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $classA->id,
            'grade_level' => 7,
        ]);

        $course = Course::create([
            'teacher_id' => $teacher->id,
            'teaching_assignment_id' => $assignment->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $classA->id,
            'name' => 'Matematika 7A',
            'target_grade' => 7,
            'is_active' => true,
        ]);

        $section = Section::create([
            'course_id' => $course->id,
            'title' => 'Bab 1 Bilangan',
            'position' => 1,
        ]);

        return compact('adminUser', 'teacherUser', 'studentAUser', 'studentBUser', 'course', 'section');
    }

    public function test_published_new_assignment_notifies_target_students_and_writes_logs(): void
    {
        $ctx = $this->seedCourseContext();

        Sanctum::actingAs($ctx['teacherUser']);

        $response = $this->postJson("/api/teacher/sections/{$ctx['section']->id}/assessments", [
            'title' => 'Tugas Bilangan Bulat',
            'description' => 'Kerjakan soal nomor 1 sampai 5.',
            'assessment_type' => 'practice',
            'target_grade' => 7,
            'is_exam' => false,
            'is_published' => true,
            'duration_minutes' => 60,
            'end_at' => now()->addDays(2)->toDateTimeString(),
        ]);

        $response->assertCreated();
        $assessmentId = $response->json('data.id');

        $this->assertDatabaseHas('user_notifications', [
            'user_id' => $ctx['studentAUser']->id,
            'type' => UserNotification::TYPE_NEW_ASSIGNMENT,
            'entity_type' => 'assessment',
            'entity_id' => $assessmentId,
            'is_read' => false,
        ]);

        $this->assertDatabaseMissing('user_notifications', [
            'user_id' => $ctx['studentBUser']->id,
            'entity_id' => $assessmentId,
        ]);

        $this->assertDatabaseHas('notification_logs', [
            'user_id' => $ctx['studentAUser']->id,
            'triggered_by_user_id' => $ctx['teacherUser']->id,
            'channel' => NotificationLog::CHANNEL_IN_APP,
            'event' => UserNotification::TYPE_NEW_ASSIGNMENT,
            'status' => NotificationLog::STATUS_SENT,
            'entity_id' => $assessmentId,
        ]);
    }

    public function test_draft_assignment_notifies_only_when_published_and_never_duplicates(): void
    {
        $ctx = $this->seedCourseContext();
        Sanctum::actingAs($ctx['teacherUser']);

        $create = $this->postJson("/api/teacher/sections/{$ctx['section']->id}/assessments", [
            'title' => 'Tugas Pecahan',
            'assessment_type' => 'practice',
            'target_grade' => 7,
            'is_exam' => false,
            'is_published' => false,
            'duration_minutes' => 45,
            'end_at' => now()->addDays(3)->toDateTimeString(),
        ])->assertCreated();

        $assessmentId = $create->json('data.id');
        $this->assertSame(0, UserNotification::count());

        $payload = [
            'title' => 'Tugas Pecahan',
            'assessment_type' => 'practice',
            'target_grade' => 7,
            'is_exam' => false,
            'is_published' => true,
            'duration_minutes' => 45,
            'end_at' => now()->addDays(3)->toDateTimeString(),
        ];

        $this->putJson("/api/teacher/assessments/{$assessmentId}", $payload)->assertOk();
        $this->assertSame(1, UserNotification::where('user_id', $ctx['studentAUser']->id)->count());

        // Unpublish then publish again: should not create duplicate notification
        $this->putJson("/api/teacher/assessments/{$assessmentId}", [...$payload, 'is_published' => false])->assertOk();
        $this->putJson("/api/teacher/assessments/{$assessmentId}", $payload)->assertOk();

        $this->assertSame(1, UserNotification::where('user_id', $ctx['studentAUser']->id)->count());
    }

    public function test_exam_assessment_does_not_trigger_assignment_notification(): void
    {
        $ctx = $this->seedCourseContext();
        Sanctum::actingAs($ctx['teacherUser']);

        $this->postJson("/api/teacher/sections/{$ctx['section']->id}/assessments", [
            'title' => 'UTS Matematika',
            'assessment_type' => 'midterm',
            'target_grade' => 7,
            'is_exam' => true,
            'is_published' => true,
            'duration_minutes' => 90,
            'end_at' => now()->addDays(2)->toDateTimeString(),
        ])->assertCreated();

        $this->assertSame(0, UserNotification::count());
        $this->assertSame(0, NotificationLog::count());
    }

    public function test_student_can_list_read_and_delete_own_notifications_and_admin_can_view_logs(): void
    {
        $ctx = $this->seedCourseContext();
        Sanctum::actingAs($ctx['teacherUser']);

        $this->postJson("/api/teacher/sections/{$ctx['section']->id}/assessments", [
            'title' => 'Tugas Aljabar',
            'assessment_type' => 'practice',
            'target_grade' => 7,
            'is_exam' => false,
            'is_published' => true,
            'duration_minutes' => 60,
            'end_at' => now()->addDays(2)->toDateTimeString(),
        ])->assertCreated();

        $notification = UserNotification::firstOrFail();

        // Student A checks notifications & unread count
        Sanctum::actingAs($ctx['studentAUser']);
        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1);

        $this->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('unread_count', 1)
            ->assertJsonPath('data.0.type', 'new_assignment')
            ->assertJsonPath('data.0.is_read', false);

        // Student B cannot mark Student A's notification as read
        Sanctum::actingAs($ctx['studentBUser']);
        $this->patchJson("/api/notifications/{$notification->id}/read")->assertForbidden();
        $this->deleteJson("/api/notifications/{$notification->id}")->assertForbidden();

        // Student A marks as read
        Sanctum::actingAs($ctx['studentAUser']);
        $this->patchJson("/api/notifications/{$notification->id}/read")
            ->assertOk()
            ->assertJsonPath('data.is_read', true);

        $this->getJson('/api/notifications/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);

        // Non-admin cannot view notification logs
        $this->getJson('/api/admin/notification-logs')->assertForbidden();

        // Admin views notification logs
        Sanctum::actingAs($ctx['adminUser']);
        $this->getJson('/api/admin/notification-logs?status=sent&event=new_assignment')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.channel', 'in_app')
            ->assertJsonPath('data.0.status', 'sent')
            ->assertJsonPath('data.0.recipient.id', $ctx['studentAUser']->id);

        // Student A deletes notification; log remains intact (notification_id set null)
        Sanctum::actingAs($ctx['studentAUser']);
        $this->deleteJson("/api/notifications/{$notification->id}")->assertNoContent();
        $this->assertSame(0, UserNotification::count());
        $this->assertSame(1, NotificationLog::count());
    }
}
