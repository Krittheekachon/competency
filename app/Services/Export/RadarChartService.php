<?php

namespace App\Services\Export;

/**
 * Server-side twin of CompetencySpiderChart.vue for PDF output.
 * Each axis shows the competency type above its (Thai) name, matching the
 * results page; names wrap on spaces/parentheses so words are never cut mid-word.
 */
class RadarChartService
{
    private const WIDTH = 760;

    private const HEIGHT = 430;

    private const CX = 380;

    private const CY = 218;

    private const RADIUS = 132;

    private const NAME_MAX_WIDTH = 230;

    /** @param array<int, string> $labels "CC ชื่อสมรรถนะ" */
    /** @param array<int, string> $types competency type per axis (CC/FC/MC) */
    public function render(array $labels, array $actual, array $expected = [], array $types = []): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $grid = imagecolorallocate($image, 156, 163, 175);
        $dark = imagecolorallocate($image, 55, 65, 81);
        $actualColor = imagecolorallocate($image, 15, 118, 110);
        $actualFill = imagecolorallocatealpha($image, 15, 118, 110, 104);
        $expectedColor = imagecolorallocate($image, 217, 119, 6);
        $expectedFill = imagecolorallocatealpha($image, 217, 119, 6, 117);
        $typeColors = [
            'CC' => imagecolorallocate($image, 15, 118, 110),
            'FC' => imagecolorallocate($image, 194, 65, 12),
            'MC' => imagecolorallocate($image, 109, 40, 217),
        ];

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $bold = base_path('resources/fonts/Sarabun-Bold.ttf');
        $count = max(count($labels), 3);
        $step = 360 / $count;

        for ($level = 1; $level <= 5; $level++) {
            $ring = [];
            for ($i = 0; $i < $count; $i++) {
                $ring[] = $this->point($i, $step, $level / 5);
            }
            $this->outline($image, $ring, $grid, 1);
        }

        for ($i = 0; $i < $count; $i++) {
            $outer = $this->point($i, $step, 1);
            imageline($image, self::CX, self::CY, (int) $outer[0], (int) $outer[1], $grid);
        }

        // Scale ticks 1-5 on the top axis (the system scores on a 1-5 scale).
        $scaleColor = imagecolorallocate($image, 107, 114, 128);
        for ($level = 1; $level <= 5; $level++) {
            $tick = $this->point(0, $step, $level / 5);
            imagettftext($image, 11, 0, (int) $tick[0] + 8, (int) $tick[1] + 4, $scaleColor, $font, (string) $level);
        }

        $this->series($image, $expected, $expectedColor, $expectedFill, 2, $step, $count, true, false);
        $this->series($image, $actual, $actualColor, $actualFill, 3, $step, $count, false, true);

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            $cos = cos($angle);
            $anchorX = self::CX + (self::RADIUS + 34) * $cos;
            $anchorY = self::CY + (self::RADIUS + 34) * sin($angle);

            $label = trim((string) ($labels[$i] ?? ''));
            $parts = preg_split('/\s+/u', $label, 3);
            $number = '';
            if (isset($parts[0]) && ctype_digit($parts[0])) {
                $number = $parts[0];
                $type = strtoupper($parts[1] ?? '');
                $name = trim($parts[2] ?? '');
            } else {
                $type = strtoupper($parts[0] ?? '');
                $name = trim($parts[1] ?? '');
            }
            $color = $typeColors[$type] ?? $dark;

            $lines = [];
            $heading = trim($number.' '.$type);
            if ($heading !== '') {
                $lines[] = [$heading, 13, $color, 0];
            }
            foreach ($this->wrap($name, 14, $font, self::NAME_MAX_WIDTH) as $nameLine) {
                $lines[] = [$nameLine, 14, $dark, 0];
            }

            $lineHeight = 20;
            $blockHeight = max(0, count($lines) - 1) * $lineHeight;
            $top = sin($angle) < -0.35 ? $anchorY - $blockHeight - 12 : $anchorY - 4;

            foreach ($lines as $index => [$textLine, $size, $lineColor, $_]) {
                $box = imagettfbbox($size, 0, $font, $textLine);
                $width = abs($box[2] - $box[0]);

                if ($cos > 0.35) {
                    $x = $anchorX;
                } elseif ($cos < -0.35) {
                    $x = $anchorX - $width;
                } else {
                    $x = $anchorX - $width / 2;
                }

                $x = max(8, min(self::WIDTH - $width - 8, $x));
                $y = max(18, min(self::HEIGHT - 6, $top + $index * $lineHeight));
                imagettftext($image, $size, 0, (int) round($x), (int) round($y), $lineColor, $font, $textLine);
            }
        }

        $path = storage_path('app/exports');
        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }

        $file = $path.'/radar-'.uniqid('', true).'.png';
        imagepng($image, $file);
        imagedestroy($image);

        return $file;
    }

    /** Wrap on spaces and before "(", so Thai words stay whole. @return array<int, string> */
    private function wrap(string $text, int $size, string $font, int $maxWidth): array
    {
        if ($text === '') {
            return [];
        }

        $text = preg_replace('/\s*\(/u', ' (', $text) ?? $text;
        $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = [];
        $current = '';

        foreach ($tokens as $token) {
            $candidate = $current === '' ? $token : $current.' '.$token;
            $box = imagettfbbox($size, 0, $font, $candidate);

            if ($current !== '' && abs($box[2] - $box[0]) > $maxWidth) {
                $lines[] = $current;
                $current = $token;
                continue;
            }

            $current = $candidate;
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        // A single token wider than the limit is split by characters as a last resort.
        $result = [];
        foreach ($lines as $line) {
            if (mb_strlen($line) <= 32) {
                $result[] = $line;
                continue;
            }

            $chunk = '';
            foreach (preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
                $candidate = $chunk.$char;
                $box = imagettfbbox($size, 0, $font, $candidate);
                if ($chunk !== '' && abs($box[2] - $box[0]) > $maxWidth) {
                    $result[] = $chunk;
                    $chunk = $char;
                } else {
                    $chunk = $candidate;
                }
            }
            if ($chunk !== '') {
                $result[] = $chunk;
            }
        }

        return array_slice($result, 0, 3);
    }

    /** @return array{0:float,1:float} */
    private function point(int $index, float $step, float $ratio): array
    {
        $angle = deg2rad(-90 + $index * $step);

        return [
            self::CX + self::RADIUS * $ratio * cos($angle),
            self::CY + self::RADIUS * $ratio * sin($angle),
        ];
    }

    private function series($image, array $values, int $line, ?int $fill, int $thickness, float $step, int $count, bool $dashed, bool $points): void
    {
        $coords = [];
        $hasValue = false;

        for ($i = 0; $i < $count; $i++) {
            $value = $values[$i] ?? null;
            if ($value === null) {
                $value = 0;
            } elseif ((float) $value > 0) {
                $hasValue = true;
            }

            $ratio = max(0, min(5, (float) $value)) / 5;
            $coords[] = $this->point($i, $step, $ratio);
        }

        if (! $hasValue) {
            return;
        }

        $flat = array_merge(...$coords);

        if ($fill !== null) {
            imagefilledpolygon($image, array_map('intval', $flat), $count, $fill);
        }

        if ($dashed) {
            $this->dashedOutline($image, $coords, $line);
        } else {
            $this->outline($image, $coords, $line, $thickness);
        }

        if ($points) {
            $white = imagecolorallocate($image, 255, 255, 255);
            foreach ($coords as [$x, $y]) {
                imagefilledellipse($image, (int) $x, (int) $y, 9, 9, $white);
                imagesetthickness($image, 2);
                imageellipse($image, (int) $x, (int) $y, 9, 9, $line);
                imagesetthickness($image, 1);
            }
        }
    }

    private function outline($image, array $coords, int $color, int $thickness = 1): void
    {
        $count = count($coords);
        imagesetthickness($image, $thickness);

        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $coords[$i];
            [$x2, $y2] = $coords[($i + 1) % $count];
            imageline($image, (int) $x1, (int) $y1, (int) $x2, (int) $y2, $color);
        }

        imagesetthickness($image, 1);
    }

    private function dashedOutline($image, array $coords, int $color): void
    {
        $count = count($coords);

        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $coords[$i];
            [$x2, $y2] = $coords[($i + 1) % $count];
            $this->dashedLine($image, (int) $x1, (int) $y1, (int) $x2, (int) $y2, $color);
        }
    }

    private function dashedLine($image, int $x1, int $y1, int $x2, int $y2, int $color): void
    {
        $length = max(1, (int) round(sqrt(($x2 - $x1) ** 2 + ($y2 - $y1) ** 2)));
        $dash = 7;

        for ($i = 0; $i < $length; $i += $dash * 2) {
            $start = $i / $length;
            $end = min(1, ($i + $dash) / $length);
            imageline(
                $image,
                (int) round($x1 + ($x2 - $x1) * $start),
                (int) round($y1 + ($y2 - $y1) * $start),
                (int) round($x1 + ($x2 - $x1) * $end),
                (int) round($y1 + ($y2 - $y1) * $end),
                $color
            );
        }
    }
}
