<?php

namespace App\Services\Export;

/**
 * Draws a radar (spider) chart with GD so DomPDF can embed it as a PNG.
 * Labels are short codes on purpose: GD renders Latin text reliably, Thai shaping is not guaranteed.
 */
class RadarChartService
{
    private const SIZE = 460;

    private const CENTER = 230;

    private const RADIUS = 150;

    /** @return string absolute PNG path */
    public function render(array $labels, array $actual, array $expected = [], ?string $caption = null): string
    {
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $white);

        $grid = imagecolorallocate($image, 209, 213, 219);
        $axis = imagecolorallocate($image, 229, 231, 235);
        $text = imagecolorallocate($image, 55, 65, 81);
        $actualLine = imagecolorallocate($image, 185, 28, 28);
        $actualFill = imagecolorallocatealpha($image, 185, 28, 28, 105);
        $expectedLine = imagecolorallocate($image, 107, 114, 128);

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

            $this->polygon($image, $points, $level === 5 ? $grid : $axis, $level === 5 ? 2 : 1);
        }

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            imageline(
                $image,
                self::CENTER,
                self::CENTER,
                (int) round(self::CENTER + self::RADIUS * cos($angle)),
                (int) round(self::CENTER + self::RADIUS * sin($angle)),
                $axis
            );
        }

        $this->series($image, $expected, $expectedLine, null, 1, $step, $count, true);
        $this->series($image, $actual, $actualLine, $actualFill, 2, $step, $count, false);

        $font = base_path('resources/fonts/Sarabun-Regular.ttf');
        $bold = base_path('resources/fonts/Sarabun-Bold.ttf');

        for ($i = 0; $i < $count; $i++) {
            $angle = deg2rad(-90 + $i * $step);
            $x = self::CENTER + (self::RADIUS + 24) * cos($angle);
            $y = self::CENTER + (self::RADIUS + 24) * sin($angle);
            $label = (string) ($labels[$i] ?? '');
            $box = imagettfbbox(11, 0, $font, $label);
            $width = abs($box[2] - $box[0]);
            imagettftext($image, 11, 0, (int) round($x - $width / 2), (int) round($y + 4), $text, $font, $label);
        }

        if ($caption) {
            $box = imagettfbbox(13, 0, $bold, $caption);
            imagettftext($image, 13, 0, (int) round((self::SIZE - abs($box[2] - $box[0])) / 2), 26, $text, $bold, $caption);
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

    private function series($image, array $values, int $line, ?int $fill, int $thickness, float $step, int $count, bool $dashed): void
    {
        $points = [];
        $hasValue = false;

        for ($i = 0; $i < $count; $i++) {
            $value = $values[$i] ?? null;
            if ($value === null) {
                $value = 0;
            } else {
                $hasValue = true;
            }

            $ratio = max(0, min(5, (float) $value)) / 5;
            $angle = deg2rad(-90 + $i * $step);
            $points[] = self::CENTER + self::RADIUS * $ratio * cos($angle);
            $points[] = self::CENTER + self::RADIUS * $ratio * sin($angle);
        }

        if (! $hasValue) {
            return;
        }

        if ($fill !== null) {
            imagefilledpolygon($image, array_map('intval', $points), $count, $fill);
        }

        $this->polygon($image, $points, $line, $thickness, $dashed);
    }

    private function polygon($image, array $points, int $color, int $thickness = 1, bool $dashed = false): void
    {
        $count = count($points) / 2;

        for ($i = 0; $i < $count; $i++) {
            $next = ($i + 1) % $count;
            $x1 = (int) round($points[$i * 2]);
            $y1 = (int) round($points[$i * 2 + 1]);
            $x2 = (int) round($points[$next * 2]);
            $y2 = (int) round($points[$next * 2 + 1]);

            if ($dashed) {
                $this->dashedLine($image, $x1, $y1, $x2, $y2, $color);
                continue;
            }

            imagesetthickness($image, $thickness);
            imageline($image, $x1, $y1, $x2, $y2, $color);
        }

        imagesetthickness($image, 1);
    }

    private function dashedLine($image, int $x1, int $y1, int $x2, int $y2, int $color): void
    {
        $length = max(1, (int) round(sqrt(($x2 - $x1) ** 2 + ($y2 - $y1) ** 2)));
        $dash = 8;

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
