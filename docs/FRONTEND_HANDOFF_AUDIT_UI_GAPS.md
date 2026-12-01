# Handoff Backend → Frontend — Audit "UI Ada, Endpoint Belum Ada"

**Untuk:** Tim Frontend (Next.js)
**Tanggal:** 1 Desember 2026
**Sumber:** Audit frontend bagian 2, "Tampilan Sudah Ada di Frontend, Tetapi Tidak Ada Endpoint / Dukungannya di Backend Terbaru" (8 temuan)
**Base URL:** `NEXT_PUBLIC_API_URL` (mis. `https://lms-smp-backend.wasmer.app/api`)

Setiap temuan sudah dicek ke kode backend (`routes/api.php`, controller, model, migration) dan ke kode frontend. **Kedelapan temuan valid.** Dokumen ini menjelaskan apa yang sudah diperbaiki di backend, apa yang perlu diubah di frontend, dan apa yang masih menunggu keputusan produk.

---

## 1. Ringkasan

| # | Fitur | Kategori | Status |
|---|---|---|---|
| 1 | Orang Tua: simpan nomor WhatsApp | Backend (regresi) | ✅ **Selesai di backend.** FE tidak perlu diubah |
| 2 | Admin: impor CSV guru | Requirement/Design | ⏸️ Belum dibuat. UI sudah menampilkan "belum tersedia", jadi aman |
| 3 | Admin: proses kenaikan kelas | Requirement/Design | ⏸️ Belum dibuat. UI sudah menampilkan "belum tersedia", jadi aman |
| 4a | Admin: jenis kelamin siswa | Integrasi | ✅ **Backend siap.** ⚠️ **FE wajib mengirim & membaca `gender`** |
| 4b | Admin: badge kapasitas rombel | Requirement/Design | ⏸️ Kolom `capacity` belum ada. Tampilan `…/—` sudah benar untuk sekarang |
| 5 | Admin: orang tua (hubungan, email, multi-anak, sedang login, Terkunci) | Backend + Design | ⏸️ Belum dibuat. Menunggu keputusan desain (lihat §4) |
| 6 | Admin: kolom ringkasan Laporan Nilai | Backend | ⏸️ Belum dibuat. Kolom tetap `—` |
| 7 | Guru: ekspor CSV (kelas, materi, per asesmen) | Bukan bug | ✔️ Ekspor di browser sudah berfungsi. Endpoint backend opsional |
| 8 | Siswa: unduh PDF hasil kuis | Bukan bug | ✔️ `window.print()` sudah berfungsi. Endpoint backend opsional |

**Tidak ada perubahan yang *breaking*.** Semua tambahan bersifat opsional dan kompatibel dengan frontend yang sekarang.

---

## 2. ✅ #1 — `PUT /api/parent/profile` (nomor WhatsApp orang tua)

**Masalah:** `parent-phone-card.tsx` → `app/api/parent/profile/route.ts` memanggil `PUT parent/profile`, tetapi backend hanya punya `GET parent/dashboard`, sehingga tombol simpan selalu gagal (404).

**Perbaikan backend:** endpoint ini ditambahkan lagi. Kontraknya sama dengan yang sudah dipakai FE, **jadi tidak ada perubahan di frontend.**

```
PUT   /api/parent/profile      (PATCH juga diterima)
Auth: Bearer token, role = parent, password sudah diganti (middleware force.password)
Body: { "phone": "081234567890" }   // atau { "phone": null } untuk menghapus
```

| Aturan | Perilaku |
|---|---|
| Key `phone` | **Wajib dikirim** (boleh `null`) |
| Normalisasi | Semua karakter selain angka dihapus (`"0812-3456 7890"` → `"081234567890"`). String kosong dianggap `null` |
| Validasi | 8–15 digit |
| Field lain | Diabaikan. Nama, alamat, dan anak yang ditautkan tetap dikelola admin |

**Respons 200**
```json
{
  "data": { "id": 3, "user_id": 12, "student_id": 7, "phone": "081234567890", "address": null, "is_deleted": false, ... },
  "message": "Nomor WhatsApp / HP berhasil disimpan."
}
```
Jika nomor dihapus, `message` menjadi `"Nomor WhatsApp / HP berhasil dihapus."`.

**Respons 422**
```json
{ "message": "...", "errors": { "phone": ["Nomor WhatsApp / HP harus terdiri dari 8–15 angka."] } }
```
Ini cocok dengan `cause.fieldErrors?.phone?.[0]` di `parent-phone-card.tsx`.

Setelah `router.refresh()`, nilai baru terbaca dari `GET /api/auth/me` → `parent_profile.phone` (sudah ada sebelumnya).

---

## 3. ⚠️ #4a — Jenis kelamin siswa (`gender`)

**Masalah:** kolom `students.gender` sudah ada dan sudah dipakai oleh fitur guru (buku nilai, daftar submission), tetapi:
- Backend: `POST/PUT /admin/students` tidak menerima `gender`. **Sudah diperbaiki.**
- Frontend: `pengguna/siswa/page.tsx` mewajibkan radio Jenis Kelamin, tetapi nilainya **tidak dimasukkan ke payload**, dan saat memetakan data dari API nilainya di-*hardcode* `gender: "—"` (sekitar baris 131). **Perlu diperbaiki di FE.**

### Kontrak backend (baru)

| Endpoint | Field `gender` |
|---|---|
| `POST /api/admin/students` | opsional, `"L"` \| `"P"` \| `null` |
| `PUT /api/admin/students/{id}` | opsional, `"L"` \| `"P"` \| `null`. **Jika tidak dikirim, nilai lama tidak berubah** |

- Format simpan **kanonik: `"L"` / `"P"`**, sama dengan yang dibaca fitur guru dan ekspor buku nilai.
- Backend juga menerima label UI `"Laki-laki"` / `"Perempuan"` (huruf besar/kecil bebas) dan otomatis mengubahnya ke `L`/`P`. Jadi FE boleh mengirim nilai radio apa adanya.
- Nilai lain → 422 `errors.gender: ["Jenis kelamin harus L (Laki-laki) atau P (Perempuan)."]`
- `GET /api/admin/students` sudah mengembalikan `gender` pada setiap item (`"L"`, `"P"`, atau `null` untuk data lama).

### Yang perlu diubah FE (`app/admin/pengguna/siswa/page.tsx`)

1. **Kirim `gender`** di payload create/update (sekitar baris 258–266, bersama `birth_date`/`cohort_year`):
   ```ts
   gender: form.gender === "Perempuan" ? "P" : form.gender === "Laki-laki" ? "L" : null,
   ```
   (atau kirim `form.gender` langsung, karena backend menormalisasi)
2. **Baca `gender` dari API** saat memetakan item (ganti `gender: "—"` di sekitar baris 131):
   ```ts
   gender: item.gender === "L" ? "Laki-laki" : item.gender === "P" ? "Perempuan" : "—",
   ```
3. Saat membuka modal edit untuk siswa lama yang `gender`-nya `null`, jangan isi `form.gender` dengan `"—"`. Kosongkan agar validasi "Pilih jenis kelamin." muncul, atau gunakan default `"Laki-laki"`.
4. Tambahkan `gender?: "L" | "P" | null` ke tipe respons siswa admin (`lib/api.ts` / tipe lokal halaman).

> Impor XLSX siswa (`POST /admin/students/import`) **belum** membaca kolom jenis kelamin. Siswa hasil impor akan bernilai `gender: null` sampai diedit.

---

## 4. ⏸️ Belum dibuat — menunggu keputusan

UI berikut **tetap seperti sekarang** (tombol "belum tersedia" / nilai `—`) sampai backend menyediakannya. Kami membutuhkan keputusan dari tim produk/FE untuk poin-poin ini:

### #5 Manajemen Orang Tua
Kondisi backend saat ini:
- `POST/PUT /admin/parents` menerima: `name`, `student_id` (**unik**: satu anak = satu akun orang tua), `phone`, `address`.
- `relation` (hubungan dengan siswa) **belum ada kolomnya**.
- `email` tidak disimpan. Login orang tua memakai NISN anak sebagai username, jadi **satu akun = satu anak**.
- Multi-anak: tabel pivot `parent.students()` sudah ada, tetapi `GET /parent/dashboard` hanya membaca satu `student`, dan username login terikat ke NISN satu anak. Butuh desain ulang login dan dashboard sebelum bisa dibuat.
- `is_logged_in` / `last_login_at` sejauh ini hanya ada di `GET /admin/students`. Menambahkannya ke `GET /admin/parents` (dan guru) bisa dikerjakan cepat jika diminta.
- Status **"Terkunci"** belum ada di backend sama sekali (tidak ada lockout akun, hanya *throttle* login per menit). **Sementara ini sembunyikan filter "Terkunci"** di daftar Siswa, Guru, dan Orang Tua, atau tandai sebagai "segera".

Pertanyaan untuk FE/produk:
1. Apakah satu akun orang tua memang harus bisa memegang beberapa anak? Jika ya, username login apa yang dipakai (email? nomor HP?), dan bagaimana dashboard memilih anak?
2. Nilai `relation` yang diizinkan: `ayah` / `ibu` / `wali`?
3. Definisi "Terkunci": dikunci admin secara manual, atau otomatis setelah N kali gagal login?

### #6 Ringkasan Laporan Nilai per Mapel
`GET /admin/grades/report` belum mengembalikan `modules_count`, `active_assessments_count`, `average_progress`, maupun `teacher.employee_no`. Ini bisa ditambahkan tanpa perubahan skema. Mohon konfirmasi nama field yang diharapkan FE sebelum kami kerjakan.

### #2 Impor guru, #3 Kenaikan kelas, #4b Kapasitas rombel
Ketiganya adalah fitur baru. #3 (memindahkan siswa ke rombel tingkat berikutnya, meluluskan kelas 9, mencatat `class_histories`) dan #4b (kolom `class_rooms.capacity` + migration) membutuhkan spesifikasi lebih dulu.

### #7 Ekspor CSV guru & #8 PDF hasil kuis siswa
**Tidak perlu tindakan.** Keduanya sudah berfungsi di sisi browser. Backend hanya menyediakan ekspor `.xlsx` resmi (rekap nilai mapel & buku nilai). Endpoint server baru hanya diperlukan jika ada kebutuhan format resmi atau data besar.

---

## 5. File backend yang berubah

| File | Perubahan |
|---|---|
| `routes/api.php` | Grup `parent/*`: `GET dashboard` + **baru** `PUT/PATCH profile` |
| `app/Http/Controllers/Api/ParentController.php` | **Baru** `updateProfile()` |
| `app/Http/Controllers/Api/AdminController.php` | `students()` & `student()` menerima `gender` (+ normalisasi label → `L`/`P`) |
| `docs/API_CONTRACT.md` | Kontrak `admin/students` & `parent/profile` diperbarui |

Tidak ada migration baru. Kolom `parents.phone` dan `students.gender` sudah ada di database.
