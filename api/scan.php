<?php
/**
 * Instruction Job API
 * ---------------------------------------------------------------
 * GET  ?action=master                          -> jenis part + ringkasan rit/cycle + upload aktif
 * GET  ?action=state                           -> cycle aktif gabungan (GDG -> BDT), log, riwayat
 * GET  ?action=starts                          -> daftar SEQ awal cycle yang valid (kelipatan 8)
 * GET  ?action=preview&seq=501                 -> preview isi cycle untuk form adjust
 * POST action=scan    {code, source}           -> validasi scan (QR "GDG|1" lalu "BDT|1")
 * POST action=adjust  {rit, cycle, seq_start, reason} -> semua part sekaligus
 * POST action=undo    {batch}                  -> batalkan adjust terakhir (selama belum ada scan OK)
 * POST action=upload  (multipart: file, shift_date, shift) -> import Fix Order
 * GET  ?action=uploads                         -> riwayat upload
 * GET  ?action=orders[&id=]                    -> isi data upload (default: aktif)
 * POST action=activate {id}                    -> jadikan upload lama aktif kembali
 *
 * Semua validasi dilakukan di SERVER, sehingga proteksi tetap berlaku
 * walaupun frontend dimanipulasi.
 */
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function respond(array $data, int $code = 200): void
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function input(): array
{
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $raw = file_get_contents('php://input');
        $json = json_decode($raw ?: '', true);
        return is_array($json) ? $json : $_POST;
    }
    return $_GET;
}

function require_post(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        respond(['ok' => false, 'message' => 'Method tidak diizinkan.'], 405);
    }
}

function int_param(array $in, string $key): int
{
    $v = trim((string)($in[$key] ?? ''));
    if ($v === '' || !preg_match('/^\d+$/', $v)) {
        throw new IjUserError('Nilai "' . $key . '" wajib angka.');
    }
    return (int)$v;
}

$in = input();
$action = (string)($_GET['action'] ?? ($in['action'] ?? ''));

try {
    switch ($action) {
        case 'master':
            respond([
                'ok'          => true,
                'part_types'  => array_values(ij_part_types()),
                'summary'     => ij_summary(),
                'upload'      => ij_active_upload(),
                'server_time' => date('c'),
            ]);

        case 'state':
            respond(ij_state());

        case 'starts':
            respond(['ok' => true, 'starts' => ij_cycle_starts()]);

        case 'preview':
            respond(['ok' => true] + ij_preview_cycle(int_param($in, 'seq')) + ['columns' => ij_line_columns()]);

        case 'undo':
            require_post();
            ij_undo_adjust((string)($in['batch'] ?? ''));
            respond(ij_state());

        case 'scan':
            require_post();
            $scan = ij_scan((string)($in['code'] ?? ''), (string)($in['source'] ?? 'manual'));
            $payload = ij_state();
            $payload['scan'] = $scan;
            respond($payload);

        case 'adjust':
            require_post();
            ij_adjust(int_param($in, 'rit'), int_param($in, 'cycle'), int_param($in, 'seq_start'), trim((string)($in['reason'] ?? '')));
            $payload = ij_state();
            $payload['summary'] = ij_summary();
            respond($payload);

        case 'upload':
            require_post();
            $f = $_FILES['file'] ?? null;
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                throw new IjUserError('Pilih file Fix Order (.xls) terlebih dahulu.');
            }
            if ($f['error'] !== UPLOAD_ERR_OK) {
                throw new IjUserError('Upload gagal (kode ' . $f['error'] . '). Ukuran file mungkin terlalu besar.');
            }
            if ($f['size'] > MAX_UPLOAD_BYTES) {
                throw new IjUserError('Ukuran file maksimal ' . (MAX_UPLOAD_BYTES / 1048576) . ' MB.');
            }
            $ext = strtolower(pathinfo((string)$f['name'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['xls', 'xlsx'], true)) {
                throw new IjUserError('File harus .xls atau .xlsx.');
            }
            $shiftDate = (string)($_POST['shift_date'] ?? date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $shiftDate)) {
                throw new IjUserError('Tanggal shift tidak valid.');
            }
            $shift = (int)($_POST['shift'] ?? 1);
            if ($shift < 1 || $shift > 3) {
                throw new IjUserError('Shift harus 1 – 3.');
            }
            try {
                $res = ij_import_upload($f['tmp_name'], (string)$f['name'], $shiftDate, $shift);
            } catch (RuntimeException $e) {
                if ($e instanceof IjUserError || !($e instanceof PDOException)) {
                    throw new IjUserError($e->getMessage());
                }
                throw $e;
            }
            respond(['ok' => true] + $res + ['summary' => ij_summary()]);

        case 'uploads':
            respond(['ok' => true, 'uploads' => ij_uploads(30)]);

        case 'orders':
            $id = isset($in['id']) && $in['id'] !== '' ? (int)$in['id'] : (ij_active_upload()['id'] ?? 0);
            $u = $id ? ij_q('SELECT * FROM ij_upload WHERE id = ?', [$id])->fetch() : null;
            if (!$u) {
                respond(['ok' => true, 'upload' => null, 'orders' => []]);
            }
            respond(['ok' => true, 'upload' => ij_upload_view($u), 'orders' => ij_upload_orders($id)]);

        case 'activate':
            require_post();
            ij_activate_upload(int_param($in, 'id'));
            ij_resolve_all_pending();
            respond(['ok' => true, 'upload' => ij_active_upload(), 'summary' => ij_summary()]);

        default:
            respond(['ok' => false, 'message' => 'Action tidak dikenal.'], 400);
    }
} catch (IjUserError $e) {
    respond(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (PDOException $e) {
    $raw = $e->getMessage();
    if (str_contains($raw, 'Unknown database')) {
        $msg = 'Database belum dibuat. Jalankan semua file migration di folder Database/ (urut tanggal).';
    } elseif (str_contains($raw, 'Unknown column') || str_contains($raw, "doesn't exist")) {
        $msg = 'Struktur database belum terbaru. Jalankan file migration terbaru di folder Database/ (urut tanggal). Detail: ' . $raw;
    } else {
        $msg = 'Database error: ' . $raw;
    }
    respond(['ok' => false, 'message' => $msg], 500);
} catch (Throwable $e) {
    respond(['ok' => false, 'message' => 'Server error: ' . $e->getMessage()], 500);
}
