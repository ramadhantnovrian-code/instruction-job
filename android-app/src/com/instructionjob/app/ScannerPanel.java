package com.instructionjob.app;

import android.app.Activity;
import android.content.Context;
import android.graphics.Canvas;
import android.graphics.Color;
import android.graphics.Matrix;
import android.graphics.Paint;
import android.graphics.SurfaceTexture;
import android.graphics.drawable.GradientDrawable;
import android.hardware.Camera;
import android.os.Build;
import android.os.Handler;
import android.os.HandlerThread;
import android.os.Looper;
import android.os.VibrationEffect;
import android.os.Vibrator;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.Surface;
import android.view.TextureView;
import android.view.View;
import android.widget.FrameLayout;
import android.widget.TextView;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.BinaryBitmap;
import com.google.zxing.DecodeHintType;
import com.google.zxing.PlanarYUVLuminanceSource;
import com.google.zxing.Result;
import com.google.zxing.common.HybridBinarizer;
import com.google.zxing.qrcode.QRCodeReader;

import java.util.Collections;
import java.util.EnumMap;
import java.util.List;
import java.util.Map;

/**
 * Panel kamera di bagian atas layar (web tetap terlihat di bawahnya).
 * Frame preview di-decode ZXing di thread kamera. Setelah 1 kode terbaca, decode berhenti sampai
 * web memanggil resume() (scan OK -> lanjut label berikutnya) atau stop() (NG -> panel ditutup).
 */
@SuppressWarnings("deprecation")   // android.hardware.Camera: paling sederhana & jalan di semua versi Android
public class ScannerPanel extends FrameLayout implements TextureView.SurfaceTextureListener, Camera.PreviewCallback {

    public interface Listener {
        void onCode(String code);
        void onClose();
        void onError(String msg);
    }

    private final Activity act;
    private final Listener listener;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private final TextureView tex;
    private final TextView hint, torchBtn;
    private final QRCodeReader reader = new QRCodeReader();
    private final Map<DecodeHintType, Object> hints = new EnumMap<>(DecodeHintType.class);

    private HandlerThread thread;
    private Handler bg;
    private Camera camera;
    private int pw, ph, rotation;
    private boolean want, torch, autoFocusLoop;
    private volatile boolean decoding;
    private String lastText;
    private long lastAt;

    public ScannerPanel(Activity a, Listener l) {
        super(a);
        act = a;
        listener = l;
        hints.put(DecodeHintType.POSSIBLE_FORMATS, Collections.singletonList(BarcodeFormat.QR_CODE));
        hints.put(DecodeHintType.CHARACTER_SET, "UTF-8");
        setBackgroundColor(Color.BLACK);

        tex = new TextureView(a);
        tex.setSurfaceTextureListener(this);
        addView(tex, new LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.MATCH_PARENT));
        addView(new Finder(a), new LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.MATCH_PARENT));

        hint = new TextView(a);
        hint.setTextColor(Color.WHITE);
        hint.setTextSize(TypedValue.COMPLEX_UNIT_SP, 14);
        hint.setGravity(Gravity.CENTER);
        hint.setBackgroundColor(0xB3111827);
        hint.setPadding(dp(12), dp(8), dp(12), dp(8));
        addView(hint, new LayoutParams(LayoutParams.MATCH_PARENT, LayoutParams.WRAP_CONTENT, Gravity.BOTTOM));

        TextView close = button("✕  Tutup");
        close.setOnClickListener(new OnClickListener() { public void onClick(View v) { listener.onClose(); } });
        LayoutParams lpc = new LayoutParams(LayoutParams.WRAP_CONTENT, dp(40), Gravity.TOP | Gravity.END);
        lpc.setMargins(dp(10), dp(10), dp(10), dp(10));
        addView(close, lpc);

        torchBtn = button("Senter");
        torchBtn.setVisibility(GONE);
        torchBtn.setOnClickListener(new OnClickListener() { public void onClick(View v) { toggleTorch(); } });
        LayoutParams lpt = new LayoutParams(LayoutParams.WRAP_CONTENT, dp(40), Gravity.TOP | Gravity.START);
        lpt.setMargins(dp(10), dp(10), dp(10), dp(10));
        addView(torchBtn, lpt);
    }

    private int dp(float v) { return (int) (v * getResources().getDisplayMetrics().density + 0.5f); }

    private TextView button(String text) {
        TextView b = new TextView(getContext());
        b.setText(text);
        b.setTextColor(Color.WHITE);
        b.setTextSize(TypedValue.COMPLEX_UNIT_SP, 14);
        b.setGravity(Gravity.CENTER);
        b.setPadding(dp(14), 0, dp(14), 0);
        GradientDrawable bgd = new GradientDrawable();
        bgd.setColor(0x99000000);
        bgd.setCornerRadius(dp(20));
        b.setBackground(bgd);
        return b;
    }

    // ================= API untuk MainActivity =================
    public void start(String h) {
        setHint(h);
        want = true;
        lastText = null;
        if (camera != null) decoding = true;
        else if (tex.isAvailable()) openCamera();
    }

    public void resume(String h) {
        setHint(h);
        ui.postDelayed(new Runnable() { public void run() { if (camera != null) decoding = true; } }, 500);
    }

    public void stop() {
        want = false;
        decoding = false;
        torch = false;
        closeCamera();
    }

    public void pauseCamera() { if (want) closeCamera(); }

    public void resumeCamera() { if (want && tex.isAvailable()) openCamera(); }

    private void setHint(String h) {
        hint.setText(h == null || h.isEmpty() ? "Arahkan QR label ke dalam kotak" : h);
    }

    // ================= Kamera =================
    private void ensureThread() {
        if (thread != null) return;
        thread = new HandlerThread("ij-camera");
        thread.start();
        bg = new Handler(thread.getLooper());
    }

    private void openCamera() {
        ensureThread();
        final SurfaceTexture st = tex.getSurfaceTexture();
        final int displayRot = act.getWindowManager().getDefaultDisplay().getRotation();
        bg.post(new Runnable() {
            public void run() {
                if (camera != null || !want) return;
                try {
                    int id = backCameraId();
                    Camera c = Camera.open(id);
                    Camera.CameraInfo info = new Camera.CameraInfo();
                    Camera.getCameraInfo(id, info);
                    int deg = displayRot == Surface.ROTATION_90 ? 90 : displayRot == Surface.ROTATION_180 ? 180 : displayRot == Surface.ROTATION_270 ? 270 : 0;
                    rotation = info.facing == Camera.CameraInfo.CAMERA_FACING_FRONT
                            ? (360 - (info.orientation + deg) % 360) % 360
                            : (info.orientation - deg + 360) % 360;
                    c.setDisplayOrientation(rotation);

                    Camera.Parameters p = c.getParameters();
                    Camera.Size best = null;
                    for (Camera.Size s : p.getSupportedPreviewSizes()) {
                        if (s.width * s.height > 1280 * 720) continue;
                        if (best == null || s.width * s.height > best.width * best.height) best = s;
                    }
                    if (best == null) best = p.getPreviewSize();
                    p.setPreviewSize(best.width, best.height);
                    List<String> fm = p.getSupportedFocusModes();
                    autoFocusLoop = false;
                    if (fm.contains(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE)) p.setFocusMode(Camera.Parameters.FOCUS_MODE_CONTINUOUS_PICTURE);
                    else if (fm.contains(Camera.Parameters.FOCUS_MODE_CONTINUOUS_VIDEO)) p.setFocusMode(Camera.Parameters.FOCUS_MODE_CONTINUOUS_VIDEO);
                    else if (fm.contains(Camera.Parameters.FOCUS_MODE_AUTO)) { p.setFocusMode(Camera.Parameters.FOCUS_MODE_AUTO); autoFocusLoop = true; }
                    c.setParameters(p);
                    pw = best.width;
                    ph = best.height;

                    int size = pw * ph * 3 / 2;
                    c.addCallbackBuffer(new byte[size]);
                    c.addCallbackBuffer(new byte[size]);
                    c.setPreviewCallbackWithBuffer(ScannerPanel.this);
                    c.setPreviewTexture(st);
                    c.startPreview();
                    camera = c;
                    decoding = true;
                    if (autoFocusLoop) focusLoop();

                    final List<String> flash = p.getSupportedFlashModes();
                    ui.post(new Runnable() {
                        public void run() {
                            applyTransform();
                            torchBtn.setVisibility(flash != null && flash.contains(Camera.Parameters.FLASH_MODE_TORCH) ? VISIBLE : GONE);
                            torchBtn.setText("Senter");
                        }
                    });
                } catch (final Exception e) {
                    closeCameraNow();
                    ui.post(new Runnable() { public void run() { listener.onError("Tidak bisa membuka kamera: " + e.getMessage()); } });
                }
            }
        });
    }

    private void focusLoop() {
        bg.postDelayed(new Runnable() {
            public void run() {
                if (camera == null || !autoFocusLoop) return;
                try { camera.autoFocus(null); } catch (Exception ignored) { }
                focusLoop();
            }
        }, 2000);
    }

    private static int backCameraId() {
        Camera.CameraInfo info = new Camera.CameraInfo();
        for (int i = 0; i < Camera.getNumberOfCameras(); i++) {
            Camera.getCameraInfo(i, info);
            if (info.facing == Camera.CameraInfo.CAMERA_FACING_BACK) return i;
        }
        return 0;
    }

    private void closeCamera() {
        decoding = false;
        if (bg == null) return;
        bg.post(new Runnable() { public void run() { closeCameraNow(); } });
    }

    private void closeCameraNow() {
        if (camera == null) return;
        try {
            camera.setPreviewCallbackWithBuffer(null);
            camera.stopPreview();
        } catch (Exception ignored) { }
        camera.release();
        camera = null;
    }

    private void toggleTorch() {
        if (bg == null) return;
        bg.post(new Runnable() {
            public void run() {
                if (camera == null) return;
                try {
                    Camera.Parameters p = camera.getParameters();
                    torch = !torch;
                    p.setFlashMode(torch ? Camera.Parameters.FLASH_MODE_TORCH : Camera.Parameters.FLASH_MODE_OFF);
                    camera.setParameters(p);
                    ui.post(new Runnable() { public void run() { torchBtn.setText(torch ? "Senter: ON" : "Senter"); } });
                } catch (Exception ignored) { }
            }
        });
    }

    /** Preview diperbesar (crop tengah) supaya tidak gepeng di panel. */
    private void applyTransform() {
        int vw = tex.getWidth(), vh = tex.getHeight();
        if (vw == 0 || vh == 0 || pw == 0) return;
        boolean rot = rotation % 180 != 0;
        float bw = rot ? ph : pw, bh = rot ? pw : ph;
        float scale = Math.max(vw / bw, vh / bh);
        Matrix m = new Matrix();
        m.setScale(bw * scale / vw, bh * scale / vh, vw / 2f, vh / 2f);
        tex.setTransform(m);
    }

    @Override
    public void onPreviewFrame(byte[] data, Camera c) {
        try {
            if (!decoding || data == null) return;
            int side = (int) (Math.min(pw, ph) * 0.85f);
            int left = (pw - side) / 2, top = (ph - side) / 2;
            PlanarYUVLuminanceSource src = new PlanarYUVLuminanceSource(data, pw, ph, left, top, side, side, false);
            Result r;
            try {
                r = reader.decode(new BinaryBitmap(new HybridBinarizer(src)), hints);
            } catch (Exception notFound) {
                return;
            } finally {
                reader.reset();
            }
            final String text = r.getText();
            long now = System.currentTimeMillis();
            if (text == null || text.isEmpty() || (text.equals(lastText) && now - lastAt < 2500)) return;
            lastText = text;
            lastAt = now;
            decoding = false;
            vibrate();
            ui.post(new Runnable() {
                public void run() {
                    hint.setText("Terbaca: " + text + " — memproses…");
                    listener.onCode(text);
                }
            });
        } finally {
            if (camera != null) camera.addCallbackBuffer(data);
        }
    }

    private void vibrate() {
        try {
            Vibrator v = (Vibrator) getContext().getSystemService(Context.VIBRATOR_SERVICE);
            if (v == null) return;
            if (Build.VERSION.SDK_INT >= 26) v.vibrate(VibrationEffect.createOneShot(60, VibrationEffect.DEFAULT_AMPLITUDE));
            else v.vibrate(60);
        } catch (Exception ignored) { }
    }

    // ================= TextureView =================
    @Override public void onSurfaceTextureAvailable(SurfaceTexture s, int w, int h) { if (want) openCamera(); }
    @Override public void onSurfaceTextureSizeChanged(SurfaceTexture s, int w, int h) { applyTransform(); }
    @Override public boolean onSurfaceTextureDestroyed(SurfaceTexture s) { closeCamera(); return true; }
    @Override public void onSurfaceTextureUpdated(SurfaceTexture s) { }

    /** Kotak bidik: area luar digelapkan + sudut hijau. */
    private class Finder extends View {
        private final Paint dim = new Paint(), corner = new Paint();

        Finder(Context c) {
            super(c);
            dim.setColor(0x88000000);
            corner.setColor(0xFF22C55E);
            corner.setStrokeWidth(dp(4));
            corner.setStyle(Paint.Style.STROKE);
            corner.setStrokeCap(Paint.Cap.ROUND);
        }

        @Override
        protected void onDraw(Canvas c) {
            int w = getWidth(), h = getHeight();
            int s = (int) (Math.min(w, h) * 0.72f);
            int l = (w - s) / 2, t = (h - s) / 2 - dp(14), r = l + s, b = t + s;
            c.drawRect(0, 0, w, t, dim);
            c.drawRect(0, b, w, h, dim);
            c.drawRect(0, t, l, b, dim);
            c.drawRect(r, t, w, b, dim);
            int k = dp(26);
            c.drawLine(l, t, l + k, t, corner); c.drawLine(l, t, l, t + k, corner);
            c.drawLine(r, t, r - k, t, corner); c.drawLine(r, t, r, t + k, corner);
            c.drawLine(l, b, l + k, b, corner); c.drawLine(l, b, l, b - k, corner);
            c.drawLine(r, b, r - k, b, corner); c.drawLine(r, b, r, b - k, corner);
        }
    }
}
