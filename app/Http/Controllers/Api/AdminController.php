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
use App\Services\NotificationService;
use App\Services\StudentUpdateService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

class AdminController extends Controller
{
    private const GENDER_MESSAGES = ['gender.in' => 'Jenis kelamin harus L (Laki-laki) atau P (Perempuan).'];

    /** Accept "L"/"P" as well as the UI labels "Laki-laki"/"Perempuan"; stored as L/P. */
    private function normalizeGender(Request $request): void
    {
        if (! $request->has('gender')) {
            return;
        }
        $value = $request->input('gender');
        if (is_string($value)) {
            $key = strtolower(trim($value));
            $value = match (true) {
                $key === '' => null,
                in_array($key, ['l', 'laki-laki', 'laki laki', 'male'], true) => 'L',
                in_array($key, ['p', 'perempuan', 'female'], true) => 'P',
                default => $value,
            };
        }
        $request->merge(['gender' => $value]);
    }

    public function dashboard()
    {
        return response()->json(['data' => [
            'users' => User::where('is_deleted', false)->count(),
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
            $students = Student::where('is_deleted', false)->with(['user', 'classRoom'])->get();
            $userIds = $students->pluck('user_id')->filter()->unique()->values();

            $now = now();
            $tokenStats = $userIds->isEmpty()
                ? collect()
                : DB::table('personal_access_tokens')
                    ->select('tokenable_id')
                    ->selectRaw('SUM(CASE WHEN expires_at IS NULL OR expires_at > ? THEN 1 ELSE 0 END) as active_tokens_count', [$now])
                    ->selectRaw('MAX(COALESCE(last_used_at, created_at)) as last_token_activity_at')
                    ->selectRaw('MAX(created_at) as last_token_created_at')
                    ->where('tokenable_type', User::class)
                    ->whereIn('tokenable_id', $userIds)
                    ->groupBy('tokenable_id')
                    ->get()
                    ->keyBy('tokenable_id');

            $auditStats = $userIds->isEmpty()
                ? collect()
                : DB::table('audit_logs')
                    ->select('user_id')
                    ->selectRaw('MAX(created_at) as last_audit_at')
                    ->selectRaw("MAX(CASE WHEN event IN ('api_login', 'login') AND status = ? THEN created_at END) as last_login_at", [AuditLog::STATUS_SUCCESS])
                    ->whereIn('user_id', $userIds)
                    ->groupBy('user_id')
                    ->get()
                    ->keyBy('user_id');

            $activeLoginCount = 0;
            $mustChangePasswordCount = 0;

            $students->each(function (Student $student) use ($tokenStats, $auditStats, &$activeLoginCount, &$mustChangePasswordCount) {
                $token = $tokenStats->get($student->user_id);
                $audit = $auditStats->get($student->user_id);

                $isLoggedIn = $token !== null && (int) $token->active_tokens_count > 0;
                if ($isLoggedIn) {
                    $activeLoginCount++;
                }

                if ($student->user?->must_change_password) {
                    $mustChangePasswordCount++;
                }

                $lastLoginRaw = $audit?->last_login_at ?? $token?->last_token_created_at;
                $lastActivityCandidates = array_filter([
                    $token?->last_token_activity_at,
                    $audit?->last_audit_at,
                ]);
                $lastActivityRaw = empty($lastActivityCandidates)
                    ? null
                    : collect($lastActivityCandidates)->map(fn ($ts) => Carbon::parse($ts))->max();

                $student->setAttribute('is_logged_in', $isLoggedIn);
                $student->setAttribute('last_login_at', $lastLoginRaw ? Carbon::parse($lastLoginRaw)->toIso8601String() : null);
                $student->setAttribute('last_activity_at', $lastActivityRaw?->toIso8601String());
            });

            return response()->json([
                'data' => $students,
                'summary' => [
                    'total_students' => $students->count(),
                    'active_login_students' => $activeLoginCount,
                    'must_change_password_students' => $mustChangePasswordCount,
                ],
            ]);
        }

        $this->normalizeGender($request);
        $data = $request->validate([
            'name' => ['required'],
            'nisn' => ['required', 'digits:10', 'unique:students,nisn', 'unique:users,username'],
            'birth_date' => ['required', 'date'],
            'cohort_year' => ['required', 'integer'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
            'gender' => ['nullable', 'in:L,P'],
        ], self::GENDER_MESSAGES);

        $student = DB::transaction(function () use ($data) {
            $name = $data['name'];
            $defaultPassword = Carbon::parse($data['birth_date'])->format('dmY');

            $user = User::create([
                'name' => $name,
                'username' => $data['nisn'],
                'password' => $defaultPassword,
                'role' => 'student',
                'must_change_password' => true,
            ]);
            unset($data['name']);

            $student = Student::create($data + ['user_id' => $user->id]);

            $parentUser = User::create([
                'name' => 'Orang Tua '.$name,
                'username' => $data['nisn'],
                'password' => $defaultPassword,
                'role' => 'parent',
                'must_change_password' => true,
            ]);
            $parent = ParentProfile::create([
                'user_id' => $parentUser->id,
                'student_id' => $student->id,
            ]);
            $parent->students()->attach($student);

            return $student;
        });

        return response()->json(['data' => $student->load(['user', 'classRoom', 'parentProfile.user'])], 201);
    }

    public function resetStudentPassword(Student $student)
    {
        $this->ensureNotDeleted($student);
        $student->user->update(['password' => $student->birth_date->format('dmY'), 'must_change_password' => true]);

        return response()->json(['message' => 'Password siswa direset ke tanggal lahir (DDMMYYYY).']);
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
        $parent->user->update(['password' => $student->birth_date->format('dmY'), 'must_change_password' => true]);

        return response()->json(['message' => 'Password orang tua direset ke tanggal lahir anak (DDMMYYYY).']);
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
            'password' => Student::findOrFail($data['student_id'])->birth_date->format('dmY'),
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
        $this->normalizeGender($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'nisn' => ['required', 'digits:10', Rule::unique('students', 'nisn')->ignore($student->id), Rule::unique('users', 'username')->where('role', 'student')->ignore($student->user_id)],
            'birth_date' => ['required', 'date_format:Y-m-d'],
            'cohort_year' => ['required', 'integer'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
            // "sometimes": older clients that omit gender keep the stored value.
            'gender' => ['sometimes', 'nullable', 'in:L,P'],
        ], self::GENDER_MESSAGES);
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
        if ($request->isMethod('get')) {
            $assignments = TeachingAssignment::where('is_deleted', false)
                ->with('teacher.user', 'subject', 'academicYear', 'classRoom')
                ->get();

            $grouped = $assignments
                ->groupBy(fn (TeachingAssignment $item) => "{$item->teacher_id}-{$item->subject_id}-{$item->academic_year_id}-{$item->grade_level}")
                ->map(fn ($group) => $this->formatGroupedAssignment($group))
                ->values();

            return response()->json(['data' => $grouped]);
        }

        $validated = $this->validatedAssignments($request);

        DB::transaction(function () use ($validated) {
            $subject = Subject::findOrFail($validated['subject_id']);

            foreach ($validated['class_room_ids'] as $classRoomId) {
                $this->upsertAssignmentWithCourse($validated, $classRoomId, $subject);
            }
        });

        $group = $this->fetchAssignmentGroup(
            $validated['teacher_id'],
            $validated['subject_id'],
            $validated['academic_year_id'],
            $validated['grade_level']
        );

        $this->notifyAssignedTeacher($validated, $request);

        return response()->json([
            'data' => $this->formatGroupedAssignment($group),
            'meta' => ['created_count' => count($validated['class_room_ids'])],
        ], 201);
    }

    public function teachingAssignment(Request $request, TeachingAssignment $teachingAssignment)
    {
        $this->ensureNotDeleted($teachingAssignment);

        $groupAssignments = TeachingAssignment::where('is_deleted', false)
            ->where('teacher_id', $teachingAssignment->teacher_id)
            ->where('subject_id', $teachingAssignment->subject_id)
            ->where('academic_year_id', $teachingAssignment->academic_year_id)
            ->where('grade_level', $teachingAssignment->grade_level)
            ->get();

        if ($request->isMethod('delete')) {
            DB::transaction(function () use ($groupAssignments) {
                $ids = $groupAssignments->pluck('id');
                TeachingAssignment::whereIn('id', $ids)->update(['is_deleted' => true]);
                Course::whereIn('teaching_assignment_id', $ids)->update([
                    'is_deleted' => true,
                    'is_active' => false,
                ]);
            });

            return response()->noContent();
        }

        $validated = $this->validatedAssignments($request, $groupAssignments->pluck('id')->all());

        DB::transaction(function () use ($teachingAssignment, $groupAssignments, $validated) {
            $subject = Subject::findOrFail($validated['subject_id']);
            $sameKey = $teachingAssignment->teacher_id === $validated['teacher_id']
                && $teachingAssignment->subject_id === $validated['subject_id']
                && $teachingAssignment->academic_year_id === $validated['academic_year_id'];

            if ($sameKey) {
                $toDeleteIds = $groupAssignments
                    ->reject(fn (TeachingAssignment $item) => in_array($item->class_room_id, $validated['class_room_ids'], true))
                    ->pluck('id');

                if ($toDeleteIds->isNotEmpty()) {
                    TeachingAssignment::whereIn('id', $toDeleteIds)->update(['is_deleted' => true]);
                    Course::whereIn('teaching_assignment_id', $toDeleteIds)->update([
                        'is_deleted' => true,
                        'is_active' => false,
                    ]);
                }
            } else {
                $ids = $groupAssignments->pluck('id');
                TeachingAssignment::whereIn('id', $ids)->update(['is_deleted' => true]);
                Course::whereIn('teaching_assignment_id', $ids)->update([
                    'is_deleted' => true,
                    'is_active' => false,
                ]);
            }

            foreach ($validated['class_room_ids'] as $classRoomId) {
                $this->upsertAssignmentWithCourse($validated, $classRoomId, $subject);
            }
        });

        $group = $this->fetchAssignmentGroup(
            $validated['teacher_id'],
            $validated['subject_id'],
            $validated['academic_year_id'],
            $validated['grade_level']
        );

        return response()->json(['data' => $this->formatGroupedAssignment($group)]);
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

    public function semesters(Request $request, AcademicYearService $academicYearService)
    {
        $academicYearRelation = ['academicYear' => function ($query) {
            $query->select('id', 'name', 'start_year', 'is_active')
                ->withCount([
                    'classRooms' => fn ($q) => $q->where('is_deleted', false),
                    'studentClassHistories as students_count',
                ]);
        }];

        if ($request->isMethod('get')) {
            return response()->json(['data' => Semester::where('is_deleted', false)
                ->with($academicYearRelation)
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
            'is_active'        => ['sometimes', 'boolean'],
        ]);

        $activate = (bool) ($data['is_active'] ?? false);
        unset($data['is_active']);

        $existing = Semester::where('academic_year_id', $data['academic_year_id'])
            ->where('semester_number', $data['semester_number'])
            ->first();

        abort_if($existing && ! $existing->is_deleted, 422, 'Semester tersebut sudah ada untuk tahun ajaran ini.');

        $semester = DB::transaction(function () use ($existing, $data, $activate, $academicYearService) {
            if ($activate) {
                $academicYear = AcademicYear::where('is_deleted', false)->findOrFail($data['academic_year_id']);
                if (! $academicYear->is_active) {
                    $academicYearService->activate($academicYear);
                }

                Semester::where('is_deleted', false)->update(['is_active' => false]);
            }

            if ($existing) {
                $existing->update([
                    ...$data,
                    'is_deleted' => false,
                    'is_active'  => $activate,
                ]);

                return $existing->fresh();
            }

            return Semester::create([
                ...$data,
                'is_active' => $activate,
            ]);
        });

        return response()->json(['data' => $semester->load($academicYearRelation)], 201);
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

    public function activateSemester(Semester $semester, AcademicYearService $academicYearService)
    {
        $this->ensureNotDeleted($semester);

        DB::transaction(function () use ($semester, $academicYearService) {
            $academicYear = AcademicYear::where('is_deleted', false)->findOrFail($semester->academic_year_id);
            if (! $academicYear->is_active) {
                $academicYearService->activate($academicYear);
            }

            Semester::where('is_deleted', false)->update(['is_active' => false]);
            $semester->update(['is_active' => true]);
        });

        return response()->json([
            'data'    => $semester->fresh('academicYear:id,name,start_year,is_active'),
            'message' => 'Semester dan tahun ajaran aktif diperbarui.',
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

    private function notifyAssignedTeacher(array $validated, Request $request): void
    {
        $teacher = Teacher::find($validated['teacher_id']);
        if (! $teacher) {
            return;
        }

        $subjectName = Subject::find($validated['subject_id'])?->name ?? 'Mata Pelajaran';
        $classNames = ClassRoom::whereIn('id', $validated['class_room_ids'])->orderBy('name')->pluck('name')->all();

        app(NotificationService::class)->notifyTeacherAssignment($teacher, $subjectName, $classNames, $request->user());
    }

    private function validatedAssignments(Request $request, array $ignoreIds = []): array
    {
        $isBatch = $request->has('class_room_ids');

        $data = $request->validate([
            'teacher_id' => ['required', 'exists:teachers,id'],
            'subject_id' => ['required', 'exists:subjects,id'],
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'grade_level' => ['required', 'integer', 'in:7,8,9'],
            'class_room_id' => ['required_without:class_room_ids', 'nullable', 'integer', 'exists:class_rooms,id'],
            'class_room_ids' => ['required_without:class_room_id', 'array', 'min:1'],
            'class_room_ids.*' => ['required', 'integer', 'distinct', 'exists:class_rooms,id'],
        ]);

        $classRoomIds = $isBatch
            ? array_values(array_unique(array_map('intval', $data['class_room_ids'])))
            : [(int) $data['class_room_id']];

        $classes = ClassRoom::where('is_deleted', false)
            ->whereIn('id', $classRoomIds)
            ->get()
            ->keyBy('id');

        foreach ($classRoomIds as $classRoomId) {
            $class = $classes->get($classRoomId);
            abort_unless($class !== null, 422, 'Rombel tidak ditemukan atau sudah dihapus.');
            abort_unless(
                $class->grade_level === (int) $data['grade_level']
                    && $class->academic_year_id === (int) $data['academic_year_id'],
                422,
                "Rombel {$class->name} harus sesuai tingkat dan tahun ajaran penugasan."
            );
        }

        $duplicateClassIds = TeachingAssignment::where('teacher_id', $data['teacher_id'])
            ->where('subject_id', $data['subject_id'])
            ->where('academic_year_id', $data['academic_year_id'])
            ->whereIn('class_room_id', $classRoomIds)
            ->where('is_deleted', false)
            ->when($ignoreIds !== [], fn ($q) => $q->whereNotIn('id', $ignoreIds))
            ->pluck('class_room_id');

        if ($duplicateClassIds->isNotEmpty()) {
            $names = $duplicateClassIds
                ->map(fn ($id) => $classes->get($id)?->name ?? "#{$id}")
                ->implode(', ');
            abort(422, "Penugasan mengajar untuk rombel {$names} dengan kombinasi guru, mapel, dan tahun ajaran tersebut sudah ada.");
        }

        return [
            'teacher_id' => (int) $data['teacher_id'],
            'subject_id' => (int) $data['subject_id'],
            'academic_year_id' => (int) $data['academic_year_id'],
            'grade_level' => (int) $data['grade_level'],
            'class_room_ids' => $classRoomIds,
        ];
    }

    private function upsertAssignmentWithCourse(array $data, int $classRoomId, Subject $subject): TeachingAssignment
    {
        $existing = TeachingAssignment::where('teacher_id', $data['teacher_id'])
            ->where('subject_id', $data['subject_id'])
            ->where('academic_year_id', $data['academic_year_id'])
            ->where('class_room_id', $classRoomId)
            ->first();

        if ($existing) {
            $existing->update([
                'grade_level' => $data['grade_level'],
                'is_deleted' => false,
            ]);
            $assignment = $existing;
        } else {
            $assignment = TeachingAssignment::create([
                'teacher_id' => $data['teacher_id'],
                'subject_id' => $data['subject_id'],
                'academic_year_id' => $data['academic_year_id'],
                'class_room_id' => $classRoomId,
                'grade_level' => $data['grade_level'],
            ]);
        }

        $course = Course::firstOrCreate(
            ['teaching_assignment_id' => $assignment->id],
            [
                'teacher_id' => $assignment->teacher_id,
                'academic_year_id' => $assignment->academic_year_id,
                'class_room_id' => $assignment->class_room_id,
                'name' => $subject->name,
                'target_grade' => $assignment->grade_level,
                'is_active' => true,
                'is_deleted' => false,
            ]
        );

        $course->update([
            'teacher_id' => $assignment->teacher_id,
            'academic_year_id' => $assignment->academic_year_id,
            'class_room_id' => $assignment->class_room_id,
            'name' => $subject->name,
            'target_grade' => $assignment->grade_level,
            'is_active' => true,
            'is_deleted' => false,
        ]);

        return $assignment;
    }

    private function fetchAssignmentGroup(int $teacherId, int $subjectId, int $academicYearId, int $gradeLevel)
    {
        return TeachingAssignment::where('is_deleted', false)
            ->where('teacher_id', $teacherId)
            ->where('subject_id', $subjectId)
            ->where('academic_year_id', $academicYearId)
            ->where('grade_level', $gradeLevel)
            ->with('teacher.user', 'subject', 'academicYear', 'classRoom', 'courses')
            ->get();
    }

    private function formatGroupedAssignment(\Illuminate\Support\Collection $group): array
    {
        $sorted = $group->sortBy(fn (TeachingAssignment $item) => $item->classRoom?->name ?? '')->values();
        /** @var TeachingAssignment $primary */
        $primary = $sorted->first();
        $classRooms = $sorted->map(fn (TeachingAssignment $item) => $item->classRoom)->filter()->values();

        return [
            'id' => $primary->id,
            'ids' => $sorted->pluck('id')->values()->all(),
            'teacher_id' => $primary->teacher_id,
            'subject_id' => $primary->subject_id,
            'academic_year_id' => $primary->academic_year_id,
            'grade_level' => $primary->grade_level,
            'class_room_id' => $primary->class_room_id,
            'class_room_ids' => $sorted->pluck('class_room_id')->values()->all(),
            'class_room_names' => $classRooms->pluck('name')->implode(', '),
            'is_deleted' => false,
            'created_at' => $primary->created_at,
            'updated_at' => $sorted->max('updated_at'),
            'teacher' => $primary->teacher,
            'subject' => $primary->subject,
            'academic_year' => $primary->academicYear,
            'class_room' => $primary->classRoom,
            'class_rooms' => $classRooms->all(),
        ];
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
