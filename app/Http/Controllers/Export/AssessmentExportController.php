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
    /** Excel: one sheet per organisational level below the selected export scope. */
    /** Excel: academic/management use the academic template; support splits by งาน. */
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
        abort_if($people === [], 404);

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('TH Sarabun New')->setSize(14);
        $first = true;

        foreach ($this->excelSheets($people) as $sheetData) {
            $sheet = $first ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
            $first = false;
            $this->fillScoreSheet(
                $sheet,
                $this->excelSheetTitle($sheetData['title'], $spreadsheet),
                $sheetData['kind'],
                $round,
                $competencies,
                $sheetData['people'],
                $scores
            );
        }

        $spreadsheet->setActiveSheetIndex(0);
        $filename = $this->export->filename('คะแนนบุคลากร', $round, 'xlsx');

        return response()->streamDownload(function () use ($spreadsheet): void {
            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /** @return array<int, array{title:string, kind:string, people:array}> */
    private function excelSheets(array $people): array
    {
        $management = [];
        $academic = [];
        $support = [];

        foreach ($people as $person) {
            $workline = trim((string) ($person['organization']['workline'] ?? ''));
            if ($workline === 'สายบริหาร') {
                $management[] = $person;
                continue;
            }
            if ($workline === 'สายวิชาการ') {
                $academic[] = $person;
                continue;
            }
            $support[] = $person;
        }

        $sheets = [];

        if ($management !== []) {
            $sheets[] = ['title' => 'คะแนนระดับผู้บริหาร', 'kind' => 'executive', 'people' => $management];
        }

        if ($academic !== []) {
            $sheets[] = ['title' => 'อาจารย์ (รวม)', 'kind' => 'academic', 'people' => $academic];
            $groups = [];
            foreach ($academic as $person) {
                $division = trim((string) ($person['organization']['division'] ?? '')) ?: 'ไม่ระบุภาควิชา';
                $groups[$division][] = $person;
            }
            ksort($groups);
            foreach ($groups as $division => $group) {
                $sheets[] = ['title' => $division, 'kind' => 'academic', 'people' => $group];
            }
        }

        if ($support !== []) {
            $sheets[] = ['title' => 'สนับสนุน (รวม)', 'kind' => 'support', 'people' => $support];
            $groups = [];
            foreach ($support as $person) {
                $unit = trim((string) ($person['organization']['unit'] ?? ''));
                $work = trim((string) ($person['organization']['work'] ?? ''));
                $label = $unit !== '' ? $unit : ($work !== '' ? $work : 'ไม่ระบุหน่วยงาน');
                $groups[$label][] = $person;
            }
            ksort($groups);
            foreach ($groups as $label => $group) {
                $sheets[] = ['title' => $label, 'kind' => 'support', 'people' => $group];
            }
        }

        return $sheets;
    }

    private function excelSheetTitle(string $label, Spreadsheet $spreadsheet): string
    {
        $title = preg_replace('/[\\\\\\/\\?\\*\\[\\]:]+/u', ' ', $label) ?? $label;
        $title = trim(mb_substr($title, 0, 28)) ?: 'ผลการประเมิน';

        $existing = [];
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            $existing[] = $sheet->getTitle();
        }

        $candidate = $title;
        $index = 2;
        while (in_array($candidate, $existing, true)) {
            $candidate = mb_substr($title, 0, 26).' '.$index;
            $index++;
        }

        return $candidate;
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

        $archiveLabel = match ($scope) {
            'all' => 'ทั้งคณะ',
            'user' => 'บุคลากรที่เลือก',
            default => implode(', ', array_map('strval', $ids)),
        };

        return $this->zipOfPeople($round, $people, $scope, $archiveLabel);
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
            'actual' => (isset($scores[$competency['id']]) && (float) $scores[$competency['id']] > 0) ? $scores[$competency['id']] : null,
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
        $summary = ['total' => count($rows), 'assessedCount' => count($actualValues), 'belowCount' => count($below), 'worst' => $worst];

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

    private function zipOfPeople(object $round, array $people, string $scope, string $archiveLabel): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'assessment-export-');
        if ($path === false) {
            throw new \RuntimeException('Cannot create temporary assessment archive.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            @unlink($path);
            throw new \RuntimeException('Cannot open temporary assessment archive.');
        }

        $dropLevels = match ($scope) {
            'workline' => 1,
            'division' => 2,
            'work' => 3,
            'unit', 'user' => 4,
            default => 0,
        };
        $used = [];
        $directories = [];

        try {
            foreach ($people as $person) {
                $folder = $this->zipFolder($person['organization'] ?? [], $dropLevels);
                $directory = '';
                foreach (array_filter(explode('/', $folder)) as $segment) {
                    $directory .= $segment.'/';
                    if (! isset($directories[$directory])) {
                        if (! $zip->addEmptyDir($directory, \ZipArchive::FL_ENC_UTF_8)) {
                            throw new \RuntimeException('Cannot add assessment archive directory.');
                        }
                        $directories[$directory] = true;
                    }
                }
                // Explorer's ZIP reader rejects long UTF-8 entry paths even when
                // the number of Thai characters is below the Windows path limit.
                // Round/scope are already in the archive name; keep entries short.
                $suffix = '_'.$person['user']->id.'.pdf';
                $name = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', '', $person['user']->name) ?: 'person';
                $budget = 240 - ($folder === '' ? 0 : strlen($folder) + 1) - strlen($suffix);
                $filename = rtrim(mb_strcut($name, 0, $budget, 'UTF-8'), ' .').$suffix;
                $key = ltrim($folder.'/'.$filename, '/');
                if (isset($used[$key])) {
                    $filename = preg_replace('/\.pdf$/u', '_'.$person['user']->id.'.pdf', $filename);
                    $key = ltrim($folder.'/'.$filename, '/');
                }
                $used[$key] = true;

                if (! $zip->addFromString($key, $this->pdfRenderer->content($this->pdfForPerson($round, $person)), \ZipArchive::FL_ENC_UTF_8)) {
                    throw new \RuntimeException('Cannot add assessment PDF to archive.');
                }
                gc_collect_cycles();
            }

            if (! $zip->close()) {
                throw new \RuntimeException('Cannot finish assessment archive.');
            }
        } catch (\Throwable $exception) {
            unset($zip);
            @unlink($path);
            throw $exception;
        }
        clearstatcache(true, $path);

        $check = new \ZipArchive();
        if ($check->open($path, \ZipArchive::CHECKCONS) !== true) {
            @unlink($path);
            throw new \RuntimeException('Assessment archive failed integrity check.');
        }
        $complete = $check->numFiles === count($people) + count($directories);
        $check->close();
        if (! $complete) {
            @unlink($path);
            throw new \RuntimeException('Assessment archive contains missing PDFs.');
        }

        return response()->download($path, $this->export->filename($archiveLabel, $round, 'zip'), ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend(true);
    }

    /** Folder path inside the ZIP: support keeps ฝ่าย > งาน > หน่วย, academic keeps ภาควิชา, management uses its workline folder. */
    private function zipFolder(array $organization, int $dropLevels): string
    {
        $workline = trim((string) ($organization['workline'] ?? ''));

        $segments = match ($workline) {
            'สายบริหาร' => [$workline],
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

        $segments = array_slice($segments, $dropLevels);
        $folder = implode('/', $segments);
        // Preserve readable organization names. Reserve room for a short PDF
        // filename rather than encoding/truncating the organization hierarchy.
        if (strlen($folder) > 210) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'scope' => 'ชื่อโฟลเดอร์หน่วยงานยาวเกินขีดจำกัด ZIP ของ Windows กรุณาส่งออกระดับฝ่าย งาน หรือหน่วย',
            ]);
        }

        return $folder;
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
        abort_unless(in_array($scope, ['all', 'workline', 'division', 'work', 'unit', 'user'], true), 422);
        if ($scope === 'all') {
            return array_map(fn (array $row): int => (int) $row['user']->id, $this->export->people($roundId));
        }

        // An empty selection must never reach people(), where [] means the whole round.
        if ($ids === []) {
            return [];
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

                return in_array($value, $ids, true);
            })
            ->map(fn (array $row): int => (int) $row['user']->id)
            ->values()->all();
    }

    private function fillScoreSheet($sheet, string $title, string $kind, object $round, array $competencies, array $people, array $scores): void
    {
        $sheet->setTitle($title);

        $baseHeaders = $kind === 'support'
            ? ['ลำดับ', 'ชื่อ-นามสกุล', 'ชื่อตำแหน่งงาน', 'ประเภทตำแหน่ง', 'ระดับ (แท่ง)', 'สังกัดงาน', 'สังกัดหน่วย']
            : ['ลำดับ', 'ชื่อ-นามสกุล', 'ชื่อตำแหน่งงาน', 'ประเภทตำแหน่ง', 'ระดับ (แท่ง)'];

        // Only the competencies this group was actually assessed on (keeps sheets dense).
        $competencies = array_values(array_filter($competencies, function (array $competency) use ($people, $scores): bool {
            foreach ($people as $person) {
                if (array_key_exists($competency['id'], $scores[(int) $person['user']->id] ?? [])) {
                    return true;
                }
            }

            return false;
        }));
        $baseCount = count($baseHeaders);
        $competencyStart = $baseCount + 1;
        $summaryColumns = 2;
        $lastColumn = $competencyStart - 1 + count($competencies) + $summaryColumns;

        // Row 1: document title
        $sheet->mergeCells([1, 1, max($lastColumn, 2), 1]);
        $sheet->setCellValue([1, 1], 'ข้อมูลการประเมินแผนการพัฒนารายบุคคล IDP (Individual Development Plan) '.$title);
        $sheet->getStyle([1, 1])->getFont()->setName('TH Sarabun New')->setBold(true)->setSize(18);
        $sheet->getStyle([1, 1])->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(32);

        // Row 2: group headers (detail / per competency type / summary)
        $sheet->mergeCells([1, 2, $baseCount, 2]);
        $sheet->setCellValue([1, 2], 'รายละเอียด');
        $this->paintBand($sheet, 1, 2, $baseCount, 'F2F2F2');

        $groups = ['CC' => [], 'FC' => [], 'MC' => []];
        $columnTypes = [];
        foreach ($competencies as $index => $competency) {
            $type = in_array($competency['type'], ['FC1', 'FC2'], true) ? 'FC' : $competency['type'];
            $type = in_array($type, ['CC', 'FC', 'MC'], true) ? $type : 'CC';
            $groups[$type][] = $index;
            $columnTypes[$index] = $type;
        }

        $labels = [
            'CC' => 'สมรรถนะหลัก (Core Competency : CC)',
            'FC' => 'สมรรถนะประจำตำแหน่ง (Functional Competency : FC)',
            'MC' => 'สมรรถนะทางการบริหาร (Managerial Competency : MC)',
        ];
        $colors = ['CC' => 'FFF2CC', 'FC' => 'DDEBF7', 'MC' => 'FCE4D6'];

        foreach ($groups as $type => $indexes) {
            if ($indexes === []) {
                continue;
            }
            $from = $competencyStart + min($indexes);
            $to = $competencyStart + max($indexes);
            $sheet->mergeCells([$from, 2, $to, 2]);
            $sheet->setCellValue([$from, 2], $labels[$type]);
            $this->paintBand($sheet, $from, 2, $to, $colors[$type]);
        }

        $summaryStart = $competencyStart + count($competencies);
        $sheet->mergeCells([$summaryStart, 2, $lastColumn, 2]);
        $sheet->setCellValue([$summaryStart, 2], 'สรุป');
        $this->paintBand($sheet, $summaryStart, 2, $lastColumn, 'E2EFDA');

        // Row 3: column headers
        foreach ($baseHeaders as $index => $header) {
            $sheet->setCellValue([$index + 1, 3], $header);
        }
        foreach ($competencies as $index => $competency) {
            $column = $competencyStart + $index;
            $sheet->setCellValue([$column, 3], '(' . ($index + 1) . ') ' . $competency['name']);
            $sheet->getColumnDimensionByColumn($column)->setWidth(16);
        }
        $sheet->setCellValue([$summaryStart, 3], 'จำนวนสมรรถนะที่ผ่าน');
        $sheet->setCellValue([$summaryStart + 1, 3], '% ที่ผ่าน');
        $sheet->getColumnDimensionByColumn($summaryStart)->setWidth(16);
        $sheet->getColumnDimensionByColumn($summaryStart + 1)->setWidth(10);

        $sheet->getStyle([1, 3, max($lastColumn, 1), 3])->getFont()->setName('TH Sarabun New')->setBold(true)->setSize(14);
        $sheet->getStyle([1, 3, max($lastColumn, 1), 3])->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('EDEDED');
        $sheet->getStyle([1, 3, max($lastColumn, 1), 3])->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)
            ->setVertical(Alignment::VERTICAL_CENTER)
            ->setWrapText(true);
        $sheet->getStyle([1, 2, max($lastColumn, 1), 2])->getFont()->setName('TH Sarabun New')->setBold(true)->setSize(14);
        $sheet->getStyle([1, 2, max($lastColumn, 1), 2])->getAlignment()
            ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(2)->setRowHeight(26);
        foreach ($columnTypes as $index => $type) {
            $this->paintBand($sheet, $competencyStart + $index, 3, $competencyStart + $index, $colors[$type]);
        }
        $this->paintBand($sheet, $summaryStart, 3, $lastColumn, 'E2EFDA');
        $sheet->getRowDimension(3)->setRowHeight(64);

        $employmentTypes = \Illuminate\Support\Facades\DB::table('employment_types')->pluck('name_th', 'id');
        $competencyIds = array_column($competencies, 'id');

        $row = 4;
        foreach ($people as $index => $person) {
            $user = $person['user'];
            $organization = $person['organization'];

            $values = [
                $index + 1,
                trim(($user->title ?: '').$user->name),
                $user->position,
                $employmentTypes[$user->employment_type_id] ?? '',
                $user->level,
            ];
            if ($kind === 'support') {
                $values[] = $organization['work'] ?? '';
                $values[] = $organization['unit'] ?? '';
            }

            foreach ($values as $offset => $value) {
                $sheet->setCellValue([$offset + 1, $row], $value);
            }

            $userScores = $scores[(int) $user->id] ?? [];
            $expected = $this->export->expected($user, $competencyIds, (int) $round->id);
            $passed = 0;
            $counted = 0;

            foreach ($competencies as $competency) {
                $column = $competencyStart + array_search($competency, $competencies, true);
                $value = $userScores[$competency['id']] ?? null;
                if ($value !== null && (float) $value <= 0) {
                    $value = null;
                }
                $cell = $sheet->getCell([$column, $row]);
                $cell->setValue($value);
                $cell->getStyle()->getNumberFormat()->setFormatCode('0');

                $expectedLevel = $expected[$competency['id']] ?? null;
                if ($expectedLevel !== null && $value !== null && (float) $value > 0) {
                    $counted++;
                    if ((float) $value >= (float) $expectedLevel) {
                        $passed++;
                    }
                }
            }

            $sheet->setCellValue([$summaryStart, $row], $counted > 0 ? $passed.'/'.$counted : '-');
            $sheet->setCellValue([$summaryStart + 1, $row], $counted > 0 ? $passed / $counted : null);
            $sheet->getStyle([$summaryStart + 1, $row])->getNumberFormat()->setFormatCode('0%');

            $row++;
        }

        $lastRow = max(4, $row - 1);

        foreach ($columnTypes as $index => $type) {
            $this->paintBand($sheet, $competencyStart + $index, 4, $competencyStart + $index, $colors[$type], $lastRow);
        }
        $this->paintBand($sheet, $summaryStart, 4, $lastColumn, 'E2EFDA', $lastRow);
        $sheet->getStyle([1, 4, max($lastColumn, 1), $lastRow])
            ->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);

        $lastColumnLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(max($lastColumn, 1));
        $sheet->setAutoFilter('A3:'.$lastColumnLetter.$lastRow);
        $freezeColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($competencyStart);

        $widths = [1 => 6, 2 => 28, 3 => 24, 4 => 18, 5 => 18, 6 => 22, 7 => 22];
        foreach ($widths as $columnIndex => $width) {
            if ($columnIndex <= $baseCount) {
                $sheet->getColumnDimensionByColumn($columnIndex)->setWidth($width);
            }
        }
    }

    private function paintBand($sheet, int $fromColumn, int $row, int $toColumn, string $rgb, ?int $toRow = null): void
    {
        $sheet->getStyle([$fromColumn, $row, $toColumn, $toRow ?? $row])->getFill()
            ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($rgb);
    }
}
