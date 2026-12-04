<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>สรุปผลการประเมินระดับหน่วยงาน</title>
    <style>
        @page { margin: 22px 30px 62px; }
        * { font-family: 'Sarabun', 'DejaVu Sans', sans-serif; }
        body { font-size: 11px; line-height: 1.6; color: #1f2937; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        .muted { color: #6b7280; font-size: 10.5px; }
        .header { border-bottom: 2px solid #b91c1c; padding-bottom: 6px; margin-bottom: 8px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
        .meta td { padding: 2px 6px; vertical-align: top; }
        .meta .label { color: #6b7280; width: 100px; }
        .note { margin: 4px 0 8px; padding: 6px 10px; border: 1px solid #fcd34d; background: #fffbeb; color: #92400e; font-size: 10.5px; }
        .chart { text-align: center; margin: 2px 0 0; }
        .chart img { width: 100%; max-width: 520px; }
        .chart-caption { text-align: center; color: #6b7280; font-size: 10px; margin-bottom: 8px; }
        .insights { display: flex; gap: 10px; margin-bottom: 10px; }
        .insight { flex: 1; border: 1px solid #e5e7eb; border-top: 3px solid #0f766e; padding: 7px 10px; background: #fcfcfd; }
        .insight.weak { border-top-color: #b91c1c; }
        .insight h3 { margin: 0 0 4px; font-size: 11.5px; }
        .insight ol { margin: 0; padding-left: 16px; }
        .insight li { margin-bottom: 2px; }
        table.result { width: 100%; border-collapse: collapse; }
        table.result thead { display: table-header-group; }
        table.result th, table.result td { border: 1px solid #d1d5db; padding: 3px 5px; line-height: 1.4; }
        table.result th { background: #f3f4f6; text-align: left; font-weight: 700; }
        table.result td.num, table.result th.num { text-align: center; }
        .type { color: #6b7280; font-size: 9px; }
        .dist { width: 120px; height: 10px; border-collapse: collapse; table-layout: fixed; border: 1px solid #6b7280; }
        .dist td { height: 10px; padding: 0; border: 0; font-size: 0; }
        .result td { vertical-align: top; }
        .dist .met { background: #0f766e; }
        .dist .miss1 { background: #d97706; }
        .dist .miss2 { background: #b91c1c; }
        .dist .miss1 { background: #d97706; }
        .dist .miss2 { background: #b91c1c; }
        .dist-label { font-size: 8px; line-height: 1.35; color: #4b5563; margin-top: 3px; white-space: nowrap; overflow: hidden; }
        .more { font-size: 9.5px; color: #6b7280; margin-top: 3px; }
        .all-equal { margin: 8px 0; padding: 9px 12px; border: 1px solid #e5e7eb; border-left: 3px solid #0f766e; background: #fcfcfd; }
        .scale { text-align: center; color: #4b5563; font-size: 9.5px; margin: 2px 0 8px; }
        .page-footer { position: fixed; bottom: 0; left: 0; right: 0; padding-top: 4px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 9px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>ผลการประเมินสมรรถนะ (สรุประดับหน่วยงาน)</h1>
        <div class="muted">คณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น · {{ $unitLabel }}</div>
    </div>

    <table class="meta">
        <tr>
            <td class="label">หน่วยงาน</td>
            <td>{{ $unitLabel }}</td>
            <td class="label">รอบประเมิน</td>
            <td>ปี {{ $round->year }}</td>
        </tr>
        <tr>
            <td class="label">ประเมินแล้ว</td>
            <td>{{ $assessedPeople }} จาก {{ $totalPeople }} คน</td>
            <td class="label">สมรรถนะที่รายงาน</td>
            <td>{{ count($rows) }} ข้อ</td>
        </tr>
    </table>

    @if ($assessedPeople > 0 && $assessedPeople < 3)
        <div class="note">จำนวนผู้ถูกประเมินน้อย ผลอาจเทียบเท่าคะแนนรายบุคคล</div>
    @endif

    @if (! empty($chartPath))
        <div class="chart">
            <img src="{{ str_replace('\\', '/', $chartPath) }}">
        </div>
        <div class="chart-caption">
            {{ $chartType === 'radar' ? 'ตัวเลขบนแกนตรงกับลำดับในตาราง' : 'กราฟแท่งแสดงร้อยละของผู้ที่ถึงเกณฑ์' }}
            · ตัวชี้วัดคือสัดส่วนผู้ที่ผลประเมินถึงระดับคาดหวัง
        </div>
        <div class="scale">สเกล 0% · 25% · 50% · 75% · 100%</div>
    @else
        <div class="note">ยังไม่มีผู้ประเมินที่ให้คะแนนในขอบเขตนี้ จึงยังสรุปสัดส่วนไม่ได้</div>
    @endif

    @if (count($rows) > 0)
        @if ($allEqual)
            <div class="all-equal">ทุกสมรรถนะมีสัดส่วนผู้ที่ถึงเกณฑ์เท่ากัน ({{ number_format($rows[0]['percent'], 0) }}%)</div>
        @else
    <div class="insights">
        <div class="insight">
            <h3>จุดเด่น (ร้อยละถึงเกณฑ์สูงสุด)</h3>
            <ol>
                @foreach ($best as $item)
                    <li>{{ $item['name'] }} — {{ number_format($item['percent'], 0) }}% ({{ $item['met'] }} จาก {{ $item['den'] }} คน)</li>
                @endforeach
            </ol>
            @if ($bestOverflow > 0)<div class="more">และอีก {{ $bestOverflow }} ข้อที่เท่ากัน</div>@endif
        </div>
        <div class="insight weak">
            <h3>จุดที่ควรพัฒนา (ร้อยละถึงเกณฑ์ต่ำสุด)</h3>
            <ol>
                @foreach ($worst as $item)
                    <li>{{ $item['name'] }} — {{ number_format($item['percent'], 0) }}% ({{ $item['met'] }} จาก {{ $item['den'] }} คน)</li>
                @endforeach
            </ol>
            @if ($worstOverflow > 0)<div class="more">และอีก {{ $worstOverflow }} ข้อที่เท่ากัน</div>@endif
        </div>
    </div>
        @endif
    @endif

    @foreach (array_chunk($rows, 6, true) as $chunkIndex => $chunk)
        <div @if ($chunkIndex > 0 || count($rows) > 6) style="page-break-before: always;" @endif>
            <table class="result">
                <thead>
                    <tr>
                        <th class="num">ลำดับ</th>
                        <th>สมรรถนะ (รหัส · กลุ่ม)</th>
                        <th class="num">ถึงเกณฑ์</th>
                        <th class="num">%</th>
                        <th>การกระจาย</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($chunk as $index => $row)
                        @php
                            $den = max(1, $row['den']);
                            $metWidth = $row['met'] / $den * 100;
                            $miss1Width = $row['miss1'] / $den * 100;
                            $miss2Width = $row['miss2'] / $den * 100;
                        @endphp
                        <tr>
                            <td class="num">{{ $index + 1 }}</td>
                            <td>
                                {{ $row['name'] }}
                                <div class="type">{{ $row['code'] }} · {{ $row['type'] }}</div>
                            </td>
                            <td class="num">{{ $row['met'] }} จาก {{ $row['den'] }} คน</td>
                            <td class="num">{{ number_format($row['percent'], 0) }}%</td>
                            <td>
                                <table class="dist"><tr>
                                    <td class="met" style="width: {{ number_format($metWidth, 2, '.', '') }}%"></td>
                                    <td class="miss1" style="width: {{ number_format($miss1Width, 2, '.', '') }}%"></td>
                                    <td class="miss2" style="width: {{ number_format($miss2Width, 2, '.', '') }}%"></td>
                                </tr></table>
                                <div class="dist-label">ถึงเกณฑ์ {{ $row['met'] }} · ขาด 1 ระดับ {{ $row['miss1'] }} · ขาด 2+ {{ $row['miss2'] }}</div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <div class="page-footer">
        ส่งออกเมื่อ {{ $exportedAt->format('d/m/Y H:i') }} น. โดยระบบ Competency & IDP คณะวิศวกรรมศาสตร์
    </div>
</body>
</html>
