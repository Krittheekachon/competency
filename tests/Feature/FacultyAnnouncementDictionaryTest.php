<?php

namespace Tests\Feature;

use Database\Seeders\FacultyAnnouncementDictionarySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FacultyAnnouncementDictionaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_announcement_import_contains_nine_core_and_eight_functional_competencies_and_is_repeatable(): void
    {
        foreach (['CC', 'FC1', 'FC2', 'MC'] as $type) {
            DB::table('competency_types')->insert(['code' => $type, 'full_name' => $type, 'description' => $type]);
        }
        $this->seed(FacultyAnnouncementDictionarySeeder::class);
        $before = DB::table('comp_level_indicators')->orderBy('id')->get()->toJson();
        $this->seed(FacultyAnnouncementDictionarySeeder::class);

        $counts = DB::table('competencies')->join('competency_types', 'competency_types.id', '=', 'competencies.competency_type_id')
            ->selectRaw('competency_types.code, count(*) as total')->groupBy('competency_types.code')->pluck('total', 'code')->all();
        $this->assertEquals(['CC' => 9, 'FC2' => 8], $counts);
        $this->assertDatabaseCount('competency_levels', 51);
        $this->assertDatabaseCount('comp_level_indicators', 153);
        $this->assertSame($before, DB::table('comp_level_indicators')->orderBy('id')->get()->toJson());
    }

    public function test_wording_correction_preserves_ids_and_other_criteria_and_does_not_restore_the_error(): void
    {
        $type = DB::table('competency_types')->insertGetId(['code' => 'FC2', 'full_name' => 'FC2', 'description' => 'FC2']);
        $competency = DB::table('competencies')->insertGetId([
            'code' => 'ENG-FC2-005', 'name' => 'ทักษะการจัดการข้อมูล', 'competency_type_id' => $type, 'assessment_method' => 'faculty',
        ]);
        $level = DB::table('competency_levels')->insertGetId(['competency_id' => $competency, 'level' => 5]);
        $old = 'สามารถพยากรณ์ หรือสร้างแบบจำลอง เพื่อพยากรณ์หรือคาดการณ์ โดยอ้างอิงจากข้อมูลที่มีอยู่';
        $correct = 'สามารถพยากรณ์ หรือสร้างแบบจำลอง เพื่อพยากรณ์หรือตีความ โดยอ้างอิงจากข้อมูลที่มีอยู่';
        $indicator = DB::table('comp_level_indicators')->insertGetId(['competency_level_id' => $level, 'description' => $old, 'weight' => 7]);
        $otherType = DB::table('competency_types')->insertGetId(['code' => 'MC', 'full_name' => 'MC', 'description' => 'MC']);
        $other = DB::table('competencies')->insertGetId(['code' => 'MC-TEST', 'name' => 'MC', 'competency_type_id' => $otherType]);
        $otherLevel = DB::table('competency_levels')->insertGetId(['competency_id' => $other, 'level' => 5]);
        $otherIndicator = DB::table('comp_level_indicators')->insertGetId(['competency_level_id' => $otherLevel, 'description' => $old]);

        $migration = require database_path('migrations/2026_11_20_000001_correct_faculty_announcement_dictionary_wording.php');
        $migration->up();
        $migration->up();
        $migration->down();

        $this->assertDatabaseHas('comp_level_indicators', ['id' => $indicator, 'competency_level_id' => $level, 'description' => $correct, 'weight' => 7]);
        $this->assertDatabaseHas('comp_level_indicators', ['id' => $otherIndicator, 'description' => $old]);
        $this->assertDatabaseCount('comp_level_indicators', 2);
    }
}
