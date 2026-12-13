<p align="center">
  <img src="storage/app/public/oatcake_logo_full.jpg" alt="OATCAKE Logo" width="220">
</p>

# OATCAKE

![Version](https://img.shields.io/badge/version-v1.3.2-1A5FB4?style=flat-square)
![Laravel](https://img.shields.io/badge/Laravel-12-FF2D20?style=flat-square)
![PHP](https://img.shields.io/badge/PHP-8.4%2B-777BB4?style=flat-square)
![PostgreSQL](https://img.shields.io/badge/PostgreSQL-18-336791?style=flat-square)

**Hospitality HRIS & 24-Hour Roster Scheduling Platform — `v1.3.2`**

OATCAKE adalah platform manajemen SDM dan penjadwalan rotasi kerja 24 jam non-stop yang dirancang khusus untuk operasional industri perhotelan dan resort berskala enterprise.

---

## Fitur Unggulan

- **Multi-Tenant Enterprise, *White-Labeling* & 6-Tier RBAC (*Strict Zero NIK*)**: Isolasi data penuh antar properti hotel dengan kustomisasi logo perusahaan dan avatar staf (pemotongan klien `Cropper.js` 1:1/fleksibel dan kompresi server WebP $\le 512\text{ px}$), *branding* aksen dinamis berkontras WCAG AA, autentikasi ganda (*Google OAuth 2.0* dengan proteksi avatar kustom & kredensial internal), serta kontrol akses berjenjang (*Super Admin*, *Super User*, *Admin HR*, *Manager*, *Admin Staff*, *User*).
- **24-Hour Gantt Roster, Multi-Tag Filter & Anomali Presensi $O(1)$**: Matriks penjadwalan rotasi 31 hari *dual-axis sticky* berbasis InteractJS (*drag-and-drop*, *resize* 15 menit, mode kuas, lintas tengah malam, dan *split-shift*), filter modal *multi-select* berbasis 7 *System Tags* terproteksi (`OJT`, `HOD`, `MOD_ELIGIBLE`, `DW`, `CAS`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`), aturan *auto-assign* master shift, serta deteksi visual **Terlambat**, **Lupa Absen Pulang**, dan **Mangkir** tanpa N+1 *query*.
- **Presensi Geospasial, Geofence Clock-Out & Swafoto WebP**: Validasi lokasi real-time berbasis radius Haversine pada saat *Clock-In* maupun *Clock-Out* (Opsi B `pending_verification` & *fail-safe* GPS), swafoto kamera depan *seamless* tanpa *overlay* yang dikompresi otomatis ke WebP ($\le 250\text{ KB}$, sanitasi EXIF) sesuai kuota & retensi tenant, *Early Clock-Out Guard*, pelacakan hari libur (*Two-Phase DP Commit*), serta pengaturan toggle kebijakan presensi tanpa jadwal (`auto_assign_shift_on_clock_in`).
- **Manajemen Cuti, Buku Besar Append-Only (FIFO) & Persetujuan 2-Tier**: Pengajuan cuti terintegrasi kalender roster dengan satuan hari bilangan bulat (*integer days*), buku besar saldo *append-only* berkekuatan *row-level lock* (deplesi FIFO berdasar tanggal kedaluwarsa), persetujuan berjenjang Manajer $\rightarrow$ HR, penguncian otomatis jadwal `LEAVE:` pada roster, serta *append-only refund* saat pengeditan/pembatalan.
- **SPK Metode SMART & Mode Debug Simulator**: Mesin pendukung keputusan berbasis 5 kriteria telemetri kuantitatif (`C1`–`C5`), pembobotan dinamis per departemen, evaluasi mandiri (**Mode B**) dan pemeringkatan kandidat bentrok (**Mode A**), dilengkapi konsol **Mode Debug & What-If Simulator** khusus *Super Admin*.
- **Progressive Web App (PWA) & Web Push Real-Time (VAPID)**: Dapat diinstal sebagai aplikasi mandiri lengkap dengan mekanisme panduan HTTP non-HTTPS, *Service Worker* multi-tier beserta *Offline Snapshot* jadwal 14 hari & saldo cuti, serta pusat notifikasi real-time terenkripsi RFC 8291/8292 melalui PHP OpenSSL P-256 tanpa dependensi pihak ketiga eksternal.
- **Immutable JSONB Audit Trail Console**: Pencatatan otomatis mutasi data inti secara *append-only* (menolak ubah/hapus via `LogicException`) ke PostgreSQL `JSONB` terindeks `GIN`, dilengkapi sanitasi Zero-NIK, penelusuran forensik `@>`, dan tampilan perbandingan perubahan (*side-by-side diff*).
- **Multi-Tenant Backup & Restore Portabel (`v1.0.0-rc`)**: Pencadangan dan pemulihan arsip `.zip` terisolasi per perusahaan menggunakan ekspor streaming JSONL $O(1)$, `manifest.json` bervalidasi `SHA-256`, impor *Topological DAG* dengan pemetaan ulang Foreign Key dinamis, supresi log audit selama pemulihan, dan *Atomic Storage Swap* dengan akses eksklusif `super_user`/`super_admin` serta modal konfirmasi ganda.
- **Optimasi Co-Hosting, Pengaturan Terkategorisasi & Dwi-Bahasa Penuh**: Pemuatan halaman utama $\le 15$ kueri melalui indeks komposit PostgreSQL 18 (termasuk GIN `jsonb_path_ops`) dan *eager loading*, konsol pengaturan perusahaan (`/settings/company`) dengan pencarian real-time lintas 5 kategori, perintah diagnostik `oatcake:optimize-cohosting` & `oatcake:prepare-uat`, serta lokalisasi dwi-bahasa penuh (ID/EN) hingga pesan validasi, paginasi, dan Breeze Bahasa Indonesia dengan paritas 100%.

---

## Tech Stack

- **Backend**: Laravel 12 & PHP 8.4+ (OpenSSL Web Push RFC 8291/8292)
- **Database**: PostgreSQL 18 (`JSONB` + Indeks `GIN` & Indeks Komposit)
- **Frontend & PWA**: Tailwind CSS, Alpine.js, InteractJS, Leaflet.js, Cropper.js, Service Worker & Web App Manifest
- **Image Processing**: Intervention Image v4 (kompresi WebP & sanitasi EXIF)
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

Jalankan seluruh rangkaian pengujian otomatis (**351 pengujian / 9.601 asersi**):

```bash
php artisan test
```

Contoh eksekusi pengujian berdasarkan domain modul utama:
```bash
# Autentikasi, RBAC & Kepatuhan Tema WCAG AA
php artisan test --filter "DualAuthenticationTest|RoleAwareLayoutAndPolicyTest|AccentTest|LangParityTest|Phase45RbacAutonomyTest"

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
