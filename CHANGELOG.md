# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [v1.7.3] - 2027-01-02

### Changed
- **Penggantian Tombol Clock-Out di Luar Radius Secara Eksklusif (`resources/views/dashboard.blade.php`)**:
  - Menyelaraskan alur tombol **Clock-Out reguler** (`x-show="!isGpsVerified || isInsideGeofence"`) dan **Clock-Out Luar Area** (`x-show="isGpsVerified && !isInsideGeofence"`, `x-cloak`) agar saling menggantikan secara eksklusif (paritas pola Clock-In ↔ Dinas Luar) dengan proporsi tombol dan ikon seragam (`py-4 px-6 text-base sm:text-lg`, ikon `w-6 h-6`), sembari tetap mempertahankan penguncian tombol GPS `v1.4.0` (`disabled` + `:disabled="isClockOutLocked"` / `:disabled="isOutsideClockOutLocked"`), modal wajib alasan + swafoto `v1.7.2`, kartu panduan kalibrasi angka 8 (`#gps-calibration-guide`), serta validasi keras HTTP 422 di server.
- **Pill Status GPS Minimalis di Samping Shift & Modal (`resources/views/dashboard.blade.php`)**:
  - Menambahkan helper `formatDistanceAndAccuracy()` untuk menyederhanakan tampilan pill status di luar area menjadi format ringkas **`Di Luar Area Hotel (...m, ±...m)`** / **`Outside Hotel Area (...m, ±...m)`** (dan **`(...m)`** tanpa koma menggantung apabila akurasi `null`/tidak valid), menyelaraskan pill dalam area dengan tombol ikon **Cek Ulang GPS**, serta menggunakan badge ringkas yang sama pada `clock-out-outside-modal` dan `clock-out-selfie-modal`.
- **Suite Pengujian Regresi `v1.7.3` (`tests/Feature/V173MinimalistOutsideClockOutUiTest.php`, `tests/Feature/V172StrictClockOutAndGpsCalibrationTest.php`)**:
  - Menambahkan 5 pengujian fitur baru (`V173MinimalistOutsideClockOutUiTest`) yang mengunci pertukaran tombol saling eksklusif + penguncian GPS `v1.4.0`, ketiadaan teks peringatan panjang sebelum maupun sesudah Clock-In (ID/EN), format pill ringkas tanpa koma menggantung, ketetapan validasi backend HTTP 422 & `pending_verification`, serta kepatuhan UI bebas `bg-white`/emoji mentah dan paritas kamus 100%.
  - Menyelaraskan asersi UI pada `V172StrictClockOutAndGpsCalibrationTest` terhadap atribut `x-show` saling eksklusif dan penghapusan `clockOutOutsideRadiusBanner`.

### Removed
- **Pembersihan Teks Peringatan GPS & Banner Jarak Berlebih (`resources/views/dashboard.blade.php`, `lang/id/attendance.php`, `lang/en/attendance.php`)**:
  - Menghapus banner peringatan panjang sinyal GPS dalam ruangan lemah (`gpsWeakSignalHint`), banner teks panjang jarak Clock-Out di luar radius (`clockOutOutsideRadiusBanner`), dan referensi JS `gpsAccuracyLabel` dari antarmuka Dashboard.
  - Menghapus 3 kunci lokalisasi yang tidak lagi terpakai secara simetris pada `lang/id/attendance.php` dan `lang/en/attendance.php` (`gps_accuracy_label`, `gps_weak_signal_hint`, `clock_out_outside_radius_banner`) dengan paritas ID/EN tetap 100%.

### Upgrade / Deployment Notes
- Tidak ada migrasi database baru, tidak ada perubahan dependensi Composer/npm (`composer.json`, `composer.lock`, `package.json`, `package-lock.json` tidak berubah), dan tidak ada perubahan backend saat *upgrade* dari **v1.7.2**.
- Jalankan `git pull`, `npm run build`, dan segarkan cache view/aplikasi Laravel (`php artisan optimize:clear && php artisan optimize`).

### Verified
- `npm run build` (**exit code 0**, `6.26s`, 0 peringatan *chunk size* > 500 kB):
  - `public/build/assets/app-BbN4dGeV.js` `339.14 kB` (`gzip: 105.23 kB`)
  - `public/build/assets/leaflet-src-zolJ3bEt.js` `149.90 kB` (`gzip: 43.41 kB`, *dynamic chunk*)
  - `public/build/assets/leaflet-CG6DamIu.css` `10.51 kB` (`gzip: 2.65 kB`)
  - `public/build/assets/browser-BIEleiSV.js` `25.77 kB` (`gzip: 10.01 kB`, *dynamic chunk*)
  - `public/build/assets/app-C-nQBlP4.css` `83.94 kB` (`gzip: 14.44 kB`)
- `php artisan test` lulus penuh (**exit code 0**, `65.61s`): **485 pengujian (13.094 asersi) lulus 100%**.

## [v1.7.2] - 2027-01-02

### Added
- **Jalur Sekunder *Clock-Out Luar Area* Wajib Alasan & Swafoto (`routes/web.php`, `app/Http/Controllers/AttendanceController.php`, `resources/views/dashboard.blade.php`)**:
  - Menambahkan endpoint baru `POST /attendance/clock-out-outside` (`attendance.clock-out-outside` → `AttendanceController::clockOutOutside()`) dengan validasi kepemilikan sesi aktif (HTTP 422 bila belum Clock-In, HTTP 403 bila *cross-employee* atau tanpa profil karyawan), alasan wajib `outside_reason` (5–500 karakter setelah `trim`), koordinat GPS, `gps_accuracy` opsional, serta swafoto kamera WebP (`clock_out_photo_path` terpisah tanpa menimpa `clock_in_photo_path`).
  - Mencatat status `pending_verification` dan `is_outside_geofence = true` di dalam transaksi DB sehingga commit **Auto DP** sementara ditahan hingga disetujui HR di Verifikasi Presensi, melampirkan catatan `[Clock-Out Luar Area]` + catatan sistem jarak/akurasi tanpa menghapus catatan Clock-In, memicu *broadcast* pasca Clock-Out, serta selaras langsung dengan peta multi-pin & *switcher* foto `v1.7.1`.
  - Menambahkan modal `<x-ui.modal name="clock-out-outside-modal">` pada Dashboard (kamera depan langsung WebRTC + *fallback* unggah berkas, kompresi klien, kolom alasan dengan penghitung karakter `5–500`, banner jarak radius, dan tombol **Cek Ulang GPS**), banner status luar radius, tombol sekunder **Clock-Out Luar Area**, serta integrasi *Early Clock-Out Guard* (`pendingClockOutMode`).
- **Panduan Kalibrasi Sensor GPS Kontekstual — Gerakan Angka 8 (`resources/views/dashboard.blade.php`, `resources/css/app.css`)**:
  - Menambahkan kartu panduan non-intrusif `#gps-calibration-guide` (`showGpsCalibrationGuide`) yang hanya tampil saat sinyal GPS lemah (`isGpsWeakAccuracy`), lokasi terbaca di luar radius (`!isInsideGeofence`), atau akuisisi *timeout*/gagal (`gpsState === 'error'`), serta otomatis tersembunyi saat izin `denied`/`unsupported`, presensi hari ini selesai, sedang memeriksa GPS, atau ditutup sementara oleh pengguna (`gpsCalibrationDismissed`).
  - Dilengkapi ikon SVG lintasan angka 8 beranimasi halus (`.gps-figure8-trace` / `@keyframes gpsFigure8Trace`) yang menghormati `@media (prefers-reduced-motion: reduce)` dan tombol aksi langsung **Cek Ulang GPS** (`retryGps()`).
- **Lokalisasi ID/EN Simetris (`lang/id/attendance.php`, `lang/en/attendance.php`)**:
  - Menambahkan 13 kunci terjemahan simetris (`err_clock_out_outside_radius`, `err_clock_out_outside_radius_with_accuracy`, `outside_clock_out_note_prefix`, `btn_clock_out_outside`, `modal_clock_out_outside_title`, `clock_out_outside_radius_banner`, `clock_out_outside_reason_label`, `clock_out_outside_reason_placeholder`, `clock_out_outside_reason_min_hint`, `btn_submit_clock_out_outside`, `gps_calibration_title`, `gps_calibration_desc`, `gps_calibration_dismiss`) dengan paritas 100%.
- **Suite Pengujian Regresi `v1.7.2` (`tests/Feature/V172StrictClockOutAndGpsCalibrationTest.php`)**:
  - Menambahkan 5 pengujian fitur yang memverifikasi penolakan keras HTTP 422 Clock-Out reguler pada radius 25 m (tetap menjaga buffer *indoor drift* max 30 m & anti-spoofing > 100 m), validasi alasan & penahanan Auto DP hingga persetujuan HR + keselarasan payload Verifikasi Presensi `v1.7.1`, kombinasi Clock-In Dinas Luar dengan Clock-Out luar (`both`) maupun dalam radius (`pending_verification` tetap terjaga), isolasi sesi aktif & anti-*cross-employee* (422/403), serta render UI Dashboard + panduan kalibrasi angka 8 (`id`/`en`, `prefers-reduced-motion`, bebas `bg-white` dan emoji mentah).

### Changed
- **Pengetatan Geofence Clock-Out Reguler (`app/Http/Controllers/AttendanceController.php`, `app/Services/AttendanceGeofenceService.php`, `resources/views/dashboard.blade.php`)**:
  - Clock-Out reguler (`POST /attendance/clock-out`) kini menolak keras permintaan dari luar radius efektif dengan **HTTP 422** (`is_outside: true`, pesan diagnostik jarak/radius/akurasi melalui `AttendanceGeofenceService::formatClockOutOutsideErrorMessage()`) dan tombol Clock-Out reguler di Dashboard terkunci (`isClockOutLocked`) ketika `!isInsideGeofence`, sambil tetap menjaga aturan `geofence_radius` perusahaan dan buffer anti-spoofing `v1.7.0`.
  - Memastikan status `pending_verification` dan `is_outside_geofence` bagi staf dengan Clock-In Dinas Luar yang belum diverifikasi tetap dipertahankan saat melakukan Clock-Out reguler di dalam radius.
- **Penyelarasan Suite Pengujian Eksisting (`tests/Feature/RemediationBatch1Test.php`, `tests/Feature/V12Phase2Test.php`, `tests/Feature/V170Phase1GeofenceTest.php`)**:
  - Menyelaraskan skenario Clock-Out luar area agar terlebih dahulu memverifikasi penolakan HTTP 422 pada endpoint reguler `attendance.clockOut` sebelum menguji jalur sekunder `attendance.clock-out-outside` beserta `outside_reason` dan awalan catatan `[Clock-Out Luar Area]`.

### Upgrade / Deployment Notes
- Tidak ada migrasi database baru dan tidak ada perubahan dependensi Composer/npm (`composer.json`, `composer.lock`, `package.json`, `package-lock.json` tidak berubah) saat *upgrade* dari **v1.7.1**.
- Jalankan `git pull`, `npm run build`, dan segarkan cache rute/view/aplikasi Laravel (`php artisan optimize:clear && php artisan optimize`).

### Verified
- `npm run build` (**exit code 0**, `6.14s`, 0 peringatan *chunk size* > 500 kB):
  - `public/build/assets/app-BbN4dGeV.js` `339.14 kB` (`gzip: 105.23 kB`)
  - `public/build/assets/leaflet-src-zolJ3bEt.js` `149.90 kB` (`gzip: 43.41 kB`, *dynamic chunk*)
  - `public/build/assets/leaflet-CG6DamIu.css` `10.51 kB` (`gzip: 2.65 kB`)
  - `public/build/assets/browser-BIEleiSV.js` `25.77 kB` (`gzip: 10.01 kB`, *dynamic chunk*)
  - `public/build/assets/app-C-nQBlP4.css` `83.94 kB` (`gzip: 14.44 kB`)
- `php artisan test` lulus penuh (**exit code 0**, `64.65s`): **480 pengujian (13.000 asersi) lulus 100%**.

## [v1.7.1] - 2027-01-01

### Fixed
- **Peta *Visualisasi Radius Geofence Aktif* Abu-Abu Kosong di *Company Settings* (`resources/js/geofence-map.js`, `resources/views/settings/company.blade.php`, `resources/css/app.css`)**:
  - Memindahkan seluruh referensi instance non-primitif Leaflet, observer, timer, dan listener (`leafletLib`, `map`, `tileLayer`, `marker`, `circle`, `resizeObserver`, `syncTimer`, `boundListeners`) keluar dari `Proxy` reaktif Alpine.js ke variabel *closure* lokal di dalam factory `companyGeofenceMap`.
  - Mengeksekusi `L.map(activeCanvas, ...).setView(initialCenter, initialZoom)` langsung saat pembuatan peta sehingga `map._loaded === true` sebelum pemasangan `L.tileLayer` OpenStreetMap, atribusi `&copy; OpenStreetMap contributors`, `L.marker`, dan `L.circle` (mencegah `TypeError` pada `circle.getBounds()` sebelum peta siap).
  - Memastikan pemeriksaan visibilitas kontainer memakai `clientWidth > 0 && clientHeight > 0` dan otomatis menjalankan `map.invalidateSize({ pan: false })` + `fitBounds(circle.getBounds(), { padding: [32, 32], maxZoom: 18 })` ketika tab `all`/`attendance` kembali terlihat (`ResizeObserver` & `ensureVisibleAndInvalidate()`).
  - Mengganti penanganan galat diam-diam (*silent catch*) dengan pencatatan `console.error(...)` dan banner galat non-blokir `mapInitError` (`company.geofence_map_init_error`), serta menambahkan *fallback* nilai awal (`initialLat`, `initialLng`, `initialRadius`) hanya sebelum inisialisasi pertama selesai.
  - Menambahkan *styling* semantik untuk `.geofence-map-canvas .leaflet-popup-content-wrapper` dan `.leaflet-popup-tip` di `resources/css/app.css` agar *popup* kontras di mode terang maupun gelap sambil mempertahankan filter peredup lembut `.dark .geofence-map-canvas .leaflet-tile-pane` tanpa `invert`.
- **Ketidaksesuaian Data Clock-In vs Clock-Out pada Verifikasi Presensi (`app/Http/Controllers/AttendanceVerificationController.php`, `resources/views/attendance/verifications/index.blade.php`)**:
  - Menambahkan helper `buildVerificationPayload()` dan `formatDistanceLabel()` pada `AttendanceVerificationController::index()` (tanpa kueri database tambahan) untuk menentukan `is_clock_in_outside`, `is_clock_out_outside`, dan `violation_source` (`clock_out` | `clock_in` | `both`) secara deterministik sambil tetap menghormati aturan `geofence_radius` perusahaan apa adanya (termasuk `25 m`).
  - Mengekspos payload lengkap titik Clock-In, titik Clock-Out, serta ringkasan titik pelanggaran utama (`primary_event`, `primary_event_label`, `primary_latitude`, `primary_longitude`, `primary_has_coords`, `primary_distance_meters`, `primary_distance_label`, `primary_time`, `primary_photo_url`, `primary_photo_type`, `violation_badge_label`) beserta alias kompatibilitas mundur tanpa mengubah `clock_in_photo_path` maupun `clock_out_photo_path`.
  - Menyelaraskan tabel Verifikasi Presensi (*thumbnail*, waktu, jarak deviasi, dan lencana sumber pelanggaran) ke titik pelanggaran utama sehingga kasus Clock-In valid di dalam radius dan Clock-Out di luar radius menampilkan data serta foto Clock-Out yang sebenarnya.
  - Merefaktor modal *Inspeksi Spasial Presensi Luar* agar seluruh referensi Leaflet (`mapInstance`, `mapLayerGroup`, `tileLayer`, `mapOpenTimerId`) tersimpan di variabel *closure* lokal bebas Alpine `Proxy` dengan logging `console.error(...)` non-silent.
  - Mengubah peta modal menjadi peta multi-pin (pusat hotel + lingkaran radius perusahaan, pin pelanggaran utama dengan *popup* terbuka, dan pin sekunder/pasangan bila koordinat tersedia) dengan `mapInstance.fitBounds(...)` yang mencakup lingkaran radius dan seluruh pin, memperbarui footer koordinat/legenda, menampilkan ringkasan Clock-In vs Clock-Out, serta menambahkan *switcher* swafoto **Foto Clock-Out / Foto Clock-In** saat kedua foto tersedia.

### Changed
- **Lokalisasi ID/EN Simetris (`lang/id/attendance.php`, `lang/en/attendance.php`, `lang/id/company.php`, `lang/en/company.php`)**:
  - Menambahkan 12 kunci terjemahan simetris pada kamus `attendance` (`event_clock_in`, `event_clock_out`, `violation_source_label`, `violation_clock_out_outside`, `violation_clock_in_outside`, `violation_outside_duty_clock_in`, `violation_both_outside`, `btn_photo_clock_out`, `btn_photo_clock_in`, `gps_unavailable_short`, `map_legend_primary_violation`, `map_legend_secondary_point`) dan 1 kunci pada kamus `company` (`geofence_map_init_error`) dengan paritas 100%.
- **Suite Pengujian Regresi (`tests/Feature/V171GeofenceMapAndVerificationFixTest.php`, `tests/Feature/V170SqaRemediationTest.php`)**:
  - Menambahkan `tests/Feature/V171GeofenceMapAndVerificationFixTest.php` (3 pengujian) yang mengunci kasus Clock-In valid (`7 m`) + Clock-Out di luar radius (`74 m`) pada radius `25 m`, kasus Dinas Luar (`clock_in`) & keduanya di luar radius (`both`) beserta alur Approve/Reject, streaming kedua foto, kontrak anti-`Proxy` Leaflet, logging error non-silent, anggaran kueri `<= 15`, serta kepatuhan UI bebas `bg-white` dan emoji mentah pada locale `id` dan `en`.
  - Menyelaraskan asersi SQA #4 pada `tests/Feature/V170SqaRemediationTest.php` untuk memverifikasi teardown `mapInstance` berbasis *closure* tanpa `this.mapInstance`.

### Upgrade / Deployment Notes
- Tidak ada migrasi database baru dan tidak ada perubahan dependensi Composer/npm (`composer.json`, `composer.lock`, `package.json`, `package-lock.json` tidak berubah) saat *upgrade* dari **v1.7.0**.
- Jalankan `git pull`, `npm run build`, dan segarkan cache Laravel (`php artisan optimize:clear && php artisan optimize`).

### Verified
- `npm run build` (**exit code 0**, `3.66s`, 0 peringatan *chunk size* > 500 kB):
  - `public/build/assets/app-BbN4dGeV.js` `339.14 kB` (`gzip: 105.23 kB`)
  - `public/build/assets/leaflet-src-zolJ3bEt.js` `149.90 kB` (`gzip: 43.41 kB`, *dynamic chunk*)
  - `public/build/assets/leaflet-CG6DamIu.css` `10.51 kB` (`gzip: 2.65 kB`)
  - `public/build/assets/browser-BIEleiSV.js` `25.77 kB` (`gzip: 10.01 kB`, *dynamic chunk*)
  - `public/build/assets/app-4CxJsSaS.css` `83.67 kB` (`gzip: 14.34 kB`)
- `php artisan test` lulus penuh (**exit code 0**, `41.46s`): **475 pengujian (12.807 asersi) lulus 100%**.

## [v1.7.0] - 2027-01-01

### Added
- **Akuisisi GPS Akurasi Terbaik & Buffer Geofence Terbatas Anti-Spoofing (Fase 1)**:
  - Penyatuan kalkulasi jarak Haversine dan evaluasi geofence Clock-In/Clock-Out ke dalam `app/Services/AttendanceGeofenceService.php` (`MAX_ACCURACY_BUFFER_METERS = 30`, `MAX_RELIABLE_GPS_ACCURACY_METERS = 100.0`, `calculateAccuracyBuffer()`, `validateGeofence()`, serta formatter diagnostik terlokalisasi untuk jarak & akurasi GPS).
  - Dukungan parameter opsional `gps_accuracy` (`nullable|numeric|min:0|max:50000`) pada endpoint Clock-In, Dinas Luar (*Field Duty*), dan Clock-Out di `app/Http/Controllers/AttendanceController.php` dengan kompatibilitas mundur penuh (`null` = buffer `0`).
  - Pengambilan lokasi sisi klien pada `resources/views/dashboard.blade.php` kini menggunakan `watchPosition()` berbatas waktu (jendela pemurnian singkat dengan *early lock* `<= 15 m` di dalam *timeout* 10 detik), `maximumAge: 0`, `enableHighAccuracy: true`, pembersihan `clearWatch()` menyeluruh (`stopGpsWatch()`), pencegahan koordinat basi 60 detik (`ensureFreshGps()`), pengiriman `gps_accuracy`, tombol **Cek Ulang GPS**, serta petunjuk sinyal GPS dalam ruangan yang lemah.
  - Penambahan 6 kunci lokalisasi simetris ID/EN pada `lang/{id,en}/attendance.php` (`err_outside_radius_with_accuracy`, `system_note_clock_out_outside_with_accuracy`, `msg_clock_out_outside_pending_with_accuracy`, `gps_accuracy_label`, `gps_weak_signal_hint`, `btn_refresh_gps`).
  - Suite pengujian `tests/Feature/V170Phase1GeofenceTest.php` (6 pengujian).
- **Peta Geofence Interaktif *Lazy-Loaded* pada Pengaturan Perusahaan (Fase 2)**:
  - Modul `resources/js/geofence-map.js` memuat `leaflet` dan CSS-nya secara *lazy dynamic import* (terpisah dari *bundle* utama Vite), menggunakan *marker* `L.divIcon` SVG inline, sinkronisasi dua arah input ↔ peta presisi 7 desimal (`toFixed(7)`), penanganan `ResizeObserver` + `invalidateSize()` saat tab berpindah, *viewport* default Indonesia untuk koordinat kosong, tombol **Pusatkan ke Radius** (`fitBounds`) dan **Gunakan Lokasi Saya** (`enableHighAccuracy: true, maximumAge: 0, timeout: 10000`), serta penanganan offline/`tileerror` non-blokir.
  - Integrasi kontainer peta terisolasi (`isolate relative z-0`, `h-72 sm:h-80`) pada `resources/views/settings/company.blade.php` dan filter peredup lembut *dark mode* pada `resources/css/app.css` (`.dark .geofence-map-canvas .leaflet-tile-pane { filter: brightness(0.82) contrast(1.06) saturate(0.92); }`, tanpa `invert`).
  - Penambahan 14 kunci lokalisasi simetris ID/EN pada `lang/{id,en}/company.php` untuk seluruh kontrol dan pesan peta geofence.
  - Suite pengujian `tests/Feature/V170Phase2GeofenceMapTest.php` (5 pengujian).
- **Sinkronisasi Hari Libur Nasional Google Calendar ICS & Paginasi Kalender (Fase 3)**:
  - Layanan `app/Services/NationalHolidaySyncService.php` dengan parser RFC 5545 PHP murni (line unfolding, unescaping, ekspansi `DTEND` eksklusif, dukungan `DTSTART;TZID=...` & UTC `Z`, filter anti-*Observance*, filter opsional *Joint Leave* / Cuti Bersama, deduplikasi tanggal, serta penjaga ukuran respons maksimum `2 MB` dan keamanan tahun kabisat `addYearNoOverflow()`).
  - Konfigurasi sumber default Bahasa Inggris pada `config/services.php` (`services.national_holidays.ics_url`, override via `.env` `NATIONAL_HOLIDAYS_ICS_URL`).
  - Endpoint `POST /settings/company/holidays/sync` (`settings.company.holidays.sync`) pada `routes/web.php` & `app/Http/Controllers/CompanySettingsController.php` dengan strategi *fetch-first* sebelum `DB::transaction()`, hanya mengganti *National Holiday* pada rentang `[today, today + 1 year]` milik perusahaan target (hari libur masa lalu & *Company Special Events* tetap utuh), dan melewati kolisi tanggal dengan *Company Special Event* secara aman.
  - Paginasi tabel hari libur **10 baris per halaman** (`holidays_page`) dengan persistensi tab `holidays` & konteks perusahaan target (`super_admin`), checkbox **Sertakan Cuti Bersama** default tidak tercentang, serta modal konfirmasi singkat pada `resources/views/settings/company.blade.php`.
  - Penambahan 19 kunci lokalisasi simetris ID/EN pada `lang/{id,en}/company.php` untuk sinkronisasi, pesan galat/status, dan paginasi hari libur.
  - Suite pengujian `tests/Feature/V170Phase3HolidaysAndAutoDpTest.php` (4 pengujian).
- **Modal Rincian Saldo FEFO & Kadaluarsa Per Tipe Cuti (Fase 4)**:
  - Metode terpusat `getEmployeeBalanceBreakdown()` pada `app/Services/LeaveLedgerService.php` dengan rekonsiliasi FEFO (*First Expired, First Out*) per lot aktif, pemotongan debit parsial/desimal, pengecualian lot kadaluarsa, indikator kadaluarsa dekat (`<= 30` hari) dan kadaluarsa tepat hari ini (`days_until_expiry === 0`), serta ringkasan saldo *pending* dan estimasi saldo tersedia (`available_balance`).
  - Endpoint *lazy JSON* `GET /leaves/balance-breakdown/{leaveType}` (`leaves.balance-breakdown`) di bawah grup middleware yang sama dengan `leave.index`, dilengkapi isolasi `company_id`, proteksi anti-IDOR (mengabaikan parameter `employee_id` arbitrer), dan respons kosong aman (HTTP 200) bagi akun tanpa profil karyawan.
  - Seluruh kartu saldo *leave type* aktif pada `resources/views/leave/index.blade.php` menjadi pemicu interaktif untuk `<x-ui.modal name="leave-balance-breakdown-modal">` dengan 3 metrik ringkasan (Saldo Aktif, Sedang Pending, Estimasi Tersedia), banner defisit kondisional, tabel lot FEFO, `AbortController` + penjaga urutan *request* anti-*race condition*, serta penanganan error `401`/`419`.
  - Penambahan 24 kunci lokalisasi simetris ID/EN pada `lang/{id,en}/leave.php`.
  - Suite pengujian `tests/Feature/V170Phase4LeaveBalanceModalTest.php` (5 pengujian).
- **Suite Pengujian Regresi SQA (`tests/Feature/V170SqaRemediationTest.php`, 8 pengujian)**:
  - Mengunci seluruh 8 temuan SQA prioritas tinggi & menengah lintas Fase 1–4 (paritas 3 arah saldo cuti & sintaks PostgreSQL, konteks `targetCompany` `super_admin`, batas panjang `notes` multibyte-safe & efisiensi `syncAttendancesForHolidayAdded()`, guard *async race* peta Verifikasi Presensi, guard `visibilitychange` & reset `ensureFreshGps()`, batas ukuran/TZID/kabisat parser ICS, kesetaraan middleware rute & `available_balance < 0` / `days_until_expiry === 0`, serta guard input invalid `geofence-map.js`).

### Changed
- **Format Keterangan DP Otomatis Ringkas (`app/Services/DpCommitService.php`)**:
  - Menyederhanakan keterangan entri buku besar DP otomatis baru menjadi format **`Auto DP - {Nama Hari Libur}`** (contoh: `Auto DP - Christmas`, dengan *fallback* `Auto DP` jika kosong dan pemotongan multibyte-safe `MAX_AUTO_DP_NOTES_LENGTH = 255`), sembari menjaga idempotensi struktural anti-DP ganda terhadap entri lama maupun baru.
- **Migrasi Leaflet ke Dynamic Import (`resources/js/app.js`, `resources/views/attendance/verifications/index.blade.php`)**:
  - Menghapus impor *eager* Leaflet & aset PNG bawaan dari *bundle* utama `app.js` serta memigrasikan peta pada halaman Verifikasi Presensi ke `window.loadLeaflet()` *async* dengan *marker* SVG inline.
- **Konsolidasi Kueri Saldo Kartu Cuti (`app/Http/Controllers/LeaveRequestController.php`)**:
  - Mengonsolidasikan pemuatan saldo kartu *leave type* pada `index()` melalui `LeaveLedgerService` agar seluruh tipe cuti aktif terhitung seragam dan 100% paritas dengan modal rincian saldo tanpa menambah kueri pada render awal halaman.
- **Penyelarasan Tes Dashboard (`tests/Feature/DashboardTest.php`)**:
  - Menyesuaikan ekspektasi terhadap perilaku akuisisi GPS yang diperketat pada Dashboard.

### Fixed
- **Discrepancy Jarak Geofence Indoor Clock-In & Clock-Out**: Menghilangkan *fallback* `enableHighAccuracy: false` dan mencegah pengiriman koordinat *cache*/basi yang memicu peringatan di luar radius palsu saat berada di dalam ruangan hotel.
- **Konteks Perusahaan Target `super_admin` & Efisiensi Sync Libur**: Memastikan `CompanySettingsController` meneruskan dan mempertahankan konteks `company_id` target pada aksi sinkronisasi hari libur, redirect, dan paginasi `holidays_page`, serta mengoptimalkan pembaruan catatan/status presensi pada `syncAttendancesForHolidayAdded()` saat libur mencakup tanggal hari ini.
- **Anti-Race Condition & Anti-Memory Leak Peta Verifikasi Presensi**: Menambahkan `mapRequestSeq`, `teardownLeafletMap()` (`map.remove()` + reset `_leaflet_id`), penanganan kegagalan `loadLeaflet()`, dan `invalidateSize()` saat modal dibuka di `resources/views/attendance/verifications/index.blade.php`.
- **Guard `visibilitychange` & Validasi Input Ekstrem Peta**: Mencegah *auto-refresh loop* GPS saat izin lokasi berstatus `denied`/`unsupported`, mereset flag *loading* pada jalur error `ensureFreshGps()`, menjaga kalkulasi Haversine saat koordinat perusahaan `null`, serta mengamankan `geofence-map.js` dari nilai koordinat/radius tidak valid (`NaN`, kosong, di luar rentang).
- **Paritas 3 Arah Saldo Cuti & Kompatibilitas PostgreSQL**: Menyeragamkan perhitungan saldo antara `LeaveRequestController::index()`, `LeaveLedgerService::getBalance()`, dan `LeaveLedgerService::getEmployeeBalanceBreakdown()` berbasis zona waktu perusahaan dengan klausa `COALESCE(SUM(...), 0)` dan `CASE WHEN expires_at IS NULL` yang aman untuk PostgreSQL.

### Security & Performance
- **Proteksi Anti-Spoofing Geofence**: Membatasi buffer akurasi GPS maksimal `30 m` dan menonaktifkannya (`buffer = 0`) apabila `gps_accuracy > 100 m`.
- **Isolasi Tenant & Anti-IDOR Rincian Saldo**: Endpoint `GET /leaves/balance-breakdown/{leaveType}` selalu mengikat `company_id` aktif dan profil karyawan milik `auth()->user()`, mengabaikan parameter `employee_id` dari klien.
- **Penjaga Ukuran Respons ICS (`MAX_ICS_BYTES = 2 MB`)**: Menolak feed eksternal berukuran abnormal sebelum parsing tanpa menghapus data hari libur eksisting.
- **Pemisahan Bundle Vite (*Chunk Splitting*)**: Memisahkan `leaflet` ke *dynamic chunk* tersendiri sehingga *bundle* utama JS turun menjadi **`338.81 kB`** (**-141.12 kB** dibanding `v1.6.2` `479.93 kB`, 0 peringatan *chunk size* Rollup).

### Upgrade / Deployment Notes
- Tidak ada migrasi database baru dan tidak ada perubahan dependensi Composer/npm (`composer.json`/`composer.lock`/`package.json`/`package-lock.json` tidak berubah) saat *upgrade* dari **v1.6.2**.
- **Wajib menjalankan `npm run build`** saat *deploy* karena penambahan modul *lazy-loaded* `resources/js/geofence-map.js` dan pemisahan *dynamic chunk* Leaflet, diikuti penyegaran cache Laravel (`php artisan optimize:clear && php artisan optimize`).
- Pastikan server produksi memiliki akses keluar HTTPS (`443`) ke `calendar.google.com` untuk fitur sinkronisasi *National Holiday* (opsional dapat di-override via variabel `.env` `NATIONAL_HOLIDAYS_ICS_URL`).
- Pastikan browser klien memiliki akses ke `tile.openstreetmap.org` untuk memuat *tile* peta interaktif Geofence pada *Company Settings* dan Verifikasi Presensi.

### Verified
- `npm run build` (**exit code 0**, `7.62s`, 0 peringatan *chunk size* > 500 kB):
  - `public/build/assets/app-Bv0ij_2u.js` `338.81 kB` (`gzip: 104.87 kB`)
  - `public/build/assets/leaflet-src-CwkiTUEs.js` `149.90 kB` (`gzip: 43.41 kB`, *dynamic chunk*)
  - `public/build/assets/leaflet-CG6DamIu.css` `10.51 kB` (`gzip: 2.65 kB`)
  - `public/build/assets/browser-BNphACqc.js` `25.77 kB` (`gzip: 10.01 kB`, *dynamic chunk*)
  - `public/build/assets/app-BBTuTiW2.css` `83.43 kB` (`gzip: 14.31 kB`)
- `php artisan test` lulus penuh (**exit code 0**, `60.67s`): **472 pengujian (12.650 asersi) lulus 100%**.

## [v1.6.2] - 2026-12-29

### Added
- **Multi-Tag Priority Fallback Berurutan pada Builder QR (`tag_ids`)**:
  - Perluasan `app/Services/UserQrPayloadResolver.php` dengan helper statis `extractOrderedTagIds(array $field)` dan evaluasi `resolveTagSegment()` berurutan (*first-match wins* `#1 → #2 → #3 → ...`): tag pertama yang dimiliki karyawan dipakai (berhenti pada kecocokan pertama), dan bila tidak ada yang cocok jatuh ke `default_value` dengan tetap menghormati `max_length`, `length_mode` (`fit`/`pad_right`), serta aturan `""` vs `" "`. Untuk menampilkan 2 tag sekaligus, admin tetap menambahkan field `tag` terpisah.
  - UI pemilih multi-tag berurutan pada `resources/views/settings/company.blade.php` & `resources/js/qr.js`: *chip/pill* prioritas bernomor urut (`#1`, `#2`, ...) dengan tombol geser kiri/kanan, tombol hapus per tag, penanda *orphan* amber (`isTagIdOrphan`), dropdown tambah tag terfilter (`availableTagsForField`), petunjuk prioritas ringkas, serta paritas *live preview* dengan `UserQrPayloadResolver`.
  - Penambahan kunci lokalisasi simetris pada `lang/id/company.php` dan `lang/en/company.php` (`qr_field_tag_label`, `qr_field_tag_placeholder`, `qr_field_tag_priority_hint`, `qr_field_tag_empty`, `qr_field_tag_move_left`, `qr_field_tag_move_right`, `qr_field_tag_remove`).
  - Penambahan suite pengujian `tests/Feature/V162QrMultiTagPriorityTest.php` (5 skenario mencakup rantai prioritas 3 tag, 2 field `tag` terpisah `HOD-DW`, validasi/deduplikasi/isolasi tenant/kontrol panjang, hapus tag parsial vs total, serta kompatibilitas legacy `tag_id` + backup/restore).

### Changed
- **Validasi Kanonis `tag_ids` & Kompatibilitas Legacy `tag_id` (`CompanySettingsController::updateQr`, `CompanyRestoreService`)**:
  - Validasi `PUT /settings/company/qr` menerima `qr_template_fields.*.tag_ids` (serta input lama `tag_id` tunggal yang dinormalisasi otomatis), menolak HTTP 422 bila kosong atau mengandung tag lintas tenant, dan menyimpan format kanonis `tag_ids` yang terdeduplikasi mempertahankan urutan pilihan pertama.
  - `app/Services/CompanyRestoreService.php` meremapping seluruh elemen `tag_ids` dengan urutan prioritas tetap terjaga dan mengonversi payload backup legacy ber-`tag_id` tunggal ke format kanonis `tag_ids`.
  - Penyelarasan 2 asersi pada `tests/Feature/V160Phase3Test.php` ke struktur kanonis `tag_ids`.

### Fixed
- **Pembersihan Parsial Saat Menghapus Tag (`CompanySettingsController::destroyTag`)**:
  - Di dalam transaksi `lockForUpdate()`, menghapus tag yang dipakai pada field `tag` multi-pilihan kini hanya mengeluarkan ID tag tersebut dari `tag_ids` sambil mempertahankan urutan prioritas tag tersisa (`[T1, T2, T3]` hapus `T2` → `[T1, T3]`), dan hanya menghapus baris field apabila `tag_ids` menjadi kosong (`[]`).

### Upgrade / Deployment Notes
- Tidak ada migrasi database baru dan tidak ada dependensi Composer/npm baru pada patch **v1.6.2**.
- Untuk *upgrade* dari **v1.6.1**: cukup jalankan `git pull`, `npm run build`, dan segarkan cache Laravel (`php artisan optimize:clear && php artisan optimize`). Data lama yang masih menyimpan `tag_id` tunggal tetap kompatibel penuh.

### Verified
- `npm run build` (**exit code 0**, `3.91s`, `app-uhQpexg5.js` `479.93 kB`, `browser-BUZhD0ka.js` `25.77 kB`, 0 peringatan *chunk size*).
- `php artisan test` lulus penuh (**exit code 0**, `40.44s`): **444 pengujian (11.974 asersi) lulus 100%**.

## [v1.6.1] - 2026-12-28

### Changed
- **Penyeragaman Kode Tag Sistem (`CASUAL` → `CAS`, `DAILY_WORKER` → `DW`)**:
  - Memperbarui definisi `code` pada `database/seeders/DefaultTagSeeder.php` dari `DAILY_WORKER` → `DW` dan `CASUAL` → `CAS` agar selaras dengan `system_code`, sambil tetap mempertahankan label tampilan manusiawi **`Daily Worker`** dan **`Casual`**.
  - Memperbarui contoh placeholder kode tag (`tag_placeholder_code`) pada `lang/id/company.php` (`Contoh: DW`) dan `lang/en/company.php` (`e.g. DW`) dengan paritas kamus 100%.
  - Memperbarui fixture dan asersi kode tag pada `tests/Feature/V11Phase1Test.php` menjadi `DW` dan `CAS`.

### Added
- **Migrasi In-Place Anti-Kolisi (`database/migrations/2026_12_28_000003_v161_rename_system_tag_codes.php`)**:
  - Memperbarui `tags.code` secara *in-place* di dalam `DB::transaction()` tanpa menghapus/menyisipkan ulang baris sehingga **`tags.id` tetap utuh** dan seluruh relasi `employee_tags`, `work_schedules.duty_tag_id`, serta `companies.qr_template_fields` tidak terputus (`UserQrPayloadResolver` langsung memancarkan kode **`CAS`** dan **`DW`**).
  - Menyertakan penjaga kolisi per `company_id` (melempar `RuntimeException` deskriptif dan membatalkan transaksi bila terdapat tag lain dengan kode target `CAS`/`DW`, termasuk pengecekan baris *soft-deleted* bila skema menggunakannya), bersifat idempoten untuk DB kosong maupun yang sudah memakai `CAS`/`DW`, serta menyediakan `down()` simetris dengan pemeriksaan kolisi yang sama.
- **Suite Pengujian Regresi (`tests/Feature/V161SystemTagCodesTest.php`)**:
  - Memverifikasi rename *in-place* + idempotensi, keutuhan relasi `employee_tags`/`duty_tag_id`/`qr_template_fields` + output `UserQrPayloadResolver` (`CAS|DW`), proteksi *system tag* & RBAC (`assignableByManager`, blok hapus 422, imutabilitas `system_code`), rollback atomik penjaga kolisi, hasil `DefaultTagSeeder`, dan pembalikan `down()`.

### Upgrade / Deployment Notes
- Jalankan `php artisan migrate --force` untuk menerapkan migrasi `2026_12_28_000003_v161_rename_system_tag_codes`.
- Sebelum migrasi di produksi, pastikan tidak ada **tag kustom** berkode `CAS` atau `DW` di dalam `company_id` yang sama dengan tag sistem `CASUAL` atau `DAILY_WORKER`; jika ada kolisi, migrasi akan berhenti dengan `RuntimeException` deskriptif tanpa kehilangan data.

### Verified
- `npm run build` (**exit code 0**, `4.03s`, `app-k7Qv3iTE.js` `478.78 kB`, `browser-BEkCQC2B.js` `25.77 kB`, 0 peringatan *chunk size*).
- `php artisan test` lulus penuh (**exit code 0**, `41.46s`): **439 pengujian (11.910 asersi) lulus 100%**.

## [v1.6.0] - 2026-12-28

### Added
- **Sinkronisasi Cuti ke Roster Bawaan (`LeaveRosterSyncService` & `roster_snapshot`)**:
  - Penambahan `app/Services/LeaveRosterSyncService.php` dan migrasi `2026_12_28_000001_v160_phase1_dp_terminology_and_leave_roster_snapshot.php` (kolom nullable `jsonb` `leave_requests.roster_snapshot` serta pembaruan data idempoten nama tipe cuti `DP` menjadi `Day Off Payment (DP)`).
  - Penguncian jadwal cuti disetujui kini menggunakan representasi `OFF` bawaan proyek (`shift_id = null`, `notes = 'LEAVE:...'`) sehingga tidak pernah menciptakan baris permanen baru di tabel `shifts`.
- **Modal Ekspor Riwayat Presensi CSV & PDF A4 Landscape (`AttendanceExportService`, `barryvdh/laravel-dompdf`)**:
  - Penambahan `app/Services/AttendanceExportService.php` sebagai sumber data tunggal berurutan kronologis harian (`date ASC`, `employee_name ASC`, `row_order`, `clock_in_at ASC`) yang menerapkan isolasi tenant dan RBAC identik dengan halaman Riwayat Presensi.
  - Penambahan template Blade cetak `resources/views/attendance/export-pdf.blade.php` (A4 Landscape, `thead` berulang, CSS eksplisit tanpa `bg-white`) dengan paket `barryvdh/laravel-dompdf` (`^3.1`).
  - Integrasi `<x-ui.modal>` Ekspor pada `resources/views/attendance/index.blade.php` dengan pilihan format `csv` (default) / `pdf`, dua *checkbox* opsional yang default tidak tercentang (`include_day_off`, `include_leave`), ringkasan filter aktif, *fallback* otomatis ke bulan berjalan saat tanggal kosong ketika merge aktif, serta pengunduhan aman via `fetch + Blob`.
  - Aturan kolom Keterangan: baris **Cuti** menampilkan `{Nama Jenis Cuti} — {alasan}` (tanpa tanda pisah bila alasan kosong), sedangkan baris **Day Off** memakai `__('roster.day_off_label')` dengan kolom Keterangan kosong.
- **Sistem QR Dinamis Perusahaan & Modal QR Dashboard (`UserQrPayloadResolver`, `qrcode`)**:
  - Penambahan migrasi `2026_12_28_000002_v160_phase3_company_qr_builder_and_user_custom_qr.php` (`companies.qr_enabled` default `false`, `companies.qr_allow_user_custom` default `false`, `companies.qr_template_fields` `jsonb`, dan `users.custom_qr_value` `varchar(255)`).
  - Penambahan `app/Services/UserQrPayloadResolver.php` untuk merakit string QR dari 8 tipe field (`static_string`, `name`, `department_code`, `email`, `username`, `phone_number`, `join_date` berformat `DD/MM/YYYY`, dan `tag` berupa kode tag) yang digabung langsung tanpa pemisah otomatis dengan kolom `default_value` opsional.
  - **Kontrol Panjang Field Dinamis (`max_length` & `length_mode`)**: 7 field dinamis mendukung batas panjang karakter multibyte-safe UTF-8 (`1–255`) serta mode `'fit'` (*Menyesuaikan*) atau `'pad_right'` (*Tambah spasi di belakang*, wajib disertai `max_length`). Nilai aktual + `default_value` yang benar-benar kosong (`""`) dilewati (0 karakter), sedangkan `default_value = " "` dipertahankan dari `TrimStrings` melalui `bootstrap/app.php` sehingga menghasilkan kolom *fixed-width* pada mode `pad_right`.
  - Penambahan Dynamic Field Builder & Live Preview di `resources/views/settings/company.blade.php` (`PUT /settings/company/qr`, `:key="field._uid"`, `whitespace-pre-wrap`, indikator total karakter) serta tombol QR berlatar aksen tema (`#btn-open-dashboard-qr`, `bg-brand` dengan teks/ikon adaptif `--color-brand-fg`) dan Modal QR interaktif di `resources/views/dashboard.blade.php` (`GET /dashboard/qr`, `PUT /dashboard/qr/custom`, unduhan PNG sisi klien via `qrcode`, status `"QR tidak diset"`, serta input *custom QR* ber-placeholder default perusahaan).
- **Cakupan Uji Otomatis Rilis v1.6.0**:
  - Penambahan 4 suite *feature test* baru: `tests/Feature/V160Phase1Test.php`, `V160Phase2Test.php`, `V160Phase3Test.php`, dan `V160SqaRemediationTest.php`, serta penyelarasan asersi terkait pada `AttendanceExportTest`, `LeaveApprovalWorkflowTest`, `V11Phase1Test`, `V13Phase2Test`, dan `WorkScheduleDataLayerTest`.

### Changed
- **Pembersihan Label "Libur DP" pada Shift `OFF` Manual**: Menghapus keterangan/embel-embel `DP` pada label, badge, legenda, dan dropdown shift `OFF` bawaan manual di Roster, JavaScript, dan kamus ID/EN sambil mempertahankan penanda cuti `LEAVE:DP` yang sah.
- **Migrasi Istilah "Day of Payment" → "Day Off Payment"**: Penyeragaman istilah tampilan menjadi `Day Off Payment` / `Day Off Payment (DP)` di kamus bahasa ID/EN, antarmuka Cuti/Buku Besar, dan migrasi data `leave_types` tanpa mengubah kode internal `DP` maupun riwayat ledger.
- **Tombol Ekspor Riwayat Presensi & Header Dashboard**: Mengganti tombol langsung CSV pada Riwayat Presensi menjadi pemicu Modal Ekspor, serta mengganti tombol *Onboard New Staff* di header Dashboard menjadi tombol QR yang tampil untuk seluruh peran selama `qr_enabled = true` (fitur tambah staf tetap tersedia di menu *Staff Directory*).
- **Backup & Restore Lintas Tenant (`CompanyRestoreService`)**: Menambahkan remapping `tag_id` pada `companies.qr_template_fields`, pelestarian konfigurasi QR (`max_length`/`length_mode`, `users.custom_qr_value`), serta remapping FK segmen *split shift* bersarang di `leave_requests.roster_snapshot` (`shift_id`, `duty_tag_id`, `created_by`).

### Fixed
- **Pembersihan Orphan `tag_id` Saat Hapus Tag (`CompanySettingsController::destroyTag`)**: Menghapus referensi field `tag` yatim di `companies.qr_template_fields` secara atomik (`lockForUpdate()`) saat tag dihapus, disertai indikator peringatan `isOrphanTag` pada UI *Company Settings*.
- **Pemulihan `roster_snapshot` Saat Shift Master Terhapus (`LeaveRosterSyncService`)**: Menyimpan *fallback* `effective_start_time` & `effective_end_time` pada snapshot jadwal kerja non-`OFF` sehingga rollback setelah shift asli dihapus permanen memulihkan jadwal jam kustom (`isOff() === false`, bukan Day Off palsu), sekaligus menangani cuti legacy `roster_snapshot = null`.
- **Paritas Zona Waktu, Preseden Hari Libur & Penanganan Error Modal Export**: Menggunakan interval half-open `[startOfDay, nextDayStartOfDay)` pada `AttendanceExportService` untuk paritas PostgreSQL `timestampTz` dan SQLite lintas tengah malam non-UTC, menjaga hari `OFF` mingguan di dalam rentang cuti multi-hari agar tidak salah tercetak sebagai Cuti, serta menangani respons non-JSON dan sesi kedaluwarsa (`401`/`419`) pada handler `fetch` Modal Ekspor.
- **Ketahanan Edge Cases QR**: Penanganan null-safe `UserQrPayloadResolver` untuk akun tanpa profil `employee`, sanitasi `download_filename` via `Str::slug` (`qr-{slug}.png`), penjaga `is_configured` berbasis `trim($resolvedPayload) !== ''`, dan pesan galat terlokalisasi saat `QRCode.toDataURL` gagal (mis. melebihi kapasitas byte QR).

### Security & Performance
- **Pengerasan Keamanan & Batas Memori DomPDF**: Menetapkan `isRemoteEnabled => false` dan `isPhpEnabled => false` melalui konstanta `AttendanceExportService::PDF_OPTIONS`, serta menurunkan `MAX_PDF_ROWS` dari `2000` menjadi `500` berdasarkan *benchmark* terisolasi (~`3.60s` / puncak memori ~`210 MB` pada 500 baris; 2.000 baris mengalami OOM `512 MB`).
- **Sanitasi CSV Formula Injection & UTF-8 BOM**: Ekspor CSV menyertakan BOM UTF-8 (`\xEF\xBB\xBF`) dan `AttendanceExportService::sanitizeCsvCell()` menetralkan karakter formula (`=`, `+`, `\-`, `@`) termasuk yang didahului spasi, tab, atau newline tanpa mengubah angka/tanggal/jam normal.
- **Lazy Dynamic Import `qrcode` (`resources/js/qr.js`)**: Mengubah impor statis `qrcode` menjadi *cached dynamic import* sehingga pustaka QR terpecah ke *chunk* terpisah (`browser-BEkCQC2B.js`, `25.77 kB`) dan *chunk* JS utama Vite turun menjadi `478.78 kB` (`gzip: 145.33 kB`, 0 peringatan Rollup > 500 kB).

### Upgrade / Deployment Notes
- **Dependensi Baru**: Jalankan `composer install --no-dev` (`barryvdh/laravel-dompdf` `^3.1`; pastikan ekstensi PHP `gd`, `dom`, dan `mbstring` aktif) serta `npm ci && npm run build` (`qrcode` `^1.5.4`).
- **Migrasi Database**: Jalankan `php artisan migrate --force` untuk menerapkan 2 migrasi aditif v1.6.0 (`leave_requests.roster_snapshot` + pembaruan idempoten label tipe cuti `DP`, serta kolom QR pada `companies` dan `users` dengan default `qr_enabled = false`).
- **Rekomendasi PHP-FPM**: Atur `memory_limit` server produksi di kisaran `384M`–`512M` mengingat puncak memori *benchmark* DomPDF pada batas `MAX_PDF_ROWS = 500` mencapai sekitar `210 MB`.
- **Pengingat Upgrade dari < v1.5.0**: Pastikan cron `php artisan schedule:run` per menit (`attendance:send-reminders`) dan *queue worker* tetap aktif.

### Verified
- `npm run build` (**exit code 0**, `4.33s`, `app-k7Qv3iTE.js` `478.78 kB`, `browser-BEkCQC2B.js` `25.77 kB`, 0 peringatan *chunk size*).
- `php artisan test` lulus penuh (**exit code 0**, `40.99s`): **433 pengujian (11.866 asersi) lulus 100%**.

## [v1.5.1] - 2026-12-25

### Changed
- **Perluasan Tinggi Vertikal Modal "Jadwal Hari Ini" & Prop `:fullHeight` (`resources/views/components/ui/modal.blade.php`, `resources/views/dashboard.blade.php`)**:
  - Penambahan prop opt-in `:fullHeight` (default `false`) pada `<x-ui.modal>` sehingga modal lain tetap mempertahankan `max-h-[70dvh] overflow-y-auto`, sementara mode `fullHeight` menerapkan padding luar vertikal `py-3 sm:py-5`, tinggi responsif `h-[90vh] supports-[height:1dvh]:h-[90dvh] max-h-[92vh] supports-[height:1dvh]:max-h-[92dvh] flex flex-col overflow-hidden`, header/footer `shrink-0`, serta kontainer isi `flex-1 min-h-0 flex flex-col overflow-hidden`.
  - Pengaktifan `:fullHeight="true"` pada `today-schedules-modal` dan penghapusan batas `max-h-[65dvh]` pada kontainer scroll tabel jadwal (`flex-1 min-h-0 overflow-x-auto overflow-y-auto`) dengan urutan vertikal **Header** → **Tabel/Timeline Jadwal** → **Jumlah Staf Masuk** → **Panel *Collapsible* Filter Shift**.
- **Panel *Collapsible* Filter Shift di Bawah Baris Jumlah Staf (`resources/views/dashboard.blade.php`, `lang/id/dashboard.php`, `lang/en/dashboard.php`)**:
  - Pemindahan blok filter shift (`data-today-shift-filter-bar`) ke bawah baris total staf unik (`data-today-schedules-footer`).
  - Penambahan state awal `shiftFilterOpen: false` pada `todaySchedulesModalFilter` yang di-reset bersama `selectedShiftKeys` melalui `resetModalState()` setiap modal dibuka/ditutup (`@open-modal.window`, `@close-modal.window`, dan event native `dialog` `close`).
  - Penambahan tombol *toggle* aksesibel (`data-today-shift-filter-toggle`, `:aria-expanded`, `aria-controls="today-shift-filter-panel"`, ikon chevron `rotate-180`), lencana jumlah shift terpilih serta tombol reset cepat (`data-today-shift-filter-reset`, `@click.stop="resetFilter()"`) yang tetap terlihat saat panel terlipat, batas tinggi scroll `max-h-36 overflow-y-auto` pada `#today-shift-filter-panel` (`x-collapse`), dan kunci terjemahan simetris `today_shift_filter_show` & `today_shift_filter_hide`.
- **Penyempurnaan Label Tab Pengaturan Notifikasi (`lang/id/pwa.php`, `lang/en/pwa.php`)**:
  - Penyederhanaan nilai `notifications_tab_preferences` dari `Pengaturan Push` / `Push Settings` menjadi `Pengaturan` / `Settings` secara simetris pada kamus ID dan EN.

### Added
- **Cakupan Uji Otomatis Rilis v1.5.1**:
  - Penambahan *feature test suite* `tests/Feature/V151TodayModalLayoutTest.php` untuk memverifikasi layout vertikal memanjang, urutan DOM ketat, state awal & aksesibilitas filter *collapsible*, penyembunyian blok filter saat `available_shifts` kosong, kepatuhan token semantik tanpa `bg-white`/emoji mentah, dan kompatibilitas modal standar.
  - Pembaruan asersi kelas scroll tabel jadwal dashboard (`max-h-[65dvh]` → `flex-1 min-h-0`) pada `tests/Feature/DashboardScheduleTest.php` dan `tests/Feature/V140Phase4Test.php`.

### Verified
- `npm run build` dan `php artisan test` lulus penuh: **400 pengujian (10.987 asersi) lulus 100%**.

## [v1.5.0] - 2026-12-25

### Added
- **Filter Multi-Select Shift Interaktif & Total Staf Unik pada Modal "Jadwal Hari Ini" (`DashboardController`, `dashboard.blade.php`)**:
  - Perluasan `DashboardController::resolveTodaySchedulesData()` untuk menyertakan `available_shifts` dan `shift_filter_key` deterministik bagi shift template, *overnight shift* lanjutan dari kemarin, maupun jadwal jam kustom tanpa `shift_id`.
  - Penambahan filter tombol/pill *multi-select* shift berbasis Alpine.js (`selectedShiftKeys`, tombol reset saat aktif) dan bar footer penghitung **total staf masuk hari ini** berbasis karyawan unik (`employee_id`) yang berubah reaktif mengikuti filter serta kebal terhadap penghitungan ganda pada shift malam beruntun.
- **Kontrol On/Off Notifikasi WebPush per Modul Ringkas & Registri Terpusat (`WebPushNotificationRegistry`, `UserNotificationPreference`, `WebPushService`, `PushSubscriptionController`)**:
  - Penambahan tabel `user_notification_preferences` (migrasi `2026_12_25_000001_create_user_notification_preferences_table`) beserta model `UserNotificationPreference` dan helper pewarisan default tanpa perlu *backfill*.
  - Pemetaan terpusat seluruh pemanggil `WebPushService` ke modul ringkas pada `app/Support/WebPushNotificationRegistry.php`, visibilitas berbasis peran (modul persetujuan/verifikasi tim disembunyikan dari peran dasar `user`), pencegatan *batch* nol N+1 khusus kanal **WebPush** (notifikasi *in-app* tetap tercipta), serta proteksi ketat **`always_on`** pada modul `broadcast_message` di backend dan UI terkunci di panel menu Notifikasi.
  - Penambahan endpoint terautentikasi `GET` & `PUT|PATCH /notifications/preferences` dengan validasi anti-tampering dan isolasi `auth()->id()`.
- **Pengingat Absen Terpisah Clock In & Clock Out via WebPush Saja (`AttendanceReminderService`, `SendAttendanceRemindersCommand`)**:
  - Penambahan 4 kolom konfigurasi reminder pada `user_notification_preferences` (migrasi `2026_12_25_000002_add_attendance_reminders_to_user_notification_preferences_table`) dengan default **Clock In aktif `-15` menit** dan **Clock Out nonaktif `0` menit** (rentang `-120` s.d. `+120` menit), serta tabel anti-duplikasi `attendance_reminder_logs` (migrasi `2026_12_25_000003_create_attendance_reminder_logs_table`) berindeks unik `['work_schedule_id', 'reminder_type']`.
  - Penambahan command `attendance:send-reminders` terjadwal `everyMinute()->withoutOverlapping()` di `routes/console.php` dengan evaluasi jendela 3 hari (`yesterday`, `today`, `tomorrow`) sesuai zona waktu perusahaan, jendela toleransi 5 menit, klaim atomik `insertOrIgnore`, *smart suppression* (melewati Clock In bila sudah masuk; melewati Clock Out bila belum masuk, sudah pulang, atau *auto-closed*), serta pengiriman **WebPush-only** non-blocking melalui queue (`SendWebPushNotificationJob` dengan `persistInApp: false`) dan **0 baris** `UserNotification`.
  - Integrasi blok pengaturan **Pengingat Absen** (sakelar terpisah Clock In/Out, input menit `0–120`, pemilih *Sebelum*/*Sesudah*) pada tab Pengaturan Push di modal Pusat Notifikasi.
- **Mesin *Broadcast Message*, `@username` Picker & Modal Auto-Open Pasca Presensi (`BroadcastMessageService`, `BroadcastMessageController`, `AttendanceController`, `layouts/app.blade.php`, `resources/js/pwa.js`)**:
  - Penambahan tabel `broadcast_messages` (migrasi `2026_12_25_000004_create_broadcast_messages_table`) dan `broadcast_message_recipients` (migrasi `2026_12_25_000005_create_broadcast_message_recipients_table`) beserta model `BroadcastMessage` dan `BroadcastMessageRecipient`.
  - Penambahan endpoint `GET /notifications/broadcasts/recipients` (`@username` picker terisolasi `company_id`), `POST /notifications/broadcasts` (RBAC `manager`+, 3 target `department`/`company`/`specific` mengecualikan pengirim, judul opsional dengan fallback terlokalisasi), dan `GET /notifications/broadcasts/{broadcastMessage}` (anti-leak HTTP 403 untuk penerima berstatus `pending`, sinkronisasi `read_at` dan `UserNotification`).
  - Dukungan 3 mode pemicu (`immediate`, `after_clock_in` reguler & dinas luar `clockInOutside`, `after_clock_out` termasuk *overnight*) dengan kedaluwarsa harian `valid_date`, *fallback* `fallback_immediate` bagi staf yang sudah presensi hari ini, pengiriman instan *always-on* untuk WebPush, modal viewer global (`broadcast-message-modal`) berantrean multi-pesan, dan deep-link `/dashboard?open_broadcast={id}` dengan pembersihan query via `window.history.replaceState(...)`.
- **Cakupan Uji Otomatis Rilis v1.5.0**:
  - Penambahan 5 suite *feature test* baru: `tests/Feature/V150Phase1Test.php`, `V150Phase2Test.php`, `V150Phase3Test.php`, `V150Phase4Test.php`, dan `V150QaRemediationTest.php`, serta perluasan `tests/Feature/LeaveAnniversaryAccrualTest.php`.

### Changed
- **Pembersihan Label *Sprint / Agile / Scrum***: Pembersihan sisa label fase pengembangan pada tampilan UI dan kamus bahasa (`lang/id/{common,dashboard,pwa}.php`, `lang/en/{common,dashboard,pwa}.php`) dengan paritas terjemahan 100%.
- **Dukungan Jadwal Jam Kustom (`shift_id = null`)**: Penyelarasan penanganan `WorkSchedule::isOff()` tanpa asumsi `$schedule->shift !== null` pada `WorkSchedule::toMatrixPayload()`, `PwaController`, `resources/views/dashboard.blade.php`, `resources/views/attendance/index.blade.php`, dan `resources/views/attendance/verifications/index.blade.php`.

### Fixed
- **Pengerasan QA Pra-Rilis**:
  - Pemindahan pengiriman HTTP WebPush pada `BroadcastMessageService::deliverTriggeredForUser()` ke `DB::afterCommit()` di luar transaksi `lockForUpdate()` melalui helper `WebPushService::deliverWebPushForNotification()`.
  - Pencegahan kebocoran `session()->flash('triggered_broadcasts')` pada request AJAX JSON di `AttendanceController::deliverTriggeredBroadcasts()`.
  - Penyelarasan *fallback* `after_clock_out` pada `BroadcastMessageService` agar turut mengenali presensi *auto-closed missing clock-out* hari yang sama, konsisten dengan `AttendanceReminderService`.
  - Penambahan *sequence guard* (`_broadcastSearchSeq`) terhadap *race condition* fetch, penutupan `@click.outside` dan `@keydown.escape.prevent.stop` pada `@username` picker, serta konversi batas `timestampTz` eksplisit UTC ISO-8601 pada PostgreSQL untuk paritas lintas zona waktu non-UTC.
- **Akrual Cuti Ulang Tahun Kerja (`AccrueAnniversaryLeaveCommand`, `LeaveLedgerService`)**: Pembatasan pengecekan duplikasi `accrual_year` berdasarkan `reference_type` (`anniversary_accrual` vs `annual_accrual` warisan) sehingga akrual ulang tahun kerja pada tahun kalender yang sama tidak terblokir dan tetap idempoten.

### Documentation & Operational Notes
- Pembaruan tabel jadwal cron harian `00:15` pada `docs/HETZNER_CLOUDFLARE_DEPLOYMENT.md` dari `leave:accrue-annual` ke `leave:accrue-anniversary` (masa berlaku 18 bulan).
- **Catatan Operasional Produksi**: Jalankan `php artisan migrate`, pastikan cron per menit `php artisan schedule:run` aktif untuk `attendance:send-reminders`, dan pastikan *queue worker* (`oatcake-queue`) berjalan untuk memproses `SendWebPushNotificationJob` secara non-blocking.

### Verified
- `npm run build` dan `php artisan test` lulus penuh: **397 pengujian (10.932 asersi) lulus 100%**.

## [v1.4.0] - 2026-12-13

### Added
- **System Tag `VIEW_ALL_LEAVES` & Akses Read-Only Cuti/Buku Besar (`Tag`, `LeaveRequestPolicy`, `LeaveRequestController`)**:
  - Penambahan *system tag* `VIEW_ALL_LEAVES` melalui `Tag::SYSTEM_CODE_VIEW_ALL_LEAVES`, `DefaultTagSeeder`, `CompanySettingsController`, migrasi idempoten `2026_12_13_000003_seed_view_all_leaves_system_tag`, serta kamus dwi-bahasa (`lang/id/{roster,company,leave,staff}.php` dan `lang/en/{roster,company,leave,staff}.php`).
  - Pemegang tag `VIEW_ALL_LEAVES` (termasuk peran `user`) memiliki akses **murni read-only** lintas departemen dalam satu `company_id` untuk daftar cuti, detail/lampiran/cetak bukti A4, serta modal Buku Besar Cuti (`resources/views/leave/index.blade.php`), sementara seluruh aksi mutasi (`approveTier1`, `approveTier2`, `reject`, `rollbackApproval`, `update`, `cancel`, `adjustLedger`) tetap terkunci (`HTTP 403`) dan form penyesuaian manual di modal Buku Besar tampil dinamis hanya untuk karyawan target yang lolos `LeaveLedgerPolicy::adjust()`.
- **Tata Kelola *System Tags* & Pemisahan Tag Operasional `CAS`/`DW`/`OJT` (`Tag`, `StaffProvisioningController`, Form Requests)**:
  - Pemisahan eksplisit pada `app/Models/Tag.php`: 5 *restricted system tags* (`HOD`, `MOD_ELIGIBLE`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`, `VIEW_ALL_LEAVES` via `RESTRICTED_SYSTEM_CODES` / `isRestrictedSystemTag()` / `scopeRestrictedSystem()`) tersembunyi di Create & Edit Staff bagi `manager`/`admin_staff`, ditolak bila disisipkan melalui payload (`StoreEmployeeUserRequest`, `UpdateEmployeeRequest`), dan otomatis dipertahankan (`preserve on edit`) saat staf diedit oleh `manager`/`admin_staff`.
  - Tag bawaan operasional (`CAS`, `DW`, `OJT` via `OPERATIONAL_SYSTEM_CODES` / `scopeAssignableByManager()`) tetap dapat dilihat, ditambahkan, maupun dilepas bebas oleh `manager` dan `admin_staff` di halaman Create & Edit Staff (`resources/views/staff/create.blade.php`, `resources/views/staff/edit.blade.php`), sambil tetap terlindungi dari penghapusan pada Pengaturan Perusahaan (`isSystemTag()`).
- **Staff Directory Card/List Toggle, Modal Detail & Multi-Select Tag Filter (`routes/web.php`, `StaffProvisioningController`, `resources/views/staff/index.blade.php`)**:
  - Penambahan tombol peralihan mode **List** dan **Card** dengan persistensi `localStorage` (`oatcake.staff.viewMode`), kartu ringkas (foto kiri, nama interaktif/jabatan/tag maksimal 3 badge + `+N` di kanan), serta klik nama pemicu modal detail di mode List maupun Card.
  - Penambahan endpoint detail aman `GET /staff/{employee}` (`staff.show`, `Gate::authorize('view', $employee)`, isolasi `company_id`, tanpa atribut sensitif akun) yang mengisi modal info lengkap karyawan beserta tombol footer berbasis `EmployeePolicy` (**Edit** & **Hapus/Nonaktifkan**).
  - Penambahan filter multi-select Tag pada Staff Directory mengikuti pola modal tag halaman Roster, terintegrasi dengan pencarian teks, filter departemen, dan paginasi `withQueryString()` di atas kueri terisolasi tenant, departemen, dan peringkat peran.
- **Overnight Shift Lintas Hari di Modal "Jadwal Hari Ini" Dashboard (`WorkSchedule`, `DashboardController`, `resources/views/dashboard.blade.php`)**:
  - Penambahan helper `WorkSchedule::isOvernightShift()` dan perluasan `DashboardController::resolveTodaySchedulesData()` untuk menarik jadwal **hari kemarin yang berstatus `published` dan bersifat *overnight*** agar tampil sepanjang hari ini (mengecualikan `OFF`, `LEAVE:`, dan `draft` kemarin).
  - Anti-tabrakan shift malam beruntun melalui penggabungan `concat()` dan *track* baris bertumpuk pada modal `today-schedules-modal`, lengkap dengan lencana **"Mulai Kemarin"** / **"Started Yesterday"** (`lang/id/dashboard.php`, `lang/en/dashboard.php`).
- **Penguncian Mutlak GPS Clock In / Clock Out & Anti-Bypass (`dashboard.blade.php`, `AttendanceController`)**:
  - State machine GPS eksplisit di Alpine.js (`checking`, `verified`, `denied`, `error`, `unsupported`) dengan penguncian `disabled` mutlak (`isClockInLocked`, `isClockOutLocked`) pada tombol Clock In, Dinas Luar, Clock Out, dan submit modal hingga GPS terverifikasi.
  - Penambahan tombol **Coba Lagi** (`retryGps()`, `maximumAge: 0`), integrasi `navigator.permissions.query({ name: 'geolocation' })` dengan pemantauan `permissionStatus.onchange` + panduan izin situs browser (`lang/id/attendance.php`, `lang/en/attendance.php`), penghapusan modal fallback `clock-out-gps-warning-modal`, serta penegakan validasi `required` `latitude` & `longitude` (`HTTP 422`) pada `AttendanceController::clockOut()`.
- **Cakupan Uji Otomatis Rilis v1.4.0**:
  - Penambahan 4 suite *feature test* baru (`tests/Feature/V140Phase1Test.php`, `V140Phase2Test.php`, `V140Phase3Test.php`, `V140Phase4Test.php`) serta pembaruan asersi terkait pada `DashboardTest`, `PwaImplementationTest`, `V12Phase1Test`, `V12Phase25Test`, dan `V12Phase2Test`.

### Changed
- **Roster Mode Collapse 3 Huruf & Avatar Tersembunyi (`RosterController`, `resources/js/roster.js`, `resources/views/roster/index.blade.php`)**:
  - Menghilangkan avatar sepenuhnya saat kolom nama Roster di-*collapse*, menampilkan 3 karakter awal multibyte-safe + `...` untuk nama $> 3$ karakter atau nama utuh untuk $\le 3$ karakter (`RosterController::formatCollapsedName()`, `roster.js::formatCollapsedName()`), menyematkan nama lengkap pada `title`/`aria-label`, menyimpan preferensi di `localStorage`, dan menyinkronkan lebar kolom.
- **Roster Sticky & Solid Opaque Date Header (`resources/css/app.css`, `resources/views/roster/index.blade.php`)**:
  - Memindahkan header tanggal dan sudut kiri atas ke `#roster-sticky-header` (`sticky top-0 z-30`) yang tersinkronisasi horizontal dengan `#roster-gantt-viewport` (`syncHeaderScroll()`), mengganti seluruh warna semi-transparan dengan latar solid 100% opak (`.o-roster-date-today`, `.o-roster-date-expanded`, hari libur, akhir pekan, dan sudut `z-40 bg-surface`).
- **Pembersihan Scroll Vertikal Tabel View Utama (`resources/views/components/ui/table.blade.php`, `resources/views/roster/index.blade.php`)**:
  - Mengubah prop default `maxHeight` pada `<x-ui.table>` menjadi `null` sehingga tabel pada seluruh view utama (`/staff`, `/leave`, `/attendance`, `/attendance/verifications`, `/departments`, `/settings/company`) hanya memakai `overflow-x-auto` dan Roster mengalir pada satu *vertical scroll container*, sementara *vertical scroll* di dalam modal tetap terjaga penuh.

### Verified
- `npm run build` dan `php artisan test` lulus penuh: **369 pengujian (10.133 asersi) lulus 100%**.

## [v1.3.2] - 2026-12-13

### Added
- **Mesin *Approval Rollback* Cuti & Pemulihan Saldo FIFO Aktif (`POST /leave/{leaveRequest}/rollback-approval`)**:
  - Penambahan rute `leave.rollbackApproval`, kebijakan eksekutif `LeaveRequestPolicy::rollbackApproval()` (khusus `super_user` satu tenant dan `super_admin`), metode model `LeaveRequest::canBeRolledBack()` dan `rollbackTargetStatus()`, serta `LeaveApprovalService::rollbackApproval()` dengan *row-level locking* `lockForUpdate()`, *concurrency guard* `expected_status` agar permintaan paralel tidak memicu *rollback* ganda dua tahap, dan kewajiban alasan audit minimal 5 karakter.
  - Penambahan `LeaveLedgerService::recordApprovalRollbackRefund()` (*append-only*) yang memulihkan kuota tepat ke *source bucket* yang masih aktif (non-kedaluwarsa) agar tidak memunculkan *phantom balance*, melepas jadwal terkunci `LEAVE:` di roster secara aman, serta membersihkan `hr_approved_by`/`manager_approved_by` sesuai tahapannya.
  - Penambahan migrasi `2026_12_13_000002_add_revoked_action_to_leave_request_approvals_table` untuk memperbarui constraint `CHECK` PostgreSQL dengan nilai `'revoked'` (`LeaveRequestApproval::ACTION_REVOKED`), pencatatan audit event `approval_revoked` (beserta KPI `AuditLogController`, lencana `o-badge-warning`, dan terjemahan `audit.event_approval_revoked` di `lang/id/audit.php` & `lang/en/audit.php`), lencana riwayat `'revoked'` terlokalisasi (`leave.approval_action_revoked`) di `/leave`, serta modal konfirmasi `rollback-approval-modal` di `resources/views/leave/index.blade.php` (`lang/id/leave.php`, `lang/en/leave.php`).
- **Keunikan `username` *Case-Insensitive* & Tombol Lihat Password**:
  - Penambahan migrasi `2026_12_13_000001_add_case_insensitive_username_unique_index` (`CREATE UNIQUE INDEX users_username_lower_unique ON users (LOWER(username))` dengan *fallback* non-unik aman bila ada duplikat historis).
  - Penambahan tombol *toggle* tampilkan/sembunyikan kata sandi aksesibel (`x-data="{ showPassword: false }"`, `aria-label`, `aria-pressed`) pada `resources/views/auth/login.blade.php` beserta kunci kamus `login_show_password` dan `login_hide_password` di `lang/id/common.php` & `lang/en/common.php`.
- **Cakupan Uji Otomatis Rilis v1.3.2**:
  - Penambahan 2 *feature test suite* baru (`tests/Feature/V132Phase1Test.php` dan `tests/Feature/V132Phase2Test.php`) serta pembaruan `tests/Feature/LeaveApprovalWorkflowTest.php`.

### Changed
- **Penyatuan Alur Persetujuan Cuti 2-Tier (HOD & `manager_id = null`)**:
  - Penyelarasan `LeaveRequestService::resolveInitialStatus()`, `LeaveRequest`, `LeaveRequestPolicy`, `LeaveApprovalService`, `LeaveRequestController`, dan `resources/views/leave/index.blade.php`: seluruh pemohon yang memiliki atasan langsung (`manager_id != null`, termasuk HOD/Manager) kini selalu melalui Tier 1 Atasan Langsung (`pending_manager`) $\rightarrow$ Tier 2 HR (`pending_hr`), sementara HOD/peran manajerial dengan `manager_id = null` langsung masuk `pending_hr` (melewati Tier 1); tetap menjaga kompatibilitas mundur penyelesaian pengajuan HOD *in-flight* warisan v1.3.1 melalui `LeaveRequest::isLegacyInFlightHodPendingSuperior()`.
- **Sinkronisasi Bukti Cuti (Cetak A4)**:
  - Pembaruan `LeaveRequestController::print()` dan `resources/views/leave/print.blade.php`: mencabut tanda tangan tahap yang dibatalkan (*rollback*) secara otomatis, merender tata letak 2 kolom (`.signature-grid--two`) untuk pengajuan tanpa Tier 1 (`requiresTier1Signature`), dan menyederhanakan label menjadi *Disetujui Oleh* / *Diketahui Oleh*.
- **Perluasan *Scope* Peran `manager` Lintas Departemen**:
  - Perluasan visibilitas dan wewenang `manager` terhadap bawahan langsungnya (`employee.manager_id`) lintas departemen dalam satu tenant pada `DashboardController`, `AttendanceController`, `AttendanceVerificationController`, `AttendancePolicy` (`viewVerifications()` & `verify()`), `LeaveRequestController`, `LeaveRequestPolicy`, `WebPushService::resolveDepartmentManagersOrCompanyAdmins()`, serta tampilan `resources/views/attendance/verifications/index.blade.php`, `sidebar.blade.php`, dan `mobile-drawer.blade.php`.
- **Autentikasi & Konsistensi Saldo Kedaluwarsa**:
  - Normalisasi `LOWER(username)` pada `LoginRequest` serta validasi trim & keunikan *case-insensitive* pada `StoreEmployeeUserRequest` dan `UpdateEmployeeRequest`.
  - Pembaruan `PruneExpiredLeaveBalancesCommand` untuk menghitung `balance_after` secara konsisten menggunakan `LeaveLedgerService::getBalance()`.

### Verified
- `npm run build` dan `php artisan test` lulus 100%: **351 pengujian (9.601 asersi) lulus 100%**.

## [v1.3.1] - 2026-12-06

### Changed
- **Tema Bawaan Novotel Blue (`#1A5FB4` / `26 95 180`)**:
  - Mengubah konstanta *fallback* warna merek utama `Accent::DEFAULT_BRAND_HEX` di `app/Support/Accent.php` dari `#16a34a` menjadi `#1A5FB4` (Novotel Blue), sehingga seluruh injeksi `--color-brand` di `layouts/app.blade.php` dan `layouts/guest.blade.php` secara *default* menghasilkan kanal RGB `26 95 180` beserta teks kontras `#ffffff`.
  - Memperbarui nilai *fallback* tema pada `resources/views/profile/partials/update-profile-information-form.blade.php`, `resources/views/settings/company.blade.php`, `resources/views/attendance/verifications/index.blade.php`, dan tombol aksi primer di `resources/views/leave/print.blade.php`.
- **UX Modal Pratinjau Cetak Bukti Cuti (`<x-ui.receipt-modal>`)**:
  - Menghapus skrip *auto-print* (`window.onload = function() { window.print(); };`) pada `resources/views/leave/print.blade.php` dan menambahkan styling khusus `.in-iframe` agar pratinjau dokumen tampil bersih di atas latar belakang putih (`bg-white`) tanpa memicu dialog cetak otomatis atau tombol toolbar ganda.
  - Mengubah tombol "Cetak Bukti" di `resources/views/leave/index.blade.php` dari tautan `target="_blank"` menjadi tombol pemicu *event* Alpine (`open-receipt-modal`).
  - Menambahkan komponen `<x-ui.receipt-modal>` (`resources/views/components/ui/receipt-modal.blade.php`) yang memuat `<iframe id="receipt-iframe" class="w-full h-[70vh] bg-white">`, lengkap dengan tombol footer **Cetak Dokumen** (`contentWindow.print()`), **Unduh / Simpan sebagai PDF** (`contentWindow.print()` dengan petunjuk simpan PDF karena tidak ada generator PDF backend), dan **Tutup**, serta paritas kamus 100% di `lang/id/leave.php` & `lang/en/leave.php`.

### Verified
- Pembaruan asersi tema default & modal pratinjau cetak pada `tests/Unit/AccentTest.php`, `tests/Feature/V13Phase1Test.php`, dan `tests/Feature/V13Phase2Test.php`; **338 pengujian (9.248 asersi) lulus 100%**.

## [v1.3.0] - 2026-12-06

### Added
- **Arsitektur Buku Besar Cuti *Multi-Bucket* & Alokasi FIFO (`LeaveLedgerAllocation`, `LeaveLedgerService`)**:
  - Penambahan tabel pivot `leave_ledger_allocations` melalui migrasi `2026_12_07_000001_leave_system_phase1_foundation` untuk melacak pemotongan debit per *source bucket* (`debit_entry_id`, `source_entry_id`, `allocated_amount`), serta penambahan `refund` pada constraint CHECK `leave_ledger_entries.transaction_type` di PostgreSQL.
  - Perombakan `LeaveLedgerService::recordDebit()` dan `recordCancellationRefund()` untuk mendukung pemotongan multi-bucket **Earliest-Expiry-First (FIFO)** lintas *batch* kuota beserta pengembalian (*refund*) akurat tepat ke masing-masing *source bucket* saat cuti dibatalkan.
- **Akrual Cuti Tahunan Berbasis Ulang Tahun Kerja & Aturan 18 Bulan (`AccrueAnniversaryLeaveCommand`)**:
  - Penggantian command `leave:accrue-annual` dengan `leave:accrue-anniversary` (`app/Console/Commands/AccrueAnniversaryLeaveCommand.php`, terjadwal `00:15 WIB` di `routes/console.php`) termasuk fallback tahun non-kabisat untuk tanggal masuk 29 Februari serta penghitungan kedaluwarsa idempoten.
  - Penyesuaian masa berlaku Cuti Tahunan (`AL`) dari 12 menjadi **18 bulan** via migrasi `2026_12_07_000002_update_al_validity_to_18_months`.
- **Masa Berlaku Cuti Dinamis (`validity_days` & `validity_months`) & Default DP 60 Hari**:
  - Penambahan kolom `validity_days` pada `leave_types` dan `company_leave_type_settings` serta penetapan bawaan `DP` = **60 hari** via migrasi `2026_12_07_000003_set_dp_default_validity_days_60`.
  - Pembaruan `LeaveType::getEffectiveValidityDays()`, `getEffectiveValidityMonths()`, dan `resolveDefaultExpiresAt()` dengan prioritas `validity_days` atas `validity_months`, serta pembukaan input konfigurasi dinamis `validity_days` dan pengisian otomatis tanggal kedaluwarsa di modal buku besar (`resources/views/leave/index.blade.php`, `LeaveRequestController::updateTypeSettings()`).
- **Delegasi Penyesuaian Buku Besar & Hierarki Peran (`LeaveLedgerPolicy`, `User::ROLE_RANKS`)**:
  - Penambahan `LeaveLedgerPolicy::adjust()` yang mengizinkan `manager` dan `admin_staff` melakukan *Manual Grant* / *Adjustment* khusus untuk tipe cuti non-`AL` (`DP`, `EO`) bagi staf di departemen yang sama dengan peringkat peran setara atau lebih rendah (`$actorRank >= $targetRank` via `User::roleRank()` / `User::rankForRole()`).
  - Pembatasan mutlak penyesuaian saldo `AL` hanya untuk `admin_hr`, `super_user`, dan `super_admin` di Policy, Controller (`LeaveRequestController::adjustLedger()`), dan UI.
  - Pemberian akses otonomi Manajemen Staf (`/staff`) bagi `admin_staff` terisolasi pada departemen dan hierarki perannya (`EmployeePolicy`, `StaffProvisioningController`, `StoreEmployeeUserRequest`, `UpdateEmployeeRequest`).
- **White-labeling, Tema Dinamis, E-Signature PNG & Cetak Bukti Cuti**:
  - Kustomisasi warna tema hierarkis (**Pengguna > Perusahaan > Sistem `#16a34a`**) dengan *Native Color Picker*, *CSS Variables* (`--color-brand`), utilitas Tailwind `brand`, helper kontras WCAG AA (`Accent::hexToRgbChannels()`), serta proteksi penuh privasi logo OATCAKE di halaman tamu/login.
  - Tanda tangan digital transparan berformat PNG (`BrandingMediaService::storeUserSignature()`, kolom `users.theme_color`, `companies.theme_color`, `users.signature_path` via `2026_12_06_000001_add_theme_and_signature_columns`), pratinjau lampiran `<x-ui.attachment-modal>`, dan pembangkitan **Cetak Bukti Cuti A4** (`GET /leave/{id}/print`, `resources/views/leave/print.blade.php`) dengan matriks 3 tanda tangan.
  - Integrasi `<x-ui.searchable-select>` dan penyematan cerdas `OFF`/`LIBUR` (`LeaveApprovalService::resolveOrCreateOffShift()`).
- **Attendance Engine — The 12-Hour Breaker**:
  - Mesin otomatis pemutus *Clock-Out* (`AttendanceGeofenceService::resolveHangingAttendances()`) yang menutup sesi presensi menggantung lebih dari 12 jam dari akhir shift menjadi `pending_verification` dengan catatan sistem terlokalisasi, serta penandaan anomali di matriks Roster.
- **Cakupan Uji Otomatis Rilis v1.3.0**:
  - Penambahan 7 suite pengujian fitur baru (`V13Phase1Test`, `V13Phase2Test`, `V13Phase3Test`, `LeaveMultiBucketFifoTest`, `LeaveAnniversaryAccrualTest`, `LeaveManualGrantAuthorizationTest`, `Phase45RbacAutonomyTest`), total **337 pengujian (9.223 asersi) lulus 100%**.

### Changed
- **Eliminasi *Phantom Balance* Buku Besar**: `LeaveLedgerService::getBalance()` kini menghitung total `remaining_amount` dari *bucket* aktif (`expires_at IS NULL OR expires_at >= today`), sehingga saldo dari batch yang telah kedaluwarsa otomatis gugur secara *real-time*.
- **Pembersihan UI Tema Dinamis**: Penggantian kelas statis hijau/biru/indigo menjadi token `brand` dan `accent` yang konsisten di seluruh layout, komponen input, sidebar, mobile drawer, dan konsol cuti.

### Fixed
- **Konsol Verifikasi Presensi & Koreksi Admin**: Memastikan presensi `pending_verification` akibat lupa *clock-out* muncul di konsol verifikasi (`AttendanceVerificationController::index()`), serta mencegah status koreksi/persetujuan Admin (dengan `clock_out_at = null`) dikembalikan ke `pending_verification` oleh *12-Hour Breaker* (`Attendance::isAutoClosedMissingClockOut()`, `scopeExcludeAutoClosedHanging()`, `AttendanceGeofenceService::isClosedWithoutClockOut()`, dan `AttendanceController::update()`).
- **Widget Dashboard & Pembukaan Ulang Clock-In**: Menampilkan pemberitahuan penutupan shift otomatis tanpa tombol Clock-Out saat shift ditutup sistem (`DashboardController`, `resources/views/dashboard.blade.php`), serta memastikan tombol Clock-In otomatis terbuka kembali saat tersedia jadwal shift berikutnya (*split-shift*, lintas tengah malam, maupun hari berikutnya) melalui `AttendanceGeofenceService::resolveCompletedScheduleIds()`.

## [v1.2.4] - 2026-12-02

### Fixed
- **Bugfix (Engine)**: Memperbaiki logika tumpang-tindih batas hari shift malam (*Night Shift Boundary Overlap*) agar staf yang absen pulang di pagi hari tetap bisa absen masuk pada malam harinya untuk jadwal hari yang sama.
- **Bugfix (Security)**: Membuka otorisasi pembaruan dan perubahan data presensi bagi `super_user` untuk kebutuhan manipulasi/intervensi darurat operasional.

## [v1.2.3] - 2026-11-29

### Fixed
- **Patch UI/UX (Camera Preview Bug Fix)**: Memperbaiki *bug* layar gelap pada awal pembukaan kamera presensi. Pratinjau foto kini disembunyikan sepenuhnya melalui `x-show` hingga pengguna selesai melakukan jepretan, elemen `<video>` dikontrol via `x-show` tanpa `x-if`, serta binding elemen `<video>` lintas scope `<dialog x-data>` diperbaiki menggunakan ID DOM deterministik (`clock-in-video`, `clock-out-video`, `outside-video`) sehingga *live feed* kamera langsung muncul secara mulus.

## [v1.2.2] - 2026-11-29

### Changed
- **Patch UI/UX (Seamless Camera UX)**: Menghapus seluruh elemen *overlay* panduan wajah (bingkai oval putus-putus, *masking shadow*, dan teks panduan `camera_face_guide_hint`) pada ketiga modal presensi (`clock-in-selfie-modal`, `clock-out-selfie-modal`, dan `dashboard-outside-attendance-modal`) di `resources/views/dashboard.blade.php` beserta kunci kamus terkait untuk menghadirkan pengalaman tangkapan kamera yang lebih cepat, bersih, dan *seamless*.

## [v1.2.1] - 2026-11-29

### Fixed
- **Perbaikan Fatal Error Memory Exhaustion (`/roster` HTTP 500)**: Memigrasikan blok `<tbody>` pada `resources/views/roster/index.blade.php` dari perulangan Blade bersarang `@forelse ($employees as $emp)` × `@foreach ($daysInMonth as $d)` ke perulangan reaktif sisi klien Alpine.js (`<template x-for="emp in filteredEmployees">` × `<template x-for="d in days">`), memangkas ukuran output HTML respons dari `> 79 MB` menjadi pola template $O(1)$ yang stabil dengan tetap mempertahankan seluruh fitur `v1.2.0` (avatar pegawai `emp.avatar_url`, filter tag, dan lencana anomali O(1) inline SVG `sched.is_mangkir`, `sched.is_late`, serta `sched.is_missing_clock_out`).
- **Uji Regresi Memori Roster**: Menambahkan `tests/Feature/RosterOomHotfixTest.php` (skenario 40 pegawai aktif lintas 1 bulan penuh) serta memperbarui asersi avatar di `tests/Feature/V12Phase1Test.php`, membawa total suite pengujian menjadi **298 pengujian (8.458 asersi) lulus 100%**.

## [v1.2.0] - 2026-11-29

### Added
- **White-Labeling Logo Perusahaan & Avatar Staf (`BrandingMediaService`)**: Penambahan kolom `companies.logo_path` dan `users.avatar_path` (`2026_11_29_000001`), kompresi citra sisi server berbasis Intervention Image GD menjadi format **WebP** maksimal `512x512 px` (pemotongan rasio 1:1 untuk avatar, *scale-down* proporsional untuk logo), serta penampilan logo di Sidebar/Login dan avatar bundar di *topbar* navigasi kanan atas, Dashboard Jadwal Hari Ini, dan matriks Roster.
- **Client-Side Image Cropper (`Cropper.js`) & Akses Kamera Profil**: Integrasi komponen `<x-ui.image-cropper-modal>` dan modul Alpine (`resources/js/image-cropper.js`) dengan fitur *zoom*, *rotate*, *reset*, rasio `1:1` terkunci untuk avatar serta fleksibel (`Bebas`/`1:1`/`16:9`) untuk logo, dukungan tombol **Ambil Foto** (`capture="user"`/`environment`), pembatasan kanvas `512x512` untuk memori seluler, serta dekode Base64/Data URI di `BrandingMediaService`.
- **Arsitektur 7 *System Tags* Resmi & Akses `VIEW_ALL_ATTENDANCES`**: Penambahan kolom `tags.system_code` (`2026_11_29_000002`), proteksi CRUD tag sistem di `CompanySettingsController`, pembaruan idempoten `DefaultTagSeeder` untuk 7 System Tags (`OJT`, `HOD`, `MOD_ELIGIBLE`, `DW`, `CAS`, `VIEW_ALL_SCHEDULES`, `VIEW_ALL_ATTENDANCES`), migrasi pembaruan `MOD` $\rightarrow$ `MOD_ELIGIBLE` (`2026_11_29_000004`), serta perluasan izin baca/ekspor laporan presensi lintas departemen bagi pemegang tag `VIEW_ALL_ATTENDANCES`.
- **Modal Filter *Multi-Select* Tag & Indikator Anomali Presensi Roster**: Penggantian filter tag tunggal di `/roster` menjadi modal *multi-select* (`tag_ids[]` + `whereIn`), penambahan kolom `shifts.is_auto_assignable` (`2026_11_29_000003`) di modal tambah/ubah master shift, validasi larangan duplikat jam shift (`HTTP 422`), kebijakan hapus shift `ShiftPolicy`, serta deteksi anomali presensi kueri tunggal $O(1)$ anti-N+1 (**Terlambat**, **Lupa Absen Pulang > 12 jam**, **Mangkir**) menggunakan lencana inline SVG Heroicons.
- **Geofence *Clock-Out* & *Fail-Safe* GPS**: Validasi koordinat geofence pada saat *Clock-Out* dengan alur Opsi B (`pending_verification` + modal peringatan di luar radius) serta penanganan *fail-safe* saat izin GPS ditolak, disertai runbook produksi `docs/UPDATE_v1.1.0_to_v1.2.0.md`.

### Changed
- **Simplifikasi WebRTC Kamera Depan & *Overlay* Swafoto Murni**: Penghapusan tombol putar kamera dan enumerasi perangkat keras (`enumerateDevices`), penyederhanaan `startCamera()` menjadi konstrain tangguh `{ video: { facingMode: "user" }, audio: false }` dengan fallback `{ video: true, audio: false }` dan *file picker* `capture="user"`, atribut iOS `autoplay`/`playsinline`/`muted`, serta bingkai panduan wajah *overlay* absolut (`pointer-events-none`) di atas video tanpa mencemari hasil tangkapan kanvas.
- **Pembaruan Jadwal Hari Ini & Guard Google SSO Avatar**: Pengecualian jadwal `OFF` pada daftar Jadwal Hari Ini di Dashboard (dengan tombol hijau kontras), serta pembaruan `GoogleAuthController::callback()` agar avatar kustom (`avatar_path`) maupun `avatar_url` yang sudah ada tidak tertimpa avatar bawaan Google saat pengguna masuk ulang via SSO.

### Fixed
- **Perbaikan Rendering `Cropper.js` di Perangkat Seluler (*DOM Lifecycle & Forced Reflow*)**: Penundaan inisialisasi hingga dialog terbuka penuh (`$nextTick` + `setTimeout 150ms`), penghapusan pembungkus `flex`/`grid` dan `x-show` transisi skala di sekitar elemen `<img>`, penerapan blok kontainer `h-[60vh] max-h-[500px]`, pembacaan reflow paksa `void imgEl.offsetHeight`, pemicu `window.dispatchEvent(new Event('resize'))`, *cleanup* `cropper.destroy()`, dan reset input berkas agar pemilihan foto yang sama tetap memicu `@change`.
- **Guard Skema Bootstrap Logo Perusahaan**: Penambahan penjaga `Schema::hasColumn('companies', 'logo_path')` pada `AppServiceProvider` untuk mencegah galat kueri sebelum migrasi berjalan.
- **Suite Pengujian Otomatis v1.2**: Penambahan 5 *feature test suite* baru (`V12Phase1Test`, `V12Phase2Test`, `V12Phase25Test`, `V12Phase3Test`, `V12Phase4Test`, `V12Phase5Test`, `V12Phase6Test`) membawa total pengujian ke **297 pengujian (8.446 asersi) lulus 100%**.

## [v1.1.0] - 2026-11-26

### Added
- **Ekspor Laporan Presensi CSV (Payroll Export Streaming)**: Ekspor laporan kehadiran ke format CSV berbasis streaming $O(1)$ yang kompatibel dengan peranti lunak payroll tanpa membebani memori server.
- **Tipe Cuti *Extra Off* (EO)**: Penambahan jenis cuti kompensasi *Extra Off* (`EO`) terintegrasi dengan alur pengajuan cuti dan kalender roster.
- **Multi-Tenant Auto-Logout**: Kebijakan batas waktu sesi tidak aktif (*idle session timeout*) yang dapat dikonfigurasi per perusahaan (`auto_logout_minutes`) dengan penegakan sisi klien (`idle-timeout.js`) dan middleware server (`EnforceTenantSessionTimeout`).
- **Filter Direktori Staf**: Penambahan filter pencarian dan penyaringan direktori staf yang lebih granular untuk mempermudah manajemen personel.
- **Manajemen Shift Aman (Edit & *Soft Delete*)**: Penambahan mekanisme penyuntingan dan penghapusan lunak (*soft delete*) pada master shift (`ShiftController`) tanpa merusak histori jadwal kerja.
- **Integrasi Sistem Tag (Casual, Daily Worker)**: Penambahan dan penyemaian tag default operasional (*Casual*, *Daily Worker*) untuk klasifikasi fleksibel tenaga kerja.

### Changed
- **Peningkatan UI/UX — Mode Kuas (*Click-to-Assign*) Roster**: Penambahan mode kuas interaktif untuk menugaskan shift dengan cepat melalui klik langsung pada sel matriks roster.
- **Peningkatan UI/UX — *Searchable Dropdown* (ComboBox) & Modal Panduan Hierarki Peran**: Implementasi komponen `searchable-select` dan `manager-combobox` untuk pemilihan Atasan dan Peran secara cepat, disertai Modal Panduan Hierarki Peran dinamis pada manajemen staf.
- **Peningkatan UI/UX — *Front Camera Default* Presensi**: Penetapan kamera depan secara default saat pengambilan swafoto presensi untuk kelancaran operasional lapangan.
- **Peningkatan Arsitektur & Keamanan — Re-Hierarki Peran (Admin HR & Admin Staff)**: Pembaruan struktur RBAC dengan pemisahan peran *Admin HR* dan *Admin Staff* beserta penyelarasan seluruh kebijakan otorisasi.
- **Peningkatan Arsitektur & Keamanan — Alur Persetujuan Cuti Dinamis untuk HOD**: Penyesuaian alur otorisasi persetujuan cuti secara dinamis bagi *Head of Department* (HOD) agar selaras dengan struktur hierarki departemen.
- **Peningkatan Arsitektur & Keamanan — Penerapan SSOT (*Single Source of Truth*) pada SPK SMART**: Penyelarasan sumber data dan logika kalkulasi SPK metode SMART menjadi satu sumber kebenaran (*Single Source of Truth*) yang konsisten.
- **Kepatuhan & Perluasan Mode Debug SPK**: Penghapusan istilah berhak cipta pihak ketiga menjadi istilah generik (*Payroll Export*) serta perluasan akses Mode Debug SPK SMART untuk peran *Super User*.

## [v1.0.0-rc] - 2026-11-19

### Added
- **Multi-Tenant Backup & Restore Engine (`CompanyBackupService`, `CompanyRestoreService`, `CompanyBackupController`, `CompanyBackupPolicy`)**: Implementasi fitur cadangan & pemulihan portabel terisolasi per perusahaan menggunakan ekspor streaming `JSONL` $O(1)$ berbasis `cursor()` + `fwrite()` (19 tabel terisolasi tenant), `manifest.json` beserta checksum `SHA-256`, pengarsipan berkas fisik `storage/` ke `.zip`, mesin impor *Topological DAG* dengan pemetaan ulang Foreign Key dinamis (`$idMap`) lintas server maupun *in-place overwrite*, supresi log pencatatan sementara (`AuditTrailService::withoutRecording()`), serta *Atomic Storage Swap* pasca-commit yang mempertahankan arsip `backups/`. Dilindungi kebijakan RBAC ketat eksklusif `super_user` (perusahaan sendiri) dan `super_admin` dengan konsol UI Alpine.js dan modal konfirmasi ganda peringatan merah pada `/settings/company`.
- **Peningkatan Konsol Debug SPK SMART**: Penambahan keterangan deskriptif sifat (*Benefit/Cost*) dan skala untuk seluruh kriteria (`C1`–`C5`) beserta *coupled lockable 100% weight sliders* di dalam modal Debug SPK SMART khusus `super_admin` pada `/leave`.
- **Terjemahan Bawaan Laravel 12 & Breeze Bahasa Indonesia Penuh**: Penambahan `lang/id/validation.php`, `lang/id/pagination.php`, dan `lang/id/passwords.php` dengan pasangan simetris `lang/en/` untuk menjaga paritas kamus 100%, serta `lang/id.json` untuk string bawaan Breeze pada Profil, Lupa/Reset Kata Sandi, dan navigasi paginasi Laravel.
- **Migrasi Immutability, Integritas & Performa PostgreSQL 18**: Penambahan migrasi `2026_11_13_000001_align_employee_status_check_constraint`, `2026_11_13_000002_harden_ledger_and_audit_immutability` (`ON DELETE RESTRICT` pada FK `leave_ledger_entries` dan `audit_logs`), serta `2026_11_13_000003_add_missing_performance_indexes` (5 indeks B-Tree relasional + revisi indeks GIN `jsonb_path_ops` PostgreSQL 18 pada `audit_logs`).
- **Suite Pengujian Otomatis Rilis Kandidat**: Penambahan 4 suite pengujian fitur baru (`RemediationBatch1Test`, `RemediationBatch2Test`, `RemediationBatch3Test`, `CompanyBackupRestoreTest`) sehingga total cakupan menjadi **247 pengujian (7.126 asersi) lulus 100%**.

### Changed
- **Optimalisasi Kueri Co-Hosting & Jadwal Cron Terurai**: Penerapan paginasi 25 baris per halaman beserta pencarian dinamis *case-insensitive* (`ILIKE`), rekalkulasi utuh seluruh pengajuan cuti departemen bertumpuk (`SmartDecisionService::recalculateOverlappingDepartmentRequests()`), penguraian jadwal cron (`00:05`, `00:15`, `00:30` WIB) berpenjaga `withoutOverlapping()`, serta pemrosesan akrual tahunan per-tenant berisolasi kesalahan (`AccrueAnnualLeaveCommand`).
- **Keamanan PWA Service Worker & Penyempurnaan UX Lapangan**: Pembaruan versi cache Service Worker menjadi `oatcake-pwa-v2` dengan pengecualian Network-Only ketat untuk rute sensitif; pemindahan banner error upload & diagnostik GPS ke dalam kontainer `<dialog>` modal swafoto presensi; penambahan batas timeout `AbortController` 30 detik beserta pesan kesalahan jaringan ramah pengguna; perbaikan penanda menu aktif **Pengaturan Perusahaan** (`settings.company`) di sidebar dan mobile drawer; penggantian ikon panah Unicode `→` penampil *offline snapshot* menjadi SVG dan penyelarasan ikon *outline* Heroicons di `/roster`; serta perbaikan fallback `copyToClipboard()` pada HTTP LAN agar menempel ke `<dialog[open]>` aktif tanpa terblokir *focus trap*.
- **Pemangkasan Ekstensif Dead Code & Technical Debt**: Penghapusan 16 route usang (9 route alias settings, `/preferences`, `/dashboard/today-schedules`, dan 5 route verifikasi/konfirmasi Breeze tak terpakai dengan tetap mempertahankan alur *Forgot/Reset Password* & *Update Password*), 21 berkas yatim (+ 1 direktori kosong `resources/views/company/`), 4 method controller usang, pemangkasan simetris 155 kunci kamus bahasa V1 yang yatim di `lang/id/` dan `lang/en/`, pencabutan 3 dependensi NPM tak terpakai (`@tailwindcss/vite`, `daisyui`, `sortablejs` — 17 paket / ~5,2 MB), serta penghapusan CSS/JS dead syntax (`--row-h`, `.no-scrollbar`, `alert-error`, `sidebar.mobileOpen`, listener `touchmove` *no-op*).

### Fixed
- **Perbaikan Crash PostgreSQL 18, Deadlock Transaksi & Pengerasan Keamanan (Batch 1 & 2)**: Penyelarasan filter tanggal libur menggunakan rentang UTC `clock_in_at`, sinkronisasi constraint CHECK status karyawan, penghapusan `Gate::before` yang digantikan hierarki `User::ROLE_RANKS` eksplisit dan penutupan penghapusan akun sendiri (`DELETE /profile`), isolasi tenant pada manajemen `LeaveType`, pengurutan penguncian baris kanonik dengan 3x mekanisme coba ulang *deadlock* pada transaksi buku besar FIFO, pencegahan edit/pembatalan cuti lampau serta pembatasan *refund* pada *bucket* kedaluwarsa, dukungan *clock-out* dinas luar dan resolusi shift lintas tengah malam (`D-1`), pengiriman asinkron Web Push melalui `SendWebPushNotificationJob` setelah pencatatan audit beserta proteksi SSRF dan `keepalive` saat logout, penerapan *allowlist* mutasi ketat pada `LeaveLedgerEntry`, validasi anti-spoofing tag `LEAVE:` dan publikasi/pembatalan atomik pada Roster, serta penghapusan pengecekan biner mentah `<?=` yang memicu *false positive* pada swafoto sah.

## [v0.6.0] - 2026-11-18

### Added
- **Progressive Web App (PWA) & Offline Snapshot Engine (`PwaController`, `resources/js/pwa.js`, `public/sw.js`)**: Penambahan Web App Manifest (`/manifest.webmanifest`), aset 4 ukuran ikon PWA (`oatcake:generate-pwa-icons` ke `public/icons/`), Service Worker `public/sw.js` berstrategi multi-tier (*Static*, *Pages*, dan *Data Cache*) dengan pengecualian ketat rute autentikasi/sensitif, halaman fallback `/offline`, serta endpoint snapshot offline terisolasi `GET /pwa/offline-snapshot` untuk menyimpan jadwal terpublikasi 14 hari ke depan, saldo `AL`/`DP`, dan status hari libur pada `localStorage`/Cache Storage lengkap dengan pembersihan otomatis saat logout (`clearUserPwaCache()`).
- **Web Push Notification Engine Real-Time & Notification Center (`WebPushService`, `PushSubscriptionController`)**: Implementasi pengiriman notifikasi Web Push terenkripsi (RFC 8291 AES-128-GCM & RFC 8292 VAPID EC P-256 `prime256v1`) menggunakan PHP OpenSSL murni tanpa dependensi eksternal, tabel `push_subscriptions` dan `user_notifications`, command `oatcake:generate-vapid-keys`, pembersihan otomatis endpoint `410 Gone`, konsol Notification Center & tombol uji notifikasi pada sidebar/mobile drawer, serta pemicu otomatis pada publikasi roster, pengajuan/persetujuan/penolakan/pembatalan cuti, dan pengajuan/verifikasi presensi dinas luar.
- **Immutable JSONB Audit Trail & Forensic Console (`AuditTrailService`, `AuditLogController`, `RecordsAuditTrail`)**: Penambahan tabel `audit_logs` dengan 3 kolom `JSONB` (`old_values`, `new_values`, `metadata`) serta 3 indeks PostgreSQL `GIN` (`audit_logs_old_values_gin_idx`, `audit_logs_new_values_gin_idx`, `audit_logs_metadata_gin_idx`), trait pengamat otomatis `RecordsAuditTrail` pada 13 model domain inti, proteksi imutabilitas ketat (`LogicException` saat `update`/`delete`), redaksi otomatis atribut sensitif & Zero-NIK (`REDACTED_KEYS`), serta antarmuka forensik `/audit-logs` berotorisasi `admin` ke atas dengan filter kontainment `@>` dan modal diff side-by-side.
- **Mode Debug & Simulator SPK SMART Khusus `super_admin` (`LeaveRequestController::smartDebug`, `SmartDecisionService::simulateDebugScenario`)**: Penambahan gerbang otorisasi `LeaveRequestPolicy::debugSmartEngine()` (HTTP `403` untuk selain `super_admin`), endpoint `POST /leave/smart-debug`, serta konsol modal `smart-debug-modal` pada `/leave` dengan preset cepat (Mode A, Mode B, Formasi Kritis), editor matriks kandidat `C1`–`C5` *What-If*, penyesuaian bobot & ambang formasi shift, pelacakan langkah demi langkah rumus utilitas, pengecekan kuota formasi, dan inspeksi telemetri database mentah (`inspectDatabaseTelemetry()`).
- **Toggle Kebijakan Penjadwalan Otomatis saat Presensi (`auto_assign_shift_on_clock_in`)**: Penambahan kolom boolean `auto_assign_shift_on_clock_in` (default `true`) pada tabel `companies` melalui migrasi `2026_11_12_000005`. Saat toggle nonaktif (`false`), karyawan tanpa jadwal kerja aktif hari itu (atau hanya memiliki jadwal `OFF`) dikunci tombol Clock-In & Dinas Luarnya di `/dashboard` disertai keterangan kebijakan dan ditolak paksa oleh backend dengan HTTP `422` sebelum pemrosesan foto.
- **Optimasi Infrastruktur Co-Hosting, Persiapan UAT & Pengujian Otomatis Lanjutan**: Penambahan 5 indeks komposit PostgreSQL (`2026_11_12_000004_add_performance_composite_indexes`), command diagnostik `oatcake:optimize-cohosting` (`--benchmark`), command & seeder idempoten `oatcake:prepare-uat` / `UatMitraSeeder`, dokumentasi teknis `docs/COHOSTING_OPTIMIZATION.md` & `docs/UAT_MITRA_REPORT.md`, serta 5 test suite fitur baru (`AuditTrailLoggingTest`, `PwaImplementationTest`, `StressAndResourceOptimizationTest`, `UatMitraAcceptanceTest`, `WebPushNotificationTest`) yang membawa total rangkaian pengujian menjadi **227 pengujian (6.249 asersi) lulus 100%**.

### Changed
- **Standardisasi Satuan Hari Cuti Menjadi Bilangan Bulat (*Integer Days*)**: Konversi kolom kuota dan mutasi hari cuti (`leave_types.default_annual_quota`, `company_leave_type_settings.default_annual_quota`, `leave_ledger_entries.amount`, `leave_ledger_entries.remaining_amount`, `leave_ledger_entries.balance_after`, `leave_requests.total_days`) menjadi tipe `integer`, pembaruan cast model, service, command akrual/pruning, endpoint JSON, komponen Blade (`leave`, `dashboard`, `snapshot-viewer`), dan kamus lokalisasi (`+1` menggantikan `+1.0`), sementara `smart_score` dan bobot ternormalisasi tetap berpresisi desimal.
- **Reorganisasi `/settings/company` dengan Pencarian Real-Time & Kategori**: Penataan ulang halaman pengaturan perusahaan menjadi 4 kategori fungsional (*Profil Properti*, *Presensi & Geofence*, *Penyimpanan & Retensi*, *Hari Libur & Event*) lengkap dengan bilah pencarian real-time lintas judul/deskripsi, penghitung hasil, empty state dengan tombol reset, dan integrasi switch `auto_assign_shift_on_clock_in` menggunakan `x-show` agar seluruh input tetap utuh saat form dikirim.
- **Fallback UI Instalasi PWA untuk Koneksi HTTP Non-HTTPS**: Visibilitas permanen tombol *"Instal Aplikasi OATCAKE"* saat aplikasi belum berjalan dalam mode standalone (`!$store.pwa.isStandalone`), deteksi `window.isSecureContext` & platform Android/iOS pada `resources/js/pwa.js`, modal panduan instalasi berisi metode Chrome Flags (`chrome://flags/#unsafely-treat-insecure-origin-as-secure`) maupun menu browser, serta helper `copyToClipboard()` hibrida berbasis `textarea` fallback untuk konteks HTTP non-aman.
- **Optimasi Anggaran Kueri Halaman & Manajemen Memori WebP**: Penerapan *eager loading* terpusat pada `AppServiceProvider` view composer, `RosterController`, `LeaveRequestController`, `AuditLogController` (agregasi KPI kueri tunggal), serta `SmartDecisionService::getOrCreateWeightsForDepartments()`, serta pelepasan eksplisit buffer GD pada `AttendancePhotoService` dan `LeaveAttachmentService` untuk menjaga konsumsi kueri $\le 15$ kueri per permintaan.
- **Paritas Kamus Lokalisasi Dwi-Bahasa (i18n)**: Penambahan kamus `lang/id/audit.php`, `lang/en/audit.php`, `lang/id/pwa.php`, dan `lang/en/pwa.php` serta pembaruan kunci pada `attendance.php`, `company.php`, `leave.php`, dan `nav.php` dengan paritas ID/EN 100%.

### Fixed
- **Pembersihan Konteks Keamanan & Guard Offline Presensi**: Pencegahan akses presensi Clock-In/Clock-Out saat perangkat offline pada widget dashboard maupun saat pengguna logout agar snapshot pengguna sebelumnya dan langganan push segera dibersihkan dari perangkat.
- **Pencegahan Duplikasi & Penjadwalan Liar Saat Kebijakan Ketat Aktif**: Pemindahan pengecekan jadwal aktif sebelum kompilasi/penyimpanan swafoto pada `AttendanceController::clockIn()` & `clockInOutside()` serta pemeriksaan `auto_assign_shift_on_clock_in` di `AttendanceGeofenceService::resolveTodaySchedule()` sehingga penolakan HTTP `422` tidak meninggalkan berkas swafoto yatim atau jadwal otomatis tak sah.

## [v0.5.0] - 2026-11-15

### Added
- **Buku Besar Cuti Append-Only & Deplesi Saldo FIFO (`LeaveLedgerService`)**: Penambahan tabel `leave_types`, `leave_ledger_entries`, dan `company_leave_type_settings` beserta seeder `LeaveTypeSeeder` untuk 5 tipe cuti standar (`AL`, `DP`, `SL`, `SPL`, `UL`). Seluruh mutasi saldo (`accrual`, `credit`, `debit`, `expired`, `adjustment`) bersifat *append-only* yang tidak dapat dihapus/diubah pada kolom inti, dilengkapi deplesi kuota secara **FIFO (*First-Expiring, First-Out*)** dengan *row-level locking* (`lockForUpdate`), konsol riwayat mutasi (50 transaksi terakhir), rekonsiliasi saldo manual oleh HR/Admin (`POST /leave/ledger/adjust`), serta konfigurasi masa kedaluwarsa (`validity_months`) dan kuota tahunan default (`default_annual_quota`) per perusahaan (`PUT /leave/types/{leaveType}/settings`).
- **Two-Phase DP Commit Engine (`DpCommitService`)**: Penambahan kolom `dp_committed_at` dan `dp_ledger_entry_id` pada tabel `attendances` untuk mengonversi status *Provisional DP* menjadi kredit resmi `+1.00` hari `DP` di buku besar secara otomatis dan idempoten apabila presensi hari libur/event memiliki *clock-in* & *clock-out* sah (`on_time`, `late`, `early_leave`) dengan durasi kerja minimal 4,0 jam—terintegrasi pada alur *clock-out* (`AttendanceController::clockOut`), koreksi administratif (`AttendanceController::update`), persetujuan dinas luar (`AttendanceVerificationController::approve`), dan sinkronisasi perubahan kalender libur.
- **Modul Pengajuan Cuti Mandiri & Reservasi Kuota (`LeaveRequestService`, `LeaveAttachmentService`)**: Halaman `/leave` dengan ringkasan saldo buku besar, kuota tereservasi, dan saldo tersedia (`AL` & `DP`), pratinjau perhitungan hari kerja efektif berbasis roster terpublikasi (`GET /leave/calculate-days`) yang otomatis mengecualikan jadwal `OFF` reguler, validasi anti-overlap tanggal, serta mekanisme reservasi kuota saat pengajuan tanpa pemotongan prematur sebelum persetujuan final.
- **Lampiran Bukti Cuti Terkompresi & Aman (`LeaveAttachmentService`)**: Unggahan bukti wajib untuk tipe cuti `SL`/`SPL` dan opsional lainnya dalam format gambar (JPG, PNG, WebP terkompresi $\le 250$ KB via Intervention Image v4) maupun PDF ($\le 500$ KB) yang disimpan di direktori privat `leave_attachments/{company_id}/...`, diperhitungkan ke dalam kuota penyimpanan tenant, dan disajikan melalui endpoint otorisasi ketat `GET /leave/{leaveRequest}/attachment`.
- **Alur Persetujuan Berjenjang 2-Tier, Edit & Pembatalan Cuti (`LeaveApprovalService`, `LeaveRequestPolicy`)**: Penambahan tabel `leave_request_approvals` serta kolom audit persetujuan/penolakan pada `leave_requests`. Mendukung persetujuan **Tier 1 (Manajer Departemen)** (`pending_manager` $\rightarrow$ `pending_hr`) dengan pencegahan *self-approval*, **Tier 2 (Final HR/Admin)** (`pending_hr` $\rightarrow$ `approved`) yang memotong saldo FIFO secara atomik dan mengunci rentang tanggal cuti di roster menjadi `OFF` bertanda `LEAVE:`, penolakan beralasan minimal 5 karakter (`POST /leave/{leaveRequest}/reject`), serta pengeditan (`PUT /leave/{leaveRequest}`) dan pembatalan (`POST /leave/{leaveRequest}/cancel`) termasuk pada cuti yang telah `approved` dengan *append-only cancellation refund* dan pelepasan kunci roster.
- **SPK Metode SMART untuk Keputusan Cuti (`SmartDecisionService`, `SmartDepartmentWeight`)**: Penambahan tabel `smart_department_weights` dan sistem pendukung keputusan berbasis 5 kriteria telemetri kuantitatif: `C1` (*Manpower Coverage* / Benefit), `C2` (*Balance Expiry Proximity* / Cost), `C3` (*Attendance Discipline* 90 hari / Benefit), `C4` (*Recent Leave Frequency* 90 hari / Cost), dan `C5` (*Submission Lead Time* / Benefit). Mendukung pembobotan dinamis per departemen (`PUT /leave/smart-weights`) dengan normalisasi tepat `1.0000`, evaluasi mandiri (**Mode B**), dan komparasi multi-staf beserta simulasi kuota formasi departemen (**Mode A**) pada `GET /leave/{leaveRequest}/smart-analysis`.
- **Otomasi Scheduler Akrual Tahunan & Penyapuan Saldo Kedaluwarsa**: Penambahan command Artisan `leave:accrue-annual` (`--year=`) untuk akrual cuti tahunan (`AL`) idempoten dan `leave:prune-expired` untuk menyapu *bucket* saldo kedaluwarsa serta mencatat entri `expired`, keduanya terjadwal berjalan harian (`->daily()`) pada `routes/console.php`.
- **Manajemen Kalender Hari Libur & Event Khusus Per Perusahaan (`CompanySettingsController`, `PublicHoliday`)**: Isolasi `public_holidays` per tenant (`company_id` NOT NULL dan kolom `is_national`) dengan replikasi otomatis libur nasional bawaan saat perusahaan baru dibuat, antarmuka CRUD kalender libur/event khusus di `/settings/company` (`POST /settings/holidays`, `PUT/PATCH /settings/holidays/{publicHoliday}`, `DELETE /settings/holidays/{publicHoliday}`), sinkronisasi flag `is_provisional_dp` pada presensi terkait, serta penanda visual libur/event di header tanggal matriks Roster.
- **Auto-Assign Shift Terdekat saat Clock-In Tanpa Jadwal (`AttendanceGeofenceService`)**: Penugasan otomatis shift operasional aktif terdekat menggunakan jarak waktu sirkular 24 jam (`findNearestShiftForClockIn`, `autoAssignNearestShift`) ketika staf melakukan *clock-in* tanpa jadwal atau pada hari libur reguler non-cuti (dengan pengecualian shift `MOD` untuk staf non-`MOD_ELIGIBLE`).
- **Rangkaian Pengujian Fitur Baru**: Penambahan 7 test suite fitur baru (`AutoAssignNearestShiftTest`, `CompanyHolidayManagementTest`, `LeaveApprovalWorkflowTest`, `LeaveLedgerTest`, `LeaveRequestTest`, `SmartDecisionEngineTest`, `TwoPhaseDpCommitTest`) dengan total keseluruhan kini 188 pengujian dan 4.838 asersi lolos 100%.

### Changed
- **Proteksi Cuti Terintegrasi pada Presensi & Matriks Roster**: Pemblokiran otomatis *clock-in* masuk maupun dinas luar (`AttendanceController`, `AttendanceGeofenceService::isEmployeeOnApprovedLeave`) selama masa cuti disetujui, serta penguncian mutasi jadwal pada `RosterController` (`assign`, `resize`, `split`, `destroy`, `restore`) dan `resources/js/roster.js` untuk jadwal bertanda `LEAVE:`, disertai pengecualian jadwal cuti terkunci saat `unpublish` roster dan pembaruan `WorkSchedule::toMatrixPayload()`.
- **Pembaruan Dashboard, Navigasi & Kalkulasi Storage**: Penambahan kartu dan badge saldo aktif `AL` dan `DP` secara real-time pada dashboard utama (`DashboardController`, `resources/views/dashboard.blade.php`), pembaruan badge status `DP Committed +1.0` vs `Provisional DP`, aktivasi tautan modul *Cuti & Izin* (`/leave`) di sidebar dan mobile drawer, serta perluasan `Company::getStorageUsageBytes()` untuk menghitung berkas di `leave_attachments/{company_id}`.
- **Standardisasi Ikon SVG & Paritas Kamus Lokalisasi (i18n)**: Penggantian simbol Unicode/emoji dekoratif (`✦`, `×`, `«/»`, `←`, `→`, `↺`, `●`, `▲`, `Ø`) pada antarmuka dashboard, roster, presensi, verifikasi, staf, dan pemilih bahasa dengan ikon SVG konsisten, serta penambahan kamus `lang/id/leave.php` & `lang/en/leave.php` dan pembaruan kunci di `attendance.php`, `company.php`, `dashboard.php`, `nav.php`, `roster.php`, dan `staff.php` dengan paritas 100%.

### Fixed
- **Penyelarasan Evaluasi Shift Lintas Tengah Malam (*Cross-Midnight*)**: Koreksi kalkulasi selisih waktu bertanda pada `AttendanceGeofenceService::evaluateClockIn()` ketika deviasi sirkular melebihi 12 jam (720 menit) agar status ketepatan waktu dan `late_minutes` akurat pada shift malam maupun shift hasil *auto-assign*.
- **Isolasi Multi-Tenant Kalender Hari Libur**: Penghapusan ketergantungan baris global `company_id IS NULL` pada `public_holidays` melalui migrasi replikasi per perusahaan dan trait `BelongsToCompany`, memastikan pengelolaan tanggal merah dan event properti sepenuhnya terisolasi antar-tenant.
- **Perbaikan Path SVG Kosong pada Roster**: Koreksi atribut `d` pada ikon SVG keadaan kosong di `resources/views/roster/index.blade.php`.

## [v0.4.0] - 2026-11-06

### Added
- **Presensi Geofencing GPS Real-Time (Attendance Core Engine)**: Layanan `AttendanceGeofenceService` berbasis formula Haversine untuk memvalidasi posisi presensi staf terhadap koordinat properti dan radius toleransi (20m–1000m), tabel `attendances` terindeks, widget presensi berpresisi tinggi pada dashboard utama dengan jam digital waktu nyata (WIB), dan radar jarak GPS dinamis.
- **Presensi Multi-Sesi Split-Shift**: Dukungan pencatatan presensi independen untuk shift kerja yang dibelah (*split-shift*), memungkinkan perekaman sesi 1 (*Session 1*) dan sesi 2 (*Session 2*) secara terpisah pada hari kalender yang sama dengan validasi geofence dan swafoto mandiri.
- **Universal Mandatory Selfie Capture**: Kewajiban pengambilan swafoto pada seluruh alur presensi (*Clock In*, *Clock Out*, dan Dinas Luar) dengan penguncian sensor kamera depan gawai (`capture="user"`), meniadakan dialog unggah berkas/galeri foto demi mencegah manipulasi identitas kehadiran.
- **Pipeline Kompresi Citra WebP & Sanitasi EXIF**: Optimasi swafoto berlapis menggunakan *pre-compression* HTML5 Canvas sisi klien ($\le 1280$px) dan kompresi server-side ke format WebP ($\le 250$ KB) via `Intervention\Image` (v4) dengan pembersihan seluruh metadata sensitif (EXIF).
- **Proteksi Kuota Storage Tenant & Auto-Erase Retention**: Penambahan atribut kuota penyimpanan berkas per perusahaan (`companies.storage_limit_mb`) yang dikendalikan eksklusif oleh *Super Admin*, kebijakan durasi retensi swafoto (`companies.photo_retention_months`: 1, 3, 6, 12 bulan), serta *scheduled command* harian `attendance:prune-photos` pada `routes/console.php` untuk menghapus berkas fisik kadaluarsa secara otomatis dan menandai status `photo_expired`.
- **Presensi Dinas Luar (Outside Duty Attendance)**: Endpoint `POST /attendance/outside-clock-in` bagi staf yang bertugas di luar radius geofence hotel, dilengkapi pilihan kategori tugas (*client meeting*, *airport transfer*, *purchasing*, *outdoor event*, *other*), destinasi tugas, catatan tujuan, dan swafoto wajib dengan status awal *Pending Verification*.
- **Konsol Verifikasi Presensi Dinas Luar Manajer**: Halaman verifikasi khusus (`/attendance/verifications`) bagi manajer departemen dan administrator untuk meninjau pengajuan tugas luar dengan inspeksi deviasi koordinat pada peta interaktif Leaflet.js, serta modal persetujuan dan penolakan dengan alasan penolakan wajib (*mandatory rejection notes*).
- **Streaming Foto Presensi Aman (Secure Proof Streamer)**: Endpoint terproteksi `GET /attendance/{attendance}/proof?type=in|out` dengan otorisasi ketat `AttendancePolicy` berbasis multi-tenancy, mengirimkan stream biner citra privat dengan *headers* keamanan `Cache-Control: private` dan `X-Content-Type-Options: nosniff`.
- **Log Audit & Rekonsiliasi Presensi Administratif**: Antarmuka riwayat presensi komprehensif (`/attendance`) dengan cuplikan thumbnail swafoto masuk/pulang, modal inspeksi resolusi tinggi, serta wewenang administratif penuh bagi *Admin*, *Super User*, dan *Super Admin* untuk mengoreksi cap waktu, jarak, dan status presensi (`PUT /attendance/{attendance}`) maupun menghapus rekod presensi (`DELETE /attendance/{attendance}`) disertai pembersihan fisik berkas swafoto.
- **Pelacakan Otomatis Provisional DP Hari Libur Nasional**: Tabel `public_holidays` dan seeder kalender hari libur nasional (`PublicHolidaySeeder`), dengan deteksi otomatis penugasan kerja pada tanggal merah yang menandai rekod presensi dengan bendera `is_provisional_dp = true` tanpa mengubah saldo buku besar cuti secara prematur (*ledger isolation*).
- **Manajemen Master Departemen & Safe-Delete Protection**: Modul pengelolaan departemen (`/departments`) dengan konfigurasi operasional 24 jam (`is_24_hours`), kuota minimum staf per shift (`min_staff_per_shift`), deskripsi, validasi keunikan kode per tenant, serta proteksi penghapusan aman (*safe delete*) yang memblokir penghapusan departemen jika masih memiliki staf aktif atau jadwal terikat.
- **Pengaturan Properti Multi-Tenant (Company Settings)**: Halaman konfigurasi properti (`/settings/company`) untuk memperbarui koordinat GPS, radius geofence, zona waktu Indonesia (`Asia/Jakarta`, `Asia/Makassar`, `Asia/Jayapura`), dan durasi retensi swafoto, dilengkapi bilah kemajuan (*progress bar*) visual penggunaan kuota penyimpanan server dengan indikator warna berbasis ambang batas kapasitas.
- **Rangkaian Pengujian Fitur Komprehensif**: Penambahan 10 test suite fitur baru (`AttendanceAdminTest`, `AttendanceGeofenceTest`, `AttendanceVerificationTest`, `CompanySettingsTest`, `DashboardTest`, `DepartmentManagementTest`, `OutsideAttendanceTest`, `ProvisionalDpTrackerTest`, `SplitShiftAttendanceTest`, `UniversalSelfieTest`) dengan total 146 pengujian dan 3.514 asersi lolos 100%.

### Changed
- **Penyaringan Ketat Tag MOD pada Modal Jadwal Hari Ini**: Logika rendering badge `MOD` pada modal linimasa 24 jam dashboard (`resources/views/dashboard.blade.php`) kini secara ketat dievaluasi berdasarkan shift yang dijalankan staf pada hari bersangkutan (`$schedule->shift->code === 'MOD' || $schedule->shift->is_mod`), meniadakan badge MOD jika staf berkualifikasi MOD sedang bertugas pada shift reguler (`MO`, `MD`, `AF`, `NI`, `GO`).
- **Optimalisasi Visibilitas Tombol Presensi & Early Clock-Out Guard**: Tombol aksi *Clock In* dan *Clock Out* pada widget dashboard diperbesar (*high affordance* `w-full py-4 px-6 text-base sm:text-lg rounded-2xl`). Menekan tombol Clock Out sebelum jadwal berakhir ($T_{\text{now}} < T_{\text{end}}$) memicu dialog konfirmasi peringatan (*early clockout guard*) yang merinci jam kepulangan resmi sebelum membuka antarmuka kamera.
- **Peningkatan Kapasitas Payload Nginx**: Konfigurasi batas ukuran berkas unggahan `client_max_body_size` pada Nginx ditingkatkan menjadi `50M` untuk mengantisipasi unggahan swafoto resolusi tinggi dari kamera perangkat seluler modern.
- **Paritas Kamus Lokalisasi Dwi-Bahasa (i18n)**: Penambahan berkas lokalisasi baru `lang/id/attendance.php`, `lang/en/attendance.php`, `lang/id/departments.php`, `lang/en/departments.php`, `lang/id/company.php`, dan `lang/en/company.php` dengan paritas kunci 100%.

### Fixed
- **Penanganan Kesalahan Parsing JSON pada Submit Swafoto**: Penambahan inspeksi header `Content-Type` dan mitigasi pra-kompresi canvas di sisi klien pada `resources/views/dashboard.blade.php` sebelum memanggil `response.json()`, mencegah eksepsi *SyntaxError: Unexpected token '<' in JSON* saat server mengembalikan respons kesalahan non-JSON atau galat ukuran payload HTTP 413.
- **Izin Berkas Log Aplikasi Monolog**: Penyesuaian konfigurasi kanal `single` dan `daily` pada `config/logging.php` dengan opsi `'permission' => 0666` untuk mencegah kesalahan *Permission Denied* pada berkas `storage/logs/laravel.log`.
- **Sinkronisasi Skema Database Produksi PostgreSQL**: Eksekusi penambahan kolom `is_24_hours`, `description`, `geofence_radius`, `storage_limit_mb`, `photo_retention_months`, dan tabel `attendances` pada skema database PostgreSQL server.

## [v0.3.1] - 2026-11-04

### Added
- **Mesin Belah Shift (Split-Shift Engine)**: Endpoint `POST /roster/{workSchedule}/split` dan otorisasi `WorkSchedulePolicy` untuk membagi satu shift aktif menjadi dua jadwal kerja terpisah pada hari yang sama dengan kalkulasi otomatis titik tengah ($T_{\text{mid}}$) presisi, mendukung shift reguler maupun lintas hari (*cross-day*), serta menjaga imutabilitas durasi total ($Durasi_1 + Durasi_2 = Durasi_{\text{awal}}$).
- **Mesin Geser Shift Utuh (Shift Drag-to-Slide)**: Kemampuan menggeser balok shift terpasang secara horizontal di linimasa 24 jam menggunakan InteractJS (`lockAxis: 'x'`) dengan *snapping* kelipatan 15 menit, *floating tooltip* transformasi waktu real-time, dan preservasi durasi bersih shift tanpa perlu mengubah jam masuk dan jam pulang secara terpisah.
- **Modal Gantt Chart 24 Jam Hari Ini pada Dashboard**: Visualisasi linimasa operasional harian seluruh staf lintas departemen dalam modal native `<x-ui.modal maxWidth="4xl">` dengan sumbu waktu 24 jam (interval 2 jam), 12 garis kisi vertikal, pengelompokan per departemen, penanda balok proporsional, dan kolom staf *sticky*.
- **Badge Durasi Jam Bersih pada Balok Shift**: Penambahan indikator akumulasi jam kerja efektif (`8h`, `7.5h`, `12h`) di sudut kanan atas setiap balok shift pada kalender roster dengan tipografi mikro `text-3xs` dan penataan tata letak bebas tabrakan tombol aksi.
- **Menu Aksi Cepat Sentuh Mobile**: Popover interaksi cepat pada balok shift saat diketuk pada layar ponsel untuk mempermudah eksekusi *Split Shift* dan penghapusan jadwal.
- **Endpoint API Jadwal Harian Lintas Departemen**: Penambahan rute `GET /dashboard/today-schedules` dengan *eager loading* menyeluruh, isolasi multi-tenant, dan penyaringan berbasis peran (hanya jadwal `published` untuk staf biasa, dan penanda draf untuk manajer/admin).
- **Pengujian Otomatis Lanjutan**: Test suite `DashboardScheduleTest` untuk validasi isolasi multi-tenant serta skenario uji regresi 9 dan 10 pada `RosterInteractionTest`.

### Changed
- **Rekonstruksi Modal Jadwal Dashboard**: Menghapus seluruh kartu ringkasan statis, widget MOD, dan teks pengantar di dalam modal dashboard untuk mendedikasikan 100% ruang modal pada visualisasi linimasa Gantt 24 jam murni.
- **Dukungan Lebar Maksimum Modal**: Penambahan varian `maxWidth="3xl"` hingga `maxWidth="6xl"` (khususnya `sm:max-w-4xl`) pada komponen native dialog `<x-ui.modal>`.
- **Ekstensi Payload Matriks Jadwal**: Penambahan atribut `duration_hours` dan `duration_label` pada `WorkSchedule::toMatrixPayload()` serta alias metode `getDurationInHours()`.
- **Sinkronisasi Paritas Bahasa (i18n)**: Penambahan berkas lokalisasi dwi-bahasa baru `lang/id/dashboard.php` dan `lang/en/dashboard.php` serta kunci belah shift pada `roster.php`.

### Fixed
- **Eliminasi Overflow Horizontal Mobile pada Toolbar Roster**: Pembungkusan kontainer navigasi, badge status publikasi, dan bilah ringkasan aksi menggunakan `flex-wrap` dan kontainer scroll horizontal mandiri `.no-scrollbar` sehingga antarmuka tetap rapi pada layar gawai seluler beresolusi 360px–430px.
- **Pencegahan Konflik Event Gestur Geser & Klik**: Penambahan atribut penanda status geser (`justSlid`) untuk mencegah terbukanya popover aksi saat balok shift selesai diseret.

## [v0.3.0] - 2026-11-01

### Added
- **Gantt Chart Roster Bulanan Dual-Axis Sticky**: Tampilan matriks kalender penjadwalan kerja 24 jam interaktif dengan header tanggal dan kolom staf *sticky* bebas *double-scroll* via slot `@slot('fullbleed')`.
- **Drag-and-Drop Shift Palette**: Penugasan jadwal cepat dari palet template shift dan tombol libur *OFF / DP* langsung ke sel kalender karyawan.
- **Mesin Resize Presisi InteractJS**: Penyesuaian mikro jam masuk dan pulang shift melalui handle penarik dengan *snapping* 15 menit, kalkulasi sirkular modulo 24 jam, dan *floating tooltip* real-time.
- **Visualisasi Shift Lintas Hari (Overnight / Cross-Day)**: Dukungan penuh shift melewati tengah malam (misal `NI` 23:00–07:00 dan `MOD` 19:00–07:00) lengkap dengan balok sambungan otomatis pada tanggal berikutnya.
- **Linimasa 24 Jam Expandable**: Kemampuan memperlebar kolom tanggal kalender menjadi linimasa 24 jam dengan 6 panduan segmen waktu (interval 4 jam) untuk audit visual *overlap* jadwal staf.
- **Mesin Touch-Drag & Touch-Tap Mobile**: Dukungan gestur seret layar sentuh pada perangkat Android dan iOS dengan pencegahan *native scroll*, elemen klon melayang *hardware-accelerated*, deteksi target *drop* via `elementFromPoint`, serta mode ketukan alternatif.
- **Deteksi Turnaround Istirahat (< 8 Jam)**: Mesin evaluasi *soft turnaround* non-blocking yang mendeteksi jeda istirahat tidak memadai antar-shift berdekatan dengan dialog konfirmasi persetujuan (*override*).
- **Formasi Operasional 24 Jam & Gap Detector**: Pelacakan otomatis kecukupan kuota minimum staf departemen 24 jam pada shift pagi (`MO`), siang (`AF`), dan malam (`NI`) dengan indikator badge `GAP`.
- **Audit Penugasan Manager on Duty (MOD)**: Baris audit harian ketersediaan penanggung jawab operasional hotel dan filter visual khusus staf bertag `MOD_ELIGIBLE`.
- **Siklus Hidup Draf & Ghost Pending-Delete**: Penandaan visual jadwal draf baru (transparansi 70% bergaris putus-putus) dan bayangan *ghost* jadwal terpublikasi yang dihapus (transparansi 30% bergaris coret merah) sebelum publikasi resmi.
- **Fitur Batalkan Ubahan Draf (Discard Changes)**: Endpoint `POST /roster/discard` dan tombol aksi toolbar dengan dialog konfirmasi untuk membatalkan seluruh mutasi draf seketika.
- **Modal Pengaturan Master Shift & Immutabilitas Historis**: Modal konfigurasi shift kerja dengan jaminan immutabilitas jadwal historis (snapshot jam kerja) serta formulir pembuatan master shift baru.
- **Modul Edit & Hapus Staf Direktori**: Halaman edit profil kepegawaian dan tombol hapus staf minimalis dengan dialog konfirmasi destruktif native `<dialog>`, dilengkapi proteksi RBAC ketat dan pencegahan penghapusan akun sendiri.
- **Tag Fungsional `VIEW_ALL_SCHEDULES`**: Akses peninjauan kalender roster lintas departemen (*read-only*) dengan proteksi isolasi mutasi tetap pada departemen manajer yang bersangkutan.
- **Multi-Superuser Provisioning**: Kemampuan pendaftaran multi *super user* setara di dalam satu entitas perusahaan.
- **Indikator Beban Kerja Mingguan**: Deteksi dan penanda visual otomatis karyawan dengan akumulasi jam kerja melebihi standar 40 jam/minggu.

### Changed
- **Pembaruan Skema Relasional PostgreSQL 18**: Penambahan tabel `shifts` dan `work_schedules` dengan indeks gabungan `(company_id, schedule_date)` dan `(employee_id, schedule_date)`.
- **Dukungan Multi-Shift per Hari**: Pelepasan batasan *unique constraint* tunggal pada `work_schedules` untuk mendukung karyawan memiliki lebih dari satu shift dalam tanggal yang sama (*split-shift*).
- **Perbaikan Stacking Context Topbar**: Penataan ulang hirarki *z-index* header topbar (`z-50`) agar menu *dropdown* profil dan *Logout* tidak tertutup oleh sel *sticky* matriks kalender (`z-30`).
- **Optimalisasi Animasi Kolom Staf**: Penerapan transisi lebar terakselerasi perangkat keras dengan kurva *cubic-bezier* saat kolom nama staf diciutkan ke mode *rail* (`w-16`) maupun dilebarkan (`w-64`).
- **Paritas Lokalisasi (i18n) 100%**: Harmonisasi seluruh kunci terjemahan pada kamus `lang/id` dan `lang/en` untuk modul `roster` dan `staff`.

### Fixed
- **Preservasi Jadwal Published saat Batal Resize**: Penambahan kolom `published_start_time` dan `published_end_time` pada tabel `work_schedules` untuk memastikan jadwal terpublikasi yang di-*resize* lalu dibatalkan drafnya kembali ke ukuran awal alih-alih terhapus.
- **Propagasi Event Resize**: Perbaikan *event bubbling* pada pegangan resize kiri dan kanan dengan mengeliminasi `@mousedown.stop` yang memblokir penangkapan gesture oleh InteractJS.
- **Kalkulasi Durasi Modulo 24 Jam**: Koreksi rumus kalkulasi jam kerja untuk shift malam/lintas hari sehingga durasi dihitung akurat berdasarkan $(T_{\text{end}} + 24) - T_{\text{start}}$.
- **Pembersihan Integritas Referensi Hapus Staf**: Penanganan relasi bawahan (`manager_id = null`), jadwal kerja, dan akun pengguna saat seorang karyawan dihapus.

## [v0.2.0] - 2026-11-01

### Added
- **Infrastruktur Multi-Tenant**: Arsitektur server dan skema database relasional PostgreSQL 18 terisolasi untuk mendukung multi-tenancy antar properti.
- **Dual-Auth Engine**: Sistem autentikasi ganda yang mendukung Google OAuth 2.0 berbasis whitelist serta opsi login manual menggunakan username/email dan kata sandi.
- **Closed Provisioning**: Pengelolaan penambahan staf internal terisolasi per departemen dengan dukungan alamat email Google personal (@gmail.com).
- **5-Tier RBAC Policies**: Tata kelola otorisasi 5 tingkat (*Super Admin*, *Corporate Executive*, *HR Admin*, *Department Manager*, dan *Staff*).
- **Dynamic Tenant Branding**: Injeksi warna aksen dan identitas visual masing-masing properti hotel secara dinamis.
- **Design System Opsi C**: Token warna semantik mandiri, komponen dialog modal native, dan tabel data berdensitas tinggi.
- **WCAG AA Contrast Engine**: Mesin kalkulasi rasio kontras warna otomatis di sisi server untuk memastikan keterbacaan teks memenuhi standar WCAG AA (rasio ≥ 4.5:1).
- **Sistem Multi-Bahasa (i18n)**: Dukungan penuh dwi-bahasa (Indonesia dan Inggris) dengan resolusi preferensi berjenjang.
- **Unified Chrome Frame**: Tata letak layar penuh terpadu dengan navigasi mulus dan isolasi scrollbar konten.
- **Nomenklatur DP (Day of Payment)**: Standarisasi istilah DP untuk pencatatan hak libur pengganti dan kompensasi shift operasional.

### Changed
- **Pelepasan Dependensi DaisyUI**: Mengganti komponen bawaan dengan styling mandiri untuk mencegah konflik warna aksen korporat.
- **Peningkatan Kontras Dark Mode**: Optimalisasi palet warna tema gelap untuk kenyamanan visual dan kepatuhan aksesibilitas.
- **Pengalihan Rute Utama**: Akses rute utama otomatis diarahkan ke halaman login atau dashboard operasional.
- **Pencegahan Layout Shift (Anti-FOUS)**: Transisi mulus pada navigasi dan sidebar tanpa kedipan tampilan.

### Removed
- **Penutupan Registrasi Publik**: Penonaktifan pendaftaran mandiri demi keamanan tata kelola akun internal hotel.
