<?php
/**
 * Logika domain Instruction Job: RIT -> CYCLE -> SEQ.
 *
 *  - 1 RIT  = cycles_per_rit cycle (default 2)
 *  - 1 CYCLE = seq_per_cycle SEQ (default 8), diambil berurutan dari data
 *    upload aktif mulai SEQ awal.
 *  - Cycle selesai -> otomatis buka cycle berikutnya (cycle+1 / rit+1).
 *  - Adjust -> set RIT, CYCLE, SEQ awal kapan saja; setelahnya tetap maju otomatis.
 *
 * Semua validasi dilakukan di server di dalam transaksi + row lock per part,
 * sehingga proteksi tetap berlaku walau ada beberapa scanner bersamaan.
 */
declare(strict_types=1);

/** Error yang pesannya boleh ditampilkan ke operator (HTTP 422). */
final class IjUserError extends RuntimeException
{
}

// =====================================================================
// MASTER
// =====================================================================
function ij_part_types(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (ij_q('SELECT * FROM ij_part_type WHERE is_active = 1 ORDER BY sort_order, code')->fetchAll() as $r) {
            $r['sheet_no'] = (int)$r['sheet_no'];
            $r['seq_per_cycle'] = (int)$r['seq_per_cycle'];
            $r['cycles_per_rit'] = (int)$r['cycles_per_rit'];
            $r['max_rit'] = (int)$r['max_rit'];
            $r['columns'] = ij_part_columns($r['code']);
            $cache[$r['code']] = $r;
        }
    }
    return $cache;
}

function ij_part_type(string $code): array
{
    $pt = ij_part_types()[strtoupper($code)] ?? null;
    if (!$pt) {
        throw new IjUserError('Jenis part "' . $code . '" tidak dikenal.');
    }
    return $pt;
}

/** Kolom instruksi per part – sama seperti kanban kertas. */
function ij_part_columns(string $code): array
{
    $cols = [
        'GDG' => [
            ['key' => 'prod_suffix', 'label' => 'SFX'],
            ['key' => 'color',       'label' => 'COLOR'],
            ['key' => 'mdl',         'label' => 'MODEL'],
            ['key' => 'grille',      'label' => 'GRILLE', 'spec' => true],
            ['key' => 'dglove',      'label' => 'DGLOVE', 'spec' => true],
        ],
        'BDT' => [
            ['key' => 'prod_suffix', 'label' => 'SFX'],
            ['key' => 'mdl',         'label' => 'MODEL'],
            ['key' => 'bck_door',    'label' => 'BCK DOOR', 'spec' => true],
        ],
    ];
    return $cols[$code] ?? [
        ['key' => 'prod_suffix', 'label' => 'SFX'],
        ['key' => 'mdl',         'label' => 'MODEL'],
    ];
}

function ij_spec_rules(): array
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (ij_q('SELECT part_type, spec_key, match_field, match_value, spec_value FROM ij_spec_rule')->fetchAll() as $r) {
            $cache[$r['part_type']][$r['spec_key']][$r['match_field']][strtoupper($r['match_value'])] = $r['spec_value'];
        }
    }
    return $cache;
}

function ij_rule_value(string $part, string $key, array $order): ?string
{
    $rules = ij_spec_rules()[$part][$key] ?? [];
    $fields = ['PROD_SUFFIX' => 'prod_suffix', 'TRIM_CODE' => 'trim_code', 'SFX' => 'sfx', 'MDL' => 'mdl'];
    foreach ($fields as $f => $col) {
        $v = strtoupper((string)($order[$col] ?? ''));
        if ($v !== '' && isset($rules[$f][$v])) {
            return $rules[$f][$v];
        }
    }
    return null;
}

/** Ringkas 1 baris order + spesifikasi part (grille, dglove, bck_door). */
function ij_order_view(array $o, string $part): array
{
    $v = [
        'order_id'    => (int)$o['id'],
        'row_no'      => (int)$o['row_no'],
        'seq'         => (int)$o['seq'],
        'time'        => $o['order_time'] ? substr($o['order_time'], 0, 5) : null,
        'sfx'         => $o['sfx'],
        'prod_suffix' => $o['prod_suffix'],
        'mdl'         => $o['mdl'],
        'color'       => $o['color'],
        'trim_code'   => $o['trim_code'],
        'id_line'     => $o['id_line'],
        'missing'     => [],
    ];
    if ($part === 'GDG') {
        $v['grille'] = $o['grille_sgt'] ?? '-';
        $v['dglove'] = ij_rule_value('GDG', 'DGLOVE', $o);
        if ($v['dglove'] === null) {
            $v['missing'][] = 'DGLOVE';
        }
    } elseif ($part === 'BDT') {
        $v['bck_door'] = ij_rule_value('BDT', 'BCK_DOOR', $o);
        if ($v['bck_door'] === null) {
            $v['missing'][] = 'BCK DOOR';
        }
    }
    return $v;
}

// =====================================================================
// UPLOAD
// =====================================================================
function ij_active_upload(): ?array
{
    $u = ij_q('SELECT * FROM ij_upload WHERE is_active = 1 ORDER BY id DESC LIMIT 1')->fetch();
    return $u ? ij_upload_view($u) : null;
}

function ij_upload_view(array $u): array
{
    return [
        'id'            => (int)$u['id'],
        'shift_date'    => $u['shift_date'],
        'shift'         => (int)$u['shift'],
        'file_name'     => $u['file_name'],
        'title'         => $u['title'],
        'print_date'    => $u['print_date'],
        'supplier_name' => $u['supplier_name'],
        'plant_name'    => $u['plant_name'],
        'vehicle_qty'   => $u['vehicle_qty'] !== null ? (int)$u['vehicle_qty'] : null,
        'row_count'     => (int)$u['row_count'],
        'seq_first'     => $u['seq_first'] !== null ? (int)$u['seq_first'] : null,
        'seq_last'      => $u['seq_last'] !== null ? (int)$u['seq_last'] : null,
        'time_first'    => $u['time_first'] ? substr($u['time_first'], 0, 5) : null,
        'time_last'     => $u['time_last'] ? substr($u['time_last'], 0, 5) : null,
        'is_active'     => (bool)$u['is_active'],
        'uploaded_at'   => $u['uploaded_at'],
    ];
}

function ij_uploads(int $limit = 20): array
{
    $rows = ij_q('SELECT * FROM ij_upload ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll();
    return array_map('ij_upload_view', $rows);
}

function ij_upload_orders(int $uploadId): array
{
    $rows = ij_q('SELECT * FROM ij_order WHERE upload_id = ? ORDER BY row_no', [$uploadId])->fetchAll();
    $out = [];
    foreach ($rows as $o) {
        $g = ij_order_view($o, 'GDG');
        $b = ij_order_view($o, 'BDT');
        $out[] = $g + [
            'bck_door'   => $b['bck_door'],
            'cfc'        => $o['cfc'],
            'oe_part_no' => $o['oe_part_no_sgt'],
            'missing'    => array_merge($g['missing'], $b['missing']),
        ];
    }
    return $out;
}

/**
 * Import file Fix Order -> ij_upload + ij_order, lalu jadikan upload aktif.
 * File yang sama persis (hash sama) tidak diimport ulang, cukup diaktifkan.
 */
function ij_import_upload(string $tmpPath, string $origName, string $shiftDate, int $shift): array
{
    $hash = sha1_file($tmpPath);
    $dup = ij_q('SELECT * FROM ij_upload WHERE file_hash = ? ORDER BY id DESC LIMIT 1', [$hash])->fetch();
    if ($dup) {
        ij_activate_upload((int)$dup['id']);
        ij_resolve_all_pending();
        return ['upload' => ij_upload_view(ij_q('SELECT * FROM ij_upload WHERE id = ?', [$dup['id']])->fetch()), 'duplicate' => true, 'warnings' => [],
                'purge' => ij_purge_old_uploads()];
    }

    $parsed = ij_parse_fix_order(IjSheetReader::read($tmpPath));
    $rows = $parsed['rows'];
    $meta = $parsed['meta'];
    $times = array_values(array_filter(array_column($rows, 'order_time')));

    $uploadId = ij_tx(function (PDO $db) use ($rows, $meta, $times, $hash, $origName, $shiftDate, $shift) {
        $db->prepare('INSERT INTO ij_upload
            (shift_date, shift, file_name, file_hash, title, print_date, supplier_name, plant_name, part_group,
             vehicle_qty, row_count, seq_first, seq_last, time_first, time_last, is_active, uploaded_ip)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,0,?)')
            ->execute([
                $shiftDate, $shift, mb_substr($origName, 0, 255), $hash, $meta['title'], $meta['print_date'],
                $meta['supplier_name'], $meta['plant_name'], $meta['part_group'], $meta['vehicle_qty'],
                count($rows), $rows[0]['seq'], $rows[count($rows) - 1]['seq'],
                $times[0] ?? null, $times[count($times) - 1] ?? null, ij_client_ip(),
            ]);
        $id = (int)$db->lastInsertId();

        $cols = array_keys($rows[0]);
        $place = '(' . implode(',', array_fill(0, count($cols) + 1, '?')) . ')';
        foreach (array_chunk($rows, 100) as $chunk) {
            $sql = 'INSERT INTO ij_order (upload_id,' . implode(',', $cols) . ') VALUES '
                 . implode(',', array_fill(0, count($chunk), $place));
            $params = [];
            foreach ($chunk as $r) {
                $params[] = $id;
                foreach ($cols as $c) {
                    $params[] = $r[$c];
                }
            }
            $db->prepare($sql)->execute($params);
        }
        return $id;
    });

    // simpan salinan file asli (untuk audit)
    if (!is_dir(UPLOAD_DIR)) {
        @mkdir(UPLOAD_DIR, 0775, true);
    }
    $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION)) === 'xlsx' ? 'xlsx' : 'xls';
    $stored = sprintf('%05d_%s_%s.%s', $uploadId, date('Ymd_His'), substr($hash, 0, 8), $ext);
    if (@copy($tmpPath, UPLOAD_DIR . '/' . $stored)) {
        ij_q('UPDATE ij_upload SET stored_name = ? WHERE id = ?', [$stored, $uploadId]);
    }

    ij_activate_upload($uploadId);
    ij_resolve_all_pending();
    return [
        'upload'    => ij_upload_view(ij_q('SELECT * FROM ij_upload WHERE id = ?', [$uploadId])->fetch()),
        'duplicate' => false,
        'warnings'  => $parsed['warnings'],
        'purge'     => ij_purge_old_uploads(),
    ];
}

/**
 * Retensi data 1 bulan (berjalan per tanggal):
 * setiap upload, data dengan shift_date <= tanggal yang sama bulan lalu dihapus.
 * Contoh: upload 01-01 -> data 01-12 ke bawah dihapus; data 02-12 s/d 31-12 tetap.
 *
 * Acuan = tanggal hari ini di server (bukan tanggal yang diketik di form), supaya
 * salah ketik tanggal shift tidak menghapus data yang masih baru.
 * Upload aktif & upload yang masih dipakai cycle OPEN tidak ikut dihapus.
 * Yang dihapus: ij_upload, ij_order, ij_cycle(+item), ij_scan_log, ij_adjust_log, file di storage/uploads.
 */
function ij_purge_old_uploads(): array
{
    $cutoff = (new DateTimeImmutable('today'))->modify('-1 month')->format('Y-m-d');

    $res = ij_tx(function (PDO $db) use ($cutoff) {
        $st = $db->prepare("SELECT id, stored_name FROM ij_upload u
            WHERE u.shift_date <= ? AND u.is_active = 0
              AND NOT EXISTS (SELECT 1 FROM ij_cycle c WHERE c.upload_id = u.id AND c.status = 'OPEN')
              AND NOT EXISTS (SELECT 1 FROM ij_line_state s JOIN ij_cycle c2 ON c2.id = s.current_cycle_id WHERE c2.upload_id = u.id)");
        $st->execute([$cutoff]);
        $old = $st->fetchAll();
        $logs = $db->prepare('DELETE FROM ij_scan_log WHERE cycle_id IS NULL AND scanned_at < ? + INTERVAL 1 DAY');
        $logs->execute([$cutoff]);
        $logCount = $logs->rowCount();
        $adj = $db->prepare('DELETE FROM ij_adjust_log WHERE created_at < ? + INTERVAL 1 DAY');
        $adj->execute([$cutoff]);
        if (!$old) {
            return ['uploads' => 0, 'orders' => 0, 'cycles' => 0, 'scan_logs' => $logCount, 'files' => []];
        }

        $ids = array_map(fn($r) => (int)$r['id'], $old);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $db->prepare("SELECT COUNT(*) FROM ij_order WHERE upload_id IN ($in)");
        $s->execute($ids);
        $orders = (int)$s->fetchColumn();

        $s = $db->prepare("DELETE l FROM ij_scan_log l JOIN ij_cycle c ON c.id = l.cycle_id WHERE c.upload_id IN ($in)");
        $s->execute($ids);
        $logCount += $s->rowCount();
        $s = $db->prepare("DELETE FROM ij_cycle WHERE upload_id IN ($in)");      // ij_cycle_item ikut (CASCADE)
        $s->execute($ids);
        $cycles = $s->rowCount();
        $db->prepare("DELETE FROM ij_upload WHERE id IN ($in)")->execute($ids);  // ij_order ikut (CASCADE)

        return ['uploads' => count($ids), 'orders' => $orders, 'cycles' => $cycles, 'scan_logs' => $logCount,
                'files' => array_values(array_filter(array_column($old, 'stored_name')))];
    });

    // hapus file fisik setelah transaksi DB sukses
    foreach ($res['files'] as $f) {
        $path = UPLOAD_DIR . '/' . basename($f);
        if (is_file($path)) {
            @unlink($path);
        }
    }
    $res['cutoff'] = $cutoff;
    $res['files'] = count($res['files']);
    return $res;
}

function ij_activate_upload(int $id): void
{
    ij_tx(function (PDO $db) use ($id) {
        $ok = $db->prepare('SELECT id FROM ij_upload WHERE id = ?');
        $ok->execute([$id]);
        if (!$ok->fetch()) {
            throw new IjUserError('Upload tidak ditemukan.');
        }
        $db->exec('UPDATE ij_upload SET is_active = 0 WHERE is_active = 1');
        $db->prepare('UPDATE ij_upload SET is_active = 1 WHERE id = ?')->execute([$id]);
    });
}

// =====================================================================
// CYCLE
// =====================================================================

/** RIT/CYCLE berikutnya. Setelah max_rit (jika diset) kembali ke RIT 1. */
function ij_advance(array $pt, int $rit, int $cycle): array
{
    $cycle++;
    if ($cycle > $pt['cycles_per_rit']) {
        $cycle = 1;
        $rit++;
        if ($pt['max_rit'] > 0 && $rit > $pt['max_rit']) {
            $rit = 1;
        }
    }
    return [$rit, $cycle];
}

/** N baris order berurutan mulai SEQ tertentu di upload tertentu. */
function ij_rows_from_seq(PDO $db, int $uploadId, int $seqStart, int $n): array
{
    $st = $db->prepare('SELECT row_no FROM ij_order WHERE upload_id = ? AND seq = ? ORDER BY row_no LIMIT 1');
    $st->execute([$uploadId, $seqStart]);
    $rowNo = $st->fetchColumn();
    if ($rowNo === false) {
        return [];
    }
    $st = $db->prepare('SELECT * FROM ij_order WHERE upload_id = ? AND row_no >= ? ORDER BY row_no LIMIT ' . $n);
    $st->execute([$uploadId, (int)$rowNo]);
    return $st->fetchAll();
}

/** Validasi & ambil isi cycle dari upload aktif. */
function ij_cycle_rows(PDO $db, array $pt, ?array $upload, int $seqStart): array
{
    if (!$upload) {
        throw new IjUserError('Belum ada data Fix Order yang diupload untuk shift ini.');
    }
    $n = $pt['seq_per_cycle'];
    $rows = ij_rows_from_seq($db, $upload['id'], $seqStart, $n);
    if (!$rows) {
        throw new IjUserError('SEQ ' . $seqStart . ' tidak ada di data upload aktif (SEQ ' . $upload['seq_first'] . '–' . $upload['seq_last'] . ').');
    }
    if (count($rows) < $n) {
        throw new IjUserError('Data upload aktif hanya tersisa ' . count($rows) . ' SEQ mulai SEQ ' . $seqStart
            . ' (butuh ' . $n . '). Upload data Fix Order berikutnya.');
    }
    return $rows;
}

function ij_create_cycle(PDO $db, array $pt, ?array $upload, int $rit, int $cycle, int $seqStart, string $source): int
{
    $rows = ij_cycle_rows($db, $pt, $upload, $seqStart);
    $db->prepare('INSERT INTO ij_cycle (part_type, upload_id, rit_no, cycle_no, seq_start, seq_end, item_count, status, source)
                  VALUES (?,?,?,?,?,?,?,\'OPEN\',?)')
        ->execute([$pt['code'], $upload['id'], $rit, $cycle, $rows[0]['seq'], $rows[count($rows) - 1]['seq'], count($rows), $source]);
    $cycleId = (int)$db->lastInsertId();
    $ins = $db->prepare('INSERT INTO ij_cycle_item (cycle_id, position, order_id, seq) VALUES (?,?,?,?)');
    foreach ($rows as $i => $r) {
        $ins->execute([$cycleId, $i + 1, $r['id'], $r['seq']]);
    }
    return $cycleId;
}

/** SEQ awal cycle berikutnya = SEQ setelah SEQ terakhir cycle ini (pakai urutan data upload aktif). */
function ij_next_seq_after(PDO $db, int $seqEnd, ?array $upload): int
{
    if ($upload) {
        $st = $db->prepare('SELECT o2.seq FROM ij_order o1
                            JOIN ij_order o2 ON o2.upload_id = o1.upload_id AND o2.row_no = o1.row_no + 1
                            WHERE o1.upload_id = ? AND o1.seq = ? ORDER BY o1.row_no LIMIT 1');
        $st->execute([$upload['id'], $seqEnd]);
        $next = $st->fetchColumn();
        if ($next !== false) {
            return (int)$next;
        }
    }
    return $seqEnd + 1;
}

function ij_lock_state(PDO $db, string $part): array
{
    $db->prepare('INSERT IGNORE INTO ij_line_state (part_type) VALUES (?)')->execute([$part]);
    $st = $db->prepare('SELECT * FROM ij_line_state WHERE part_type = ? FOR UPDATE');
    $st->execute([$part]);
    return $st->fetch();
}

function ij_set_state(PDO $db, string $part, ?int $cycleId, ?array $pending = null): void
{
    $db->prepare('UPDATE ij_line_state SET current_cycle_id = ?, pending_rit = ?, pending_cycle = ?, pending_seq_start = ? WHERE part_type = ?')
        ->execute([$cycleId, $pending[0] ?? null, $pending[1] ?? null, $pending[2] ?? null, $part]);
}

/**
 * Bila belum ada cycle OPEN tapi ada cycle "pending" (data kurang),
 * coba buat sekarang (mis. setelah upload data baru). Harus di dalam transaksi.
 */
function ij_try_pending(PDO $db, array $pt, array &$state): void
{
    if ($state['current_cycle_id'] || $state['pending_rit'] === null) {
        return;
    }
    try {
        $id = ij_create_cycle($db, $pt, ij_active_upload(), (int)$state['pending_rit'], (int)$state['pending_cycle'], (int)$state['pending_seq_start'], 'AUTO');
        ij_set_state($db, $pt['code'], $id);
        $state['current_cycle_id'] = $id;
        $state['pending_rit'] = $state['pending_cycle'] = $state['pending_seq_start'] = null;
    } catch (IjUserError $e) {
        // tetap pending
    }
}

function ij_resolve_all_pending(): void
{
    foreach (ij_part_types() as $pt) {
        ij_tx(function (PDO $db) use ($pt) {
            $state = ij_lock_state($db, $pt['code']);
            ij_try_pending($db, $pt, $state);
        });
    }
}

/** Tutup cycle selesai lalu buka cycle berikutnya (atau pending bila data belum ada). */
function ij_open_next(PDO $db, array $pt, array $cycle): array
{
    [$rit, $cyc] = ij_advance($pt, (int)$cycle['rit_no'], (int)$cycle['cycle_no']);
    $upload = ij_active_upload();
    $seq = ij_next_seq_after($db, (int)$cycle['seq_end'], $upload);
    try {
        $id = ij_create_cycle($db, $pt, $upload, $rit, $cyc, $seq, 'AUTO');
        ij_set_state($db, $pt['code'], $id);
        return ['rit' => $rit, 'cycle' => $cyc, 'seq_start' => $seq, 'pending' => false];
    } catch (IjUserError $e) {
        ij_set_state($db, $pt['code'], null, [$rit, $cyc, $seq]);
        return ['rit' => $rit, 'cycle' => $cyc, 'seq_start' => $seq, 'pending' => true, 'reason' => $e->getMessage()];
    }
}

// =====================================================================
// ADJUST
// =====================================================================

/**
 * Set RIT / CYCLE / SEQ awal untuk 1 part atau beberapa part sekaligus.
 * Cycle OPEN lama ditutup sebagai ADJUSTED. Setelah ini progres maju otomatis.
 */
function ij_adjust(array $parts, int $rit, int $cycle, int $seqStart, string $reason = ''): void
{
    if ($rit < 1 || $rit > 999) {
        throw new IjUserError('RIT harus 1 – 999.');
    }
    if ($seqStart < 0 || $seqStart > 65535) {
        throw new IjUserError('SEQ awal tidak valid.');
    }
    ij_tx(function (PDO $db) use ($parts, $rit, $cycle, $seqStart, $reason) {
        $upload = ij_active_upload();
        foreach ($parts as $code) {
            $pt = ij_part_type($code);
            if ($cycle < 1 || $cycle > $pt['cycles_per_rit']) {
                throw new IjUserError('Cycle harus 1 – ' . $pt['cycles_per_rit'] . ' (1 RIT = ' . $pt['cycles_per_rit'] . ' cycle).');
            }
            if ($pt['max_rit'] > 0 && $rit > $pt['max_rit']) {
                throw new IjUserError('RIT maksimal ' . $pt['max_rit'] . ' untuk ' . $pt['name'] . '.');
            }
            $state = ij_lock_state($db, $pt['code']);
            $old = null;
            if ($state['current_cycle_id']) {
                $st = $db->prepare('SELECT * FROM ij_cycle WHERE id = ?');
                $st->execute([$state['current_cycle_id']]);
                $old = $st->fetch() ?: null;
            }
            $newId = ij_create_cycle($db, $pt, $upload, $rit, $cycle, $seqStart, 'ADJUST');
            if ($old && $old['status'] === 'OPEN') {
                $db->prepare("UPDATE ij_cycle SET status = 'ADJUSTED', closed_at = NOW() WHERE id = ?")->execute([$old['id']]);
            }
            ij_set_state($db, $pt['code'], $newId);
            $db->prepare('INSERT INTO ij_adjust_log (part_type, old_cycle_id, old_rit, old_cycle, old_seq_start, old_done,
                            new_cycle_id, new_rit, new_cycle, new_seq_start, reason, client_ip)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $pt['code'], $old['id'] ?? null, $old['rit_no'] ?? null, $old['cycle_no'] ?? null, $old['seq_start'] ?? null,
                    $old['ok_count'] ?? null, $newId, $rit, $cycle, $seqStart,
                    $reason !== '' ? mb_substr($reason, 0, 255) : null, ij_client_ip(),
                ]);
        }
    });
}

/** Preview isi cycle (untuk form adjust) tanpa menyimpan apapun. */
function ij_preview_cycle(string $part, int $seqStart): array
{
    $pt = ij_part_type($part);
    $rows = ij_cycle_rows(ij_db(), $pt, ij_active_upload(), $seqStart);
    return array_map(fn($r) => ij_order_view($r, $pt['code']), $rows);
}

// =====================================================================
// SCAN
// =====================================================================

/**
 * Format isi QR yang diterima:
 *   "501"        -> SEQ 501
 *   "BDT|501"    -> part Back Door Trim + SEQ 501 (part ikut divalidasi)
 *   "GDG|501"    -> part Grille & Door Glove + SEQ 501
 */
function ij_parse_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if (preg_match('/^0*(\d{1,5})$/', $code, $m)) {
        return ['part' => null, 'seq' => (int)$m[1]];
    }
    if (preg_match('/^([A-Z]{2,5})\s*\|\s*0*(\d{1,5})$/', $code, $m)) {
        return ['part' => $m[1], 'seq' => (int)$m[2]];
    }
    return null;
}

function ij_scan(string $part, string $code, string $source): array
{
    $pt = ij_part_type($part);
    $code = mb_substr(trim($code), 0, 64);
    $source = in_array($source, ['scanner', 'manual', 'camera'], true) ? $source : 'manual';

    return ij_tx(function (PDO $db) use ($pt, $code, $source) {
        $state = ij_lock_state($db, $pt['code']);
        ij_try_pending($db, $pt, $state);

        $cycle = null;
        $items = [];
        if ($state['current_cycle_id']) {
            $st = $db->prepare('SELECT * FROM ij_cycle WHERE id = ?');
            $st->execute([$state['current_cycle_id']]);
            $cycle = $st->fetch() ?: null;
            $st = $db->prepare('SELECT * FROM ij_cycle_item WHERE cycle_id = ? ORDER BY position');
            $st->execute([$state['current_cycle_id']]);
            $items = $st->fetchAll();
        }
        $expected = null;
        foreach ($items as $it) {
            if ($it['status'] === 'WAIT') {
                $expected = $it;
                break;
            }
        }

        $parsed = ij_parse_code($code);
        $scanned = $parsed['seq'] ?? null;
        $expSeq = $expected ? (int)$expected['seq'] : null;
        $cyLabel = $cycle ? 'RIT-' . $cycle['rit_no'] . ' Cycle ' . $cycle['cycle_no'] : '';

        // ---------------- PROTEKSI ----------------
        if ($code === '') {
            [$type, $msg] = ['EMPTY', 'Hasil scan kosong.'];
        } elseif ($parsed === null) {
            [$type, $msg] = ['INVALID', 'Format label tidak dikenali: "' . $code . '".'];
        } elseif ($parsed['part'] !== null && $parsed['part'] !== $pt['code']) {
            $other = ij_part_types()[$parsed['part']]['name'] ?? $parsed['part'];
            [$type, $msg] = ['PART_MISMATCH', 'Label milik ' . $other . ', bukan ' . $pt['name'] . '.'];
        } elseif (!$cycle || !$expected) {
            [$type, $msg] = ['NO_CYCLE', 'Belum ada cycle aktif untuk ' . $pt['name'] . '. Lakukan adjust / upload data dulu.'];
        } elseif ($scanned === $expSeq) {
            [$type, $msg] = ['OK', 'SEQ ' . $scanned . ' sesuai (' . $cyLabel . ', urutan ' . $expected['position'] . '/' . count($items) . ').'];
        } else {
            $inCycle = null;
            foreach ($items as $it) {
                if ((int)$it['seq'] === $scanned) {
                    $inCycle = $it;
                    break;
                }
            }
            if ($inCycle && $inCycle['status'] === 'DONE') {
                [$type, $msg] = ['ALREADY_SUPPLIED', 'SEQ ' . $scanned . ' SUDAH DISUPPLY. Harusnya SEQ ' . $expSeq . '.'];
            } elseif ($inCycle) {
                $skip = (int)$inCycle['position'] - (int)$expected['position'];
                [$type, $msg] = ['SKIP_SEQ', 'MELOMPATI ' . $skip . ' SEQ! Harusnya SEQ ' . $expSeq . ', yang discan SEQ ' . $scanned . '.'];
            } else {
                $st = $db->prepare('SELECT 1 FROM ij_order WHERE upload_id = ? AND seq = ? LIMIT 1');
                $st->execute([$cycle['upload_id'], $scanned]);
                if ($st->fetch()) {
                    [$type, $msg] = ['OUT_OF_CYCLE', 'SEQ ' . $scanned . ' bukan isi ' . $cyLabel
                        . ' (SEQ ' . $cycle['seq_start'] . '–' . $cycle['seq_end'] . '). Harusnya SEQ ' . $expSeq . '.'];
                } else {
                    [$type, $msg] = ['NOT_IN_ORDER', 'SEQ ' . $scanned . ' tidak ada di data Fix Order. Harusnya SEQ ' . $expSeq . '.'];
                }
            }
        }

        $isOk = $type === 'OK';
        $event = null;
        if ($isOk) {
            $db->prepare("UPDATE ij_cycle_item SET status = 'DONE', supplied_at = NOW() WHERE id = ?")->execute([$expected['id']]);
            $db->prepare('UPDATE ij_cycle SET ok_count = ok_count + 1, started_at = COALESCE(started_at, NOW()) WHERE id = ?')->execute([$cycle['id']]);
            if ((int)$expected['position'] === count($items)) {
                $db->prepare("UPDATE ij_cycle SET status = 'DONE', finished_at = NOW(), closed_at = NOW() WHERE id = ?")->execute([$cycle['id']]);
                $event = ['cycle_done' => true, 'done' => ['rit' => (int)$cycle['rit_no'], 'cycle' => (int)$cycle['cycle_no']],
                          'next' => ij_open_next($db, $pt, $cycle)];
            }
        } elseif ($cycle) {
            $db->prepare('UPDATE ij_cycle SET ng_count = ng_count + 1 WHERE id = ?')->execute([$cycle['id']]);
        }

        $db->prepare('INSERT INTO ij_scan_log (part_type, cycle_id, rit_no, cycle_no, expected_position, expected_seq,
                        scanned_code, scanned_seq, source, result, ng_type, message, client_ip)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $pt['code'], $cycle['id'] ?? null, $cycle['rit_no'] ?? null, $cycle['cycle_no'] ?? null,
                $expected['position'] ?? null, $expSeq, $code, ($scanned !== null && $scanned <= 65535) ? $scanned : null,
                $source, $isOk ? 'OK' : 'NG', $isOk ? null : $type, mb_substr($msg, 0, 255), ij_client_ip(),
            ]);

        return [
            'result'   => $isOk ? 'OK' : 'NG',
            'type'     => $type,
            'message'  => $msg,
            'code'     => $code,
            'scanned'  => $scanned,
            'expected' => $expSeq,
            'source'   => $source,
            'event'    => $event,
        ];
    });
}

// =====================================================================
// STATE (untuk layar scan)
// =====================================================================
function ij_state(string $part): array
{
    $pt = ij_part_type($part);
    $db = ij_db();

    $state = ij_q('SELECT * FROM ij_line_state WHERE part_type = ?', [$pt['code']])->fetch();
    if (!$state || (!$state['current_cycle_id'] && $state['pending_rit'] !== null)) {
        $state = ij_tx(function (PDO $db) use ($pt) {
            $s = ij_lock_state($db, $pt['code']);
            ij_try_pending($db, $pt, $s);
            return $s;
        });
    }
    $upload = ij_active_upload();

    $cycle = null;
    $items = [];
    $expected = null;
    if ($state['current_cycle_id']) {
        $c = ij_q('SELECT * FROM ij_cycle WHERE id = ?', [$state['current_cycle_id']])->fetch();
        $rows = ij_q('SELECT i.position, i.status AS item_status, i.supplied_at, o.*
                      FROM ij_cycle_item i JOIN ij_order o ON o.id = i.order_id
                      WHERE i.cycle_id = ? ORDER BY i.position', [$state['current_cycle_id']])->fetchAll();
        foreach ($rows as $r) {
            $v = ij_order_view($r, $pt['code']);
            $v['position'] = (int)$r['position'];
            $v['supplied_at'] = $r['supplied_at'] ? date('c', strtotime($r['supplied_at'])) : null;
            if ($r['item_status'] === 'DONE') {
                $v['status'] = 'done';
            } elseif ($expected === null) {
                $v['status'] = 'current';
                $expected = $v;
            } else {
                $v['status'] = 'pending';
            }
            $items[] = $v;
        }
        [$nRit, $nCyc] = ij_advance($pt, (int)$c['rit_no'], (int)$c['cycle_no']);
        $cycle = [
            'id'         => (int)$c['id'],
            'rit'        => (int)$c['rit_no'],
            'cycle'      => (int)$c['cycle_no'],
            'seq_start'  => (int)$c['seq_start'],
            'seq_end'    => (int)$c['seq_end'],
            'item_count' => (int)$c['item_count'],
            'ok_count'   => (int)$c['ok_count'],
            'ng_count'   => (int)$c['ng_count'],
            'done_count' => count(array_filter($items, fn($i) => $i['status'] === 'done')),
            'source'     => $c['source'],
            'upload_id'  => (int)$c['upload_id'],
            'started_at' => $c['started_at'] ? date('c', strtotime($c['started_at'])) : null,
            'next'       => ['rit' => $nRit, 'cycle' => $nCyc, 'seq_start' => ij_next_seq_after($db, (int)$c['seq_end'], $upload)],
        ];
    }

    $pending = null;
    if (!$cycle) {
        if ($state['pending_rit'] !== null) {
            $reason = 'Menunggu data.';
            try {
                ij_cycle_rows($db, $pt, $upload, (int)$state['pending_seq_start']);
            } catch (IjUserError $e) {
                $reason = $e->getMessage();
            }
            $pending = ['rit' => (int)$state['pending_rit'], 'cycle' => (int)$state['pending_cycle'],
                        'seq_start' => (int)$state['pending_seq_start'], 'reason' => $reason];
        } else {
            $pending = ['rit' => null, 'cycle' => null, 'seq_start' => null,
                        'reason' => $upload ? 'Belum di-adjust. Set RIT, Cycle & SEQ awal untuk mulai.' : 'Belum ada data Fix Order. Upload file dulu.'];
        }
    }

    $logs = ij_q('SELECT id, rit_no, cycle_no, expected_seq, scanned_code, scanned_seq, source, result, ng_type, message, scanned_at
                  FROM ij_scan_log WHERE part_type = ? ORDER BY id DESC LIMIT 30', [$pt['code']])->fetchAll();
    $logs = array_map(fn($l) => [
        'id' => (int)$l['id'], 'rit' => $l['rit_no'] !== null ? (int)$l['rit_no'] : null,
        'cycle' => $l['cycle_no'] !== null ? (int)$l['cycle_no'] : null,
        'expected' => $l['expected_seq'] !== null ? (int)$l['expected_seq'] : null,
        'code' => $l['scanned_code'], 'scanned' => $l['scanned_seq'] !== null ? (int)$l['scanned_seq'] : null,
        'source' => $l['source'], 'result' => $l['result'], 'type' => $l['ng_type'] ?? 'OK', 'message' => $l['message'],
        'at' => date('c', strtotime($l['scanned_at'])),
    ], $logs);

    $history = ij_q('SELECT id, rit_no, cycle_no, seq_start, seq_end, item_count, status, source, ok_count, ng_count, started_at, finished_at, closed_at, created_at
                     FROM ij_cycle WHERE part_type = ? ORDER BY id DESC LIMIT 12', [$pt['code']])->fetchAll();
    $history = array_map(fn($h) => [
        'id' => (int)$h['id'], 'rit' => (int)$h['rit_no'], 'cycle' => (int)$h['cycle_no'],
        'seq_start' => (int)$h['seq_start'], 'seq_end' => (int)$h['seq_end'], 'item_count' => (int)$h['item_count'],
        'status' => $h['status'], 'source' => $h['source'], 'ok' => (int)$h['ok_count'], 'ng' => (int)$h['ng_count'],
        'started_at' => $h['started_at'] ? date('c', strtotime($h['started_at'])) : null,
        'finished_at' => $h['finished_at'] ? date('c', strtotime($h['finished_at'])) : null,
        'created_at' => date('c', strtotime($h['created_at'])),
    ], $history);

    return [
        'ok'        => true,
        'part_type' => $pt,
        'upload'    => $upload,
        'cycle'     => $cycle,
        'items'     => $items,
        'expected'  => $expected,
        'pending'   => $pending,
        'logs'      => $logs,
        'history'   => $history,
    ];
}

/** Ringkasan semua part (tab pilihan part di layar scan). */
function ij_summary(): array
{
    $out = [];
    foreach (ij_part_types() as $pt) {
        $row = ij_q('SELECT s.pending_rit, s.pending_cycle, s.pending_seq_start, c.rit_no, c.cycle_no, c.seq_start, c.seq_end, c.item_count, c.ok_count
                     FROM ij_line_state s LEFT JOIN ij_cycle c ON c.id = s.current_cycle_id WHERE s.part_type = ?', [$pt['code']])->fetch();
        $row = $row ?: [];
        $pick = function (string $cur, string $pend) use ($row): ?int {
            $v = $row[$cur] ?? ($row[$pend] ?? null);
            return $v !== null ? (int)$v : null;
        };
        $out[$pt['code']] = [
            'code'       => $pt['code'],
            'rit'        => $pick('rit_no', 'pending_rit'),
            'cycle'      => $pick('cycle_no', 'pending_cycle'),
            'seq_start'  => $pick('seq_start', 'pending_seq_start'),
            'seq_end'    => isset($row['seq_end']) ? (int)$row['seq_end'] : null,
            'done_count' => isset($row['ok_count']) ? (int)$row['ok_count'] : 0,
            'item_count' => isset($row['item_count']) ? (int)$row['item_count'] : $pt['seq_per_cycle'],
            'active'     => isset($row['rit_no']),
        ];
    }
    return $out;
}
