<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>ผลการประเมิน</title>
    <style>
        * { font-family: 'Sarabun', 'DejaVu Sans', sans-serif; }
        body { font-size: 12px; color: #1f2937; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        .muted { color: #6b7280; font-size: 11px; }
        .header { border-bottom: 2px solid #b91c1c; padding-bottom: 8px; margin-bottom: 10px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 12px; }
        .meta td { padding: 3px 6px; vertical-align: top; }
        .meta .label { color: #6b7280; width: 90px; }
        table.result { width: 100%; border-collapse: collapse; }
        table.result th, table.result td { border: 1px solid #d1d5db; padding: 5px 6px; }
        table.result th { background: #f3f4f6; text-align: left; }
        table.result td.num, table.result th.num { text-align: center; width: 60px; }
        .type { color: #6b7280; font-size: 10px; }
        .summary { margin-top: 12px; padding: 8px 10px; background: #f9fafb; border: 1px solid #e5e7eb; }
        .footer { margin-top: 18px; color: #6b7280; font-size: 10px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>ผลการประเมินสมรรถนะ</h1>
        <div class="muted">คณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น · {{ $round->name }}</div>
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
    </table>

    @if (! empty($chartPath))
        <div style="text-align: center; margin: 4px 0 6px;">
            <img src="{{ str_replace('\\', '/', $chartPath) }}" style="width: 470px;">
        </div>
        <div style="text-align: center; margin-bottom: 12px; font-size: 10px; color: #374151;">
            <span style="display: inline-block; width: 18px; height: 3px; background: #0f766e; vertical-align: middle; margin-right: 4px;"></span>คะแนนจริง
            &nbsp;&nbsp;
            <span style="display: inline-block; width: 18px; border-top: 2px dashed #d97706; vertical-align: middle; margin-right: 4px;"></span>ระดับคาดหวัง
        </div>
    @endif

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
            @foreach ($rows as $index => $row)
                <tr>
                    <td class="num">{{ $index + 1 }}</td>
                    <td>
                        {{ $row['name'] }}
                        <div class="type">{{ $row['code'] }} · {{ $row['type'] }}</div>
                    </td>
                    <td class="num">{{ $row['expected'] ?? '-' }}</td>
                    <td class="num">{{ $row['actual'] !== null ? number_format((float) $row['actual'], 2) : '-' }}</td>
                    <td class="num">
                        @if ($row['actual'] !== null && $row['expected'] !== null)
                            {{ number_format((float) $row['actual'] - (float) $row['expected'], 2) }}
                        @else
                            -
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="summary">
        จำนวนสมรรถนะที่ประเมิน: {{ count($rows) }} รายการ
        @if ($average !== null)
            · คะแนนเฉลี่ย: {{ number_format($average, 2) }}
        @endif
    </div>

    <div class="footer">
        ส่งออกเมื่อ {{ $exportedAt->format('d/m/Y H:i') }} น. โดยระบบ Competency & IDP คณะวิศวกรรมศาสตร์
    </div>
</body>
</html>
