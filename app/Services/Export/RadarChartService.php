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
                imagefilledrectangle($image, (int) round($x) - 1, (int) round($y) - 10, (int) round($x + $width) + 1, (int) round($y) + 3, imagecolorallocate($image, 255, 255, 255));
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

    /** Radar of "% of people meeting the expected level" (0-100). */
    public function renderPercent(array $labels, array $percents, array $types = []): string
    {
        $width = 660;
        $height = 520;
        $cx = 330;
        $cy = 258;
        $radius = 180;
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $grid = imagecolorallocate($image, 110, 118, 130);
        $dark = imagecolorallocate($image, 55, 65, 81);
        $fill = imagecolorallocatealpha($image, 15, 118, 110, 100);
        $line = imagecolorallocate($image, 15, 118, 110);
        $typeColors = [
            'CC' => imagecolorallocate($image, 15, 118, 110),
            'FC' => imagecolorallocate($image, 194, 65, 12),
            'MC' => imagecolorallocate($image, 109, 40, 217),
        ];

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $count = max(count($labels), 3);
        $step = 360 / $count;

        for ($level = 1; $level <= 5; $level++) {
            $ring = [];
            for ($i = 0; $i < $count; $i++) {
                $ring[] = $this->polar($i, $step, $level / 5, $cx, $cy, $radius);
            }
            $this->outline($image, $ring, $grid, $level === 5 ? 2 : 1);
        }

        for ($i = 0; $i < $count; $i++) {
            $outer = $this->polar($i, $step, 1, $cx, $cy, $radius);
            imageline($image, $cx, $cy, (int) $outer[0], (int) $outer[1], $grid);
        }

        $coords = [];
        foreach ($percents as $index => $percent) {
            $coords[] = $this->polar($index, $step, max(0, min(100, (float) $percent)) / 100, $cx, $cy, $radius);
        }

        if ($coords !== []) {
            $flat = array_merge(...$coords);
            imagefilledpolygon($image, array_map('intval', $flat), $count, $fill);
            $this->outline($image, $coords, $line, 2);
        }

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            $anchorX = $cx + ($radius + 38) * cos($angle);
            $anchorY = $cy + ($radius + 38) * sin($angle);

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
            $heading = trim($number.' '.$type);

            $lines = [[$heading, 11, $color]];
            foreach ($this->wrap($name, 10, $font, 160) as $nameLine) {
                $lines[] = [$nameLine, 10, $dark];
            }

            $lineHeight = 15;
            $blockHeight = max(0, count($lines) - 1) * $lineHeight;
            $top = sin($angle) < -0.35 ? $anchorY - $blockHeight - 18 : $anchorY - 4;

            foreach ($lines as $index => [$textLine, $size, $lineColor]) {
                $box = imagettfbbox($size, 0, $font, $textLine);
                $textWidth = abs($box[2] - $box[0]);
                $cos = cos($angle);
                $x = $cos > 0.35 ? $anchorX : ($cos < -0.35 ? $anchorX - $textWidth : $anchorX - $textWidth / 2);
                $x = max(4, min($width - $textWidth - 4, $x));
                $y = max(14, min($height - 6, $top + $index * $lineHeight));
                imagefilledrectangle($image, (int) round($x) - 1, (int) round($y) - 10, (int) round($x + $textWidth) + 1, (int) round($y) + 3, imagecolorallocate($image, 255, 255, 255));
                imagettftext($image, $size, 0, (int) round($x), (int) round($y), $lineColor, $font, $textLine);
            }
        }

        // Scale labels on the right-hand axis: 0 / 25 / 50 / 75 / 100 %.
        $axisIndex = 0;
        $bestCos = -2.0;
        for ($i = 0; $i < $count; $i++) {
            $cosine = cos(deg2rad(-90 + $i * $step));
            if ($cosine > $bestCos) {
                $bestCos = $cosine;
                $axisIndex = $i;
            }
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        foreach ([0, 25, 50, 75, 100] as $tickPercent) {
            $tick = $this->polar($axisIndex, $step, $tickPercent / 100, $cx, $cy, $radius);
            $tickLabel = $tickPercent.'%';
            $box = imagettfbbox(9, 0, $font, $tickLabel);
            $tickWidth = abs($box[2] - $box[0]);
            $tickX = (int) round($tick[0] + 9);
            $tickY = (int) round($tick[1] + 3);
            imagefilledrectangle($image, $tickX - 2, $tickY - 10, $tickX + $tickWidth + 2, $tickY + 3, $white);
            imagettftext($image, 9, 0, $tickX, $tickY, $dark, $font, $tickLabel);
        }

        return $this->save($image);
    }

    /** Horizontal bars, used when the competency set differs or the axis count is out of 3-8. */
    public function renderBars(array $labels, array $percents, array $types = []): string
    {
        $count = max(count($labels), 1);
        $width = 780;
        $rowHeight = 42;
        $height = 46 + $count * $rowHeight;
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $dark = imagecolorallocate($image, 55, 65, 81);
        $bar = imagecolorallocate($image, 75, 85, 99);
        $axis = imagecolorallocate($image, 156, 163, 175);
        $typeColors = [
            'CC' => imagecolorallocate($image, 15, 118, 110),
            'FC' => imagecolorallocate($image, 194, 65, 12),
            'MC' => imagecolorallocate($image, 109, 40, 217),
        ];

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $bold = base_path('resources/fonts/Sarabun-Bold.ttf');
        $barLeft = 320;
        $barMax = 640;

        imageline($image, $barLeft, 26, $barLeft, $height - 16, $axis);

        foreach ($labels as $index => $label) {
            $y = 40 + $index * $rowHeight;
            $percent = max(0, min(100, (float) ($percents[$index] ?? 0)));
            $type = strtoupper((string) ($types[$index] ?? 'CC'));
            $text = $this->shorten((string) $label, 30);

            imagettftext($image, 11, 0, 8, $y + 4, $typeColors[$type] ?? $dark, $font, $text);

            $barWidth = (int) round(($barMax - $barLeft) * $percent / 100);
            imagefilledrectangle($image, $barLeft, $y - 10, $barLeft + $barWidth, $y + 6, $bar);
            imagerectangle($image, $barLeft, $y - 10, $barMax, $y + 6, $axis);
            imagettftext($image, 11, 0, $barMax + 8, $y + 4, $dark, $bold, number_format($percent, 0).'%');
        }

        return $this->save($image);
    }

    /** @return array{0:float,1:float} */
    private function polar(int $index, float $step, float $ratio, int $cx, int $cy, int $radius): array
    {
        $angle = deg2rad(-90 + $index * $step);

        return [
            $cx + $radius * $ratio * cos($angle),
            $cy + $radius * $ratio * sin($angle),
        ];
    }

    private function shorten(string $label, int $max): string
    {
        return mb_strlen($label) > $max ? mb_substr($label, 0, $max - 1).'…' : $label;
    }

    private function save($image): string
    {
        $path = storage_path('app/exports');
        if (! is_dir($path)) {
            mkdir($path, 0775, true);
        }
        $file = $path.'/unit-'.uniqid('', true).'.png';
        imagepng($image, $file);
        imagedestroy($image);

        return $file;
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
