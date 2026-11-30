<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\Course;
use App\Models\NotificationLog;
use App\Models\Student;
use App\Models\Submission;
use App\Models\Teacher;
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
        $students = $this->resolveTargetStudents($course, $assessment);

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
    private function resolveTargetStudents(Course $course, ?Assessment $assessment = null): Collection
    {
        $activeYear = $this->academicYears->active();

        if ($course->academic_year_id !== null && $activeYear && $course->academic_year_id !== $activeYear->id) {
            return collect();
        }

        if ($assessment !== null && $course->class_room_id !== null) {
            // Grouped (multi-rombel) content: notify every rombel listed in target_classes.
            $groups = app(CourseGroupService::class);

            return $groups->audienceStudents($course, $groups->assessmentTargets($assessment))
                ->filter(fn (Student $student) => $student->is_active && ! $student->is_graduated
                    && $student->user && $student->user->is_active && ! $student->user->is_deleted)
                ->values();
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

    /**
     * Notifikasi ke guru pengampu ketika siswa mengumpulkan asesmen.
     *
     * Untuk mencegah spam, notifikasi yang belum dibaca untuk asesmen yang sama
     * diperbarui (jumlah pengumpulan bertambah) alih-alih membuat baris baru.
     */
    public function notifyTeacherSubmission(Submission $submission, Assessment $assessment): void
    {
        try {
            $assessment->loadMissing('section.course.teacher.user');
            $course = $assessment->section?->course;
            $teacherUser = $course?->teacher?->user;

            if (! $course || ! $teacherUser || ! $teacherUser->is_active || $teacherUser->is_deleted) {
                return;
            }

            $submission->loadMissing('student.user');
            $studentName = $submission->student?->user?->name ?? 'Siswa';
            $needsGrading = $submission->score === null;
            $href = $needsGrading
                ? "/guru/mata-pelajaran/{$course->id}/asesmen/{$assessment->id}/nilai/{$submission->id}"
                : "/guru/mata-pelajaran/{$course->id}/asesmen/{$assessment->id}/pengumpulan";

            $existing = UserNotification::query()
                ->where('user_id', $teacherUser->id)
                ->where('type', UserNotification::TYPE_SUBMISSION_RECEIVED)
                ->where('entity_type', 'assessment')
                ->where('entity_id', $assessment->id)
                ->where('is_read', false)
                ->latest('id')
                ->first();

            $previous = is_array($existing?->data) ? $existing->data : [];
            $count = (int) ($previous['submissions_count'] ?? 0) + 1;
            $pending = (int) ($previous['pending_grading_count'] ?? 0) + ($needsGrading ? 1 : 0);

            $title = 'Pengumpulan Baru: '.$assessment->title;
            $message = $count === 1
                ? "{$studentName} mengumpulkan \"{$assessment->title}\" ({$course->name})."
                : "{$studentName} dan ".($count - 1)." siswa lain mengumpulkan \"{$assessment->title}\" ({$course->name}).";
            if ($pending > 0) {
                $message .= " {$pending} pengumpulan menunggu penilaian.";
            }

            $payload = [
                'href' => $pending > 0 && $count > 1
                    ? "/guru/mata-pelajaran/{$course->id}/asesmen/{$assessment->id}/pengumpulan"
                    : $href,
                'assessment_id' => $assessment->id,
                'assessment_title' => $assessment->title,
                'course_id' => $course->id,
                'course_name' => $course->name,
                'submission_id' => $submission->id,
                'student_id' => $submission->student_id,
                'student_name' => $studentName,
                'needs_grading' => $needsGrading,
                'submissions_count' => $count,
                'pending_grading_count' => $pending,
            ];

            if ($existing) {
                $existing->update(['title' => $title, 'message' => $message, 'data' => $payload]);
                $notification = $existing;
            } else {
                $notification = UserNotification::create([
                    'user_id' => $teacherUser->id,
                    'type' => UserNotification::TYPE_SUBMISSION_RECEIVED,
                    'title' => $title,
                    'message' => $message,
                    'data' => $payload,
                    'entity_type' => 'assessment',
                    'entity_id' => $assessment->id,
                    'is_read' => false,
                ]);
            }

            NotificationLog::create([
                'notification_id' => $notification->id,
                'user_id' => $teacherUser->id,
                'triggered_by_user_id' => $submission->student?->user_id,
                'channel' => NotificationLog::CHANNEL_IN_APP,
                'event' => UserNotification::TYPE_SUBMISSION_RECEIVED,
                'status' => NotificationLog::STATUS_SENT,
                'title' => $title,
                'message' => $message,
                'entity_type' => 'assessment',
                'entity_id' => $assessment->id,
                'meta' => ['submission_id' => $submission->id, 'student_id' => $submission->student_id],
                'sent_at' => now(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Notifikasi ke guru ketika admin menugaskan mata pelajaran/rombel.
     *
     * @param  array<int, string>  $classNames
     */
    public function notifyTeacherAssignment(Teacher $teacher, string $subjectName, array $classNames, ?User $triggeredBy = null): void
    {
        try {
            $teacherUser = $teacher->loadMissing('user')->user;
            if (! $teacherUser || ! $teacherUser->is_active || $teacherUser->is_deleted) {
                return;
            }

            $classes = implode(', ', array_filter($classNames));
            $title = 'Penugasan Mengajar: '.$subjectName;
            $message = "Anda ditugaskan mengajar {$subjectName}".($classes !== '' ? " untuk rombel {$classes}" : '').'.';

            $notification = UserNotification::create([
                'user_id' => $teacherUser->id,
                'type' => UserNotification::TYPE_TEACHING_ASSIGNMENT,
                'title' => $title,
                'message' => $message,
                'data' => [
                    'href' => '/guru/mata-pelajaran',
                    'subject_name' => $subjectName,
                    'class_names' => array_values($classNames),
                ],
                'entity_type' => 'teacher',
                'entity_id' => $teacher->id,
                'is_read' => false,
            ]);

            NotificationLog::create([
                'notification_id' => $notification->id,
                'user_id' => $teacherUser->id,
                'triggered_by_user_id' => ($triggeredBy ?? Auth::user())?->id,
                'channel' => NotificationLog::CHANNEL_IN_APP,
                'event' => UserNotification::TYPE_TEACHING_ASSIGNMENT,
                'status' => NotificationLog::STATUS_SENT,
                'title' => $title,
                'message' => $message,
                'entity_type' => 'teacher',
                'entity_id' => $teacher->id,
                'sent_at' => now(),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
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
            'href' => is_array($notification->data) ? ($notification->data['href'] ?? null) : null,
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
