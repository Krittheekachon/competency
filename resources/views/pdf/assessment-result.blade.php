<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>ผลการประเมินสมรรถนะ</title>
    <style>
        @page { margin: 22px 32px 46px; }
        * { font-family: 'Sarabun', 'DejaVu Sans', sans-serif; }
        body { font-size: 12px; line-height: 1.7; color: #1f2937; }
        h1 { font-size: 19px; line-height: 1.4; margin: 0 0 2px; }
        .muted { color: #6b7280; font-size: 11px; }
        .header { border-bottom: 2px solid #b91c1c; padding-bottom: 6px; margin-bottom: 8px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .meta td { padding: 2px 6px; vertical-align: top; line-height: 1.7; }
        .meta .label { color: #6b7280; width: 92px; }
        .chart { text-align: center; margin: 0; }
        .chart img { width: 100%; max-width: 540px; }
        .legend { text-align: center; margin-bottom: 7px; font-size: 10px; color: #4b5563; }
        .legend .swatch-line { display: inline-block; width: 18px; height: 3px; background: #0f766e; vertical-align: middle; margin-right: 4px; }
        .legend .swatch-dash { display: inline-block; width: 18px; border-top: 2px dashed #d97706; vertical-align: middle; margin-right: 4px; }
        table.result { width: 100%; border-collapse: collapse; }
        table.result thead { display: table-header-group; }
        table.result tr { page-break-inside: avoid; }
        table.result th, table.result td { border: 1px solid #d1d5db; padding: 3px 6px; line-height: 1.45; font-size: 11px; }
        table.result th { background: #f3f4f6; text-align: left; font-weight: 700; }
        table.result td.num, table.result th.num { text-align: center; width: 74px; }
        table.result td.name { width: auto; }
        .type { color: #6b7280; font-size: 9px; }
        .diff-neg { background: #fee2e2; color: #991b1b; font-weight: 700; }
        .diff-zero { color: #6b7280; }
        .diff-pos { color: #1f2937; }
        .summary { margin-top: 9px; padding: 7px 12px; border: 1px solid #e5e7eb; border-left: 3px solid #b91c1c; background: #fafafa; font-size: 11px; }
        .summary-title { font-weight: 700; margin-bottom: 3px; }
        .summary-list { margin: 0; padding-left: 18px; }
        .summary-ok { color: #065f46; }
        .page-footer { position: fixed; bottom: 0; left: 0; right: 0; padding-top: 4px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 9px; line-height: 1.5; }
    </style>
</head>
<body>
    <div class="header">
        <h1>ผลการประเมินสมรรถนะ</h1>
        <div class="muted">คณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น</div>
    </div>

    <table class="meta">
        <tr>
            <td class="label">ชื่อ-นามสกุล</td>
            <td>{{ trim(($user->title ?: '').$user->name) }}</td>
            <td class="label">ตำแหน่ง</td>
            <td>{{ $user->position }}</td>
        </tr>
        <tr>
            <td class="label">ระดับ</td>
            <td>{{ $user->level }}</td>
            <td class="label">สังกัด</td>
            <td>{{ trim(implode(' > ', array_filter($organization))) ?: $user->department }}</td>
        </tr>
        <tr>
            <td class="label">รอบประเมิน</td>
            <td colspan="3">{{ $round->name }}</td>
        </tr>
    </table>

    @if (! empty($chartPath))
        <div class="chart">
            <img src="{{ str_replace('\\', '/', $chartPath) }}">
        </div>
        <div class="legend">
            <span class="swatch-line"></span>ผลประเมิน
            &nbsp;&nbsp;
            <span class="swatch-dash"></span>ระดับคาดหวัง
        </div>
    @endif

    @foreach (array_chunk($rows, 6, true) as $chunkIndex => $chunk)
        <div @if ($chunkIndex > 0) style="page-break-before: always;" @endif>
            <table class="result">
                <thead>
                    <tr>
                        <th class="num">ลำดับ</th>
                        <th>สมรรถนะ</th>
                        <th class="num">ระดับคาดหวัง</th>
                        <th class="num">ผลประเมิน</th>
                        <th class="num">ส่วนต่าง</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($chunk as $index => $row)
                        @php
                            $diff = ($row['actual'] !== null && $row['expected'] !== null)
                                ? (float) $row['actual'] - (float) $row['expected']
                                : null;
                            $diffClass = $diff === null ? '' : ($diff < 0 ? 'diff-neg' : ($diff == 0.0 ? 'diff-zero' : 'diff-pos'));
                        @endphp
                        <tr>
                            <td class="num">{{ $index + 1 }}</td>
                            <td class="name">
                                {{ $row['name'] }}
                                <div class="type">{{ $row['code'] }} · {{ $row['type'] }}</div>
                            </td>
                            <td class="num">{{ $row['expected'] !== null ? number_format((float) $row['expected'], 2) : '-' }}</td>
                            <td class="num">{{ $row['actual'] !== null ? number_format((float) $row['actual'], 2) : '-' }}</td>
                            <td class="num {{ $diffClass }}">
                                @if ($diff !== null)
                                    {{ number_format($diff, 2) }}
                                @else
                                    -
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach
    <div class="summary">
        @if (($summary['belowCount'] ?? 0) === 0)
            <div class="summary-title summary-ok">ผ่านทุกข้อตามเกณฑ์ที่กำหนด</div>
        @else
            <div class="summary-title">ต่ำกว่าเกณฑ์ {{ $summary['belowCount'] }} จาก {{ $summary['total'] }} ข้อ</div>
            <div>
                สมรรถนะที่ขาดมากที่สุด:
                {{ collect($summary['worst'])->map(fn ($item) => $item['name'].' ('.number_format($item['diff'], 2).')')->implode(', ') }}
            </div>
        @endif
    </div>

    <div class="page-footer">
        ส่งออกเมื่อ {{ $exportedAt->format('d/m/Y H:i') }} น. โดยระบบ Competency & IDP คณะวิศวกรรมศาสตร์
    </div>
</body>
</html>
