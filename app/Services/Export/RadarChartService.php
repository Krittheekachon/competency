<?php

namespace App\Services\Export;

/**
 * Server-side twin of resources/js/Components/CompetencySpiderChart.vue:
 * teal actual line with white points, amber dashed expected line, and labels that
 * show the type above a parenthesised competency name. Drawn with GD so DomPDF
 * can embed it as a PNG.
 */
class RadarChartService
{
    private const WIDTH = 780;

    private const HEIGHT = 560;

    private const CX = 390;

    private const CY = 262;

    private const RADIUS = 150;

    private const NAME_MAX_WIDTH = 190;

    /** @param array<int, string> $types competency type per axis (CC/FC/MC) */
    public function render(array $labels, array $actual, array $expected = [], array $types = []): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $grid = imagecolorallocate($image, 217, 226, 232);
        $dark = imagecolorallocate($image, 75, 85, 99);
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

        $this->series($image, $expected, $expectedColor, $expectedFill, 2, $step, $count, true, false);
        $this->series($image, $actual, $actualColor, $actualFill, 3, $step, $count, false, true);

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            $anchorX = self::CX + (self::RADIUS + 26) * cos($angle);
            $anchorY = self::CY + (self::RADIUS + 26) * sin($angle);

            $label = trim((string) ($labels[$i] ?? ''));
            $parts = explode(' ', $label, 2);
            $type = strtoupper($parts[0] ?? '');
            $name = trim($parts[1] ?? '');
            $name = $name !== '' ? '('.$name.')' : '';
            $color = $typeColors[$type] ?? $dark;

            $lines = [];
            if ($type !== '') {
                $lines[] = [$type, 13, $color];
            }
            foreach ($this->wrap($name, 14, $font, self::NAME_MAX_WIDTH) as $line) {
                $lines[] = [$line, 14, $dark];
            }

            $lineHeight = 19;
            $blockHeight = count($lines) * $lineHeight;
            $startY = $anchorY + 5;

            $aboveCenter = sin($angle) < -0.5;
            if ($aboveCenter) {
                $startY = $anchorY - $blockHeight + 14;
            }

            foreach ($lines as $index => [$textLine, $size, $lineColor]) {
                $box = imagettfbbox($size, 0, $font, $textLine);
                $width = abs($box[2] - $box[0]);
                $cos = cos($angle);
                if ($cos > 0.35) {
                    $x = $anchorX;
                } elseif ($cos < -0.35) {
                    $x = $anchorX - $width;
                } else {
                    $x = $anchorX - $width / 2;
                }
                $x = max(6, min(self::WIDTH - $width - 6, $x));
                $y = $startY + $index * $lineHeight;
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

    /** @return array<int, string> */
    private function wrap(string $text, int $size, string $font, int $maxWidth): array
    {
        if ($text === '') {
            return [];
        }

        $lines = [];
        $current = '';
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $candidate = $current.$char;
            $box = imagettfbbox($size, 0, $font, $candidate);
            if ($current !== '' && abs($box[2] - $box[0]) > $maxWidth) {
                $lines[] = $current;
                $current = $char;
            } else {
                $current = $candidate;
            }
        }

        if ($current !== '') {
            $lines[] = $current;
        }

        return array_slice($lines, 0, 3);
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
