<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/** Compatibility entry point for the first import, now corrected to CC. */
class FacultyFc1Announcement442567Seeder extends Seeder
{
    public function run(): void
    {
        app(FacultyAnnouncementDictionarySeeder::class)->importAcademic();
        $this->command?->info('ประกาศ 44/2567: สมรรถนะหลักวิชาการ 6 หัวข้อ จัดประเภทเป็น CC แล้ว');
    }
}
