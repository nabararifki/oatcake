# Runbook Pembaruan Produksi OATCAKE (`v1.0.0` / `v1.0.0-rc` $\rightarrow$ `v1.1.0`)

Dokumen ini adalah panduan operasional *end-to-end* untuk memperbarui aplikasi **OATCAKE** pada server produksi **VPS Hetzner (openSUSE Leap 16.0)** di direktori `/srv/www/oatcake` dari versi **`v1.0.0` / `v1.0.0-rc`** ke **`v1.1.0`**.

Lingkungan produksi menjalankan arsitektur *co-hosting* bersama aplikasi **Niham** (`https://niham.zonabara.com`) dengan isolasi penuh pada Nginx, PHP 8.4 FPM (`/run/php-fpm/oatcake.sock`), PostgreSQL 18 (`oatcake_db`), dan Systemd (`oatcake-queue.service` & `oatcake-scheduler.timer`) di bawah user **`wwwrun:www`**. Seluruh prosedur di bawah ini dirancang agar **Niham mengalami 0 detik *downtime***.

> [!CAUTION]
> **PERINGATAN ONE-WAY FORWARD & BACKUP PRA-PEMBARUAN**:
> Rilis `v1.1.0` menjalankan migrasi skema yang **memodifikasi *CHECK constraint* PostgreSQL** (`users_role_check` mengonversi peran `admin` menjadi `admin_hr` dan menambahkan `admin_staff`) serta **mengubah indeks unik tabel `shifts`** menjadi *partial unique index* (`WHERE deleted_at IS NULL`).
>
> Proses pembaruan ini bersifat ***one-way forward*** (tidak disarankan *downgrade* langsung di server produksi). **Sebelum memulai langkah 1**, sangat disarankan untuk:
> 1. Mengunduh arsip cadangan **`.zip`** untuk setiap perusahaan melalui menu **Pengaturan Perusahaan (`/settings/company`) $\rightarrow$ Backup, Restore & Portabilitas $\rightarrow$ Buat Backup Baru $\rightarrow$ Unduh (.zip)**.
> 2. *(Opsional — pertahanan berlapis)* Membuat *snapshot* cepat database PostgreSQL `oatcake_db`:
>    ```bash
>    sudo -u postgres pg_dump -Fc -d oatcake_db -f /tmp/oatcake_db_pre_v1.1.0_$(date +%Y%m%d_%H%M%S).dump
>    ```

---

## Ringkasan Perubahan Kritis pada `v1.1.0`

| Area | Perubahan Teknis |
| :--- | :--- |
| **RBAC 6-Tier** | Migrasi `users_role_check`: peran `admin` dikonversi otomatis menjadi `admin_hr` (*Admin HR*) dan penambahan peran baru `admin_staff` (*Admin Staff*). |
| **Master Shift** | Penambahan kolom `deleted_at` (*Soft Deletes*) dan *partial unique index* `shifts_company_id_code_active_unique` agar kode shift yang dihapus dapat digunakan ulang tanpa merusak histori jadwal. |
| **Tipe Cuti Baru** | Penyemaian otomatis dan idempoten tipe cuti kompensasi **Extra Off (`EO`)** pada tabel `leave_types`. |
| **Keamanan Sesi** | Penambahan kolom `companies.auto_logout_minutes` (default `30` menit) dengan middleware `EnforceTenantSessionTimeout` dan *idle timer* sisi klien. |
| **Tag Karyawan** | Seeder manual `DefaultTagSeeder` untuk menambahkan tag bawaan **`HOD`**, **`DAILY_WORKER`** (*Daily Worker*), dan **`CASUAL`** (*Casual*) ke seluruh perusahaan eksisting. |
| **Operasional & Laporan** | Mode Kuas (*Click-to-Assign*) Roster, *Searchable Select* / ComboBox Atasan & Peran, *Front Camera Default* presensi, SSOT SPK SMART, serta **Ekspor Laporan Presensi (CSV)** *streaming* $O(1)$. |

---

## 1. Persiapan & Aktivasi Maintenance Mode

Masuk ke VPS Hetzner melalui SSH, navigasikan ke direktori aplikasi `/srv/www/oatcake`, pastikan kondisi repositori bersih, lalu aktifkan *Maintenance Mode* khusus OATCAKE agar pengguna menerima respons `503 Service Unavailable` dengan header `Retry-After: 60` dan tidak ada transaksi presensi/cuti yang terpotong di tengah proses migrasi.

```bash
# 1. Masuk ke server produksi via SSH (ganti <USER_SSH> dan <IP_SERVER_HETZNER>)
ssh <USER_SSH>@<IP_SERVER_HETZNER>

# 2. Masuk ke direktori aplikasi OATCAKE
cd /srv/www/oatcake

# 3. Verifikasi tag/commit aktif saat ini & pastikan working tree bersih
git status -sb
git describe --tags --always

# 4. Aktifkan Maintenance Mode khusus OATCAKE (tidak memengaruhi Niham)
sudo -u wwwrun php artisan down --retry=60
```

> [!TIP]
> Jika Anda perlu tetap memverifikasi aplikasi sebelum dibuka ke publik, Anda dapat menambahkan opsi `--secret="<TOKEN_RAHASIA>"` pada perintah `php artisan down`, lalu mengakses `https://oatcake.zonabara.com/<TOKEN_RAHASIA>` dari browser administrator.

---

## 2. Penarikan Kode & Pembaruan Dependensi

Tarik tag rilis resmi **`v1.1.0`** dari repositori, perbarui dependensi PHP produksi tanpa paket *dev*, lalu bangun ulang seluruh aset *frontend* Vite (`Tailwind CSS`, `Alpine.js`, `InteractJS`, `idle-timeout.js`, dan aset roster terbaru).

> [!NOTE]
> Sesuai prinsip *least privilege* di `/srv/www/oatcake` (kepemilikan kode `root:www` atau user *deploy* yang berwenang), jalankan perintah Git/NPM menggunakan akun yang memiliki hak tulis pada direktori proyek (atau dengan `sudo`), sedangkan Composer dapat dijalankan dengan privilese pemilik direktori atau `sudo -u wwwrun` apabila `vendor/` dimiliki `wwwrun`. Pastikan **tidak ada** kesalahan kepemilikan Git (*dubious ownership*).

```bash
cd /srv/www/oatcake

# 1. Tarik seluruh tag terbaru dari remote dan checkout rilis v1.1.0
git fetch --tags origin
git checkout v1.1.0

# 2. Verifikasi commit sudah berada tepat di tag v1.1.0
git log -1 --oneline

# 3. Instal dependensi PHP produksi dengan autoloader teroptimasi
composer install --optimize-autoloader --no-dev --no-interaction

# 4. Instal dependensi Node.js secara deterministik & kompilasi aset frontend Vite
npm ci
npm run build
```

> [!TIP]
> - Jika `git` menampilkan galat `detected dubious ownership in repository at '/srv/www/oatcake'`, jalankan perintah berikut sekali saja: `git config --global --add safe.directory /srv/www/oatcake`.
> - Jika direktori `vendor/` atau `/srv/www/oatcake` dijalankan di bawah kepemilikan `wwwrun`, awali perintah Composer dengan `sudo -u wwwrun composer install --optimize-autoloader --no-dev --no-interaction`.
> - Pastikan `npm run build` selesai tanpa error dan menghasilkan berkas `public/build/manifest.json`.

---

## 3. Migrasi Database & Seeding Data Baru (Kritis)

Rilis `v1.1.0` menyertakan **4 migrasi skema baru** yang akan dieksekusi oleh Laravel:
1. `2026_11_14_000001_rename_admin_to_admin_hr_and_add_admin_staff` — Menjatuhkan dan membangun ulang *CHECK constraint* PostgreSQL `users_role_check`, mengonversi seluruh pengguna dengan peran `admin` menjadi `admin_hr`, serta membuka peran baru `admin_staff`.
2. `2026_11_15_000001_add_soft_deletes_to_shifts_table` — Menambahkan kolom `deleted_at` (*Soft Deletes*) pada tabel `shifts` dan mengganti *unique constraint* `(company_id, code)` menjadi *partial unique index* `WHERE deleted_at IS NULL`.
3. `2026_11_16_000001_add_auto_logout_minutes_to_companies_table` — Menambahkan kolom `auto_logout_minutes` (default `30` menit) pada tabel `companies`.
4. `2026_11_16_000002_seed_extra_off_leave_type` — Menyemai tipe cuti standar global **`EO`** (*Extra Off*) secara idempoten ke tabel `leave_types`.

Selanjutnya, karena database produksi sudah berisi data perusahaan yang berjalan, jalankan **`DefaultTagSeeder`** secara manual agar seluruh properti eksisting otomatis mendapatkan tag bawaan **`HOD`** (*Head of Department*), **`DAILY_WORKER`** (*Daily Worker*), dan **`CASUAL`** (*Casual*) secara idempoten (`updateOrCreate` — aman dijalankan berulang tanpa duplikasi).

```bash
cd /srv/www/oatcake

# 1. Tinjau daftar migrasi yang akan dieksekusi (opsional, read-only)
sudo -u wwwrun php artisan migrate:status

# 2. Jalankan migrasi database secara aman di lingkungan produksi
sudo -u wwwrun php artisan migrate --force

# 3. Jalankan seeder manual tag karyawan untuk seluruh properti eksisting
sudo -u wwwrun php artisan db:seed --class=DefaultTagSeeder --force
```

Verifikasi singkat bahwa migrasi selesai bersih (semua migrasi berstatus `Ran`):

```bash
sudo -u wwwrun php artisan migrate:status | tail -n 10
```

---

## 4. Pembersihan Cache & Restorasi Izin (*Permissions*)

Bersihkan seluruh cache lama Laravel (konfigurasi, rute, *view* Blade, *event*) lalu bangun ulang cache produksi untuk rilis `v1.1.0`. Setelah itu, pastikan kepemilikan dan izin tulis pada `storage/` dan `bootstrap/cache/` tetap terjaga untuk `wwwrun:www`, serta direktori hasil kompilasi `public/build/` dapat dibaca oleh Nginx dan PHP-FPM.

```bash
cd /srv/www/oatcake

# 1. Bersihkan seluruh cache lama (config, route, view, events, cache)
sudo -u wwwrun php artisan optimize:clear

# 2. Bangun ulang cache produksi Laravel
sudo -u wwwrun php artisan optimize

# 3. Pastikan izin direktori writable (storage & bootstrap/cache) dimiliki wwwrun:www
sudo chown -R wwwrun:www /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache
sudo find /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache -type d -exec chmod 2775 {} +
sudo find /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache -type f -exec chmod 0664 {} +

# 4. Pastikan aset frontend hasil build & kode baru dapat dibaca group www (Nginx/PHP-FPM)
sudo chgrp -R www /srv/www/oatcake/public/build /srv/www/oatcake/vendor
sudo chmod -R g+rX /srv/www/oatcake/public/build /srv/www/oatcake/vendor
```

> [!NOTE]
> Jika SELinux aktif dalam mode `Enforcing` (`getenforce`), segarkan pelabelan konteks untuk berkas baru dengan perintah:
> ```bash
> sudo restorecon -Rv /srv/www/oatcake/public/build /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache
> ```

---

## 5. Restart Background Workers & PHP-FPM (*Zero Downtime*)

Berikan sinyal *graceful restart* kepada worker antrean *Web Push* & *Background Jobs* agar membaca kode PHP `v1.1.0` terbaru setelah job yang sedang berjalan selesai, lalu lakukan ***graceful reload*** pada layanan PHP 8.4 FPM untuk membersihkan dan memuat ulang *OPcache* di memori.

> [!CAUTION]
> **JANGAN RESTART NGINX (`systemctl restart nginx`)!**
> Perubahan `v1.1.0` tidak mengubah berkas *Virtual Host* Nginx (`/etc/nginx/vhosts.d/oatcake.conf`). Hindari me-restart Nginx agar koneksi aktif pengguna aplikasi tetangga (**Niham**) tidak terputus sedikit pun.

```bash
cd /srv/www/oatcake

# 1. Berikan sinyal restart aman ke Laravel Queue Worker (Web Push & Async Jobs)
sudo -u wwwrun php artisan queue:restart

# 2. Graceful reload PHP 8.4 FPM untuk memperbarui OPcache tanpa memutus request aktif
sudo systemctl reload php-fpm

# 3. Verifikasi status layanan PHP-FPM, Queue Worker, dan Scheduler tetap aktif
sudo systemctl is-active php-fpm oatcake-queue.service oatcake-scheduler.timer
```

---

## 6. Verifikasi & Pengembalian Layanan (*Post-Flight Checks*)

### 6.1 Matikan Maintenance Mode & Uji Asap (*Smoke Test*) Server

Buka kembali akses aplikasi OATCAKE dan pastikan baik **OATCAKE** maupun **Niham** merespons normal (`HTTP 200 OK`):

```bash
cd /srv/www/oatcake

# 1. Nonaktifkan Maintenance Mode
sudo -u wwwrun php artisan up

# 2. Verifikasi OATCAKE healthcheck merespons HTTP 200 OK
curl -sI https://oatcake.zonabara.com/up | head -n 5

# 3. Verifikasi aplikasi tetangga Niham tetap berjalan normal tanpa gangguan
curl -sI https://niham.zonabara.com | head -n 5

# 4. Pastikan tidak ada error baru di log Laravel & antrean gagal (failed jobs)
sudo -u wwwrun php artisan queue:failed
sudo tail -n 30 /srv/www/oatcake/storage/logs/laravel-$(date +%Y-%m-%d).log 2>/dev/null || true
```

### 6.2 Daftar Periksa Verifikasi Cepat di Browser

Lakukan pengecekan fungsional berikut melalui browser pada **`https://oatcake.zonabara.com`** (disarankan melakukan *hard refresh* `Ctrl+Shift+R` agar Service Worker PWA memuat aset `v1.1.0` terbaru):

- [ ] **Autentikasi & Migrasi Peran RBAC**: Login menggunakan akun eksisting berstatus `admin` sebelumnya — pastikan berhasil masuk dan peran tampil sebagai **Admin HR** (`admin_hr`), bukan galat otorisasi `403`.
- [ ] **Ekspor Laporan Presensi (CSV)**: Buka menu **Presensi (`/attendance`)** — pastikan tombol **`Ekspor Laporan (CSV)`** tampil, lalu uji klik untuk memastikan berkas `.csv` berhasil terunduh dengan format kolom *Payroll Export* yang valid.
- [ ] **Manajemen Tag Karyawan & Auto-Logout**: Buka menu **Pengaturan Perusahaan (`/settings/company`)** — pastikan bagian **`Manajemen Tag Karyawan`** menampilkan tag bawaan **`HOD`**, **`Daily Worker`**, dan **`Casual`**, serta bidang **`Batas Waktu Auto-Logout (Idle Timeout)`** tampil dengan nilai bawaan `30` menit.
- [ ] **Direktori Staf & Panduan Hierarki Peran**: Buka menu **Direktori Staf (`/staff`)** — verifikasi filter direktori staf bekerja, *Searchable Dropdown* (ComboBox) Atasan & Peran (termasuk opsi **Admin HR** & **Admin Staff**) berfungsi saat tambah/edit staf, dan tombol **Modal Panduan Hierarki Peran** dapat dibuka.
- [ ] **Roster & Master Shift**: Buka menu **Roster (`/roster`)** — pastikan toggle **Mode Kuas (*Click-to-Assign*)** berfungsi serta modal **Master Shift** mendukung aksi Edit dan Hapus Aman (*Soft Delete*).
- [ ] **Tipe Cuti Extra Off (`EO`)**: Buka menu **Cuti & Izin (`/leave`)** — pastikan tipe cuti **`EO` (*Extra Off*)** tersedia di formulir pengajuan dan buku besar cuti.
- [ ] **Presensi Kamera Depan**: Buka **Dashboard (`/dashboard`)** pada perangkat seluler/laptop berkamera — verifikasi modal swafoto presensi langsung membuka **Kamera Depan** secara default beserta tombol **Putar Kamera**.
- [ ] **Verifikasi Co-Hosting Niham**: Akses **`https://niham.zonabara.com`** dan pastikan halaman utama tetap berjalan normal tanpa gangguan sesi maupun aset.
