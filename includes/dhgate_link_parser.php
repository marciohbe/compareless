<?php
/**
 * MrHub Compara — includes/dhgate_link_parser.php
 * Pure-PHP parser for DHgate affiliate link export files:
 *  - Binary OLE2 / BIFF8 (.xls) — even when uploaded with a .csv extension
 *  - Standard delimited text CSV (UTF-8 / BOM, comma, semicolon, or tab)
 *
 * Zero external dependencies, zero shell_exec.
 */
declare(strict_types=1);

/**
 * Parse a DHgate affiliate link export file into normalized row arrays.
 *
 * @return array{format: string, headers: array<int, string>, rows: array<int, array<string, mixed>>}
 */
function parseDhgateAffiliateFile(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Uploaded file is not readable.');
    }
    $raw = file_get_contents($path);
    if ($raw === false || $raw === '') {
        throw new RuntimeException('Uploaded file is empty.');
    }

    // Detect OLE2 Compound File Binary magic header (Excel 97-2003 .xls)
    if (strlen($raw) >= 512 && substr($raw, 0, 8) === "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1") {
        $parsed = parseDhgateOle2Xls($raw);
        $parsed['format'] = 'xls_biff8';
        return $parsed;
    }

    // Reject ZIP/XLSX for clarity (DHgate exports .xls or CSV)
    if (strlen($raw) >= 4 && substr($raw, 0, 4) === "PK\x03\x04") {
        throw new RuntimeException('XLSX (ZIP) format is not supported yet; upload the original DHgate .xls export or a UTF-8 CSV.');
    }

    $parsed = parseDhgateCsvText($raw);
    $parsed['format'] = 'csv';
    return $parsed;
}

/**
 * Extract the Workbook stream from an OLE2 Compound File Binary container.
 */
function extractOle2Stream(string $data, string $targetName): string
{
    $len = strlen($data);
    $secShift = unpack('v', $data, 30)[1];
    if ($secShift < 7 || $secShift > 16) {
        throw new RuntimeException('Invalid OLE2 sector shift.');
    }
    $secSize = 1 << $secShift;
    $numFatSecs = unpack('V', $data, 44)[1];
    $dirStart = unpack('V', $data, 48)[1];
    $difatStart = unpack('V', $data, 68)[1];
    $numDifatSecs = unpack('V', $data, 72)[1];

    $secOff = static fn(int $sec): int => 512 + $sec * $secSize;

    // Collect DIFAT entries (109 inline in header)
    $difat = array_values(unpack('V109', $data, 76));
    $dsec = $difatStart;
    $seenD = [];
    for ($i = 0; $i < $numDifatSecs; $i++) {
        if ($dsec >= 0xFFFFFFFC || isset($seenD[$dsec])) {
            break;
        }
        $seenD[$dsec] = true;
        $off = $secOff($dsec);
        if ($off + $secSize > $len) {
            throw new RuntimeException('Truncated OLE2 DIFAT sector.');
        }
        $count = intdiv($secSize, 4);
        $vals = array_values(unpack('V' . $count, $data, $off));
        $dsec = array_pop($vals);
        foreach ($vals as $v) {
            $difat[] = $v;
        }
    }

    // Build FAT table
    $fat = [];
    $fatCount = min($numFatSecs, count($difat));
    $intsPerSec = intdiv($secSize, 4);
    for ($i = 0; $i < $fatCount; $i++) {
        $s = $difat[$i];
        if ($s >= 0xFFFFFFFC) {
            continue;
        }
        $off = $secOff($s);
        if ($off + $secSize > $len) {
            throw new RuntimeException('Truncated OLE2 FAT sector.');
        }
        $vals = array_values(unpack('V' . $intsPerSec, $data, $off));
        foreach ($vals as $v) {
            $fat[] = $v;
        }
    }

    $readChain = static function (int $start) use ($data, $len, $secSize, $secOff, $fat): string {
        $out = '';
        $cur = $start;
        $seen = [];
        $fatLen = count($fat);
        while ($cur < 0xFFFFFFFC && !isset($seen[$cur])) {
            $seen[$cur] = true;
            $off = $secOff($cur);
            if ($off < 0 || $off + $secSize > $len) {
                break;
            }
            $out .= substr($data, $off, $secSize);
            if ($cur >= $fatLen) {
                break;
            }
            $cur = $fat[$cur];
        }
        return $out;
    };

    $dirBytes = $readChain($dirStart);
    $dirLen = strlen($dirBytes);
    $targetLower = strtolower($targetName);
    for ($pos = 0; $pos + 128 <= $dirLen; $pos += 128) {
        $nameLen = unpack('v', $dirBytes, $pos + 64)[1];
        if ($nameLen < 2 || $nameLen > 64) {
            continue;
        }
        $nameUtf16 = substr($dirBytes, $pos, $nameLen - 2);
        $name = mb_convert_encoding($nameUtf16, 'UTF-8', 'UTF-16LE');
        if (strtolower($name) === $targetLower) {
            $startSec = unpack('V', $dirBytes, $pos + 116)[1];
            $streamSize = unpack('V', $dirBytes, $pos + 120)[1];
            $stream = $readChain($startSec);
            return substr($stream, 0, $streamSize);
        }
    }

    throw new RuntimeException("OLE2 stream '{$targetName}' not found.");
}

function decodeBiff8Rk(int $rk): float
{
    $isMul100 = ($rk & 1) !== 0;
    $isInt = ($rk & 2) !== 0;
    if ($isInt) {
        // Signed 32-bit shift right by 2
        $signed = unpack('l', pack('V', $rk))[1];
        $res = (float) ($signed >> 2);
    } else {
        $rawDouble = pack('VV', 0, $rk & 0xFFFFFFFC);
        $res = unpack('e', $rawDouble)[1]; // IEEE 754 little-endian double
    }
    return $isMul100 ? ($res / 100.0) : $res;
}

/**
 * Parse BIFF8 Workbook stream (first worksheet only) into header-keyed rows.
 *
 * @return array{headers: array<int, string>, rows: array<int, array<string, mixed>>}
 */
function parseDhgateOle2Xls(string $raw): array
{
    $wb = extractOle2Stream($raw, 'Workbook');
    $wbLen = strlen($wb);

    $records = [];
    $pos = 0;
    while ($pos + 4 <= $wbLen) {
        $hdr = unpack('vid/vlen', $wb, $pos);
        $pos += 4;
        $rlen = $hdr['len'];
        if ($pos + $rlen > $wbLen) {
            break;
        }
        $records[] = [$hdr['id'], substr($wb, $pos, $rlen)];
        $pos += $rlen;
    }

    // 1. Parse SST (0x00FC) + consecutive CONTINUE (0x003C)
    $sst = [];
    $recCount = count($records);
    for ($i = 0; $i < $recCount; $i++) {
        if ($records[$i][0] !== 0x00FC) {
            continue;
        }
        $chunks = [$records[$i][1]];
        $j = $i + 1;
        while ($j < $recCount && $records[$j][0] === 0x003C) {
            $chunks[] = $records[$j][1];
            $j++;
        }
        $chunkCount = count($chunks);
        $cidx = 0;
        $cpos = 0;

        $readBytes = static function (int $n) use (&$chunks, $chunkCount, &$cidx, &$cpos): string {
            $out = '';
            while ($n > 0) {
                if ($cidx >= $chunkCount) {
                    throw new RuntimeException('Unexpected end of BIFF8 SST stream.');
                }
                $clen = strlen($chunks[$cidx]);
                $avail = $clen - $cpos;
                if ($avail <= 0) {
                    $cidx++;
                    $cpos = 0;
                    continue;
                }
                $take = min($n, $avail);
                $out .= substr($chunks[$cidx], $cpos, $take);
                $cpos += $take;
                $n -= $take;
                if ($cpos >= $clen) {
                    $cidx++;
                    $cpos = 0;
                }
            }
            return $out;
        };

        $readChars = static function (int $charCount, bool $is16bit) use (&$chunks, $chunkCount, &$cidx, &$cpos): string {
            $out = '';
            $rem = $charCount;
            while ($rem > 0) {
                if ($cidx >= $chunkCount) {
                    throw new RuntimeException('Unexpected end of BIFF8 SST string.');
                }
                $clen = strlen($chunks[$cidx]);
                if ($cpos >= $clen) {
                    $cidx++;
                    $cpos = 0;
                    if ($cidx >= $chunkCount) {
                        throw new RuntimeException('Missing BIFF8 SST CONTINUE record.');
                    }
                    // First byte of CONTINUE when splitting a string is grbit!
                    $grbitCont = ord($chunks[$cidx][0]);
                    $cpos = 1;
                    $is16bit = ($grbitCont & 0x01) !== 0;
                    $clen = strlen($chunks[$cidx]);
                }
                $bpc = $is16bit ? 2 : 1;
                $availBytes = $clen - $cpos;
                $takeChars = min($rem, intdiv($availBytes, $bpc));
                if ($takeChars <= 0) {
                    throw new RuntimeException('Misaligned BIFF8 SST string boundary.');
                }
                $seg = substr($chunks[$cidx], $cpos, $takeChars * $bpc);
                $cpos += $takeChars * $bpc;
                $rem -= $takeChars;
                if ($is16bit) {
                    $out .= mb_convert_encoding($seg, 'UTF-8', 'UTF-16LE');
                } else {
                    $out .= mb_convert_encoding($seg, 'UTF-8', 'ISO-8859-1');
                }
            }
            return $out;
        };

        $sstHdr = unpack('Vtotal/Vunique', $readBytes(8));
        $uniqueCount = $sstHdr['unique'];
        for ($s = 0; $s < $uniqueCount; $s++) {
            $cch = unpack('v', $readBytes(2))[1];
            $flags = ord($readBytes(1));
            $is16bit = ($flags & 0x01) !== 0;
            $hasExt = ($flags & 0x04) !== 0;
            $hasRich = ($flags & 0x08) !== 0;
            $rtRuns = $hasRich ? unpack('v', $readBytes(2))[1] : 0;
            $extSz = $hasExt ? unpack('V', $readBytes(4))[1] : 0;
            $str = $readChars($cch, $is16bit);
            if ($rtRuns > 0) {
                $readBytes(4 * $rtRuns);
            }
            if ($extSz > 0) {
                $readBytes($extSz);
            }
            $sst[] = $str;
        }
        $i = $j - 1;
    }

    // 2. Parse cells from the first worksheet (BOF dt=0x0010)
    $inSheet = false;
    $sheetParsed = false;
    $cells = [];
    $maxRow = -1;
    $maxCol = -1;

    foreach ($records as [$rid, $rdata]) {
        if ($sheetParsed) {
            break;
        }
        if ($rid === 0x0809 && strlen($rdata) >= 4) { // BOF
            $dt = unpack('v', $rdata, 2)[1];
            if ($dt === 0x0010) {
                $inSheet = true;
            }
            continue;
        }
        if (!$inSheet) {
            continue;
        }
        if ($rid === 0x000A) { // EOF
            $sheetParsed = true;
            break;
        }
        $rlen = strlen($rdata);
        if ($rid === 0x00FD && $rlen >= 10) { // LABELSST
            $u = unpack('vr/vc/vxf/Vidx', $rdata);
            $val = $sst[$u['idx']] ?? '';
            $cells[$u['r']][$u['c']] = $val;
            if ($u['r'] > $maxRow) { $maxRow = $u['r']; }
            if ($u['c'] > $maxCol) { $maxCol = $u['c']; }
        } elseif ($rid === 0x0204 && $rlen >= 9) { // LABEL
            $u = unpack('vr/vc/vxf/vcch', $rdata);
            $flags = ord($rdata[8]);
            $is16 = ($flags & 1) !== 0;
            $strBytes = substr($rdata, 9, $u['cch'] * ($is16 ? 2 : 1));
            $val = $is16 ? mb_convert_encoding($strBytes, 'UTF-8', 'UTF-16LE') : mb_convert_encoding($strBytes, 'UTF-8', 'ISO-8859-1');
            $cells[$u['r']][$u['c']] = $val;
            if ($u['r'] > $maxRow) { $maxRow = $u['r']; }
            if ($u['c'] > $maxCol) { $maxCol = $u['c']; }
        } elseif ($rid === 0x0203 && $rlen >= 14) { // NUMBER
            $u = unpack('vr/vc/vxf', $rdata);
            $val = unpack('e', $rdata, 6)[1];
            $cells[$u['r']][$u['c']] = $val;
            if ($u['r'] > $maxRow) { $maxRow = $u['r']; }
            if ($u['c'] > $maxCol) { $maxCol = $u['c']; }
        } elseif ($rid === 0x027E && $rlen >= 10) { // RK
            $u = unpack('vr/vc/vxf/Vrk', $rdata);
            $cells[$u['r']][$u['c']] = decodeBiff8Rk($u['rk']);
            if ($u['r'] > $maxRow) { $maxRow = $u['r']; }
            if ($u['c'] > $maxCol) { $maxCol = $u['c']; }
        } elseif ($rid === 0x00BD && $rlen >= 12) { // MULRK
            $r = unpack('v', $rdata, 0)[1];
            $firstC = unpack('v', $rdata, 2)[1];
            $lastC = unpack('v', $rdata, $rlen - 2)[1];
            $n = $lastC - $firstC + 1;
            for ($k = 0; $k < $n; $k++) {
                $rkOff = 4 + $k * 6 + 2;
                if ($rkOff + 4 > $rlen - 2) {
                    break;
                }
                $rk = unpack('V', $rdata, $rkOff)[1];
                $c = $firstC + $k;
                $cells[$r][$c] = decodeBiff8Rk($rk);
                if ($r > $maxRow) { $maxRow = $r; }
                if ($c > $maxCol) { $maxCol = $c; }
            }
        }
    }

    if ($maxRow < 1 || $maxCol < 0) {
        throw new RuntimeException('No data rows found in XLS worksheet.');
    }

    $headers = [];
    for ($c = 0; $c <= $maxCol; $c++) {
        $headers[$c] = trim((string) ($cells[0][$c] ?? "col_{$c}"));
    }

    $rows = [];
    for ($r = 1; $r <= $maxRow; $r++) {
        if (!isset($cells[$r])) {
            continue;
        }
        $row = [];
        $hasValue = false;
        for ($c = 0; $c <= $maxCol; $c++) {
            $v = $cells[$r][$c] ?? '';
            if (is_string($v) && trim($v) !== '') {
                $hasValue = true;
            } elseif (is_numeric($v)) {
                $hasValue = true;
            }
            $row[$headers[$c]] = $v;
        }
        if ($hasValue) {
            $rows[] = $row;
        }
    }

    return ['headers' => $headers, 'rows' => $rows];
}

/**
 * Parse standard UTF-8 CSV/TSV/semicolon text into header-keyed rows.
 *
 * @return array{headers: array<int, string>, rows: array<int, array<string, mixed>>}
 */
function parseDhgateCsvText(string $raw): array
{
    // Strip UTF-8 BOM if present
    if (str_starts_with($raw, "\xEF\xBB\xBF")) {
        $raw = substr($raw, 3);
    }

    $firstNl = strpos($raw, "\n");
    $firstLine = $firstNl !== false ? substr($raw, 0, $firstNl) : $raw;
    $delimiter = ',';
    if (substr_count($firstLine, "\t") > substr_count($firstLine, ',')) {
        $delimiter = "\t";
    } elseif (substr_count($firstLine, ';') > substr_count($firstLine, ',')) {
        $delimiter = ';';
    }

    $fp = fopen('php://temp', 'r+');
    fwrite($fp, $raw);
    rewind($fp);

    $headers = fgetcsv($fp, 0, $delimiter, '"', '');
    if (!is_array($headers) || $headers === []) {
        fclose($fp);
        throw new RuntimeException('CSV header row is missing.');
    }
    $headers = array_map(static fn($h): string => trim((string) $h), $headers);

    $rows = [];
    while (($cols = fgetcsv($fp, 0, $delimiter, '"', '')) !== false) {
        if ($cols === [null] || $cols === []) {
            continue;
        }
        $row = [];
        $hasValue = false;
        foreach ($headers as $idx => $name) {
            $v = trim((string) ($cols[$idx] ?? ''));
            if ($v !== '') {
                $hasValue = true;
            }
            $row[$name] = $v;
        }
        if ($hasValue) {
            $rows[] = $row;
        }
    }
    fclose($fp);

    if ($rows === []) {
        throw new RuntimeException('No data rows found in CSV file.');
    }

    return ['headers' => $headers, 'rows' => $rows];
}
