<?php
declare(strict_types=1);

namespace FleetHub\Services;

/**
 * Pure-PHP QR Code (Byte mode, ECC Level L, Versions 1-10) SVG renderer.
 * Zero external dependencies so QR pairing works offline on localhost too.
 */
class QrSvgEncoder
{
    private const CAPACITY_L = [
        1 => 17, 2 => 32, 3 => 53, 4 => 78, 5 => 106,
        6 => 134, 7 => 154, 8 => 192, 9 => 230, 10 => 271,
    ];

    // [totalCodewords, ecCodewordsPerBlock, numBlocksGroup1, dataCwGroup1, numBlocksGroup2, dataCwGroup2]
    private const EC_TABLE_L = [
        1  => [26,  7,  1, 19, 0,  0],
        2  => [44,  10, 1, 34, 0,  0],
        3  => [70,  15, 1, 55, 0,  0],
        4  => [100, 20, 1, 80, 0,  0],
        5  => [134, 26, 1, 108, 0, 0],
        6  => [172, 18, 2, 68, 0,  0],
        7  => [196, 20, 2, 78, 0,  0],
        8  => [242, 24, 2, 97, 0,  0],
        9  => [292, 30, 2, 116, 0, 0],
        10 => [346, 18, 2, 68, 2, 69],
    ];

    private const ALIGN_POS = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    private const FORMAT_INFO_L = [
        0 => 0x77C4, 1 => 0x72F3, 2 => 0x7DAA, 3 => 0x789D,
        4 => 0x662F, 5 => 0x6318, 6 => 0x6C41, 7 => 0x6976,
    ];

    private const VERSION_INFO = [
        7 => 0x07C94, 8 => 0x085BC, 9 => 0x09A99, 10 => 0x0A4D3,
    ];

    public static function renderSvg(string $text, int $size = 220): string
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $ver = 1;
        while ($ver <= 10 && self::CAPACITY_L[$ver] < $len) {
            $ver++;
        }
        if ($ver > 10) {
            $bytes = array_slice($bytes, 0, self::CAPACITY_L[10]);
            $len = count($bytes);
            $ver = 10;
        }

        $ec = self::EC_TABLE_L[$ver];
        $totalDataCw = ($ec[2] * $ec[3]) + ($ec[4] * $ec[5]);
        $bits = [];
        self::pushBits($bits, 0b0100, 4); // Byte mode
        self::pushBits($bits, $len, $ver <= 9 ? 8 : 16);
        foreach ($bytes as $b) {
            self::pushBits($bits, $b, 8);
        }
        $maxBits = $totalDataCw * 8;
        self::pushBits($bits, 0, min(4, $maxBits - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $dataCw = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $v = 0;
            for ($j = 0; $j < 8; $j++) {
                $v = ($v << 1) | $bits[$i + $j];
            }
            $dataCw[] = $v;
        }
        $pad = [0xEC, 0x11];
        $pIdx = 0;
        while (count($dataCw) < $totalDataCw) {
            $dataCw[] = $pad[$pIdx % 2];
            $pIdx++;
        }

        // Split blocks & compute RS ECC
        $blocks = [];
        $ecBlocks = [];
        $offset = 0;
        for ($b = 0; $b < $ec[2]; $b++) {
            $blk = array_slice($dataCw, $offset, $ec[3]);
            $offset += $ec[3];
            $blocks[] = $blk;
            $ecBlocks[] = self::rsEncode($blk, $ec[1]);
        }
        for ($b = 0; $b < $ec[4]; $b++) {
            $blk = array_slice($dataCw, $offset, $ec[5]);
            $offset += $ec[5];
            $blocks[] = $blk;
            $ecBlocks[] = self::rsEncode($blk, $ec[1]);
        }

        $codewords = [];
        $maxDataLen = max($ec[3], $ec[5]);
        for ($i = 0; $i < $maxDataLen; $i++) {
            foreach ($blocks as $blk) {
                if (isset($blk[$i])) $codewords[] = $blk[$i];
            }
        }
        for ($i = 0; $i < $ec[1]; $i++) {
            foreach ($ecBlocks as $eb) {
                $codewords[] = $eb[$i];
            }
        }

        $n = 17 + ($ver * 4);
        $grid = array_fill(0, $n, array_fill(0, $n, null));
        self::placeFinder($grid, 0, 0);
        self::placeFinder($grid, $n - 7, 0);
        self::placeFinder($grid, 0, $n - 7);
        self::placeSeparators($grid, $n);
        self::placeAlignments($grid, $ver);
        self::placeTiming($grid, $n);
        $grid[$n - 8][8] = 1; // Dark module
        self::reserveFormat($grid, $n, $ver);
        self::placeData($grid, $n, $codewords);

        // Apply Mask 0 ((r + c) % 2 == 0) and write format/version info
        $mask = 0;
        $masked = $grid;
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if (self::isDataCell($grid, $r, $c, $n, $ver) && (($r + $c) % 2 === 0)) {
                    $masked[$r][$c] = $grid[$r][$c] ? 0 : 1;
                }
            }
        }
        self::writeFormat($masked, $n, $mask);
        if ($ver >= 7) {
            self::writeVersion($masked, $n, $ver);
        }

        $quiet = 2;
        $dim = $n + ($quiet * 2);
        $rects = '';
        for ($r = 0; $r < $n; $r++) {
            for ($c = 0; $c < $n; $c++) {
                if (!empty($masked[$r][$c])) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $rects .= "<rect x=\"{$x}\" y=\"{$y}\" width=\"1\" height=\"1\"/>";
                }
            }
        }

        return "<svg xmlns=\"http://www.w3.org/2000/svg\" viewBox=\"0 0 {$dim} {$dim}\" width=\"{$size}\" height=\"{$size}\" shape-rendering=\"crispEdges\" role=\"img\" aria-label=\"SpectraOps Pairing QR Code\">"
            . "<rect width=\"{$dim}\" height=\"{$dim}\" fill=\"#FFFFFF\"/>"
            . "<g fill=\"#0A0E14\">{$rects}</g></svg>";
    }

    private static function pushBits(array &$bits, int $val, int $len): void
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    private static function rsEncode(array $data, int $ecLen): array
    {
        static $exp = null, $log = null;
        if ($exp === null) {
            $exp = array_fill(0, 512, 0);
            $log = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $log[$x] = $i;
                $x <<= 1;
                if ($x & 0x100) $x ^= 0x11D;
            }
            for ($i = 255; $i < 512; $i++) {
                $exp[$i] = $exp[$i - 255];
            }
        }
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $next = array_fill(0, count($gen) + 1, 0);
            $factor = $exp[$i];
            foreach ($gen as $j => $g) {
                $next[$j] ^= $g;
                $next[$j + 1] ^= $g === 0 ? 0 : $exp[$log[$g] + $i];
            }
            $gen = $next;
        }
        $res = array_merge($data, array_fill(0, $ecLen, 0));
        for ($i = 0; $i < count($data); $i++) {
            $coef = $res[$i];
            if ($coef !== 0) {
                for ($j = 0; $j < count($gen); $j++) {
                    $res[$i + $j] ^= $gen[$j] === 0 ? 0 : $exp[$log[$gen[$j]] + $log[$coef]];
                }
            }
        }
        return array_slice($res, count($data));
    }

    private static function placeFinder(array &$g, int $r0, int $c0): void
    {
        for ($r = 0; $r < 7; $r++) {
            for ($c = 0; $c < 7; $c++) {
                $dark = ($r === 0 || $r === 6 || $c === 0 || $c === 6 || ($r >= 2 && $r <= 4 && $c >= 2 && $c <= 4)) ? 1 : 0;
                $g[$r0 + $r][$c0 + $c] = $dark;
            }
        }
    }

    private static function placeSeparators(array &$g, int $n): void
    {
        for ($i = 0; $i < 8; $i++) {
            $g[7][$i] = 0; $g[$i][7] = 0;
            $g[7][$n - 1 - $i] = 0; $g[$i][$n - 8] = 0;
            $g[$n - 8][$i] = 0; $g[$n - 1 - $i][7] = 0;
        }
    }

    private static function placeAlignments(array &$g, int $ver): void
    {
        $pos = self::ALIGN_POS[$ver] ?? [];
        foreach ($pos as $r0) {
            foreach ($pos as $c0) {
                if ($g[$r0][$c0] !== null) continue;
                for ($r = -2; $r <= 2; $r++) {
                    for ($c = -2; $c <= 2; $c++) {
                        $g[$r0 + $r][$c0 + $c] = (abs($r) === 2 || abs($c) === 2 || ($r === 0 && $c === 0)) ? 1 : 0;
                    }
                }
            }
        }
    }

    private static function placeTiming(array &$g, int $n): void
    {
        for ($i = 8; $i < $n - 8; $i++) {
            if ($g[6][$i] === null) $g[6][$i] = ($i % 2 === 0) ? 1 : 0;
            if ($g[$i][6] === null) $g[$i][6] = ($i % 2 === 0) ? 1 : 0;
        }
    }

    private static function reserveFormat(array &$g, int $n, int $ver): void
    {
        for ($i = 0; $i < 9; $i++) {
            if ($g[8][$i] === null) $g[8][$i] = 0;
            if ($g[$i][8] === null) $g[$i][8] = 0;
        }
        for ($i = 0; $i < 8; $i++) {
            if ($g[8][$n - 1 - $i] === null) $g[8][$n - 1 - $i] = 0;
            if ($g[$n - 1 - $i][8] === null) $g[$n - 1 - $i][8] = 0;
        }
        if ($ver >= 7) {
            for ($r = 0; $r < 6; $r++) {
                for ($c = 0; $c < 3; $c++) {
                    $g[$r][$n - 11 + $c] = 0;
                    $g[$n - 11 + $c][$r] = 0;
                }
            }
        }
    }

    private static function isDataCell(array $g, int $r, int $c, int $n, int $ver): bool
    {
        if ($r === 6 || $c === 6) return false;
        if ($r <= 8 && $c <= 8) return false;
        if ($r <= 8 && $c >= $n - 8) return false;
        if ($r >= $n - 8 && $c <= 8) return false;
        foreach (self::ALIGN_POS[$ver] ?? [] as $ar) {
            foreach (self::ALIGN_POS[$ver] ?? [] as $ac) {
                if (($ar <= 8 && $ac <= 8) || ($ar <= 8 && $ac >= $n - 8) || ($ar >= $n - 8 && $ac <= 8)) continue;
                if (abs($r - $ar) <= 2 && abs($c - $ac) <= 2) return false;
            }
        }
        if ($ver >= 7 && (($r < 6 && $c >= $n - 11) || ($c < 6 && $r >= $n - 11))) return false;
        return true;
    }

    private static function placeData(array &$g, int $n, array $codewords): void
    {
        $bits = [];
        foreach ($codewords as $cw) {
            self::pushBits($bits, $cw, 8);
        }
        $idx = 0;
        $up = true;
        for ($col = $n - 1; $col > 0; $col -= 2) {
            if ($col === 6) $col--;
            for ($i = 0; $i < $n; $i++) {
                $r = $up ? ($n - 1 - $i) : $i;
                foreach ([$col, $col - 1] as $c) {
                    if ($g[$r][$c] === null) {
                        $g[$r][$c] = $bits[$idx++] ?? 0;
                    }
                }
            }
            $up = !$up;
        }
    }

    private static function writeFormat(array &$g, int $n, int $mask): void
    {
        $info = self::FORMAT_INFO_L[$mask];
        for ($i = 0; $i < 15; $i++) {
            $bit = ($info >> $i) & 1;
            if ($i < 6) $g[$i][8] = $bit;
            elseif ($i < 8) $g[$i + 1][8] = $bit;
            else $g[$n - 15 + $i][8] = $bit;

            if ($i < 8) $g[8][$n - 1 - $i] = $bit;
            elseif ($i < 9) $g[8][7] = $bit;
            else $g[8][14 - $i] = $bit;
        }
    }

    private static function writeVersion(array &$g, int $n, int $ver): void
    {
        $info = self::VERSION_INFO[$ver] ?? 0;
        for ($i = 0; $i < 18; $i++) {
            $bit = ($info >> $i) & 1;
            $r = intdiv($i, 3);
            $c = $n - 11 + ($i % 3);
            $g[$r][$c] = $bit;
            $g[$c][$r] = $bit;
        }
    }
}
