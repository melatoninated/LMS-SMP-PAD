<?php

namespace App\Http\Controllers;

use App\Exports\StudentImportTemplateExport;
use App\Imports\StudentsImport;
use App\Imports\TeachersImport;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\ParentProfile;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\User;
use App\Services\AcademicYearService;
use App\Services\AuditLogger;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Maatwebsite\Excel\Facades\Excel;

class AdminController extends Controller
{
    public function dashboard()
    {
        return view('admin.dashboard', [
            'students' => Student::count(),
            'teachers' => Teacher::count(),
            'parents' => ParentProfile::count(),
            'courses' => Course::count(),
            'activeYear' => AcademicYear::where('is_active', true)->first(),
            'classes' => ClassRoom::withCount('students')->get(),
            'logs' => AuditLog::latest('id')->limit(8)->get(),
        ]);
    }

    public function index()
    {
        return view('admin.teachers', ['teachers' => Teacher::with('user')->get()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required'], 'email' => ['required', 'email', 'unique:users,email'], 'employee_no' => ['required', 'unique:teachers,employee_no', 'unique:users,username']]);
        $user = User::create(['name' => $data['name'], 'username' => $data['employee_no'], 'email' => $data['email'], 'password' => Hash::make('GuruDev!2026'), 'role' => 'teacher']);
        Teacher::create(['user_id' => $user->id, 'employee_no' => $data['employee_no']]);

        return back()->with('status', 'Guru berhasil ditambahkan.');
    }

    public function students()
    {
        return view('admin.students', ['students' => Student::with(['user', 'classRoom'])->get(), 'classes' => ClassRoom::orderBy('name')->get()]);
    }

    public function storeStudent(Request $request)
    {
        $data = $request->validate([
            'name' => ['required'], 'nisn' => ['required', 'digits:10', 'unique:students,nisn', 'unique:users,username'],
            'birth_date' => ['required', 'date'], 'cohort_year' => ['required', 'integer'],
            'class_room_id' => ['nullable', 'exists:class_rooms,id'],
        ]);

        DB::transaction(function () use ($data) {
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
        });

        return back()->with('status', 'Siswa dan akun orang tua berhasil ditambahkan.');
    }

    public function resetStudentPassword(Student $student)
    {
        $student->user->update(['password' => $student->birth_date->format('dmY'), 'must_change_password' => true]);
        app(AuditLogger::class)->log('student_password_reset', ['module' => 'user_management', 'description' => 'Mereset sandi siswa '.$student->user->name, 'entity' => $student]);

        return back()->with('status', 'Password siswa direset ke tanggal lahir.');
    }

    public function parents()
    {
        return view('admin.parents', ['parents' => ParentProfile::with('user', 'students.user')->get(), 'students' => Student::with('user')->get()]);
    }

    public function storeParent(Request $request)
    {
        $data = $request->validate(['name' => ['required'], 'username' => ['required', 'unique:users,username'], 'phone' => ['nullable'], 'student_id' => ['nullable', 'exists:students,id']]);
        $user = User::create(['name' => $data['name'], 'username' => $data['username'], 'password' => Hash::make('OrtuDev!2026'), 'role' => 'parent']);
        $parent = ParentProfile::create(['user_id' => $user->id, 'phone' => $data['phone'] ?? null]);
        if (! empty($data['student_id'])) {
            $parent->students()->attach($data['student_id']);
        }

        return back()->with('status', 'Orang tua berhasil ditambahkan.');
    }

    public function classes()
    {
        return view('admin.classes', ['classes' => ClassRoom::orderBy('grade_level')->orderBy('name')->get()]);
    }

    public function storeClass(Request $request)
    {
        ClassRoom::create($request->validate(['name' => ['required', 'unique:class_rooms,name'], 'grade_level' => ['required', 'integer', 'in:7,8,9']]));

        return back()->with('status', 'Kelas berhasil ditambahkan.');
    }

    public function academicYears()
    {
        return view('admin.years', ['years' => AcademicYear::orderBy('start_year')->get()]);
    }

    public function storeAcademicYear(Request $request)
    {
        AcademicYear::create($request->validate(['name' => ['required', 'unique:academic_years,name'], 'start_year' => ['required', 'integer', 'unique:academic_years,start_year']]));

        return back()->with('status', 'Tahun ajaran berhasil ditambahkan.');
    }

    public function activateAcademicYear(AcademicYear $academicYear, AcademicYearService $service)
    {
        $service->activate($academicYear);

        return back()->with('status', 'Tahun ajaran aktif diperbarui.');
    }

    public function studentImportForm()
    {
        return view('admin.import-students');
    }

    public function studentImportTemplate()
    {
        return Excel::download(new StudentImportTemplateExport, 'template_import_siswa.csv', \Maatwebsite\Excel\Excel::CSV);
    }

    public function importStudents(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'extensions:csv', 'mimes:csv,txt', 'max:10240']]);
        $file = $request->file('file');
        $import = new StudentsImport(TeachersImport::detectDelimiter($file->getRealPath()));
        Excel::import($import, $file, null, \Maatwebsite\Excel\Excel::CSV);

        return back()->with('status', "Import selesai. Berhasil: {$import->imported}. Gagal: ".count($import->failures))->with('import_failures', $import->failures);
    }
}
