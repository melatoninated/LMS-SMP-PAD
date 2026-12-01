<?php

namespace App\Imports;

use App\Models\Teacher;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Concerns\WithCustomCsvSettings;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

/**
 * Teacher import (CSV / XLSX). Header row (case-insensitive, aliases allowed):
 *   nama | name            required
 *   nip  | employee_no     required, unique (also the login username)
 *   email                  required, unique
 *   telepon | phone | no_hp | no_telepon   optional
 *
 * All-or-nothing: any invalid row means nothing is written (same as students).
 * Default password = NIP when it has >= 8 characters, otherwise "GuruDev!2026"
 * (same rule as the teacher password reset); must be changed on first login.
 */
class TeachersImport implements ToArray, WithCustomCsvSettings, WithHeadingRow
{
    public function __construct(private string $delimiter = ',') {}

    public function getCsvSettings(): array
    {
        return ['delimiter' => $this->delimiter, 'input_encoding' => 'UTF-8'];
    }

    /** Picks ';' when the header line has more semicolons than commas (Excel ID locale). */
    public static function detectDelimiter(string $path): string
    {
        $line = '';
        $handle = @fopen($path, 'r');
        if (is_resource($handle)) {
            $line = (string) fgets($handle);
            fclose($handle);
        }

        return substr_count($line, ';') > substr_count($line, ',') ? ';' : ',';
    }

    public int $imported = 0;

    public array $failures = [];

    private const ALIASES = [
        'name' => ['nama', 'name', 'nama_guru', 'nama_lengkap'],
        'employee_no' => ['nip', 'employee_no', 'nip_guru', 'nomor_induk'],
        'email' => ['email', 'alamat_email', 'e_mail'],
        'phone' => ['telepon', 'phone', 'no_hp', 'no_telepon', 'nomor_hp', 'hp', 'whatsapp'],
    ];

    public function array(array $rows): void
    {
        $validRows = [];
        $seenNip = [];
        $seenEmail = [];

        foreach ($rows as $index => $raw) {
            $row = $this->normalize($raw);
            if ($row['name'] === null && $row['employee_no'] === null && $row['email'] === null) {
                continue; // blank line
            }

            $errors = [];
            if ($row['name'] === null) {
                $errors[] = 'nama wajib';
            }
            if ($row['employee_no'] === null) {
                $errors[] = 'NIP wajib';
            } elseif (mb_strlen($row['employee_no']) > 100) {
                $errors[] = 'NIP maksimal 100 karakter';
            } else {
                if (Teacher::where('employee_no', $row['employee_no'])->exists()
                    || User::where('username', $row['employee_no'])->exists()) {
                    $errors[] = 'NIP sudah terdaftar';
                }
                if (isset($seenNip[$row['employee_no']])) {
                    $errors[] = 'NIP duplikat di file';
                }
                $seenNip[$row['employee_no']] = true;
            }
            if ($row['email'] === null) {
                $errors[] = 'email wajib';
            } elseif (! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'format email tidak valid';
            } else {
                $emailKey = strtolower($row['email']);
                if (User::whereRaw('lower(email) = ?', [$emailKey])->exists()) {
                    $errors[] = 'email sudah terdaftar';
                }
                if (isset($seenEmail[$emailKey])) {
                    $errors[] = 'email duplikat di file';
                }
                $seenEmail[$emailKey] = true;
            }
            if ($row['phone'] !== null && mb_strlen($row['phone']) > 50) {
                $errors[] = 'telepon maksimal 50 karakter';
            }

            if ($errors) {
                $this->failures[] = ['row' => $index + 2, 'errors' => $errors];

                continue;
            }

            $validRows[] = $row;
        }

        if ($this->failures) {
            return;
        }

        DB::transaction(function () use ($validRows) {
            foreach ($validRows as $row) {
                $user = User::create([
                    'name' => $row['name'],
                    'username' => $row['employee_no'],
                    'email' => $row['email'],
                    'password' => mb_strlen($row['employee_no']) >= 8 ? $row['employee_no'] : 'GuruDev!2026',
                    'role' => 'teacher',
                    'must_change_password' => true,
                ]);
                Teacher::create([
                    'user_id' => $user->id,
                    'employee_no' => $row['employee_no'],
                    'phone' => $row['phone'],
                ]);
                $this->imported++;
            }
        });
    }

    private function normalize(array $raw): array
    {
        $out = [];
        foreach (self::ALIASES as $field => $keys) {
            $value = null;
            foreach ($keys as $key) {
                if (array_key_exists($key, $raw) && filled($raw[$key])) {
                    $value = trim((string) $raw[$key]);
                    break;
                }
            }
            $out[$field] = $value === '' ? null : $value;
        }

        return $out;
    }
}
