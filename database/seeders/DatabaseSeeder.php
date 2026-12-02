<?php

namespace Database\Seeders;

use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\ParentProfile;
use App\Models\ProfilingQuestion;
use App\Models\Question;
use App\Models\Student;
use App\Models\StudentClassHistory;
use App\Models\Subject;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // =========================
        // ADMIN
        // =========================
        User::firstOrCreate(
            ['username' => 'admin@example.com'],
            [
                'name' => 'Administrator',
                'email' => 'admin@example.com',
                'password' => Hash::make('AdminDev!2026'),
                'role' => 'admin',
            ]
        );

        // =========================
        // TAHUN AJARAN
        // =========================
        $academicYear = AcademicYear::firstOrCreate(
            ['name' => '2026/2027'],
            [
                'start_year' => 2026,
                'is_active' => true,
            ]
        );

        AcademicYear::firstOrCreate(
            ['name' => '2027/2028'],
            [
                'start_year' => 2027,
                'is_active' => false,
            ]
        );

        AcademicYear::firstOrCreate(
            ['name' => '2028/2029'],
            [
                'start_year' => 2028,
                'is_active' => false,
            ]
        );

        // =========================
        // KELAS
        // =========================
        foreach ([7, 8, 9] as $level) {
            foreach (['A', 'B', 'C'] as $suffix) {
                ClassRoom::firstOrCreate(
                    [
                        'academic_year_id' => $academicYear->id,
                        'name' => $level.$suffix,
                    ],
                    [
                        'grade_level' => $level,
                        'is_active' => true,
                    ]
                );
            }
        }

        // =========================
        // GURU
        // =========================
        $teacherUsers = collect([
            ['G001', 'guru1@example.com', 'Bu Ratna'],
            ['G002', 'guru2@example.com', 'Pak Dimas'],
        ])->map(
            // Match on email: admins may change a teacher's username (e.g. to
            // their NIP), which would make a username lookup miss the existing
            // row and then collide on the unique email.
            fn ($row) => User::firstOrCreate(
                ['email' => $row[1]],
                [
                    'username' => $row[0],
                    'name' => $row[2],
                    'password' => Hash::make('GuruDev!2026'),
                    'role' => 'teacher',
                ]
            )
        );

        $teachers = $teacherUsers->map(
            fn ($user, $i) => Teacher::firstOrCreate(
                ['user_id' => $user->id],
                [
                    'employee_no' => [
                        'G001',
                        'G002',
                    ][$i],
                ]
            )
        );

        // =========================
        // DATA SISWA
        // =========================
        $students = [
            ['0012345671', 'Budi Santoso', '2012-05-17', 2026, '7A'],
            ['0012345672', 'Siti Aminah', '2012-07-09', 2026, '7B'],
            ['0012345673', 'Andi Pratama', '2011-03-12', 2025, '8A'],
            ['0012345674', 'Dewi Lestari', '2011-10-21', 2025, '8B'],
            ['0012345675', 'Raka Wijaya', '2010-01-30', 2024, '9A'],
        ];

        foreach ($students as [$nisn, $name, $birth, $cohort, $className]) {

            $user = User::firstOrCreate(
                ['username' => $nisn, 'role' => 'student'],
                [
                    'name' => $name,
                    'password' => Hash::make(Carbon::parse($birth)->format('dmY')),
                    'role' => 'student',
                    'must_change_password' => true,
                ]
            );

            // Cari kelas berdasarkan tahun ajaran aktif
            $classRoom = ClassRoom::where('name', $className)
                ->where('academic_year_id', $academicYear->id)
                ->firstOrFail();

            // Buat data siswa
            $student = Student::firstOrCreate(
                ['nisn' => $nisn],
                [
                    'user_id' => $user->id,
                    'birth_date' => $birth,
                    'cohort_year' => $cohort,
                    'class_room_id' => $classRoom->id,
                ]
            );

            // Simpan riwayat kelas siswa
            StudentClassHistory::firstOrCreate(
                [
                    'student_id' => $student->id,
                    'academic_year_id' => $academicYear->id,
                ],
                [
                    'class_room_id' => $classRoom->id,
                ]
            );

            // =========================
            // ORANG TUA
            // =========================
            $parentUser = User::firstOrCreate(
                ['username' => $nisn, 'role' => 'parent'],
                [
                    'name' => 'Orang Tua '.$name,
                    'password' => Hash::make(Carbon::parse($birth)->format('dmY')),
                    'must_change_password' => true,
                    'role' => 'parent',
                ]
            );

            $parent = ParentProfile::firstOrCreate(
                ['user_id' => $parentUser->id],
                [
                    'student_id' => $student->id,
                    'phone' => '0800000000',
                ]
            );

            $parent->students()->syncWithoutDetaching($student);
        }

        // =========================
        // COURSE
        // =========================
        $math = Course::firstOrCreate(
            ['name' => 'Matematika'],
            [
                'teacher_id' => $teachers[0]->id,
                'target_grade' => 7,
                'description' => 'Course demo Matematika',
            ]
        );

        $indonesian = Course::firstOrCreate(
            ['name' => 'Bahasa Indonesia'],
            [
                'teacher_id' => $teachers[1]->id,
                'target_grade' => 8,
                'description' => 'Course demo Bahasa Indonesia',
            ]
        );

        $science = Course::firstOrCreate(
            ['name' => 'IPA'],
            [
                'teacher_id' => $teachers[0]->id,
                'target_grade' => 9,
                'description' => 'Course demo IPA',
            ]
        );

        // =========================
        // MASTER MAPEL & PENUGASAN MENGAJAR
        // =========================
        $subjects = collect([
            ['MTK', 'Matematika'],
            ['BIN', 'Bahasa Indonesia'],
            ['IPA', 'IPA'],
            ['IPS', 'IPS'],
            ['BIG', 'Bahasa Inggris'],
            ['PAI', 'Pendidikan Agama Islam'],
            ['PPKN', 'Pendidikan Pancasila'],
            ['PJOK', 'PJOK'],
            ['SBD', 'Seni Budaya'],
            ['INF', 'Informatika'],
        ])->mapWithKeys(function ($row) {
            [$code, $name] = $row;
            // Reuse a subject an admin already created with the same name or
            // code so re-seeding never violates the unique constraints.
            $subject = Subject::where('name', $name)->orWhere('code', $code)->first()
                ?? Subject::create(['code' => $code, 'name' => $name]);

            return [$name => $subject];
        });

        // Link the demo courses to the subject master through a teaching
        // assignment, copying its rombel and academic year so the teacher
        // portal matches admin "Penugasan Guru".
        foreach ([
            [$math, 'Matematika', '7A'],
            [$indonesian, 'Bahasa Indonesia', '8A'],
            [$science, 'IPA', '9A'],
        ] as [$course, $subjectName, $className]) {
            $classRoom = ClassRoom::where('academic_year_id', $academicYear->id)
                ->where('name', $className)
                ->firstOrFail();

            $assignment = TeachingAssignment::firstOrCreate(
                [
                    'teacher_id' => $course->teacher_id,
                    'subject_id' => $subjects[$subjectName]->id,
                    'academic_year_id' => $academicYear->id,
                    'class_room_id' => $classRoom->id,
                ],
                ['grade_level' => $classRoom->grade_level]
            );

            if ($course->teaching_assignment_id === null) {
                $course->update(['teaching_assignment_id' => $assignment->id]);
            }

            $course->update([
                'class_room_id' => $course->class_room_id ?? $assignment->class_room_id,
                'academic_year_id' => $course->academic_year_id ?? $assignment->academic_year_id,
            ]);
        }

        // =========================
        // SECTION & MATERIAL
        // =========================
        $section = $math->sections()->firstOrCreate(
            ['title' => 'Pertemuan 1'],
            ['position' => 1]
        );

        $section->materials()->firstOrCreate(
            ['title' => 'Persamaan Linear'],
            [
                'type' => 'text',
                'body' => 'Materi pengantar persamaan linear satu variabel.',
                'target_grade' => 7,
            ]
        );

        $section->materials()->firstOrCreate(
            ['title' => 'Video Contoh Soal'],
            [
                'type' => 'video',
                'file_path' => 'https://example.com/video-demo',
                'target_grade' => 7,
            ]
        );

        // =========================
        // ASSESSMENT
        // =========================
        $quiz = Assessment::firstOrCreate(
            ['title' => 'Kuis Persamaan Linear'],
            [
                'section_id' => $section->id,
                'target_grade' => 7,
                'description' => 'Kuis singkat otomatis dan manual.',
                'assessment_type' => 'practice',
                'is_published' => true,
                'duration_minutes' => 30,
                'end_at' => now()->addYear(),
                'passing_score' => 70,
            ]
        );

        Assessment::firstOrCreate(
            ['title' => 'UTS Matematika'],
            [
                'section_id' => $section->id,
                'target_grade' => 7,
                'description' => 'Ujian demo dengan timer server-side.',
                'assessment_type' => 'midterm',
                'is_exam' => true,
                'is_published' => true,
                'duration_minutes' => 30,
                'end_at' => now()->addYear(),
                'passing_score' => 75,
            ]
        );

        // =========================
        // QUESTIONS
        // =========================
        $mc = Question::firstOrCreate(
            [
                'assessment_id' => $quiz->id,
                'prompt' => 'Hasil dari 2x = 10 adalah ...',
            ],
            [
                'type' => 'multiple_choice',
                'points' => 50,
                'position' => 1,
            ]
        );

        $mc->options()->firstOrCreate(
            ['option_text' => 'x = 5'],
            ['is_correct' => true]
        );

        $mc->options()->firstOrCreate(
            ['option_text' => 'x = 8'],
            ['is_correct' => false]
        );

        Question::firstOrCreate(
            [
                'assessment_id' => $quiz->id,
                'prompt' => 'Persamaan linear memiliki variabel berpangkat satu.',
            ],
            [
                'type' => 'true_false',
                'correct_answer' => 'true',
                'points' => 25,
                'position' => 2,
            ]
        );

        Question::firstOrCreate(
            [
                'assessment_id' => $quiz->id,
                'prompt' => 'Jelaskan langkah menyelesaikan 3x + 2 = 11.',
            ],
            [
                'type' => 'essay',
                'points' => 25,
                'position' => 3,
            ]
        );

        // =========================
        // PROFILING
        // =========================
        ProfilingQuestion::firstOrCreate(
            ['code' => 'time_management'],
            [
                'prompt' => 'Saya mampu mengatur waktu belajar dengan baik.',
                'material_keyword' => 'Manajemen Waktu',
            ]
        );
    }
}
