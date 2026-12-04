<?php

namespace App\Services\Export;

/**
 * Draws the same radar chart as the results page (teal actual, amber dashed expected)
 * with GD so DomPDF can embed it as a PNG. Labels are short codes because GD's text
 * shaping is limited; the Thai legend lives in the Blade template instead.
 */
class RadarChartService
{
    private const SIZE = 460;

    private const CENTER = 230;

    private const RADIUS = 150;

    /** @param array<int, string> $types competency type per axis (CC/FC/MC) */
    public function render(array $labels, array $actual, array $expected = [], array $types = []): string
    {
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);
        imagealphablending($image, true);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $white);

        $grid = imagecolorallocate($image, 217, 226, 232);
        $text = imagecolorallocate($image, 55, 65, 81);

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
            $radius = self::RADIUS * ($level / 5);
            $points = [];

            for ($i = 0; $i < $count; $i++) {
                $angle = deg2rad(-90 + $i * $step);
                $points[] = self::CENTER + $radius * cos($angle);
                $points[] = self::CENTER + $radius * sin($angle);
            }

            $this->outline($image, $points, $grid, 1);
        }

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            imageline(
                $image,
                self::CENTER,
                self::CENTER,
                (int) round(self::CENTER + self::RADIUS * cos($angle)),
                (int) round(self::CENTER + self::RADIUS * sin($angle)),
                $grid
            );
        }

        $this->series($image, $expected, $expectedColor, $expectedFill, 2, $step, $count, true, false);
        $this->series($image, $actual, $actualColor, $actualFill, 3, $step, $count, false, true);

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $bold = base_path('resources/fonts/Sarabun-Bold.ttf');

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            $x = self::CENTER + (self::RADIUS + 26) * cos($angle);
            $y = self::CENTER + (self::RADIUS + 26) * sin($angle);
            $label = (string) ($labels[$i] ?? '');
            $color = $typeColors[strtoupper((string) ($types[$i] ?? 'CC'))] ?? $text;
            $box = imagettfbbox(11, 0, $bold, $label);
            $width = abs($box[2] - $box[0]);
            imagettftext($image, 11, 0, (int) round($x - $width / 2), (int) round($y + 4), $color, $bold, $label);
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
            $angle = deg2rad(-90 + $i * $step);
            $coords[] = self::CENTER + self::RADIUS * $ratio * cos($angle);
            $coords[] = self::CENTER + self::RADIUS * $ratio * sin($angle);
        }

        if (! $hasValue) {
            return;
        }

        if ($fill !== null) {
            imagefilledpolygon($image, array_map('intval', $coords), $count, $fill);
        }

        if ($dashed) {
            $this->dashedOutline($image, $coords, $line, $count);
        } else {
            $this->outline($image, $coords, $line, $thickness);
        }

        if ($points) {
            for ($i = 0; $i < $count; $i++) {
                $x = (int) round($coords[$i * 2]);
                $y = (int) round($coords[$i * 2 + 1]);
                imagefilledellipse($image, $x, $y, 8, 8, imagecolorallocate($image, 255, 255, 255));
                imagesetthickness($image, 2);
                imageellipse($image, $x, $y, 8, 8, $line);
                imagesetthickness($image, 1);
            }
        }
    }

    private function outline($image, array $points, int $color, int $thickness = 1): void
    {
        $count = count($points) / 2;
        imagesetthickness($image, $thickness);

        for ($i = 0; $i < $count; $i++) {
            $next = ($i + 1) % $count;
            imageline(
                $image,
                (int) round($points[$i * 2]),
                (int) round($points[$i * 2 + 1]),
                (int) round($points[$next * 2]),
                (int) round($points[$next * 2 + 1]),
                $color
            );
        }

        imagesetthickness($image, 1);
    }

    private function dashedOutline($image, array $points, int $color, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $next = ($i + 1) % $count;
            $this->dashedLine(
                $image,
                (int) round($points[$i * 2]),
                (int) round($points[$i * 2 + 1]),
                (int) round($points[$next * 2]),
                (int) round($points[$next * 2 + 1]),
                $color
            );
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
