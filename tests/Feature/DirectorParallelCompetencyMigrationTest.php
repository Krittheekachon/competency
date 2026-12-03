<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DirectorParallelAssessmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

class DirectorParallelCompetencyMigrationTest extends TestCase
{
    use BuildsFacultyAssessment, RefreshDatabase;

    private function legacyBatch(bool $collecting): array
    {
        $round = $this->activeFacultyRound();
        $director = User::factory()->create(['role_id' => $this->roleId('director'), 'is_active' => true]);
        [$first] = $this->makeAssessable($director, $round);
        $copy = (array) DB::table('competencies')->where('id', $first)->first();
        unset($copy['id']);
        $copy['code'] = 'CC-MIGRATION-SECOND';
        $second = DB::table('competencies')->insertGetId($copy);
        $reviewers = User::factory()->count(2)->create(['is_active' => true]);
        $dean = User::factory()->create(['is_active' => true]);
        $firstAssessment = $this->submittedAssessment($director, $round, $first, 3);
        $secondAssessment = $collecting
            ? DB::table('assessments')->insertGetId(['user_id' => $director->id, 'assessment_round_id' => $round, 'competency_id' => $second, 'status' => 'draft', 'score' => 0])
            : $this->submittedAssessment($director, $round, $second, 2);
        $topics = [];
        foreach ([[$first, $firstAssessment, 3], [$second, $secondAssessment, 2]] as [$cid, $aid, $score]) {
            $topics[] = ['competencyId' => $cid, 'name' => 'Competency '.$cid, 'method' => 'standard', 'expectedLevel' => 3, 'levels' => [],
                ...($collecting ? [] : ['assessmentId' => $aid, 'selfScore' => $score, 'selfChecked' => []])];
        }
        $snapshot = ['reviewerIds' => $reviewers->pluck('id')->all(), 'deanId' => $dean->id, 'topics' => $topics,
            ...($collecting ? [] : ['reviewTopicIds' => [$first, $second]])];
        $batch = DB::table('director_parallel_batches')->insertGetId([
            'user_id' => $director->id, 'assessment_round_id' => $round, 'attempt' => 1,
            'status' => $collecting ? 'collecting' : 'parallel_pending', 'snapshot' => json_encode($snapshot),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return compact('round', 'director', 'first', 'second', 'firstAssessment', 'secondAssessment', 'reviewers', 'dean', 'batch');
    }

    public function test_pending_legacy_group_is_split_without_losing_submitted_reviews_or_scores(): void
    {
        extract($this->legacyBatch(false));
        foreach ([[$firstAssessment, $reviewers[0]->id], [$firstAssessment, $reviewers[1]->id], [$secondAssessment, $reviewers[0]->id]] as [$aid, $rid]) {
            DB::table('director_parallel_reviews')->insert([
                'batch_id' => $batch, 'assessment_id' => $aid, 'reviewer_id' => $rid,
                'decision' => 'submitted', 'score' => 1.25, 'checked' => '[]', 'comment' => 'Preserve this review',
                'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $columns = ['id', 'assessment_id', 'reviewer_id', 'decision', 'score', 'checked', 'comment', 'submitted_at'];
        $before = DB::table('director_parallel_reviews')->orderBy('id')->get($columns)->toJson();
        $migration = require database_path('migrations/2026_12_02_000001_split_director_parallel_reviews_by_competency.php');
        $migration->backfill();
        $migration->backfill();
        $this->assertDatabaseCount('director_parallel_batches', 2);
        $firstBatch = DB::table('director_parallel_batches')->where('competency_id', $first)->first();
        $secondBatch = DB::table('director_parallel_batches')->where('competency_id', $second)->first();
        $this->assertSame('dean_pending', $firstBatch->status);
        $this->assertSame('parallel_pending', $secondBatch->status);
        $this->assertSame($before, DB::table('director_parallel_reviews')->orderBy('id')->get($columns)->toJson());
        $this->assertDatabaseHas('director_parallel_reviews', ['batch_id' => $secondBatch->id, 'assessment_id' => $secondAssessment]);
        $service = app(DirectorParallelAssessmentService::class);
        $inbox = collect($service->inbox($dean, $round)['items'])->keyBy('competencyId');
        $this->assertTrue($inbox[$first]['canFinalize']);
        $this->assertFalse($inbox[$second]['canFinalize']);
        $this->assertSame([], $inbox[$second]['items']);
    }

    public function test_partially_submitted_collecting_group_becomes_reviewable_without_submitting_drafts(): void
    {
        extract($this->legacyBatch(true));
        $migration = require database_path('migrations/2026_12_02_000001_split_director_parallel_reviews_by_competency.php');
        $migration->backfill();
        $this->assertDatabaseCount('director_parallel_batches', 1);
        $this->assertDatabaseHas('director_parallel_batches', ['id' => $batch, 'competency_id' => $first, 'status' => 'parallel_pending']);
        $this->assertDatabaseHas('assessments', ['id' => $secondAssessment, 'status' => 'draft']);
        foreach ($reviewers as $reviewer) {
            $items = app(DirectorParallelAssessmentService::class)->inbox($reviewer, $round)['items'];
            $this->assertCount(1, $items);
            $this->assertSame($first, $items[0]['competencyId']);
            $this->assertTrue($items[0]['canReview']);
            $this->assertCount(1, $items[0]['items']);
            $this->assertSame($firstAssessment, $items[0]['items'][0]['assessmentId']);
        }
    }
}
