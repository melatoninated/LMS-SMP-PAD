# LMS-SMP API contract

Source of truth: `routes/api.php` and `app/Http/Controllers/Api`. Base URL is `{BASE_URL}/api` (`https://lms-smp-backend.wasmer.app/api` in production). Send `Accept: application/json` for every request. JSON is used unless an endpoint accepts a file.

## Cross-cutting rules

- Protected endpoints require `Authorization: Bearer {token}`. Tokens are issued by Laravel Sanctum.
- All role routes also use `force.password`. A user whose `must_change_password` is true must first call `PUT /auth/password`; `GET /me` and logout remain available.
- `POST /auth/*/login` routes are throttled to five requests per minute.
- A login token expires after one day unless `remember: true` is supplied; the latter creates a token without an application-set expiry.
- List and detail responses normally use `{ "data": ... }`; create requests use `201`; no-content actions use `204`. Lists are not paginated.
- Standard failures are `401` (unauthenticated), `403` (forbidden or business rule), `404` (route/model not found), `409` (duplicate submitted attempt), and `422` (validation). Error message text is not a stable contract.
- Model objects are serialised by Eloquent. Clients must tolerate standard attributes such as `id`, `created_at`, and `updated_at` in addition to documented relationships.

## Authentication and current user

| Method | Endpoint | Auth / role | Request body | Success response |
| --- | --- | --- | --- | --- |
| POST | `/auth/login` | Public | `username` string, `password` string, `role`: `admin`, `student`, `teacher`, or `parent`; optional `remember` boolean, `device_name` string (max 100) | `200` login object |
| POST | `/auth/student/login` | Public | `username`, `password`; optional `remember`, `device_name` | `200` login object; student role forced |
| POST | `/auth/parent/login` | Public | Same as student login | `200` login object; parent role forced |
| POST | `/auth/staff/login` | Public | `username`, `password`, `role`: `admin` or `teacher`; optional `remember`, `device_name` | `200` login object |
| GET | `/me` | Token | — | `200` `{ "user": user }` |
| PUT | `/auth/password` | Token | `current_password`, `password` (min 8), `password_confirmation` | `200` `{ "message": "Password berhasil diubah." }` |
| POST | `/auth/logout` | Token | — | `204`; deletes only the current token |

Login example:

```json
{
  "username": "T001",
  "password": "example-password",
  "role": "teacher",
  "device_name": "nextjs-web",
  "remember": false
}
```

Successful login shape:

```json
{
  "token": "1|sanctum-token-value",
  "token_type": "Bearer",
  "must_change_password": false,
  "user": {
    "id": 8,
    "name": "Example Teacher",
    "username": "T001",
    "email": "teacher@example.test",
    "role": "teacher",
    "must_change_password": false,
    "is_active": true,
    "student": null,
    "teacher": { "id": 2, "user_id": 8, "employee_no": "T001" },
    "parent_profile": null
  }
}
```

## Admin API

All endpoints below require an authenticated `admin`. `DELETE` endpoints perform the soft-delete behavior implemented by the controller and return `204`.

| Method | Endpoint | Purpose | Request fields / constraints | Response |
| --- | --- | --- | --- | --- |
| GET | `/admin/dashboard` | Dashboard counts and alerts | — | `data` with counts, `active_year`, classes, alerts |
| GET | `/admin/teachers` | List active teachers | — | `data`: teachers with `user`, `is_logged_in`, `last_login_at`, `last_activity_at` |
| POST | `/admin/teachers/import` | Import teachers (all-or-nothing) | multipart `file`: CSV (`,` or `;`) or XLSX, max 10 MB. Header: `nama`, `nip`, `email`, optional `telepon` | `201` `{message, imported}`; `422` `{message, failures[{row, errors[]}]}` |
| POST | `/admin/teachers` | Create teacher and user | `name`, unique email, `password` + confirmation (min 8), unique `employee_no`; optional `phone` | `201` `data`: teacher with user |
| PUT | `/admin/teachers/{teacher}` | Update teacher | `name`, unique `email`, unique `employee_no`; optional `phone` | `data`: updated teacher with user |
| DELETE | `/admin/teachers/{teacher}` | Soft-delete teacher/user | — | `204` |
| PUT/PATCH | `/admin/users/{user}/lock` | Lock/unlock a teacher, student or parent account ("Terkunci" = `user.is_active: false`) | `locked` boolean | `data`: user + `is_locked`, `message`; locking revokes all tokens; admin accounts → `422`. Any reset-password endpoint also unlocks |
| GET | `/admin/students` | List active students | — | `data`: students with user and class |
| POST | `/admin/students` | Create student/user | `name`, unique 10-digit `nisn`, `birth_date`, `cohort_year`; optional existing `class_room_id`, optional `gender` (`L`/`P`; `Laki-laki`/`Perempuan` accepted and stored as `L`/`P`) | `201` `data`: student with user/class |
| PUT | `/admin/students/{student}` | Update student | `name`, unique 10-digit `nisn`, `birth_date` (`Y-m-d`), `cohort_year`; optional `class_room_id`, optional `gender` (`L`/`P`/`null`; omitted = unchanged) | `data`: updated student |
| DELETE | `/admin/students/{student}` | Soft-delete student/user | — | `204` |
| POST | `/admin/students/{student}/reset-password` | Reset student password | — | `200`; password is birth date formatted `DDMMYYYY` |
| POST | `/admin/students/import` | Import spreadsheet | multipart `file`: required XLSX, max 10 MB | `201` `{message, imported}`; `422` may include `failures`. Optional column `jenis_kelamin` (`L`/`P`); a full class (capacity) fails the row |
| GET | `/admin/parents` | List active parent profiles | — | `data`: parent, `user`, `student` (primary), `students[]` (all linked, with user/class), `relation`, `student_ids`, `children_count`, `additional_children_count`, `is_locked`, `is_logged_in`, `last_login_at`, `last_activity_at` |
| POST | `/admin/parents` | Create parent/user | `name`, existing unique `student_id` (primary child = login username); optional `student_ids[]` (all linked children, max 10), `relation` (`Ayah Kandung`/`Ibu Kandung`/`Wali Murid`; `ayah`/`ibu`/`wali` accepted), `email` (unique), `phone`, `address` | `201` `data`: parent (same shape as list item) |
| PUT | `/admin/parents/{parent}` | Update parent | same as POST; omitted `student_ids`/`relation`/`email` keep current values | `data`: updated parent |
| DELETE | `/admin/parents/{parent}` | Soft-delete parent/user | — | `204` |
| GET | `/admin/classes` | List active classes | — | `data`: classes with `capacity` (`null` = unlimited), `students_count`, `active_students_count` and `homeroom_teacher` (teacher + `user.name`, or `null`) |
| POST | `/admin/classes` | Create class | unique `name`, `grade_level` 7/8/9, existing `academic_year_id`; optional `capacity` (1–100, `null` = unlimited); optional `homeroom_teacher_id` (non-deleted teacher, wali kelas) | `201` `data`: class with `homeroom_teacher` |
| PUT | `/admin/classes/{classRoom}` | Update class | unique `name`, `grade_level` 7/8/9, existing `academic_year_id`; optional boolean `is_active`; optional `capacity` (not below current active students); optional nullable `homeroom_teacher_id` | `data`: class with `homeroom_teacher` |
| DELETE | `/admin/classes/{classRoom}` | Soft-delete class | — | `204` |
| GET | `/admin/academic-years` | List active records | — | `data`: academic years |
| POST | `/admin/academic-years` | Create academic year | unique `name`, unique integer `start_year` | `201` `data`: year |
| PUT | `/admin/academic-years/{academicYear}` | Update academic year | unique `name` matching `YYYY/YYYY`, unique `start_year` | `data`: year |
| DELETE | `/admin/academic-years/{academicYear}` | Soft-delete year | — | `204` |
| POST | `/admin/academic-years/{academicYear}/activate` | Activate year | — | `data`: active year, `message` |
| POST | `/admin/academic-years/{academicYear}/promote` | Proses kenaikan kelas (year must be active) | optional `dry_run` boolean, default `true` (preview only) | `data`: `dry_run`, `academic_year`, `summary{promoted, already_placed, graduated, unmatched}`, `promoted[]`, `unmatched[{student_id, name, nisn, from_class, expected_grade, reason}]`, `message` |
| GET | `/admin/grades/report` | Grade report | optional filters `academic_year_id`, `class_room_id(s)`, `subject_id`, `course_id(s)`, `teacher_id`, `assessment_id`, `status` | `data`: `summary`, `recap_by_class`, `submissions[]` (incl. `teacher_employee_no`), `course_summaries[{course_id, subject_name, class_room_name, teacher_name, teacher_employee_no, modules_count, assessments_count, active_assessments_count, students_count, average_progress_percent}]` |
| GET | `/admin/subjects` | List active subjects | — | `data`: subjects |
| POST | `/admin/subjects` | Create subject | unique `code` (max 50), unique `name` (max 255) | `201` `data`: subject |
| PUT | `/admin/subjects/{subject}` | Update subject | unique `code`, unique `name` | `data`: subject |
| DELETE | `/admin/subjects/{subject}` | Soft-delete subject | — | `204` |
| GET | `/admin/teaching-assignments` | List assignments grouped by `(teacher_id, subject_id, academic_year_id, grade_level)` | — | `data`: array of grouped assignments with `ids`, `class_room_ids`, `class_rooms`, `class_room_names` (e.g. `"8A, 8B"`), plus `teacher`, `subject`, `academic_year`, `class_room` |
| POST | `/admin/teaching-assignments` | Create assignment(s) (auto-creates `Course` per class) | existing `teacher_id`, `subject_id`, `academic_year_id`; `grade_level` 7/8/9; and either `class_room_ids` (non-empty array of existing class IDs) or single `class_room_id` | `201` `data`: grouped assignment object + `meta.created_count` |
| PUT | `/admin/teaching-assignments/{teachingAssignment}` | Update grouped assignment (syncs classes in the group) | existing `teacher_id`, `subject_id`, `academic_year_id`; `grade_level` 7/8/9; `class_room_ids` (array) or `class_room_id` | `data`: updated grouped assignment |
| DELETE | `/admin/teaching-assignments/{teachingAssignment}` | Soft-delete all assignments in that group | — | `204` |

For teaching assignments, the selected class must match the submitted grade and academic year; otherwise the controller returns `422`.

### Update Data Siswa (`GET /admin/student-updates`)

Monitors students who still have to update their class (rombel) after the academic year changes. A student **needs an update** when they have no class, or when the recorded class grade differs from the grade expected for their cohort in the active academic year (`7 + active.start_year − cohort_year`). Only non-deleted students whose expected grade is 7–9 are included. Students fix this themselves through `PUT /student/profile/class`.

Query parameters (all optional): `search` (name or NISN), `status` = `all` | `pending` | `updated`, `expected_grade` 7/8/9, `class_room_id`, `per_page` 1–100 (default 25), `page`.

```json
{
  "summary": {
    "total": 149, "pending": 7, "updated": 142,
    "active_period": {
      "academic_year": {"id": 2, "name": "2026/2027", "start_year": 2026},
      "semester": {"id": 1, "name": "Semester Ganjil", "semester_number": 1, "label": "Ganjil"},
      "label": "2026/2027 Ganjil"
    }
  },
  "tab_counts": {"all": 149, "pending": 7, "updated": 142},
  "data": [{
    "id": 3, "user_id": 8, "name": "Rafi Ahmad Prasetyo", "nisn": "0098533012", "cohort_year": 2025,
    "recorded_grade": 7, "recorded_grade_label": "Kelas VII",
    "class_room": {"id": 3, "name": "7C", "grade_level": 7},
    "expected_grade": 8, "expected_grade_label": "Kelas VIII",
    "needs_update": true, "status": "pending", "status_label": "Seharusnya VIII",
    "homeroom_teacher": {"id": 1, "name": "Rina Marlina, M.Pd.", "employee_no": "1985..."},
    "class_updated_at": null
  }],
  "meta": {"current_page": 1, "last_page": 6, "per_page": 25, "total": 149, "from": 1, "to": 25}
}
```

`summary` is always school-wide (cards). `tab_counts` applies `search`/`expected_grade`/`class_room_id` but not `status` (tab badges). Pending students are listed first. `class_updated_at` is when the student last set their class for the active year. Without an active academic year the response has zero counts, empty `data`, and a `message`.

### Laporan Aktivitas (`/admin/audit-logs`)

| Method | Endpoint | Purpose |
| --- | --- | --- |
| GET | `/admin/audit-logs` | Paginated activity log |
| GET | `/admin/audit-logs/filters` | Dropdown options: `periods`, `roles`, `modules`, `statuses` as `{value, label}` |
| GET | `/admin/audit-logs/export` | Same filters, downloads `log_aktivitas_YYYYMMDD_HHMMSS.xlsx` |

Query parameters (all optional): `period` = `today` | `7d` | `30d` | `90d` (ignored when `date_from`/`date_to` is sent), `date_from`, `date_to` (`Y-m-d`, inclusive, WIB), `role` = `admin` | `teacher` | `student` | `parent`, `module` = `auth` | `user_management` | `master_data` | `student_update` | `learning` | `assessment` | `exam` | `report`, `status` = `success` | `failed`, `search` (user name, username, or description), `user_id`, `event`, `sort` = `latest` (default) | `oldest`, `per_page` 1–100 (default 25), `page`.

The list uses Laravel's paginator shape (`data`, `current_page`, `last_page`, `per_page`, `total`, `links`, …). Each item:

```json
{
  "id": 120, "created_at": "2026-10-27T22:41:00+07:00",
  "event": "student_password_reset",
  "module": "user_management", "module_label": "Manajemen Pengguna",
  "status": "success", "status_label": "Berhasil",
  "description": "Mereset sandi siswa Andi Pratama (8B)",
  "detail": null, "ip_address": "203.0.113.5",
  "role": "admin", "role_label": "Admin",
  "user": {"id": 1, "name": "Admin Bayu", "username": "admin", "identity_label": "Username", "identity_number": "admin"},
  "entity_type": "Student", "entity_id": 14
}
```

`user.identity_label` is `NIP` (teacher, `teachers.employee_no`), `NISN` (student), `NISN Anak` (parent), or `Username` (admin). `user` is `null` for failed logins with an unknown username (the attempted username is in `detail.username`). Failed actions have `status: "failed"`, a description prefixed with `Gagal:`, and `detail.http_status`/`detail.message`.

What is recorded automatically: logins (success and failure), logouts and password changes; every admin create/update/delete/reset/activate/import on users and master data; teacher course, section, material, assessment and question changes, assessment publish/unpublish, manual grading; student course enrollment, material completion, assessment submission, class (rombel) updates and profiling answers; grade and activity-log exports. Draft autosaves and in-exam activity pings are intentionally not logged.

## Teacher API

All endpoints require an authenticated `teacher`. Course, section, assessment, and submission policies restrict access to the owning teacher.

| Method | Endpoint | Purpose | Request fields / constraints | Response |
| --- | --- | --- | --- | --- |
| GET | `/teacher/dashboard` | Teacher summary | — | `data`: grouped `courses` (`class_rooms`, `class_room_names`, `course_classes`, `students_count`), `scheduled_exams` (upcoming/ongoing published exams), active `academic_year`, active `semester`, `need_grading`, `alerts` |
| GET | `/teacher/exams` | List teacher exams (for "Ujian Terjadwal" & "Kelola Ujian") | Optional query: `status` (`scheduled` default, `upcoming`, `ongoing`, `ended`, `all`), `published_only` (`boolean`) | `data`: array of exams with `title`, `start_at`, `end_at`, `duration_minutes`, `status`, `status_label`, `course_id`, `course_name`, `subject`, `class_room`, `class_rooms`, `class_room_names`, `questions_count` |
| GET | `/teacher/courses` | List owned courses (grouped by subject/year/grade) | — | `data`: grouped courses (`class_rooms`, `class_room_names`, `course_classes`, `students_count`), plus top-level active `academic_year` & `semester` |
| POST | `/teacher/courses` | Create course from assignment | Required `teaching_assignment_id` owned by teacher; optional `name`, `description` | `201` `data`: course |
| GET | `/teacher/courses/{course}` | Course authoring detail | — | `data`: course with sections, materials, assessments, questions/options |
| PUT | `/teacher/courses/{course}` | Update course | `name`; optional `description`, boolean `is_active` | `data`: course |
| DELETE | `/teacher/courses/{course}` | Soft-delete course | — | `204` |
| POST | `/teacher/courses/{course}/sections` | Add section | `title` (max 255) | `201` `data`: section; position assigned by server |
| POST | `/teacher/sections/{section}/materials` | Add material | `title`, `type` (`text`, `pdf`, `video`, `audio`, `file`), `target_grade` 7/8/9; optional `body`, `file_path`, `file` | `201` `data`: material |
| POST | `/teacher/sections/{section}/assessments` | Add assessment | See assessment fields below | `201` `data`: assessment |
| POST | `/teacher/assessments/{assessment}/questions` | Add question | See question fields below | `201` `data`: question with options |
| GET | `/teacher/submissions` | List owned-course submissions | — | `data`: submissions with student (`gender`, `attendance_number`), assessment/course, answers/questions |
| POST | `/teacher/submissions/{submission}/grade` | Grade submission (final or draft + rubric) | `score` (0–100), optional `feedback`, `is_draft` (`boolean`), `rubric_scores` (`array` per question) | `data`: submission |
| GET | `/teacher/courses/{course}/syllabus` | Get CP & ATP for course | — | `data`: `{ course_id, syllabus, learning_objectives }` |
| PUT | `/teacher/courses/{course}/syllabus` | Upsert CP (Capaian Pembelajaran) | `cp_description`; optional `cp_code`, `phase` | `data`: syllabus |
| POST | `/teacher/courses/{course}/learning-objectives` | Create ATP item | `code`, `title`; optional `description`, `jp_hours`, `semester_number`, `position`, `status` | `201` `data`: objective |
| PUT/PATCH | `/teacher/learning-objectives/{learningObjective}` | Update ATP item | Same fields (optional) | `data`: objective |
| DELETE | `/teacher/learning-objectives/{learningObjective}` | Delete ATP item | — | `204` |
| GET | `/teacher/classes` | List classes taught with homeroom teacher, room, schedules, next agenda | — | `data`: classes |
| GET/POST | `/teacher/schedules` | List or create teaching schedule | POST: `course_id`, `day_of_week` (1–7), `start_time`, `end_time`; optional `class_room_id`, `room_name`, `notes` | `data`: schedule(s) |
| PUT/DELETE | `/teacher/schedules/{teachingSchedule}` | Update or delete teaching schedule | Same fields | `data`: schedule / `204` |
| GET | `/teacher/schedules/export` | Download teaching schedule Excel | — | `.xlsx` file |
| GET/POST | `/teacher/classes/{classRoom}/agendas` | List or create class learning agendas | POST: `title`, `scheduled_at`; optional `course_id`, `description`, `agenda_type`, `end_at`, `room_name`, `status` | `data`: agenda(s) |
| PUT/DELETE | `/teacher/agendas/{classAgenda}` | Update or delete class agenda | Same fields | `data`: agenda / `204` |
| GET/PUT | `/teacher/courses/{course}/grade-ledger` | Get or batch-save grade ledger (TP 01–03, Kuis CBT 1, STS, predicate, gender, attendance_number) | PUT: `entries[]` (`student_id`, `component_key`, `component_label?`, `score`, `notes?`) | `data`: ledger |
| GET | `/teacher/courses/{course}/diagnostics` | Module difficulty & troubled modules analytics | — | `data`: `{ materials, assessments, troubled_modules }` |
| POST | `/teacher/courses/{course}/remind` | Send study/assignment reminder notification to students | Optional `student_ids[]`, `title`, `message` | `message`, `meta.sent_count` |
| GET | `/teacher/assessments/{assessment}/diagnostics` | Per-question mastery & difficulty analytics | — | `data`: `{ summary, questions[] }` |
| PATCH/PUT | `/teacher/assessments/{assessment}/publish-grades` | Toggle grade publication to students & parents | `grades_published` (`boolean`) | `data`: assessment, `meta.notified_users` |
| POST | `/teacher/assessments/{assessment}/remind` | Send reminder notification to students (defaults to unsubmitted) | Optional `student_ids[]`, `message` | `message`, `meta.sent_count` |
| POST | `/teacher/submissions/{submission}/grade` | Manually grade submission | `score` numeric 0–100 and no greater than total question points; optional `feedback` | `data`: refreshed submission |

Material requests containing `file` must be `multipart/form-data`. A non-text material requires either a validated `file` or `file_path`. A PDF/audio/video upload must match the selected type; generic `file` material can use any type allowed by upload policy.

Assessment request fields: `title`, `assessment_type` (`practice`, `midterm`, `final`, `daily_exam`), `target_grade` (7/8/9), boolean `is_published`, `duration_minutes` (integer >=1), and `end_at` (date after now and after `start_at` if supplied). Optional fields are `description`, boolean `is_exam`, `require_fullscreen`, `anti_copy_paste`, `start_at`, `maximum_attempt` (integer >=1), and `passing_score` (numeric >=0).

Question request fields: `type` (`multiple_choice`, `true_false`, `essay`, `file_upload`), `prompt`, `points` (0–100), optional `correct_answer`, and optional `options`. Each option has `text` and optional boolean `is_correct`. Multiple-choice questions need at least two options and exactly one correct option. True/false questions require `correct_answer` equal to `true` or `false`.

## Student API

All endpoints require an authenticated `student`. Course and assessment access is checked against the student's permitted grade/year and applicable business rules.

| Method | Endpoint | Purpose | Request fields / constraints | Response |
| --- | --- | --- | --- | --- |
| GET | `/student/dashboard` | Student landing data | — | `data`: student/class, expected grade, class-update flag, visible courses |
| GET | `/student/courses` | List accessible courses | — | `data`: courses; `expected_grade` |
| POST | `/student/courses/{course}/enroll` | Enrol in accessible active course | — | `200` `{message}` |
| GET | `/student/courses/{course}` | Course detail | — | `data`: materials and published assessments; includes `is_read_only` for prior year |
| POST | `/student/materials/{material}/complete` | Mark material complete | — | `200` `{message}` |
| GET | `/student/assessments/{assessment}` | Get assessment / start exam | — | `data`: `assessment`, `can_attempt`, `exam_session`, `remaining_seconds` |
| PUT | `/student/assessments/{assessment}/draft` | Save answer draft | Required `answers` object | `204` |
| POST | `/student/assessments/{assessment}/submit` | Submit answers | Optional `answers` object and `files` array | `201` `data`: submission |
| POST | `/student/exam-sessions/{examSession}/logs` | Log exam event | `event` (max 100); optional `detail` | `204` |
| GET | `/student/profile` | Class and profiling data | — | `data`: available classes, profiling questions, recommendations |
| PUT | `/student/profile/class` | Change class | Required existing `class_room_id` | `data`: student with class |
| PUT | `/student/profile/profiling` | Save profiling answers | Required `answers` object; every value integer 1–5 | `200` `{message}` |

The assessment response deliberately hides the `is_correct` field from question options. Opening an exam starts or resumes a server-side exam session when an attempt is allowed. Use `remaining_seconds` only for display; expiration, attempts, and submissions are enforced by the server. Normal submission after a session expires is rejected. File answers use `multipart/form-data` with keys such as `files[42]`; text answers are keyed by question ID:

```json
{
  "answers": {
    "40": "15",
    "41": "true",
    "42": "Explanation for an essay answer"
  }
}
```

`POST /student/exam-sessions/{examSession}/logs` accepts only the student's own active, unexpired session. A class update must select an active class matching the computed expected grade and active academic year.

## Parent API

| Method | Endpoint | Auth / role | Purpose | Response |
| --- | --- | --- | --- | --- |
| GET | `/parent/dashboard` | Authenticated `parent` | View a linked child's course progress and submissions; optional `?student_id=` picks the child (default primary; not linked → `403`) | `data`: `student`, `children[{id, name, nisn, class_room, relation, is_primary, is_selected}]`, `course_progress`, `submissions`, `alerts` |
| PUT/PATCH | `/parent/profile` | Authenticated `parent` | Update own WhatsApp/phone number. Body `{ "phone": string \| null }` (key required; non-digits stripped; 8–15 digits; `null`/`""` clears) | `data`: parent profile, `message`; `422` `errors.phone` |

Multi-child: a parent account can be linked to several children (`parent_student`). The login username stays the primary child's NISN. Use `children` to render a child switcher and `?student_id=` to load another child.

## Upload contract

| Endpoint | Multipart field | Stored disk/path | Allowed extension and maximum |
| --- | --- | --- | --- |
| `POST /teacher/sections/{section}/materials` | `file` | `public/materials` | Images: jpg/jpeg/png/gif/webp, 5 MB; PDF: pdf, 10 MB; audio: mp3/wav/m4a/aac/ogg, 15 MB; video: mp4/mov/avi/webm/mkv, 50 MB |
| `POST /student/assessments/{assessment}/submit` | `files[{questionId}]` | `public/assessment-answers` | Same policy; Laravel field validation also caps each submitted file at 50 MB |

Stored paths are relative storage paths, for example `materials/abc.pdf`; they are not API-generated absolute URLs. Serving them depends on the `public/storage` link and configured `APP_URL`.

## Error examples

Validation failures are returned by Laravel as `422`:

```json
{
  "message": "The given data was invalid.",
  "errors": {
    "password": ["The password field confirmation does not match."]
  }
}
```

Invalid login credentials are explicitly returned as:

```json
{ "message": "Kredensial tidak valid" }
```

This contract does not invent a custom body for framework-generated `401`, `403`, `404`, or `500` responses; clients must branch on the HTTP status and display a safe generic message when no structured JSON is available.
