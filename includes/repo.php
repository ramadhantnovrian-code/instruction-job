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

/**
 * Validasi & ambil isi cycle dari upload aktif.
 * $aligned = true (adjust manual): SEQ awal wajib awal cycle, yaitu baris ke-1, 9, 17, ...
 * dari data upload (1 cycle pasti 8 SEQ: 826, 834, 842 ...; 827 / 833 ditolak).
 */
function ij_cycle_rows(PDO $db, array $pt, ?array $upload, int $seqStart, bool $aligned = false): array
{
    if (!$upload) {
        throw new IjUserError('Belum ada data Fix Order yang diupload untuk shift ini.');
    }
    $n = $pt['seq_per_cycle'];
    $rows = ij_rows_from_seq($db, $upload['id'], $seqStart, $n);
    if (!$rows) {
        throw new IjUserError('SEQ ' . $seqStart . ' tidak ada di data upload aktif (SEQ ' . $upload['seq_first'] . '–' . $upload['seq_last'] . ').');
    }
    $anchor = $aligned ? ij_grid_anchor($db, $upload) : ['row' => 1, 'seq' => (int)$upload['seq_first']];
    $offset = ((((int)$rows[0]['row_no'] - $anchor['row']) % $n) + $n) % $n;
    if ($aligned && $offset !== 0) {
        $st = $db->prepare('SELECT seq FROM ij_order WHERE upload_id = ? AND row_no = ?');
        $st->execute([$upload['id'], (int)$rows[0]['row_no'] - $offset]);
        $prev = $st->fetchColumn();
        $st->execute([$upload['id'], (int)$rows[0]['row_no'] - $offset + $n]);
        $next = $st->fetchColumn();
        $pick = array_values(array_filter([$prev, $next], fn($x) => $x !== false));
        throw new IjUserError('SEQ ' . $seqStart . ' bukan awal cycle (1 cycle = ' . $n . ' SEQ, dihitung dari SEQ ' . $anchor['seq'] . ').'
            . ($pick ? ' Pilih SEQ ' . implode(' atau ', $pick) . '.' : ''));
    }
    if (count($rows) < $n) {
        throw new IjUserError('Data upload aktif hanya tersisa ' . count($rows) . ' SEQ mulai SEQ ' . $seqStart
            . ' (butuh ' . $n . '). Upload data Fix Order berikutnya.');
    }
    return $rows;
}

/**
 * Patokan pembagian cycle (kelipatan 8 SEQ) di upload aktif.
 * Bila cycle terakhir yang berjalan/selesai ada di data ini -> ikut posisi itu, supaya upload ulang
 * di tengah shift (file mulai dari SEQ lain) tidak menggeser pembagian cycle. Selain itu baris pertama data.
 * @return array{row:int, seq:int}
 */
function ij_grid_anchor(PDO $db, array $upload): array
{
    $last = $db->query("SELECT seq_start FROM ij_cycle WHERE status IN ('OPEN','DONE') ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($last !== false) {
        $st = $db->prepare('SELECT row_no FROM ij_order WHERE upload_id = ? AND seq = ? ORDER BY row_no LIMIT 1');
        $st->execute([$upload['id'], (int)$last]);
        $row = $st->fetchColumn();
        if ($row !== false) {
            return ['row' => (int)$row, 'seq' => (int)$last];
        }
    }
    return ['row' => 1, 'seq' => (int)$upload['seq_first']];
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
// LINE (gabungan semua part, discan berurutan per cycle)
// =====================================================================

/** Parameter line diambil dari part pertama (semua part memakai aturan yang sama). */
function ij_line_cfg(): array
{
    $pts = array_values(ij_part_types());
    if (!$pts) {
        throw new IjUserError('Master part belum ada.');
    }
    return $pts[0];
}

/**
 * Kunci state semua part (urut sort_order -> aman dari deadlock) dan ambil cycle aktif masing-masing.
 * @return array<int, array{pt: array, state: array, cycle: ?array}>
 */
function ij_line_lock(PDO $db): array
{
    $out = [];
    foreach (ij_part_types() as $pt) {
        $state = ij_lock_state($db, $pt['code']);
        ij_try_pending($db, $pt, $state);
        $cycle = null;
        if ($state['current_cycle_id']) {
            $st = $db->prepare('SELECT * FROM ij_cycle WHERE id = ?');
            $st->execute([$state['current_cycle_id']]);
            $cycle = $st->fetch() ?: null;
        }
        $out[] = ['pt' => $pt, 'state' => $state, 'cycle' => $cycle];
    }
    return $out;
}

/** Semua part harus punya cycle di posisi yang sama (rit, cycle, SEQ awal). */
function ij_line_aligned(array $line): bool
{
    $ref = $line[0]['cycle'] ?? null;
    if (!$ref) {
        return false;
    }
    foreach ($line as $l) {
        $c = $l['cycle'];
        if (!$c || in_array($c['status'], ['ADJUSTED', 'CANCELED'], true) || (int)$c['rit_no'] !== (int)$ref['rit_no']
            || (int)$c['cycle_no'] !== (int)$ref['cycle_no'] || (int)$c['seq_start'] !== (int)$ref['seq_start']) {
            return false;
        }
    }
    return true;
}

/** Part yang harus discan sekarang = part pertama (urutan #1, #2, ...) yang cycle-nya masih OPEN. */
function ij_line_expected(array $line): ?array
{
    foreach ($line as $l) {
        if ($l['cycle'] && $l['cycle']['status'] === 'OPEN') {
            return $l;
        }
    }
    return null;
}

// =====================================================================
// ADJUST (dengan proteksi)
// =====================================================================

/**
 * Part yang sudah OK discan per SEQ awal cycle untuk data upload aktif: [seq_start => [part => finished_at]].
 * Dicocokkan per UNIT (SEQ + jam order + prod suffix unit pertama), bukan per file upload,
 * jadi setelah upload ulang di tengah shift SEQ yang sudah disupply tetap terdeteksi.
 */
function ij_line_progress(PDO $db, array $upload): array
{
    $st = $db->prepare("SELECT c.part_type, c.upload_id, c.seq_start, c.finished_at, o.order_time, o.prod_suffix
                        FROM ij_cycle c
                        JOIN ij_cycle_item i ON i.cycle_id = c.id AND i.position = 1
                        JOIN ij_order o ON o.id = i.order_id
                        WHERE c.status = 'DONE' AND (c.upload_id = ? OR c.finished_at >= NOW() - INTERVAL 3 DAY)");
    $st->execute([$upload['id']]);
    $done = $st->fetchAll();
    if (!$done) {
        return [];
    }
    $q = $db->prepare('SELECT seq, order_time, prod_suffix FROM ij_order WHERE upload_id = ?');
    $q->execute([$upload['id']]);
    $unit = [];
    foreach ($q->fetchAll() as $o) {
        $unit[(int)$o['seq']] = $o['order_time'] . '|' . $o['prod_suffix'];
    }
    $out = [];
    foreach ($done as $d) {
        $seq = (int)$d['seq_start'];
        $same = (int)$d['upload_id'] === (int)$upload['id']
            || (isset($unit[$seq]) && $unit[$seq] === $d['order_time'] . '|' . $d['prod_suffix']);
        if ($same && (!isset($out[$seq][$d['part_type']]) || $d['finished_at'] > $out[$seq][$d['part_type']])) {
            $out[$seq][$d['part_type']] = $d['finished_at'];
        }
    }
    return $out;
}

/** SEQ awal cycle yang sedang berjalan (bila semua part sinkron & di upload aktif). */
function ij_line_current_seq(array $line, ?array $upload): ?int
{
    if (!$upload || !ij_line_aligned($line)) {
        return null;
    }
    // cycle berjalan boleh dari upload lama (upload ulang di tengah shift) selama SEQ-nya ada di data aktif
    $seq = (int)$line[0]['cycle']['seq_start'];
    $has = ij_q('SELECT 1 FROM ij_order WHERE upload_id = ? AND seq = ? LIMIT 1', [$upload['id'], $seq])->fetchColumn();
    return $has ? $seq : null;
}

/**
 * Daftar SEQ awal cycle yang valid di upload aktif + statusnya:
 *   done    = semua part sudah OK discan (tidak bisa dipilih saat adjust)
 *   partial = sebagian part sudah OK (part itu otomatis dianggap selesai bila di-adjust ke sini)
 *   current = posisi yang sedang berjalan
 *   none    = belum discan
 */
function ij_cycle_starts(?array $upload = null, ?PDO $db = null, ?int $currentSeq = null, bool $withCurrent = true): array
{
    $upload = $upload ?? ij_active_upload();
    if (!$upload) {
        return [];
    }
    $db = $db ?? ij_db();
    if ($withCurrent && $currentSeq === null) {
        $line = [];
        foreach (ij_part_types() as $pt) {
            $s = ij_q('SELECT current_cycle_id FROM ij_line_state WHERE part_type = ?', [$pt['code']])->fetch();
            $c = $s && $s['current_cycle_id'] ? ij_q('SELECT * FROM ij_cycle WHERE id = ?', [$s['current_cycle_id']])->fetch() : null;
            $line[] = ['pt' => $pt, 'cycle' => $c ?: null];
        }
        $currentSeq = ij_line_current_seq($line, $upload);
    }
    $parts = array_keys(ij_part_types());
    $n = ij_line_cfg()['seq_per_cycle'];
    $progress = ij_line_progress($db, $upload);
    $st = $db->prepare('SELECT row_no, seq, order_time FROM ij_order WHERE upload_id = ? ORDER BY row_no');
    $st->execute([$upload['id']]);
    $rows = $st->fetchAll();
    $anchor = ij_grid_anchor($db, $upload);
    $out = [];
    for ($i = ($anchor['row'] - 1) % $n; $i + $n <= count($rows); $i += $n) {
        $seq = (int)$rows[$i]['seq'];
        $doneParts = array_values(array_intersect($parts, array_keys($progress[$seq] ?? [])));
        $doneAt = $doneParts ? max(array_map(fn($p) => $progress[$seq][$p], $doneParts)) : null;
        $status = count($doneParts) === count($parts) ? 'done' : ($seq === $currentSeq ? 'current' : ($doneParts ? 'partial' : 'none'));
        $out[] = [
            'seq'        => $seq,
            'seq_end'    => (int)$rows[$i + $n - 1]['seq'],
            'time'       => $rows[$i]['order_time'] ? substr($rows[$i]['order_time'], 0, 5) : null,
            'status'     => $status,
            'done_parts' => $doneParts,
            'done_at'    => $doneAt ? date('c', strtotime($doneAt)) : null,
        ];
    }
    return $out;
}

/**
 * Cek tujuan adjust terhadap data scan:
 *  - tujuan sudah selesai (semua part OK) -> blocked
 *  - maju melewati cycle yang belum selesai -> skipped (wajib keterangan)
 *  - mundur -> direction 'backward' (peringatan)
 */
function ij_adjust_check(PDO $db, ?array $upload, int $seqStart, ?int $currentSeq): array
{
    $starts = ij_cycle_starts($upload, $db, $currentSeq, false);
    $idx = array_search($seqStart, array_column($starts, 'seq'), true);
    if ($idx === false) {
        return ['blocked' => null, 'target' => null, 'skipped' => [], 'direction' => null, 'current' => null];
    }
    $target = $starts[$idx];
    $curIdx = $currentSeq !== null ? array_search($currentSeq, array_column($starts, 'seq'), true) : false;
    $skipped = [];
    $direction = 'new';
    if ($curIdx !== false) {
        $direction = $idx === $curIdx ? 'same' : ($idx > $curIdx ? 'forward' : 'backward');
        if ($idx > $curIdx) {
            for ($i = $curIdx; $i < $idx; $i++) {
                if ($starts[$i]['status'] !== 'done') {
                    $skipped[] = ['seq' => $starts[$i]['seq'], 'seq_end' => $starts[$i]['seq_end'], 'done_parts' => $starts[$i]['done_parts']];
                }
            }
        }
    }
    $blocked = null;
    if ($target['status'] === 'done') {
        $blocked = 'SEQ ' . $target['seq'] . '–' . $target['seq_end'] . ' sudah disupply (semua part OK'
            . ($target['done_at'] ? ' jam ' . date('H:i', strtotime($target['done_at'])) : '') . '). Pilih cycle lain supaya tidak supply dobel.';
    }
    return [
        'blocked'   => $blocked,
        'target'    => $target,
        'skipped'   => $skipped,
        'direction' => $direction,
        'current'   => $curIdx !== false ? $starts[$curIdx] : null,
    ];
}

/**
 * Set RIT / CYCLE / SEQ awal untuk SEMUA part sekaligus (selalu sinkron).
 * Proteksi: SEQ wajib awal cycle, cycle yang sudah selesai tidak bisa dipilih,
 * melompati cycle yang belum discan wajib isi keterangan.
 * Part yang sudah OK di cycle tujuan langsung dianggap selesai (tidak disupply dua kali).
 */
function ij_adjust(int $rit, int $cycle, int $seqStart, string $reason = ''): void
{
    $cfg = ij_line_cfg();
    if ($rit < 1 || $rit > 999) {
        throw new IjUserError('RIT harus 1 – 999.');
    }
    if ($cfg['max_rit'] > 0 && $rit > $cfg['max_rit']) {
        throw new IjUserError('RIT maksimal ' . $cfg['max_rit'] . '.');
    }
    if ($cycle < 1 || $cycle > $cfg['cycles_per_rit']) {
        throw new IjUserError('Cycle harus 1 – ' . $cfg['cycles_per_rit'] . ' (1 RIT = ' . $cfg['cycles_per_rit'] . ' cycle).');
    }
    if ($seqStart < 0 || $seqStart > 65535) {
        throw new IjUserError('SEQ awal tidak valid.');
    }
    $reason = trim($reason);
    ij_tx(function (PDO $db) use ($rit, $cycle, $seqStart, $reason) {
        $upload = ij_active_upload();
        $line = ij_line_lock($db);
        // validasi dulu (SEQ ada, awal cycle, data cukup) sebelum mengubah apa pun
        ij_cycle_rows($db, $line[0]['pt'], $upload, $seqStart, true);
        $chk = ij_adjust_check($db, $upload, $seqStart, ij_line_current_seq($line, $upload));
        if ($chk['blocked']) {
            throw new IjUserError($chk['blocked']);
        }
        if ($chk['skipped'] && $reason === '') {
            throw new IjUserError(count($chk['skipped']) . ' cycle belum discan akan dilewati. Isi keterangan alasan adjust.');
        }
        $progress = ij_line_progress($db, $upload)[$seqStart] ?? [];
        $batch = bin2hex(random_bytes(8));
        foreach ($line as $l) {
            $pt = $l['pt'];
            $old = $l['cycle'];
            $newId = ij_create_cycle($db, $pt, $upload, $rit, $cycle, $seqStart, 'ADJUST');
            if (isset($progress[$pt['code']])) {
                // part ini sudah pernah OK di cycle ini -> langsung selesai, lanjut ke part berikutnya
                $db->prepare("UPDATE ij_cycle SET status = 'DONE', started_at = ?, finished_at = ?, closed_at = NOW() WHERE id = ?")
                    ->execute([$progress[$pt['code']], $progress[$pt['code']], $newId]);
                $db->prepare("UPDATE ij_cycle_item SET status = 'DONE', supplied_at = ? WHERE cycle_id = ?")->execute([$progress[$pt['code']], $newId]);
            }
            if ($old && $old['status'] === 'OPEN') {
                $db->prepare("UPDATE ij_cycle SET status = 'ADJUSTED', closed_at = NOW() WHERE id = ?")->execute([$old['id']]);
            }
            ij_set_state($db, $pt['code'], $newId);
            $db->prepare('INSERT INTO ij_adjust_log (batch_id, part_type, old_cycle_id, old_rit, old_cycle, old_seq_start, old_done,
                            new_cycle_id, new_rit, new_cycle, new_seq_start, reason, client_ip)
                          VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([
                    $batch, $pt['code'], $old['id'] ?? null, $old['rit_no'] ?? null, $old['cycle_no'] ?? null, $old['seq_start'] ?? null,
                    $old ? ($old['status'] === 'DONE' ? 1 : 0) : null, $newId, $rit, $cycle, $seqStart,
                    $reason !== '' ? mb_substr($reason, 0, 255) : null, ij_client_ip(),
                ]);
        }
        // semua part tujuan ternyata sudah selesai tidak mungkin (diblok di atas)
    });
}

/**
 * Info adjust terakhir yang masih bisa dibatalkan:
 * batch adjust paling baru, belum dibatalkan, posisi masih di hasil adjust itu,
 * belum ada scan OK sesudahnya, dan posisi sebelumnya masih ada.
 */
function ij_undo_info(?PDO $db = null): ?array
{
    $db = $db ?? ij_db();
    $last = $db->query('SELECT batch_id FROM ij_adjust_log ORDER BY id DESC LIMIT 1')->fetchColumn();
    if (!$last) {
        return null;
    }
    $st = $db->prepare('SELECT * FROM ij_adjust_log WHERE batch_id = ? ORDER BY id');
    $st->execute([$last]);
    $rows = $st->fetchAll();
    $parts = ij_part_types();
    if (count($rows) !== count($parts) || $rows[0]['undone_at'] !== null) {
        return null;
    }
    foreach ($rows as $r) {
        if (!$r['old_cycle_id']) {
            return null;
        }
        $cur = $db->prepare('SELECT current_cycle_id FROM ij_line_state WHERE part_type = ?');
        $cur->execute([$r['part_type']]);
        if ((int)$cur->fetchColumn() !== (int)$r['new_cycle_id']) {
            return null;
        }
        $ok = $db->prepare("SELECT COUNT(*) FROM ij_scan_log WHERE cycle_id = ? AND result = 'OK'");
        $ok->execute([$r['new_cycle_id']]);
        if ((int)$ok->fetchColumn() > 0) {
            return null;
        }
        $old = $db->prepare('SELECT id FROM ij_cycle WHERE id = ?');
        $old->execute([$r['old_cycle_id']]);
        if (!$old->fetchColumn()) {
            return null;
        }
    }
    $r = $rows[0];
    $seqEnd = fn($id) => (int)$db->query('SELECT seq_end FROM ij_cycle WHERE id = ' . (int)$id)->fetchColumn();
    return [
        'batch'  => $last,
        'at'     => date('c', strtotime($r['created_at'])),
        'from'   => ['rit' => (int)$r['new_rit'], 'cycle' => (int)$r['new_cycle'], 'seq_start' => (int)$r['new_seq_start'], 'seq_end' => $seqEnd($r['new_cycle_id'])],
        'to'     => ['rit' => (int)$r['old_rit'], 'cycle' => (int)$r['old_cycle'], 'seq_start' => (int)$r['old_seq_start'], 'seq_end' => $seqEnd($r['old_cycle_id'])],
    ];
}

/** Batalkan adjust terakhir: kembali persis ke posisi sebelum adjust. */
function ij_undo_adjust(string $batch): void
{
    ij_tx(function (PDO $db) use ($batch) {
        ij_line_lock($db);
        $info = ij_undo_info($db);
        if (!$info || $info['batch'] !== $batch) {
            throw new IjUserError('Adjust ini tidak bisa dibatalkan lagi (sudah ada scan OK / sudah ada adjust lain / sudah dibatalkan).');
        }
        $st = $db->prepare('SELECT * FROM ij_adjust_log WHERE batch_id = ?');
        $st->execute([$batch]);
        foreach ($st->fetchAll() as $r) {
            $db->prepare("UPDATE ij_cycle SET status = 'CANCELED', closed_at = NOW() WHERE id = ?")->execute([$r['new_cycle_id']]);
            if ((int)$r['old_done'] === 0) {
                $db->prepare("UPDATE ij_cycle SET status = 'OPEN', closed_at = NULL WHERE id = ? AND status = 'ADJUSTED'")->execute([$r['old_cycle_id']]);
            }
            ij_set_state($db, $r['part_type'], (int)$r['old_cycle_id']);
        }
        $db->prepare('UPDATE ij_adjust_log SET undone_at = NOW() WHERE batch_id = ?')->execute([$batch]);
    });
}

/** Gabungkan spesifikasi semua part untuk 1 baris order (SFX, COLOR, MODEL, GRILLE, DGLOVE, BCK DOOR). */
function ij_line_order_view(array $o): array
{
    $v = ij_order_view($o, 'GDG');
    $b = ij_order_view($o, 'BDT');
    $v['bck_door'] = $b['bck_door'];
    $v['missing'] = array_merge($v['missing'], $b['missing']);
    return $v;
}

function ij_line_columns(): array
{
    $cols = [];
    foreach (ij_part_types() as $pt) {
        foreach ($pt['columns'] as $c) {
            $cols[$c['key']] = $c + ['part' => !empty($c['spec']) ? $pt['code'] : null];
        }
    }
    return array_values($cols);
}

/** Preview isi cycle (untuk form adjust) tanpa menyimpan apapun. */
function ij_preview_cycle(int $seqStart): array
{
    $db = ij_db();
    $upload = ij_active_upload();
    $rows = ij_cycle_rows($db, ij_line_cfg(), $upload, $seqStart, true);
    $line = [];
    foreach (ij_part_types() as $pt) {
        $s = ij_q('SELECT current_cycle_id FROM ij_line_state WHERE part_type = ?', [$pt['code']])->fetch();
        $c = $s && $s['current_cycle_id'] ? ij_q('SELECT * FROM ij_cycle WHERE id = ?', [$s['current_cycle_id']])->fetch() : null;
        $line[] = ['pt' => $pt, 'cycle' => $c ?: null];
    }
    return [
        'items' => array_map('ij_line_order_view', $rows),
        'check' => ij_adjust_check($db, $upload, $seqStart, ij_line_current_seq($line, $upload)),
    ];
}

// =====================================================================
// SCAN
// =====================================================================

/**
 * Isi QR label = kode part + nomor cycle: "GDG|1", "BDT|2".
 * Label lama yang hanya berisi angka ("1") ditolak (PART_REQUIRED).
 */
function ij_parse_code(string $code): ?array
{
    $code = strtoupper(trim($code));
    if (preg_match('/^0*(\d{1,3})$/', $code, $m)) {
        return ['part' => null, 'cycle' => (int)$m[1]];
    }
    if (preg_match('/^([A-Z]{2,5})\s*[|\-:\/]\s*0*(\d{1,3})$/', $code, $m)) {
        return ['part' => $m[1], 'cycle' => (int)$m[2]];
    }
    return null;
}

/**
 * Scan label gabungan. Urutan per cycle: #1 Grille & Door Glove -> #2 Back Door Trim.
 * Setelah part terakhir OK, semua part maju bersama ke cycle berikutnya.
 */
function ij_scan(string $code, string $source): array
{
    $code = mb_substr(trim($code), 0, 64);
    $source = in_array($source, ['scanner', 'manual', 'camera'], true) ? $source : 'manual';
    $parts = ij_part_types();

    return ij_tx(function (PDO $db) use ($code, $source, $parts) {
        $line = ij_line_lock($db);
        $aligned = ij_line_aligned($line);
        $exp = $aligned ? ij_line_expected($line) : null;
        $ref = $line[0]['cycle'];
        $cfg = $line[0]['pt'];

        $parsed = ij_parse_code($code);
        $sPart = $parsed['part'] ?? null;
        $sCycle = $parsed['cycle'] ?? null;
        $expCode = $exp['pt']['code'] ?? null;
        $expCycle = $exp ? (int)$exp['cycle']['cycle_no'] : null;
        $name = fn(string $c) => '#' . ($parts[$c]['sheet_no'] ?? '?') . ' ' . ($parts[$c]['name'] ?? $c);
        $pos = $ref ? 'RIT-' . $ref['rit_no'] . ' Cycle ' . $ref['cycle_no'] . ' (SEQ ' . $ref['seq_start'] . '–' . $ref['seq_end'] . ')' : '';

        // ---------------- PROTEKSI ----------------
        if ($code === '') {
            [$type, $msg] = ['EMPTY', 'Hasil scan kosong.'];
        } elseif ($parsed === null) {
            [$type, $msg] = ['INVALID', 'Format label tidak dikenali: "' . $code . '". Contoh isi QR: GDG|1 atau BDT|1.'];
        } elseif ($sPart === null) {
            [$type, $msg] = ['PART_REQUIRED', 'Label hanya berisi angka "' . $sCycle . '". Pakai label baru yang berisi kode part (GDG|' . $sCycle . ' / BDT|' . $sCycle . ').'];
        } elseif (!isset($parts[$sPart])) {
            [$type, $msg] = ['UNKNOWN_PART', 'Kode part "' . $sPart . '" tidak dikenal.'];
        } elseif ($sCycle < 1 || $sCycle > $cfg['cycles_per_rit']) {
            [$type, $msg] = ['OUT_OF_RANGE', 'Cycle ' . $sCycle . ' tidak ada. 1 RIT hanya ' . $cfg['cycles_per_rit'] . ' cycle.'];
        } elseif (!$exp) {
            [$type, $msg] = ['NO_CYCLE', $ref && !$aligned
                ? 'Posisi part tidak sama. Lakukan Adjust ulang.'
                : 'Belum ada cycle aktif. Lakukan Adjust / upload data dulu.'];
        } elseif ($sPart !== $expCode) {
            $sIdx = array_search($sPart, array_keys($parts), true);
            $eIdx = array_search($expCode, array_keys($parts), true);
            [$type, $msg] = ['WRONG_ORDER', $sIdx < $eIdx
                ? $name($sPart) . ' untuk cycle ini SUDAH discan. Sekarang scan ' . $name($expCode) . '.'
                : 'URUTAN SALAH! Scan ' . $name($expCode) . ' dulu, baru ' . $name($sPart) . '.'];
        } elseif ($sCycle !== $expCycle) {
            [$type, $msg] = ['WRONG_CYCLE', 'SALAH CYCLE! Harusnya ' . $expCode . ' Cycle ' . $expCycle . ', yang discan Cycle ' . $sCycle . '. Posisi sekarang ' . $pos . '.'];
        } else {
            [$type, $msg] = ['OK', $name($expCode) . ' ' . $pos . ' sesuai.'];
        }

        $isOk = $type === 'OK';
        $event = null;
        if ($isOk) {
            $c = $exp['cycle'];
            $db->prepare("UPDATE ij_cycle_item SET status = 'DONE', supplied_at = NOW() WHERE cycle_id = ? AND status = 'WAIT'")->execute([$c['id']]);
            $db->prepare("UPDATE ij_cycle SET ok_count = ok_count + 1, status = 'DONE',
                            started_at = COALESCE(started_at, NOW()), finished_at = NOW(), closed_at = NOW() WHERE id = ?")
                ->execute([$c['id']]);
            $event = ['part_done' => $expCode, 'cycle_done' => false];
            $remaining = array_filter($line, fn($l) => $l['pt']['code'] !== $expCode && $l['cycle']['status'] === 'OPEN');
            if (!$remaining) {
                // semua part selesai -> maju bersama
                $next = null;
                foreach ($line as $l) {
                    $next = ij_open_next($db, $l['pt'], $l['cycle']);
                }
                $event = ['part_done' => $expCode, 'cycle_done' => true,
                          'done' => ['rit' => (int)$c['rit_no'], 'cycle' => (int)$c['cycle_no'], 'seq_start' => (int)$c['seq_start'], 'seq_end' => (int)$c['seq_end']],
                          'next' => $next];
            } else {
                $nextPart = array_values($remaining)[0]['pt']['code'];
                $event['next_part'] = $nextPart;
            }
        } elseif ($exp) {
            $db->prepare('UPDATE ij_cycle SET ng_count = ng_count + 1 WHERE id = ?')->execute([$exp['cycle']['id']]);
        }

        $logPart = isset($parts[$sPart]) ? $sPart : ($expCode ?? $cfg['code']);
        $db->prepare('INSERT INTO ij_scan_log (part_type, expected_part, scanned_part, cycle_id, rit_no, cycle_no, expected_seq,
                        scanned_code, scanned_cycle, source, result, ng_type, message, client_ip)
                      VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([
                $logPart, $expCode, $sPart !== null ? substr($sPart, 0, 10) : null, $exp['cycle']['id'] ?? null,
                $ref['rit_no'] ?? null, $expCycle, $ref['seq_start'] ?? null, $code,
                ($sCycle !== null && $sCycle <= 255) ? $sCycle : null,
                $source, $isOk ? 'OK' : 'NG', $isOk ? null : $type, mb_substr($msg, 0, 255), ij_client_ip(),
            ]);

        return [
            'result'        => $isOk ? 'OK' : 'NG',
            'type'          => $type,
            'message'       => $msg,
            'code'          => $code,
            'scanned_part'  => $sPart,
            'scanned'       => $sCycle,
            'expected_part' => $expCode,
            'expected'      => $expCycle,
            'source'        => $source,
            'event'         => $event,
        ];
    });
}

/** Statistik hari ini: cycle lengkap (semua part), unit, scan NG. */
function ij_today_stats(): array
{
    $codes = array_keys(ij_part_types());
    $last = end($codes);
    $c = ij_q("SELECT COUNT(*) AS cycles, COALESCE(SUM(item_count), 0) AS units FROM ij_cycle
               WHERE part_type = ? AND status = 'DONE' AND finished_at >= CURDATE()", [$last])->fetch();
    $ng = ij_q("SELECT COUNT(*) FROM ij_scan_log WHERE result = 'NG' AND scanned_at >= CURDATE()")->fetchColumn();
    return ['cycles' => (int)$c['cycles'], 'units' => (int)$c['units'], 'ng' => (int)$ng];
}

// =====================================================================
// STATE (layar scan gabungan)
// =====================================================================
function ij_state(): array
{
    $parts = ij_part_types();
    $db = ij_db();

    // buat cycle pending bila data sudah ada (mis. setelah upload)
    $needPending = (int)ij_q('SELECT COUNT(*) FROM ij_line_state WHERE current_cycle_id IS NULL AND pending_rit IS NOT NULL')->fetchColumn();
    if ($needPending || (int)ij_q('SELECT COUNT(*) FROM ij_line_state')->fetchColumn() < count($parts)) {
        ij_tx(fn(PDO $db) => ij_line_lock($db));
    }

    $line = [];
    foreach ($parts as $pt) {
        $s = ij_q('SELECT * FROM ij_line_state WHERE part_type = ?', [$pt['code']])->fetch();
        $c = $s && $s['current_cycle_id'] ? ij_q('SELECT * FROM ij_cycle WHERE id = ?', [$s['current_cycle_id']])->fetch() : null;
        $line[] = ['pt' => $pt, 'state' => $s, 'cycle' => $c ?: null];
    }
    $upload = ij_active_upload();
    $aligned = ij_line_aligned($line);
    $exp = $aligned ? ij_line_expected($line) : null;
    $ref = $line[0]['cycle'];

    $steps = array_map(fn($l) => [
        'code'     => $l['pt']['code'],
        'sheet_no' => $l['pt']['sheet_no'],
        'name'     => $l['pt']['name'],
        'status'   => !$aligned ? 'wait' : ($l['cycle']['status'] === 'DONE' ? 'done' : ($exp && $exp['pt']['code'] === $l['pt']['code'] ? 'current' : 'wait')),
        'done_at'  => $aligned && $l['cycle']['finished_at'] ? date('c', strtotime($l['cycle']['finished_at'])) : null,
    ], $line);

    $cycle = null;
    $items = [];
    if ($aligned) {
        $rows = ij_q('SELECT i.position, o.* FROM ij_cycle_item i JOIN ij_order o ON o.id = i.order_id
                      WHERE i.cycle_id = ? ORDER BY i.position', [$ref['id']])->fetchAll();
        foreach ($rows as $r) {
            $items[] = ij_line_order_view($r) + ['position' => (int)$r['position']];
        }
        [$nRit, $nCyc] = ij_advance($line[0]['pt'], (int)$ref['rit_no'], (int)$ref['cycle_no']);
        $cycle = [
            'rit'        => (int)$ref['rit_no'],
            'cycle'      => (int)$ref['cycle_no'],
            'seq_start'  => (int)$ref['seq_start'],
            'seq_end'    => (int)$ref['seq_end'],
            'item_count' => (int)$ref['item_count'],
            'ng_count'   => array_sum(array_map(fn($l) => (int)$l['cycle']['ng_count'], $line)),
            'next'       => ['rit' => $nRit, 'cycle' => $nCyc, 'seq_start' => ij_next_seq_after($db, (int)$ref['seq_end'], $upload)],
        ];
    }

    $pending = null;
    if (!$cycle) {
        $st = $line[0]['state'];
        if ($ref && !$aligned) {
            $pending = ['rit' => null, 'cycle' => null, 'seq_start' => null, 'reason' => 'Posisi Grille & Back Door tidak sama. Lakukan Adjust ulang.'];
        } elseif ($st && $st['pending_rit'] !== null) {
            $reason = 'Menunggu data.';
            try {
                ij_cycle_rows($db, $line[0]['pt'], $upload, (int)$st['pending_seq_start']);
            } catch (IjUserError $e) {
                $reason = $e->getMessage();
            }
            $pending = ['rit' => (int)$st['pending_rit'], 'cycle' => (int)$st['pending_cycle'], 'seq_start' => (int)$st['pending_seq_start'], 'reason' => $reason];
        } else {
            $pending = ['rit' => null, 'cycle' => null, 'seq_start' => null,
                        'reason' => $upload ? 'Belum di-adjust. Set RIT, Cycle & SEQ awal untuk mulai.' : 'Belum ada data Fix Order. Upload file dulu.'];
        }
    }

    $logs = ij_q('SELECT id, part_type, expected_part, scanned_part, rit_no, cycle_no, expected_seq, scanned_code, scanned_cycle,
                         source, result, ng_type, message, scanned_at
                  FROM ij_scan_log ORDER BY id DESC LIMIT 30')->fetchAll();
    $logs = array_map(fn($l) => [
        'id' => (int)$l['id'], 'part' => $l['scanned_part'] ?? $l['part_type'], 'expected_part' => $l['expected_part'],
        'rit' => $l['rit_no'] !== null ? (int)$l['rit_no'] : null, 'cycle' => $l['cycle_no'] !== null ? (int)$l['cycle_no'] : null,
        'seq_start' => $l['expected_seq'] !== null ? (int)$l['expected_seq'] : null,
        'code' => $l['scanned_code'], 'scanned' => $l['scanned_cycle'] !== null ? (int)$l['scanned_cycle'] : null,
        'source' => $l['source'], 'result' => $l['result'], 'type' => $l['ng_type'] ?? 'OK', 'message' => $l['message'],
        'at' => date('c', strtotime($l['scanned_at'])),
    ], $logs);

    // riwayat dikelompokkan per RIT/Cycle/SEQ
    $rows = ij_q('SELECT id, part_type, rit_no, cycle_no, seq_start, seq_end, item_count, status, source, ng_count, finished_at, created_at
                  FROM ij_cycle WHERE status <> "CANCELED" ORDER BY id DESC LIMIT ' . (12 * count($parts)))->fetchAll();
    $groups = [];
    foreach ($rows as $h) {
        $key = $h['rit_no'] . '|' . $h['cycle_no'] . '|' . $h['seq_start'];
        if (!isset($groups[$key])) {
            $groups[$key] = ['rit' => (int)$h['rit_no'], 'cycle' => (int)$h['cycle_no'], 'seq_start' => (int)$h['seq_start'],
                             'seq_end' => (int)$h['seq_end'], 'parts' => [], 'ng' => 0, 'finished_at' => null, 'source' => $h['source']];
        }
        $g = &$groups[$key];
        if (!isset($g['parts'][$h['part_type']])) {
            $g['parts'][$h['part_type']] = $h['status'];
            $g['ng'] += (int)$h['ng_count'];
            if ($h['finished_at'] && (!$g['finished_at'] || strtotime($h['finished_at']) > strtotime($g['finished_at']))) {
                $g['finished_at'] = $h['finished_at'];
            }
        }
        unset($g);
    }
    $history = array_map(function ($g) {
        $g['finished_at'] = $g['finished_at'] ? date('c', strtotime($g['finished_at'])) : null;
        return $g;
    }, array_slice(array_values($groups), 0, 12));

    return [
        'ok'            => true,
        'parts'         => array_values($parts),
        'columns'       => ij_line_columns(),
        'upload'        => $upload,
        'cycle'         => $cycle,
        'steps'         => $steps,
        'expected_part' => $exp['pt']['code'] ?? null,
        'items'         => $items,
        'pending'       => $pending,
        'today'         => ij_today_stats(),
        'logs'          => $logs,
        'history'       => $history,
        'undo'          => ij_undo_info($db),
    ];
}

/** Ringkasan posisi per part (dipakai halaman Print). */
function ij_summary(): array
{
    $out = [];
    foreach (ij_part_types() as $pt) {
        $row = ij_q('SELECT s.pending_rit, s.pending_cycle, s.pending_seq_start, c.rit_no, c.cycle_no, c.seq_start, c.seq_end, c.item_count, c.status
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
            'item_count' => isset($row['item_count']) ? (int)$row['item_count'] : $pt['seq_per_cycle'],
            'active'     => isset($row['rit_no']),
        ];
    }
    return $out;
}
