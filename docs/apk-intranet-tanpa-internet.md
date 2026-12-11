# Membuat APK Android untuk Web Intranet (Install Tanpa Internet, Selalu Full Screen)

Rangkuman dari project **Instruction Job**. Cara ini bisa dipakai untuk web intranet lain (misalnya IMPACS)
supaya bisa di-install di HP / scanner operator **tanpa internet** dan selalu **full screen**.

Contoh lengkap yang sudah jadi ada di repo https://github.com/ramadhantnovrian-code/instruction-job,
di folder `android-app/`. Folder itu bisa di-copy, lalu tinggal ganti nama, alamat server, dan ikon.

---

## 1. Kenapa tidak cukup pakai PWA?

| Cara | Masalah di jaringan pabrik (http, tanpa internet) |
|---|---|
| PWA "Install app" dari Chrome | Di Android, PWA asli (WebAPK) **dibuat di server Google**. Tanpa internet Chrome hanya membuat **shortcut** biasa yang tetap terbuka sebagai tab Chrome, sehingga address bar tetap terlihat. Ini keterbatasan resmi Chrome (issue 372866273, *Won't Fix*). |
| Shortcut Chrome + Fullscreen API | Bisa full screen, tapi harus ada sentuhan / scan dulu dan bisa keluar sendiri (tombol Back, pindah halaman). |
| Flag `unsafely-treat-insecure-origin-as-secure` | Hanya membuat http dianggap aman (service worker jalan). **Tidak** menyelesaikan masalah WebAPK yang butuh internet. |

**Solusinya** adalah membuat APK sendiri yang berisi WebView (browser di dalam aplikasi) dan membuka
alamat server intranet. APK di-download dari server intranet itu sendiri, lalu di-install. Seluruh
prosesnya tidak memerlukan internet.

---

## 2. Gambaran Solusi

```
Server intranet (Apache / XAMPP)
├── web seperti biasa (PHP)
├── download/aplikasi.apk     ← APK hasil build
└── download/app.json         ← versi APK (untuk tombol Install / Update)

HP / scanner (WiFi pabrik, tanpa internet)
1. Buka web di Chrome → tombol "Install" (buatan sendiri, khusus Android)
2. Download APK dari server → install
3. Buka aplikasi → WebView full screen ke http://IP-server/...
```

Isi aplikasi Android (sekitar 2 file Java, tanpa library besar):
- **WebView full screen**: status bar dan tombol navigasi disembunyikan (*immersive sticky*), portrait, layar tidak mati sendiri.
- **http intranet diizinkan** (`usesCleartextTraffic="true"`).
- **Halaman "Server tidak terjangkau"**: muncul bila tidak ada respon 15 detik, menyambung ulang otomatis, dan alamat server bisa diganti dari situ.
- **Tombol Back HP**: menutup popup web dulu; tekan Back 2x untuk keluar.
- **Upload file dan print** tetap jalan.
- **Scanner fisik** (yang mengetik seperti keyboard) langsung jalan. Halaman tidak reload saat scanner tersambung karena `configChanges` di manifest sudah mencakup `keyboard|keyboardHidden`.
- **Opsional: kamera QR native** (library ZXing), karena kamera browser diblokir di alamat http.

---

## 3. Yang Dibutuhkan di PC Build

- **Android SDK.** Biasanya sudah ada kalau Android Studio terinstall, di `%LOCALAPPDATA%\Android\Sdk`. Yang dipakai:
  - *Platform* `android-34`
  - *build-tools*: aapt2, d8, zipalign, apksigner
- **JDK 11 atau lebih baru.** Android Studio sudah membawa JDK 17 di `C:\Program Files\Android\Android Studio\jbr`.
- **Tidak perlu Gradle dan tidak perlu internet.** PC kantor tidak bisa mengakses Maven/Google, jadi APK dibuat langsung dengan tools SDK lewat script PowerShell `build.ps1`.
- Library QR (opsional) cukup 1 file jar: `zxing-core-3.5.4.jar`. Ambil dari repo Instruction Job di `android-app/libs/`.

---

## 4. Langkah Membuat (Adaptasi untuk IMPACS)

1. **Copy folder `android-app/`** dari repo Instruction Job ke project IMPACS.
2. **Ubah identitas aplikasi:**
   - `AndroidManifest.xml`:
     - `package="com.instructionjob.app"` → misalnya `com.impacs.app` (harus unik per aplikasi);
     - `versionCode` / `versionName`.
   - `res/values/strings.xml`: `app_name`.
   - `src/.../MainActivity.java`:
     - `DEFAULT_URL = "http://10.64.6.28/instruction-job/"` → alamat IMPACS;
     - baris `package` di file Java juga disesuaikan, dan foldernya dipindah ke `src/com/impacs/app/`.
   - Ikon di `res/mipmap-*/ic_launcher.png`, ukuran 48 / 72 / 96 / 144 / 192 px.
   - Warna latar di `res/values/styles.xml`.
3. **Kalau tidak butuh kamera QR**, hapus `ScannerPanel.java`, bagian scanner di `MainActivity`, izin `CAMERA` di manifest, dan jar ZXing. Ukuran APK jadi jauh lebih kecil.
4. **Build:**
   ```powershell
   powershell -ExecutionPolicy Bypass -File android-app\build.ps1
   ```
   Isi script, berurutan:

   | Langkah | Tool | Hasil |
   |---|---|---|
   | 1 | `aapt2 compile` + `aapt2 link` | resource dan manifest jadi APK dasar |
   | 2 | `javac -source 8 -target 8 -bootclasspath android.jar` | file `.class` |
   | 3 | `d8 --min-api 21` | `classes.dex` |
   | 4 | `aapt add` + `zipalign` | APK utuh |
   | 5 | `keytool` (hanya build pertama) + `apksigner sign` | APK bertanda tangan |
   | 6 | — | `download/app.json` (versi, ukuran, sha256) |

5. **Kunci tanda tangan (PENTING).** Build pertama membuat `android-app/keystore/*.jks` beserta passwordnya.
   - **Jangan di-commit** (sudah di `.gitignore`).
   - **Backup** di tempat aman. Update APK wajib ditandatangani kunci yang sama. Kalau kunci hilang, semua device harus uninstall aplikasi lama dulu.

---

## 5. Perubahan di Sisi Web

1. **`.htaccess`**, supaya APK ter-download dengan benar dan tidak di-cache:
   ```apache
   <IfModule mod_mime.c>
     AddType application/vnd.android.package-archive .apk
   </IfModule>
   <IfModule mod_headers.c>
     <FilesMatch "^(aplikasi\.apk|app\.json)$">
       Header set Cache-Control "no-cache, no-store, must-revalidate"
     </FilesMatch>
     <FilesMatch "\.apk$">
       Header set Content-Disposition "attachment; filename=aplikasi.apk"
     </FilesMatch>
   </IfModule>
   ```
2. **Hilangkan "Install app" bawaan Chrome di Android.** Caranya, jangan kirim `<link rel="manifest">` ke Android, sehingga satu-satunya jalan install adalah tombol Install (APK):
   ```php
   <?php if (!preg_match('/Android/i', $_SERVER['HTTP_USER_AGENT'] ?? '')): ?>
   <link rel="manifest" href="manifest.webmanifest">   <!-- PC tetap PWA -->
   <?php endif; ?>
   ```
3. **Tombol "Install" (khusus Android).** Logikanya, lihat `js/pwa.js` di repo Instruction Job:
   - Baca `download/app.json`. Kalau ada dan device-nya Android, tampilkan tombol **Install**.
   - Klik tombol → popup berisi langkah install → `location.href = 'download/aplikasi.apk'`.
   - Di dalam aplikasi, User-Agent berisi `IJApp/<versi>` dan tersedia `window.IJNative.versionCode()`. Kalau versi di `app.json` lebih besar, tombol berubah menjadi **Update**.
   - Di dalam aplikasi, matikan fitur yang tidak perlu (auto-fullscreen, service worker).

   Untuk IMPACS, tanda di User-Agent (`IJApp`) dan nama objek (`IJNative`) bisa diganti, misalnya `ImpacsApp`. Ubah di `MainActivity.java` dan di JS-nya.
4. **Deploy:** folder `download/` ikut di-commit, lalu cukup `git pull` di server.

---

## 6. Langkah Install di HP / Scanner (untuk Operator)

1. Buka alamat web di Chrome → tekan tombol **Install** → **Download**.
2. Chrome memperingatkan karena alamatnya http:
   - *"File can't be downloaded securely"* → **Keep / Simpan**
   - *"File might be harmful"* → **Download anyway / Tetap download**
3. Buka file APK dari notifikasi atau folder Download.
4. Pertama kali, Android meminta izin **Install unknown apps** → Settings → aktifkan → kembali → **Install**.
5. Muncul **Google Play Protect "App scan recommended"**:
   - pilih **More details → Install without scanning** (*Detail lainnya → Instal tanpa memindai*);
   - jangan pilih *Scan app*, karena itu butuh internet.
6. Buka aplikasi dari layar utama. Aplikasi langsung full screen.

Tidak ada langkah yang butuh internet. Ini sudah diuji di Android 15 dengan WiFi tanpa internet.

**Catatan:** device yang dikunci IT (MDM, misalnya Zebra/Honeywell yang dikelola) bisa memblokir *unknown apps*. Untuk device seperti itu, minta admin IT membuka izinnya, atau pasang APK lewat MDM.

---

## 7. Update Aplikasi

1. Naikkan `android:versionCode` (+1) dan `versionName` di `AndroidManifest.xml`.
2. Jalankan `build.ps1` di PC yang menyimpan keystore → commit → `git pull` di server.
3. Di aplikasi muncul tombol **Update** → download → install (data login / pengaturan tetap ada).

---

## 8. Kendala yang Ditemui (dan Solusinya)

| Kendala | Solusi |
|---|---|
| Maven / Gradle tidak bisa download (PC kantor tanpa internet) | Build manual dengan tools SDK (`build.ps1`). Jar ZXing diambil dari paket PyPI `zxing`, satu-satunya situs yang bisa diakses. |
| Server mati → WebView menampilkan layar putih sangat lama | Batas waktu 15 detik di aplikasi → halaman "Server tidak terjangkau" + cek ulang otomatis tiap 4 detik. |
| Link `.apk` di dalam aplikasi dianggap halaman gagal dimuat | Link `.apk` dibuka lewat browser HP (`Intent.ACTION_VIEW`), bukan di WebView. |
| Kamera web (`getUserMedia`) diblokir di http | Kamera QR native (ZXing) dipanggil dari JS lewat `window.IJNative.scanStart()`. |
| Scanner Bluetooth / USB tersambung → halaman reload | `android:configChanges="...keyboard|keyboardHidden|navigation..."` di manifest. |
| Ukuran huruf sistem besar merusak layout | `WebSettings.setTextZoom(100)`. |
| Pengujian | Emulator Android Studio: alamat PC dari emulator = `http://10.0.2.2/...`. Debug WebView dari PC lewat `chrome://inspect`. |
