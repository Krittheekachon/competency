<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class AssessmentRoundAutoClosureTest extends TestCase
{
    use RefreshDatabase;

    public function test_hr_dashboard_closes_expired_round_without_running_scheduler(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-21 12:00:00', 'Asia/Bangkok'));
        $role = DB::table('roles')->where('key', 'hr')->value('id');
        $hr = User::factory()->create(['role_id' => $role]);
        $id = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Expired round', 'year' => 2569, 'is_active' => true,
            'self_assess_start' => '2026-11-05', 'self_assess_end' => '2026-11-06',
            'supervisor_assess_end' => '2026-11-07',
        ]);

        $this->actingAs($hr)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('assessmentRounds.0.id', $id)
            ->where('assessmentRounds.0.isActive', false));
        $this->assertDatabaseHas('assessment_rounds', ['id' => $id, 'is_active' => false, 'closed_by' => null]);
        $this->assertNotNull(DB::table('assessment_rounds')->find($id)->closed_at);
        $this->actingAs($hr)->patch(route('hr.assessment-rounds.activate', $id))->assertSessionHasErrors('round');
        $this->assertDatabaseHas('assessment_rounds', ['id' => $id, 'is_active' => false]);
    }

    public function test_round_closes_only_after_the_last_review_day_in_the_application_timezone(): void
    {
        config(['app.timezone' => 'Asia/Bangkok']);
        $this->travelTo(CarbonImmutable::parse('2026-11-21 23:59:59', 'Asia/Bangkok'));
        $id = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Inclusive deadline', 'year' => 2569, 'is_active' => true,
            'self_assess_start' => '2026-11-01', 'self_assess_end' => '2026-11-10',
            'supervisor_assess_end' => '2026-11-21',
        ]);
        $this->artisan('assessments:close-expired-rounds')->assertSuccessful();
        $this->assertDatabaseHas('assessment_rounds', ['id' => $id, 'is_active' => true, 'closed_at' => null]);

        $this->travelTo(CarbonImmutable::parse('2026-11-22 00:00:00', 'Asia/Bangkok'));
        $this->artisan('assessments:close-expired-rounds')->assertSuccessful();
        $closed = DB::table('assessment_rounds')->find($id);
        $this->assertFalse((bool) $closed->is_active);
        $this->assertNotNull($closed->closed_at);
        $this->assertNull($closed->closed_by);

        $this->travelTo(CarbonImmutable::parse('2026-11-23 00:00:00', 'Asia/Bangkok'));
        $this->artisan('assessments:close-expired-rounds')->assertSuccessful();
        $this->assertSame($closed->closed_at, DB::table('assessment_rounds')->find($id)->closed_at);
    }

    public function test_undated_future_and_manually_closed_rounds_are_untouched(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 00:00:00', 'Asia/Bangkok'));
        foreach ([['Undated', null, true], ['Future', '2026-12-01', true], ['Manual', '2026-11-01', false]] as [$name, $end, $active]) {
            DB::table('assessment_rounds')->insert([
                'name' => $name, 'year' => 2569, 'is_active' => $active, 'supervisor_assess_end' => $end,
            ]);
        }
        $before = DB::table('assessment_rounds')->orderBy('id')->get()->toJson();
        $this->artisan('assessments:close-expired-rounds')->assertSuccessful();
        $this->assertSame($before, DB::table('assessment_rounds')->orderBy('id')->get()->toJson());
    }

    public function test_automatic_closure_is_scheduled_every_minute(): void
    {
        $event = collect(Schedule::events())->first(fn ($event) => str_contains($event->command ?? '', 'assessments:close-expired-rounds'));
        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
    }
}
