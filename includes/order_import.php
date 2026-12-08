<?php
/**
 * Parser file "Junbiki Order Instruction - Fix Order" (FixOrderMonitoring*.xls)
 * -> header (meta) + baris order per SEQ.
 *
 * Kolom dicari berdasarkan NAMA header (bukan posisi), jadi tetap aman bila
 * urutan kolom bergeser. Kolom grup kedua (setelah SEQ ke-2) = grup TAM.
 */
declare(strict_types=1);

/** Nilai kosong / placeholder ("….", "-", ".") -> null */
function ij_clean(?string $v): ?string
{
    if ($v === null) {
        return null;
    }
    $v = trim(preg_replace('/\s+/u', ' ', $v));
    if ($v === '' || !preg_match('/[A-Za-z0-9]/', $v)) {
        return null;
    }
    return $v;
}

function ij_parse_time(?string $v): ?string
{
    $v = trim((string)$v);
    if ($v === '') {
        return null;
    }
    if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
        return sprintf('%02d:%02d:%02d', $m[1], $m[2], $m[3] ?? 0);
    }
    if (is_numeric($v) && (float)$v >= 0 && (float)$v < 1) {      // jam numerik Excel
        $sec = (int)round((float)$v * 86400);
        return sprintf('%02d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
    }
    return null;
}

function ij_parse_date(?string $v): ?string
{
    $v = trim((string)$v);
    if (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4})$/', $v, $m)) {
        return checkdate((int)$m[2], (int)$m[1], (int)$m[3]) ? sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]) : null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) {
        return "$m[1]-$m[2]-$m[3]";
    }
    if (is_numeric($v) && (float)$v > 20000) {                     // serial date Excel
        return date('Y-m-d', (int)(((float)$v - 25569) * 86400));
    }
    return null;
}

/**
 * @return array{meta: array, rows: array<int, array>, warnings: string[]}
 */
function ij_parse_fix_order(array $sheet): array
{
    $norm = fn($s) => strtoupper(trim(preg_replace('/\s+/', ' ', (string)$s)));

    // ---- cari baris header (punya SEQ + PROD SUFFIX)
    $headerRow = null;
    foreach ($sheet as $r => $cells) {
        $vals = array_map($norm, $cells);
        if (in_array('SEQ', $vals, true) && in_array('PROD SUFFIX', $vals, true)) {
            $headerRow = $r;
            break;
        }
    }
    if ($headerRow === null) {
        throw new RuntimeException('Header tabel tidak ditemukan (kolom SEQ & PROD SUFFIX). Pastikan file sesuai format Fix Order Monitoring.');
    }

    // ---- mapping kolom
    $sgt = [
        'SFX' => 'sfx', 'MDL' => 'mdl', 'COLOR' => 'color', 'SEQ' => 'seq',
        'GRILLE SGT' => 'grille_sgt', 'OE PART NO' => 'oe_part_no_sgt', 'PIO PART NO' => 'pio_part_no_sgt',
        'TRIM CODE' => 'trim_code', 'PROD SUFFIX' => 'prod_suffix', 'CFC' => 'cfc', 'ID LINE' => 'id_line',
        'INFO+' => 'info_sgt',
    ];
    $tam = [
        'SEQ' => 'seq_tam', 'GRILLE TAM' => 'grille_tam', 'OE PART NO' => 'oe_part_no_tam',
        'PIO PART NO' => 'pio_part_no_tam', 'INFO+' => 'info_tam',
    ];
    $map = [];
    $group = 'SGT';
    $header = $sheet[$headerRow];
    ksort($header);
    foreach ($header as $c => $h) {
        $h = $norm($h);
        if ($h === '') {
            continue;
        }
        if ($h === 'SEQ' && in_array('seq', $map, true)) {
            $group = 'TAM';
        }
        $dict = $group === 'SGT' ? $sgt : $tam;
        if (isset($dict[$h]) && !in_array($dict[$h], $map, true)) {
            $map[$c] = $dict[$h];
        }
    }
    foreach (['seq', 'mdl', 'prod_suffix'] as $req) {
        if (!in_array($req, $map, true)) {
            throw new RuntimeException('Kolom wajib "' . strtoupper(str_replace('_', ' ', $req)) . '" tidak ada di file.');
        }
    }
    // kolom jam = kolom tanpa header tepat sebelum SFX (atau kolom 0)
    $sfxCol = array_search('sfx', $map, true);
    $timeCol = ($sfxCol !== false && $sfxCol > 0 && $norm($header[$sfxCol - 1] ?? '') === '') ? $sfxCol - 1 : 0;

    // ---- meta di atas header
    $meta = [
        'title' => null, 'print_date' => null, 'supplier_name' => null,
        'plant_name' => null, 'part_group' => null, 'vehicle_qty' => null,
    ];
    $labels = [
        'PRINT DATE'       => 'print_date',
        'SUPPLIER NAME'    => 'supplier_name',
        'TMMIN PLANT'      => 'plant_name',
        'PART GROUP'       => 'part_group',
        'VEHICLE QUANTITY' => 'vehicle_qty',
    ];
    foreach ($sheet as $r => $cells) {
        if ($r >= $headerRow) {
            break;
        }
        ksort($cells);
        $keys = array_keys($cells);
        foreach ($keys as $i => $c) {
            $label = rtrim($norm($cells[$c]), ' :');
            if ($meta['title'] === null && stripos((string)$cells[$c], 'order instruction') !== false) {
                $meta['title'] = trim((string)$cells[$c]);
                continue;
            }
            if (isset($labels[$label])) {
                for ($j = $i + 1; $j < count($keys); $j++) {
                    $val = trim((string)$cells[$keys[$j]]);
                    if ($val !== '' && $val !== ':') {
                        $meta[$labels[$label]] = $val;
                        break;
                    }
                }
            }
        }
    }
    $meta['print_date'] = ij_parse_date($meta['print_date']);
    $meta['vehicle_qty'] = is_numeric($meta['vehicle_qty']) ? (int)$meta['vehicle_qty'] : null;

    // ---- baris data
    $rows = [];
    $warnings = [];
    $seen = [];
    $rowNo = 0;
    foreach ($sheet as $r => $cells) {
        if ($r <= $headerRow) {
            continue;
        }
        $rec = [];
        foreach ($map as $c => $field) {
            $rec[$field] = $cells[$c] ?? null;
        }
        $seqRaw = trim((string)($rec['seq'] ?? ''));
        if ($seqRaw === '') {
            continue;                       // baris kosong / footer
        }
        if (!ctype_digit($seqRaw) || (int)$seqRaw > 65535) {
            $warnings[] = 'Baris Excel ' . ($r + 1) . ': SEQ "' . $seqRaw . '" tidak valid, dilewati.';
            continue;
        }
        $seq = (int)$seqRaw;
        if (isset($seen[$seq])) {
            throw new RuntimeException('SEQ ' . $seq . ' muncul lebih dari sekali (baris Excel ' . $seen[$seq] . ' & ' . ($r + 1) . ').');
        }
        $seen[$seq] = $r + 1;
        $seqTam = trim((string)($rec['seq_tam'] ?? ''));
        $rows[] = [
            'row_no'          => ++$rowNo,
            'order_time'      => ij_parse_time($cells[$timeCol] ?? null),
            'sfx'             => ij_clean($rec['sfx'] ?? null),
            'mdl'             => ($m = ij_clean($rec['mdl'] ?? null)) !== null ? strtoupper($m) : null,
            'color'           => ij_clean($rec['color'] ?? null),
            'seq'             => $seq,
            'grille_sgt'      => ij_clean($rec['grille_sgt'] ?? null),
            'oe_part_no_sgt'  => ij_clean($rec['oe_part_no_sgt'] ?? null),
            'pio_part_no_sgt' => ij_clean($rec['pio_part_no_sgt'] ?? null),
            'trim_code'       => ij_clean($rec['trim_code'] ?? null),
            'prod_suffix'     => ($p = ij_clean($rec['prod_suffix'] ?? null)) !== null ? strtoupper($p) : null,
            'cfc'             => ij_clean($rec['cfc'] ?? null),
            'id_line'         => ij_clean($rec['id_line'] ?? null),
            'info_sgt'        => ij_clean($rec['info_sgt'] ?? null),
            'seq_tam'         => ctype_digit($seqTam) ? (int)$seqTam : null,
            'grille_tam'      => ij_clean($rec['grille_tam'] ?? null),
            'oe_part_no_tam'  => ij_clean($rec['oe_part_no_tam'] ?? null),
            'pio_part_no_tam' => ij_clean($rec['pio_part_no_tam'] ?? null),
            'info_tam'        => ij_clean($rec['info_tam'] ?? null),
        ];
        if ($rows[count($rows) - 1]['seq_tam'] !== null && $rows[count($rows) - 1]['seq_tam'] !== $seq) {
            $warnings[] = 'SEQ ' . $seq . ': SEQ TAM berbeda (' . $seqTam . ').';
        }
    }
    if (!$rows) {
        throw new RuntimeException('Tidak ada baris order (SEQ) di file.');
    }
    return ['meta' => $meta, 'rows' => $rows, 'warnings' => $warnings];
}
