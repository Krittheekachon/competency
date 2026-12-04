<!DOCTYPE html>
<html lang="th">
<head>
    <meta charset="utf-8">
    <title>สรุปผลการประเมิน</title>
    <style>
        @page { margin: 24px 30px 46px; }
        * { font-family: 'Sarabun', 'DejaVu Sans', sans-serif; }
        body { font-size: 11px; line-height: 1.6; color: #1f2937; }
        h1 { font-size: 18px; margin: 0 0 2px; }
        .muted { color: #6b7280; font-size: 10.5px; }
        .header { border-bottom: 2px solid #b91c1c; padding-bottom: 6px; margin-bottom: 8px; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        .meta td { padding: 2px 6px; vertical-align: top; }
        .meta .label { color: #6b7280; width: 96px; }
        table.summary { width: 100%; border-collapse: collapse; }
        table.summary thead { display: table-header-group; }
        table.summary tr { page-break-inside: avoid; }
        table.summary th, table.summary td { border: 1px solid #d1d5db; padding: 3px 5px; line-height: 1.4; }
        table.summary th { background: #f3f4f6; text-align: left; font-weight: 700; }
        table.summary td.num, table.summary th.num { text-align: center; }
        table.summary tr.total td { background: #fafafa; font-weight: 700; }
        .below { color: #991b1b; font-weight: 700; }
        .page-footer { position: fixed; bottom: 0; left: 0; right: 0; padding-top: 4px; border-top: 1px solid #e5e7eb; color: #6b7280; font-size: 9px; }
    </style>
</head>
<body>
    <div class="header">
        <h1>ผลการประเมินสมรรถนะ (สรุปรวม)</h1>
        <div class="muted">คณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น</div>
    </div>

    <table class="meta">
        <tr>
            <td class="label">รอบประเมิน</td>
            <td>{{ $round->name }}</td>
            <td class="label">จำนวนบุคลากร</td>
            <td>{{ count($rows) }} คน</td>
        </tr>
        <tr>
            <td class="label">คะแนนเฉลี่ยรวม</td>
            <td>{{ $overallAverage !== null ? number_format($overallAverage, 2) : '-' }}</td>
            <td class="label">ต่ำกว่าเกณฑ์รวม</td>
            <td>{{ $totalBelow }} จาก {{ $totalCounted }} ข้อ</td>
        </tr>
    </table>

    <table class="summary">
        <thead>
            <tr>
                <th class="num">ลำดับ</th>
                <th>ชื่อ-นามสกุล</th>
                <th>ตำแหน่ง</th>
                <th>สังกัด</th>
                <th class="num">ข้อ</th>
                <th class="num">CC</th>
                <th class="num">FC</th>
                <th class="num">MC</th>
                <th class="num">เฉลี่ย</th>
                <th class="num">ต่ำกว่าเกณฑ์</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $index => $row)
                <tr>
                    <td class="num">{{ $index + 1 }}</td>
                    <td>{{ $row['name'] }}</td>
                    <td>{{ $row['position'] }}</td>
                    <td>{{ $row['organization'] }}</td>
                    <td class="num">{{ $row['count'] }}</td>
                    <td class="num">{{ $row['cc'] !== null ? number_format($row['cc'], 2) : '-' }}</td>
                    <td class="num">{{ $row['fc'] !== null ? number_format($row['fc'], 2) : '-' }}</td>
                    <td class="num">{{ $row['mc'] !== null ? number_format($row['mc'], 2) : '-' }}</td>
                    <td class="num">{{ $row['average'] !== null ? number_format($row['average'], 2) : '-' }}</td>
                    <td class="num {{ $row['below'] > 0 ? 'below' : '' }}">{{ $row['below'] }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr class="total">
                <td colspan="4">รวม {{ count($rows) }} คน</td>
                <td class="num">{{ $totalCounted }}</td>
                <td class="num" colspan="3"></td>
                <td class="num">{{ $overallAverage !== null ? number_format($overallAverage, 2) : '-' }}</td>
                <td class="num">{{ $totalBelow }}</td>
            </tr>
        </tfoot>
    </table>

    <div class="page-footer">
        ส่งออกเมื่อ {{ $exportedAt->format('d/m/Y H:i') }} น. โดยระบบ Competency & IDP คณะวิศวกรรมศาสตร์
    </div>
</body>
</html>
