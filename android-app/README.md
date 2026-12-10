# Instruction Job – aplikasi Android

Pembungkus WebView untuk HP / scanner operator. Membuka `http://10.64.6.28/instruction-job/` dalam
**layar penuh** (tanpa status bar / navigasi), portrait, layar tidak mati sendiri. Install **tanpa internet**:
APK di-download dari server intranet lewat tombol **Install** di web.

## Fitur
- Layar penuh permanen, Back HP menutup popup web dulu, Back 2x untuk keluar.
- Kamera QR native (ZXing): panel kamera di atas, halaman Scan tetap terlihat di bawah.
  Scan OK → kamera lanjut ke label berikutnya. NG → kamera ditutup, popup NG tampil.
- Server tidak terjangkau / 15 detik tanpa respon → halaman "Server tidak terjangkau",
  menyambung ulang otomatis tiap 4 detik. Alamat server bisa diganti di halaman itu (**Ubah alamat server**).
- Upload file (halaman Upload) & print (Print QR → print Android).
- Tombol **Update** muncul di web bila APK di server lebih baru dari yang terinstall.
- Debug dari PC: `chrome://inspect` (HP terhubung USB, USB debugging aktif).

## Build (tanpa Gradle / internet)
Butuh Android SDK (platform `android-34`, build-tools) dan JDK 11+ (Android Studio sudah membawa JDK 17).

```powershell
powershell -ExecutionPolicy Bypass -File android-app\build.ps1
```

Hasil: `download/instruction-job.apk` + `download/app.json` (versi, dibaca tombol Install / Update).
Deploy ke server = ikut ter-copy bersama web (folder `download/`).

### Update aplikasi
1. Naikkan `android:versionCode` (+1) dan `android:versionName` di `AndroidManifest.xml`.
2. Jalankan build lagi, deploy folder `download/` ke server.
3. Device yang sudah install akan melihat tombol **Update** di web.

### Kunci tanda tangan (PENTING)
Build pertama membuat `android-app/keystore/instruction-job.jks` + `keystore.properties` (password).
Folder ini **tidak di-commit** (repo public). **Backup** ke tempat aman: APK update wajib ditandatangani
kunci yang sama. Kalau hilang, semua device harus uninstall aplikasi lama dulu.

## Library
- ZXing core 3.5.4 (`libs/`), Apache License 2.0 – https://github.com/zxing/zxing
