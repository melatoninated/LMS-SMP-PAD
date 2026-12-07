<?php

namespace Tests\Feature;

use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class AdminStudentImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::create([
            'name' => 'Admin Import',
            'username' => 'admin_import_test',
            'email' => 'admin_import@test.local',
            'password' => Hash::make('password123'),
            'role' => 'admin',
            'must_change_password' => false,
            'is_active' => true,
        ]));
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('siswa.csv', $content);
    }

    public function test_imports_comma_csv_with_indonesian_date_and_trailing_blank_line(): void
    {
        $csv = "\u{FEFF}nama,nisn,tanggal_lahir,angkatan,jenis_kelamin\n"
            ."Budi Santoso,0012345678,14/05/2010,2026,L\n"
            ."Siti Aminah,0012345679,2010-01-02,2026,P\n"
            ."\n";

        $this->postJson('/api/admin/students/import', ['file' => $this->csv($csv)])
            ->assertCreated()
            ->assertJson(['imported' => 2]);

        $budi = Student::where('nisn', '0012345678')->firstOrFail();
        $this->assertSame('2010-05-14', $budi->birth_date->format('Y-m-d'));
        $this->assertSame('L', $budi->gender);
        $this->assertTrue(Hash::check('14052010', $budi->user->password));
        $this->assertSame('2010-01-02', Student::where('nisn', '0012345679')->first()->birth_date->format('Y-m-d'));
    }

    public function test_imports_semicolon_csv(): void
    {
        $csv = "nama;nisn;tanggal_lahir;angkatan\nAndi;0098765432;1-2-2011;2026\n";

        $this->postJson('/api/admin/students/import', ['file' => $this->csv($csv)])
            ->assertCreated()
            ->assertJson(['imported' => 1]);

        $this->assertSame('2011-02-01', Student::where('nisn', '0098765432')->first()->birth_date->format('Y-m-d'));
    }

    public function test_rejects_xlsx_because_import_is_csv_only(): void
    {
        $export = new class implements FromArray
        {
            public function array(): array
            {
                return [
                    ['nama', 'nisn', 'tanggal_lahir', 'angkatan'],
                    ['Rina', '1234567890', '2010-03-04', '2026'],
                ];
            }
        };
        $file = UploadedFile::fake()->createWithContent('siswa.xlsx', Excel::raw($export, ExcelFormat::XLSX));

        $this->postJson('/api/admin/students/import', ['file' => $file])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        $this->assertSame(0, Student::count());
    }

    public function test_teacher_import_also_rejects_xlsx(): void
    {
        $export = new class implements FromArray
        {
            public function array(): array
            {
                return [['nama', 'nip', 'email'], ['Guru', '198001012005011001', 'guru@test.local']];
            }
        };
        $file = UploadedFile::fake()->createWithContent('guru.xlsx', Excel::raw($export, ExcelFormat::XLSX));

        $this->postJson('/api/admin/teachers/import', ['file' => $file])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_invalid_date_rejects_whole_file_without_saving(): void
    {
        $csv = "nama,nisn,tanggal_lahir,angkatan\n"
            ."Valid,0011111111,2010-05-14,2026\n"
            ."Salah,0022222222,31/02/2010,2026\n";

        $this->postJson('/api/admin/students/import', ['file' => $this->csv($csv)])
            ->assertStatus(422)
            ->assertJsonPath('failures.0.row', 3)
            ->assertJsonPath('failures.0.errors.0', 'tanggal_lahir tidak valid (gunakan YYYY-MM-DD atau DD/MM/YYYY)');

        $this->assertSame(0, Student::count());
    }

    public function test_rejects_unsupported_file_type(): void
    {
        $file = UploadedFile::fake()->create('siswa.pdf', 10, 'application/pdf');

        $this->postJson('/api/admin/students/import', ['file' => $file])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }
}
