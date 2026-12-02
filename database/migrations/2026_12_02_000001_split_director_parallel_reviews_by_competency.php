<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('director_parallel_batches', function (Blueprint $table): void {
            $table->foreignId('competency_id')->nullable()->constrained('competencies')->restrictOnDelete();
            $table->unsignedInteger('topic_attempt')->default(1);
            $table->unique(['user_id', 'assessment_round_id', 'competency_id', 'topic_attempt'], 'director_parallel_topic_attempt');
        });

        $this->backfill();
    }

    public function backfill(): void
    {
        // Keep each frozen route and all review values; split only the review unit.
        DB::transaction(function (): void {
            $batches = DB::table('director_parallel_batches')->orderBy('id')->get();
            $attempts = $batches->groupBy(fn ($batch) => $batch->user_id.':'.$batch->assessment_round_id)
                ->map(fn ($rows) => (int) $rows->max('attempt'))->all();
            foreach ($batches->whereNull('competency_id') as $batch) {
                $snapshot = json_decode($batch->snapshot, true);
                if (! is_array($snapshot) || ! is_array($snapshot['topics'] ?? null)) {
                    continue;
                }
                $hidden = $batch->status === 'collecting'
                    ? app(\App\Services\CompetencyLifecycleService::class)->hiddenSelfAssessmentIds((int) $batch->user_id, (int) $batch->assessment_round_id)
                    : [];
                $candidates = collect($snapshot['topics'])->filter(fn ($topic) =>
                    isset($topic['competencyId']) && ! in_array($topic['competencyId'], $hidden, true)
                    && (! isset($snapshot['reviewTopicIds']) || in_array($topic['competencyId'], $snapshot['reviewTopicIds'], true)))
                    ->unique('competencyId');
                $first = true;
                foreach ($candidates as $topic) {
                    $assessment = DB::table('assessments')->where('user_id', $batch->user_id)
                        ->where('assessment_round_id', $batch->assessment_round_id)->where('competency_id', $topic['competencyId'])->first();
                    if (! $assessment || ($batch->status === 'collecting' && $assessment->status !== 'self_submitted')) {
                        continue;
                    }
                    $copy = $snapshot;
                    $copy['reviewTopicIds'] = [(int) $topic['competencyId']];
                    foreach ($copy['topics'] as &$entry) {
                        if ((int) $entry['competencyId'] === (int) $topic['competencyId']) {
                            $entry['assessmentId'] = (int) $assessment->id;
                            $entry['selfScore'] = $entry['selfScore'] ?? (float) $assessment->score;
                            $entry['selfChecked'] = $entry['selfChecked'] ?? DB::table('assessment_indicator_results')
                                ->where('assessment_id', $assessment->id)->where('is_checked', true)->pluck('indicator_key')->all();
                        }
                    }
                    unset($entry);
                    $copy['evidenceCompetencyIds'] = array_values(array_intersect($copy['evidenceCompetencyIds'] ?? [], $copy['reviewTopicIds']));
                    $status = $batch->status === 'collecting' ? 'parallel_pending' : $batch->status;
                    if ($status === 'parallel_pending') {
                        $reviewers = $snapshot['reviewerIds'] ?? [];
                        $submitted = DB::table('director_parallel_reviews')->where('batch_id', $batch->id)
                            ->where('assessment_id', $assessment->id)->whereIn('reviewer_id', $reviewers)
                            ->where('decision', 'submitted')->whereNotNull('submitted_at')->whereNotNull('score')
                            ->distinct()->count('reviewer_id');
                        if (count($reviewers) >= 2 && $submitted === count($reviewers)) {
                            $status = 'dean_pending';
                        }
                    }
                    $values = ['competency_id' => (int) $topic['competencyId'], 'topic_attempt' => (int) $batch->attempt,
                        'snapshot' => json_encode($copy), 'status' => $status];
                    if ($first) {
                        $id = $batch->id;
                        DB::table('director_parallel_batches')->where('id', $id)->update($values);
                        $first = false;
                    } else {
                        $key = $batch->user_id.':'.$batch->assessment_round_id;
                        $id = DB::table('director_parallel_batches')->insertGetId([
                            ...$values, 'user_id' => $batch->user_id, 'assessment_round_id' => $batch->assessment_round_id,
                            'attempt' => ++$attempts[$key], 'created_at' => $batch->created_at, 'updated_at' => $batch->updated_at,
                        ]);
                        DB::table('director_parallel_reviews')->where('batch_id', $batch->id)
                            ->where('assessment_id', $assessment->id)->update(['batch_id' => $id]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        if (DB::table('director_parallel_batches')->whereNotNull('competency_id')->exists()) {
            throw new RuntimeException('Cannot roll back competency-scoped director reviews while review history exists.');
        }
        Schema::table('director_parallel_batches', function (Blueprint $table): void {
            $table->dropUnique('director_parallel_topic_attempt');
            $table->dropConstrainedForeignId('competency_id');
            $table->dropColumn('topic_attempt');
        });
    }
};
