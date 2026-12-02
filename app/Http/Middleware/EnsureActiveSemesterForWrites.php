<?php

namespace App\Http\Middleware;

use App\Services\AcademicYearService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Teacher/student portal: a semester other than the active one is view-only.
 * Any write (POST/PUT/PATCH/DELETE) sent with ?selected_semester_id= pointing
 * to a non-active semester is rejected. Mirrors the frontend guard in
 * lib/api.ts so the rule also holds for direct API calls.
 */
class EnsureActiveSemesterForWrites
{
    public function __construct(private readonly AcademicYearService $years) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe() && $request->query('selected_semester_id') !== null) {
            $selected = $this->years->selectedSemester($request);
            $active = $this->years->activeSemester();

            abort_if(
                $selected !== null && $active !== null && $selected->id !== $active->id,
                403,
                'Semester sebelumnya hanya dapat dilihat. Pilih semester aktif untuk melakukan perubahan.'
            );
        }

        return $next($request);
    }
}
