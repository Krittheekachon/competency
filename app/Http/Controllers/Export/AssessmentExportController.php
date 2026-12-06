<?php

namespace App\Http\Controllers\Export;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Export\AssessmentExportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AssessmentExportController extends Controller
{
    public function __construct(private AssessmentExportService $export, private \App\Services\Export\PdfRenderer $pdfRenderer) {}

    /** Excel: supervisor and employee score sheets for one round. */
    public function excel(Request $request): StreamedResponse
    {
        $roundId = (int) $request->query('round');
        abort_unless($roundId > 0, 404);

        $round = $this->export->round($roundId);
        abort_unless($round, 404);

        $scope = (string) $request->query('scope', 'all');
        $ids = $this->queryIds($request, $scope);
        $userIds = $this->resolveUserIds($roundId, $scope, $ids);
        if ($scope !== 'all' && $userIds === []) {
            abort(404);
        }

        $scores = $this->export->scores($roundId);
        $competencyIds = collect($scores)->flatMap(fn (array $rows): array => array_keys($rows))->unique()->values()->all();
        $competencies = $this->export->competencies($roundId, $competencyIds);
        $people = $this->export->people($roundId, $userIds);

        $spreadsheet = new Spreadsheet();
        $supervisors = array_values(array_filter($people, fn (array $row): bool => in_array($row['role'], ['dept_head', 'supervisor'], true)));
        $employees = array_values(array_filter($people, fn (array $row): bool => ! in_array($row['role'], ['dept_head', 'supervisor'], true)));

        $this->fillSheet($spreadsheet->getActiveSheet(), 'คะแนนระดับหัวหน้างาน', $round, $competencies, $supervisors, $scores);
        $this->fillSheet($spreadsheet->createSheet(), 'คะแนนระดับพนักงาน', $round, $competencies, $employees, $scores);

        $spreadsheet->setActiveSheetIndex(0);
        $filename = $this->export->filename('คะแนนบุคลากร', $round, 'xlsx');

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** PDF: one person, a selection, or a whole scope (zip when more than one). */
    public function pdf(Request $request)
    {
        $roundId = (int) $request->query('round');
        $scope = (string) $request->query('scope', 'user');
        $mode = (string) $request->query('mode', 'individual');
        $ids = $this->queryIds($request, $scope);
        abort_unless($roundId > 0, 404);

        $round = $this->export->round($roundId);
        abort_unless($round, 404);

        $userIds = $this->resolveUserIds($roundId, $scope, $ids);
        if ($scope !== 'all' && $userIds === []) {
            abort(404);
        }

        $people = $this->export->people($roundId, $userIds);
        abort_if($people === [], 404);
        \Illuminate\Support\Facades\Log::info('PDFDEBUG', ['scope' => $scope, 'ids' => $userIds, 'people' => count($people)]);

        if ($mode === 'summary') {
            return $this->summaryPdf($round, $people, $this->export->scores((int) $round->id), $scope, $ids, (string) $request->query('label', ''));
        }
        if (count($people) === 1) {
            $person = $people[0];

            return $this->pdfRenderer->download($this->pdfForPerson($round, $person), $this->export->filename($person['user']->name, $round, 'pdf'));
        }

        return $this->zipOfPeople($round, $people, $scope);
    }

    /** Employee export: the signed-in user's own self assessment. */
    public function employeePdf(Request $request)
    {
        $user = $request->user();
        $roundId = (int) $request->query('round') ?: (int) DB::table('assessment_rounds')
            ->where('is_active', true)->orderByDesc('year')->orderByDesc('id')->value('id');
        $round = $this->export->round($roundId);
        abort_unless($round, 404);

        $person = [
            'user' => $user,
            'role' => (string) ($user->role?->key ?? ''),
            'organization' => ['division' => '', 'work' => '', 'unit' => ''],
        ];

        return $this->pdfRenderer->download($this->pdfForPerson($round, $person), $this->export->filename($user->name, $round, 'pdf'));
    }

    /** People who have assessments in a round, for the HR export picker. */
    public function people(Request $request): \Illuminate\Http\JsonResponse
    {
        $roundId = (int) $request->query('round');
        abort_unless($roundId > 0, 404);

        return response()->json([
            'people' => array_map(fn (array $row): array => [
                'id' => (int) $row['user']->id,
                'name' => trim(($row['user']->title ?: '').$row['user']->name),
                'position' => $row['user']->position,
                'workline' => $row['organization']['workline'] ?? '',
                'division' => $row['organization']['division'] ?? '',
                'work' => $row['organization']['work'] ?? '',
                'unit' => $row['organization']['unit'] ?? '',
            ], $this->export->people($roundId)),
        ]);
    }
    private function pdfForPerson(object $round, array $person): \Mpdf\Mpdf
    {
        $user = $person['user'];
        $scores = $this->export->scores((int) $round->id)[(int) $user->id] ?? [];
        $competencies = $this->export->competencies((int) $round->id, array_keys($scores));
        $expected = $this->export->expected($user, array_keys($scores), (int) $round->id);

        $rows = array_map(fn (array $competency): array => [
            'code' => $competency['code'],
            'name' => $competency['name'],
            'type' => $competency['type'],
            'expected' => $expected[$competency['id']] ?? null,
            'actual' => $scores[$competency['id']] ?? null,
        ], $competencies);

        $actualValues = array_filter(array_column($rows, 'actual'), fn ($value) => $value !== null);
        $chartPath = null;
        if (count($rows) >= 3) {
            $chartRows = array_slice($rows, 0, 6);
            $chartLabels = [];
            foreach ($chartRows as $chartIndex => $chartRow) {
                $chartLabels[] = ($chartIndex + 1).' '.$chartRow['type'].' '.$chartRow['name'];
            }
            $chartPath = app(\App\Services\Export\RadarChartService::class)->render(
                $chartLabels,
                array_map(fn (array $row) => $row['actual'], $chartRows),
                array_map(fn (array $row) => $row['expected'], $chartRows),
                array_map(fn (array $row): string => $row['type'], $chartRows)
            );
        }

        if ($chartPath !== null) {
            $this->grayscalePng($chartPath);
        }

        $employmentType = $user->employment_type_id
            ? DB::table('employment_types')->where('id', $user->employment_type_id)->value('name_th')
            : null;
        $employmentType = $employmentType ?: ($user->sso_position_type_name ?: '');
        $below = [];
        foreach ($rows as $row) {
            if ($row['actual'] === null || $row['expected'] === null) {
                continue;
            }
            $delta = round((float) $row['actual'] - (float) $row['expected'], 2);
            if ($delta < 0) {
                $below[] = ['name' => $row['name'], 'diff' => $delta];
            }
        }
        $worst = [];
        if ($below !== []) {
            $min = min(array_column($below, 'diff'));
            foreach ($below as $item) {
                if (abs($item['diff'] - $min) < 0.0001) {
                    $worst[] = $item;
                }
            }
        }
        $summary = ['total' => count($rows), 'belowCount' => count($below), 'worst' => $worst];

        return $this->makePdf('pdf.assessment-result', [
            'round' => $round,
            'user' => $user,
            'organization' => $person['organization'],
            'rows' => $rows,
            'average' => $actualValues === [] ? null : array_sum($actualValues) / count($actualValues),
            'exportedAt' => now(),
            'chartPath' => $chartPath,
            'employmentType' => $employmentType,
            'summary' => $summary,
        ]);
    }

    /** One merged report for every selected person. */
    private function summaryPdf(object $round, array $people, array $scores, string $scope, array $ids, string $label = '')
    {
        $competencies = [];
        foreach ($this->export->competencies((int) $round->id) as $competency) {
            $type = in_array($competency['type'], ['FC1', 'FC2'], true) ? 'FC' : $competency['type'];
            $competencies[$competency['id']] = [
                'id' => $competency['id'],
                'code' => $competency['code'],
                'name' => $competency['name'],
                'type' => in_array($type, ['CC', 'FC', 'MC'], true) ? $type : 'CC',
                'den' => 0,
                'met' => 0,
                'miss1' => 0,
                'miss2' => 0,
                'gap' => 0.0,
            ];
        }

        $assessedPeople = 0;
        $competencySets = [];

        foreach ($people as $person) {
            $user = $person['user'];
            $userScores = $scores[(int) $user->id] ?? [];
            $scored = array_filter($userScores, fn ($value): bool => (float) $value > 0);
            if ($scored === []) {
                continue;
            }

            $assessedPeople++;
            $expected = $this->export->expected($user, array_keys($scored), (int) $round->id);
            $set = array_map('intval', array_keys($scored));
            sort($set);
            $competencySets[] = implode(',', $set);

            foreach ($scored as $competencyId => $value) {
                if (! isset($competencies[$competencyId])) {
                    continue;
                }
                $expectedLevel = $expected[$competencyId] ?? null;
                if ($expectedLevel === null) {
                    continue;
                }

                $gap = (float) $expectedLevel - (float) $value;
                $competencies[$competencyId]['den']++;
                if ($gap <= 0) {
                    $competencies[$competencyId]['met']++;
                } elseif ($gap <= 1) {
                    $competencies[$competencyId]['miss1']++;
                } else {
                    $competencies[$competencyId]['miss2']++;
                }
                if ($gap > 0) {
                    $competencies[$competencyId]['gap'] += $gap;
                }
            }
        }

        $rows = [];
        foreach ($competencies as $competency) {
            if ($competency['den'] === 0) {
                continue;
            }
            $percent = $competency['met'] / $competency['den'] * 100;
            $rows[] = $competency + ['percent' => $percent];
        }

        usort($rows, fn (array $a, array $b): int => $a['percent'] <=> $b['percent'] ?: $b['gap'] <=> $a['gap']);

        $limit = count($rows) >= 6 ? 3 : max(1, intdiv(count($rows), 2));
        $best = $this->boundarySlice(array_reverse($rows), $limit, true);
        $bestIds = array_column($best, 'id');
        $worstCandidates = array_values(array_filter(
            $rows,
            fn (array $row): bool => ! in_array($row['id'], $bestIds, true)
        ));
        $worst = $this->boundarySlice($worstCandidates, min($limit, count($worstCandidates)), false);

        $allEqual = $rows !== [] && abs($rows[0]['percent'] - $rows[count($rows) - 1]['percent']) < 0.0001;
        if ($allEqual) {
            $best = [];
            $worst = [];
        }
        $bestOverflow = max(0, count($best) - 6);
        $worstOverflow = max(0, count($worst) - 6);
        $best = array_slice($best, 0, 6);
        $worst = array_slice($worst, 0, 6);
        $labels = [];
        $percents = [];
        $types = [];
        foreach ($rows as $index => $row) {
            $labels[] = ($index + 1).' '.$row['type'].' '.$row['name'];
            $percents[] = $row['percent'];
            $types[] = $row['type'];
        }

        $chartType = 'bars';
        $chartPath = null;

        if ($rows !== []) {
            $chartService = app(\App\Services\Export\RadarChartService::class);
            $uniqueSets = array_unique($competencySets);
            $chartType = count($rows) >= 3 && count($rows) <= 8 && count($uniqueSets) === 1 ? 'radar' : 'bars';
            $chartPath = $chartType === 'radar'
                ? $chartService->renderPercent($labels, $percents, $types)
                : $chartService->renderBars($labels, $percents, $types);
        }

        $unitLabel = trim($label) !== ''
            ? trim($label)
            : match ($scope) {
                'all' => 'ทั้งคณะ',
                'user' => 'บุคลากรที่เลือก',
                default => implode(', ', array_map('strval', $ids)),
            };

        return $this->pdfRenderer->download($this->makePdf('pdf.assessment-summary', [
            'round' => $round,
            'unitLabel' => $unitLabel,
            'scope' => $scope,
            'rows' => $rows,
            'assessedPeople' => $assessedPeople,
            'totalPeople' => count($people),
            'best' => $best,
            'worst' => $worst,
            'bestOverflow' => $bestOverflow,
            'worstOverflow' => $worstOverflow,
            'allEqual' => $allEqual,
            'chartPath' => $chartPath,
            'chartType' => $chartType,
            'exportedAt' => now(),
        ]), $this->export->filename('ผลการประเมินสรุปรวม_'.$unitLabel, $round, 'pdf'));
    }

    /** Rows at the top/bottom of the list, including every tie at the cut-off. */
    private function boundarySlice(array $rows, int $limit, bool $fromEnd): array
    {
        if ($rows === [] || $limit <= 0) {
            return [];
        }

        $slice = array_slice($rows, 0, $limit);
        $boundary = $slice[count($slice) - 1]['percent'];
        $extra = array_filter(
            array_slice($rows, $limit),
            fn (array $row): bool => abs($row['percent'] - $boundary) < 0.0001
        );

        return array_merge($slice, array_values($extra));
    }

    private function average(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    private function grayscalePng(string $path): void
    {
        if (! is_file($path)) {
            return;
        }

        $image = @imagecreatefrompng($path);
        if ($image === false) {
            return;
        }

        imagefilter($image, IMG_FILTER_GRAYSCALE);
        imagefilter($image, IMG_FILTER_CONTRAST, -45);
        imagepng($image, $path);
        imagedestroy($image);
    }
    private function makePdf(string $view, array $data): \Mpdf\Mpdf
    {
        return $this->pdfRenderer->make($view, $data);
    }

    /** DomPDF only embeds Thai glyphs when the family is registered from a real TTF. */
    private function registerThaiFonts(\Barryvdh\DomPDF\PDF $pdf): void
    {
        $dompdf = $pdf->getDomPDF();
        $options = $dompdf->getOptions();
        $options->setChroot(base_path());
        $options->setFontDir(storage_path('fonts'));
        $options->setFontCache(storage_path('fonts'));

        $metrics = $dompdf->getFontMetrics();
        $metrics->registerFont(
            ['family' => 'Sarabun', 'style' => 'normal', 'weight' => 'normal'],
            base_path('resources/fonts/Sarabun-Regular.ttf')
        );
        $metrics->registerFont(
            ['family' => 'Sarabun', 'style' => 'normal', 'weight' => 'bold'],
            base_path('resources/fonts/Sarabun-Bold.ttf')
        );
    }

    private function zipOfPeople(object $round, array $people, string $scope = 'all'): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'assessment-export-').'.zip';
        $handle = fopen($path, 'wb');
        $zip = new \ZipStream\ZipStream(outputStream: $handle, defaultEnableZeroHeader: true, sendHttpHeaders: false);

        $dropLevels = match ($scope) {
            'workline' => 1,
            'division' => 2,
            'work' => 3,
            'unit', 'user' => 4,
            default => 0,
        };
        $used = [];

        foreach ($people as $person) {
            $folder = $this->zipFolder($person['organization'] ?? [], $dropLevels);
            $filename = $this->export->filename($person['user']->name, $round, 'pdf');
            $key = ltrim($folder.'/'.$filename, '/');
            if (isset($used[$key])) {
                $filename = preg_replace('/\.pdf$/u', '_'.$person['user']->id.'.pdf', $filename);
                $key = ltrim($folder.'/'.$filename, '/');
            }
            $used[$key] = true;

            $zip->addFile($key, $this->pdfRenderer->content($this->pdfForPerson($round, $person)));
            gc_collect_cycles();
        }

        $zip->finish();
        fclose($handle);

        return response()->download($path, $this->export->filename('ทั้งคณะ', $round, 'zip'))
            ->deleteFileAfterSend(true);
    }

    /** Folder path inside the ZIP: support keeps ฝ่าย > งาน > หน่วย, academic keeps ภาควิชา, management stays flat. */
    private function zipFolder(array $organization, int $dropLevels): string
    {
        $workline = trim((string) ($organization['workline'] ?? ''));

        $segments = match ($workline) {
            'สายบริหาร' => [],
            'สายวิชาการ' => [$workline, $organization['division'] ?? ''],
            default => [
                $workline,
                $organization['division'] ?? '',
                $organization['work'] ?? '',
                $organization['unit'] ?? '',
            ],
        };

        $segments = array_values(array_filter(array_map(
            fn ($segment): string => trim(str_replace(['/', '\\', '>', ':'], '-', (string) $segment)),
            $segments
        ), fn (string $segment): bool => $segment !== ''));

        return implode('/', array_slice($segments, $dropLevels));
    }

    /** @param array<int, int> $ids */
    /** @return array<int, int|string> */
    private function queryIds(Request $request, string $scope): array
    {
        $ids = array_values(array_filter((array) $request->query('ids', []), fn ($id) => $id !== '' && $id !== null));

        return $scope === 'user'
            ? array_map('intval', $ids)
            : array_map('strval', $ids);
    }
    private function resolveUserIds(int $roundId, string $scope, array $ids): array
    {
        if ($scope === 'all') {
            return array_map(fn (array $row): int => (int) $row['user']->id, $this->export->people($roundId));
        }

        if (in_array($scope, ['workline', 'division', 'work', 'unit'], true)) {
            return $this->userIdsByOrganization($roundId, $ids, $scope);
        }

        return $ids;
    }
    private function userIdsByOrganization(int $roundId, array $ids, string $scope): array
    {
        return collect($this->export->people($roundId))
            ->filter(function (array $row) use ($ids, $scope): bool {
                $value = $row['organization'][$scope] ?? '';

                return $ids === [] || in_array($value, $ids, true);
            })
            ->map(fn (array $row): int => (int) $row['user']->id)
            ->values()->all();
    }

    private function fillSheet($sheet, string $title, object $round, array $competencies, array $people, array $scores): void
    {
        $sheet->setTitle($title);
        $sheet->mergeCells('A1:'.chr(65 + min(5 + count($competencies), 25)).'1');
        $sheet->setCellValue('A1', 'ข้อมูลการประเมินแผนการพัฒนารายบุคคล IDP ('.$round->name.')');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);

        $headers = ['ลำดับ', 'ชื่อ-นามสกุล', 'ชื่อตำแหน่งงาน', 'ระดับ (แท่ง)', 'ฝ่ายงาน', 'งาน/หน่วย'];
        $column = 7;

        foreach ($competencies as $index => $competency) {
            $sheet->setCellValue([$column, 2], $competency['type']);
            $sheet->setCellValue([$column, 3], ($index + 1).'. '.$competency['name']);
            $sheet->getColumnDimensionByColumn($column)->setWidth(18);
            $column++;
        }

        foreach ($headers as $index => $header) {
            $sheet->setCellValue([$index + 1, 3], $header);
        }

        $sheet->getStyle([1, 3, $column - 1, 3])->getFont()->setBold(true);
        $sheet->getStyle([1, 3, $column - 1, 3])->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('F2F2F2');
        $sheet->getStyle([1, 3, $column - 1, 3])->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setWrapText(true);

        $rowNumber = 4;

        foreach ($people as $index => $person) {
            $user = $person['user'];
            $sheet->setCellValue([1, $rowNumber], $index + 1);
            $sheet->setCellValue([2, $rowNumber], trim(($user->title ?: '').$user->name));
            $sheet->setCellValue([3, $rowNumber], $user->position);
            $sheet->setCellValue([4, $rowNumber], $user->level);
            $sheet->setCellValue([5, $rowNumber], $person['organization']['division']);
            $sheet->setCellValue([6, $rowNumber], trim(($person['organization']['work'] ?? '').' '.($person['organization']['unit'] ?? '')));

            $column = 7;
            foreach ($competencies as $competency) {
                $value = $scores[(int) $user->id][$competency['id']] ?? null;
                $sheet->setCellValue([$column, $rowNumber], $value);
                $column++;
            }

            $rowNumber++;
        }

        $sheet->getStyle([1, 4, $column - 1, max(4, $rowNumber - 1)])
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->freezePane('G4');
    }
}
