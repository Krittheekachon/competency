<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AssessmentRoundSnapshotService;
use App\Services\CompetencyAssessmentSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class CompetencyRetirementIntegrationTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    private function fixture(): array
    {
        config(['competency_lifecycle.enabled' => true]);
        Mail::fake();
        $round = $this->activeFacultyRound();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee')]);
        [$competency] = $this->makeAssessable($employee, $round);
        DB::table('competencies')->where('id', $competency)->update(['assessment_method' => 'faculty']);
        $reviewer = User::factory()->create(['role_id' => $this->roleId('supervisor')]);
        $this->assignReviewer($employee, $reviewer);

        return [$round, $employee, $competency, $reviewer];
    }

    private function retire(int $competency, int $round): void
    {
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $preview = $this->actingAs($admin)->getJson(route('competency-lifecycle.preview', $competency), [])->assertStatus(422);
        $preview = $this->getJson(route('competency-lifecycle.preview', $competency) . '?action=retire&effective_round_id=' . $round)->assertOk()->json();
        $this->postJson(route('competency-lifecycle.retire', $competency), [
            'effective_round_id' => $round, 'reason' => 'Retire fixture',
            'impact_token' => $preview['impactToken'], 'acknowledge_in_progress' => true,
        ])->assertOk();
    }

    public function test_retired_topic_disappears_from_form_and_direct_save_is_rejected_without_touching_snapshots(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        app(AssessmentRoundSnapshotService::class)->captureIfMissing($employee, $round);
        $beforeProfiles = DB::table('user_round_profiles')->get()->toJson();
        $beforeReviewers = DB::table('user_round_reviewer_steps')->get()->toJson();
        $this->retire($competency, $round);
        $this->actingAs($employee)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->has('currentUserCompetencies', 0));
        $payload = ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []];
        $this->postJson(route('assessments.draft'), $payload)->assertUnprocessable();
        $this->postJson(route('assessments.save'), $payload)->assertUnprocessable();
        $this->assertSame($beforeProfiles, DB::table('user_round_profiles')->get()->toJson());
        $this->assertSame($beforeReviewers, DB::table('user_round_reviewer_steps')->get()->toJson());
    }

    public function test_sync_keeps_empty_and_saved_retired_drafts(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        app(CompetencyAssessmentSyncService::class)->syncUser($employee);
        $before = DB::table('assessments')->where('user_id', $employee->id)->first();
        $this->retire($competency, $round);
        DB::table('position_competencies')->where('competency_id', $competency)->delete();
        app(CompetencyAssessmentSyncService::class)->syncUser($employee);
        $this->assertEquals($before, DB::table('assessments')->where('id', $before->id)->first());
    }

    public function test_retired_evidence_request_keeps_the_existing_employee_evidence_ui_available(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $assessment = $this->submittedAssessment($employee, $round, $competency, 5);
        DB::table('assessments')->where('id', $assessment)->update(['status' => 'evidence_required']);
        DB::table('competency_gaps')->where('assessment_id', $assessment)->update(['status' => 'evidence_required']);
        $this->retire($competency, $round);
        $this->actingAs($employee)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->has('currentUserCompetencies', 1)->where('currentUserCompetencies.0.id', $competency));
        $this->postJson(route('assessments.evidence.store'), [
            'competency_id' => $competency,
            'evidenceLinks' => [['url' => 'https://example.test/evidence']],
        ])->assertOk();
        $evidence = DB::table('assessment_level_evidences')->where('assessment_id', $assessment)->value('public_id');
        $this->deleteJson(route('assessments.evidence.destroy', $evidence))->assertOk();
        $this->postJson(route('assessments.evidence.store'), [
            'competency_id' => $competency, 'evidenceLinks' => [['url' => 'https://example.test/replacement']],
        ])->assertOk();
        $this->post(route('assessments.evidence.submit'), ['competency_id' => $competency])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'self_submitted']);
    }

    public static function retiredEvidenceWrites(): array
    {
        return [
            'draft add' => ['draft', 'store'], 'draft delete' => ['draft', 'destroy'],
            'revision add' => ['revision_required', 'store'], 'revision delete' => ['revision_required', 'destroy'],
        ];
    }

    #[DataProvider('retiredEvidenceWrites')]
    public function test_retired_unsent_evidence_is_preserved_against_direct_writes(string $status, string $operation): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $assessment = DB::table('assessments')->insertGetId([
            'assessment_round_id' => $round, 'user_id' => $employee->id, 'competency_id' => $competency,
            'status' => $status, 'score' => 0, 'last_draft_saved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = ['competency_id' => $competency, 'evidenceLinks' => [['url' => 'https://example.test/saved-evidence']]];
        $this->actingAs($employee)->postJson(route('assessments.evidence.store'), $payload)->assertOk();
        $evidence = DB::table('assessment_level_evidences')->where('assessment_id', $assessment)->value('public_id');
        $this->retire($competency, $round);
        $before = DB::table('assessment_level_evidences')->get()->toJson();
        $this->actingAs($employee);
        $write = fn () => $operation === 'store'
            ? $this->postJson(route('assessments.evidence.store'), $payload)
            : $this->deleteJson(route('assessments.evidence.destroy', $evidence));
        $write()->assertUnprocessable();
        $this->assertSame($before, DB::table('assessment_level_evidences')->get()->toJson());
        config(['competency_lifecycle.enabled' => false]);
        $write()->assertOk();
    }

    public function test_creating_a_round_copies_active_topics_but_excludes_retired_topics(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $active = DB::table('competencies')->insertGetId([
            'competency_type_id' => DB::table('competencies')->where('id', $competency)->value('competency_type_id'),
            'code' => 'COPY-ACTIVE', 'name' => 'Active copy fixture', 'assessment_method' => 'faculty',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('position_competencies')->insert([
            'assessment_round_id' => $round, 'position_id' => $employee->position_id,
            'position_title_id' => $employee->position_title_id, 'competency_id' => $active,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->retire($competency, $round);
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $payload = [
            'name' => 'New copied round', 'assessment_method' => 'faculty', 'is_active' => false,
            'self_assess_start' => now()->addMonth()->toDateString(),
            'self_assess_end' => now()->addMonths(2)->toDateString(),
            'supervisor_assess_end' => now()->addMonths(3)->toDateString(), 'copy_from_round_id' => $round,
        ];
        $this->actingAs($hr)->post(route('hr.assessment-rounds.store'), $payload)->assertSessionHasNoErrors();
        $target = DB::table('assessment_rounds')->where('name', $payload['name'])->value('id');
        $this->assertDatabaseHas('position_competencies', ['assessment_round_id' => $target, 'competency_id' => $active]);
        $this->assertDatabaseMissing('position_competencies', ['assessment_round_id' => $target, 'competency_id' => $competency]);
        config(['competency_lifecycle.enabled' => false]);
        $payload['name'] = 'Legacy copied round';
        $this->post(route('hr.assessment-rounds.store'), $payload)->assertSessionHasNoErrors();
        $legacy = DB::table('assessment_rounds')->where('name', $payload['name'])->value('id');
        $this->assertDatabaseHas('position_competencies', ['assessment_round_id' => $legacy, 'competency_id' => $competency]);
    }

    #[DataProvider('evidenceOperations')]
    public function test_evidence_write_rechecks_retirement_after_initial_validation(string $operation): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $assessment = DB::table('assessments')->insertGetId([
            'assessment_round_id' => $round, 'user_id' => $employee->id, 'competency_id' => $competency,
            'status' => 'draft', 'score' => 0, 'last_draft_saved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $payload = ['competency_id' => $competency, 'evidenceLinks' => [['url' => 'https://example.test/before-retirement']]];
        $this->actingAs($employee)->postJson(route('assessments.evidence.store'), $payload)->assertOk();
        $evidence = DB::table('assessment_level_evidences')->where('assessment_id', $assessment)->value('public_id');
        $original = app(\App\Services\CompetencyLifecycleService::class);
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $preview = $original->preview($admin, $competency, $round, 'retire');
        $interleaving = new class extends \App\Services\CompetencyLifecycleService {
            public $afterValidation;
            public function assertSelfAssessmentAllowed(int $competencyId, int $roundId): void
            {
                parent::assertSelfAssessmentAllowed($competencyId, $roundId);
                $callback = $this->afterValidation;
                $this->afterValidation = null;
                if ($callback) $callback();
            }
        };
        $interleaving->afterValidation = fn () => $original->change($admin, $competency, $round, 'retire', 'Retired after evidence validation', $preview['impactToken'], true);
        $this->app->instance(\App\Services\CompetencyLifecycleService::class, $interleaving);
        $before = DB::table('assessment_level_evidences')->get()->toJson();
        ($operation === 'store'
            ? $this->postJson(route('assessments.evidence.store'), $payload)
            : $this->deleteJson(route('assessments.evidence.destroy', $evidence)))->assertUnprocessable();
        $this->assertSame($before, DB::table('assessment_level_evidences')->get()->toJson());
    }

    public static function evidenceOperations(): array
    {
        return ['add' => ['store'], 'delete' => ['destroy']];
    }

    public function test_copy_with_lifecycle_events_requires_a_dated_target_round(): void
    {
        [$round, , $competency] = $this->fixture();
        $this->retire($competency, $round);
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->postJson(route('hr.assessment-rounds.store'), [
            'name' => 'Undated copy', 'is_active' => false, 'assessment_method' => 'faculty', 'copy_from_round_id' => $round,
        ])->assertUnprocessable()->assertJsonValidationErrors('self_assess_start');
        $this->assertDatabaseMissing('assessment_rounds', ['name' => 'Undated copy']);
        $target = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Undated existing draft', 'year' => 2570, 'assessment_method' => 'faculty',
            'is_active' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->postJson(route('hr.position-competencies.copy-round'), ['source_round_id' => $round, 'target_round_id' => $target])
            ->assertUnprocessable()->assertJsonValidationErrors('target_round_id');
        config(['competency_lifecycle.enabled' => false]);
        $this->postJson(route('hr.position-competencies.copy-round'), ['source_round_id' => $round, 'target_round_id' => $target])->assertRedirect();
        $this->assertDatabaseHas('position_competencies', ['assessment_round_id' => $target, 'competency_id' => $competency]);
    }

    public function test_hr_cannot_assign_retired_topic_or_copy_it_into_a_later_round(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $this->retire($competency, $round);
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->postJson(route('hr.position-competencies.store'), [
            'position_id' => $employee->position_id, 'assessment_round_id' => $round, 'competency_id' => $competency,
        ])->assertUnprocessable()->assertJsonValidationErrors('competency_id');
        $future = DB::table('assessment_rounds')->insertGetId([
            'name' => 'Later round', 'year' => 2570, 'is_active' => false, 'assessment_method' => 'faculty',
            'self_assess_start' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->post(route('hr.position-competencies.copy-round'), ['source_round_id' => $round, 'target_round_id' => $future])->assertSessionHasNoErrors();
        $this->assertDatabaseMissing('position_competencies', ['assessment_round_id' => $future, 'competency_id' => $competency]);
    }

    public function test_retirement_between_assignment_validation_and_write_is_rechecked(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $original = app(\App\Services\CompetencyLifecycleService::class);
        $preview = $original->preview($admin, $competency, $round, 'retire');
        $interleaving = new class extends \App\Services\CompetencyLifecycleService {
            public $afterValidation;
            public function assertAssignable(array $ids, int $roundId): void
            {
                parent::assertAssignable($ids, $roundId);
                $callback = $this->afterValidation;
                $this->afterValidation = null;
                if ($callback) $callback();
            }
        };
        $interleaving->afterValidation = fn () => $original->change($admin, $competency, $round, 'retire', 'Concurrent retirement', $preview['impactToken'], true);
        $this->app->instance(\App\Services\CompetencyLifecycleService::class, $interleaving);
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->postJson(route('hr.position-competencies.store'), [
            'position_id' => $employee->position_id, 'assessment_round_id' => $round, 'competency_id' => $competency,
        ])->assertUnprocessable()->assertJsonValidationErrors('competency_id');
    }

    public function test_hr_cannot_assign_a_retired_topic_to_an_employment_type(): void
    {
        [$round, , $competency] = $this->fixture();
        $this->retire($competency, $round);
        DB::table('assessment_rounds')->where('id', $round)->update(['self_assess_start' => now()->toDateString()]);
        $type = DB::table('employment_types')->value('id');
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->postJson(route('hr.position-competencies.store'), [
            'employment_type_id' => $type, 'assessment_round_id' => $round, 'competency_id' => $competency,
        ])->assertUnprocessable()->assertJsonValidationErrors('competency_id');
        $this->assertDatabaseMissing('employment_type_competencies', [
            'assessment_round_id' => $round, 'employment_type_id' => $type, 'competency_id' => $competency,
        ]);
    }

    public function test_retired_fc_is_hidden_from_new_choices_and_direct_selection_is_rejected(): void
    {
        [$round, $employee, $competency] = $this->fixture();
        $typeId = DB::table('competencies')->where('id', $competency)->value('competency_type_id');
        DB::table('competency_types')->where('id', $typeId)->update(['code' => 'FC']);
        DB::table('position_fc_selection_rules')->insert([
            'assessment_round_id' => $round, 'position_title_id' => $employee->position_title_id,
            'position_id' => $employee->position_id, 'required_fc_count' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->retire($competency, $round);
        $this->actingAs($employee)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->has('currentUserFcTopicSelection.availableCompetencies', 0));
        $this->postJson(route('employee.fc-topic-selection.submit'), ['competency_ids' => [$competency]])
            ->assertUnprocessable()->assertJsonValidationErrors('competency_ids');
        $this->assertDatabaseCount('fc_topic_selection_items', 0);
    }

    public function test_submitted_retired_result_can_finish_review_and_result_export_is_unchanged(): void
    {
        [$round, $employee, $competency, $reviewer] = $this->fixture();
        $assessment = $this->submittedAssessment($employee, $round, $competency, 2);
        $this->retire($competency, $round);
        $this->actingAs($reviewer)->post(route('assessments.approve'), ['user_id' => $employee->id, 'competency_id' => $competency])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'approved', 'score' => 2]);
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $assessment, 'actual_level' => 2, 'gap' => -1]);
        $this->actingAs($employee)->get(route('employee.results.export', ['round' => $round]))->assertOk()
            ->assertInertia(fn ($page) => $page->has('exportRows', 1)->where('exportRows.0.actual', 2)->where('exportRows.0.gap', -1)->missing('exportRows.0.lifecycle'));
    }

    public function test_dictionary_with_status_events_cannot_be_deleted_or_repurposed(): void
    {
        [$round, , $competency] = $this->fixture();
        $this->retire($competency, $round);
        DB::table('position_competencies')->where('competency_id', $competency)->delete();
        $this->delete(route('admin.competencies.destroy', $competency))->assertSessionHasErrors();
        $item = \App\Models\Competency::with('levels.indicators')->findOrFail($competency);
        $this->put(route('admin.competencies.update', $competency), [
            'name' => 'Different meaning', 'competency_type_id' => $item->competency_type_id,
            'assessment_method' => 'faculty', 'levels' => $item->levels->toArray(),
        ])->assertSessionHasErrors();
        $this->assertDatabaseHas('competencies', ['id' => $competency]);
    }

    public function test_catalogue_controls_are_role_specific_and_flag_off_keeps_payload_shape(): void
    {
        [$round, , $competency] = $this->fixture();
        $this->retire($competency, $round);
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('competencyLifecycle.enabled', true)->where('competencyLifecycle.role', 'admin'));
        $hr = User::factory()->create(['role_id' => $this->roleId('hr')]);
        $this->actingAs($hr)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('competencyLifecycle.role', 'hr'));
        config(['competency_lifecycle.enabled' => false]);
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->missing('competencyLifecycle'));
    }
}
