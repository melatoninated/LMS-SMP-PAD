<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\Student;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Throwable;

class NotificationService
{
    public function __construct(
        private readonly AcademicYearService $academicYears,
        private readonly AssessmentService $assessments,
    ) {}

    /**
     * Kirim notifikasi in-app ke seluruh siswa target ketika tugas baru dipublikasikan.
     *
     * @return array{sent: int, skipped: int, failed: int}
     */
    public function notifyNewAssignment(Assessment $assessment, ?User $triggeredBy = null): array
    {
        $stats = ['sent' => 0, 'skipped' => 0, 'failed' => 0];

        if (! $this->isNotifiableAssignment($assessment)) {
            return $stats;
        }

        $assessment->loadMissing([
            'section.course.teacher.user',
            'section.course.classRoom',
            'section.course.teachingAssignment.subject',
        ]);

        $section = $assessment->section;
        $course = $section?->course;

        if (! $course || ! $course->is_active || $course->is_deleted) {
            return $stats;
        }

        $actor = $triggeredBy ?? Auth::user();
        $students = $this->resolveTargetStudents($course);

        if ($students->isEmpty()) {
            return $stats;
        }

        $courseName = $course->name;
        $subjectName = $course->teachingAssignment?->subject?->name;
        $teacherName = $course->teacher?->user?->name;
        $dueAtFormatted = $assessment->end_at?->timezone(config('app.timezone', 'Asia/Jakarta'))->format('d M Y H:i');

        $title = 'Tugas Baru: '.$assessment->title;
        $messageParts = ["Ada tugas baru pada mata pelajaran {$courseName}"];
        if ($section->title) {
            $messageParts[0] .= " ({$section->title})";
        }
        $messageParts[0] .= '.';
        if ($dueAtFormatted) {
            $messageParts[] = "Tenggat pengumpulan: {$dueAtFormatted}.";
        }
        $message = implode(' ', $messageParts);

        $payloadData = [
            'assessment_id' => $assessment->id,
            'assessment_title' => $assessment->title,
            'assessment_type' => $assessment->assessment_type,
            'course_id' => $course->id,
            'course_name' => $courseName,
            'subject_name' => $subjectName,
            'section_id' => $section->id,
            'section_title' => $section->title,
            'teacher_name' => $teacherName,
            'start_at' => $assessment->start_at?->toIso8601String(),
            'end_at' => $assessment->end_at?->toIso8601String(),
        ];

        $alreadyNotifiedUserIds = UserNotification::query()
            ->where('type', UserNotification::TYPE_NEW_ASSIGNMENT)
            ->where('entity_type', 'assessment')
            ->where('entity_id', $assessment->id)
            ->pluck('user_id')
            ->flip();

        foreach ($students as $student) {
            $recipient = $student->user;
            if (! $recipient || ! $recipient->is_active || $recipient->is_deleted) {
                continue;
            }

            $meta = [
                'student_id' => $student->id,
                'class_room_id' => $student->class_room_id,
                'course_id' => $course->id,
                'course_name' => $courseName,
                'assessment_id' => $assessment->id,
            ];

            if ($alreadyNotifiedUserIds->has($recipient->id)) {
                $stats['skipped']++;
                continue;
            }

            try {
                $notification = UserNotification::create([
                    'user_id' => $recipient->id,
                    'type' => UserNotification::TYPE_NEW_ASSIGNMENT,
                    'title' => $title,
                    'message' => $message,
                    'data' => $payloadData,
                    'entity_type' => 'assessment',
                    'entity_id' => $assessment->id,
                    'is_read' => false,
                ]);

                NotificationLog::create([
                    'notification_id' => $notification->id,
                    'user_id' => $recipient->id,
                    'triggered_by_user_id' => $actor?->id,
                    'channel' => NotificationLog::CHANNEL_IN_APP,
                    'event' => UserNotification::TYPE_NEW_ASSIGNMENT,
                    'status' => NotificationLog::STATUS_SENT,
                    'title' => $title,
                    'message' => $message,
                    'entity_type' => 'assessment',
                    'entity_id' => $assessment->id,
                    'meta' => $meta,
                    'sent_at' => now(),
                    'created_at' => now(),
                ]);

                $alreadyNotifiedUserIds->put($recipient->id, true);
                $stats['sent']++;
            } catch (Throwable $e) {
                report($e);
                $stats['failed']++;

                try {
                    NotificationLog::create([
                        'notification_id' => null,
                        'user_id' => $recipient->id,
                        'triggered_by_user_id' => $actor?->id,
                        'channel' => NotificationLog::CHANNEL_IN_APP,
                        'event' => UserNotification::TYPE_NEW_ASSIGNMENT,
                        'status' => NotificationLog::STATUS_FAILED,
                        'title' => $title,
                        'message' => $message,
                        'entity_type' => 'assessment',
                        'entity_id' => $assessment->id,
                        'error_message' => $e->getMessage(),
                        'meta' => $meta,
                        'sent_at' => null,
                        'created_at' => now(),
                    ]);
                } catch (Throwable $logError) {
                    report($logError);
                }
            }
        }

        return $stats;
    }

    public function isNotifiableAssignment(Assessment $assessment): bool
    {
        return (bool) $assessment->is_published
            && ! (bool) $assessment->is_exam
            && ($assessment->assessment_type ?? 'practice') === 'practice';
    }

    /**
     * @return Collection<int, Student>
     */
    private function resolveTargetStudents(Course $course): Collection
    {
        $activeYear = $this->academicYears->active();

        if ($course->academic_year_id !== null && $activeYear && $course->academic_year_id !== $activeYear->id) {
            return collect();
        }

        $query = Student::query()
            ->with('user')
            ->where('is_deleted', false)
            ->where('is_active', true)
            ->where('is_graduated', false)
            ->whereHas('user', fn ($q) => $q->where('is_deleted', false)->where('is_active', true));

        if ($course->class_room_id !== null) {
            return $query->where(function ($q) use ($course) {
                $q->where('class_room_id', $course->class_room_id)
                    ->orWhereHas('courses', fn ($c) => $c->whereKey($course->id));
            })->get();
        }

        return $query->get()
            ->filter(fn (Student $student) => $this->assessments->canStudentViewCourse($student, $course))
            ->values();
    }

    public function formatNotification(UserNotification $notification): array
    {
        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'message' => $notification->message,
            'data' => $notification->data,
            'entity_type' => $notification->entity_type,
            'entity_id' => $notification->entity_id,
            'is_read' => (bool) $notification->is_read,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }

    public function formatLog(NotificationLog $log): array
    {
        return [
            'id' => $log->id,
            'notification_id' => $log->notification_id,
            'channel' => $log->channel,
            'event' => $log->event,
            'event_label' => NotificationLog::EVENTS[$log->event] ?? $log->event,
            'status' => $log->status,
            'status_label' => NotificationLog::STATUSES[$log->status] ?? $log->status,
            'title' => $log->title,
            'message' => $log->message,
            'entity_type' => $log->entity_type,
            'entity_id' => $log->entity_id,
            'error_message' => $log->error_message,
            'meta' => $log->meta,
            'recipient' => $log->user ? [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'username' => $log->user->username,
                'role' => $log->user->role,
            ] : null,
            'triggered_by' => $log->triggeredBy ? [
                'id' => $log->triggeredBy->id,
                'name' => $log->triggeredBy->name,
                'username' => $log->triggeredBy->username,
                'role' => $log->triggeredBy->role,
            ] : null,
            'sent_at' => $log->sent_at?->toIso8601String(),
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
