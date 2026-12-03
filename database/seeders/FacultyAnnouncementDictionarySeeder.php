<?php

namespace Database\Seeders;

use App\Models\Competency;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class FacultyAnnouncementDictionarySeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->importAcademic();
            $this->importRows(require __DIR__.'/data/faculty_support_45_2567.php', '45/2567');
        });
        $this->command?->info('นำเข้าครบ: CC วิชาการ 6, CC สนับสนุน 3, FC2 สนับสนุน 8 สมรรถนะ');
    }

    public function importAcademic(): void
    {
        $rows = array_map(fn ($row) => [...$row, 'type'=>'CC'], require __DIR__.'/data/faculty_fc1_44_2567.php');
        DB::transaction(fn () => $this->importRows($rows, '44/2567'));
    }

    private function importRows(array $rows, string $announcement): void
    {
        $descriptions = [
            1=>'มีพฤติกรรมอย่างน้อยข้อใดข้อหนึ่ง ดังต่อไปนี้',
            3=>'ผ่านเกณฑ์การประเมินฯ ในระดับ 2 และมีพฤติกรรมอย่างน้อยข้อใดข้อหนึ่ง ดังต่อไปนี้',
            5=>'ผ่านเกณฑ์การประเมินฯ ในระดับ 4 และมีพฤติกรรมอย่างน้อย จำนวน 2 ข้อ ดังต่อไปนี้',
        ];
        foreach ($rows as $row) {
            $typeId = DB::table('competency_types')->where('code', $row['type'])->value('id');
            if (! $typeId || array_keys($row['levels']) !== [1,3,5]
                || collect($row['levels'])->contains(fn ($items) => count($items) !== 3)) {
                throw new RuntimeException('ประเภทหรือเกณฑ์ไม่ถูกต้อง: '.$row['code']);
            }
            $matches = Competency::whereIn('code', array_filter([$row['code'], $row['legacy_code'] ?? null]))
                ->orWhere('name', $row['name'])->get();
            if ($matches->count() > 1) throw new RuntimeException('พบข้อมูลซ้ำ: '.$row['code']);
            $existing = $matches->first();
            if ($existing) {
                $criteria = $existing->levels()->with(['indicators'=>fn ($q) => $q->orderBy('id')])->orderBy('level')
                    ->get()->mapWithKeys(fn ($level) => [$level->level=>$level->indicators->pluck('description')->all()])->all();
                $legacy = isset($row['legacy_code']) && $existing->code === $row['legacy_code']
                    && $existing->type()->value('code') === 'FC1';
                if ($existing->name !== $row['name'] || $existing->assessment_method !== 'faculty'
                    || $criteria !== $row['levels']
                    || (! $legacy && ($existing->code !== $row['code'] || (int) $existing->competency_type_id !== (int) $typeId))) {
                    throw new RuntimeException('เกณฑ์เดิมต่างกัน จึงไม่เขียนทับ: '.$row['code']);
                }
                // Correct classification in place; preserve all competency/level/indicator IDs.
                $existing->update(['code'=>$row['code'], 'competency_type_id'=>$typeId]);
                continue;
            }
            $item = Competency::create([
                'code'=>$row['code'], 'name'=>$row['name'], 'competency_type_id'=>$typeId,
                'assessment_method'=>'faculty',
                'detail'=>$row['detail']."\n\nที่มา: ประกาศคณะวิศวกรรมศาสตร์ มหาวิทยาลัยขอนแก่น ฉบับที่ {$announcement} เอกสารหมายเลข 1 (PDF หน้า {$row['page']})",
            ]);
            foreach ($row['levels'] as $number=>$indicators) {
                $level = $item->levels()->create(['level'=>$number, 'description'=>$descriptions[$number]]);
                foreach ($indicators as $description) {
                    $level->indicators()->create(['description'=>$description, 'weight'=>0]);
                }
            }
        }
    }
}
