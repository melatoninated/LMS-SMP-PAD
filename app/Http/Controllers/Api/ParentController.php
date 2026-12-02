<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Submission;
use App\Services\AcademicYearService;
use App\Services\AssessmentService;
use App\Services\CourseGroupService;
use App\Services\GradeReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ParentController extends Controller
{
    public function dashboard(Request $request, GradeReportService $reports, CourseGroupService $groups, AcademicYearService $years)
    {
        $profile = $request->user()->parentProfile;
        abort_if($profile === null, 404, 'Profil orang tua tidak ditemukan.');

        // Multi-child: every linked child (primary + parent_student). Optional
        // ?student_id= selects which child the dashboard shows; default = primary.
        $children = $profile->students()->where('students.is_deleted', false)->with('user', 'classRoom.academicYear')->get();
        if ($profile->student_id !== null && ! $children->contains('id', $profile->student_id)) {
            $primary = $profile->student()->where('is_deleted', false)->with('user', 'classRoom.academicYear')->first();
            if ($primary !== null) {
                $children->prepend($primary);
            }
        }
        abort_if($children->isEmpty(), 404, 'Akun orang tua belum terhubung ke siswa.');

        $selectedId = $request->query('student_id');
        if ($selectedId !== null) {
            abort_unless($children->contains('id', (int) $selectedId), 403, 'Siswa ini tidak terhubung dengan akun Anda.');
        }
        $student = $children->firstWhere('id', (int) ($selectedId ?? $profile->student_id)) ?? $children->first();

        // Period selector: with ?selected_semester_id= only that semester's
        // academic year is shown (sections of the other semester are hidden by
        // SemesterScope). Without it the dashboard stays unfiltered.
        $selectedSemester = $request->query('selected_semester_id') !== null ? $years->selectedSemester($request) : null;
        $selectedYearId = $selectedSemester?->academic_year_id;
        $inSelectedYear = fn (?Course $course) => $course !== null
            && ($selectedYearId === null || $course->academic_year_id === null || (int) $course->academic_year_id === (int) $selectedYearId);

        $courses = Course::where('is_active', true)->where('is_deleted', false)->get()
            ->filter(fn (Course $course) => $inSelectedYear($course))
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
        if ($selectedSemester !== null) {
            $submissions = $submissions
                ->filter(fn (Submission $submission) => $inSelectedYear($submission->assessment?->section?->course))
                ->values();
        }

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

        // The year chip on the parent dashboard reads student.class_room.academic_year
        // first, then data.academic_year; fall back to the active year when the
        // child's class has none.
        $academicYear = $selectedSemester?->academicYear ?? $student->classRoom?->academicYear ?? $years->active();

        return response()->json(['data' => [
            'student' => $student,
            'academic_year' => $academicYear?->only(['id', 'name', 'is_active']),
            'selected_semester' => $selectedSemester?->only(['id', 'academic_year_id', 'semester_number', 'name', 'is_active']),
            'children' => $children->map(fn ($child) => [
                'id' => $child->id,
                'name' => $child->user?->name,
                'nisn' => $child->nisn,
                'class_room' => $child->classRoom ? ['id' => $child->classRoom->id, 'name' => $child->classRoom->name] : null,
                'relation' => $child->pivot?->relationship ?? 'Orang Tua',
                'is_primary' => (int) $child->id === (int) $profile->student_id,
                'is_selected' => (int) $child->id === (int) $student->id,
            ])->values(),
            'course_progress' => $courses,
            'submissions' => $submissions,
            'alerts' => ['pending_grading' => $submissions->where('status', 'submitted')->count()],
        ]]);
    }

    /**
     * GET /api/parent/academic-years — options for the parent semester
     * dropdown (read-only). Same shape as GET teacher/academic-years.
     */
    public function academicYears(AcademicYearService $years)
    {
        return response()->json(['data' => $years->periodOptions()]);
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
