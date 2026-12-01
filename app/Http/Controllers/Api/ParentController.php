<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Submission;
use App\Services\AssessmentService;
use App\Services\CourseGroupService;
use App\Services\GradeReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ParentController extends Controller
{
    public function dashboard(Request $request, GradeReportService $reports, CourseGroupService $groups)
    {
        $student = $request->user()->parentProfile->student()->with('user', 'classRoom')->firstOrFail();
        $courses = Course::where('is_active', true)->where('is_deleted', false)->get()
            ->filter(fn (Course $course) => app(AssessmentService::class)->canStudentViewCourse($student, $course))
            ->map(function (Course $course) use ($student, $groups) {
                // Own + grouped (sibling rombel) published materials visible to this rombel.
                $materialIds = $groups->visibleMaterials($course)->keys();
                $completed = $materialIds->isEmpty() ? 0 : DB::table('material_progress')
                    ->where('student_id', $student->id)->whereIn('material_id', $materialIds)->count();
                return [
                    'course' => $course,
                    'materials_total' => $materialIds->count(),
                    'materials_completed' => $completed,
                    'progress_percent' => $materialIds->isEmpty() ? 0 : round($completed / $materialIds->count() * 100, 2),
                ];
            })->values();

        $submissions = Submission::where('student_id', $student->id)
            ->with('assessment.section.course')->latest()->get();

        // Hide draft / unpublished grades from parents (GURU-006).
        $submissions->each(function (Submission $submission) use ($reports) {
            $visible = $reports->isGradeVisibleToStudent($submission);
            $submission->setAttribute('grade_visible', $visible);

            if (! $visible) {
                if ($submission->status === 'graded') {
                    $submission->setAttribute('status', 'submitted');
                }
                $submission->setAttribute('score', null);
                $submission->setAttribute('feedback', null);
                $submission->setAttribute('rubric_scores', null);
            }

            $submission->makeHidden('is_draft_grade');
        });

        return response()->json(['data' => [
            'student' => $student,
            'course_progress' => $courses,
            'submissions' => $submissions,
            'alerts' => ['pending_grading' => $submissions->where('status', 'submitted')->count()],
        ]]);
    }

    /**
     * Parents may only maintain their own WhatsApp / phone number.
     * Name, address and child link stay admin-managed.
     */
    public function updateProfile(Request $request)
    {
        $profile = $request->user()->parentProfile;
        abort_if($profile === null || $profile->is_deleted, 404, 'Profil orang tua tidak ditemukan.');

        if ($request->has('phone') && is_string($phone = $request->input('phone'))) {
            $request->merge(['phone' => preg_replace('/\D/', '', $phone) ?: null]);
        }

        $data = $request->validate([
            'phone' => ['present', 'nullable', 'digits_between:8,15'],
        ], [
            'phone.digits_between' => 'Nomor WhatsApp / HP harus terdiri dari 8–15 angka.',
        ]);

        $profile->update(['phone' => $data['phone']]);

        return response()->json([
            'data' => $profile->fresh(),
            'message' => $data['phone'] ? 'Nomor WhatsApp / HP berhasil disimpan.' : 'Nomor WhatsApp / HP berhasil dihapus.',
        ]);
    }
}
