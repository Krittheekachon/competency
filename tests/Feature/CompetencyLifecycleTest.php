<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompetencyLifecycleService;
use App\Services\RetiredAssessmentPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class CompetencyLifecycleTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    private function fixture(): array
    {
        config(['competency_lifecycle.enabled' => true]);
        $round = $this->activeFacultyRound();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee')]);
        [$competency] = $this->makeAssessable($employee, $round);
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);

        return [$round, $employee, $competency, $admin, $hr];
    }

    private function preview(User $actor, int $competency, int $round, string $action = 'retire'): array
    {
        return $this->actingAs($actor)->getJson(route('competency-lifecycle.preview', $competency) . '?effective_round_id=' . $round . '&action=' . $action)
            ->assertOk()->json();
    }

    private function change(User $actor, int $competency, array $preview, string $action = 'retire', array $overrides = [])
    {
        return $this->actingAs($actor)->postJson(route('competency-lifecycle.' . $action, $competency), array_replace([
            'effective_round_id' => $preview['round']['id'], 'reason' => 'Test status change',
            'impact_token' => $preview['impactToken'], 'acknowledge_in_progress' => true,
        ], $overrides));
    }

    public function test_disabled_flag_works_without_new_table_and_does_not_expose_controls(): void
    {
        [$round, $employee, $competency, $admin] = $this->fixture();
        config(['competency_lifecycle.enabled' => false]);
        Schema::dropIfExists('competency_status_events');
        $this->assertSame('active', app(CompetencyLifecycleService::class)->statusForRound($competency, $round));
        $this->actingAs($employee)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->missing('competencyLifecycle'));
        $this->actingAs($admin)->getJson(route('competency-lifecycle.preview', $competency))->assertNotFound();
    }

    public function test_no_events_means_active_and_expired_active_round_is_still_opened_round(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        DB::table('assessment_rounds')->where('id', $round)->update([
            'self_assess_start' => now()->subDays(10), 'self_assess_end' => now()->subDays(9),
            'supervisor_assess_end' => now()->subDays(8),
        ]);
        $service = app(CompetencyLifecycleService::class);
        $this->assertSame($round, (int) $service->openedRound()->id);
        $this->assertSame('active', $service->statusForRound($competency, $round));
        $this->preview($admin, $competency, $round);
    }

    public function test_admin_retires_and_hr_reactivates_only_for_selected_future_round(): void
    {
        [$round, , $competency, $admin, $hr] = $this->fixture();
        $old = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Earlier round', 'year' => 2569, 'is_active' => false,
            'self_assess_start' => now()->subMonth(), 'created_at' => now()->subMonth(), 'updated_at' => now(),
        ]);
        $preview = $this->preview($admin, $competency, $round);
        $this->change($admin, $competency, $preview)->assertOk();
        $service = app(CompetencyLifecycleService::class);
        $this->assertSame('active', $service->statusForRound($competency, $old));
        $this->assertSame('retired', $service->statusForRound($competency, $round));
        $future = $this->futureRound();
        $preview = $this->preview($hr, $competency, $future, 'reactivate');
        $this->change($hr, $competency, $preview, 'reactivate')->assertOk();
        $this->assertSame('retired', $service->statusForRound($competency, $round));
        $this->assertSame('active', $service->statusForRound($competency, $future));
        $this->assertDatabaseCount('competency_status_events', 2);
        $this->assertDatabaseHas('competency_status_events', ['actor_id' => $admin->id, 'from_status' => 'active', 'to_status' => 'retired', 'effective_round_id' => $round]);
    }

    public function test_direct_api_and_forged_action_cannot_bypass_roles(): void
    {
        [$round, $employee, $competency, $admin, $hr] = $this->fixture();
        $preview = $this->preview($admin, $competency, $round);
        $this->change($hr, $competency, $preview)->assertForbidden();
        $this->change($employee, $competency, $preview)->assertForbidden();
        $this->change($admin, $competency, $preview, 'reactivate')->assertForbidden();
        $this->change($hr, $competency, $preview, 'retire', ['action' => 'reactivate', 'actor_id' => $admin->id])->assertForbidden();
        $this->assertDatabaseCount('competency_status_events', 0);
    }

    public function test_lifecycle_order_is_frozen_when_existing_rounds_are_rescheduled(): void
    {
        [$round, , $competency, $admin, $hr] = $this->fixture();
        $old = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Historical', 'year' => 2569, 'is_active' => false,
            'self_assess_start' => now()->subMonth(), 'created_at' => now()->subMonth(), 'updated_at' => now(),
        ]);
        $future = $this->futureRound();
        $this->change($admin, $competency, $this->preview($admin, $competency, $round))->assertOk();
        DB::table('assessment_rounds')->where('id', $old)->update(['self_assess_start' => now()->addWeek()]);
        $this->assertSame('active', app(CompetencyLifecycleService::class)->statusForRound($competency, $old));
        $this->change($hr, $competency, $this->preview($hr, $competency, $future, 'reactivate'), 'reactivate')->assertOk();
        DB::table('assessment_rounds')->where('id', $future)->update(['self_assess_start' => now()->subYear()]);
        DB::table('assessment_rounds')->where('id', $old)->update(['self_assess_start' => now()->addYear()]);
        DB::table('assessment_rounds')->where('id', $round)->update(['self_assess_start' => now()->addYears(2)]);
        $this->assertSame('active', app(CompetencyLifecycleService::class)->statusForRound($competency, $old));
        $this->assertSame('retired', app(CompetencyLifecycleService::class)->statusForRound($competency, $round));
        $this->assertSame('active', app(CompetencyLifecycleService::class)->statusForRound($competency, $future));
    }

    public function test_competency_or_round_change_after_preview_requires_a_new_confirmation(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        $preview = $this->preview($admin, $competency, $round);
        DB::table('competencies')->where('id', $competency)->update(['name' => 'Changed meaning']);
        $this->change($admin, $competency, $preview)->assertUnprocessable()->assertJsonValidationErrors('impact_token');
        $preview = $this->preview($admin, $competency, $round);
        DB::table('assessment_rounds')->where('id', $round)->update(['name' => 'Changed round']);
        $this->change($admin, $competency, $preview)->assertUnprocessable()->assertJsonValidationErrors('impact_token');
        $this->assertDatabaseCount('competency_status_events', 0);
    }

    public function test_undated_draft_round_gets_its_order_only_after_hr_sets_its_dates(): void
    {
        [$round, , $competency, $admin, $hr] = $this->fixture();
        $draft = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Unscheduled draft', 'year' => 2570, 'is_active' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->change($admin, $competency, $this->preview($admin, $competency, $round))->assertOk();
        DB::table('assessment_rounds')->where('id', $draft)->update(['self_assess_start' => now()->addMonth()->toDateString()]);
        $this->assertSame('retired', app(CompetencyLifecycleService::class)->statusForRound($competency, $draft));
        $this->change($hr, $competency, $this->preview($hr, $competency, $draft, 'reactivate'), 'reactivate')->assertOk();
        $this->assertDatabaseHas('competency_status_events', ['effective_round_id' => $draft, 'effective_starts_on' => now()->addMonth()->toDateString()]);
    }

    public function test_reason_is_required_and_new_activity_after_preview_requires_fresh_confirmation(): void
    {
        [$round, $employee, $competency, $admin] = $this->fixture();
        $preview = $this->preview($admin, $competency, $round);
        $this->assertFalse($preview['requiresAcknowledgement']);
        $this->change($admin, $competency, $preview, 'retire', ['reason' => '  '])->assertUnprocessable();
        $this->submittedAssessment($employee, $round, $competency, 2);
        $this->change($admin, $competency, $preview)->assertUnprocessable()->assertJsonValidationErrors('impact_token');
        $fresh = $this->preview($admin, $competency, $round);
        $this->assertSame(1, $fresh['impact']['startedPeople']);
        $this->assertSame(1, $fresh['impact']['submittedPeople']);
        $this->assertTrue($fresh['requiresAcknowledgement']);
        $this->change($admin, $competency, $fresh, 'retire', ['acknowledge_in_progress' => false])->assertUnprocessable();
        $this->change($admin, $competency, $fresh)->assertOk();
        $this->assertDatabaseCount('assessments', 1);
    }

    public function test_competing_confirmations_append_one_event_and_reject_second_request(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        $first = $this->preview($admin, $competency, $round);
        $second = $this->preview($admin, $competency, $round);
        $this->change($admin, $competency, $first)->assertOk();
        $this->change($admin, $competency, $second)->assertUnprocessable();
        $this->assertDatabaseCount('competency_status_events', 1);
    }

    public function test_hr_cannot_reactivate_current_topic_after_any_person_started_it(): void
    {
        [$round, $employee, $competency, $admin, $hr] = $this->fixture();
        $this->submittedAssessment($employee, $round, $competency, 2);
        $preview = $this->preview($admin, $competency, $round);
        $this->change($admin, $competency, $preview)->assertOk();
        $this->actingAs($hr)->getJson(route('competency-lifecycle.preview', $competency) . '?effective_round_id=' . $round . '&action=reactivate')
            ->assertUnprocessable();
    }

    public function test_no_opened_round_requires_explicit_existing_future_round(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        DB::table('assessment_rounds')->where('id', $round)->update(['is_active' => false]);
        $this->actingAs($admin)->getJson(route('competency-lifecycle.preview', $competency) . '?action=retire')->assertUnprocessable();
        $this->getJson(route('competency-lifecycle.preview', $competency) . '?action=retire&effective_round_id=' . $round)->assertUnprocessable();
        $future = $this->futureRound();
        $this->change($admin, $competency, $this->preview($admin, $competency, $future))->assertOk();
    }

    public function test_database_rejects_update_and_delete_of_audit_events(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        $this->change($admin, $competency, $this->preview($admin, $competency, $round))->assertOk();
        foreach (['update', 'delete'] as $operation) {
            try {
                DB::transaction(function () use ($operation): void {
                    $query = DB::table('competency_status_events');
                    $operation === 'update' ? $query->update(['reason' => 'tampered']) : $query->delete();
                });
                $this->fail('Audit events must be immutable');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('append-only', $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('competency_status_events', 1);
    }

    public function test_audit_insert_failure_preserves_dictionary_and_rolls_back(): void
    {
        [$round, , $competency, $admin] = $this->fixture();
        $before = DB::table('competencies')->where('id', $competency)->first();
        $preview = $this->preview($admin, $competency, $round);
        DB::listen(function ($query): void {
            if (str_starts_with($query->sql, 'insert into "competency_status_events"')) {
                throw new \RuntimeException('Audit unavailable');
            }
        });
        $this->withoutExceptionHandling();
        try {
            $this->change($admin, $competency, $preview);
            $this->fail('Expected audit failure');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Audit unavailable', $exception->getMessage());
        }
        $this->assertDatabaseCount('competency_status_events', 0);
        $this->assertEquals($before, DB::table('competencies')->where('id', $competency)->first());
    }

    public function test_retired_assessment_policy_classifies_each_topic_without_changing_scores(): void
    {
        $policy = app(RetiredAssessmentPolicy::class);
        foreach (['draft', 'revision_required'] as $status) {
            $this->assertFalse($policy->canReview($status));
            $this->assertFalse($policy->countsInResults($status));
        }
        foreach (['self_submitted', 'unit_evaluated', 'dept_evaluated', 'review_step_4', 'evidence_required', 'approved', 'dean_approved'] as $status) {
            $this->assertTrue($policy->canReview($status));
            $this->assertTrue($policy->countsInResults($status));
        }
    }

    private function futureRound(): int
    {
        return DB::table('assessment_rounds')->insertGetId([
            'name' => 'Explicit future round', 'year' => 2570, 'is_active' => false,
            'self_assess_start' => now()->addMonths(2), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
