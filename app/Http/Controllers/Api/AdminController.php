<?php

namespace App\Http\Controllers\Api;

use App\Exports\AuditLogsExport;
use App\Exports\GradesExport;
use App\Http\Controllers\Controller;
use App\Imports\StudentsImport;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\ParentProfile;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use App\Services\AcademicYearService;
use App\Services\ActivityReportService;
use App\Services\GradeReportService;
use App\Services\StudentUpdateService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class AdminController extends Controller
{
    public function dashboard()
    {
        return response()->json(['data' => [
            'students' => Student::where('is_deleted', false)->count(),
            'teachers' => Teacher::where('is_deleted', false)->count(),
            'parents' => ParentProfile::where('is_deleted', false)->count(),
            'courses' => Course::where('is_deleted', false)->count(),
            'active_year' => AcademicYear::where('is_active', true)->where('is_deleted', false)->first(),
            'classes' => ClassRoom::where('is_deleted', false)->withCount('students')->get(),
            'alerts' => [
                'students_need_class_update' => app(StudentUpdateService::class)->pendingCount(),
            ],
        ]]);
    }

    public function teachers(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => Teacher::where('is_deleted', false)->with('user')->get()]);
        }

        $data = $request->validate([
            'name' => ['required'],
            'email' => ['required', 'email', 'unique:users,email'],
            'password' => ['required', 'confirmed', 'min:8'],
            'employee_no' => ['required', 'string', 'max:100', 'unique:teachers,employee_no', 'unique:users,username'],
            'phone' => ['nullable'],
        ]);
        $user = User::create([
            'name' => $data['name'],
            'username' => $data['employee_no'],
            'email' => $data['email'],
            'password' => $data['password'],
            'role' => 'teacher',
            'must_change_password' => true,
        ]);

        return response()->json(['data' => Teacher::create([
            'user_id' => $user->id,
            'employee_no' => $data['employee_no'],
            'phone' => $data['phone'] ?? null,
        ])->load('user')], 201);
    }

    public function students(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => Student::where('is_deleted', false)->with(['user', 'classRoom'])->get()]);
        }

        $data = $request->validate([
            'name' => ['required'],
            'nisn' => ['required', 'digits:10', 'unique:students,nisn', 'unique:users,username'],
            'birth_date' => ['required', 'date'],
            'cohort_year' => ['required', 'integer'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
        ]);
        $user = User::create([
            'name' => $data['name'],
            'username' => $data['nisn'],
            'password' => Carbon::parse($data['birth_date'])->format('Ymd'),
            'role' => 'student',
            'must_change_password' => true,
        ]);
        unset($data['name']);

        return response()->json(['data' => Student::create($data + ['user_id' => $user->id])->load(['user', 'classRoom'])], 201);
    }

    public function resetStudentPassword(Student $student)
    {
        $this->ensureNotDeleted($student);
        $student->user->update(['password' => $student->birth_date->format('Ymd'), 'must_change_password' => true]);

        return response()->json(['message' => 'Password siswa direset ke tanggal lahir (YYYYMMDD).']);
    }

    public function resetTeacherPassword(Teacher $teacher)
    {
        $this->ensureNotDeleted($teacher);
        $defaultPassword = filled($teacher->employee_no) && strlen($teacher->employee_no) >= 8
            ? $teacher->employee_no
            : 'GuruDev!2026';
        $teacher->user->update(['password' => $defaultPassword, 'must_change_password' => true]);

        return response()->json(['message' => 'Password guru berhasil direset ke password default dan wajib diganti saat login berikutnya.']);
    }

    public function resetParentPassword(ParentProfile $parent)
    {
        $this->ensureNotDeleted($parent);
        $student = $parent->student ?? $parent->students()->first();
        abort_if($student === null, 422, 'Akun orang tua belum terhubung ke siswa.');
        $parent->user->update(['password' => $student->birth_date->format('Ymd'), 'must_change_password' => true]);

        return response()->json(['message' => 'Password orang tua direset ke tanggal lahir anak (YYYYMMDD).']);
    }

    public function importStudents(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'mimes:xlsx', 'max:10240']]);
        $import = new StudentsImport;
        Excel::import($import, $request->file('file'));
        if ($import->failures) {
            return response()->json([
                'message' => 'Impor dibatalkan; tidak ada data yang disimpan.',
                'failures' => $import->failures,
            ], 422);
        }
        return response()->json(['message' => 'Impor berhasil.', 'imported' => $import->imported], 201);
    }

    public function parents(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => ParentProfile::where('is_deleted', false)->with('user', 'student.user')->get()]);
        }

        $data = $request->validate([
            'name' => ['required'],
            'phone' => ['nullable'],
            'address' => ['nullable'],
            'student_id' => ['required', 'exists:students,id', 'unique:parents,student_id'],
        ]);
        $user = User::create([
            'name' => $data['name'],
            'username' => Student::findOrFail($data['student_id'])->nisn,
            'password' => Student::findOrFail($data['student_id'])->birth_date->format('Ymd'),
            'role' => 'parent',
            'must_change_password' => true,
        ]);
        $parent = ParentProfile::create([
            'user_id' => $user->id,
            'student_id' => $data['student_id'],
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'] ?? null,
        ]);
        $parent->students()->sync([$data['student_id']]);

        return response()->json(['data' => $parent->load('user', 'students.user')], 201);
    }

    public function classes(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => ClassRoom::where('is_deleted', false)->with('homeroomTeacher.user:id,name')->withCount('students')->orderBy('grade_level')->orderBy('name')->get()]);
        }

        $class = ClassRoom::create($request->validate([
            'name' => ['required', 'unique:class_rooms,name'],
            'grade_level' => ['required', 'integer', 'in:7,8,9'],
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'homeroom_teacher_id' => ['nullable', Rule::exists('teachers', 'id')->where(fn ($q) => $q->where('is_deleted', false))],
        ]));

        return response()->json(['data' => $class->load('homeroomTeacher.user:id,name')], 201);
    }

    public function academicYears(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => AcademicYear::where('is_deleted', false)->orderByDesc('start_year')->get()]);
        }

        $year = AcademicYear::create($request->validate([
            'name' => ['required', 'regex:/^\d{4}\/\d{4}$/', 'unique:academic_years,name'],
            'start_year' => ['required', 'integer', 'unique:academic_years,start_year'],
        ]));

        return response()->json(['data' => $year], 201);
    }

    public function activate(AcademicYear $academicYear, AcademicYearService $service)
    {
        $this->ensureNotDeleted($academicYear);
        $service->activate($academicYear);

        return response()->json(['data' => $academicYear->fresh(), 'message' => 'Tahun ajaran aktif diperbarui.']);
    }

    public function teacher(Request $request, Teacher $teacher)
    {
        $this->ensureNotDeleted($teacher);
        if ($request->isMethod('delete')) {
            return $this->softDelete($teacher, $teacher->user);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users', 'email')->ignore($teacher->user_id)],
            'employee_no' => ['required', 'string', 'max:100', Rule::unique('teachers', 'employee_no')->ignore($teacher->id), Rule::unique('users', 'username')->where('role', 'teacher')->ignore($teacher->user_id)],
            'phone' => ['nullable', 'string', 'max:50'],
        ]);
        DB::transaction(function () use ($teacher, $data) {
            $teacher->user->update(['name' => $data['name'], 'email' => $data['email'], 'username' => $data['employee_no']]);
            $teacher->update(['employee_no' => $data['employee_no'], 'phone' => $data['phone'] ?? null]);
        });
        return response()->json(['data' => $teacher->fresh('user')]);
    }

    public function student(Request $request, Student $student)
    {
        $this->ensureNotDeleted($student);
        if ($request->isMethod('delete')) {
            return $this->softDelete($student, $student->user);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'nisn' => ['required', 'digits:10', Rule::unique('students', 'nisn')->ignore($student->id), Rule::unique('users', 'username')->where('role', 'student')->ignore($student->user_id)],
            'birth_date' => ['required', 'date_format:Y-m-d'],
            'cohort_year' => ['required', 'integer'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
        ]);
        DB::transaction(function () use ($student, $data) {
            $student->user->update(['name' => $data['name'], 'username' => $data['nisn']]);
            $student->update(collect($data)->except('name')->all());
            if ($student->parentProfile?->user !== null) {
                $student->parentProfile->user->update(['username' => $data['nisn']]);
            }
            $activeYear = app(AcademicYearService::class)->active();
            if ($activeYear !== null && ! empty($data['class_room_id'])) {
                $student->classHistories()->updateOrCreate(
                    ['academic_year_id' => $activeYear->id],
                    ['class_room_id' => $data['class_room_id']]
                );
            }
        });
        return response()->json(['data' => $student->fresh(['user', 'classRoom'])]);
    }

    public function parent(Request $request, ParentProfile $parent)
    {
        $this->ensureNotDeleted($parent);
        if ($request->isMethod('delete')) {
            return $this->softDelete($parent, $parent->user);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'student_id' => ['required', 'exists:students,id', Rule::unique('parents', 'student_id')->ignore($parent->id)],
            'phone' => ['nullable', 'string', 'max:50'], 'address' => ['nullable', 'string'],
        ]);
        $student = Student::where('is_deleted', false)->findOrFail($data['student_id']);
        DB::transaction(function () use ($parent, $student, $data) {
            $parent->user->update(['name' => $data['name'], 'username' => $student->nisn]);
            $parent->update(['student_id' => $student->id, 'phone' => $data['phone'] ?? null, 'address' => $data['address'] ?? null]);
            $parent->students()->sync([$student->id]);
        });
        return response()->json(['data' => $parent->fresh(['user', 'student.user'])]);
    }

    public function classRoom(Request $request, ClassRoom $classRoom)
    {
        $this->ensureNotDeleted($classRoom);
        if ($request->isMethod('delete')) return $this->softDelete($classRoom);
        $classRoom->update($request->validate([
            'name' => ['required', Rule::unique('class_rooms', 'name')->ignore($classRoom->id)],
            'grade_level' => ['required', 'integer', 'in:7,8,9'],
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'is_active' => ['sometimes', 'boolean'],
            'homeroom_teacher_id' => ['sometimes', 'nullable', Rule::exists('teachers', 'id')->where(fn ($q) => $q->where('is_deleted', false))],
        ]));
        return response()->json(['data' => $classRoom->fresh('homeroomTeacher.user:id,name')]);
    }

    public function academicYear(Request $request, AcademicYear $academicYear)
    {
        $this->ensureNotDeleted($academicYear);
        if ($request->isMethod('delete')) return $this->softDelete($academicYear);
        $academicYear->update($request->validate([
            'name' => ['required', 'regex:/^\d{4}\/\d{4}$/', Rule::unique('academic_years', 'name')->ignore($academicYear->id)],
            'start_year' => ['required', 'integer', Rule::unique('academic_years', 'start_year')->ignore($academicYear->id)],
        ]));
        return response()->json(['data' => $academicYear->fresh()]);
    }

    public function subjects(Request $request)
    {
        if ($request->isMethod('get')) return response()->json(['data' => Subject::where('is_deleted', false)->get()]);
        $subject = Subject::create($request->validate(['code' => ['required', 'string', 'max:50', 'unique:subjects,code'], 'name' => ['required', 'string', 'max:255', 'unique:subjects,name']]));
        return response()->json(['data' => $subject], 201);
    }

    public function subject(Request $request, Subject $subject)
    {
        $this->ensureNotDeleted($subject);
        if ($request->isMethod('delete')) return $this->softDelete($subject);
        $subject->update($request->validate(['code' => ['required', 'string', 'max:50', Rule::unique('subjects', 'code')->ignore($subject->id)], 'name' => ['required', 'string', 'max:255', Rule::unique('subjects', 'name')->ignore($subject->id)]]));
        return response()->json(['data' => $subject->fresh()]);
    }

    public function teachingAssignments(Request $request)
    {
        if ($request->isMethod('get')) return response()->json(['data' => TeachingAssignment::where('is_deleted', false)->with('teacher.user', 'subject', 'academicYear', 'classRoom')->get()]);
        $data = $this->validatedAssignment($request);
        $assignment = TeachingAssignment::create($data);
        return response()->json(['data' => $assignment->load('teacher.user', 'subject', 'academicYear', 'classRoom')], 201);
    }

    public function teachingAssignment(Request $request, TeachingAssignment $teachingAssignment)
    {
        $this->ensureNotDeleted($teachingAssignment);
        if ($request->isMethod('delete')) return $this->softDelete($teachingAssignment);
        $teachingAssignment->update($this->validatedAssignment($request, $teachingAssignment->id));
        return response()->json(['data' => $teachingAssignment->fresh('teacher.user', 'subject', 'academicYear', 'classRoom')]);
    }

    // ─── Laporan Aktivitas Pengguna ───────────────────────────────

    public function auditLogs(Request $request, ActivityReportService $reports)
    {
        $filters = $reports->validateFilters($request);
        $paginator = $reports->query($filters)
            ->paginate($filters['per_page'] ?? 25)
            ->withQueryString()
            ->through(fn (AuditLog $log) => $reports->format($log));

        return response()->json($paginator);
    }

    public function auditLogFilters(ActivityReportService $reports)
    {
        return response()->json(['data' => $reports->filterOptions()]);
    }

    public function exportAuditLogs(Request $request, ActivityReportService $reports)
    {
        $filters = $reports->validateFilters($request);

        return Excel::download(new AuditLogsExport($filters), 'log_aktivitas_'.now()->format('Ymd_His').'.xlsx');
    }

    // ─── Update Data Siswa ────────────────────────────────────────

    public function studentUpdates(Request $request, StudentUpdateService $updates)
    {
        return response()->json($updates->report($updates->validateFilters($request)));
    }

    // ─── Master Data Semester ─────────────────────────────────────

    public function semesters(Request $request)
    {
        if ($request->isMethod('get')) {
            return response()->json(['data' => Semester::where('is_deleted', false)
                ->with('academicYear:id,name,start_year')
                ->orderByDesc('academic_year_id')
                ->orderBy('semester_number')
                ->get()]);
        }

        $data = $request->validate([
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'semester_number'  => ['required', 'integer', 'in:1,2'],
            'name'             => ['required', 'string', 'max:100'],
            'start_date'       => ['nullable', 'date'],
            'end_date'         => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $exists = Semester::where('academic_year_id', $data['academic_year_id'])
            ->where('semester_number', $data['semester_number'])
            ->where('is_deleted', false)
            ->exists();
        abort_if($exists, 422, 'Semester tersebut sudah ada untuk tahun ajaran ini.');

        $semester = Semester::create($data);

        return response()->json(['data' => $semester->load('academicYear:id,name,start_year')], 201);
    }

    public function semester(Request $request, Semester $semester)
    {
        $this->ensureNotDeleted($semester);

        if ($request->isMethod('delete')) {
            return $this->softDelete($semester);
        }

        $data = $request->validate([
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'semester_number'  => ['required', 'integer', 'in:1,2'],
            'name'             => ['required', 'string', 'max:100'],
            'start_date'       => ['nullable', 'date'],
            'end_date'         => ['nullable', 'date', 'after_or_equal:start_date'],
        ]);

        $duplicate = Semester::where('academic_year_id', $data['academic_year_id'])
            ->where('semester_number', $data['semester_number'])
            ->where('is_deleted', false)
            ->where('id', '!=', $semester->id)
            ->exists();
        abort_if($duplicate, 422, 'Semester tersebut sudah ada untuk tahun ajaran ini.');

        $semester->update($data);

        return response()->json(['data' => $semester->fresh('academicYear:id,name,start_year')]);
    }

    public function activateSemester(Semester $semester)
    {
        $this->ensureNotDeleted($semester);

        DB::transaction(function () use ($semester) {
            Semester::where('is_deleted', false)->update(['is_active' => false]);
            $semester->update(['is_active' => true]);
        });

        return response()->json([
            'data'    => $semester->fresh('academicYear:id,name,start_year'),
            'message' => 'Semester aktif diperbarui.',
        ]);
    }

    // ─── Submissions & Grades ─────────────────────────────────────

    public function submissions(Request $request, GradeReportService $reports)
    {
        $filters = $reports->validateFilters($request, true);
        $submissions = $reports->query($filters)->get()->each(function ($submission) use ($reports) {
            $score = $submission->score !== null ? (float) $submission->score : null;
            $kktp = $submission->assessment?->passing_score !== null ? (float) $submission->assessment->passing_score : null;
            $submission->setAttribute('kktp_status', $reports->resolveKktpStatus($score, $kktp));
        });

        return response()->json(['data' => $submissions]);
    }

    public function gradeReport(Request $request, GradeReportService $reports)
    {
        $filters = $reports->validateFilters($request, true);

        return response()->json(['data' => $reports->buildReport($filters)]);
    }

    public function exportGrades(Request $request, GradeReportService $reports)
    {
        $filters = $reports->validateFilters($request, true);

        return Excel::download(new GradesExport(null, $filters), 'rekap_nilai_admin.xlsx');
    }

    private function validatedAssignment(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'teacher_id' => ['required', 'exists:teachers,id'], 'subject_id' => ['required', 'exists:subjects,id'],
            'academic_year_id' => ['required', 'exists:academic_years,id'], 'class_room_id' => ['required', 'exists:class_rooms,id'],
            'grade_level' => ['required', 'integer', 'in:7,8,9'],
        ]);
        $class = ClassRoom::where('is_deleted', false)->findOrFail($data['class_room_id']);
        abort_unless($class->grade_level === (int) $data['grade_level'] && $class->academic_year_id === (int) $data['academic_year_id'], 422, 'Rombel harus sesuai tingkat dan tahun ajaran penugasan.');

        $duplicate = TeachingAssignment::where('teacher_id', $data['teacher_id'])
            ->where('subject_id', $data['subject_id'])
            ->where('academic_year_id', $data['academic_year_id'])
            ->where('class_room_id', $data['class_room_id'])
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->exists();
        abort_if($duplicate, 422, 'Penugasan mengajar dengan kombinasi guru, mapel, tahun ajaran, dan rombel tersebut sudah ada.');

        return $data;
    }

    private function ensureNotDeleted(object $model): void
    {
        abort_if((bool) ($model->is_deleted ?? false), 404);
    }

    private function softDelete(object $model, ?User $user = null)
    {
        $attributes = ['is_deleted' => true];
        if (isset($model->is_active)) $attributes['is_active'] = false;
        $model->update($attributes);
        $user?->update(['is_deleted' => true, 'is_active' => false]);
        return response()->noContent();
    }
}
