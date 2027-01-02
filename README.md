<p align="center">
  <img src="storage/app/public/oatcake_logo_full.jpg" alt="OATCAKE Logo" width="220">
</p>

# OATCAKE

![Version](https://img.shields.io/badge/version-v1.7.3-1A5FB4?style=flat-square)
![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square)
![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4?style=flat-square)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-18-336791?style=flat-square)

**Hospitality HRIS & 24-Hour Roster Scheduling Platform — `v1.7.3`**

OATCAKE adalah platform manajemen SDM dan penjadwalan rotasi kerja 24 jam non-stop yang dirancang khusus untuk operasional industri perhotelan dan resort berskala enterprise.

---

## Fitur Unggulan

- **Multi-Tenant Enterprise, *White-Labeling* & 6-Tier RBAC (*Strict Zero NIK*)**: Isolasi data penuh antar properti hotel dengan kustomisasi logo perusahaan dan avatar staf (pemotongan klien `Cropper.js` 1:1/fleksibel dan kompresi server WebP $\le 512\text{ px}$), *branding* aksen dinamis berkontras WCAG AA, autentikasi ganda (*Google OAuth 2.0* dengan proteksi avatar kustom & kredensial internal), serta kontrol akses berjenjang (*Super Admin*, *Super User*, *Admin HR*, *Manager*, *Admin Staff*, *User*).
- **24-Hour Gantt Roster, Multi-Tag Filter & Anomali Presensi $O(1)$**: Matriks penjadwalan rotasi 31 hari dengan *sticky solid date header* tersinkronisasi dan mode *collapse* kolom nama 3 karakter, berbasis InteractJS (*drag-and-drop*, *resize* 15 menit, mode kuas, lintas tengah malam, dan *split-shift*), filter modal *multi-select* berbasis 8 *System Tags* terproteksi (`OJT`, `HOD`, `MOD_ELIGIBLE`, `DW`, `CAS`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`, `VIEW_ALL_LEAVES`), aturan *auto-assign* master shift, serta deteksi visual **Terlambat**, **Lupa Absen Pulang**, dan **Mangkir** tanpa N+1 *query*.
- **Staff Directory Card/List View & System Tag RBAC**: Peralihan tampilan **List** dan **Card** (`localStorage`), modal detail profil karyawan (`GET /staff/{employee}`) dengan tombol Edit/Hapus berbasis *policy*, filter multi-select Tag terisolasi departemen/peran/tenant, serta pembatasan 5 tag sistem wewenang khusus `admin_hr`+ sambil tetap mengizinkan `manager`/`admin_staff` mengatur tag operasional `CAS`, `DW`, dan `OJT`.
- **Presensi Geospasial Strict GPS (*Best-Accuracy*), Peta Interaktif Leaflet & Swafoto WebP**: Penguncian tombol Clock-In/Out hingga GPS terverifikasi (`watchPosition()` berbatas waktu, `maximumAge: 0`, anti-koordinat basi 60 detik, `gps_accuracy`, dan buffer *indoor drift* terbatas anti-spoofing maksimal 30 m), peta interaktif Leaflet *lazy-loaded* pada *Company Settings* (sinkronisasi dua arah 7 desimal & peredup lembut *dark mode*) dan Verifikasi Presensi, penampilan *overnight shift* dan jadwal jam kustom pada modal Jadwal Hari Ini, swafoto kamera depan WebP ($\le 250\text{ KB}$), *Early Clock-Out Guard*, pelacakan hari libur (*Two-Phase DP Commit* dengan keterangan ringkas `Auto DP - {Nama Hari Libur}`), serta toggle `auto_assign_shift_on_clock_in`.
- **Manajemen Cuti, Buku Besar Append-Only (FEFO/FIFO) & Modal Rincian Saldo**: Pengajuan cuti terintegrasi kalender roster dengan satuan hari bilangan bulat (*integer days*), buku besar saldo *append-only* berkekuatan *row-level lock*, modal rincian saldo & kadaluarsa FEFO per *leave type* aktif (lengkap dengan saldo *pending* dan estimasi tersedia, proteksi anti-IDOR), persetujuan berjenjang Manajer $\rightarrow$ HR, sinkronisasi cuti otomatis memakai `OFF` bawaan (`LeaveRosterSyncService` + `roster_snapshot`), terminologi `Day Off Payment (DP)`, serta *append-only refund* saat pengeditan/pembatalan.
- **Ekspor Riwayat Presensi CSV & PDF (A4 Landscape)**: Modal ekspor terpusat (`AttendanceExportService`, `barryvdh/laravel-dompdf`) dengan pilihan format **CSV** (UTF-8 BOM & sanitasi *formula injection*) atau **PDF A4 Landscape** (`MAX_PDF_ROWS = 500`, `isRemoteEnabled = false`, `isPhpEnabled = false`), opsi penggabungan baris **Day Off** dan **Cuti** terurut kronologis harian, *fallback* aman ke bulan berjalan, serta penanganan error non-JSON/`401`/`419`.
- **QR Dinamis per Perusahaan & Modal QR Dashboard**: Pembangun format QR di *Company Settings* (`UserQrPayloadResolver`) dengan 8 tipe field (`static_string`, `name`, `department_code`, `email`, `username`, `phone_number`, `join_date` `DD/MM/YYYY`, `tag`), kontrol panjang multibyte-safe (`max_length` 1–255 & mode `fit`/`pad_right`), *live preview* dengan `whitespace-pre-wrap` & penghitung karakter, tombol QR aksen tema di Dashboard (tersembunyi saat `qr_enabled = false`), unduhan PNG sisi klien *lazy-loaded* (`qrcode`), serta *Custom QR* per pengguna opsional.
- **SPK Metode SMART & Mode Debug Simulator**: Mesin pendukung keputusan berbasis 5 kriteria telemetri kuantitatif (`C1`–`C5`), pembobotan dinamis per departemen, evaluasi mandiri (**Mode B**) dan pemeringkatan kandidat bentrok (**Mode A**), dilengkapi konsol **Mode Debug & What-If Simulator** khusus *Super Admin*.
- **Progressive Web App (PWA), Kontrol Web Push, Reminder Absen & Broadcast Message**: Dapat diinstal sebagai aplikasi mandiri lengkap dengan panduan HTTP non-HTTPS, *Service Worker* multi-tier beserta *Offline Snapshot* jadwal 14 hari & saldo cuti, serta pusat notifikasi real-time terenkripsi RFC 8291/8292 melalui PHP OpenSSL P-256. Dilengkapi sakelar on/off WebPush per modul berbasis peran (dengan `broadcast_message` terkunci *always-on*), pengingat absen Clock In/Out terpisah (*WebPush-only* non-blocking via *queue* dan scheduler `attendance:send-reminders` per menit), serta mesin **Broadcast Message** (`manager`+, `@username` picker, pemicu segera atau pasca Clock In/Dinas Luar/Clock Out berbatas harian, modal antrean, dan deep-link WebPush).
- **Immutable JSONB Audit Trail Console**: Pencatatan otomatis mutasi data inti secara *append-only* (menolak ubah/hapus via `LogicException`) ke PostgreSQL `JSONB` terindeks `GIN`, dilengkapi sanitasi Zero-NIK, penelusuran forensik `@>`, dan tampilan perbandingan perubahan (*side-by-side diff*).
- **Multi-Tenant Backup & Restore Portabel (`v1.0.0-rc`)**: Pencadangan dan pemulihan arsip `.zip` terisolasi per perusahaan menggunakan ekspor streaming JSONL $O(1)$, `manifest.json` bervalidasi `SHA-256`, impor *Topological DAG* dengan pemetaan ulang Foreign Key dinamis, supresi log audit selama pemulihan, dan *Atomic Storage Swap* dengan akses eksklusif `super_user`/`super_admin` serta modal konfirmasi ganda.
- **Optimasi Co-Hosting, Pengaturan Terkategorisasi, Sinkronisasi Libur ICS & Dwi-Bahasa Penuh**: Pemuatan halaman utama $\le 15$ kueri melalui indeks komposit PostgreSQL 18 (termasuk GIN `jsonb_path_ops`) dan *eager loading*, konsol pengaturan perusahaan (`/settings/company`) dengan pencarian real-time lintas 5 kategori, sinkronisasi *National Holiday* 1 tahun ke depan dari Google Calendar ICS (parser RFC 5545, filter anti-*Observance*, opsi *Cuti Bersama*, dan paginasi 10 baris per halaman), perintah diagnostik `oatcake:optimize-cohosting` & `oatcake:prepare-uat`, serta lokalisasi dwi-bahasa penuh (ID/EN) hingga pesan validasi, paginasi, dan Breeze Bahasa Indonesia dengan paritas 100%.

---

## Tech Stack

- **Backend**: Laravel 12 & PHP 8.4+ (OpenSSL Web Push RFC 8291/8292)
- **Database**: PostgreSQL 18 (`JSONB` + Indeks `GIN` & Indeks Komposit)
- **Frontend & PWA**: Tailwind CSS, Alpine.js, InteractJS, Leaflet.js, Cropper.js, `qrcode` (lazy client-side), Service Worker & Web App Manifest
- **Document & Image Processing**: `barryvdh/laravel-dompdf` (ekspor PDF A4 Landscape) & Intervention Image v4 (kompresi WebP & sanitasi EXIF)
- **Autentikasi**: Laravel Socialite (Google OAuth 2.0) & Session Guard

---

## Instalasi & Menjalankan Aplikasi

### Prasyarat
- PHP >= 8.4
- PostgreSQL >= 18
- Composer
- Node.js & NPM

### Langkah Setup

1. **Clone repositori**:
   ```bash
   git clone git@github.com:nabararifki/oatcake.git
   cd oatcake
   ```

2. **Pasang dependensi**:
   ```bash
   composer install
   npm install
   ```

3. **Konfigurasi environment**:
   ```bash
   cp .env.example .env
   php artisan key:generate
   ```
   Sesuaikan kredensial database PostgreSQL dan Google OAuth di berkas `.env`.

4. **Migrasi dan seeding database**:
   ```bash
   php artisan migrate --seed
   ```

5. **Kompilasi aset frontend**:
   ```bash
   npm run build
   ```

6. **Jalankan server aplikasi**:
   ```bash
   php artisan serve
   ```

---

## Pengujian

Jalankan seluruh rangkaian pengujian otomatis (**485 pengujian / 13.094 asersi**):

```bash
php artisan test
```

Contoh eksekusi pengujian berdasarkan domain modul utama:
```bash
# Autentikasi, RBAC & Kepatuhan Tema WCAG AA
php artisan test --filter "DualAuthenticationTest|RoleAwareLayoutAndPolicyTest|AccentTest|LangParityTest|Phase45RbacAutonomyTest"

# Rilis v1.7.3 (Penggantian Tombol Clock-Out Luar Area Minimalis & Pill Status GPS Ringkas)
php artisan test --filter "V173MinimalistOutsideClockOutUiTest"

# Rilis v1.7.2 (Pengetatan Geofence Clock-Out Reguler, Clock-Out Luar Area & Panduan Kalibrasi GPS)
php artisan test --filter "V172StrictClockOutAndGpsCalibrationTest"

# Rilis v1.7.1 (Perbaikan Peta Geofence Company Settings & Inspeksi Spasial Clock-Out)
php artisan test --filter "V171GeofenceMapAndVerificationFixTest"

# Rilis v1.7.0 (Geofence GPS Hardening, Interactive Leaflet Map, ICS Holiday Sync, FEFO Balance Modal & SQA)
php artisan test --filter "V170Phase1GeofenceTest|V170Phase2GeofenceMapTest|V170Phase3HolidaysAndAutoDpTest|V170Phase4LeaveBalanceModalTest|V170SqaRemediationTest"

# Rilis v1.6.2 (Multi-Tag Priority Fallback QR Builder)
php artisan test --filter "V162QrMultiTagPriorityTest"

# Rilis v1.6.1 (Penyeragaman Kode Tag Sistem CAS & DW)
php artisan test --filter "V161SystemTagCodesTest"

# Rilis v1.6.0 (Leave OFF Sync, Day Off Payment, Modal Export CSV/PDF, QR Dinamis & SQA Remediation)
php artisan test --filter "V160Phase1Test|V160Phase2Test|V160Phase3Test|V160SqaRemediationTest"

# Rilis v1.5.1 (Perluasan Modal Jadwal Hari Ini & Filter Shift Collapsible)
php artisan test --filter "V151TodayModalLayoutTest"

# Rilis v1.5.0 (Filter Shift Dashboard, Kontrol WebPush, Reminder Absen, Broadcast Engine & QA Remediation)
php artisan test --filter "V150Phase1Test|V150Phase2Test|V150Phase3Test|V150Phase4Test|V150QaRemediationTest"

# Rilis v1.4.0 (VIEW_ALL_LEAVES, System Tag RBAC, Staff Card/Modal, Overnight Shift, Strict GPS & Roster Sticky Solid)
php artisan test --filter "V140Phase1Test|V140Phase2Test|V140Phase3Test|V140Phase4Test"

# Rilis v1.3.2 (Approval Unification, Cross-Dept Manager, Case-Insensitive Auth & Approval Rollback Engine)
php artisan test --filter "V132Phase1Test|V132Phase2Test"

# Rilis v1.3.0 (Dynamic Theme, E-Signature, Multi-Bucket FIFO, Anniversary AL, Delegation & 12-Hour Breaker)
php artisan test --filter "V13Phase1Test|V13Phase2Test|V13Phase3Test|LeaveMultiBucketFifoTest|LeaveAnniversaryAccrualTest|LeaveManualGrantAuthorizationTest"

# Rilis v1.2.0 (Branding WebP, System Tags, Geofence Clock-Out, Cropper.js & Roster Anomalies)
php artisan test --filter "V12Phase1Test|V12Phase2Test|V12Phase25Test|V12Phase3Test|V12Phase4Test|V12Phase5Test|V12Phase6Test"

# Roster 24 Jam & Jadwal Dashboard
php artisan test --filter "RosterInteractionTest|RosterBusinessLogicTest|DashboardScheduleTest|StaffProvisioningTest"

# Presensi Geospasial, Swafoto WebP, Kebijakan Jadwal & Two-Phase DP
php artisan test --filter "AttendanceGeofenceTest|UniversalSelfieTest|AttendanceVerificationTest|AutoAssignNearestShiftTest|TwoPhaseDpCommitTest"

# Manajemen Cuti, Ledger FIFO, Persetujuan 2-Tier & SPK SMART (+ Mode Debug)
php artisan test --filter "LeaveLedgerTest|LeaveRequestTest|LeaveApprovalWorkflowTest|SmartDecisionEngineTest"

# PWA, Web Push VAPID, Immutable JSONB Audit Trail, Backup/Restore & Remediasi v1.0.0-rc
php artisan test --filter "PwaImplementationTest|WebPushNotificationTest|AuditTrailLoggingTest|CompanyBackupRestoreTest|RemediationBatch1Test|RemediationBatch2Test|RemediationBatch3Test|StressAndResourceOptimizationTest|UatMitraAcceptanceTest"
```

---

## Lisensi

Platform OATCAKE dilisensikan di bawah lisensi [GNU General Public License v3.0 (GPL-3.0)](LICENSE).
