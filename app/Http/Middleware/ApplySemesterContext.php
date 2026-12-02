<?php

namespace App\Http\Middleware;

use App\Services\AcademicYearService;
use App\Support\SemesterContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Teacher/student portal: work in the semester picked in the period selector
 * (?selected_semester_id=, sent by the frontend on every request), falling
 * back to the active semester.
 */
class ApplySemesterContext
{
    public function __construct(
        private readonly AcademicYearService $years,
        private readonly SemesterContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->context->set($this->years->selectedSemester($request));

        return $next($request);
    }
}
