<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * A small QR code encoder (Phase 10, #64) for server-side codes such as the UPI payment code on invoice PDFs, where no
 * browser script can draw one. Byte mode, error correction level M, versions 1 to 10 (up to 213 bytes), the best of
 * the eight masks by the standard penalty rules (ISO/IEC 18004). Output: a module matrix or an SVG.
 */
final class QrCode
{
    /** Error correction M: per version, [blocks, total codewords, data codewords] groups. */
    private const BLOCKS = [
        1 => [[1, 26, 16]],
        2 => [[1, 44, 28]],
        3 => [[1, 70, 44]],
        4 => [[2, 50, 32]],
        5 => [[2, 67, 43]],
        6 => [[4, 43, 27]],
        7 => [[4, 49, 31]],
        8 => [[2, 60, 38], [2, 61, 39]],
        9 => [[3, 58, 36], [2, 59, 37]],
        10 => [[4, 69, 43], [1, 70, 44]],
    ];

    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** @var array<int, int> */
    private static array $exp = [];
    /** @var array<int, int> */
    private static array $log = [];

    /**
     * The modules of the code for $text: true is dark. Throws for text too long for version 10.
     *
     * @return list<list<bool>>
     */
    public static function matrix(string $text): array
    {
        $version = self::version(strlen($text));
        $codewords = self::codewords($text, $version);
        $size = 17 + 4 * $version;
        [$base, $reserved] = self::functionPatterns($version, $size);
        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; ++$mask) {
            $m = self::placeData($base, $reserved, $codewords, $mask, $size);
            self::formatBits($m, $mask, $size);
            if ($version >= 7) {
                self::versionBits($m, $version, $size);
            }
            $penalty = self::penalty($m, $size);
            if ($penalty < $bestPenalty) {
                $bestPenalty = $penalty;
                $best = $m;
            }
        }

        return $best;
    }

    /** An SVG of the code, $module px per module, with the 4-module quiet zone. */
    public static function svg(string $text, int $module = 4): string
    {
        $m = self::matrix($text);
        $size = count($m);
        $full = ($size + 8) * $module;
        $path = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M' . (($x + 4) * $module) . ' ' . (($y + 4) * $module) . 'h' . $module . 'v' . $module . 'h-' . $module . 'z';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $full . '" height="' . $full . '" viewBox="0 0 ' . $full . ' ' . $full . '" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#ffffff"/><path fill="#000000" d="' . $path . '"/></svg>';
    }

    private static function version(int $bytes): int
    {
        foreach (self::BLOCKS as $version => $groups) {
            $data = 0;
            foreach ($groups as [$count, , $dataPerBlock]) {
                $data += $count * $dataPerBlock;
            }
            // Mode (4 bits) and character count (8 bits up to version 9, 16 from 10).
            $header = 4 + ($version < 10 ? 8 : 16);
            if ($header + 8 * $bytes <= 8 * $data) {
                return $version;
            }
        }

        throw new \InvalidArgumentException('Text too long for a QR code.');
    }

    /** @return list<int> the final interleaved codewords */
    private static function codewords(string $text, int $version): array
    {
        $groups = self::BLOCKS[$version];
        $dataTotal = 0;
        foreach ($groups as [$count, , $d]) {
            $dataTotal += $count * $d;
        }
        $bits = '0100' . str_pad(decbin(strlen($text)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach (str_split($text) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $capacity = $dataTotal * 8;
        $bits .= str_repeat('0', min(4, $capacity - strlen($bits)));
        if (strlen($bits) % 8 !== 0) {
            $bits .= str_repeat('0', 8 - strlen($bits) % 8);
        }
        $data = array_map('bindec', str_split($bits, 8));
        for ($pad = 0; count($data) < $dataTotal; ++$pad) {
            $data[] = $pad % 2 === 0 ? 0xEC : 0x11;
        }

        $blocks = [];
        $ecBlocks = [];
        $offset = 0;
        foreach ($groups as [$count, $total, $dataPerBlock]) {
            for ($i = 0; $i < $count; ++$i) {
                $block = array_slice($data, $offset, $dataPerBlock);
                $offset += $dataPerBlock;
                $blocks[] = $block;
                $ecBlocks[] = self::reedSolomon($block, $total - $dataPerBlock);
            }
        }
        $out = [];
        $maxData = max(array_map('count', $blocks));
        for ($i = 0; $i < $maxData; ++$i) {
            foreach ($blocks as $block) {
                if (isset($block[$i])) {
                    $out[] = $block[$i];
                }
            }
        }
        $ecLength = count($ecBlocks[0]);
        for ($i = 0; $i < $ecLength; ++$i) {
            foreach ($ecBlocks as $ec) {
                $out[] = $ec[$i];
            }
        }

        return $out;
    }

    /** @return list<int> the $ecCount error correction codewords of $data */
    private static function reedSolomon(array $data, int $ecCount): array
    {
        self::tables();
        $generator = [1];
        for ($i = 0; $i < $ecCount; ++$i) {
            $next = array_fill(0, count($generator) + 1, 0);
            foreach ($generator as $j => $coefficient) {
                $next[$j] ^= $coefficient;
                $next[$j + 1] ^= self::multiply($coefficient, self::$exp[$i]);
            }
            $generator = $next;
        }
        $remainder = array_merge($data, array_fill(0, $ecCount, 0));
        $n = count($data);
        for ($i = 0; $i < $n; ++$i) {
            $factor = $remainder[$i];
            if ($factor === 0) {
                continue;
            }
            foreach ($generator as $j => $coefficient) {
                $remainder[$i + $j] ^= self::multiply($coefficient, $factor);
            }
        }

        return array_slice($remainder, $n);
    }

    private static function tables(): void
    {
        if (self::$exp !== []) {
            return;
        }
        $x = 1;
        for ($i = 0; $i < 255; ++$i) {
            self::$exp[$i] = $x;
            self::$log[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
        self::$exp[255] = self::$exp[0];
    }

    private static function multiply(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return self::$exp[(self::$log[$a] + self::$log[$b]) % 255];
    }

    /** @return array{0: list<list<bool>>, 1: list<list<bool>>} the fixed modules and which modules are reserved */
    private static function functionPatterns(int $version, int $size): array
    {
        $m = array_fill(0, $size, array_fill(0, $size, false));
        $r = array_fill(0, $size, array_fill(0, $size, false));
        $set = static function (int $x, int $y, bool $dark) use (&$m, &$r, $size): void {
            if ($x >= 0 && $y >= 0 && $x < $size && $y < $size) {
                $m[$y][$x] = $dark;
                $r[$y][$x] = true;
            }
        };
        // Finder patterns with their separators.
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$fx, $fy]) {
            for ($dy = -1; $dy <= 7; ++$dy) {
                for ($dx = -1; $dx <= 7; ++$dx) {
                    $inside = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                    $dark = $inside && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6 || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4));
                    $set($fx + $dx, $fy + $dy, $dark);
                }
            }
        }
        // Timing patterns.
        for ($i = 8; $i < $size - 8; ++$i) {
            $set($i, 6, $i % 2 === 0);
            $set(6, $i, $i % 2 === 0);
        }
        // Alignment patterns (not over the finders).
        $positions = self::ALIGN[$version];
        foreach ($positions as $ay) {
            foreach ($positions as $ax) {
                $last = $positions[count($positions) - 1];
                if (($ax === 6 && $ay === 6) || ($ax === 6 && $ay === $last) || ($ax === $last && $ay === 6)) {
                    continue; // over a finder pattern
                }
                for ($dy = -2; $dy <= 2; ++$dy) {
                    for ($dx = -2; $dx <= 2; ++$dx) {
                        $set($ax + $dx, $ay + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // The dark module and the reserved format areas.
        $set(8, 4 * $version + 9, true);
        for ($i = 0; $i < 9; ++$i) {
            if (!$r[8][$i]) {
                $set($i, 8, false);
            }
            if (!$r[$i][8]) {
                $set(8, $i, false);
            }
        }
        for ($i = 0; $i < 8; ++$i) {
            $set($size - 1 - $i, 8, false);
            if (!$r[$size - 1 - $i][8]) {
                $set(8, $size - 1 - $i, false);
            }
        }
        if ($version >= 7) {
            for ($i = 0; $i < 6; ++$i) {
                for ($j = 0; $j < 3; ++$j) {
                    $set($i, $size - 11 + $j, false);
                    $set($size - 11 + $j, $i, false);
                }
            }
        }

        return [$m, $r];
    }

    private static function placeData(array $m, array $reserved, array $codewords, int $mask, int $size): array
    {
        $bits = '';
        foreach ($codewords as $cw) {
            $bits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }
        $length = strlen($bits);
        $k = 0;
        $upward = true;
        for ($x = $size - 1; $x > 0; $x -= 2) {
            if ($x === 6) {
                --$x;
            }
            for ($i = 0; $i < $size; ++$i) {
                $y = $upward ? $size - 1 - $i : $i;
                for ($c = 0; $c < 2; ++$c) {
                    $xx = $x - $c;
                    if ($reserved[$y][$xx]) {
                        continue;
                    }
                    $dark = $k < $length && $bits[$k] === '1';
                    ++$k;
                    if (self::maskBit($mask, $xx, $y)) {
                        $dark = !$dark;
                    }
                    $m[$y][$xx] = $dark;
                }
            }
            $upward = !$upward;
        }

        return $m;
    }

    private static function maskBit(int $mask, int $x, int $y): bool
    {
        return match ($mask) {
            0 => ($x + $y) % 2 === 0,
            1 => $y % 2 === 0,
            2 => $x % 3 === 0,
            3 => ($x + $y) % 3 === 0,
            4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
            5 => ($x * $y) % 2 + ($x * $y) % 3 === 0,
            6 => (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0,
            default => (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0,
        };
    }

    /** The 15 format bits (level M = 00, the mask), BCH(15,5) and XOR 101010000010010, in both copies. */
    private static function formatBits(array &$m, int $mask, int $size): void
    {
        $data = (0b00 << 3) | $mask;
        $bits = $data << 10;
        for ($i = 14; $i >= 10; --$i) {
            if (($bits >> $i) & 1) {
                $bits ^= 0x537 << ($i - 10);
            }
        }
        $format = (($data << 10) | $bits) ^ 0x5412;
        for ($i = 0; $i < 15; ++$i) {
            $dark = (($format >> $i) & 1) === 1;
            // Around the top-left finder.
            if ($i < 6) {
                $m[$i][8] = $dark;
            } elseif ($i < 8) {
                $m[$i + 1][8] = $dark;
            } else {
                $m[$size - 15 + $i][8] = $dark;
            }
            // The second copy, below the top-right finder and beside the bottom-left one.
            if ($i < 8) {
                $m[8][$size - 1 - $i] = $dark;
            } elseif ($i < 9) {
                $m[8][15 - $i - 1 + 1] = $dark;
            } else {
                $m[8][15 - $i - 1] = $dark;
            }
        }
    }

    /** The 18 version bits (version 7 on), BCH(18,6). */
    private static function versionBits(array &$m, int $version, int $size): void
    {
        $bits = $version << 12;
        for ($i = 17; $i >= 12; --$i) {
            if (($bits >> $i) & 1) {
                $bits ^= 0x1F25 << ($i - 12);
            }
        }
        $value = ($version << 12) | $bits;
        for ($i = 0; $i < 18; ++$i) {
            $dark = (($value >> $i) & 1) === 1;
            $a = intdiv($i, 3);
            $b = $i % 3 + $size - 11;
            $m[$b][$a] = $dark;
            $m[$a][$b] = $dark;
        }
    }

    private static function penalty(array $m, int $size): int
    {
        $penalty = 0;
        // Rule 1: runs of five or more in a row or column.
        for ($y = 0; $y < $size; ++$y) {
            foreach ([0, 1] as $axis) {
                $run = 1;
                for ($x = 1; $x < $size; ++$x) {
                    $prev = $axis === 0 ? $m[$y][$x - 1] : $m[$x - 1][$y];
                    $cur = $axis === 0 ? $m[$y][$x] : $m[$x][$y];
                    if ($cur === $prev) {
                        ++$run;
                    } else {
                        if ($run >= 5) {
                            $penalty += $run - 2;
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $penalty += $run - 2;
                }
            }
        }
        // Rule 2: 2x2 blocks of one colour.
        for ($y = 0; $y < $size - 1; ++$y) {
            for ($x = 0; $x < $size - 1; ++$x) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $penalty += 3;
                }
            }
        }
        // Rule 3: finder-like patterns 1:1:3:1:1 with four light modules on a side.
        $patterns = [[true, false, true, true, true, false, true, false, false, false, false], [false, false, false, false, true, false, true, true, true, false, true]];
        for ($y = 0; $y < $size; ++$y) {
            for ($x = 0; $x <= $size - 11; ++$x) {
                foreach ($patterns as $pattern) {
                    $row = true;
                    $col = true;
                    for ($k = 0; $k < 11; ++$k) {
                        $row = $row && $m[$y][$x + $k] === $pattern[$k];
                        $col = $col && $m[$x + $k][$y] === $pattern[$k];
                    }
                    $penalty += ($row ? 40 : 0) + ($col ? 40 : 0);
                }
            }
        }
        // Rule 4: the share of dark modules away from half.
        $dark = 0;
        foreach ($m as $row) {
            $dark += count(array_filter($row));
        }
        $penalty += intdiv(abs(intdiv($dark * 100, $size * $size) - 50), 5) * 10;

        return $penalty;
    }
}
