<?php

namespace App\Services\Export;

/**
 * Server-side twin of CompetencySpiderChart.vue for PDF output.
 * Axes are numbered (1..n) and coloured by competency type; the numbered table
 * under the chart lists the full competency names, so Thai words never break
 * mid-word inside the image.
 */
class RadarChartService
{
    private const WIDTH = 720;

    private const HEIGHT = 560;

    private const CX = 360;

    private const CY = 268;

    private const RADIUS = 185;

    /** @param array<int, string> $labels axis captions (numbers) */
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

            $label = trim((string) ($labels[$i] ?? (string) ($i + 1)));
            $color = $typeColors[strtoupper((string) ($types[$i] ?? 'CC'))] ?? $dark;

            $box = imagettfbbox(16, 0, $bold, $label);
            $width = abs($box[2] - $box[0]);
            $x = max(8, min(self::WIDTH - $width - 8, $anchorX - $width / 2));
            $y = max(20, min(self::HEIGHT - 8, $anchorY + 6));
            imagettftext($image, 16, 0, (int) round($x), (int) round($y), $color, $bold, $label);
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
