<?php

namespace App\Services\Export;

/**
 * Draws the same radar chart as the results page (teal actual, amber dashed expected)
 * with GD so DomPDF can embed it as a PNG. Axis labels show the type and competency
 * name, e.g. "CC การบริการที่ดี".
 */
class RadarChartService
{
    private const WIDTH = 640;

    private const HEIGHT = 500;

    private const CX = 320;

    private const CY = 255;

    private const RADIUS = 150;

    /** @param array<int, string> $types competency type per axis (CC/FC/MC) */
    public function render(array $labels, array $actual, array $expected = [], array $types = []): string
    {
        $image = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagealphablending($image, true);
        imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));

        $grid = imagecolorallocate($image, 217, 226, 232);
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

        $count = max(count($labels), 3);
        $step = 360 / $count;

        for ($level = 1; $level <= 5; $level++) {
            $rings = [];
            for ($i = 0; $i < $count; $i++) {
                $rings[] = $this->point($i, $step, $level / 5);
            }
            $this->outline($image, $rings, $grid, 1);
        }

        for ($i = 0; $i < $count; $i++) {
            $outer = $this->point($i, $step, 1);
            imageline($image, self::CX, self::CY, (int) $outer[0], (int) $outer[1], $grid);
        }

        $this->series($image, $expected, $expectedColor, $expectedFill, 2, $step, $count, true, false);
        $this->series($image, $actual, $actualColor, $actualFill, 3, $step, $count, false, true);

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $bold = base_path('resources/fonts/Sarabun-Bold.ttf');

        for ($i = 0; $i < $count; $i++) {
            $anchor = $this->point($i, $step, 1, 38);
            $label = trim((string) ($labels[$i] ?? ''));
            $parts = explode(' ', $label, 2);
            $type = strtoupper($parts[0] ?? '');
            $name = $this->shorten($parts[1] ?? '');
            $color = $typeColors[$type] ?? $dark;

            foreach ([[$type, 13, $color, 0], [$name, 14, $dark, 19]] as [$textLine, $size, $lineColor, $offset]) {
                if ($textLine === '') {
                    continue;
                }

                $box = imagettfbbox($size, 0, $bold, $textLine);
                $width = abs($box[2] - $box[0]);
                $x = max(6, min(self::WIDTH - $width - 6, $anchor[0] - $width / 2));
                $y = max(14, min(self::HEIGHT - 6, $anchor[1] + 4 + $offset));
                imagettftext($image, $size, 0, (int) round($x), (int) round($y), $lineColor, $bold, $textLine);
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

    /** @return array{0:float,1:float} */
    private function point(int $index, float $step, float $ratio, int $padding = 0): array
    {
        $angle = deg2rad(-90 + $index * $step);
        $radius = self::RADIUS * $ratio + $padding;

        return [
            self::CX + $radius * cos($angle),
            self::CY + $radius * sin($angle),
        ];
    }

    private function shorten(string $label): string
    {
        $label = trim($label);

        return mb_strlen($label) > 22 ? mb_substr($label, 0, 21).'…' : $label;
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
