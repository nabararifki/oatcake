# Runbook Pembaruan Produksi OATCAKE (`v1.1.0` $\rightarrow$ `v1.2.0`)

Dokumen ini adalah panduan operasional *end-to-end* untuk memperbarui aplikasi **OATCAKE** pada server produksi **VPS Hetzner (openSUSE Leap 16.0)** di direktori `/srv/www/oatcake` dari versi **`v1.1.0`** ke **`v1.2.0`**.

Lingkungan produksi menjalankan arsitektur *co-hosting* bersama aplikasi **Niham** (`https://niham.zonabara.com`) dengan isolasi penuh pada Nginx, PHP 8.4 FPM (`/run/php-fpm/oatcake.sock`), PostgreSQL 18 (`oatcake_db`), dan Systemd (`oatcake-queue.service` & `oatcake-scheduler.timer`) di bawah akun layanan **`wwwrun:www`**. Seluruh prosedur di bawah ini dirancang agar **Niham mengalami 0 detik *downtime***.

> [!CAUTION]
> **BACKUP PRA-PEMBARUAN (WAJIB)**:
> Rilis `v1.2.0` menjalankan 4 migrasi baru (penambahan kolom branding `logo_path` & `avatar_path`, kolom `system_code` + indeks unik komposit pada `tags`, flag `is_auto_assignable` pada `shifts`, dan migrasi pemutakhiran data `MOD` $\rightarrow$ `MOD_ELIGIBLE`) serta menginstal paket NPM baru (`cropperjs`).
>
> **Sebelum memulai langkah A**, lakukan cadangan terlebih dahulu:
> 1. Unduh arsip cadangan **`.zip`** untuk setiap perusahaan melalui menu **Pengaturan Perusahaan (`/settings/company`) $\rightarrow$ Backup, Restore & Portabilitas $\rightarrow$ Buat Backup Baru $\rightarrow$ Unduh (.zip)**.
> 2. Buat *snapshot* cepat database PostgreSQL `oatcake_db`:
>    ```bash
>    sudo -u postgres pg_dump -Fc -d oatcake_db -f /tmp/oatcake_db_pre_v1.2.0_$(date +%Y%m%d_%H%M%S).dump
>    ```

---

## Ringkasan Perubahan Kritis pada `v1.2.0`

| Area | Perubahan Teknis |
| :--- | :--- |
| **White-Labeling (Logo & Avatar)** | Penambahan kolom `companies.logo_path` dan `users.avatar_path`, modal *cropper* sisi klien (`Cropper.js` dengan *forced DOM reflow* & pembatasan 512px), kompresi paksa **WebP** maksimal `512x512 px` (`BrandingMediaService`), avatar di *topbar* kanan atas/dashboard/roster, serta proteksi avatar kustom pada callback Google SSO. |
| **Arsitektur System Tags** | Penambahan kolom `tags.system_code` (unik per perusahaan), proteksi CRUD (tag sistem tidak dapat dihapus/diubah kodenya), migrasi data `MOD` $\rightarrow$ `MOD_ELIGIBLE`, dan 7 System Tags resmi (`OJT`, `HOD`, `MOD_ELIGIBLE`, `DW`, `CAS`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`) melalui `DefaultTagSeeder`. |
| **Roster UX & Aturan Shift** | Modal filter *multi-select* tag karyawan (`tag_ids[]`), deteksi anomali presensi kueri tunggal $O(1)$ anti-N+1 dengan lencana inline SVG (**Terlambat**, **Lupa Absen Pulang > 12 jam**, **Mangkir**), flag `shifts.is_auto_assignable`, validasi larangan duplikat jam shift (`422`), dan pembatasan hapus shift via `ShiftPolicy`. |
| **Presensi & PWA Kamera** | Validasi geofence saat *Clock-Out* (Opsi B `pending_verification` + *fail-safe* GPS ditolak), simplifikasi WebRTC kamera depan (`facingMode: "user"` $\rightarrow$ `video: true` $\rightarrow$ file picker), serta *overlay* panduan wajah `pointer-events-none` murni tanpa mencemari kanvas swafoto. |

---

## A. Persiapan & Maintenance Mode

Masuk ke server produksi melalui SSH, navigasikan ke `/srv/www/oatcake`, pastikan *working tree* bersih, lalu aktifkan *Maintenance Mode* khusus OATCAKE agar tidak ada transaksi presensi/cuti yang berjalan di tengah migrasi.

```bash
# 1. Masuk ke server produksi via SSH
ssh <USER_SSH>@<IP_SERVER_HETZNER>

# 2. Masuk ke direktori aplikasi OATCAKE
cd /srv/www/oatcake

# 3. Verifikasi tag/commit aktif & status working tree
git status -sb
git describe --tags --always

# 4. Aktifkan Maintenance Mode khusus OATCAKE (Niham tetap berjalan normal)
sudo -u wwwrun php artisan down --retry=60
```

> [!TIP]
> Gunakan opsi `--secret="<TOKEN_RAHASIA>"` jika Anda perlu mengetes `https://oatcake.zonabara.com/<TOKEN_RAHASIA>` sebelum maintenance mode dimatikan.

---

## B. Tarik Kode Rilis & Pembaruan Dependensi (`Composer` + `NPM`)

Tarik tag rilis **`v1.2.0`**, perbarui dependensi PHP produksi, lalu instal paket Node.js terbaru (**krusial:** rilis `v1.2.0` menambahkan dependensi NPM baru `cropperjs@^1.6.2`) dan kompilasi ulang seluruh aset Vite.

```bash
cd /srv/www/oatcake

# 1. Tarik seluruh tag rilis & checkout tepat ke tag v1.2.0
git fetch --tags origin
git checkout v1.2.0
git log -1 --oneline

# 2. Instal dependensi PHP produksi tanpa paket dev
sudo -u wwwrun composer install --optimize-autoloader --no-dev --no-interaction

# 3. KRUSIAL: Instal paket NPM baru (termasuk cropperjs) secara deterministik & build aset Vite
sudo -u wwwrun npm ci
sudo -u wwwrun npm run build
```

> [!IMPORTANT]
> Langkah `sudo -u wwwrun npm ci && sudo -u wwwrun npm run build` **wajib** dijalankan agar paket baru **`cropperjs`** terpasang di `node_modules/` dan ikut terbundel ke `public/build/manifest.json`. Pastikan perintah tersebut selesai dengan *exit code* `0`.

---

## C. Storage Link & Verifikasi Izin Direktori (`wwwrun:www`)

Pastikan tautan simbolik `public/storage` $\rightarrow$ `storage/app/public` aktif agar file WebP logo perusahaan (`storage/app/public/branding/companies/...`) dan avatar staf (`storage/app/public/branding/avatars/...`) dapat disajikan oleh Nginx, serta perketat kepemilikan direktori ke `wwwrun:www`.

```bash
cd /srv/www/oatcake

# 1. Buat / verifikasi symbolic link storage publik
sudo -u wwwrun php artisan storage:link

# 2. Pastikan seluruh direktori storage (termasuk storage/app/public/branding) & cache dimiliki wwwrun:www
sudo mkdir -p /srv/www/oatcake/storage/app/public/branding
sudo chown -R wwwrun:www /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache
sudo find /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache -type d -exec chmod 2775 {} +
sudo find /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache -type f -exec chmod 0664 {} +

# 3. Pastikan aset build & symlink publik dapat dibaca group www (Nginx/PHP-FPM)
sudo chgrp -R www /srv/www/oatcake/public/build /srv/www/oatcake/public/storage /srv/www/oatcake/vendor
sudo chmod -R g+rX /srv/www/oatcake/public/build /srv/www/oatcake/vendor
```

> [!NOTE]
> Jika SELinux aktif dalam mode `Enforcing` (`getenforce`), segarkan konteks pelabelan:
> ```bash
> sudo restorecon -Rv /srv/www/oatcake/public/build /srv/www/oatcake/public/storage /srv/www/oatcake/storage /srv/www/oatcake/bootstrap/cache
> ```

---

## D. Migrasi Database & Seeding System Tags Baru (Kritis)

Rilis `v1.2.0` mengeksekusi **4 migrasi baru**:
1. `2026_11_29_000001_add_branding_and_avatar_columns` — Menambahkan kolom `companies.logo_path` dan `users.avatar_path`.
2. `2026_11_29_000002_add_system_code_to_tags` — Menambahkan kolom `tags.system_code` (*nullable*) beserta *unique index* `(company_id, system_code)`.
3. `2026_11_29_000003_add_auto_assignable_to_shifts` — Menambahkan kolom boolean `shifts.is_auto_assignable` (default `false`).
4. `2026_11_29_000004_fix_mod_system_tag` — Memperbarui data *legacy* `system_code = 'MOD'` menjadi `system_code = 'MOD_ELIGIBLE'` dan `name = 'MOD Eligible'` secara aman tanpa menghapus data eksisting.

Setelah migrasi, jalankan **`DefaultTagSeeder`** agar seluruh perusahaan eksisting mendapatkan ketujuh **System Tags** resmi (`OJT`, `HOD`, `MOD_ELIGIBLE`, `DW`, `CAS`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`) secara idempoten.

```bash
cd /srv/www/oatcake

# 1. Tinjau status migrasi sebelum eksekusi
sudo -u wwwrun php artisan migrate:status | tail -n 10

# 2. Jalankan 4 migrasi v1.2.0 pada database produksi
sudo -u wwwrun php artisan migrate --force

# 3. WAJIB: Tanamkan 7 System Tags resmi secara idempoten ke seluruh perusahaan eksisting
sudo -u wwwrun php artisan db:seed --class=DefaultTagSeeder --force

# 4. Verifikasi akhir status migrasi (keempat migrasi 2026_11_29_00000* harus berstatus Ran)
sudo -u wwwrun php artisan migrate:status | tail -n 10
```

---

## E. Pembersihan Cache & Zero-Downtime Reload

Bersihkan cache konfigurasi/route/view lama Laravel, bangun cache optimasi terbaru, restart *queue worker*, lalu lakukan *graceful reload* PHP 8.4 FPM untuk memperbarui OPcache.

> [!CAUTION]
> **JANGAN RESTART NGINX (`systemctl restart nginx`)!**
> Pembaruan `v1.2.0` tidak memodifikasi konfigurasi *Virtual Host* Nginx. Cukup muat ulang PHP-FPM (`systemctl reload php-fpm`) agar aplikasi *co-hosting* **Niham** tidak mengalami pemutusan koneksi (*0s downtime*).

```bash
cd /srv/www/oatcake

# 1. Bersihkan seluruh cache lama & bangun cache optimasi produksi
sudo -u wwwrun php artisan optimize:clear
sudo -u wwwrun php artisan optimize

# 2. Restart aman Laravel Queue Worker (memuat kode v1.2.0 terbaru)
sudo -u wwwrun php artisan queue:restart

# 3. Graceful reload PHP 8.4 FPM tanpa memutus koneksi aktif / Niham
sudo systemctl reload php-fpm

# 4. Pastikan seluruh layanan aktif
sudo systemctl is-active php-fpm oatcake-queue.service oatcake-scheduler.timer
```

---

## F. Pengembalian Layanan (*Up*) & Pemeriksaan Pasca-Rilis (*Post-Flight*)

Nonaktifkan *Maintenance Mode*, lakukan uji asap HTTP terhadap **OATCAKE** maupun **Niham**, dan periksa kesiapan aset publik di browser.

```bash
cd /srv/www/oatcake

# 1. Buka kembali akses aplikasi OATCAKE
sudo -u wwwrun php artisan up

# 2. Uji respons HTTP OATCAKE & aplikasi tetangga Niham
curl -sI https://oatcake.zonabara.com/up | head -n 5
curl -sI https://niham.zonabara.com | head -n 5

# 3. Pastikan tidak ada failed jobs baru atau error di log hari ini
sudo -u wwwrun php artisan queue:failed
sudo tail -n 30 /srv/www/oatcake/storage/logs/laravel-$(date +%Y-%m-%d).log 2>/dev/null || true
```

### Daftar Periksa Cepat di Browser
1. Lakukan *hard refresh* (`Ctrl+Shift+R`) pada `https://oatcake.zonabara.com`.
2. **Branding & Cropper**: Buka `/profile` dan `/settings/company`, pilih gambar/kamera, pastikan modal `Cropper.js` langsung tampil (baik desktop maupun mobile tanpa perlu rotasi layar), potong gambar, dan pastikan tersimpan sebagai berkas `.webp` yang tampil di *topbar* navigasi kanan atas, sidebar, login, dashboard, dan matriks roster.
3. **System Tags & Roster**: Buka `/settings/company` (bagian Tag) dan verifikasi ketujuh System Tags tidak dapat dihapus/diubah kodenya; buka `/roster` dan uji modal *multi-select* filter tag serta lencana anomali (*Terlambat*, *Lupa Absen Pulang*, *Mangkir*).
4. **Kamera PWA & Clock-Out**: Verifikasi widget swafoto kamera depan di `/dashboard` menampilkan *overlay* bingkai wajah bersih dan dialog peringatan geofence saat *Clock-Out* di luar radius.
5. **Google SSO**: Uji login ulang akun Google yang sudah memiliki foto profil kustom (`avatar_path`) dan pastikan foto profil tidak tertimpa oleh avatar bawaan Google.
