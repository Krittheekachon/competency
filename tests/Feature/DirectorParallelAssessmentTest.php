<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DirectorParallelAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class DirectorParallelAssessmentTest extends TestCase
{
    use BuildsFacultyAssessment, RefreshDatabase;

    private function scenario(?callable $prepare = null, int $reviewerCount = 4): array
    {
        config(['director_parallel_assessment.enabled' => true]);
        $round = $this->activeFacultyRound();
        $role = DB::table('roles')->where('key', 'director')->value('id') ?: DB::table('roles')->insertGetId(['key' => 'director', 'name' => 'Director', 'created_at' => now(), 'updated_at' => now()]);
        $director = User::factory()->create(['role_id' => $role, 'is_active' => true]);
        [$cid,$levels] = $this->makeAssessable($director, $round);
        $dean = User::factory()->create(['role_id' => $this->roleId('dean'), 'is_active' => true]);
        $reviewers = collect(range(1, $reviewerCount))->map(fn () => User::factory()->create(['is_active' => true]));
        $admin = User::factory()->create(['role_id' => $this->roleId('admin')]);
        $service = app(DirectorParallelAssessmentService::class);
        $service->configure($admin, $director->id, $round, $reviewers->pluck('id')->all(), $dean->id, true);
        if ($prepare) {
            $prepare($service, $director, $round, $cid, $admin);
        }
        $aid = $this->submittedAssessment($director, $round, $cid, 3);
        $service->submitSelf($director, $round);
        $batch = DB::table('director_parallel_batches')->where('user_id', $director->id)->orderByDesc('id')->first();

        return compact('service', 'director', 'dean', 'reviewers', 'admin', 'round', 'aid', 'cid', 'levels', 'batch');
    }

    private function legacyPaused(object $batch, int $assessmentId, bool $evidence = false): void
    {
        $snapshot = json_decode($batch->snapshot, true);
        $snapshot['evidenceRequested'] = $evidence;
        $snapshot['evidenceCompetencyIds'] = $evidence ? [$batch->competency_id] : [];
        DB::table('director_parallel_batches')->where('id', $batch->id)->update(['status' => 'paused', 'snapshot' => json_encode($snapshot)]);
        DB::table('assessments')->where('id', $assessmentId)->update(['status' => 'revision_required']);
    }

    public function test_no_parallel_actor_can_return_a_director_topic_even_after_another_reviewer_submits(): void
    {
        extract($this->scenario());
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        foreach ([$reviewers[0], $reviewers[1], $dean] as $actor) {
            try {
                $service->returnForRevision($actor, $batch->id, 'Return attempt', true);
                $this->fail('Director topic returned');
            } catch (HttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
        }
        $this->assertDatabaseHas('director_parallel_batches', ['id' => $batch->id, 'status' => 'parallel_pending']);
        $this->assertDatabaseHas('assessments', ['id' => $aid, 'status' => 'self_submitted']);
        $this->assertDatabaseCount('director_parallel_reviews', 1);
        $this->assertDatabaseMissing('director_parallel_audits', ['batch_id' => $batch->id, 'action' => 'returned']);
    }

    public function test_four_whole_reviews_are_required_and_peer_results_are_private(): void
    {
        extract($this->scenario());
        foreach ($reviewers as $i => $reviewer) {
            $service->saveReview($reviewer, $batch->id, [['assessment_id' => $aid, 'checked' => ["$cid:{$levels[1]}:0"], 'comment' => "private-$i"]], true);
            $deanItem = $service->inbox($dean, $round)['items'][0];
            $this->assertSame($i + 1, $deanItem['progress']['completed']);
            $this->assertSame($i === 3, $deanItem['canFinalize']);
        }
        $payload = json_encode($service->inbox($reviewers[0], $round));
        $this->assertStringNotContainsString('private-1', $payload);
        $this->assertStringNotContainsString('reviewerResults', $payload);
        $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => []]]);
        $this->assertDatabaseHas('assessments', ['id' => $aid, 'status' => 'approved', 'score' => 0]);
        $this->assertDatabaseHas('competency_gaps', ['assessment_id' => $aid, 'actual_level' => 0, 'gap' => -3, 'status' => 'approved']);
    }

    public static function reviewerCounts(): array
    {
        return [[2], [3], [4], [5]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reviewerCounts')]
    public function test_dynamic_groups_keep_two_steps_hide_incomplete_results_and_average_submitted_scores(int $count): void
    {
        {
            extract($this->scenario(null, $count));
            $steps = $service->reviewerSteps($director, $round);
            $this->assertSame(array_fill(0, $count, 1), array_column(array_slice($steps, 0, $count), 'step'));
            $this->assertSame(2, $steps[$count]['step']);
            $this->assertSame($reviewers[0]->id, app(\App\Services\ReviewerChainResolver::class)->firstReviewerId($director));
            $items = [['assessment_id' => $aid, 'checked' => ["$cid:{$levels[1]}:0"], 'comment' => 'private submitted result']];
            $service->saveReview($reviewers[0], $batch->id, $items, false);
            $view = $service->inbox($dean, $round)['items'][0];
            $this->assertSame(0, $view['completedCount']);
            foreach ($reviewers as $index => $reviewer) {
                $payload = $index === 0 ? $items : [['assessment_id' => $aid, 'checked' => []]];
                $service->saveReview($reviewer, $batch->id, $payload, true);
                $view = $service->inbox($dean, $round)['items'][0];
                $this->assertSame($count, $view['totalCount']);
                $this->assertCount($count, $view['reviewerProgress']);
                $this->assertSame($count - $index - 1, $view['pendingCount']);
                if ($index < $count - 1) {
                    $this->assertSame([], $view['items']);
                    $this->assertFalse($view['canFinalize']);
                    $this->assertStringNotContainsString('private submitted result', json_encode($view));
                    try {
                        $service->returnForRevision($dean, $batch->id, 'early return');
                        $this->fail('Dean returned an incomplete group');
                    } catch (HttpException $e) {
                        $this->assertSame(403, $e->getStatusCode());
                    }
                }
            }
            $this->assertTrue($view['canFinalize']);
            $this->assertCount($count, $view['items'][0]['reviewerResults']);
            $expected = DB::table('director_parallel_reviews')->where('batch_id', $batch->id)->where('decision', 'submitted')->avg('score');
            $this->assertEqualsWithDelta($expected, $view['items'][0]['temporaryAverage'], 0.00001);
            $service->finalize($dean, $batch->id, $items);
            $this->assertDatabaseHas('scores', ['assessment_id' => $aid, 'assessor_id' => $dean->id, 'assessor_role' => 'supervisor_2']);
            $this->assertDatabaseHas('assessment_reviewer_indicator_results', ['assessment_id' => $aid, 'reviewer_id' => $dean->id, 'review_step' => 2]);
        }
    }

    public function test_invalid_counts_and_inactive_or_overlapping_reviewers_are_rejected(): void
    {
        extract($this->scenario());
        $inactive = User::factory()->create(['is_active' => false]);
        foreach ([[], [$reviewers[0]->id], [$reviewers[0]->id, $reviewers[0]->id], [$reviewers[0]->id, $inactive->id], [$reviewers[0]->id, $director->id], [$reviewers[0]->id, $dean->id]] as $ids) {
            try {
                $service->configure($admin, $director->id, $round, $ids, $dean->id, true);
                $this->fail('Invalid reviewer assignment accepted');
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors());
            }
        }
    }

    public function test_malformed_or_empty_snapshot_cannot_unlock_dean(): void
    {
        extract($this->scenario());
        $original = json_decode($batch->snapshot, true);
        foreach ([[], [1], [1, 1]] as $ids) {
            $snapshot = [...$original, 'reviewerIds' => $ids];
            DB::table('director_parallel_batches')->where('id', $batch->id)->update(['snapshot' => json_encode($snapshot), 'status' => 'dean_pending']);
            $this->assertSame([], $service->inbox($dean, $round)['items']);
            try {
                $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => []]]);
                $this->fail('Malformed snapshot accepted');
            } catch (ValidationException $e) {
            }
        }
        DB::table('director_parallel_batches')->where('id', $batch->id)->update(['snapshot' => json_encode([...$original, 'topics' => []]), 'status' => 'dean_pending']);
        $this->assertFalse($service->inbox($dean, $round)['items'][0]['canFinalize']);
    }

    public function test_historical_return_resubmit_keeps_history_and_resets_four_reviews(): void
    {
        extract($this->scenario());
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        $this->legacyPaused($batch, $aid, true);
        try {
            $service->saveReview($reviewers[2], $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
            $this->fail('Paused group accepted submission');
        } catch (ValidationException $e) {
        }
        DB::table('assessments')->where('id', $aid)->update(['status' => 'self_submitted']);
        $service->submitSelf($director, $round);
        $this->assertDatabaseCount('director_parallel_batches', 2);
        $this->assertDatabaseCount('director_parallel_reviews', 1);
        $this->assertSame(0, $service->inbox($dean, $round)['items'][0]['progress']['completed']);
    }

    public function test_dean_cannot_finalize_early_and_outsider_cannot_review(): void
    {
        extract($this->scenario());
        try {
            $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => []]]);
            $this->fail('Early approval');
        } catch (ValidationException $e) {
        }
        $this->expectException(HttpException::class);
        $service->saveReview(User::factory()->create(), $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
    }

    public function test_configuration_requires_exactly_four_distinct_people(): void
    {
        extract($this->scenario());
        $this->expectException(ValidationException::class);
        $service->configure($admin, $director->id, $round, [$reviewers[0]->id, $reviewers[0]->id], $dean->id, true);
    }

    public function test_full_form_submission_rejects_missing_topics_atomically(): void
    {
        extract($this->scenario());
        $this->expectException(ValidationException::class);
        try {
            $service->saveReview($reviewers[0], $batch->id, [], true);
        } finally {
            $this->assertDatabaseCount('director_parallel_reviews', 0);
        }
    }

    public function test_config_changes_do_not_replace_frozen_reviewers_and_old_attempt_is_locked(): void
    {
        extract($this->scenario());
        $replacement = User::factory()->create(['is_active' => true]);
        try {
            $service->configure($admin, $director->id, $round, [$replacement->id, $reviewers[1]->id, $reviewers[2]->id, $reviewers[3]->id], $dean->id, true);
            $this->fail('Started batch accepted configuration change');
        } catch (ValidationException $e) {
        }
        $this->assertSame($reviewers[0]->id, $service->reviewerSteps($director, $round)[0]['reviewerId']);
        $this->legacyPaused($batch, $aid);
        DB::table('assessments')->where('id', $aid)->update(['status' => 'self_submitted']);
        $service->submitSelf($director, $round);
        $this->expectException(ValidationException::class);
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
    }

    public function test_flag_off_does_not_access_feature_tables(): void
    {
        config(['director_parallel_assessment.enabled' => false]);
        $user = User::factory()->create();
        $service = app(DirectorParallelAssessmentService::class);
        $this->assertFalse($service->configuredFor($user, 1));
        $this->assertNull($service->navigation($user));
        $this->assertSame(['items' => []], $service->inbox($user));
    }

    public function test_dean_checked_results_are_published_to_legacy_result_store(): void
    {
        extract($this->scenario());
        foreach ($reviewers as $r) {
            $service->saveReview($r, $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        }
        $key = "$cid:{$levels[1]}:0";
        $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => [$key]]]);
        $this->assertDatabaseHas('assessment_reviewer_indicator_results', ['assessment_id' => $aid, 'reviewer_id' => $dean->id, 'indicator_key' => $key]);
    }

    public function test_university_reviewers_and_final_reviewer_adjust_checked_behaviors_without_trusting_forged_scores(): void
    {
        extract($this->scenario());
        $snapshot = json_decode($batch->snapshot, true);
        $snapshot['topics'][0]['method'] = 'standard';
        DB::table('director_parallel_batches')->where('id', $batch->id)->update(['snapshot' => json_encode($snapshot)]);
        try {
            $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'score' => 99, 'checked' => ['forged']]], true);
            $this->fail('Forged behavior accepted');
        } catch (ValidationException $exception) {}
        $key = "$cid:{$levels[1]}:0";
        foreach ($reviewers as $reviewer) {
            $service->saveReview($reviewer, $batch->id, [['assessment_id' => $aid, 'score' => 99, 'checked' => [$key]]], true);
        }
        $this->assertDatabaseHas('director_parallel_reviews', ['batch_id' => $batch->id, 'score' => 0.25]);
        $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'score' => 99, 'checked' => [$key, "$cid:{$levels[1]}:1"]]]);
        $this->assertDatabaseHas('assessments', ['id' => $aid, 'score' => 0.5, 'status' => 'approved']);
    }

    public function test_reviewer_and_final_reviewer_level_five_moves_forward_without_requesting_a_self_revision(): void
    {
        extract($this->scenario());
        $checked = [];
        foreach ([1, 3, 5] as $level) {
            foreach (range(0, $level === 5 ? 1 : 2) as $n) {
                $checked[] = "$cid:{$levels[$level]}:$n";
            }
        }
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => $checked]], true);
        $this->assertDatabaseHas('director_parallel_batches', ['id' => $batch->id, 'status' => 'parallel_pending']);
        $this->assertDatabaseHas('director_parallel_reviews', ['batch_id' => $batch->id, 'reviewer_id' => $reviewers[0]->id, 'score' => 5]);
        $this->assertDatabaseHas('assessments', ['id' => $aid, 'status' => 'self_submitted']);
        foreach ($reviewers->skip(1) as $reviewer) {
            $service->saveReview($reviewer, $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        }
        $before = DB::table('director_parallel_reviews')->where('batch_id', $batch->id)->orderBy('id')->get()->toJson();
        $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => $checked, 'comment' => 'Final decision']]);
        $this->assertDatabaseHas('assessments', ['id' => $aid, 'status' => 'approved', 'score' => 5]);
        $this->assertSame($before, DB::table('director_parallel_reviews')->where('batch_id', $batch->id)->orderBy('id')->get()->toJson());
        $finalView = $service->inbox($dean, $round)['items'][0]['items'][0];
        $this->assertEquals(5, $finalView['ownReview']['score']);
        $this->assertSame($checked, $finalView['ownReview']['checked']);
        $this->assertSame('Final decision', $finalView['ownReview']['comment']);
        $this->assertDatabaseMissing('director_parallel_audits', ['batch_id' => $batch->id, 'action' => 'evidence_requested']);
    }

    public function test_evidence_request_remains_visible_after_resubmit_and_access_uses_frozen_actors(): void
    {
        extract($this->scenario());
        $this->legacyPaused($batch, $aid, true);
        $this->assertSame([$cid], $service->evidenceRequestsFor($director, $round));
        $this->assertSame([], $service->evidenceRequestsFor($reviewers[0], $round));
        $this->assertTrue($service->canViewEvidence($reviewers[0], $aid));
        $this->assertFalse($service->canViewEvidence(User::factory()->create(['is_active' => true]), $aid));
        $service->captureRoute($director, $round);
        $this->assertSame([$cid], $service->evidenceRequestsFor($director, $round));
    }

    public function test_review_draft_audit_preserves_replaced_values_and_failure_does_not_append(): void
    {
        extract($this->scenario());
        $key = "$cid:{$levels[1]}:0";
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => [$key], 'comment' => 'first']], false);
        $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => [], 'comment' => 'second']], false);
        $audit = DB::table('director_parallel_audits')->where('action', 'review_saved')->orderByDesc('id')->first();
        $this->assertSame('first', json_decode($audit->before, true)['items'][0]['comment']);
        $this->assertSame([$key], json_decode($audit->before, true)['items'][0]['checked']);
        $this->assertSame('second', json_decode($audit->after, true)['items'][0]['comment']);
        $count = DB::table('director_parallel_audits')->count();
        try {
            $service->saveReview($reviewers[0], $batch->id, [['assessment_id' => $aid, 'checked' => ['invalid']]], false);
            $this->fail('Invalid checked accepted');
        } catch (ValidationException $e) {
        }
        $this->assertDatabaseCount('director_parallel_audits', $count);
        $this->assertDatabaseHas('director_parallel_reviews', ['batch_id' => $batch->id, 'comment' => 'second']);
    }

    public function test_inbox_exposes_authorized_evidence_and_final_audit_records_actual_values(): void
    {
        extract($this->scenario());
        DB::table('assessment_level_evidences')->insert(['public_id' => (string) Str::uuid(), 'assessment_id' => $aid, 'competency_id' => $cid, 'kind' => 'link', 'url' => 'https://example.test/evidence', 'uploaded_by' => $director->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->assertCount(1, $service->inbox($reviewers[0], $round)['items'][0]['items'][0]['evidences']);
        foreach ($reviewers as $r) {
            $service->saveReview($r, $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        }
        $service->finalize($dean, $batch->id, [['assessment_id' => $aid, 'checked' => []]]);
        $this->assertDatabaseHas('scores', ['assessment_id' => $aid, 'assessor_id' => $dean->id, 'assessor_role' => 'supervisor_2']);
        $audit = DB::table('director_parallel_audits')->where('action', 'approved')->first();
        $this->assertSame(3.0, (float) json_decode($audit->before, true)['items'][0]['score']);
        $this->assertSame(0.0, (float) json_decode($audit->after, true)['items'][0]['score']);
    }

    private function addRetiredTopic($director, $round, $cid, $admin, bool $capture, $service): int
    {
        config(['competency_lifecycle.enabled' => true]);
        $c = (array) DB::table('competencies')->where('id', $cid)->first();
        unset($c['id']);
        $c['code'] = 'RETIRED-EXTRA';
        $extra = DB::table('competencies')->insertGetId($c);
        DB::table('position_competencies')->insert(['position_title_id' => $director->position_title_id, 'position_id' => $director->position_id, 'assessment_round_id' => $round, 'competency_id' => $extra, 'created_at' => now(), 'updated_at' => now()]);
        if ($capture) {
            $service->captureRoute($director, $round);
        }
        DB::table('competency_status_events')->insert(['competency_id' => $extra, 'actor_id' => $admin->id, 'effective_round_id' => $round, 'effective_starts_on' => now()->subDay()->toDateString(), 'round_keys' => '{}', 'from_status' => 'active', 'to_status' => 'retired', 'reason' => 'Retirement test', 'recorded_at' => now()]);

        return $extra;
    }

    public function test_retired_unsent_topic_is_excluded_before_capture(): void
    {
        extract($this->scenario(function ($service, $director, $round, $cid, $admin) {
            $this->addRetiredTopic($director, $round, $cid, $admin, false, $service);
        }));
        $this->assertSame('parallel_pending', $batch->status);
        $this->assertCount(1, json_decode($batch->snapshot, true)['topics']);
    }

    public function test_retired_unsent_topic_after_capture_does_not_block_full_form(): void
    {
        extract($this->scenario(function ($service, $director, $round, $cid, $admin) {
            $this->addRetiredTopic($director, $round, $cid, $admin, true, $service);
        }));
        $this->assertSame('parallel_pending', $batch->status);
        $this->assertCount(2, json_decode($batch->snapshot, true)['topics']);
        $this->assertCount(1, $service->inbox($reviewers[0], $round)['items'][0]['items']);
        foreach ($reviewers as $r) {
            $service->saveReview($r, $batch->id, [['assessment_id' => $aid, 'checked' => []]], true);
        }
        $this->assertTrue($service->inbox($dean, $round)['items'][0]['canFinalize']);
    }

    public function test_route_disabled_while_first_capture_waits_does_not_create_batch(): void
    {
        $disabled = false;
        extract($this->scenario(function ($service, $director, $round) use (&$disabled) {
            DB::listen(function ($query) use ($director, $round, &$disabled) {
                if (! $disabled && str_starts_with(strtolower($query->sql), 'select') && str_contains($query->sql, '"users"') && ! str_contains($query->sql, '"roles"')) {
                    $disabled = true;
                    DB::table('director_parallel_routes')->where('user_id', $director->id)->where('assessment_round_id', $round)->update(['enabled' => false]);
                }
            });
            $service->captureRoute($director, $round);
            $this->assertDatabaseCount('director_parallel_batches', 0);
        }));
    }
}
