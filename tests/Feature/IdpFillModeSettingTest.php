<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\IdpFillMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class IdpFillModeSettingTest extends TestCase
{
    use RefreshDatabase;

    private function roundId(string $name, bool $active = false, ?string $mode = null): int
    {
        return DB::table('assessment_rounds')->insertGetId([
            'name' => $name, 'year' => 2569, 'is_active' => $active,
            ...($mode ? ['idp_fill_mode' => $mode] : []),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => DB::table('roles')->where('key', $role)->value('id')]);
    }

    public function test_hr_sets_the_fill_mode_per_round_and_form_is_the_default(): void
    {
        $this->actingAs($this->user('hr'));

        $this->post(route('hr.assessment-rounds.store'), ['name' => 'รอบ A', 'is_active' => false])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessment_rounds', ['name' => 'รอบ A', 'idp_fill_mode' => 'form']);

        $this->post(route('hr.assessment-rounds.store'), ['name' => 'รอบ B', 'is_active' => false, 'idp_fill_mode' => 'quick'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessment_rounds', ['name' => 'รอบ B', 'idp_fill_mode' => 'quick']);

        $roundId = (int) DB::table('assessment_rounds')->where('name', 'รอบ B')->value('id');
        $this->put(route('hr.assessment-rounds.update', $roundId), ['name' => 'รอบ B', 'is_active' => false, 'idp_fill_mode' => 'form'])->assertSessionHasNoErrors();
        $this->assertSame('form', app(IdpFillMode::class)->forRound($roundId));
    }

    public function test_update_without_a_mode_keeps_the_stored_mode(): void
    {
        $roundId = $this->roundId('รอบคงค่า', false, 'quick');
        $this->actingAs($this->user('hr'))
            ->put(route('hr.assessment-rounds.update', $roundId), ['name' => 'รอบคงค่า', 'is_active' => false])
            ->assertSessionHasNoErrors();
        $this->assertSame('quick', app(IdpFillMode::class)->forRound($roundId));
    }

    public function test_invalid_modes_are_rejected(): void
    {
        $this->actingAs($this->user('hr'))
            ->postJson(route('hr.assessment-rounds.store'), ['name' => 'รอบผิด', 'is_active' => false, 'idp_fill_mode' => 'invalid'])
            ->assertUnprocessable()->assertJsonValidationErrors('idp_fill_mode');
        $this->assertDatabaseMissing('assessment_rounds', ['name' => 'รอบผิด']);
    }

    public function test_each_round_keeps_its_own_mode_and_current_follows_the_open_round(): void
    {
        $settings = app(IdpFillMode::class);
        $this->assertSame('form', $settings->current());

        $old = $this->roundId('รอบเก่า', false, 'form');
        $open = $this->roundId('รอบที่เปิด', true, 'quick');

        $this->assertSame('quick', $settings->current());
        $this->assertSame('form', $settings->forRound($old));
        $this->actingAs($this->user('employee'))->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('idpFillMode', 'quick'));

        $settings->save('form', $open);
        $this->assertSame('form', $settings->current());
        $this->assertSame('form', $settings->forRound($old));
    }

    public function test_the_admin_route_for_the_global_setting_is_gone(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('admin.idp-fill-mode.update'));
    }

    public function test_saved_activity_format_is_independent_of_the_round_setting(): void
    {
        $settings = app(IdpFillMode::class);
        $this->roundId('รอบ', true, 'form');
        $this->assertSame('quick', $settings->fromActivities([['formDetails' => ['_behaviorPlan' => true]]]));
        $settings->save('quick');
        $this->assertSame('form', $settings->fromActivities([['formDetails' => ['_saved' => true]]]));
        $this->assertNull($settings->fromActivities([]));
    }
}
