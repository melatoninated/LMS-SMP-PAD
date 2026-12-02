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

    /**
     * `semester:explicit` (admin / parent) only filters when the request
     * carries ?selected_semester_id=, so pages that do not send it keep their
     * unfiltered behaviour.
     */
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if ($mode === 'explicit' && $request->query('selected_semester_id') === null) {
            $this->context->set(null);

            return $next($request);
        }

        $this->context->set($this->years->selectedSemester($request));

        return $next($request);
    }
}
