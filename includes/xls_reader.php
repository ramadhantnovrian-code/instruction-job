<?php
/**
 * Pembaca spreadsheet ringan tanpa library eksternal.
 *  - .xls  : Excel 97-2003 (OLE2 Compound File + BIFF8)
 *  - .xlsx : Office Open XML (butuh ekstensi zip)
 *
 * Hanya membaca NILAI sel pada sheet pertama -> array [row][col] => string
 * (index mulai 0). Format, rumus, dan style diabaikan.
 */
declare(strict_types=1);

final class IjSheetReader
{
    /** @return array<int, array<int, string>> */
    public static function read(string $path): array
    {
        $head = (string)file_get_contents($path, false, null, 0, 8);
        if ($head === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
            return self::readXls($path);
        }
        if (substr($head, 0, 2) === 'PK') {
            return self::readXlsx($path);
        }
        throw new RuntimeException('Format file tidak dikenali. Gunakan file Excel (.xls / .xlsx) hasil export Fix Order Monitoring.');
    }

    // =================================================================
    // XLS (BIFF8)
    // =================================================================
    private static function readXls(string $path): array
    {
        $data = (string)file_get_contents($path);
        $wb = self::oleStream($data, ['Workbook', 'Book']);
        return self::parseBiff($wb);
    }

    /** Ambil isi stream dari file OLE2 berdasarkan nama. */
    private static function oleStream(string $d, array $names): string
    {
        $u16 = fn(int $o) => unpack('v', $d, $o)[1];
        $i32 = fn(int $o) => unpack('l', $d, $o)[1];
        $u32 = fn(int $o) => unpack('V', $d, $o)[1];

        $secShift  = $u16(0x1E);
        $miniShift = $u16(0x20);
        $secSize   = 1 << $secShift;
        $miniSize  = 1 << $miniShift;
        $nFat      = $u32(0x2C);
        $dirStart  = $i32(0x30);
        $cutoff    = $u32(0x38);
        $miniFatStart = $i32(0x3C);
        $difatStart   = $i32(0x44);
        $nDifat       = $u32(0x48);

        $sector = fn(int $sid) => substr($d, ($sid + 1) << $secShift, $secSize);

        // daftar sektor FAT (DIFAT)
        $fatSecs = [];
        for ($i = 0; $i < 109 && count($fatSecs) < $nFat; $i++) {
            $fatSecs[] = $i32(0x4C + $i * 4);
        }
        $sid = $difatStart;
        for ($n = 0; $n < $nDifat && $sid >= 0 && count($fatSecs) < $nFat; $n++) {
            $s = $sector($sid);
            $per = intdiv($secSize, 4) - 1;
            for ($i = 0; $i < $per && count($fatSecs) < $nFat; $i++) {
                $fatSecs[] = unpack('l', $s, $i * 4)[1];
            }
            $sid = unpack('l', $s, $per * 4)[1];
        }
        $fat = [];
        foreach ($fatSecs as $fs) {
            $fat = array_merge($fat, array_values(unpack('l*', $sector($fs))));
        }

        $chain = function (int $start, array $table, int $limit) {
            $out = [];
            $sid = $start;
            $guard = 0;
            while ($sid >= 0 && isset($table[$sid]) && $guard++ < $limit) {
                $out[] = $sid;
                $sid = $table[$sid];
            }
            return $out;
        };
        $readChain = function (int $start) use ($chain, $fat, $sector) {
            $buf = '';
            foreach ($chain($start, $fat, count($fat) + 1) as $sid) {
                $buf .= $sector($sid);
            }
            return $buf;
        };

        // directory
        $dir = $readChain($dirStart);
        $entries = [];
        for ($o = 0; $o + 128 <= strlen($dir); $o += 128) {
            $nameLen = unpack('v', $dir, $o + 64)[1];
            $type = ord($dir[$o + 66]);
            if ($type === 0 || $nameLen < 2) {
                continue;
            }
            $name = mb_convert_encoding(substr($dir, $o, $nameLen - 2), 'UTF-8', 'UTF-16LE');
            $entries[] = [
                'name'  => $name,
                'type'  => $type,
                'start' => unpack('l', $dir, $o + 116)[1],
                'size'  => unpack('V', $dir, $o + 120)[1],
            ];
        }
        $root = null;
        $target = null;
        foreach ($entries as $e) {
            if ($e['type'] === 5) {
                $root = $e;
            }
            if ($target === null && $e['type'] === 2 && in_array($e['name'], $names, true)) {
                $target = $e;
            }
        }
        if ($target === null) {
            throw new RuntimeException('Stream Workbook tidak ditemukan di file .xls.');
        }

        if ($target['size'] >= $cutoff) {
            return substr($readChain($target['start']), 0, $target['size']);
        }

        // mini stream
        if ($root === null) {
            throw new RuntimeException('Root entry .xls tidak valid.');
        }
        $miniStream = $readChain($root['start']);
        $miniFatRaw = $miniFatStart >= 0 ? $readChain($miniFatStart) : '';
        $miniFat = $miniFatRaw === '' ? [] : array_values(unpack('l*', $miniFatRaw));
        $buf = '';
        foreach ($chain($target['start'], $miniFat, count($miniFat) + 1) as $sid) {
            $buf .= substr($miniStream, $sid * $miniSize, $miniSize);
        }
        return substr($buf, 0, $target['size']);
    }

    private static function parseBiff(string $wb): array
    {
        $len = strlen($wb);
        $records = [];
        $pos = 0;
        while ($pos + 4 <= $len) {
            $h = unpack('vid/vlen', $wb, $pos);
            $records[] = [$h['id'], $pos, substr($wb, $pos + 4, $h['len'])];
            $pos += 4 + $h['len'];
        }
        if (!$records || $records[0][0] !== 0x0809) {
            throw new RuntimeException('File .xls bukan format BIFF8 (Excel 97-2003).');
        }
        $ver = unpack('v', $records[0][2])[1];
        if ($ver !== 0x0600) {
            throw new RuntimeException('Versi Excel lama tidak didukung. Simpan ulang sebagai Excel 97-2003 / .xlsx.');
        }

        // ---- globals: SST & sheet pertama
        $sst = [];
        $firstSheetOffset = null;
        $count = count($records);
        for ($i = 0; $i < $count; $i++) {
            [$id, , $rec] = $records[$i];
            if ($id === 0x0085 && $firstSheetOffset === null) {          // BOUNDSHEET
                $sheetType = ord($rec[5]);
                if ($sheetType === 0) {
                    $firstSheetOffset = unpack('V', $rec)[1];
                }
            } elseif ($id === 0x00FC) {                                  // SST
                $chunks = [$rec];
                while ($i + 1 < $count && $records[$i + 1][0] === 0x003C) {
                    $chunks[] = $records[++$i][2];
                }
                $sst = self::parseSst($chunks);
            } elseif ($id === 0x000A) {                                  // EOF globals
                break;
            }
        }
        if ($firstSheetOffset === null) {
            throw new RuntimeException('Worksheet tidak ditemukan di file .xls.');
        }

        // ---- worksheet
        $rows = [];
        $set = function (int $r, int $c, $v) use (&$rows) {
            $rows[$r][$c] = is_string($v) ? $v : self::num($v);
        };
        $start = null;
        foreach ($records as $k => $r) {
            if ($r[1] === $firstSheetOffset) {
                $start = $k;
                break;
            }
        }
        if ($start === null) {
            throw new RuntimeException('Offset worksheet .xls tidak valid.');
        }
        $pendingFormula = null;
        for ($i = $start + 1; $i < $count; $i++) {
            [$id, , $rec] = $records[$i];
            switch ($id) {
                case 0x000A: // EOF
                    break 2;
                case 0x00FD: // LABELSST
                    $x = unpack('vr/vc/vxf/Vidx', $rec);
                    $set($x['r'], $x['c'], $sst[$x['idx']] ?? '');
                    break;
                case 0x0204: // LABEL
                    $x = unpack('vr/vc', $rec);
                    $set($x['r'], $x['c'], self::xlString($rec, 6));
                    break;
                case 0x0203: // NUMBER
                    $x = unpack('vr/vc/vxf/eval', $rec);
                    $set($x['r'], $x['c'], $x['val']);
                    break;
                case 0x027E: // RK
                    $x = unpack('vr/vc/vxf/Vrk', $rec);
                    $set($x['r'], $x['c'], self::rk($x['rk']));
                    break;
                case 0x00BD: // MULRK
                    $x = unpack('vr/vc', $rec);
                    $n = intdiv(strlen($rec) - 6, 6);
                    for ($j = 0; $j < $n; $j++) {
                        $rk = unpack('V', $rec, 4 + $j * 6 + 2)[1];
                        $set($x['r'], $x['c'] + $j, self::rk($rk));
                    }
                    break;
                case 0x0006: // FORMULA
                    $x = unpack('vr/vc', $rec);
                    $res = substr($rec, 6, 8);
                    if (substr($res, 6, 2) === "\xFF\xFF") {
                        $t = ord($res[0]);
                        if ($t === 0) {
                            $pendingFormula = [$x['r'], $x['c']];   // nilai di record STRING berikutnya
                        } elseif ($t === 1) {
                            $set($x['r'], $x['c'], ord($res[2]) ? 'TRUE' : 'FALSE');
                        }
                    } else {
                        $set($x['r'], $x['c'], unpack('e', $res)[1]);
                    }
                    break;
                case 0x0207: // STRING (hasil formula)
                    if ($pendingFormula) {
                        $set($pendingFormula[0], $pendingFormula[1], self::xlString($rec, 0));
                        $pendingFormula = null;
                    }
                    break;
                case 0x0205: // BOOLERR
                    $x = unpack('vr/vc/vxf/Cv/Ct', $rec);
                    if ($x['t'] === 0) {
                        $set($x['r'], $x['c'], $x['v'] ? 'TRUE' : 'FALSE');
                    }
                    break;
            }
        }
        ksort($rows);
        return $rows;
    }

    /** String BIFF8 dengan panjang 16-bit (LABEL / STRING). */
    private static function xlString(string $rec, int $o): string
    {
        $cch = unpack('v', $rec, $o)[1];
        $flags = ord($rec[$o + 2]);
        $p = $o + 3;
        if ($flags & 0x08) {
            $p += 2;
        }
        if ($flags & 0x04) {
            $p += 4;
        }
        return ($flags & 0x01)
            ? mb_convert_encoding(substr($rec, $p, $cch * 2), 'UTF-8', 'UTF-16LE')
            : self::latin(substr($rec, $p, $cch));
    }

    /** Shared String Table, termasuk string yang terpotong ke record CONTINUE. */
    private static function parseSst(array $chunks): array
    {
        $ci = 0;
        $pos = 8;
        $total = unpack('V', $chunks[0], 4)[1];
        $out = [];
        $nextChunk = function () use (&$ci, &$pos, $chunks) {
            $ci++;
            $pos = 0;
            return $ci < count($chunks);
        };
        $read = function (int $n) use (&$ci, &$pos, $chunks, $nextChunk) {
            $buf = '';
            while ($n > 0) {
                if ($pos >= strlen($chunks[$ci])) {
                    if (!$nextChunk()) {
                        break;
                    }
                }
                $take = min($n, strlen($chunks[$ci]) - $pos);
                $buf .= substr($chunks[$ci], $pos, $take);
                $pos += $take;
                $n -= $take;
            }
            return $buf;
        };

        for ($i = 0; $i < $total; $i++) {
            if ($ci >= count($chunks)) {
                break;
            }
            if ($pos >= strlen($chunks[$ci]) && !$nextChunk()) {
                break;
            }
            $cch = unpack('v', $read(2))[1];
            $flags = ord($read(1));
            $rt = ($flags & 0x08) ? unpack('v', $read(2))[1] : 0;
            $sz = ($flags & 0x04) ? unpack('V', $read(4))[1] : 0;
            $hi = $flags & 0x01;
            $str = '';
            $remain = $cch;
            while ($remain > 0) {
                $avail = strlen($chunks[$ci]) - $pos;
                if ($avail <= 0) {
                    if (!$nextChunk()) {
                        break;
                    }
                    $hi = ord($chunks[$ci][0]) & 0x01;   // byte opsi baru di awal CONTINUE
                    $pos = 1;
                    continue;
                }
                if ($hi) {
                    $n = min($remain, intdiv($avail, 2));
                    $str .= mb_convert_encoding(substr($chunks[$ci], $pos, $n * 2), 'UTF-8', 'UTF-16LE');
                    $pos += $n * 2;
                } else {
                    $n = min($remain, $avail);
                    $str .= self::latin(substr($chunks[$ci], $pos, $n));
                    $pos += $n;
                }
                $remain -= $n;
            }
            $read($rt * 4 + $sz);
            $out[] = $str;
        }
        return $out;
    }

    private static function latin(string $s): string
    {
        return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }

    private static function rk(int $rk)
    {
        if ($rk & 0x02) {
            $v = $rk >> 2;
            if ($v & 0x20000000) {
                $v -= 0x40000000;            // signed 30-bit
            }
        } else {
            $v = unpack('e', pack('V', 0) . pack('V', $rk & 0xFFFFFFFC))[1];
        }
        return ($rk & 0x01) ? $v / 100 : $v;
    }

    private static function num($v): string
    {
        if (is_float($v) && floor($v) == $v && abs($v) < 1e15) {
            return (string)(int)$v;
        }
        return (string)$v;
    }

    // =================================================================
    // XLSX
    // =================================================================
    private static function readXlsx(string $path): array
    {
        if (!class_exists('ZipArchive')) {
            throw new RuntimeException('Ekstensi PHP zip tidak aktif, file .xlsx tidak bisa dibaca.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path) !== true) {
            throw new RuntimeException('File .xlsx rusak / tidak bisa dibuka.');
        }
        try {
            $ns = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
            $shared = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                $sx = simplexml_load_string($xml);
                foreach ($sx->children($ns)->si as $si) {
                    $shared[] = self::xlsxText($si, $ns);
                }
            }
            // sheet pertama dari workbook.xml + relasinya
            $sheetPath = 'xl/worksheets/sheet1.xml';
            $wbXml = $zip->getFromName('xl/workbook.xml');
            $relXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($wbXml !== false && $relXml !== false) {
                $wbx = simplexml_load_string($wbXml);
                $first = $wbx->children($ns)->sheets->sheet[0] ?? null;
                if ($first !== null) {
                    $rid = (string)$first->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
                    $rels = simplexml_load_string($relXml);
                    foreach ($rels->Relationship as $rel) {
                        if ((string)$rel['Id'] === $rid) {
                            $t = ltrim((string)$rel['Target'], '/');
                            $sheetPath = strpos($t, 'xl/') === 0 ? $t : 'xl/' . $t;
                        }
                    }
                }
            }
            $xml = $zip->getFromName($sheetPath);
            if ($xml === false) {
                throw new RuntimeException('Worksheet tidak ditemukan di file .xlsx.');
            }
            $sx = simplexml_load_string($xml);
            $rows = [];
            foreach ($sx->children($ns)->sheetData->row as $row) {
                foreach ($row->c as $c) {
                    $attr = $c->attributes();          // atribut tanpa namespace
                    $ref = (string)$attr['r'];
                    if (!preg_match('/^([A-Z]+)(\d+)$/', $ref, $m)) {
                        continue;
                    }
                    $col = 0;
                    foreach (str_split($m[1]) as $ch) {
                        $col = $col * 26 + (ord($ch) - 64);
                    }
                    $r = (int)$m[2] - 1;
                    $t = (string)$attr['t'];
                    if ($t === 's') {
                        $v = $shared[(int)$c->v] ?? '';
                    } elseif ($t === 'inlineStr') {
                        $v = self::xlsxText($c->is, $ns);
                    } elseif ($t === 'b') {
                        $v = ((string)$c->v) === '1' ? 'TRUE' : 'FALSE';
                    } else {
                        $v = (string)$c->v;
                        if ($t !== 'str' && is_numeric($v)) {
                            $v = self::num((float)$v);
                        }
                    }
                    $rows[$r][$col - 1] = $v;
                }
            }
            ksort($rows);
            return $rows;
        } finally {
            $zip->close();
        }
    }

    private static function xlsxText(SimpleXMLElement $node, string $ns): string
    {
        $n = $node->children($ns);
        if (isset($n->t)) {
            return (string)$n->t;
        }
        $s = '';
        foreach ($n->r as $run) {
            $s .= (string)$run->children($ns)->t;
        }
        return $s;
    }
}
