package com.instructionjob.app;

import android.Manifest;
import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageInfo;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.print.PrintManager;
import android.view.View;
import android.view.WindowManager;
import android.webkit.DownloadListener;
import android.webkit.JavascriptInterface;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.LinearLayout;
import android.widget.Toast;

import org.json.JSONObject;

import java.net.HttpURLConnection;
import java.net.URL;

/**
 * Instruction Job – aplikasi Android pembungkus web (WebView) untuk HP / scanner operator.
 * - Selalu layar penuh (bar status & navigasi disembunyikan), portrait, layar tidak mati sendiri.
 * - Membuka server intranet (default http://10.64.6.28/instruction-job/), alamat bisa diganti
 *   dari halaman "server tidak terjangkau".
 * - Scanner QR kamera native (ZXing) -> dipanggil web lewat window.IJNative.
 */
public class MainActivity extends Activity {
    static final String DEFAULT_URL = "http://10.64.6.28/instruction-job/";
    static final String OFFLINE_URL = "file:///android_asset/offline.html";
    static final int REQ_FILE = 11, REQ_CAMERA = 12;

    private final Handler ui = new Handler(Looper.getMainLooper());
    private LinearLayout root;
    private WebView web;
    private ScannerPanel scanner;
    private ValueCallback<Uri[]> fileCb;
    private volatile boolean offline;
    private String failedUrl;
    private String pendingHint;
    private long lastBack;
    private int probeId;
    /** Server mati / IP salah: koneksi bisa menggantung lama -> setelah 15 dtk tampilkan halaman offline. */
    private final Runnable loadTimeout = new Runnable() {
        public void run() {
            String u = web.getUrl();
            web.stopLoading();
            showOffline(u == null || u.startsWith("file:") ? serverUrl() : u, "Tidak ada respon dari server (15 detik)");
        }
    };

    private SharedPreferences prefs() { return getSharedPreferences("ij", MODE_PRIVATE); }

    String serverUrl() { return prefs().getString("url", DEFAULT_URL); }

    String versionName() {
        try {
            PackageInfo p = getPackageManager().getPackageInfo(getPackageName(), 0);
            return p.versionName;
        } catch (Exception e) { return "?"; }
    }

    int versionCode() {
        try {
            return getPackageManager().getPackageInfo(getPackageName(), 0).versionCode;
        } catch (Exception e) { return 0; }
    }

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);

        root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(0xFF111827);

        scanner = new ScannerPanel(this, new ScannerPanel.Listener() {
            @Override public void onCode(String code) { js("window.IJNativeScan&&IJNativeScan.onCode(" + JSONObject.quote(code) + ")"); }
            @Override public void onClose() { hideScanner(); js("window.IJNativeScan&&IJNativeScan.onClose&&IJNativeScan.onClose()"); }
            @Override public void onError(String msg) { hideScanner(); jsError(msg); }
        });
        scanner.setVisibility(View.GONE);
        root.addView(scanner, new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, 0));

        web = new WebView(this);
        root.addView(web, new LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, 0, 1f));
        setContentView(root);

        setupWeb();
        hideBars();
        getWindow().getDecorView().setOnSystemUiVisibilityChangeListener(new View.OnSystemUiVisibilityChangeListener() {
            @Override public void onSystemUiVisibilityChange(int vis) {
                if ((vis & View.SYSTEM_UI_FLAG_FULLSCREEN) == 0) ui.postDelayed(new Runnable() { public void run() { hideBars(); } }, 2500);
            }
        });

        if (state == null || web.restoreState(state) == null) load(serverUrl());
    }

    @SuppressWarnings("deprecation")
    private void hideBars() {
        getWindow().getDecorView().setSystemUiVisibility(
                View.SYSTEM_UI_FLAG_HIDE_NAVIGATION
                        | View.SYSTEM_UI_FLAG_FULLSCREEN
                        | View.SYSTEM_UI_FLAG_IMMERSIVE_STICKY);
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) hideBars();
    }

    @SuppressWarnings("deprecation")
    private void setupWeb() {
        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setMediaPlaybackRequiresUserGesture(false);
        s.setTextZoom(100);                 // ukuran huruf sistem besar tidak merusak layout
        s.setSupportZoom(false);
        s.setBuiltInZoomControls(false);
        s.setAllowFileAccess(false);        // file:///android_asset tetap bisa
        s.setMixedContentMode(WebSettings.MIXED_CONTENT_ALWAYS_ALLOW);
        s.setUserAgentString(s.getUserAgentString() + " IJApp/" + versionName());
        WebView.setWebContentsDebuggingEnabled(true);   // debug: chrome://inspect di PC
        web.setBackgroundColor(0xFF111827);   // gelap selama memuat (bukan layar putih kosong)
        web.addJavascriptInterface(new Bridge(), "IJNative");

        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView v, String url) {
                if (url.startsWith("file:///android_asset/")) return false;
                Uri u = Uri.parse(url);
                String host = Uri.parse(serverUrl()).getHost();
                String scheme = u.getScheme() == null ? "" : u.getScheme();
                // APK update -> download lewat browser HP (bukan dimuat di WebView)
                if (u.getPath() != null && u.getPath().toLowerCase().endsWith(".apk")) {
                    openExternal(url);
                    return true;
                }
                if ((scheme.equals("http") || scheme.equals("https")) && host != null && host.equalsIgnoreCase(u.getHost())) {
                    armTimeout();
                    return false;
                }
                openExternal(url);
                return true;
            }

            @Override
            public void onReceivedError(WebView v, int code, String desc, String url) {
                // hanya halaman utama (WebView API 23+ meneruskan ke sini khusus main frame)
                if (url == null || url.startsWith("file:")) return;
                ui.removeCallbacks(loadTimeout);
                showOffline(url, desc);
            }

            @Override
            public void onPageCommitVisible(WebView v, String url) { ui.removeCallbacks(loadTimeout); }

            @Override
            public void onPageFinished(WebView v, String url) {
                ui.removeCallbacks(loadTimeout);
                // scanner keyboard langsung masuk ke halaman
                if (url != null && !url.startsWith("file:") && !offline) v.requestFocus(View.FOCUS_DOWN);
            }
        });

        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView w, ValueCallback<Uri[]> cb, FileChooserParams p) {
                if (fileCb != null) fileCb.onReceiveValue(null);
                fileCb = cb;
                try {
                    startActivityForResult(p.createIntent(), REQ_FILE);
                } catch (ActivityNotFoundException e) {
                    fileCb = null;
                    toast("Tidak ada aplikasi untuk memilih file");
                    return false;
                }
                return true;
            }
        });

        web.setDownloadListener(new DownloadListener() {
            @Override
            public void onDownloadStart(String url, String ua, String cd, String mime, long len) {
                ui.removeCallbacks(loadTimeout);
                openExternal(url);
            }
        });
    }

    private void load(String url) {
        armTimeout();
        web.loadUrl(url);
    }

    private void armTimeout() {
        ui.removeCallbacks(loadTimeout);
        ui.postDelayed(loadTimeout, 15000);
    }

    private void openExternal(String url) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
        } catch (Exception e) {
            toast("Tidak bisa membuka: " + url);
        }
    }

    // ================= Server tidak terjangkau =================
    private void showOffline(String url, String desc) {
        ui.removeCallbacks(loadTimeout);
        offline = true;
        failedUrl = url;
        String q = "?url=" + Uri.encode(serverUrl()) + "&err=" + Uri.encode(desc == null ? "" : desc) + "&v=" + Uri.encode(versionName());
        web.loadUrl(OFFLINE_URL + q);
        startProbe();
    }

    /** Cek server tiap 4 detik; begitu bisa dijangkau, halaman dimuat ulang otomatis. */
    private void startProbe() {
        final int id = ++probeId;
        new Thread(new Runnable() {
            public void run() {
                while (offline && id == probeId) {
                    try { Thread.sleep(4000); } catch (InterruptedException e) { return; }
                    if (!offline || id != probeId) return;
                    if (reachable(serverUrl())) {
                        ui.post(new Runnable() { public void run() { if (offline) reload(); } });
                        return;
                    }
                }
            }
        }).start();
    }

    private static boolean reachable(String url) {
        HttpURLConnection c = null;
        try {
            c = (HttpURLConnection) new URL(url).openConnection();
            c.setConnectTimeout(3000);
            c.setReadTimeout(3000);
            c.setRequestMethod("GET");
            return c.getResponseCode() > 0;
        } catch (Exception e) {
            return false;
        } finally {
            if (c != null) c.disconnect();
        }
    }

    private void reload() {
        offline = false;
        probeId++;
        String u = failedUrl;
        failedUrl = null;
        load(u != null && u.startsWith(serverUrl()) ? u : serverUrl());
    }

    // ================= Scanner kamera =================
    private void showScanner(String hint) {
        if (Build.VERSION.SDK_INT >= 23 && checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            pendingHint = hint;
            requestPermissions(new String[]{Manifest.permission.CAMERA}, REQ_CAMERA);
            return;
        }
        LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) scanner.getLayoutParams();
        lp.height = (int) (root.getHeight() * 0.42f);
        scanner.setLayoutParams(lp);
        scanner.setVisibility(View.VISIBLE);
        scanner.start(hint);
    }

    private void hideScanner() {
        scanner.stop();
        scanner.setVisibility(View.GONE);
        web.requestFocus(View.FOCUS_DOWN);
    }

    @Override
    public void onRequestPermissionsResult(int req, String[] perms, int[] res) {
        if (req != REQ_CAMERA) return;
        if (res.length > 0 && res[0] == PackageManager.PERMISSION_GRANTED) showScanner(pendingHint);
        else jsError("Izin kamera ditolak. Izinkan kamera untuk aplikasi Instruction Job di Pengaturan.");
    }

    // ================= JS =================
    private void js(final String code) {
        ui.post(new Runnable() { public void run() { web.evaluateJavascript(code, null); } });
    }

    private void jsError(String msg) {
        js("(window.IJNativeScan&&IJNativeScan.onError)?IJNativeScan.onError(" + JSONObject.quote(msg) + "):alert(" + JSONObject.quote(msg) + ")");
    }

    private void toast(String msg) { Toast.makeText(this, msg, Toast.LENGTH_LONG).show(); }

    /** Dipanggil dari web: window.IJNative.xxx() */
    class Bridge {
        @JavascriptInterface public String version() { return versionName(); }
        @JavascriptInterface public int versionCode() { return MainActivity.this.versionCode(); }
        @JavascriptInterface public String server() { return serverUrl(); }

        @JavascriptInterface public boolean hasCamera() {
            return getPackageManager().hasSystemFeature(PackageManager.FEATURE_CAMERA_ANY);
        }

        @JavascriptInterface public void scanStart(final String hint) {
            ui.post(new Runnable() { public void run() { showScanner(hint); } });
        }

        @JavascriptInterface public void scanResume(final String hint) {
            ui.post(new Runnable() { public void run() { if (scanner.getVisibility() == View.VISIBLE) scanner.resume(hint); } });
        }

        @JavascriptInterface public void scanStop() {
            ui.post(new Runnable() { public void run() { if (scanner.getVisibility() == View.VISIBLE) hideScanner(); } });
        }

        @JavascriptInterface public void setServer(final String url) {
            final String u = url == null ? "" : url.trim();
            if (!u.matches("(?i)^https?://[^\\s/]+.*")) return;
            prefs().edit().putString("url", u.endsWith("/") ? u : u + "/").apply();
            ui.post(new Runnable() { public void run() { failedUrl = null; reload(); } });
        }

        @JavascriptInterface public void retry() {
            ui.post(new Runnable() { public void run() { reload(); } });
        }

        @JavascriptInterface public void print(final String name) {
            ui.post(new Runnable() {
                public void run() {
                    PrintManager pm = (PrintManager) getSystemService(PRINT_SERVICE);
                    String n = (name == null || name.isEmpty()) ? "Instruction Job" : name;
                    if (pm != null) pm.print(n, web.createPrintDocumentAdapter(n), null);
                }
            });
        }
    }

    // ================= Lifecycle =================
    @Override
    @SuppressWarnings("deprecation")
    public void onBackPressed() {
        if (scanner.getVisibility() == View.VISIBLE) {
            hideScanner();
            js("window.IJNativeScan&&IJNativeScan.onClose&&IJNativeScan.onClose()");
            return;
        }
        // modal web (adjust, NG, konfirmasi) ditutup dulu
        web.evaluateJavascript("window.IJNativeBack?IJNativeBack():false", new ValueCallback<String>() {
            @Override public void onReceiveValue(String handled) {
                if ("true".equals(handled)) return;
                if (web.canGoBack() && !offline) { web.goBack(); return; }
                long now = System.currentTimeMillis();
                if (now - lastBack < 2000) { finish(); return; }
                lastBack = now;
                toast("Tekan Back sekali lagi untuk keluar");
            }
        });
    }

    @Override
    protected void onActivityResult(int req, int res, Intent data) {
        if (req == REQ_FILE && fileCb != null) {
            fileCb.onReceiveValue(WebChromeClient.FileChooserParams.parseResult(res, data));
            fileCb = null;
            return;
        }
        super.onActivityResult(req, res, data);
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    protected void onPause() {
        super.onPause();
        scanner.pauseCamera();
        web.onPause();
    }

    @Override
    protected void onResume() {
        super.onResume();
        web.onResume();
        hideBars();
        scanner.resumeCamera();
        if (scanner.getVisibility() != View.VISIBLE) web.requestFocus(View.FOCUS_DOWN);
    }

    @Override
    protected void onDestroy() {
        ui.removeCallbacks(loadTimeout);
        offline = false;
        probeId++;
        scanner.stop();
        web.destroy();
        super.onDestroy();
    }
}
