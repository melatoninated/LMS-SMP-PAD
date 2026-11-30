# Perubahan Backend — Perbaikan Audit Fitur Guru (LMS-SMP)

**Untuk:** Tim Frontend (Next.js)
**Tanggal:** 30 November 2026
**Sumber:** `audit_guru_lms_smp.md` (26 temuan, GURU-001 s.d. GURU-026)
**Base URL:** `NEXT_PUBLIC_API_URL` (mis. `https://lms-smp-backend.wasmer.app/api`)

Dokumen ini merangkum semua perubahan kontrak API yang dibuat di backend, apa yang **wajib** disesuaikan di frontend, dan temuan yang **hanya bisa diselesaikan di frontend**.

---

## 1. Ringkasan cepat

| Status | Temuan |
|---|---|
| ✅ Selesai di backend, **tanpa** perubahan FE | GURU-001, 002, 004, 007, 008, 009, 010, 011, 014, 016, 020, 021, 022, 023 |
| ⚠️ Selesai di backend, **ada perubahan kontrak** (FE wajib cek) | GURU-003, 005, 006, 013, 015, 017 |
| 🧩 Backend menyediakan endpoint/opsi baru, FE perlu memakainya | GURU-012, 019, 025 |
| 🖥️ Murni frontend (backend tidak bisa memperbaiki) | GURU-018, 024, 026 (+ bagian FE dari GURU-012 & 025) |

### Perubahan yang berpotensi *breaking*

1. **`GET teacher/courses/{course}/grade-ledger`** → `students[].components` kini map **flat** `{ [key]: number | null }` (sebelumnya object). Detail label/notes dipindah ke `students[].component_details`. (GURU-003)
2. **Nilai siswa disembunyikan sampai guru mempublikasikan** (`assessments.grades_published`). Berlaku juga untuk kuis yang dinilai otomatis. Tampilan siswa & orang tua menerima `score: null` + `grade_visible: false`. (GURU-006)
3. **Konten mapel multi-rombel** kini benar-benar tampil ke rombel lain sesuai `target_classes`. `target_classes` **kosong/null = hanya rombel pemilik course**. (GURU-005)
4. **Baris laporan nilai** (`grades/report`, `student/grades/report`, `student/submissions`): `course_id` sekarang = course **rombel siswa**; course pemilik asesmen ada di `owner_course_id`. (GURU-005)
5. **`PUT teacher/materials/{id}`** sekarang *full replace*: `description`, `body`, `target_classes` yang **tidak dikirim akan dikosongkan**. Gunakan `PATCH` untuk update parsial. (GURU-017)
6. **Data guru difilter ke Tahun Akademik aktif** secara default (dashboard, courses, exams, classes). (GURU-015)
7. **Validasi lebih ketat**: jam jadwal `HH:MM` & `end_time > start_time`, siswa ledger harus anggota course, agenda hanya untuk rombel yang diajar, skor rubrik ≤ bobot soal, course terhapus tidak bisa diubah. (GURU-013, GURU-021)

---

## 2. Tipe data: angka kini benar-benar `number` (GURU-002)

Kolom desimal sekarang diserialisasi sebagai JSON number (atau `null`), tidak lagi string `"85.00"`:

| Model | Field |
|---|---|
| `Submission` | `score` |
| `Answer` | `points_awarded` |
| `Assessment` | `passing_score`, `late_penalty_per_day` |
| `Question` | `points` |
| `GradeLedgerEntry` | `score` |

Pengecekan `typeof x === "number"` di FE (dashboard, pengumpulan, penilaian, analisis) sekarang berfungsi tanpa perubahan.

---

## 3. Endpoint Guru yang berubah

### 3.1 `GET /teacher/submissions` (GURU-001)

Setiap submission kini menyertakan `assessment.questions[].options[]`, sehingga halaman **Grading** dapat menampilkan soal dan menghitung total poin.

Filter baru yang didukung (lihat juga 3.9): `course_ids[]`, `class_room_ids[]`. **Sangat disarankan** FE selalu mengirim `?assessment_id=` untuk mengurangi ukuran respons (GURU-026).

### 3.2 `POST /teacher/submissions/{id}/grade` (GURU-013)

Request tidak berubah:

```json
{
  "score": 85,
  "feedback": "Bagus",
  "is_draft": false,
  "rubric_scores": [
    { "question_id": 12, "criteria": "Soal 1", "score": 8, "max_score": 10 }
  ]
}
```

Perilaku baru:

- `rubric_scores[].score` disinkronkan ke `answers.points_awarded` per soal (analitik soal esai kini terisi).
- **Validasi baru (422):**
  - `rubric_scores.{i}.score` tidak boleh melebihi bobot soal → pesan `"Skor soal tidak boleh melebihi bobot soal (10)."`
  - `rubric_scores.{i}.question_id` harus soal dari asesmen ini.
- **Draf (`is_draft: true`)**: `is_draft_grade = true`; jika sebelumnya `status = "graded"`, status kembali ke `"submitted"` (masuk lagi ke "Menunggu Penilaian").
- **Final (`is_draft: false`)**: `status = "graded"`, `is_draft_grade = false`.
- Response `data` kini menyertakan `answers[]` terbaru.
- Skala skor **tidak diubah**: `score` tetap jumlah poin mentah, maksimal `min(100, total bobot soal)`. Rekomendasi (keputusan requirement): total bobot soal per asesmen = 100 agar sejalan dengan KKTP.

### 3.3 `GET /teacher/courses/{course}/grade-ledger` & `PUT` (GURU-003, GURU-021)

**Response baru (`students[]`):**

```json
{
  "course_id": 10,
  "course_name": "Informatika",
  "class_room_name": "7A",
  "kktp": 75,
  "components": [
    { "key": "tp_01", "label": "TP 01" },
    { "key": "quiz_cbt_1", "label": "Kuis CBT 1" }
  ],
  "students": [
    {
      "student_id": 5,
      "attendance_number": 1,
      "nisn": "0012345678",
      "name": "Andi",
      "gender": "L",
      "class_room_name": "7A",
      "components": { "tp_01": 80, "quiz_cbt_1": null },
      "component_details": {
        "tp_01": { "component_key": "tp_01", "component_label": "TP 01", "score": 80, "notes": null }
      },
      "average_score": 80,
      "predicate": "B"
    }
  ]
}
```

- `components` = `Record<string, number | null>` — sesuai tipe `TeacherGradeLedgerStudent` di FE.
- Key default backend: `quiz_cbt_1`. Key lama FE `kuis_cbt_1` **tetap diterima** saat `PUT` (otomatis dipetakan ke `quiz_cbt_1`). Sebaiknya FE memakai `components` dari response, bukan fallback hardcoded.
- **`PUT` validasi baru:** `entries.{i}.student_id` harus siswa dari course tersebut → 422 `"Siswa tidak terdaftar pada mata pelajaran/rombel ini."`

### 3.4 `GET /teacher/courses/{course}/grade-ledger/export` — **BARU** (GURU-025)

Mengunduh `.xlsx` berisi data Buku Nilai (komponen TP/Kuis/STS yang diedit guru), **bukan** data submission. Kolom: No. Absen, NISN, Nama, L/P, Rombel, setiap komponen, Nilai Rapor, Predikat, Status KKTP.

Tombol "Unduh Excel" di halaman Buku Nilai sebaiknya memakai endpoint ini (bukan `grades/export`).

### 3.5 `GET /teacher/courses/{course}/diagnostics` (GURU-010)

Setiap item `materials[]`, `assessments[]`, `troubled_modules[]` kini punya field yang dibaca FE:

| Field | Materi | Asesmen |
|---|---|---|
| `completion_percent` | % siswa menyelesaikan materi | % siswa mengumpulkan |
| `pass_rate_percent` | `null` | % ketuntasan KKTP (nilai final terbaik per siswa) |
| `average_score` | `null` | rata-rata nilai final |
| `troubled_students_count` | siswa belum menyelesaikan | belum mengumpulkan + belum tuntas |
| `reason` | mis. `"Baru 40% siswa menyelesaikan materi (target minimal 60%)."` | mis. `"Ketuntasan 55% di bawah target 70% (KKTP 75)."` |

Field lama (`completion_rate`, `passing_rate`, `submission_rate`) tetap ada. Materi draf dan nilai draf tidak dihitung.

### 3.6 `GET /teacher/assessments/{assessment}/diagnostics` (GURU-004, GURU-023)

- Penguasaan soal dihitung dari `answers.points_awarded` / `is_correct` (sebelumnya selalu 0%).
- Per soal: field baru `ungraded_count` (jawaban esai yang belum dinilai, tidak dihitung salah).
- `summary` field baru: `total_students` (audiens asesmen), `submitted_students_count`, `draft_count`, `pending_grading_count`, `passed_count`, `failed_count`.
- Submission dengan nilai draf **dikecualikan** dari rata-rata & ketuntasan.

### 3.7 `GET /teacher/courses/{course}` — `showCourse` (GURU-011, GURU-005)

Field baru/diperbaiki:

```json
{
  "students_count": 64,
  "total_students_count": 32,
  "course_classes": [
    {
      "course_id": 10,
      "class_room_id": 3,
      "class_room_name": "7A",
      "room_name": "R. 101",
      "homeroom_teacher": { "id": 9, "teacher_id": 2, "name": "Bu Sari", "employee_no": "1988...", "nip": "1988..." },
      "students_count": 32
    }
  ]
}
```

- `students_count` = total siswa seluruh rombel dalam grup (sama dengan `GET teacher/courses`). `total_students_count` = siswa course ini saja.
- `course_classes[].students_count` = `max(anggota rombel, siswa ter-enroll)` (sebelumnya bisa 0).
- `sections[].materials[].total_students_count` = jumlah siswa **audiens** materi (semua rombel di `target_classes`).
- `sections[].assessments[]` field baru: `audience_students_count`, `audience_class_room_names` (mis. `["7A","7B"]`). Gunakan ini untuk progres pengumpulan per asesmen (membantu GURU-024).
- `materials[].is_published` dan field asesmen baru (lihat 3.10) ikut dikembalikan.

### 3.8 `GET /teacher/courses/{course}/progress` (GURU-023)

Per siswa:

| Field | Arti |
|---|---|
| `submissions_count` | **Jumlah asesmen unik** yang sudah dikumpulkan (dulu: jumlah attempt) |
| `attempts_count` | **BARU** — total attempt |
| `graded_count` | Asesmen unik dengan nilai final (bukan draf) |
| `assessment_progress_percent` | **BARU** — `submissions_count / assessments_total × 100` |

`materials_total`/`assessments_total` kini memakai konten yang terlihat di rombel tersebut (termasuk konten grup multi-rombel; materi draf & asesmen belum terbit tidak dihitung).

### 3.9 `GET /teacher/grades/report` & `GET /teacher/grades/export` (GURU-012, GURU-023, GURU-005)

**Filter baru (opsional, backward-compatible):**

```
?course_ids[]=10&course_ids[]=11&class_room_ids[]=3&class_room_ids[]=4&subject_id=2
```

`course_id` / `class_room_id` tunggal tetap didukung (digabung dengan versi array).

**Perubahan baris `submissions[]`:**

- `course_id` = course **rombel siswa**; `owner_course_id` = course pemilik asesmen (beda hanya untuk konten multi-rombel). `computeScopedRecap()` di FE (filter `row.course_id === targetCourseId`) otomatis benar untuk konten grup.
- `class_room_*` = rombel siswa untuk konten grup.
- `is_draft_grade` (boolean) **BARU**.

**Agregasi:** nilai draf tidak dihitung pada `graded_count`, rata-rata, dan ketuntasan. Field baru `summary.draft_count` dan `recap_by_class[].draft_count`. `pending_grading_count` = submitted/auto_submitted yang belum punya nilai final.

Excel `grades/export`: baris draf ditulis Nilai `-` dan Ketuntasan `Draf (belum final)`.

### 3.10 Asesmen & soal — `POST /teacher/sections/{id}/assessments`, `PUT /teacher/assessments/{id}` (GURU-009, GURU-019)

**Field yang kini disimpan dan dikembalikan** (sebelumnya dibuang diam-diam):

| Field | Tipe | Default |
|---|---|---|
| `target_classes` | `string[] \| null` (nama rombel, mis. `["7A","7B"]`) | `null` |
| `show_explanation_after_submission` | boolean | `false` |
| `shuffle_questions` | boolean | `false` |
| `shuffle_options` | boolean | `false` |

Acak soal/opsi diterapkan di `GET student/assessments/{id}` (urutan deterministik per siswa).

**Penyimpanan atomik (opsional, BARU):** kirim array `questions` bersama payload asesmen. Asesmen + seluruh soal disimpan dalam **satu transaksi**, dan notifikasi "Tugas Baru" ke siswa baru dikirim **setelah** semua soal tersimpan.

```json
{
  "title": "Kuis Bab 1",
  "assessment_type": "daily_exam",
  "target_grade": 7,
  "target_classes": ["7A", "7B"],
  "is_published": true,
  "duration_minutes": 60,
  "end_at": "2026-12-10T23:59:00+07:00",
  "questions": [
    {
      "type": "multiple_choice",
      "prompt": "2 + 2 = ?",
      "points": 10,
      "explanation": "Penjumlahan dasar.",
      "options": [ { "text": "3", "is_correct": false }, { "text": "4", "is_correct": true } ]
    },
    { "id": 55, "type": "essay", "prompt": "Jelaskan ...", "points": 20 }
  ]
}
```

- Pada `PUT`, `questions[].id` yang sudah ada → di-update; tanpa `id` → dibuat baru; soal lama yang **tidak ada di array → dihapus**.
- Jika `questions` tidak dikirim, perilaku lama (endpoint soal terpisah) tetap berlaku.
- Error validasi soal dikembalikan dengan key `questions.{i}.{field}`.
- Response berisi `data.questions[].options[]` bila `questions` dikirim.

### 3.11 Soal — `POST /teacher/assessments/{id}/questions`, `PUT /teacher/questions/{id}` (GURU-009, GURU-014)

- Field baru `explanation` (string, nullable) disimpan & dikembalikan.
- **ID opsi pilihan ganda kini dipertahankan** saat edit soal. Opsi dicocokkan berdasarkan `options[].id` (opsional, **BARU**) atau urutan; hanya opsi yang benar-benar dihapus guru yang dihapus. Disarankan FE mengirim `options[].id` saat edit.
- Opsi dikembalikan berurutan menurut `id`.

### 3.12 Materi — `POST /teacher/sections/{id}/materials`, `PUT|PATCH /teacher/materials/{id}` (GURU-007, GURU-008, GURU-017)

- `is_published` (boolean, default `true`) kini **disimpan**. Materi draf (`false`) **tidak tampil** ke siswa/orang tua dan tidak dihitung di progres.
- Upload **`.docx` dan `.pptx`** kini diterima (maks. 10 MB di backend; batas FE 4 MB tetap berlaku). Isi file diverifikasi (format OOXML/ZIP). Gunakan `type: "file"`.
- **Hapus lampiran saat edit:**
  - `type: "text"` tanpa `file`/`file_path` → lampiran lama dihapus (`file_path: null`), file di storage ikut dibersihkan.
  - Atau kirim `remove_file=1` secara eksplisit.
- **Mengosongkan field:** pada `PUT`, `description`, `body`, `target_classes` yang **tidak dikirim** dianggap kosong (`null`). Proxy FE mengirim `_method=PUT`, jadi perilaku ini aktif. Pakai `PATCH` bila ingin update parsial.

### 3.13 `GET /teacher/classes` & `GET /teacher/schedules` (GURU-020, GURU-015)

`classes[]`:

```json
{
  "homeroom_teacher": { "id": 2, "nip": "198801012020012001", "employee_no": "198801012020012001", "name": "Bu Sari" },
  "courses": [
    { "id": 10, "name": "Informatika", "subject_id": 4, "subject_code": "INF", "subject_name": "Informatika",
      "subject": { "id": 4, "code": "INF", "name": "Informatika" } }
  ],
  "schedules": [ { "...": "...", "course_name": "Informatika", "class_room_name": "7A", "subject_name": "Informatika", "subject_code": "INF" } ]
}
```

- `homeroom_teacher.nip` kini terisi (dari `employee_no`).
- Alias flat `subject_code`, `subject_name`, `subject_id` pada `courses[]`.
- Setiap jadwal (di `classes` maupun `GET schedules`, `POST/PUT schedules`) punya `course_name`, `class_room_name`, `subject_name`, `subject_code`, `day_name`.

### 3.14 Jadwal Mengajar — `POST /teacher/schedules`, `PUT /teacher/schedules/{id}` (GURU-021)

- `start_time`, `end_time` wajib format `HH:MM` (atau `HH:MM:SS`, disimpan sebagai `HH:MM`).
- `end_time` harus setelah `start_time` → 422 `"Jam selesai harus setelah jam mulai."`
- `class_room_id` harus sama dengan rombel course → 422 `"Rombel harus sesuai dengan rombel mata pelajaran."`

### 3.15 Agenda Kelas — `GET|POST /teacher/classes/{classRoom}/agendas`, `PUT /teacher/agendas/{id}` (GURU-021)

- Guru hanya bisa melihat/membuat agenda pada rombel yang diajarnya (course aktif) atau rombel yang dia walikan → **403** `"Anda tidak mengajar di rombel ini."`
- `course_id` harus course yang dikelola guru dan terkait rombel tersebut → 422.
- `PUT`: `end_at` divalidasi terhadap `scheduled_at` (baru maupun tersimpan).

### 3.16 Course yang sudah dihapus (GURU-021)

Semua mutasi (`updateCourse`, `storeSection`, `storeMaterial`, `storeAssessment`, silabus, ledger, dll.) pada course `is_deleted = true` → **403**. `GET teacher/courses/{id}` untuk course terhapus tetap **404**.

### 3.17 Notifikasi & Pengingat (GURU-016, GURU-023)

- `GET /notifications` — setiap item kini punya field top-level **`href`** (diambil dari `data.href`), dipakai tombol "Buka".
- Tipe notifikasi baru untuk Guru:

| `type` | Pemicu | `data.href` |
|---|---|---|
| `submission_received` | Siswa mengumpulkan asesmen. **Digabung per asesmen** selama belum dibaca (pesan: "X dan N siswa lain mengumpulkan …"). `data.submissions_count`, `data.pending_grading_count` | `/guru/mata-pelajaran/{courseId}/asesmen/{assessmentId}/nilai/{submissionId}` (perlu dinilai) atau `.../pengumpulan` |
| `teaching_assignment` | Admin menugaskan mapel/rombel baru (`POST admin/teaching-assignments`) | `/guru/mata-pelajaran` |

- `POST /teacher/assessments/{id}/remind` tanpa `student_ids`: kini juga mengingatkan siswa yang attempt-nya masih `in_progress`, dan menjangkau semua rombel `target_classes`.
- `PATCH /teacher/assessments/{id}/publish-grades`: notifikasi hanya ke siswa (dan orang tua) yang punya **nilai final**.

### 3.18 Dashboard (GURU-023, GURU-015)

`need_grading` / `alerts.submissions_need_grading` = submission `submitted`/`auto_submitted` yang **belum punya nilai final** (score `null` atau masih draf), hanya dari course & siswa yang belum dihapus, di tahun akademik terpilih.

---

## 4. Tahun Akademik (GURU-015)

### 4.1 Filter default

`GET teacher/dashboard`, `teacher/courses`, `teacher/exams`, `teacher/classes` kini **default hanya menampilkan data Tahun Akademik aktif** (course tanpa `academic_year_id` tetap ikut). Untuk melihat arsip, kirim `?academic_year_id={id}`.

`dashboard` & `courses` mengembalikan `selected_academic_year_id`.

### 4.2 `GET /teacher/academic-years` — **BARU**

```json
{
  "data": {
    "active_academic_year_id": 3,
    "active_semester": { "id": 6, "name": "Ganjil", "semester_number": 1, "start_date": "2026-07-13", "end_date": "2026-12-19", "is_active": true },
    "academic_years": [
      {
        "id": 3, "name": "2026/2027", "start_year": 2026, "is_active": true, "courses_count": 4,
        "semesters": [ { "id": 6, "name": "Ganjil", "semester_number": 1, "start_date": "...", "end_date": "...", "is_active": true } ]
      }
    ]
  }
}
```

---

## 5. Riwayat Aktivitas Guru (GURU-022)

### 5.1 `GET /teacher/activities` — **BARU**

Query opsional: `module` (`auth|user_management|master_data|student_update|learning|assessment|exam|report`), `date_from`, `date_to` (YYYY-MM-DD), `per_page` (1–100, default 25), `page`.

```json
{
  "data": [
    {
      "id": 120, "event": "grade_ledger_saved", "module": "assessment", "module_label": "Asesmen & Nilai",
      "status": "success", "status_label": "Berhasil",
      "description": "Menyimpan buku nilai course Informatika",
      "entity_type": "Course", "entity_id": 10, "occurred_at": "2026-11-30T10:15:00+07:00"
    }
  ],
  "meta": { "current_page": 1, "last_page": 3, "per_page": 25, "total": 61 }
}
```

### 5.2 Audit log

Aksi `TeacherFeatureController` (silabus/CP, ATP, jadwal + ekspor, agenda, simpan & ekspor buku nilai, publikasi nilai, pengingat) kini tercatat di Laporan Aktivitas Admin.

---

## 6. Dampak ke portal Siswa & Orang Tua

### 6.1 Privasi nilai (GURU-006)

Nilai disembunyikan dari siswa & orang tua jika **draf** (`is_draft_grade`) **atau** guru **belum mempublikasikan** nilai asesmen (`grades_published = false`).

Endpoint terdampak: `GET student/submissions`, `GET student/submissions/{id}`, `GET student/grades/report`, `GET student/activities`, `GET parent/dashboard`.

Saat tersembunyi:

| Field | Nilai |
|---|---|
| `score`, `feedback`, `is_passed` | `null` |
| `kktp_status` | `"menunggu_publikasi"` (sudah dinilai, belum dipublikasi) atau `"belum_dinilai"` |
| `status` | `"graded"` ditampilkan sebagai `"submitted"` |
| `answers[].is_correct`, `answers[].points_awarded` | `null` |
| `grade_visible` | `false` (**field baru**) |
| `grades_published` | boolean (**field baru**, kecuali `parent/dashboard`) |

**Untuk FE Siswa/Orang Tua:** tampilkan pesan seperti "Nilai belum dipublikasikan guru" bila `grade_visible === false`.

**Untuk FE Guru:** teks di halaman Grading "Nilai final tampil di dashboard siswa dan orang tua setelah disimpan" perlu diubah menjadi "…setelah nilai dipublikasikan". Tombol "Publikasikan Nilai" di Analisis Hasil kini wajib dipakai, **termasuk untuk kuis yang dinilai otomatis**.

> Migrasi backfill menandai asesmen yang **sudah** punya nilai final sebagai `grades_published = true`, supaya nilai lama yang sudah pernah dilihat siswa tidak tiba-tiba hilang. Asesmen baru mengikuti alur publikasi.

### 6.2 Konten multi-rombel (GURU-005)

- `GET student/courses/{id}`: `sections` kini berisi section milik course sendiri **ditambah** section course rombel saudara (mapel/guru/tahun/tingkat sama) yang materinya/asesmennya menargetkan rombel siswa.
- Aturan `target_classes` (materi & asesmen), dibandingkan dengan nama rombel (awalan "Kelas " diabaikan, tidak case-sensitive):
  - **kosong / `null`** → hanya rombel pemilik course (perilaku lama).
  - berisi nama rombel → hanya rombel yang tercantum (termasuk rombel pemilik, jika tercantum).
- Akses `materials/{id}/complete`, `materials/{id}/file`, `assessments/{id}`, `submit`, `draft` mengikuti aturan yang sama.
- Progres materi siswa & orang tua menghitung materi grup & mengabaikan materi draf.

**Untuk FE Guru:** **selalu kirim `target_classes`** saat membuat/mengedit materi & asesmen (default: semua rombel yang dicentang). Asesmen lama dibuat sebelum perbaikan ini (tanpa `target_classes`) hanya tampil di rombel pemilik sampai disimpan ulang dengan `target_classes`.

---

## 7. Daftar pekerjaan Frontend

### 7.1 Wajib (agar fitur berjalan benar)

| # | Temuan | File FE | Tindakan |
|---|---|---|---|
| 1 | GURU-018 | `editors.tsx` L529–531 | Jangan hardcode `passing_score: null`, `allow_late_submission: false`, `late_penalty_per_day: 0`. Kirim nilai dari `initial`/form (dan sediakan input-nya). Backend tidak bisa membedakan "sengaja dikosongkan" dari "default". |
| 2 | GURU-012 | `account-screens.tsx` L40 | Samakan pemetaan Tugas/Kuis dengan `teacher-api.ts` (`Tugas → practice`, `Kuis → daily_exam`). |
| 3 | GURU-012 | `account-screens.tsx` L44–57 | Saat ekspor multi-rombel, kirim `subject_id` + `course_ids[]` / `class_room_ids[]` (filter array kini didukung). |
| 4 | GURU-006 | `assessment-results.tsx` L269 + portal siswa/ortu | Ubah teks bantuan; tangani `grade_visible === false` & `kktp_status === "menunggu_publikasi"`. |
| 5 | GURU-005 | `editors.tsx` | Pastikan `target_classes` selalu terkirim (materi sudah; asesmen sudah di payload). |
| 6 | GURU-003 | `classes.tsx` L410–416 | Hapus fallback key `kuis_cbt_1` atau ganti ke `quiz_cbt_1` (backend tetap menerima alias). |
| 7 | GURU-017 | `editors.tsx` | Tidak wajib, tapi bila suatu saat mengirim update parsial lewat `PUT`, ganti ke `PATCH`. |

### 7.2 Disarankan (memanfaatkan endpoint/field baru)

| Temuan | Tindakan |
|---|---|
| GURU-019 | Gunakan `questions[]` pada `POST/PUT` asesmen agar simpan atomik (hindari asesmen terbit dengan soal parsial). |
| GURU-014 | Kirim `options[].id` saat edit soal pilihan ganda. |
| GURU-025 | Tombol Excel di Buku Nilai → `GET teacher/courses/{id}/grade-ledger/export`. Hubungkan UI CP/ATP (`courses/{id}/syllabus`, `learning-objectives`), Jadwal Mengajar (`schedules` + `schedules/export`), dan Edit Agenda (`PUT agendas/{id}`). |
| GURU-015 | Tambah pemilih periode memakai `GET teacher/academic-years` + `?academic_year_id=`. |
| GURU-022 | Halaman riwayat aktivitas guru memakai `GET teacher/activities`. |
| GURU-010 | Panel Modul Bermasalah: kini cukup membaca `completion_percent`/`pass_rate_percent`/`reason` (sudah sesuai tipe). |
| GURU-023 | Progres tugas siswa: pakai `assessment_progress_percent` / `submissions_count` (unik). |

### 7.3 Murni frontend (tidak berubah oleh backend)

| Temuan | Ringkasan |
|---|---|
| GURU-024 | (1) Reload `courseDetails` setelah "Tutup asesmen" di Dashboard. (2) `SubjectSummary`/`AssessmentList`: gunakan `audience_students_count` / `audience_class_room_names` per asesmen, bukan total semua rombel. |
| GURU-026 | N+1 `courses/{id}` di Dashboard; `submissions` tanpa `?assessment_id=`; tombol unduh/fullscreen lampiran disabled; toggle acak palsu pada Tugas; teks "Berkas belum diunggah ke server"; sort/pagination statis; placeholder pencarian salah; status Tuntas/Remedial hanya cek submission pertama. |

---

## 8. Catatan deploy

Backend menambah 2 migrasi (dijalankan oleh tim backend di Wasmer):

1. `2026_11_30_000000_add_teacher_audit_fix_columns` — `materials.is_published`, `assessments.target_classes / show_explanation_after_submission / shuffle_questions / shuffle_options`, `questions.explanation`.
2. `2026_11_30_000001_backfill_grades_published_for_existing_results` — menandai asesmen yang sudah punya nilai final sebagai dipublikasikan.

Sebelum migrasi dijalankan, API tetap berjalan: field baru di atas diabaikan sementara (tidak error), dan materi dianggap terbit semua. Namun penyembunyian nilai (GURU-006) langsung aktif setelah deploy, jadi migrasi backfill perlu dijalankan segera setelah deploy agar nilai lama siswa tidak tersembunyi sementara.
