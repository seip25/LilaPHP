<?php

declare(strict_types=1);

namespace Core;

/**
 * Pure PHP QR Code encoder (ISO/IEC 18004, byte mode, versions 1-40), no extensions needed.
 * Port of Project Nayuki's reference algorithm (MIT).
 *
 *   echo Qr::svg(Otp::provisioningUri($secret, $email));   // inline SVG for pages
 *   echo Qr::terminal($uri);                                 // half-block text for the CLI
 *   $rows = Qr::matrix('hello');                             // bool[][] (true = dark)
 *
 * Error correction: L (7%), M (15%, default), Q (25%), H (30%).
 *
 * @link https://seip25.github.io/LilaPHP/components.html#qr
 */
final class Qr
{
    private const ECC_CODEWORDS_PER_BLOCK = [
        'L' => [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        'M' => [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        'Q' => [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        'H' => [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
    ];

    private const NUM_ERROR_CORRECTION_BLOCKS = [
        'L' => [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        'M' => [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        'Q' => [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        'H' => [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81],
    ];

    private const FORMAT_BITS = ['L' => 1, 'M' => 0, 'Q' => 3, 'H' => 2];

    private int $version;
    private int $size;
    private string $ecl;
    /** @var array<int, array<int, bool>> */
    private array $modules = [];
    /** @var array<int, array<int, bool>> */
    private array $isFunction = [];

    /**
     * Module matrix, rows of booleans (true = dark), without quiet zone.
     *
     * @param string $data Text or URL.
     * @param string $ecl Error correction: L, M, Q or H.
     * @return array<int, array<int, bool>> Rows of modules: true = dark.
     *
     * @link https://seip25.github.io/LilaPHP/components.html#qr
     */
    public static function matrix(string $data, string $ecl = 'M'): array
    {
        return (new self($data, $ecl))->modules;
    }

    /**
     * Inline SVG. Options: size (px, default 200), border (quiet zone modules, default 4),
     * ecl (L|M|Q|H), class, label (aria-label), dark / light colors.
     *
     * @param string $data Text or URL.
     * @param array<string, mixed> $o Options: size, border, ecl, class, label, dark, light.
     * @return string
     *
     * @example
     * ```php
     * echo Qr::svg('https://ejemplo.com', ['size' => 200]);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#qr
     */
    public static function svg(string $data, array $o = []): string
    {
        $rows = self::matrix($data, (string) ($o['ecl'] ?? 'M'));
        $border = max(0, (int) ($o['border'] ?? 4));
        $n = count($rows) + $border * 2;
        $size = (int) ($o['size'] ?? 200);
        $path = '';
        foreach ($rows as $y => $row) {
            foreach ($row as $x => $dark) {
                if ($dark) {
                    $path .= 'M' . ($x + $border) . ',' . ($y + $border) . 'h1v1h-1z';
                }
            }
        }
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $label = (string) ($o['label'] ?? 'QR');
        $class = trim('qr ' . (string) ($o['class'] ?? ''));

        return '<svg xmlns="http://www.w3.org/2000/svg" class="' . $esc($class) . '" viewBox="0 0 ' . $n . ' ' . $n . '"'
            . ' width="' . $size . '" height="' . $size . '" role="img" aria-label="' . $esc($label) . '" shape-rendering="crispEdges">'
            . '<rect width="' . $n . '" height="' . $n . '" fill="' . $esc($o['light'] ?? '#ffffff') . '"/>'
            . '<path fill="' . $esc($o['dark'] ?? '#000000') . '" d="' . $path . '"/></svg>';
    }

    /**
     * Text rendering for terminals: two module rows per line with half blocks, black on white
     * (ANSI colors, so it scans the same on dark and light terminals). $ansi = false prints plain blocks.
     *
     * @param string $data Text or URL.
     * @param string $ecl Error correction: L, M, Q or H.
     * @param bool $ansi Uses ANSI colors, for dark terminals.
     * @return string
     *
     * @example
     * ```php
     * echo Qr::terminal($uri);
     * ```
     *
     * @link https://seip25.github.io/LilaPHP/components.html#qr
     */
    public static function terminal(string $data, string $ecl = 'L', bool $ansi = true): string
    {
        $rows = self::matrix($data, $ecl);
        $border = 2;
        $n = count($rows);
        $at = static fn (int $x, int $y): bool => $x >= 0 && $y >= 0 && $x < $n && $y < $n && $rows[$y][$x];
        $out = '';
        for ($y = -$border; $y < $n + $border; $y += 2) {
            $line = '';
            for ($x = -$border; $x < $n + $border; $x++) {
                $top = $at($x, $y);
                $bottom = $at($x, $y + 1);
                $line .= $top && $bottom ? '█' : ($top ? '▀' : ($bottom ? '▄' : ' '));
            }
            $out .= ($ansi ? "\033[30;47m" . $line . "\033[0m" : $line) . "\n";
        }
        return $out;
    }

    /**
     * Encodes the data in the smallest version that fits.
     *
     * @param string $data Text or URL.
     * @param string $ecl Error correction: L, M, Q or H.
     */
    private function __construct(string $data, string $ecl)
    {
        $ecl = strtoupper($ecl);
        if (!isset(self::FORMAT_BITS[$ecl])) {
            throw new \InvalidArgumentException("Invalid QR error correction level `{$ecl}` (L, M, Q, H).");
        }
        $this->ecl = $ecl;
        $len = strlen($data);

        $version = 0;
        for ($v = 1; $v <= 40; $v++) {
            $used = 4 + ($v <= 9 ? 8 : 16) + $len * 8;
            if ($used <= self::numDataCodewords($v, $ecl) * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new \LengthException('Data too long for a QR code.');
        }
        $this->version = $version;
        $this->size = $version * 4 + 17;

        // Bit stream: byte mode indicator, character count, data, terminator, padding.
        $bits = [];
        $append = static function (int $value, int $count) use (&$bits): void {
            for ($i = $count - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $append(0x4, 4);
        $append($len, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $len; $i++) {
            $append(ord($data[$i]), 8);
        }
        $capacity = self::numDataCodewords($version, $ecl) * 8;
        $append(0, min(4, $capacity - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacity; $pad ^= 0xEC ^ 0x11) {
            $append($pad, 8);
        }
        $codewords = array_fill(0, intdiv(count($bits), 8), 0);
        foreach ($bits as $i => $bit) {
            $codewords[$i >> 3] |= $bit << (7 - ($i & 7));
        }

        $row = array_fill(0, $this->size, false);
        $this->modules = array_fill(0, $this->size, $row);
        $this->isFunction = array_fill(0, $this->size, $row);

        $this->drawFunctionPatterns();
        $this->drawCodewords($this->addEccAndInterleave($codewords));

        $best = 0;
        $minPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($mask);
            $penalty = $this->penaltyScore();
            if ($penalty < $minPenalty) {
                $best = $mask;
                $minPenalty = $penalty;
            }
            $this->applyMask($mask); // XOR again = undo
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);
    }

    /**
     * Modules available for data and error correction in a version.
     *
     * @param int $ver
     * @return int
     */
    private static function numRawDataModules(int $ver): int
    {
        $result = (16 * $ver + 128) * $ver + 64;
        if ($ver >= 2) {
            $numAlign = intdiv($ver, 7) + 2;
            $result -= (25 * $numAlign - 10) * $numAlign - 55;
            if ($ver >= 7) {
                $result -= 36;
            }
        }
        return $result;
    }

    /**
     * Bytes of data that fit in a version and level.
     *
     * @param int $ver
     * @param string $ecl Error correction: L, M, Q or H.
     * @return int
     */
    private static function numDataCodewords(int $ver, string $ecl): int
    {
        return intdiv(self::numRawDataModules($ver), 8)
            - self::ECC_CODEWORDS_PER_BLOCK[$ecl][$ver] * self::NUM_ERROR_CORRECTION_BLOCKS[$ecl][$ver];
    }

    /**
     * Draws a module that the mask must not change.
     *
     * @param int $x
     * @param int $y
     * @param bool $dark
     */
    private function setFunction(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    /** Draws finders, timing and alignment patterns. */
    private function drawFunctionPatterns(): void
    {
        for ($i = 0; $i < $this->size; $i++) {
            $this->setFunction(6, $i, $i % 2 === 0);
            $this->setFunction($i, 6, $i % 2 === 0);
        }

        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $dist = max(abs($dx), abs($dy));
                        $this->setFunction($x, $y, $dist !== 2 && $dist !== 4);
                    }
                }
            }
        }

        $positions = $this->alignmentPositions();
        $count = count($positions);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) {
                    continue; // overlaps a finder pattern
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->setFunction($positions[$i] + $dx, $positions[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        $this->drawFormatBits(0); // reserve; overwritten after choosing the mask
        $this->drawVersion();
    }

    /** @return list<int> */
    private function alignmentPositions(): array
    {
        if ($this->version === 1) {
            return [];
        }
        $numAlign = intdiv($this->version, 7) + 2;
        $step = intdiv($this->version * 8 + $numAlign * 3 + 5, $numAlign * 4 - 4) * 2;
        $result = [6];
        for ($pos = $this->size - 7; count($result) < $numAlign; $pos -= $step) {
            array_splice($result, 1, 0, [$pos]);
        }
        return $result;
    }

    /**
     * Draws the error correction level and the mask.
     *
     * @param int $mask
     */
    private function drawFormatBits(int $mask): void
    {
        $data = self::FORMAT_BITS[$this->ecl] << 3 | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = ($data << 10 | $rem) ^ 0x5412;
        $bit = static fn (int $i): bool => (($bits >> $i) & 1) !== 0;

        for ($i = 0; $i <= 5; $i++) {
            $this->setFunction(8, $i, $bit($i));
        }
        $this->setFunction(8, 7, $bit(6));
        $this->setFunction(8, 8, $bit(7));
        $this->setFunction(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->setFunction(14 - $i, 8, $bit($i));
        }

        for ($i = 0; $i < 8; $i++) {
            $this->setFunction($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->setFunction(8, $this->size - 15 + $i, $bit($i));
        }
        $this->setFunction(8, $this->size - 8, true); // always-dark module
    }

    /** Draws the version number (7 and up). */
    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = $this->version << 12 | $rem;
        for ($i = 0; $i < 18; $i++) {
            $dark = (($bits >> $i) & 1) !== 0;
            $a = $this->size - 11 + $i % 3;
            $b = intdiv($i, 3);
            $this->setFunction($a, $b, $dark);
            $this->setFunction($b, $a, $dark);
        }
    }

    /**
     * @param list<int> $data Text or URL.
     * @return list<int>
     */
    private function addEccAndInterleave(array $data): array
    {
        $numBlocks = self::NUM_ERROR_CORRECTION_BLOCKS[$this->ecl][$this->version];
        $eccLen = self::ECC_CODEWORDS_PER_BLOCK[$this->ecl][$this->version];
        $rawCodewords = intdiv(self::numRawDataModules($this->version), 8);
        $numShortBlocks = $numBlocks - $rawCodewords % $numBlocks;
        $shortBlockLen = intdiv($rawCodewords, $numBlocks);

        $divisor = self::rsDivisor($eccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $chunk = array_slice($data, $k, $shortBlockLen - $eccLen + ($i < $numShortBlocks ? 0 : 1));
            $k += count($chunk);
            $ecc = self::rsRemainder($chunk, $divisor);
            if ($i < $numShortBlocks) {
                $chunk[] = 0; // placeholder, skipped when interleaving
            }
            $blocks[] = array_merge($chunk, $ecc);
        }

        $result = [];
        $blockLen = count($blocks[0]);
        for ($i = 0; $i < $blockLen; $i++) {
            foreach ($blocks as $j => $block) {
                if ($i !== $shortBlockLen - $eccLen || $j >= $numShortBlocks) {
                    $result[] = $block[$i];
                }
            }
        }
        return $result;
    }

    /**
     * @param int $degree
     * @return list<int>
     */
    private static function rsDivisor(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = self::gfMultiply($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = self::gfMultiply($root, 0x02);
        }
        return $result;
    }

    /**
     * @param list<int> $data Text or URL.
     * @param list<int> $divisor
     * @return list<int>
     */
    private static function rsRemainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coef) {
                $result[$i] ^= self::gfMultiply($coef, $factor);
            }
        }
        return $result;
    }

    /**
     * Product in GF(2^8), used by Reed-Solomon.
     *
     * @param int $x
     * @param int $y
     * @return int
     */
    private static function gfMultiply(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    /** @param list<int> $data Text or URL. */
    private function drawCodewords(array $data): void
    {
        $total = count($data) * 8;
        $i = 0;
        for ($right = $this->size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $this->size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $this->size - 1 - $vert : $vert;
                    if (!$this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) !== 0;
                        $i++;
                    }
                }
            }
        }
    }

    /**
     * Applies (or removes) one of the eight masks.
     *
     * @param int $mask
     */
    private function applyMask(int $mask): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                $invert = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($invert && !$this->isFunction[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /**
     * How hard the symbol is to scan: the mask with the lowest score wins.
     *
     * @return int
     */
    private function penaltyScore(): int
    {
        $result = 0;
        $size = $this->size;
        $m = $this->modules;

        for ($pass = 0; $pass < 2; $pass++) { // 0 = rows, 1 = columns
            for ($a = 0; $a < $size; $a++) {
                $runColor = false;
                $run = 0;
                $history = [0, 0, 0, 0, 0, 0, 0];
                for ($b = 0; $b < $size; $b++) {
                    $color = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                    if ($color === $runColor) {
                        $run++;
                        if ($run === 5) {
                            $result += 3;
                        } elseif ($run > 5) {
                            $result++;
                        }
                    } else {
                        $this->addHistory($run, $history);
                        if (!$runColor) {
                            $result += $this->countFinderPatterns($history) * 40;
                        }
                        $runColor = $color;
                        $run = 1;
                    }
                }
                if ($runColor) {
                    $this->addHistory($run, $history);
                    $run = 0;
                }
                $this->addHistory($run + $size, $history);
                $result += $this->countFinderPatterns($history) * 40;
            }
        }

        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($m[$y][$x]) {
                    $dark++;
                }
                if ($x < $size - 1 && $y < $size - 1) {
                    $c = $m[$y][$x];
                    if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                        $result += 3;
                    }
                }
            }
        }
        $total = $size * $size;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        return $result + $k * 10;
    }

    /**
     * @param int $run
     * @param list<int> $history
     */
    private function addHistory(int $run, array &$history): void
    {
        if ($history[0] === 0) {
            $run += $this->size; // light border before the first run
        }
        array_pop($history);
        array_unshift($history, $run);
    }

    /**
     * @param list<int> $h
     * @return int
     */
    private function countFinderPatterns(array $h): int
    {
        $n = $h[1];
        $core = $n > 0 && $h[2] === $n && $h[3] === $n * 3 && $h[4] === $n && $h[5] === $n;
        return ($core && $h[0] >= $n * 4 && $h[6] >= $n ? 1 : 0)
            + ($core && $h[6] >= $n * 4 && $h[0] >= $n ? 1 : 0);
    }
}
