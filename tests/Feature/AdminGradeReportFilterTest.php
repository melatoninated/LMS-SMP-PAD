<?php

namespace Tests\Feature;

use App\Models\AcademicYear;
use App\Models\Assessment;
use App\Models\ClassRoom;
use App\Models\Course;
use App\Models\Section;
use App\Models\Semester;
use App\Models\Student;
use App\Models\Subject;
use App\Models\Submission;
use App\Models\Teacher;
use App\Models\TeachingAssignment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminGradeReportFilterTest extends TestCase
{
    use RefreshDatabase;

    private function seedReportFixtures(): array
    {
        $admin = User::create([
            'name' => 'Admin Test',
            'username' => 'admin_filter_test',
            'email' => 'admin_filter@test.local',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'must_change_password' => false,
            'is_active' => true,
        ]);

        $year = AcademicYear::create([
            'name' => '2026/2027',
            'start_year' => 2026,
            'is_active' => true,
        ]);

        $ganjil = Semester::create([
            'academic_year_id' => $year->id,
            'semester_number' => 1,
            'name' => 'Semester Ganjil',
            'start_date' => '2026-07-01',
            'end_date' => '2026-12-31',
            'is_active' => true,
        ]);

        $genap = Semester::create([
            'academic_year_id' => $year->id,
            'semester_number' => 2,
            'name' => 'Semester Genap',
            'start_date' => '2027-01-01',
            'end_date' => '2027-06-30',
            'is_active' => false,
        ]);

        $class7A = ClassRoom::create([
            'name' => '7A',
            'grade_level' => 7,
            'academic_year_id' => $year->id,
        ]);

        $class8A = ClassRoom::create([
            'name' => '8A',
            'grade_level' => 8,
            'academic_year_id' => $year->id,
        ]);

        $teacherUser = User::create([
            'name' => 'Guru Matematika',
            'username' => '198801012020012099',
            'email' => 'guru_filter@test.local',
            'password' => Hash::make('password123'),
            'role' => 'teacher',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $teacher = Teacher::create([
            'user_id' => $teacherUser->id,
            'employee_no' => '198801012020012099',
        ]);

        $math = Subject::create(['code' => 'MTK', 'name' => 'Matematika']);
        $ipa = Subject::create(['code' => 'IPA', 'name' => 'IPA']);

        $ta7 = TeachingAssignment::create([
            'teacher_id' => $teacher->id,
            'subject_id' => $math->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $class7A->id,
            'grade_level' => 7,
        ]);

        $ta8 = TeachingAssignment::create([
            'teacher_id' => $teacher->id,
            'subject_id' => $ipa->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $class8A->id,
            'grade_level' => 8,
        ]);

        $course7 = Course::create([
            'teacher_id' => $teacher->id,
            'teaching_assignment_id' => $ta7->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $class7A->id,
            'name' => 'Matematika',
            'target_grade' => 7,
            'is_active' => true,
        ]);

        $course8 = Course::create([
            'teacher_id' => $teacher->id,
            'teaching_assignment_id' => $ta8->id,
            'academic_year_id' => $year->id,
            'class_room_id' => $class8A->id,
            'name' => 'IPA',
            'target_grade' => 8,
            'is_active' => true,
        ]);

        $sec7Ganjil = new Section(['course_id' => $course7->id, 'title' => 'Bab 1 Ganjil', 'position' => 1]);
        $sec7Ganjil->semester_id = $ganjil->id;
        $sec7Ganjil->save();

        $sec7Genap = new Section(['course_id' => $course7->id, 'title' => 'Bab 2 Genap', 'position' => 2]);
        $sec7Genap->semester_id = $genap->id;
        $sec7Genap->save();

        $sec8Ganjil = new Section(['course_id' => $course8->id, 'title' => 'Bab 1 IPA', 'position' => 1]);
        $sec8Ganjil->semester_id = $ganjil->id;
        $sec8Ganjil->save();

        $ass7Ganjil = Assessment::create([
            'section_id' => $sec7Ganjil->id,
            'title' => 'UH 1 MTK 7A',
            'target_grade' => 7,
            'is_published' => true,
            'passing_score' => 75,
        ]);

        $ass7Genap = Assessment::create([
            'section_id' => $sec7Genap->id,
            'title' => 'UH 2 MTK 7A Genap',
            'target_grade' => 7,
            'is_published' => true,
            'passing_score' => 75,
        ]);

        $ass8Ganjil = Assessment::create([
            'section_id' => $sec8Ganjil->id,
            'title' => 'UH 1 IPA 8A',
            'target_grade' => 8,
            'is_published' => true,
            'passing_score' => 75,
        ]);

        $student7User = User::create([
            'name' => 'Siswa Tujuh',
            'username' => '2000000001',
            'password' => Hash::make('password123'),
            'role' => 'student',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $student7 = Student::create([
            'user_id' => $student7User->id,
            'nisn' => '2000000001',
            'birth_date' => '2013-05-01',
            'cohort_year' => 2026,
            'class_room_id' => $class7A->id,
        ]);

        $student8User = User::create([
            'name' => 'Siswa Delapan',
            'username' => '2000000002',
            'password' => Hash::make('password123'),
            'role' => 'student',
            'must_change_password' => false,
            'is_active' => true,
        ]);
        $student8 = Student::create([
            'user_id' => $student8User->id,
            'nisn' => '2000000002',
            'birth_date' => '2012-05-01',
            'cohort_year' => 2025,
            'class_room_id' => $class8A->id,
        ]);

        $sub7Ganjil = Submission::create([
            'assessment_id' => $ass7Ganjil->id,
            'student_id' => $student7->id,
            'attempt_no' => 1,
            'submitted_at' => now(),
            'score' => 88,
            'status' => 'graded',
        ]);

        $sub7Genap = Submission::create([
            'assessment_id' => $ass7Genap->id,
            'student_id' => $student7->id,
            'attempt_no' => 1,
            'submitted_at' => now(),
            'score' => 92,
            'status' => 'graded',
        ]);

        $sub8Ganjil = Submission::create([
            'assessment_id' => $ass8Ganjil->id,
            'student_id' => $student8->id,
            'attempt_no' => 1,
            'submitted_at' => now(),
            'score' => 70,
            'status' => 'graded',
        ]);

        return compact(
            'admin', 'year', 'ganjil', 'genap', 'class7A', 'class8A', 'math', 'ipa',
            'course7', 'course8', 'sub7Ganjil', 'sub7Genap', 'sub8Ganjil'
        );
    }

    public function test_admin_grade_report_filters_by_grade_level(): void
    {
        $fx = $this->seedReportFixtures();
        Sanctum::actingAs($fx['admin']);

        $response = $this->getJson('/api/admin/grades/report?grade_level=7');
        $response->assertOk();

        $submissions = $response->json('data.submissions');
        $summaries = $response->json('data.course_summaries');

        $this->assertCount(2, $submissions);
        $this->assertEqualsCanonicalizing(
            [$fx['sub7Ganjil']->id, $fx['sub7Genap']->id],
            array_column($submissions, 'submission_id')
        );
        $this->assertCount(1, $summaries);
        $this->assertSame($fx['course7']->id, $summaries[0]['course_id']);
    }

    public function test_admin_grade_report_filters_by_explicit_semester_id_overriding_selected_semester(): void
    {
        $fx = $this->seedReportFixtures();
        Sanctum::actingAs($fx['admin']);

        // Topbar sends selected_semester_id=ganjil, page filter asks for semester_id=genap
        $response = $this->getJson(sprintf(
            '/api/admin/grades/report?selected_semester_id=%d&semester_id=%d',
            $fx['ganjil']->id,
            $fx['genap']->id
        ));
        $response->assertOk();

        $submissions = $response->json('data.submissions');
        $this->assertCount(1, $submissions);
        $this->assertSame($fx['sub7Genap']->id, $submissions[0]['submission_id']);
        $this->assertSame($fx['genap']->id, $submissions[0]['semester_id']);
        $this->assertSame('Semester Genap', $submissions[0]['semester_name']);
    }

    public function test_admin_grade_report_combines_all_ui_filters(): void
    {
        $fx = $this->seedReportFixtures();
        Sanctum::actingAs($fx['admin']);

        $response = $this->getJson(sprintf(
            '/api/admin/grades/report?academic_year_id=%d&semester_id=%d&grade_level=7&class_room_id=%d&subject_id=%d',
            $fx['year']->id,
            $fx['ganjil']->id,
            $fx['class7A']->id,
            $fx['math']->id
        ));
        $response->assertOk();

        $submissions = $response->json('data.submissions');
        $this->assertCount(1, $submissions);
        $this->assertSame($fx['sub7Ganjil']->id, $submissions[0]['submission_id']);
        $this->assertSame($fx['ganjil']->id, $submissions[0]['semester_id']);
    }

    public function test_admin_grade_report_rejects_invalid_grade_level(): void
    {
        $fx = $this->seedReportFixtures();
        Sanctum::actingAs($fx['admin']);

        $this->getJson('/api/admin/grades/report?grade_level=10')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['grade_level']);
    }

    public function test_admin_grade_export_accepts_grade_level_and_semester_id(): void
    {
        $fx = $this->seedReportFixtures();
        Sanctum::actingAs($fx['admin']);

        $response = $this->get(sprintf(
            '/api/admin/grades/export?grade_level=7&semester_id=%d',
            $fx['ganjil']->id
        ));

        $response->assertOk();
    }
}
