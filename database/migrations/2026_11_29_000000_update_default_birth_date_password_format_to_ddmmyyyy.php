<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('students')
            ->join('users', 'users.id', '=', 'students.user_id')
            ->where('users.must_change_password', true)
            ->whereNotNull('students.birth_date')
            ->select('students.birth_date', 'users.id')
            ->orderBy('users.id')
            ->each(function (object $student): void {
                DB::table('users')->where('id', $student->id)->update([
                    'password' => Hash::make(Carbon::parse($student->birth_date)->format('dmY')),
                    'updated_at' => now(),
                ]);
            });

        DB::table('parents')
            ->join('users', 'users.id', '=', 'parents.user_id')
            ->join('students', 'students.id', '=', 'parents.student_id')
            ->where('users.must_change_password', true)
            ->whereNotNull('students.birth_date')
            ->select('students.birth_date', 'users.id')
            ->orderBy('users.id')
            ->each(function (object $parent): void {
                DB::table('users')->where('id', $parent->id)->update([
                    'password' => Hash::make(Carbon::parse($parent->birth_date)->format('dmY')),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        DB::table('students')
            ->join('users', 'users.id', '=', 'students.user_id')
            ->where('users.must_change_password', true)
            ->whereNotNull('students.birth_date')
            ->select('students.birth_date', 'users.id')
            ->orderBy('users.id')
            ->each(function (object $student): void {
                DB::table('users')->where('id', $student->id)->update([
                    'password' => Hash::make(Carbon::parse($student->birth_date)->format('Ymd')),
                    'updated_at' => now(),
                ]);
            });

        DB::table('parents')
            ->join('users', 'users.id', '=', 'parents.user_id')
            ->join('students', 'students.id', '=', 'parents.student_id')
            ->where('users.must_change_password', true)
            ->whereNotNull('students.birth_date')
            ->select('students.birth_date', 'users.id')
            ->orderBy('users.id')
            ->each(function (object $parent): void {
                DB::table('users')->where('id', $parent->id)->update([
                    'password' => Hash::make(Carbon::parse($parent->birth_date)->format('Ymd')),
                    'updated_at' => now(),
                ]);
            });
    }
};
