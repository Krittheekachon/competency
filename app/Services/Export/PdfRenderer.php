<?php

namespace App\Services\Export;

use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;

/**
 * mPDF wrapper: unlike DomPDF it shapes Thai combining marks correctly
 * (e.g. "ต่ำกว่าเกณฑ์", "เจ้าหน้าที่" keep their tone marks in place).
 */
class PdfRenderer
{
    public function make(string $view, array $data): Mpdf
    {
        $defaultConfig = (new ConfigVariables())->getDefaults();
        $fontDirs = $defaultConfig['fontDir'];
        $fontData = (new FontVariables())->getDefaults()['fontdata'];

        $mpdf = new Mpdf([
            // Isolate metrics from the older Sarabun files without a zero-width space.
            'tempDir' => storage_path('app/mpdf/sarabun-zwsp-v1'),
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 16,
            'basepath' => base_path(),
            'fontDir' => array_merge($fontDirs, [resource_path('fonts')]),
            'fontdata' => $fontData + [
                'sarabun' => [
                    'R' => 'Sarabun-Regular.ttf',
                    'B' => 'Sarabun-Bold.ttf',
                    // Position Thai vowels and tone marks using the font's OpenType tables.
                    'useOTL' => 0xFF,
                ],
            ],
            'default_font' => 'sarabun',
            'default_font_size' => 11,
        ]);

        $mpdf->WriteHTML(view($view, $data)->render());

        return $mpdf;
    }

    public function download(Mpdf $pdf, string $filename): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $content = $pdf->Output('', 'S');

        return response()->streamDownload(function () use ($content): void {
            echo $content;
        }, $filename, ['Content-Type' => 'application/pdf']);
    }

    public function content(Mpdf $pdf): string
    {
        return $pdf->Output('', 'S');
    }
}
