# Handoff Backend → Frontend — Audit "UI Ada, Endpoint Belum Ada"

**Untuk:** Tim Frontend (Next.js)
**Tanggal:** 1 Desember 2026
**Sumber:** Audit frontend bagian 2, "Tampilan Sudah Ada di Frontend, Tetapi Tidak Ada Endpoint / Dukungannya di Backend Terbaru" (8 temuan)
**Base URL:** `NEXT_PUBLIC_API_URL` (mis. `https://lms-smp-backend.wasmer.app/api`)

Setiap temuan sudah dicek ke kode backend dan frontend. **Kedelapan temuan valid.** Untuk #1–#6, backend sekarang menyediakan endpoint/field yang dibutuhkan UI. Dokumen ini menjelaskan kontraknya dan perubahan apa yang perlu dilakukan di frontend.

> **Prasyarat deploy:** ada **1 migration baru** (`2026_12_01_000000_add_capacity_to_class_rooms_table`). Sebelum migration dijalankan, `capacity` diabaikan dengan aman (selalu `null`).

---

## 1. Ringkasan

| # | Fitur | Status backend | Perlu perubahan FE? |
|---|---|---|---|
| 1 | Orang Tua: simpan nomor WhatsApp | ✅ `PUT /parent/profile` | ❌ Tidak (kontrak sama dengan yang sudah dipakai FE) |
| 2 | Admin: impor guru | ✅ `POST /admin/teachers/import` | ⚠️ Ya, sambungkan tombol impor |
| 3 | Admin: proses kenaikan kelas | ✅ `POST /admin/academic-years/{id}/promote` | ⚠️ Ya, sambungkan tombol + tampilkan pratinjau |
| 4a | Admin: jenis kelamin siswa | ✅ `gender` diterima & dikembalikan | ⚠️ Ya, kirim & baca `gender` |
| 4b | Admin: kapasitas rombel | ✅ `class_rooms.capacity` + validasi penuh | ⚠️ Ya, baca `capacity` |
| 5 | Admin: orang tua (hubungan, email, multi-anak, sedang login, Terkunci) | ✅ Semua field + endpoint kunci akun | ⚠️ Ya, kirim field baru & sambungkan tombol |
| 6 | Admin: ringkasan Laporan Nilai | ✅ `course_summaries` + `teacher_employee_no` | ⚠️ Ya, ganti kolom `—` |
| 7 | Guru: ekspor CSV | — Bukan bug | ❌ Ekspor di browser sudah berfungsi |
| 8 | Siswa: PDF hasil kuis | — Bukan bug | ❌ `window.print()` sudah berfungsi |

**Tidak ada perubahan yang *breaking*.** Semua field baru bersifat tambahan/opsional; FE lama tetap berjalan.

---

## 2. #1 — Nomor WhatsApp orang tua ✅ (tanpa perubahan FE)

```
PUT /api/parent/profile        (PATCH juga diterima; role parent)
Body: { "phone": "081234567890" }  |  { "phone": null }   → hapus nomor
```
- Key `phone` wajib ada. Karakter selain angka dihapus, panjang 8–15 digit.
- `200` → `{ data: <parent profile>, message: "Nomor WhatsApp / HP berhasil disimpan." }`
- `422` → `errors.phone[0] = "Nomor WhatsApp / HP harus terdiri dari 8–15 angka."`. Ini cocok dengan `parent-phone-card.tsx`.
- Nilai baru terbaca di `GET auth/me` → `user.parent_profile.phone`.

---

## 3. #2 — Impor guru

```
POST /api/admin/teachers/import      multipart/form-data, field "file"
File: .csv (pemisah "," atau ";" terdeteksi otomatis) atau .xlsx, maks 10 MB
```
| Kolom header | Wajib | Alias yang diterima |
|---|---|---|
| `nama` | ✅ | `name`, `nama_guru`, `nama_lengkap` |
| `nip` | ✅ unik, jadi username login | `employee_no`, `nip_guru`, `nomor_induk` |
| `email` | ✅ unik | `alamat_email`, `e_mail` |
| `telepon` | — | `phone`, `no_hp`, `no_telepon`, `nomor_hp`, `hp`, `whatsapp` |

- **All-or-nothing:** satu baris salah → tidak ada data yang disimpan.
- Password awal = NIP (jika ≥ 8 karakter), selain itu `GuruDev!2026`. Guru wajib mengganti password saat login pertama.
- `201` → `{ message: "Impor berhasil.", imported: 12 }`
- `422` → `{ message: "Impor dibatalkan; tidak ada data yang disimpan.", failures: [{ row: 3, errors: ["NIP sudah terdaftar", "format email tidak valid"] }] }` (`row` = nomor baris di file, header = baris 1)

**FE (`pengguna/guru/page.tsx`, ±baris 208):** ganti pesan "Impor data guru belum tersedia saat ini." dengan upload `FormData` ke `admin/teachers/import`. Tampilkan `failures` per baris, lalu muat ulang daftar guru. `accept` boleh ditambah `.xlsx`.

> Impor siswa (`POST /admin/students/import`) kini juga membaca kolom opsional **`jenis_kelamin`** (`L`/`P`/`Laki-laki`/`Perempuan`) dan menolak baris yang membuat rombel melebihi kapasitas.

---

## 4. #3 — Proses kenaikan kelas

```
POST /api/admin/academic-years/{id}/promote
Body: { "dry_run": true }    // default true = hanya pratinjau, tidak menyimpan
      { "dry_run": false }   // eksekusi
```
**Aturan:**
- Tahun ajaran **harus sudah aktif** (aktifkan dulu via `.../activate`). Jika belum → `422`.
- Tingkat tujuan mengikuti aturan angkatan yang sudah ada: `7 + start_year − cohort_year`.
- Rombel tujuan = rombel di tahun ajaran tersebut dengan tingkat tujuan dan **akhiran paralel yang sama**: `VII A → VIII A`, `7B → 8B`, `Kelas 8 C → Kelas 9 C`, `VIII Unggulan → IX Unggulan`.
- Siswa yang sudah berada di rombel yang benar tidak diubah (`already_placed`).
- Siswa yang melewati kelas 9 dihitung `graduated`. Status lulus sudah diatur saat tahun ajaran diaktifkan.
- Siswa yang tidak punya padanan unik, tidak punya rombel asal, atau rombel tujuannya penuh masuk `unmatched` beserta alasannya. Mereka tetap bisa memilih rombel sendiri (alur update kelas siswa) atau diedit admin.
- Eksekusi memperbarui `students.class_room_id` + `student_class_histories` dan dicatat di audit log.

**Respons:**
```json
{
  "data": {
    "dry_run": true,
    "academic_year": { "id": 3, "name": "2027/2028", "is_active": true },
    "summary": { "promoted": 180, "already_placed": 12, "graduated": 95, "unmatched": 4 },
    "promoted":  [{ "student_id": 1, "name": "…", "nisn": "…", "from_class": "VII A", "expected_grade": 8, "to_class_id": 21, "to_class": "VIII A" }],
    "unmatched": [{ "student_id": 9, "name": "…", "nisn": "…", "from_class": "VII E", "expected_grade": 8, "reason": "Tidak ada rombel kelas 8 yang paralel dengan VII E di tahun ajaran 2027/2028." }]
  },
  "message": "Pratinjau kenaikan kelas: 180 siswa akan dipindahkan."
}
```
**FE (`master-data/tahun-ajaran/page.tsx`, ±baris 321):** tombol "Proses Kenaikan Kelas" → panggil `dry_run: true`, tampilkan ringkasan + daftar `unmatched` di modal konfirmasi → tombol "Proses" memanggil `dry_run: false`.

---

## 5. #4a — Jenis kelamin siswa

| Endpoint | `gender` |
|---|---|
| `POST /admin/students` | opsional: `"L"` \| `"P"` \| `null` |
| `PUT /admin/students/{id}` | opsional. **Tidak dikirim = nilai lama tetap** |
| `GET /admin/students` | dikembalikan: `"L"` \| `"P"` \| `null` (data lama) |

Backend juga menerima `"Laki-laki"`/`"Perempuan"` dan menyimpannya sebagai `L`/`P`. Nilai lain → `422 errors.gender`.

**FE (`pengguna/siswa/page.tsx`):**
1. Payload create/update (±baris 258–266): tambahkan `gender: form.gender === "Perempuan" ? "P" : form.gender === "Laki-laki" ? "L" : null`.
2. Mapping API (±baris 131, saat ini hardcode `"—"`): `gender: item.gender === "L" ? "Laki-laki" : item.gender === "P" ? "Perempuan" : "—"`.
3. Saat edit siswa lama dengan `gender: null`, jangan isi form dengan `"—"`.

---

## 6. #4b — Kapasitas rombel

- `GET /admin/classes` kini mengembalikan `capacity` (`null` = tanpa batas) dan **`active_students_count`** (siswa yang tidak terhapus; `students_count` tetap ada seperti sebelumnya).
- `POST/PUT /admin/classes` menerima `capacity` opsional (1–100, `null` = tanpa batas). Saat update, kapasitas tidak boleh lebih kecil dari jumlah siswa aktif → `422 errors.capacity`.
- Rombel penuh ditolak saat:
  - admin tambah/ubah siswa → `422 errors.class_room_id[0] = "Rombel VIII A sudah penuh (kapasitas 32 siswa)."`
  - siswa memilih rombel sendiri (`PUT student/profile/class`) → `422 message`
  - impor siswa → baris gagal
  - proses kenaikan kelas → siswa masuk `unmatched`

**FE:**
- `pengguna/siswa/page.tsx` (±baris 143, saat ini `capacity: null`): pakai `capacity` dari API dan `filled: active_students_count`. Badge "Kapasitas x/y (Penuh/Sisa n kursi)" akan langsung berfungsi.
- Tambahkan input "Kapasitas" di form Rombel (master data) bila diinginkan.

---

## 7. #5 — Manajemen orang tua & status "Terkunci"

### 7.1 Field baru di `POST/PUT /admin/parents`
| Field | Keterangan |
|---|---|
| `student_id` | **Anak utama**, wajib, unik. NISN-nya tetap dipakai sebagai username login orang tua |
| `student_ids[]` | Opsional: **semua anak tertaut** (multi-child, maks 10). Anak utama otomatis ikut. Saat `PUT`, tidak dikirim = tetap |
| `relation` | Opsional: `"Ayah Kandung"` \| `"Ibu Kandung"` \| `"Wali Murid"` (alias `ayah`/`ibu`/`wali` diterima). Saat `PUT`, tidak dikirim = tetap |
| `email` | Opsional, unik, disimpan di akun user (`user.email`). `""`/`null` mengosongkan. Saat `PUT`, tidak dikirim = tetap |
| `phone`, `address`, `name` | Sama seperti sebelumnya |

Error: `errors.student_id` ("Siswa ini sudah menjadi anak utama dari akun orang tua lain."), `errors.relation`, `errors.email` ("Email sudah dipakai akun lain."), `errors["student_ids.0"]`.

### 7.2 Respons `GET /admin/parents` (juga respons POST/PUT)
```json
{
  "id": 3, "phone": "0812…", "address": "…", "student_id": 7,
  "user": { "id": 12, "name": "Budi", "email": "budi@mail.com", "is_active": true, "must_change_password": false },
  "student":  { "id": 7, "nisn": "…", "user": { "name": "…" }, "class_room": { "name": "VIII A" } },
  "students": [ { "id": 7, "...": "..." }, { "id": 9, "...": "..." } ],
  "relation": "Ayah Kandung",
  "student_ids": [7, 9],
  "children_count": 2,
  "additional_children_count": 1,
  "is_locked": false,
  "is_logged_in": true,
  "last_login_at": "2026-12-01T08:10:00+07:00",
  "last_activity_at": "2026-12-01T09:42:00+07:00"
}
```
**FE (`pengguna/orang-tua/page.tsx`):**
- Payload (±baris 197): tambahkan `relation: form.relation`, `email: form.email || null`, dan `student_ids: [...]` dari fitur "+ Tautkan Anak / Siswa Lain".
- Mapping (±baris 121–135): `additionalChildren: item.additional_children_count ?? 0`. `is_logged_in`, `last_login_at`, dan `last_activity_at` sekarang dikirim backend, jadi fallback ke `audit-logs?per_page=100` tidak diperlukan lagi.
- Modal edit (±baris 267): isi `relation` dari `selected.relation`, jangan hardcode `"Ayah Kandung"`.
- `GET /admin/teachers` juga kini mengembalikan `is_logged_in`, `last_login_at`, dan `last_activity_at`.

### 7.3 Dashboard orang tua multi-anak
`GET /parent/dashboard?student_id=9` (opsional; default anak utama; anak yang tidak tertaut → `403`). Respons menambah:
```json
"children": [
  { "id": 7, "name": "…", "nisn": "…", "class_room": { "id": 2, "name": "VIII A" }, "relation": "Ayah Kandung", "is_primary": true,  "is_selected": true },
  { "id": 9, "name": "…", "nisn": "…", "class_room": { "id": 5, "name": "VII B" },  "relation": "Ayah Kandung", "is_primary": false, "is_selected": false }
]
```
FE dapat menampilkan pemilih anak jika `children.length > 1`.

### 7.4 Status "Terkunci"
"Terkunci" = `user.is_active === false`. FE sudah memetakan ini ke kategori "Terkunci" di daftar Siswa, Guru, dan Orang Tua.

```
PUT /api/admin/users/{user_id}/lock      Body: { "locked": true }   → kunci
                                          Body: { "locked": false }  → buka kunci
```
- `user_id` = `item.user.id` (bukan id siswa/guru/orang tua).
- Mengunci akun menolak login dan **mencabut semua sesi aktif**. Akun admin tidak bisa dikunci (`422`).
- **Reset password** (`POST /admin/{students|teachers|parents}/{id}/reset-password`) kini **juga membuka kunci**, sesuai tombol "Buka Kunci" di daftar siswa yang membuka modal reset.
- Ringkasan `GET /admin/students` menambah `summary.locked_students`.

**FE:** label status boleh diganti dari "Nonaktif" ke "Terkunci" (`item.user.is_active === false`). Tambahkan aksi "Kunci akun" bila diinginkan.

---

## 8. #6 — Ringkasan Laporan Nilai per Mapel

`GET /api/admin/grades/report` menambah (filter yang sama berlaku):
- `submissions[].teacher_employee_no` → NIP guru
- `course_summaries[]` → satu baris per course (mapel × rombel):

```json
{
  "course_id": 14, "course_name": "Matematika VIII A",
  "subject_id": 2, "subject_name": "Matematika",
  "class_room_id": 5, "class_room_name": "VIII A", "grade_level": 8,
  "academic_year_id": 3, "academic_year_name": "2026/2027",
  "teacher_id": 4, "teacher_name": "Sri Wahyuni", "teacher_employee_no": "198701012010012001",
  "modules_count": 12,
  "assessments_count": 6,
  "active_assessments_count": 2,
  "students_count": 32,
  "average_progress_percent": 64.5
}
```
- `modules_count` = materi (modul) yang **dipublikasikan** dan terlihat di rombel tersebut, termasuk materi multi-rombel.
- `active_assessments_count` = asesmen terpublikasi yang sedang dalam jadwal (`start_at ≤ sekarang ≤ end_at`, atau tanpa batas).
- `average_progress_percent` = rata-rata % materi selesai per siswa; `null` jika belum ada siswa/materi.

**FE (`laporan/nilai/page.tsx`, ±baris 268):** kolom Modul, Asesmen Aktif, Rata-rata Progres, dan sub-teks NIP bisa diambil dari `course_summaries`. Cocokkan dengan baris tabel via `subject_name` + `class_room_name` (atau `course_id`).

---

## 9. #7 & #8 — Tidak perlu tindakan
Ekspor CSV guru (kelas, materi, per asesmen) dan "Unduh Lembar Hasil (PDF)" siswa sudah berfungsi di browser. Backend tetap menyediakan ekspor `.xlsx` resmi (rekap nilai mapel & buku nilai). Endpoint server baru hanya diperlukan jika ada kebutuhan format resmi atau data besar.

---

## 10. File backend yang berubah

| File | Perubahan |
|---|---|
| `routes/api.php` | `parent/profile`, `admin/teachers/import`, `admin/academic-years/{id}/promote`, `admin/users/{user}/lock` |
| `app/Http/Controllers/Api/ParentController.php` | `updateProfile()`; dashboard multi-anak (`children`, `?student_id=`) |
| `app/Http/Controllers/Api/AdminController.php` | `gender`; parent `relation`/`email`/`student_ids`; `is_logged_in` guru & orang tua; `setUserLock()`; reset password membuka kunci; `importTeachers()`; `promote()`; `capacity`; `course_summaries` |
| `app/Http/Controllers/Api/StudentController.php` | Validasi rombel penuh saat siswa memilih rombel |
| `app/Services/LoginActivityService.php` | **Baru**: indikator login dipakai bersama |
| `app/Services/ClassPromotionService.php` | **Baru**: logika kenaikan kelas |
| `app/Services/GradeReportService.php` | `courseSummaries()`, `teacher_employee_no` |
| `app/Imports/TeachersImport.php` | **Baru**: impor guru CSV/XLSX |
| `app/Imports/StudentsImport.php` | Kolom `jenis_kelamin`, cek kapasitas |
| `app/Models/ClassRoom.php`, `app/Models/ParentProfile.php` | `capacity`; pivot `relationship` |
| `database/migrations/2026_12_01_000000_add_capacity_to_class_rooms_table.php` | **Baru**: `class_rooms.capacity` |
| `docs/API_CONTRACT.md` | Kontrak diperbarui |
