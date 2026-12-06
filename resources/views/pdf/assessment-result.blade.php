<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>สรุปผลการประเมินสมรรถนะ</title>
    <style>
        @page { margin: 24px 34px 46px; }
        * { font-family: 'sarabun', sans-serif; }
        body { font-size: 11.5px; line-height: 1.7; color: #000; }
        .official-head { text-align: center; margin-bottom: 8px; }
        .official-head .line1 { font-size: 13.5px; font-weight: 700; line-height: 1.5; }
        .official-head .line2 { font-size: 11.5px; line-height: 1.6; margin-top: 2px; }
        .rule { border-top: 1.2px solid #000; margin: 4px 0 10px; }
        table.meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        table.meta td { padding: 2px 6px; vertical-align: top; line-height: 1.7; }
        table.meta .label { color: #333; width: 96px; }
        .chart { text-align: center; margin: 0; }
        .chart img { width: 100%; max-width: 500px; }
        .legend { text-align: center; margin: 4px 0 10px; font-size: 10px; color: #222; }
        .legend .solid { display: inline-block; width: 20px; height: 2px; background: #000; vertical-align: middle; margin-right: 4px; }
        .legend .dash { display: inline-block; width: 20px; border-top: 2px dashed #000; vertical-align: middle; margin-right: 4px; }
        table.result { width: 100%; border-collapse: collapse; }
        table.result thead { display: table-header-group; }
        table.result tr { page-break-inside: avoid; }
        table.result th, table.result td { border: 1px solid #000; padding: 3px 6px; line-height: 1.5; }
        table.result th { background: #ececec; text-align: left; font-weight: 700; }
        table.result td.num, table.result th.num { text-align: center; }
        .type { color: #444; font-size: 9px; }
        .diff-neg { font-weight: 700; }
        .diff-zero { color: #555; }
                .status { font-size: 11px; font-weight: 400; }
        .status.ok { font-weight: 400; }
        .status.dev { font-weight: 700; }
        .summary { margin-top: 10px; padding: 8px 11px; border: 1px solid #000; }
        .summary-title { font-weight: 700; margin-bottom: 3px; }
        .summary-list { margin: 0; padding-left: 18px; }
        .page-footer { position: fixed; bottom: 0; left: 0; right: 0; padding-top: 4px; border-top: 1px solid #999; color: #333; font-size: 9px; }
    </style>
</head>
<body>
<htmlpagefooter name="pdf-footer">
    <div style="border-top: 1px solid #999; padding-top: 4px; color: #333; font-size: 9px;">
        ส่งออกเมื่อ {{ $exportedAt->format('d/m/Y H:i') }} น. โดยระบบ Competency & IDP คณะวิศวกรรมศาสตร์
    </div>
</htmlpagefooter>
<sethtmlpagefooter name="pdf-footer" value="on" />

    <div class="official-head">
        <div class="line1">สรุปผลการประเมินสมรรถนะ แผนพัฒนารายบุคคล IDP (Individual Development Plan)</div>
        <div class="line2">
            ประเภท {{ $user->workline }} {{ $employmentType }} คณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น ประจำปี {{ $round->year }}
        </div>
    </div>
    <div class="rule"></div>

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
            <td colspan="3">ประจำปี {{ $round->year }}</td>
        </tr>
    </table>

    @if (! empty($chartPath))
        <div class="chart">
            <img src="{{ str_replace('\\', '/', $chartPath) }}">
        </div>
        <div class="legend">—— ผลประเมิน &nbsp;&nbsp;&nbsp; - - ระดับคาดหวัง</div>
    @endif

    <table class="result">
        <thead>
            <tr>
                <th class="num">ลำดับ</th>
                <th>สมรรถนะ</th>
                <th class="num">ระดับคาดหวัง</th>
                <th class="num">ผลประเมิน</th>
                <th class="num">ส่วนต่าง (Gap)</th>
                <th class="num">สถานะ</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $index => $row)
                @php
                    $diff = ($row['actual'] !== null && $row['expected'] !== null)
                        ? (float) $row['actual'] - (float) $row['expected']
                        : null;
                    $diffClass = $diff === null ? '' : ($diff < 0 ? 'diff-neg' : ($diff == 0.0 ? 'diff-zero' : ''));
                    $status = $diff === null ? null : ($diff < 0 ? 'ต้องพัฒนา' : 'ผ่านเกณฑ์');
                @endphp
                <tr>
                    <td class="num">{{ $index + 1 }}</td>
                    <td>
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
                    <td class="num">
                        @if ($status !== null)
                            <span class="status {{ $diff < 0 ? 'dev' : 'ok' }}">{{ $status }}</span>
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="summary">
        @if (($summary['assessedCount'] ?? 0) === 0)
            <div class="summary-title">ยังไม่มีผลการประเมิน</div>
        @elseif (($summary['belowCount'] ?? 0) === 0)
            <div class="summary-title">ผ่านทุกข้อตามเกณฑ์ที่กำหนด</div>
        @else
            <div class="summary-title">ต่ำกว่าเกณฑ์ {{ $summary['belowCount'] }} จาก {{ $summary['total'] }} ข้อ</div>
            <div>
                สมรรถนะที่ขาดมากที่สุด:
                {{ collect($summary['worst'])->map(fn ($item) => $item['name'].' ('.number_format($item['diff'], 2).')')->implode(', ') }}
            </div>
        @endif
    </div></body>
</html>
