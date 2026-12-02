<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DirectorAssessmentAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ManagementLevelPresetTest extends TestCase
{
    use RefreshDatabase;

    private function worklines(): array
    {
        $ids = [];
        foreach (['สายบริหาร', 'สายสนับสนุน', 'สายวิชาการ'] as $name) {
            $ids[] = DB::table('worklines')->insertGetId(['name' => $name]);
        }
        $admin = User::factory()->create(['role_id' => DB::table('roles')->where('key', 'admin')->value('id')]);
        $this->actingAs($admin);

        return $ids;
    }

    private function level(int $workline, string $name, ?int $expected): int
    {
        return DB::table('levels')->insertGetId([
            'workline_id' => $workline, 'name' => $name, 'expected_level' => $expected,
        ]);
    }

    public function test_presets_copy_both_worklines_preserve_existing_levels_and_support_director_selection(): void
    {
        [$management, $support, $academic] = $this->worklines();
        $this->level($support, 'Shared level', 3);
        $this->level($support, 'Support level', null);
        $this->level($academic, 'Academic level', 4);
        $existing = $this->level($management, 'Shared level', 5);
        $manual = $this->level($management, 'Manual level', 2);
        $payload = ['workline_name' => 'สายบริหาร', 'source_workline_names' => ['สายสนับสนุน', 'สายวิชาการ']];
        $this->post(route('admin.structure.levels.import'), $payload)->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('admin.structure.levels.import'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(4, DB::table('levels')->where('workline_id', $management)->count());
        $this->assertDatabaseHas('levels', ['id' => $existing, 'expected_level' => 5]);
        $this->assertDatabaseHas('levels', ['id' => $manual, 'expected_level' => 2]);
        $this->assertDatabaseHas('levels', ['workline_id' => $management, 'name' => 'Support level', 'expected_level' => null, 'job_family_id' => null]);
        $this->assertDatabaseHas('levels', ['workline_id' => $management, 'name' => 'Academic level', 'expected_level' => 4]);
        $this->assertDatabaseHas('levels', ['workline_id' => $support, 'name' => 'Shared level', 'expected_level' => 3]);

        $title = DB::table('position_titles')->insertGetId([
            'workline_id' => $management, 'workline_type' => 'management',
            'name' => 'ผู้อำนวยการ', 'normalized_name' => 'ผู้อำนวยการ',
        ]);
        $copied = DB::table('levels')->where('workline_id', $management)->where('name', 'Academic level')->value('id');
        $director = User::factory()->create([
            'role_id' => DB::table('roles')->where('key', 'director')->value('id'),
            'workline' => 'สายบริหาร', 'position_title_id' => $title, 'position' => 'ผู้อำนวยการ',
            'department' => null, 'level_id' => $copied, 'level' => 'Academic level',
        ]);
        $this->assertTrue(app(DirectorAssessmentAccess::class)->organizationReady($director));

        // Manual creation remains available alongside the copied rows.
        $this->post(route('admin.structure.levels.store'), [
            'workline_name' => 'สายบริหาร', 'name' => 'Extra manual level', 'expected_level' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('levels', ['workline_id' => $management, 'name' => 'Extra manual level']);
    }

    public function test_conflicting_presets_are_rejected_without_partial_copies(): void
    {
        [$management, $support, $academic] = $this->worklines();
        $this->level($support, 'Unique support level', 2);
        $this->level($support, 'Conflicting level', 3);
        $this->level($academic, 'Conflicting level', 4);
        $this->post(route('admin.structure.levels.import'), [
            'workline_name' => 'สายบริหาร', 'source_workline_names' => ['สายสนับสนุน', 'สายวิชาการ'],
        ])->assertSessionHasErrors('source_workline_names');
        $this->assertSame(0, DB::table('levels')->where('workline_id', $management)->count());
        $this->post(route('admin.structure.levels.import'), [
            'workline_name' => 'สายบริหาร', 'source_workline_names' => ['สายสนับสนุน'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('levels')->where('workline_id', $management)->count());
    }

    public function test_equal_named_presets_merge_and_do_not_follow_future_source_edits(): void
    {
        [$management, $support, $academic] = $this->worklines();
        $source = $this->level($support, 'Shared level', 3);
        $this->level($academic, 'Shared level', 3);
        $this->post(route('admin.structure.levels.import'), [
            'workline_name' => 'สายบริหาร', 'source_workline_names' => ['สายสนับสนุน', 'สายวิชาการ'],
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('levels')->where('workline_id', $management)->count());
        DB::table('levels')->where('id', $source)->update(['expected_level' => 5]);
        $this->assertDatabaseHas('levels', ['workline_id' => $management, 'name' => 'Shared level', 'expected_level' => 3]);
    }

    public function test_invalid_target_source_and_empty_presets_are_rejected(): void
    {
        $this->worklines();
        $this->post(route('admin.structure.levels.import'), [
            'workline_name' => 'สายสนับสนุน', 'source_workline_names' => ['สายวิชาการ'],
        ])->assertSessionHasErrors('workline_name');
        foreach ([['สายบริหาร'], ['สายสนับสนุน'], []] as $sources) {
            $this->post(route('admin.structure.levels.import'), [
                'workline_name' => 'สายบริหาร', 'source_workline_names' => $sources,
            ])->assertSessionHasErrors('source_workline_names');
        }
    }

    public function test_non_admin_cannot_import_levels(): void
    {
        $this->worklines();
        foreach (['hr', 'employee', 'director'] as $role) {
            $user = User::factory()->create(['role_id' => DB::table('roles')->where('key', $role)->value('id')]);
            $this->actingAs($user)->post(route('admin.structure.levels.import'), [
                'workline_name' => 'สายบริหาร', 'source_workline_names' => ['สายสนับสนุน'],
            ])->assertForbidden();
        }
    }
}
