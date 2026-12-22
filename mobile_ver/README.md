# PolyLife Mobile

Flutter app untuk pengguna mobile PolyLife.

## Build APK rilis (AOT)

Salin `android/.env.example` ke `android/.env`, lalu isi lokasi keystore,
password, dan alias. Gunakan nilai tanpa tanda kutip dan `/` untuk pemisah path.
Variabel environment Windows/CI memiliki prioritas di atas `.env`.
Konfigurasi lama `android/key.properties` tetap didukung sebagai cadangan.

Jalankan `flutter build apk --release`. Hasilnya ada di
`build/app/outputs/flutter-apk/app-release.apk`.
Cadangkan file `.jks` dan `android/.env`; keduanya diabaikan Git.

## Push pengumuman kampus (Android)

- Daftarkan paket `site.polylife.app` ke Firebase, lalu simpan
  `google-services.json` di `android/app/` sebelum build APK.
- Di server Laravel, terapkan migrasi dan isi `FIREBASE_PROJECT_ID` dengan ID
  proyek yang sama. Sediakan Application Default Credentials dengan izin
  mengirim FCM. Jika memakai file service account, simpan di luar Git dan
  pasang file secara read-only pada worker antrean default. Arahkan
  `GOOGLE_APPLICATION_CREDENTIALS` ke path yang bisa dibaca worker.
- Login di APK baru, izinkan notifikasi, tekan Home, lalu terbitkan pengumuman
  ke akun uji dengan opsi kirim push aktif. Ketuk push untuk membuka detail pengumuman.
  Judul dan 100 karakter pertama pesan bisa terlihat di layar kunci.
  Jika ada gambar, Android dapat mengunduhnya melalui tautan bertanda tangan
  yang berlaku 24 jam. Pastikan APP_URL worker memakai URL HTTPS publik.
  Ulangi dengan akun dari kampus lain untuk mengecek pembatasan penerima.

Reminder To-Do dan Jadwal tetap dijadwalkan di perangkat.

## Mode aplikasi

- `uiOnly = false` di `lib/core/config/app_mode.dart`:
  - Login + API aktif (Sanctum token).
- `uiOnly = true`:
  - UI-only tanpa login gate dan tanpa request API.

## Konfigurasi API base URL

Base URL default ada di `lib/core/config/api_config.dart`:

- default: `http://10.0.2.2:8000/api/v1` (Android Emulator ke localhost)

Override saat run/build:

```bash
flutter run --dart-define=POLYLIFE_API_BASE_URL=https://domainkamu.com/api/v1
```

Contoh untuk HP fisik dalam 1 Wi-Fi dengan laptop:

```bash
flutter run --dart-define=POLYLIFE_API_BASE_URL=http://192.168.1.10:8000/api/v1
```

## Endpoint auth yang dipakai

- `POST /auth/login`
- `GET /auth/me`
- `POST /auth/logout`

Semua endpoint berada di prefix `api/v1` dan memakai Sanctum bearer token.
