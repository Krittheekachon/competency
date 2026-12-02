<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DirectorParallelIdpService;
use App\Services\IdpFillMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class DirectorParallelIdpTest extends TestCase
{
    use BuildsFacultyAssessment, RefreshDatabase;

    private function fixture(int $count = 2, bool $submitted = true, string $finalRole = 'dean'): array
    {
        Mail::fake();
        $round = $this->activeFacultyRound();
        $director = User::factory()->create(['role_id' => $this->roleId('director'), 'is_active' => true]);
        [$cid] = $this->makeAssessable($director, $round);
        $assessment = $this->submittedAssessment($director, $round, $cid, 1);
        DB::table('assessments')->where('id', $assessment)->update(['status' => 'approved']);
        DB::table('competency_gaps')->where('assessment_id', $assessment)->update(['status' => 'approved']);
        $gap = DB::table('competency_gaps')->where('assessment_id', $assessment)->value('id');
        $reviewers = collect(range(1, $count))->map(fn () => User::factory()->create(['is_active' => true]));
        $dean = User::factory()->create(['role_id' => $this->roleId($finalRole), 'is_active' => true]);
        $admin = User::factory()->create(['role_id' => $this->roleId('admin'), 'is_active' => true]);
        $service = app(DirectorParallelIdpService::class);
        $data = ['assessment_round_id' => $round, 'reviewer_ids' => $reviewers->pluck('id')->all(), 'dean_id' => $dean->id, 'enabled' => true];
        $this->actingAs($admin)->putJson(route('admin.director-idp.update', $director->id), $data)->assertOk();
        $idp = DB::table('idps')->insertGetId(['user_id' => $director->id, 'assessment_round_id' => $round, 'year' => 2569, 'status' => 'partially_submitted', 'created_at' => now(), 'updated_at' => now()]);
        $item = DB::table('idp_items')->insertGetId(['idp_id' => $idp, 'competency_gap_id' => $gap, 'goal' => 'Director development', 'success_criteria' => 'Measurable result', 'status' => 'review_step_1', 'current_review_step' => 1, 'submission_version' => 1, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $activity = DB::table('idp_activities')->insertGetId(['idp_item_id' => $item, 'activity_name' => 'Practice', 'weight_percent' => 100, 'status' => 'planned', 'created_at' => now(), 'updated_at' => now()]);
        if ($submitted) {
            DB::transaction(fn () => $service->capture('plan', $item, $item, 1));
        } else {
            DB::table('idp_items')->where('id', $item)->update(['status' => 'draft', 'submission_version' => 0, 'current_review_step' => null, 'submitted_at' => null]);
        }

        return compact('round', 'director', 'reviewers', 'dean', 'admin', 'service', 'data', 'item', 'activity');
    }

    public static function counts(): array
    {
        return [[2], [3], [5]];
    }

    #[DataProvider('counts')]
    public function test_all_three_stages_wait_for_every_reviewer_then_dean(int $count): void
    {
        extract($this->fixture($count, true, 'employee'));
        $this->actingAs($dean)->post(route('idp-items.approve'), ['idpItemId' => $item])->assertSessionHasErrors();
        foreach ($reviewers as $index => $reviewer) {
            $this->actingAs($reviewer)->post(route('idp-items.approve'), ['idpItemId' => $item, 'comment' => 'private-plan'])->assertSessionHasNoErrors();
            $view = $service->inbox($dean)[0];
            $this->assertSame($index + 1, $view['completedCount']);
            $this->assertSame($index === $count - 1, $view['canReview']);
            if ($index < $count - 1) {
                $this->assertNull($view['content']);
                $this->assertSame([], $view['results']);
            }
        }
        $this->assertDatabaseHas('idp_items', ['id' => $item, 'status' => 'review_step_2']);
        $this->actingAs($dean)->post(route('idp-items.approve'), ['idpItemId' => $item])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('idp_items', ['id' => $item, 'status' => 'approved', 'approved_by' => $dean->id]);
        $this->assertDatabaseHas('idp_item_reviews', ['idp_item_id' => $item, 'review_step' => 2, 'reviewer_id' => $dean->id]);

        $this->actingAs($director)->post(route('employee.idp-activities.update-progress'), ['activityId' => $activity, 'action' => 'submit', 'topicIndex' => 0, 'periodStart' => now()->subDay()->toDateString(), 'periodEnd' => now()->toDateString(), 'progressNote' => 'Progress report'])->assertSessionHasNoErrors();
        $progress = DB::table('director_idp_attempts')->where('stage', 'progress')->first();
        $this->actingAs($director)->post(route('employee.idp-items.submit-completion'), ['idpItemId' => $item])->assertSessionHasErrors();
        $this->actingAs($dean)->post(route('director-idp.progress', $progress->id), ['decision' => 'approved'])->assertSessionHasErrors();
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->post(route('director-idp.progress', $progress->id), ['decision' => 'approved', 'comment' => 'private-progress'])->assertSessionHasNoErrors();
        }
        $this->actingAs($dean)->post(route('director-idp.progress', $progress->id), ['decision' => 'approved'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('director_idp_attempts', ['id' => $progress->id, 'status' => 'approved']);

        $this->actingAs($director)->post(route('employee.idp-items.submit-completion'), ['idpItemId' => $item])->assertSessionHasNoErrors();
        $completion = DB::table('idp_item_completion_submissions')->where('idp_item_id', $item)->first();
        $payload = ['completionPublicId' => $completion->public_id, 'operationStatus' => 'as_planned', 'achievementStatus' => 'met'];
        $this->actingAs($dean)->post(route('idp-completions.approve'), $payload)->assertSessionHasErrors();
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->post(route('idp-completions.approve'), $payload)->assertSessionHasNoErrors();
        }
        $this->assertDatabaseHas('idp_item_completion_submissions', ['id' => $completion->id, 'status' => 'review_step_2']);
        $this->actingAs($dean)->post(route('idp-completions.approve'), $payload)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('idp_item_completion_submissions', ['id' => $completion->id, 'status' => 'approved', 'result' => 'passed']);
        $this->assertDatabaseHas('idp_item_completion_reviews', ['completion_submission_id' => $completion->id, 'review_step' => 2, 'reviewer_id' => $dean->id]);
        $this->assertDatabaseHas('idp_activities', ['id' => $activity, 'status' => 'completed']);
        $this->assertSame($count * 3, DB::table('director_idp_reviews')->where('review_step', 1)->count());
    }

    public function test_plan_rejection_preserves_attempts_and_resubmission_uses_frozen_actors(): void
    {
        extract($this->fixture());
        $this->actingAs($reviewers[0])->post(route('idp-items.reject'), ['idpItemId' => $item, 'comment' => 'Revise plan'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('idp_items', ['id' => $item, 'status' => 'revision_required']);
        $this->actingAs($admin)->putJson(route('admin.director-idp.update', $director->id), $data)->assertUnprocessable();
        $oldSnapshot = DB::table('director_idp_attempts')->value('snapshot');
        DB::table('idp_items')->where('id', $item)->update(['status' => 'review_step_1', 'current_review_step' => 1, 'submission_version' => 2]);
        DB::transaction(fn () => $service->capture('plan', $item, $item, 2));
        $newSnapshot = json_decode(DB::table('director_idp_attempts')->orderByDesc('id')->value('snapshot'), true);
        $this->assertSame(json_decode($oldSnapshot, true)['reviewerIds'], $newSnapshot['reviewerIds']);
        $this->assertDatabaseCount('director_idp_attempts', 2);
        $this->assertDatabaseCount('director_idp_reviews', 1);
        $this->assertDatabaseHas('director_idp_audits', ['action' => 'rejected']);
    }

    public function test_outsiders_cannot_review_or_read_private_idp_content(): void
    {
        extract($this->fixture());
        $outsider = User::factory()->create(['is_active' => true]);
        $this->assertSame([], $service->inbox($outsider));
        $this->actingAs($outsider)->post(route('idp-items.approve'), ['idpItemId' => $item])->assertSessionHasErrors();
        $this->actingAs($outsider)->getJson(route('admin.director-idp.index'))->assertForbidden();
        $this->actingAs($director)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->has('currentUserIdp')->where('currentUser.idpReviewerSteps.0.step', 1));
    }

    public function test_existing_employee_form_submits_director_plan_without_a_sequential_idp_chain(): void
    {
        extract($this->fixture(2, false));
        app(IdpFillMode::class)->save('form');
        $gap = DB::table('idp_items')->where('id', $item)->value('competency_gap_id');
        $this->actingAs($director)->post(route('employee.idp.submit-item'), ['item' => ['competencyGapId' => $gap, 'goal' => 'Improve', 'successCriteria' => 'Measured', 'activities' => [['methodKey' => 'other-learning', 'activityName' => 'Practice', 'weightPercent' => 100]]]])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('director_idp_attempts', ['idp_item_id' => $item, 'stage' => 'plan', 'submission_version' => 1]);
        $this->assertDatabaseHas('idp_items', ['id' => $item, 'status' => 'review_step_1']);
        $this->assertDatabaseMissing('user_reviewer_steps', ['user_id' => $director->id, 'chain_type' => 'idp']);
    }

    public function test_progress_rejection_keeps_history_and_completion_waits_for_revised_progress(): void
    {
        extract($this->fixture());
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->post(route('idp-items.approve'), ['idpItemId' => $item])->assertSessionHasNoErrors();
        }
        $this->actingAs($dean)->post(route('idp-items.approve'), ['idpItemId' => $item])->assertSessionHasNoErrors();
        $payload = ['activityId' => $activity, 'action' => 'submit', 'topicIndex' => 0, 'periodStart' => now()->subDay()->toDateString(), 'periodEnd' => now()->toDateString(), 'progressNote' => 'Progress'];
        $this->actingAs($director)->post(route('employee.idp-activities.update-progress'), $payload)->assertSessionHasNoErrors();
        $attempt = DB::table('director_idp_attempts')->where('stage', 'progress')->first();
        $this->actingAs($reviewers[0])->post(route('director-idp.progress', $attempt->id), ['decision' => 'rejected', 'comment' => 'Add details'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('idp_activity_updates', ['id' => $attempt->subject_id, 'status' => 'draft']);
        $this->actingAs($director)->post(route('employee.idp-items.submit-completion'), ['idpItemId' => $item])->assertSessionHasErrors();
        $publicId = DB::table('idp_activity_updates')->where('id', $attempt->subject_id)->value('public_id');
        $this->actingAs($director)->post(route('employee.idp-activities.update-progress'), [...$payload, 'updatePublicId' => $publicId, 'progressNote' => 'Revised'])->assertSessionHasNoErrors();
        $this->assertDatabaseHas('director_idp_attempts', ['stage' => 'progress', 'subject_id' => $attempt->subject_id, 'submission_version' => 2, 'status' => 'parallel_pending']);
        $this->assertDatabaseHas('director_idp_reviews', ['attempt_id' => $attempt->id, 'decision' => 'rejected', 'comment' => 'Add details']);
    }

    public function test_progress_evidence_uses_frozen_reviewers_and_dean_completion_gate(): void
    {
        extract($this->fixture());
        DB::table('idp_items')->where('id', $item)->update(['status' => 'approved']);
        $update = DB::table('idp_activity_updates')->insertGetId(['public_id' => (string) Str::uuid(), 'activity_id' => $activity, 'topic_index' => 0, 'progress_note' => 'PRIVATE progress', 'status' => 'submitted', 'submission_version' => 1, 'updated_by' => $director->id, 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::transaction(fn () => $service->capture('progress', $update, $item, 1));
        Storage::fake('local');
        Storage::disk('local')->put('test-evidence.txt', 'test');
        $evidence = (string) Str::uuid();
        DB::table('idp_activity_update_evidences')->insert(['public_id' => $evidence, 'activity_update_id' => $update, 'kind' => 'file', 'storage_path' => 'test-evidence.txt', 'original_name' => 'evidence.txt', 'uploaded_by' => $director->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($reviewers[0])->get(route('idp-progress.evidence.show', $evidence))->assertOk();
        $this->actingAs($dean)->get(route('idp-progress.evidence.show', $evidence))->assertForbidden();
        $attempt = DB::table('director_idp_attempts')->where('stage', 'progress')->first();
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->post(route('director-idp.progress', $attempt->id), ['decision' => 'approved'])->assertSessionHasNoErrors();
        }
        $this->actingAs($dean)->get(route('idp-progress.evidence.show', $evidence))->assertOk();
    }
}
