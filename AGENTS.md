# LMS-SMP Backend Development Rules

## 1. Project Workspace

This workspace is used exclusively for LMS-SMP backend development.

Project locations:

- **Backend (PRIMARY WORKSPACE):** `D:\LMS-deploy`
- **Frontend Reference (READ-ONLY):** `D:\LMS-Workspace\frontend-context`
- **Frontend Source:** `D:\LMS-Workspace\frontend-source`

The Laravel backend is the only project you are allowed to modify.

The frontend context is provided strictly as a reference to understand:
- Frontend behavior and business logic.
- API endpoints and HTTP methods.
- Request payloads and response formats.
- Authentication and authorization requirements.
- Data structures and frontend-backend integration.

## 2. STRICT FRONTEND RESTRICTIONS

Frontend files are strictly off-limits.

You MAY:
- Read and inspect files inside `frontend-context`.
- Search frontend source code.
- Analyze API requests, payloads, responses, and expected behavior.
- Compare frontend implementation with backend API behavior.

You MUST NOT:
- Modify any frontend file.
- Create, delete, rename, move, or format frontend files.
- Refactor or generate frontend code.
- Install dependencies or run frontend build tools.
- Create caches, temporary files, logs, or generated outputs inside frontend directories.
- Modify `frontend-source` or the original frontend repository.
- Change frontend permissions, ownership, or ACL settings.

If a frontend issue is discovered:
1. Document the issue.
2. Explain the evidence and expected behavior.
3. Identify whether the issue originates from frontend implementation or backend integration.
4. Report the necessary frontend adjustment.
5. Never attempt to fix it by modifying frontend files.

**IMPORTANT:** Treat `frontend-context` as read-only even if Windows permissions technically allow writing to it.

## 3. BACKEND MODIFICATION SCOPE

All code modifications MUST remain inside:

`D:\LMS-deploy`

You are allowed to modify backend files when necessary, including:
- Routes.
- Controllers.
- Models.
- Middleware.
- Requests and validation.
- Services and repositories.
- Database migrations.
- Seeders.
- API Resources.
- Tests.
- Backend configuration.

Before modifying a file, verify that it belongs to the backend repository.

Never modify files outside the backend project unless explicitly authorized.

Do not modify:
- Frontend source code.
- Frontend configuration.
- Frontend dependencies.
- Frontend environment files.
- Deployment settings unrelated to the requested task.

## 4. BUG INVESTIGATION WORKFLOW

For every reported issue, follow this process:

1. Identify the affected feature and user role.
2. Inspect the relevant frontend implementation in `frontend-context`.
3. Identify the frontend API request:
   - Endpoint.
   - HTTP method.
   - Headers.
   - Request parameters and payload.
   - Expected response.
4. Trace the corresponding backend implementation.
5. Inspect related:
   - Routes.
   - Controllers.
   - Validation rules.
   - Models and relationships.
   - Database queries.
   - Authorization and middleware.
   - Response formatting.
6. Identify the actual root cause.
7. Categorize the issue:
   - Backend
   - Frontend
   - Integration
   - Database
   - Requirement/Design
8. Apply a fix only if the root cause is within the backend.

Do not assume the backend is responsible for every issue.

Do not change working functionality unnecessarily.

## 5. BACKEND DEVELOPMENT RULES

When implementing backend fixes:

- Follow the existing Laravel project architecture and coding conventions.
- Reuse existing models, services, middleware, and validation patterns where appropriate.
- Preserve existing API contracts unless a change is necessary.
- Maintain compatibility with the existing frontend whenever possible.
- Preserve authentication and authorization protections.
- Never expose sensitive information or credentials in API responses.
- Do not remove existing features to solve unrelated bugs.
- Avoid unnecessary dependencies and architectural changes.
- Do not introduce breaking API changes without documenting them.

For database-related changes:

- Inspect existing migrations and schema before making changes.
- Avoid destructive database operations.
- Never drop tables or truncate production data.
- Do not run production migrations, seeders, or database modifications without explicit authorization.
- Do not assume that the local database contains the same data as production.

## 6. TESTING AND VERIFICATION

After implementing a backend fix:

1. Inspect every modified file.
2. Run relevant tests when available.
3. Test affected API endpoints when possible.
4. Verify validation and authorization behavior.
5. Check that existing functionality remains intact.
6. Review the Git diff to ensure no unintended modifications occurred.

If a test cannot be executed, explain why.

Never claim that a feature or fix has been tested successfully without actually testing it.

## 7. DEPLOYMENT RESTRICTIONS

Do not deploy automatically.

Do not execute:
- `wasmer deploy`
- Production migrations.
- Production seeders.
- Commands that modify production data.
- Commands that modify production secrets or environment configuration.

Deployment must only happen after explicit user authorization.

## 8. BEFORE FINISHING

Before completing any task:

- Inspect all modified files.
- Verify that every modified file belongs to `D:\LMS-deploy`.
- Verify that no frontend files were modified.
- Review the final Git diff.
- Confirm whether tests passed or failed.
- Document any remaining issues.

## 9. REQUIRED FINAL REPORT

Every completed task must include:

### A. Investigation
- Feature investigated.
- Actual root cause.
- Evidence supporting the conclusion.

### B. Changes Made
- Backend files modified.
- Explanation of each modification.
- Any database or API changes.

### C. Testing
- Tests executed.
- Test results.
- Any tests that could not be performed.

### D. Frontend Impact
- Whether frontend changes are required.
- Exact endpoint, payload, response, or behavior changes if applicable.
- Instructions that can be forwarded to the frontend developer.

### E. Remaining Issues
- Issues that remain unresolved.
- Any risks or limitations.

Be precise, evidence-based, and transparent.

**FINAL PRIORITY: Protect the frontend, modify only the LMS-SMP backend, preserve existing functionality, and never claim success without verification.**