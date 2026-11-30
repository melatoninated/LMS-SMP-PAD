# LMS-SMP Backend Development Rules

## Workspace
- The primary project is the Laravel backend repository.
- `frontend-context` is a read-only copy of the frontend repository.
- Frontend files are provided only for understanding frontend behavior,
  API integration, requests, responses, and identifying integration issues.

## Frontend Restrictions
- NEVER modify frontend-context files.
- NEVER create, delete, rename, move, format, or refactor frontend files.
- NEVER write generated files, caches, or outputs inside frontend-context.
- Frontend bugs must only be documented and reported.
- Do not modify the original frontend repository.

## Backend Scope
- All code modifications must be limited to the backend repository.
- You may inspect frontend code to understand API usage and expected behavior.
- Compare frontend API calls with backend routes, controllers, validation,
  database relationships, authorization, and response formats.

## Bug Investigation
For every issue:
1. Identify the affected teacher feature.
2. Trace the frontend request and expected behavior.
3. Trace the backend implementation.
4. Identify the actual root cause.
5. Categorize the issue:
   - Backend
   - Frontend
   - Integration
   - Requirement/Design
6. Do not assume a bug without evidence.

## Before Finishing
- Inspect all modified files.
- Confirm every modified file belongs to the backend repository.
- Report frontend issues without modifying frontend code.
- Clearly report API changes that require frontend adjustments.