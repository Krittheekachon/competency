<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class DirectorParallelHttpTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    public function test_admin_can_access_parallel_settings_by_default_without_environment_configuration(): void
    {
        $this->assertTrue(config('director_parallel_assessment.enabled'));
        $defaults = require base_path('config/director_parallel_assessment.php');
        $this->assertTrue($defaults['enabled']);
        $admin = User::factory()->create(['role_id' => $this->roleId('admin'), 'is_active' => true]);
        $this->actingAs($admin)->get(route('admin.director-settings.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('parallelEnabled', true));
        $this->getJson(route('admin.director-parallel.index'))->assertOk()->assertJsonPath('enabled', true);
    }

    public function test_modal_settings_json_is_admin_only_and_includes_existing_scope_configuration(): void
    {
        [, $director, , , , $admin] = $this->fixture();
        $this->actingAs($director)->getJson(route('admin.director-settings.index'))->assertForbidden();
        $this->actingAs($admin)->getJson(route('admin.director-settings.index'))->assertOk()
            ->assertJsonPath('parallelEnabled', true)
            ->assertJsonPath('directors.0.id', $director->id)
            ->assertJsonPath('directors.0.scope', 'all_support')
            ->assertJsonStructure(['directors', 'units']);
    }

    public function test_parallel_settings_include_reviewer_positions_for_search(): void
    {
        [, , , $reviewers, , $admin] = $this->fixture();
        $reviewer = $reviewers->first();
        $reviewer->update(['position' => 'รองคณบดีฝ่ายวิจัย']);
        $response = $this->actingAs($admin)->getJson(route('admin.director-parallel.index'))->assertOk();
        $row = collect($response->json('reviewers'))->firstWhere('id', $reviewer->id);
        $this->assertSame($reviewer->name, $row['name']);
        $this->assertSame('รองคณบดีฝ่ายวิจัย', $row['position']);
    }

    public function test_any_active_assigned_user_can_be_final_reviewer_but_must_wait_for_the_group(): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $finalReviewer = User::factory()->create(['role_id' => $this->roleId('employee'), 'is_active' => true]);
        $inactive = User::factory()->create(['is_active' => false]);
        foreach ([$director->id, $reviewers[0]->id, $inactive->id] as $invalidId) {
            $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), [...$payload, 'dean_id' => $invalidId])->assertUnprocessable();
        }
        $settings = $this->actingAs($admin)->getJson(route('admin.director-parallel.index'))->assertOk();
        $this->assertContains($finalReviewer->id, array_column($settings->json('deans'), 'id'));
        $this->putJson(route('admin.director-parallel.update', $director->id), [...$payload, 'dean_id' => $finalReviewer->id])->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $batch = DB::table('director_parallel_batches')->where('user_id', $director->id)->first();
        $assessment = DB::table('assessments')->where('user_id', $director->id)->value('id');
        $items = [['assessment_id' => $assessment, 'checked' => []]];
        $this->actingAs($finalReviewer)->getJson(route('director-parallel.inbox'))->assertJsonPath('items.0.items', []);
        $this->postJson(route('director-parallel.finalize', $batch->id), ['items' => $items])->assertUnprocessable();
        $this->actingAs($dean)->postJson(route('director-parallel.finalize', $batch->id), ['items' => $items])->assertForbidden();
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $batch->id), ['items' => $items, 'submit' => true])->assertOk();
        }
        $this->actingAs($finalReviewer)->getJson(route('director-parallel.inbox'))->assertJsonPath('items.0.canFinalize', true);
        $this->postJson(route('director-parallel.finalize', $batch->id), ['items' => $items])->assertOk();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'approved']);
    }

    private function fixture(int $reviewerCount = 4): array
    {
        Mail::fake();
        config(['director_parallel_assessment.enabled' => true]);
        $round = $this->activeFacultyRound();
        $director = User::factory()->create(['role_id' => $this->roleId('director'), 'is_active' => true]);
        [$competency] = $this->makeAssessable($director, $round, 'สายบริหาร');
        DB::table('position_titles')->where('id', $director->position_title_id)->update([
            'workline_type' => 'management', 'workline_id' => DB::table('worklines')->where('name', 'สายบริหาร')->value('id'),
        ]);
        $director->update(['department' => null, 'position_id' => null, 'position' => 'QA Faculty '.$director->id]);
        DB::table('competencies')->where('id', $competency)->update(['assessment_method' => 'faculty']);
        $reviewers = collect(range(1, $reviewerCount))->map(fn () => User::factory()->create(['role_id' => $this->roleId('deputy_dean'), 'is_active' => true]));
        $dean = User::factory()->create(['role_id' => $this->roleId('dean'), 'is_active' => true]);
        $admin = User::factory()->create(['role_id' => $this->roleId('admin'), 'is_active' => true]);
        $payload = ['assessment_round_id' => $round, 'reviewer_ids' => $reviewers->pluck('id')->all(), 'dean_id' => $dean->id, 'enabled' => true];

        return [$round, $director, $competency, $reviewers, $dean, $admin, $payload];
    }

    public function test_parallel_assignment_enables_the_existing_approval_menu_for_every_reviewer_role(): void
    {
        [, $director, , $reviewers, , $admin, $payload] = $this->fixture(2);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $reviewer = $reviewers[0];
        foreach (['employee' => 'emp-assessment-review', 'hr' => 'hr-assessment-review',
            'admin' => 'admin-assessment-review', 'supervisor' => 'dh-assess', 'dept_head' => 'dh-assess',
            'dean' => 'manager-assessment-approval', 'director' => 'review'] as $role => $pageId) {
            $reviewer->forceFill(['role_id' => $this->roleId($role)])->save();
            $reviewer->unsetRelation('role');
            $this->actingAs($reviewer)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
                ->where('assessmentApprovalModule.enabled', true)
                ->where('assessmentApprovalModule.directorParallel.enabled', true)
                ->where('assessmentApprovalModule.directorParallel.items', []));
            $this->get(route('director-parallel.review'))->assertRedirect(route('dashboard', ['page' => $pageId]));
        }
    }

    public function test_normal_and_parallel_assessments_share_the_same_approval_module_without_self_or_outsider_access(): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture(2);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), [
            'competency_id' => $competency, 'checked_indicators' => [], 'score' => 0,
        ])->assertSessionHasNoErrors();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee'), 'is_active' => true]);
        $position = DB::table('positions')->where('position_title_id', $director->position_title_id)->first();
        $employee->forceFill([
            'position_id' => $position->id, 'position_title_id' => $director->position_title_id,
            'position' => $position->name, 'workline' => $director->workline,
            'department' => DB::table('job_families')->where('id', $position->job_family_id)->value('name'),
            'level_id' => $director->level_id, 'level' => $director->level,
        ])->save();
        $this->assignReviewer($employee, $reviewers[0]);
        $this->submittedAssessment($employee, $round, $competency, 2);
        // Existing sequential assignments must not create a second director row.
        $this->assignReviewer($director, $reviewers[0]);
        $this->assignReviewer($director, $dean, 2);
        $this->actingAs($reviewers[0])->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->has('assessmentApprovalModule.items', 1)
            ->has('assessmentApprovalModule.directorParallel.items', 1)
            ->where('assessmentApprovalModule.directorParallel.items.0.actorRole', 'reviewer')
            ->missing('directorParallelNavigation'));
        $this->actingAs($dean)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->where('assessmentApprovalModule.enabled', true)
            ->has('assessmentApprovalModule.items', 0)
            ->where('assessmentApprovalModule.directorParallel.items.0.actorRole', 'dean')
            ->where('assessmentApprovalModule.directorParallel.items.0.items', []));
        $this->actingAs($director)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->missing('assessmentApprovalModule.directorParallel')
            ->where('directorParallelSelf.items.0.actorRole', 'director')
            ->where('directorParallelSelf.items.0.items', []));
        $this->get(route('director-parallel.review'))->assertRedirect(route('dashboard', ['page' => 'own-results']));
        $outsider = User::factory()->create(['role_id' => $this->roleId('employee')]);
        $this->actingAs($outsider)->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
            ->missing('assessmentApprovalModule.directorParallel'));
    }

    public function test_only_admin_can_configure_the_director_parallel_route(): void
    {
        [, $director, , $reviewers, , $admin, $payload] = $this->fixture();
        $this->actingAs($reviewers->first())->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertForbidden();
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->getJson(route('admin.director-parallel.index'))->assertOk();
        $this->actingAs($director)->getJson(route('admin.director-parallel.index'))->assertForbidden();
    }

    public static function dynamicReviewerCounts(): array
    {
        return [[2], [3], [5]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dynamicReviewerCounts')]
    public function test_dynamic_http_assignment_freezes_and_dean_receives_progress_only_until_complete(int $count): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture($count);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $reordered = [...$payload, 'reviewer_ids' => array_reverse($payload['reviewer_ids'])];
        $this->putJson(route('admin.director-parallel.update', $director->id), $reordered)->assertOk();
        $this->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $batch = DB::table('director_parallel_batches')->where('user_id', $director->id)->first();
        $snapshot = $batch->snapshot;
        $assessment = DB::table('assessments')->where('user_id', $director->id)->value('id');
        $items = [['assessment_id' => $assessment, 'checked' => [], 'comment' => 'PRIVATE-REVIEW-COMMENT']];
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $reordered)->assertUnprocessable();
        $this->assertSame($snapshot, DB::table('director_parallel_batches')->where('id', $batch->id)->value('snapshot'));
        foreach ($reviewers as $index => $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $batch->id), ['items' => $items, 'submit' => true])->assertOk();
            $response = $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->assertOk()
                ->assertJsonPath('items.0.totalCount', $count)->assertJsonPath('items.0.completedCount', $index + 1)
                ->assertJsonCount($count, 'items.0.reviewerProgress');
            if ($index < $count - 1) {
                $response->assertJsonPath('items.0.items', [])->assertDontSee('PRIVATE-REVIEW-COMMENT');
                $this->get(route('director-parallel.review'))->assertRedirect(route('dashboard', ['page' => 'manager-assessment-approval']));
                $this->get(route('dashboard', ['page' => 'manager-assessment-approval']))->assertOk()->assertInertia(fn ($page) => $page
                    ->where('assessmentApprovalModule.directorParallel.items.0.items', []));
                $this->postJson(route('director-parallel.finalize', $batch->id), ['items' => $items])->assertUnprocessable();
                $this->postJson(route('director-parallel.return', $batch->id), ['reason' => 'early'])->assertForbidden();
            } else {
                $response->assertJsonPath('items.0.canFinalize', true)->assertJsonCount($count, 'items.0.items.0.reviewerResults');
            }
        }
    }

    public function test_existing_self_form_fans_out_to_four_and_legacy_approval_cannot_skip_group(): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('currentUser.readiness.key', 'ready'));
        $submission = ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0];
        $this->postJson(route('assessments.draft'), $submission)->assertOk();
        $this->post(route('assessments.save'), $submission)->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assessments', ['user_id' => $director->id, 'assessment_round_id' => $round, 'status' => 'self_submitted']);
        $this->assertDatabaseHas('director_parallel_batches', ['user_id' => $director->id, 'assessment_round_id' => $round, 'status' => 'parallel_pending']);
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonCount(1, 'items');
        }
        $this->actingAs($dean)->postJson(route('assessments.approve'), ['user_id' => $director->id, 'competency_id' => $competency])->assertForbidden();
        $this->assertDatabaseHas('assessments', ['user_id' => $director->id, 'assessment_round_id' => $round, 'status' => 'self_submitted']);
        $this->actingAs($director)->postJson(route('assessments.draft'), $submission)->assertUnprocessable();
    }

    public function test_four_full_submissions_unlock_dean_and_direct_api_hides_peer_scores(): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $inbox = $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->assertOk()->json();
        $batch = $inbox['items'][0];
        $this->assertFalse($batch['canFinalize']);
        $assessment = DB::table('assessments')->where('user_id', $director->id)->where('assessment_round_id', $round)->value('id');
        $items = [['assessment_id' => $assessment, 'checked' => [], 'comment' => 'Checked']];
        $this->postJson(route('director-parallel.finalize', $batch['id']), ['items' => $items])->assertUnprocessable();
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $batch['id']), ['items' => $items, 'submit' => true])->assertOk();
            $this->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonMissingPath('items.0.items.0.reviewerResults');
        }
        $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->assertOk()
            ->assertJsonPath('items.0.canFinalize', true)->assertJsonCount(4, 'items.0.items.0.reviewerResults');
        $this->actingAs($reviewers[0])->postJson(route('director-parallel.return', $batch['id']), ['reason' => 'Already submitted'])->assertForbidden();
        $this->actingAs($dean);
        $this->postJson(route('director-parallel.finalize', $batch['id']), ['items' => $items])->assertOk();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'approved']);
        $outsider = User::factory()->create(['role_id' => $this->roleId('employee'), 'is_active' => true]);
        $this->actingAs($outsider)->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonCount(0, 'items');
        $this->postJson(route('director-parallel.save-review', $batch['id']), ['items' => $items, 'submit' => true])->assertForbidden();
    }

    public function test_parallel_evidence_request_opens_existing_self_form_and_files_for_frozen_reviewers_only(): void
    {
        Storage::fake('local');
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $submission = ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0];
        $this->actingAs($director)->post(route('assessments.save'), $submission)->assertSessionHasNoErrors();
        $batch = $this->actingAs($reviewers[0])->getJson(route('director-parallel.inbox'))->json('items.0.id');
        // Historical evidence requests remain readable; new return requests are prohibited.
        $this->postJson(route('director-parallel.return', $batch), ['reason' => 'Please attach evidence', 'evidence' => true])->assertForbidden();
        $snapshot = json_decode(DB::table('director_parallel_batches')->where('id', $batch)->value('snapshot'), true);
        $snapshot['evidenceRequested'] = true;
        $snapshot['evidenceCompetencyIds'] = [$competency];
        DB::table('director_parallel_batches')->where('id', $batch)->update(['status' => 'paused', 'snapshot' => json_encode($snapshot)]);
        DB::table('assessments')->where('user_id', $director->id)->where('competency_id', $competency)->update(['status' => 'revision_required']);
        DB::table('competency_gaps')->whereIn('assessment_id', DB::table('assessments')->where('user_id', $director->id)->where('competency_id', $competency)->select('id'))->update(['status' => 'revision_required', 'requires_idp' => false]);
        $this->actingAs($director)->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('directorParallelEvidenceRequestedIds', [$competency]));
        $this->postJson(route('assessments.save'), $submission)->assertUnprocessable()->assertJsonValidationErrors('evidence');
        $this->post(route('assessments.evidence.store'), ['competency_id' => $competency,
            'evidenceFiles' => [UploadedFile::fake()->create('director-evidence.pdf', 20, 'application/pdf')]], ['Accept' => 'application/json'])->assertOk();
        $evidence = DB::table('assessment_level_evidences')->value('public_id');
        $this->actingAs($reviewers[0])->get(route('assessments.evidence.show', $evidence))->assertOk();
        $outsider = User::factory()->create(['role_id' => $this->roleId('employee'), 'is_active' => true]);
        $this->actingAs($outsider)->get(route('assessments.evidence.show', $evidence))->assertForbidden();
        $this->actingAs($director)->post(route('assessments.save'), $submission)->assertSessionHasNoErrors();
        $this->actingAs($reviewers[0])->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonCount(1, 'items.0.items.0.evidences');
    }

    public function test_each_competency_is_sent_reviewed_and_approved_independently(): void
    {
        [$round, $director, $first, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $row = (array) DB::table('competencies')->where('id', $first)->first();
        unset($row['id']);
        $row['code'] = 'CC-PARALLEL-SECOND';
        $second = DB::table('competencies')->insertGetId($row);
        foreach (DB::table('competency_levels')->where('competency_id', $first)->get() as $oldLevel) {
            $level = (array) $oldLevel;
            unset($level['id']);
            $level['competency_id'] = $second;
            $newLevel = DB::table('competency_levels')->insertGetId($level);
            foreach (DB::table('comp_level_indicators')->where('competency_level_id', $oldLevel->id)->get() as $oldIndicator) {
                $indicator = (array) $oldIndicator;
                unset($indicator['id']);
                $indicator['competency_level_id'] = $newLevel;
                DB::table('comp_level_indicators')->insert($indicator);
            }
        }
        DB::table('position_competencies')->insert(['assessment_round_id' => $round,
            'position_title_id' => $director->position_title_id, 'competency_id' => $second,
            'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $first, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $firstAssessment = DB::table('assessments')->where('user_id', $director->id)->where('competency_id', $first)->value('id');
        $firstBatch = null;
        foreach ($reviewers as $reviewer) {
            $firstBatch = $this->actingAs($reviewer)->getJson(route('director-parallel.inbox'))->assertOk()
                ->assertJsonCount(1, 'items')->assertJsonPath('items.0.competencyId', $first)
                ->assertJsonPath('items.0.canReview', true)->assertJsonCount(1, 'items.0.items')
                ->assertJsonCount(2, 'items.0.allTopics')
                ->assertJsonPath('items.0.allTopics.1.competencyId', $second)->json('items.0.id');
            $definitions = $this->getJson(route('director-parallel.inbox'))->json('items.0.allTopics');
            foreach ($definitions as $definition) {
                $this->assertArrayNotHasKey('selfScore', $definition);
                $this->assertArrayNotHasKey('selfChecked', $definition);
                $this->assertArrayNotHasKey('assessmentId', $definition);
                $this->assertArrayNotHasKey('ownReview', $definition);
            }
            $this->get(route('dashboard'))->assertOk()->assertInertia(fn ($page) => $page
                ->where('assessmentApprovalModule.directorParallel.items.0.canReview', true)
                ->has('assessmentApprovalModule.directorParallel.items.0.allTopics', 2));
            $this->postJson(route('director-parallel.save-review', $firstBatch), [
                'items' => [['assessment_id' => $firstAssessment, 'checked' => []]], 'submit' => true,
            ])->assertOk();
        }
        // The final approver can finish the first competency before the second has even been submitted.
        $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->assertJsonPath('items.0.canFinalize', true);
        $this->postJson(route('director-parallel.finalize', $firstBatch), [
            'items' => [['assessment_id' => $firstAssessment, 'checked' => []]],
        ])->assertOk();
        $this->assertDatabaseHas('assessments', ['id' => $firstAssessment, 'status' => 'approved']);
        $this->assertDatabaseMissing('assessments', ['user_id' => $director->id, 'competency_id' => $second, 'status' => 'self_submitted']);
        $firstReviews = DB::table('director_parallel_reviews')->where('batch_id', $firstBatch)->orderBy('id')->get()->toJson();

        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $second, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $secondAssessment = DB::table('assessments')->where('user_id', $director->id)->where('competency_id', $second)->value('id');
        $queue = $this->actingAs($reviewers[0])->getJson(route('director-parallel.inbox'))->assertJsonCount(2, 'items')->json('items');
        $secondItem = collect($queue)->firstWhere('competencyId', $second);
        $secondBatch = $secondItem['id'];
        $this->assertTrue($secondItem['canReview']);
        $this->assertSame('approved', collect($queue)->firstWhere('competencyId', $first)['status']);
        $this->postJson(route('director-parallel.save-review', $secondBatch), [
            'items' => [['assessment_id' => $firstAssessment, 'checked' => []]], 'submit' => true,
        ])->assertUnprocessable();
        $this->postJson(route('director-parallel.save-review', $secondBatch), [
            'items' => [['assessment_id' => $secondAssessment, 'checked' => []]], 'submit' => true,
        ])->assertOk();
        $this->actingAs($reviewers[1])->postJson(route('director-parallel.return', $secondBatch), ['reason' => 'Cannot return'])->assertForbidden();
        $this->assertDatabaseHas('assessments', ['id' => $secondAssessment, 'status' => 'self_submitted']);
        $this->assertDatabaseHas('assessments', ['id' => $firstAssessment, 'status' => 'approved']);
        foreach ($reviewers->skip(1) as $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $secondBatch), [
                'items' => [['assessment_id' => $secondAssessment, 'checked' => []]], 'submit' => true,
            ])->assertOk();
        }
        $this->actingAs($dean)->postJson(route('director-parallel.return', $secondBatch), ['reason' => 'Cannot return either'])->assertForbidden();
        $this->postJson(route('director-parallel.finalize', $secondBatch), [
            'items' => [['assessment_id' => $secondAssessment, 'checked' => []]],
        ])->assertOk();
        $this->assertDatabaseHas('assessments', ['id' => $secondAssessment, 'status' => 'approved']);
        $this->assertSame($firstReviews, DB::table('director_parallel_reviews')->where('batch_id', $firstBatch)->orderBy('id')->get()->toJson());
        $this->assertDatabaseHas('director_parallel_reviews', ['batch_id' => $secondBatch, 'assessment_id' => $secondAssessment]);
    }

    public function test_dean_sees_four_separate_scores_and_sets_the_final_result_used_by_existing_export(): void
    {
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $batch = $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->json('items.0.id');
        $assessment = DB::table('assessments')->where('user_id', $director->id)->where('assessment_round_id', $round)->value('id');
        $levelOne = DB::table('competency_levels')->where('competency_id', $competency)->where('level', 1)->value('id');
        $levelThree = DB::table('competency_levels')->where('competency_id', $competency)->where('level', 3)->value('id');
        $oneKeys = array_map(fn ($index) => "$competency:$levelOne:$index", range(0, 2));
        $checks = [[], [$oneKeys[0]], $oneKeys, [...$oneKeys, "$competency:$levelThree:0"]];
        foreach ($reviewers as $index => $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $batch), [
                'items' => [['assessment_id' => $assessment, 'checked' => $checks[$index], 'comment' => 'private-review-'.$index]], 'submit' => true,
            ])->assertOk();
        }
        $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->assertOk()
            ->assertJsonCount(4, 'items.0.items.0.reviewerResults')->assertJsonPath('items.0.items.0.temporaryAverage', 1.5);
        $this->postJson(route('director-parallel.finalize', $batch), ['items' => [['assessment_id' => $assessment, 'checked' => $oneKeys]]])->assertOk();
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $assessment, 'actual_level' => 2, 'gap' => -1, 'status' => 'approved']);
        $this->actingAs($director)->get(route('employee.results.export', ['round' => $round]))->assertOk()
            ->assertDontSee('private-review-')->assertInertia(fn ($page) => $page->where('exportRows.0.actual', 2)->where('exportRows.0.gap', -1));
    }

    public function test_fc_preselection_keeps_its_existing_first_reviewer_approval_before_parallel_scoring(): void
    {
        [$round, $director, $competency, $reviewers, , $admin, $payload] = $this->fixture();
        DB::table('competency_types')->where('id', DB::table('competencies')->where('id', $competency)->value('competency_type_id'))->update(['code' => 'FC']);
        DB::table('position_fc_selection_rules')->insert(['assessment_round_id' => $round,
            'position_id' => DB::table('position_competencies')->where('competency_id', $competency)->value('position_id'),
            'position_title_id' => $director->position_title_id, 'required_fc_count' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('employee.fc-topic-selection.submit'), ['competency_ids' => [$competency]])->assertSessionHasNoErrors();
        $selection = DB::table('fc_topic_selections')->where('user_id', $director->id)->first();
        $this->assertSame($reviewers[0]->id, (int) $selection->submitted_to);
        $this->actingAs($reviewers[0])->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page
            ->where('fcTopicApprovalModule.enabled', true)->has('fcTopicApprovalModule.items', 1));
        $this->post(route('fc-topic-selections.approve'), ['selection_id' => $selection->id])->assertSessionHasNoErrors();
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'score' => 0, 'checked_indicators' => []])->assertSessionHasNoErrors();
        $this->actingAs($reviewers[0])->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_hr_assigned_director_can_assess_fc_without_topic_selection(): void
    {
        [$round, $director, $competency, $reviewers, , $admin, $payload] = $this->fixture();
        DB::table('assessment_rounds')->where('id', $round)->update(['topic_assignment_mode' => 'hr_assigned']);
        DB::table('competency_types')->where('id', DB::table('competencies')->where('id', $competency)->value('competency_type_id'))->update(['code' => 'FC']);
        DB::table('position_fc_selection_rules')->insert([
            'assessment_round_id' => $round,
            'position_id' => DB::table('position_competencies')->where('competency_id', $competency)->value('position_id'),
            'position_title_id' => $director->position_title_id, 'required_fc_count' => 1,
        ]);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->post(route('assessments.save'), [
            'competency_id' => $competency, 'score' => 0, 'checked_indicators' => [],
        ])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('fc_topic_selections', 0);
        $this->actingAs($reviewers[0])->getJson(route('director-parallel.inbox'))->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_inactive_final_reviewer_cannot_read_peer_scores_finalize_or_download_evidence(): void
    {
        Storage::fake('local');
        [$round, $director, $competency, $reviewers, $dean, $admin, $payload] = $this->fixture();
        $this->assignReviewer($director, $dean);
        $this->actingAs($admin)->putJson(route('admin.director-parallel.update', $director->id), $payload)->assertOk();
        $this->actingAs($director)->postJson(route('assessments.draft'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertOk();
        $this->post(route('assessments.evidence.store'), ['competency_id' => $competency,
            'evidenceFiles' => [UploadedFile::fake()->create('revoked-dean.pdf', 10, 'application/pdf')]], ['Accept' => 'application/json'])->assertOk();
        $evidence = DB::table('assessment_level_evidences')->value('public_id');
        $this->actingAs($director)->post(route('assessments.save'), ['competency_id' => $competency, 'checked_indicators' => [], 'score' => 0])->assertSessionHasNoErrors();
        $batch = $this->actingAs($dean)->getJson(route('director-parallel.inbox'))->json('items.0.id');
        $assessment = DB::table('assessments')->where('user_id', $director->id)->where('assessment_round_id', $round)->value('id');
        $items = [['assessment_id' => $assessment, 'checked' => []]];
        foreach ($reviewers as $reviewer) {
            $this->actingAs($reviewer)->postJson(route('director-parallel.save-review', $batch), ['items' => $items, 'submit' => true])->assertOk();
        }
        $dean->update(['is_active' => false]);
        $this->assertSame(['items' => []], app(\App\Services\DirectorParallelAssessmentService::class)->inbox($dean->fresh()));
        $this->actingAs($dean->fresh())->getJson(route('director-parallel.inbox'))->assertRedirect();
        $this->actingAs($dean->fresh())->postJson(route('director-parallel.finalize', $batch), ['items' => $items])->assertRedirect();
        $this->actingAs($dean->fresh())->get(route('assessments.evidence.show', $evidence))->assertRedirect();
        $this->assertDatabaseHas('assessments', ['id' => $assessment, 'status' => 'self_submitted']);
    }
}
