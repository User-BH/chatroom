<?php
/**
 * تولید QR کد به صورت SVG بدون هیچ کتابخانه یا سرویس بیرونی
 * حالت بایت، سطح تصحیح خطای M، نسخه ۱ تا ۱۰ (تا ۲۱۳ بایت)؛ برای آدرس otpauth کافی است.
 * پیاده‌سازی بر اساس استاندارد ISO/IEC 18004.
 * چت روم پیشرفته - نسخه 3.2
 * سازگار با PHP 8.5
 */

final class QrCode {
    // ایندکس: نسخه. سطح M
    private const ECC_PER_BLOCK = [0, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];
    private const NUM_BLOCKS = [0, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];
    private const ECC_FORMAT_BITS_M = 0;

    private int $size;
    private array $modules = [];
    private array $isFunction = [];

    /**
     * @param string $data
     * @return array<int, array<int, bool>> ماتریس [y][x]
     */
    public static function matrix($data) {
        $qr = new self();
        return $qr->encode((string)$data);
    }

    private function encode(string $data) {
        $length = strlen($data);
        $version = 0;
        for ($v = 1; $v <= 10; $v++) {
            $capacityBits = self::dataCodewords($v) * 8;
            $needed = 4 + ($v < 10 ? 8 : 16) + $length * 8;
            if ($needed <= $capacityBits) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            throw new InvalidArgumentException('QR data too long');
        }

        // جریان بیت: حالت بایت، طول، داده، پایان‌دهنده و پرکننده
        $bits = [];
        $append = function ($value, $count) use (&$bits) {
            for ($i = $count - 1; $i >= 0; $i--) {
                $bits[] = ($value >> $i) & 1;
            }
        };
        $append(0b0100, 4);
        $append($length, $version < 10 ? 8 : 16);
        for ($i = 0; $i < $length; $i++) {
            $append(ord($data[$i]), 8);
        }
        $capacityBits = self::dataCodewords($version) * 8;
        $append(0, min(4, $capacityBits - count($bits)));
        $append(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $capacityBits; $pad ^= 0xEC ^ 0x11) {
            $append($pad, 8);
        }
        $codewords = [];
        foreach (array_chunk($bits, 8) as $byte) {
            $value = 0;
            foreach ($byte as $bit) {
                $value = ($value << 1) | $bit;
            }
            $codewords[] = $value;
        }

        $all = $this->addEccAndInterleave($codewords, $version);

        $this->size = $version * 4 + 17;
        $this->modules = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->isFunction = $this->modules;
        $this->drawFunctionPatterns($version);
        $this->drawCodewords($all);

        // انتخاب ماسک با کمترین جریمه
        $best = -1;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $this->applyMask($mask);
            $this->drawFormatBits($mask);
            $penalty = $this->penalty();
            if ($penalty < $bestPenalty) {
                $best = $mask;
                $bestPenalty = $penalty;
            }
            $this->applyMask($mask); // XOR دوباره ماسک را برمی‌دارد
        }
        $this->applyMask($best);
        $this->drawFormatBits($best);
        return $this->modules;
    }

    private static function rawDataModules(int $version): int {
        $result = (16 * $version + 128) * $version + 64;
        if ($version >= 2) {
            $numAlign = intdiv($version, 7) + 2;
            $result -= (25 * $numAlign - 10) * $numAlign - 55;
            if ($version >= 7) {
                $result -= 36;
            }
        }
        return $result;
    }

    private static function dataCodewords(int $version): int {
        return intdiv(self::rawDataModules($version), 8) - self::ECC_PER_BLOCK[$version] * self::NUM_BLOCKS[$version];
    }

    private function addEccAndInterleave(array $data, int $version): array {
        $numBlocks = self::NUM_BLOCKS[$version];
        $eccLen = self::ECC_PER_BLOCK[$version];
        $rawCodewords = intdiv(self::rawDataModules($version), 8);
        $numShortBlocks = $numBlocks - $rawCodewords % $numBlocks;
        $shortBlockLen = intdiv($rawCodewords, $numBlocks);

        $divisor = self::rsDivisor($eccLen);
        $blocks = [];
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $len = $shortBlockLen - $eccLen + ($i < $numShortBlocks ? 0 : 1);
            $block = array_slice($data, $k, $len);
            $k += $len;
            $ecc = self::rsRemainder($block, $divisor);
            if ($i < $numShortBlocks) {
                $block[] = 0;
            }
            $blocks[] = array_merge($block, $ecc);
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

    private static function gfMultiply(int $x, int $y): int {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    private static function rsDivisor(int $degree): array {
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

    private static function rsRemainder(array $data, array $divisor): array {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $byte) {
            $factor = $byte ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $coefficient) {
                $result[$i] ^= self::gfMultiply($coefficient, $factor);
            }
        }
        return $result;
    }

    private function set(int $x, int $y, bool $dark): void {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(int $version): void {
        for ($i = 0; $i < $this->size; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$this->size - 4, 3], [3, $this->size - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $this->size && $y >= 0 && $y < $this->size) {
                        $distance = max(abs($dx), abs($dy));
                        $this->set($x, $y, $distance !== 2 && $distance !== 4);
                    }
                }
            }
        }
        $positions = $this->alignmentPositions($version);
        $count = count($positions);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($positions[$i] + $dx, $positions[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->drawFormatBits(0); // جای بیت‌های فرمت رزرو می‌شود
        if ($version >= 7) {
            $remainder = $version;
            for ($i = 0; $i < 12; $i++) {
                $remainder = ($remainder << 1) ^ (($remainder >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $remainder;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a = $this->size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $this->set($a, $b, $bit);
                $this->set($b, $a, $bit);
            }
        }
    }

    private function alignmentPositions(int $version): array {
        if ($version === 1) {
            return [];
        }
        $numAlign = intdiv($version, 7) + 2;
        $step = (int)(ceil(($version * 4 + 4) / ($numAlign * 2 - 2)) * 2);
        $result = [6];
        for ($pos = $this->size - 7; count($result) < $numAlign; $pos -= $step) {
            array_splice($result, 1, 0, [$pos]);
        }
        return $result;
    }

    private function drawFormatBits(int $mask): void {
        $data = (self::ECC_FORMAT_BITS_M << 3) | $mask;
        $remainder = $data;
        for ($i = 0; $i < 10; $i++) {
            $remainder = ($remainder << 1) ^ (($remainder >> 9) * 0x537);
        }
        $bits = (($data << 10) | $remainder) ^ 0x5412;
        $bit = function ($i) use ($bits) { return (($bits >> $i) & 1) === 1; };

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($this->size - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $this->size - 15 + $i, $bit($i));
        }
        $this->set(8, $this->size - 8, true);
    }

    private function drawCodewords(array $data): void {
        $i = 0;
        $total = count($data) * 8;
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
                        $this->modules[$y][$x] = (($data[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                switch ($mask) {
                    case 0: $invert = ($x + $y) % 2 === 0; break;
                    case 1: $invert = $y % 2 === 0; break;
                    case 2: $invert = $x % 3 === 0; break;
                    case 3: $invert = ($x + $y) % 3 === 0; break;
                    case 4: $invert = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                    case 5: $invert = ($x * $y) % 2 + ($x * $y) % 3 === 0; break;
                    case 6: $invert = (($x * $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                    default: $invert = (($x + $y) % 2 + ($x * $y) % 3) % 2 === 0; break;
                }
                if ($invert && !$this->isFunction[$y][$x]) {
                    $this->modules[$y][$x] = !$this->modules[$y][$x];
                }
            }
        }
    }

    /**
     * جریمه ساده‌شده (قانون‌های ۱، ۲ و ۴ استاندارد)؛ هر ماسکی قابل خواندن است و این فقط کیفیت را بهتر می‌کند
     */
    private function penalty(): int {
        $penalty = 0;
        $size = $this->size;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($a = 0; $a < $size; $a++) {
                $run = 1;
                for ($b = 1; $b < $size; $b++) {
                    $current = $pass === 0 ? $this->modules[$a][$b] : $this->modules[$b][$a];
                    $previous = $pass === 0 ? $this->modules[$a][$b - 1] : $this->modules[$b - 1][$a];
                    if ($current === $previous) {
                        $run++;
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
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($this->modules[$y][$x]) {
                    $dark++;
                }
                if ($x < $size - 1 && $y < $size - 1) {
                    $color = $this->modules[$y][$x];
                    if ($color === $this->modules[$y][$x + 1] && $color === $this->modules[$y + 1][$x] && $color === $this->modules[$y + 1][$x + 1]) {
                        $penalty += 3;
                    }
                }
            }
        }
        $total = $size * $size;
        $penalty += intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) * 10;
        return $penalty;
    }
}

/**
 * QR به صورت SVG با حاشیه سفید استاندارد
 * @param string $data
 * @param int $pixels اندازه نمایش
 * @return string
 */
function qrSvg($data, $pixels = 220) {
    $matrix = QrCode::matrix($data);
    $size = count($matrix);
    $border = 4;
    $full = $size + $border * 2;
    $path = '';
    foreach ($matrix as $y => $row) {
        foreach ($row as $x => $dark) {
            if ($dark) {
                $path .= 'M' . ($x + $border) . ',' . ($y + $border) . 'h1v1h-1z';
            }
        }
    }
    return '<svg xmlns="http://www.w3.org/2000/svg" class="qr-code" width="' . (int)$pixels . '" height="' . (int)$pixels
        . '" viewBox="0 0 ' . $full . ' ' . $full . '" shape-rendering="crispEdges" role="img" aria-label="QR">'
        . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';
}
