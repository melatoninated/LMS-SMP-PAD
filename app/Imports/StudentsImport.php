<?php

namespace App\Imports;

use App\Models\ClassRoom;
use App\Models\ParentProfile;
use App\Models\Student;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class StudentsImport implements ToArray, WithHeadingRow
{
    public int $imported = 0;

    public array $failures = [];

    /** @var array<int, int> rows assigned to each class within this file */
    private array $pendingPerClass = [];

    public function array(array $rows): void
    {
        $validatedRows = [];
        $seenNisn = [];
        foreach ($rows as $index => $row) {
            $errors = [];
            if (blank($row['nama'] ?? null)) {
                $errors[] = 'nama wajib';
            }
            if (blank($row['nisn'] ?? null)) {
                $errors[] = 'NISN wajib';
            }
            if (filled($row['nisn'] ?? null) && ! preg_match('/^\d{10}$/', (string) $row['nisn'])) {
                $errors[] = 'NISN harus 10 digit';
            }
            if (blank($row['tanggal_lahir'] ?? null)) {
                $errors[] = 'tanggal_lahir wajib';
            }
            if (blank($row['angkatan'] ?? null)) {
                $errors[] = 'angkatan wajib';
            }
            if (Student::where('nisn', $row['nisn'] ?? null)->exists()) {
                $errors[] = 'NISN sudah ada';
            }
            if (isset($seenNisn[$row['nisn'] ?? ''])) {
                $errors[] = 'NISN duplikat di file';
            }
            $seenNisn[$row['nisn'] ?? ''] = true;

            $gender = null;
            if (filled($row['jenis_kelamin'] ?? null)) {
                $gender = match (strtolower(trim((string) $row['jenis_kelamin']))) {
                    'l', 'laki-laki', 'laki laki' => 'L',
                    'p', 'perempuan' => 'P',
                    default => false,
                };
                if ($gender === false) {
                    $errors[] = 'jenis_kelamin harus L atau P';
                }
            }

            $class = filled($row['kelas'] ?? null) ? ClassRoom::where('name', $row['kelas'])->first() : null;
            if (filled($row['kelas'] ?? null) && ! $class) {
                $errors[] = 'kelas tidak ditemukan';
            }

            if ($class !== null) {
                $this->pendingPerClass[$class->id] = ($this->pendingPerClass[$class->id] ?? 0) + 1;
                if (! $class->hasRoomFor($this->pendingPerClass[$class->id])) {
                    $errors[] = "kelas {$class->name} penuh (kapasitas {$class->capacity})";
                }
            }

            if ($errors) {
                $this->failures[] = ['row' => $index + 2, 'errors' => $errors];

                continue;
            }

            $validatedRows[] = $row + ['_class_id' => $class?->id, '_gender' => $gender];
        }

        // Any invalid row means no account is written, as required by FR-IMP-01.
        if ($this->failures) {
            return;
        }

        DB::transaction(function () use ($validatedRows) {
            foreach ($validatedRows as $row) {
                $birthDate = Carbon::parse($row['tanggal_lahir']);
                $user = User::create(['name' => $row['nama'], 'username' => $row['nisn'], 'password' => $birthDate->format('dmY'), 'role' => 'student', 'must_change_password' => true]);
                $student = Student::create(['user_id' => $user->id, 'nisn' => $row['nisn'], 'birth_date' => $birthDate, 'cohort_year' => $row['angkatan'], 'class_room_id' => $row['_class_id'], 'gender' => $row['_gender']]);
                $parentUser = User::create(['name' => 'Orang Tua '.$row['nama'], 'username' => $row['nisn'], 'password' => $birthDate->format('dmY'), 'role' => 'parent', 'must_change_password' => true]);
                $parent = ParentProfile::create(['user_id' => $parentUser->id, 'student_id' => $student->id]);
                $parent->students()->attach($student);
                $this->imported++;
            }
        });
    }
}
