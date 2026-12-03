<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Isolated opt-in workflow. Mutable configuration never authorizes an existing attempt. */
class DirectorParallelAssessmentService
{
    private function enabled(): bool
    {
        return (bool) config('director_parallel_assessment.enabled', false);
    }

    private function latest(int $userId, int $roundId): ?object
    {
        return DB::table('director_parallel_batches')->where('user_id', $userId)->where('assessment_round_id', $roundId)->orderByDesc('attempt')->first();
    }

    private function latestForCompetency(int $userId, int $roundId, int $competencyId): ?object
    {
        return DB::table('director_parallel_batches')->where('user_id', $userId)->where('assessment_round_id', $roundId)
            ->where('competency_id', $competencyId)->orderByDesc('topic_attempt')->orderByDesc('id')->first();
    }

    public function configuredFor(User $director, int $roundId): bool
    {
        if (! $this->enabled() || ! $director->hasRole('director')) {
            return false;
        }

        return $this->hasRuntimeBatch($director, $roundId) || DB::table('director_parallel_routes')->where('user_id', $director->id)->where('assessment_round_id', $roundId)->where('enabled', true)->exists();
    }

    public function hasRuntimeBatch(User $director, int $roundId): bool
    {
        return $this->enabled() && $this->latest($director->id, $roundId) !== null;
    }

    public function configuredReviewerSteps(User $user, int $roundId): array
    {
        return $this->reviewerSteps($user, $roundId, true);
    }

    public function preSubmissionReviewerSteps(User $user, int $roundId): array
    {
        return $this->reviewerSteps($user, $roundId, true);
    }

    public function reviewerSteps(User $user, int $roundId, bool $allowUncaptured = false): array
    {
        if (! $this->configuredFor($user, $roundId)) {
            return [];
        }
        $batch = $this->latest($user->id, $roundId);
        if ($batch) {
            $s = json_decode($batch->snapshot, true);
        } elseif ($allowUncaptured) {
            $route = DB::table('director_parallel_routes')->where('user_id', $user->id)->where('assessment_round_id', $roundId)->first();
            $s = ['reviewerIds' => DB::table('director_parallel_route_members')->where('route_id', $route->id)->orderBy('id')->pluck('reviewer_id')->map(fn ($id) => (int) $id)->all(), 'deanId' => (int) $route->dean_id];
        } else {
            return [];
        }

        if (! $this->validReviewers($s)) {
            return [];
        }
        return collect($s['reviewerIds'])->map(fn ($id) => $this->reviewerPayload($id, 1))
            ->push($this->reviewerPayload($s['deanId'], 2))->all();
    }

    private function reviewerPayload(int $id, int $step): array
    {
        $user = User::find($id);
        return ['stepOrder' => $step, 'step' => $step, 'reviewerId' => $id, 'reviewer_id' => $id, 'id' => $id,
            'name' => $user?->name, 'reviewerName' => $user?->name, 'isActive' => (bool) $user?->is_active, 'parallel' => $step === 1];
    }

    private function validReviewers(array $snapshot): bool
    {
        $ids = $snapshot['reviewerIds'] ?? null;
        return is_array($ids) && array_is_list($ids) && count($ids) >= 2
            && collect($ids)->every(fn ($id) => is_int($id) && $id > 0)
            && count(array_unique($ids)) === count($ids)
            && is_int($snapshot['deanId'] ?? null) && $snapshot['deanId'] > 0
            && ! in_array($snapshot['deanId'], $ids, true);
    }

    private function groupComplete(object $batch, array $snapshot): bool
    {
        return $this->validReviewers($snapshot) && count($this->completed($batch, $snapshot)) === count($snapshot['reviewerIds']);
    }

    public function configure(User $admin, int $directorId, int $roundId, array $reviewerIds, int $deanId, bool $enabled): void
    {
        abort_unless($admin->isAdmin(), 403);
        abort_unless($this->enabled(), 404);
        Validator::make(['reviewer_ids' => $reviewerIds, 'round' => $roundId], ['reviewer_ids' => 'required|array|min:2', 'reviewer_ids.*' => 'required|integer|distinct|exists:users,id', 'round' => 'required|integer|exists:assessment_rounds,id'], ['reviewer_ids.min' => 'กรุณาเลือกผู้ประเมินอย่างน้อย 2 คน', 'reviewer_ids.*.distinct' => 'ไม่สามารถเลือกผู้ประเมินซ้ำกันได้'])->validate();
        $reviewerIds = array_values(array_map('intval', $reviewerIds));
        $director = User::findOrFail($directorId);
        $dean = User::findOrFail($deanId);
        if (! $director->hasRole('director') || ! $director->is_active || ! $dean->is_active || $directorId === $deanId || in_array($directorId, $reviewerIds) || in_array($deanId, $reviewerIds) || User::whereIn('id', $reviewerIds)->where('is_active', true)->count() !== count($reviewerIds)) {
            $this->invalid('กรุณาเลือกผู้ประเมินอย่างน้อย 2 คนที่เปิดใช้งาน ไม่ซ้ำกัน และไม่ใช่ผู้อำนวยการหรือผู้อนุมัติสุดท้ายผู้อนุมัติ');
        }
        DB::transaction(function () use ($directorId, $roundId, $reviewerIds, $deanId, $enabled) {
            DB::table('users')->where('id', $directorId)->lockForUpdate()->first();
            if ($this->latest($directorId, $roundId)) {
                $this->invalid('เริ่มชุดประเมินแล้ว ไม่สามารถเปลี่ยนรายชื่อหรือการตั้งค่าของรอบนี้ได้');
            }
            if (DB::table('user_round_profiles')->where('user_id', $directorId)->where('assessment_round_id', $roundId)->exists() || DB::table('assessments')->where('user_id', $directorId)->where('assessment_round_id', $roundId)->where(function ($q) {
                $q->whereNotNull('last_draft_saved_at')->orWhereNotNull('self_submitted_at');
            })->exists()) {
                $this->invalid('ไม่สามารถเปลี่ยนรูปแบบหลังเริ่มประเมินแล้ว');
            }
            DB::table('director_parallel_routes')->updateOrInsert(['user_id' => $directorId, 'assessment_round_id' => $roundId], ['dean_id' => $deanId, 'enabled' => $enabled, 'created_at' => now(), 'updated_at' => now()]);
            $route = DB::table('director_parallel_routes')->where('user_id', $directorId)->where('assessment_round_id', $roundId)->first();
            DB::table('director_parallel_route_members')->where('route_id', $route->id)->delete();
            foreach ($reviewerIds as $id) {
                DB::table('director_parallel_route_members')->insert(['route_id' => $route->id, 'reviewer_id' => $id]);
            }
        });
    }

    public function captureRoute(User $director, int $roundId): void
    {
        if (! $this->configuredFor($director, $roundId)) {
            return;
        }
        DB::transaction(function () use ($director, $roundId) {
            DB::table('users')->where('id', $director->id)->lockForUpdate()->first();
            $old = $this->latest($director->id, $roundId);
            if ($old) {
                return;
            }
            $route = DB::table('director_parallel_routes')->where('user_id', $director->id)->where('assessment_round_id', $roundId)->first();
            // Configuration changes serialize on the same user row. Recheck after
            // acquiring it so a disabled route cannot create its first snapshot.
            if (! $old && (! $route || ! $route->enabled)) {
                return;
            }
            if (! $old) {
                $titleId = app(PositionTitleResolver::class)->forUser($director);
                $fcCount = $titleId ? app(FcSelectionRuleResolver::class)->requiredCount($titleId, $director->position_id, $roundId, $director->department) : 0;
                if ($fcCount > 0 && ! DB::table('fc_topic_selections')->where('user_id', $director->id)
                    ->where('assessment_round_id', $roundId)->where('position_title_id', $titleId)->where('status', 'approved')->exists()) {
                    return;
                }
            }
            $snapshot = $old ? json_decode($old->snapshot, true) : ['reviewerIds' => DB::table('director_parallel_route_members')->where('route_id', $route->id)->orderBy('id')->pluck('reviewer_id')->map(fn ($id) => (int) $id)->all(), 'deanId' => (int) $route->dean_id, 'topics' => $this->topics($director, $roundId)];
            if (! $this->validReviewers($snapshot) || ! $snapshot['topics']) {
                $this->invalid('กรุณากำหนดผู้ประเมินและสมรรถนะให้ครบ');
            }
            foreach ($snapshot['topics'] as &$topic) {
                unset($topic['assessmentId'],$topic['selfScore'],$topic['selfChecked']);
            } unset($topic);
            $id = DB::table('director_parallel_batches')->insertGetId(['user_id' => $director->id, 'assessment_round_id' => $roundId, 'attempt' => ($old?->attempt ?? 0) + 1, 'status' => 'collecting', 'snapshot' => json_encode($snapshot), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit($id, $director->id, 'captured', null, $snapshot);
        });
    }

    private function topics(User $director, int $roundId): array
    {
        $director = app(AssessmentRoundSnapshotService::class)->userForRound($director, $roundId);
        $title = app(PositionTitleResolver::class)->forUser($director);
        $query = DB::table('position_competencies')->where('assessment_round_id', $roundId);
        $title ? $query->where('position_title_id', $title) : $query->where('position_id', $director->position_id);
        $ids = array_values(array_diff($query->pluck('competency_id')->unique()->all(), app(CompetencyLifecycleService::class)->hiddenSelfAssessmentIds($director->id, $roundId)));
        $required = $title ? app(FcSelectionRuleResolver::class)->requiredCount($title, $director->position_id, $roundId, $director->department) : 0;
        if ($required > 0) {
            $selection = DB::table('fc_topic_selections')->where('user_id', $director->id)->where('assessment_round_id', $roundId)->where('position_title_id', $title)->where('status', 'approved')->first();
            if (! $selection) {
                $this->invalid('กรุณารออนุมัติหัวข้อ FC ก่อน');
            }
            $selected = DB::table('fc_topic_selection_items')->where('fc_topic_selection_id', $selection->id)->pluck('competency_id')->all();
            if (count($selected) !== $required) {
                $this->invalid('หัวข้อ FC ไม่ครบตามกำหนด');
            }
            $fc = DB::table('competencies')->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')->whereIn('competency_types.code', ['FC', 'FC1', 'FC2'])->pluck('competencies.id')->all();
            $ids = array_values(array_filter($ids, fn ($id) => ! in_array($id, $fc) || in_array($id, $selected)));
        }
        $director->setAttribute('assessment_round_id', $roundId);
        $expected = app(ExpectedLevelResolver::class)->forUserCompetencies($director, $ids);
        $methods = app(AssessmentMethodResolver::class)->methodsForCompetencies($roundId, $ids);

        return DB::table('competencies')->whereIn('id', $ids)->orderBy('id')->get()->map(function ($c) use ($methods, $expected) {
            $levels = DB::table('competency_levels')->where('competency_id', $c->id)->orderBy('level')->get()->map(function ($l) use ($c) {
                $indicators = DB::table('comp_level_indicators')->where('competency_level_id', $l->id)->orderBy('id')->get()->map(fn ($i, $n) => ['key' => "{$c->id}:{$l->id}:$n", 'description' => $i->description])->all();

                return ['id' => (int) $l->id, 'level' => (int) $l->level, 'indicatorCount' => count($indicators), 'indicators' => $indicators];
            })->all();

            return ['competencyId' => (int) $c->id, 'name' => $c->name, 'method' => $methods[$c->id], 'expectedLevel' => $expected[$c->id] ?? null, 'levels' => $levels];
        })->all();
    }

    public function submitSelf(User $director, int $roundId, ?int $competencyId = null): void
    {
        if (! $this->configuredFor($director, $roundId)) {
            return;
        }
        $window = app(AssessmentRoundWindow::class)->assertSelfAssessmentOpen();
        if ((int) $window->id !== $roundId) {
            $this->invalid('รอบประเมินไม่เปิดใช้งาน');
        }
        DB::transaction(function () use ($director, $roundId, $competencyId): void {
            DB::table('users')->where('id', $director->id)->lockForUpdate()->first();
            $this->captureRoute($director, $roundId);
            $routeBatch = $this->latest($director->id, $roundId);
            if (! $routeBatch) {
                return;
            }
            $frozen = json_decode($routeBatch->snapshot, true);
            if (! $this->validReviewers($frozen)) {
                $this->invalid('ข้อมูลผู้ประเมินไม่ถูกต้อง กรุณาติดต่อผู้ดูแลระบบ');
            }
            $hidden = app(CompetencyLifecycleService::class)->hiddenSelfAssessmentIds($director->id, $roundId);
            foreach ($frozen['topics'] as $topic) {
                $cid = (int) $topic['competencyId'];
                if (($competencyId !== null && $cid !== $competencyId) || in_array($cid, $hidden, true)) {
                    continue;
                }
                $assessment = DB::table('assessments')->where('user_id', $director->id)
                    ->where('assessment_round_id', $roundId)->where('competency_id', $cid)
                    ->where('status', 'self_submitted')->first();
                if (! $assessment) {
                    continue;
                }
                $previous = $this->latestForCompetency($director->id, $roundId, $cid);
                if ($previous && ! in_array($previous->status, ['paused', 'collecting'], true)) {
                    continue;
                }
                $snapshot = $previous ? json_decode($previous->snapshot, true) : $frozen;
                $snapshot['reviewTopicIds'] = [$cid];
                $snapshot['reason'] = null;
                $snapshot['evidenceRequested'] = false;
                $snapshot['evidenceCompetencyIds'] = [];
                foreach ($snapshot['topics'] as &$entry) {
                    if ((int) $entry['competencyId'] === $cid) {
                        $entry['assessmentId'] = (int) $assessment->id;
                        $entry['selfScore'] = (float) $assessment->score;
                        $entry['selfChecked'] = DB::table('assessment_indicator_results')->where('assessment_id', $assessment->id)
                            ->where('is_checked', true)->pluck('indicator_key')->all();
                    }
                }
                unset($entry);
                $registration = ! $previous ? DB::table('director_parallel_batches')->where('user_id', $director->id)
                    ->where('assessment_round_id', $roundId)->whereNull('competency_id')->where('status', 'collecting')
                    ->orderByDesc('attempt')->first() : null;
                $values = ['competency_id' => $cid, 'topic_attempt' => $previous ? (int) $previous->topic_attempt + ($previous->status === 'paused' ? 1 : 0) : 1,
                    'snapshot' => json_encode($snapshot), 'status' => 'parallel_pending', 'updated_at' => now()];
                if ($registration || ($previous && $previous->status === 'collecting')) {
                    $id = $registration?->id ?? $previous->id;
                    DB::table('director_parallel_batches')->where('id', $id)->update($values);
                } else {
                    $attempt = (int) DB::table('director_parallel_batches')->where('user_id', $director->id)->where('assessment_round_id', $roundId)->max('attempt') + 1;
                    $id = DB::table('director_parallel_batches')->insertGetId([
                        ...$values, 'user_id' => $director->id, 'assessment_round_id' => $roundId,
                        'attempt' => $attempt, 'created_at' => now(),
                    ]);
                }
                $this->audit($id, $director->id, 'self_submitted', null, $snapshot);
                DB::afterCommit(fn () => app(NotificationService::class)->notifyDirectorParallelReview($director, $snapshot['reviewerIds']));
            }
        });
    }

    private function locked(User $actor, int $id): array
    {
        abort_unless($this->enabled(), 404);
        $initial = DB::table('director_parallel_batches')->where('id', $id)->first();
        abort_unless($initial && $actor->is_active, 403);
        $s = json_decode($initial->snapshot, true);
        if (! is_array($s) || ! $this->validReviewers($s)) {
            $this->invalid('ข้อมูลผู้ประเมินในชุดประเมินไม่ถูกต้อง กรุณาติดต่อผู้ดูแลระบบ');
        }
        abort_unless((int) $initial->user_id === $actor->id || (int) $s['deanId'] === $actor->id || in_array($actor->id, $s['reviewerIds'], true), 403);
        DB::table('users')->where('id', $initial->user_id)->lockForUpdate()->first();
        DB::table('competencies')->whereIn('id', array_column($s['topics'], 'competencyId'))->orderBy('id')->lockForUpdate()->get();
        $batch = DB::table('director_parallel_batches')->where('id', $id)->lockForUpdate()->first();
        if (! $batch->competency_id || $this->latestForCompetency($batch->user_id, $batch->assessment_round_id, $batch->competency_id)?->id !== $batch->id) {
            $this->invalid('แบบประเมินนี้เป็นรอบการส่งเดิม');
        }
        $round = app(AssessmentRoundWindow::class)->assertSupervisorAssessmentOpen();
        if ((int) $round->id !== (int) $batch->assessment_round_id) {
            $this->invalid('รอบประเมินไม่เปิดใช้งาน');
        }

        return [$batch, $s];
    }

    private function reviewValues(array $topic, array $item): array
    {
        $checked = $item['checked'] ?? $item['checked_indicators'] ?? $topic['selfChecked'];
        if (! array_is_list($checked)) {
            $checked = array_keys(array_filter($checked));
        }
        $checked = array_values(array_unique($checked));
        if ($topic['method'] === AssessmentMethodResolver::FACULTY) {
            $score = app(FacultyAssessmentScorer::class)->score($topic['competencyId'], $topic['levels'], $checked);
        } else {
            $allowed = collect($topic['levels'])->flatMap(fn ($level) => array_column($level['indicators'], 'key'))->all();
            if (array_diff($checked, $allowed)) {
                $this->invalid('พฤติกรรมที่เลือกไม่อยู่ในหัวข้อประเมินนี้');
            }
            $score = min(5.0, round(count($checked) * 0.25, 2));
        }

        return ['score' => $score, 'checked' => json_encode($checked), 'comment' => $item['comment'] ?? null];
    }

    private function payload(array $s, array $items, bool $full): array
    {
        Validator::make(['items' => $items], ['items' => 'array', 'items.*.assessment_id' => 'required|integer|distinct', 'items.*.checked' => 'sometimes|array', 'items.*.comment' => 'nullable|string|max:5000'])->validate();
        $keyed = collect($items)->keyBy('assessment_id');
        $ids = array_column($this->reviewTopics($s), 'assessmentId');
        if ($keyed->keys()->diff($ids)->isNotEmpty() || ($full && $keyed->count() !== count($ids))) {
            $this->invalid('กรุณาประเมินหัวข้อนี้ให้ครบก่อนส่ง');
        }

        return $keyed->all();
    }

    public function saveReview(User $actor, int $batchId, array $items, bool $submit): void
    {
        DB::transaction(function () use ($actor, $batchId, $items, $submit) {
            [$b,$s] = $this->locked($actor, $batchId);
            abort_unless(in_array($actor->id, $s['reviewerIds'], true), 403);
            if ($b->status !== 'parallel_pending') {
                $this->invalid('กลุ่มประเมินยังไม่เปิดหรือหยุดรอแก้ไข');
            }
            if (DB::table('director_parallel_reviews')->where('batch_id', $batchId)->where('reviewer_id', $actor->id)->whereNotNull('submitted_at')->exists()) {
                $this->invalid('ส่งผลประเมินแล้ว ไม่สามารถแก้ไขได้');
            }
            $payload = $this->payload($s, $items, $submit);
            // Director reviewers set their own result and move forward; raising a level
            // must not reopen the director's submitted self-assessment for evidence.
            $before = $this->reviewAuditItems($batchId, $actor->id);
            foreach ($this->reviewTopics($s) as $t) {
                if (isset($payload[$t['assessmentId']])) {
                    DB::table('director_parallel_reviews')->updateOrInsert(['batch_id' => $batchId, 'assessment_id' => $t['assessmentId'], 'reviewer_id' => $actor->id], [...$this->reviewValues($t, $payload[$t['assessmentId']]), 'decision' => $submit ? 'submitted' : 'draft', 'submitted_at' => $submit ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            if ($this->groupComplete($b, $s)) {
                DB::table('director_parallel_batches')->where('id', $batchId)->update(['status' => 'dean_pending', 'updated_at' => now()]);
                DB::afterCommit(fn () => app(NotificationService::class)->notifyDirectorParallelReview(User::findOrFail($b->user_id), [$s['deanId']]));
            }
            $this->audit($batchId, $actor->id, $submit ? 'review_submitted' : 'review_saved', ['items' => $before], ['items' => $this->reviewAuditItems($batchId, $actor->id)]);
        });
    }

    private function completed(object $b, array $s): array
    {
        $topics = $this->reviewTopics($s);
        $assessmentIds = array_column($topics, 'assessmentId');
        if (! $this->validReviewers($s) || ! $topics || count($assessmentIds) !== count($topics)
            || ! collect($assessmentIds)->every(fn ($id) => is_int($id) && $id > 0)
            || count(array_unique($assessmentIds)) !== count($topics)) {
            return [];
        }
        $counts = DB::table('director_parallel_reviews')->where('batch_id', $b->id)
            ->whereIn('reviewer_id', $s['reviewerIds'])->where('decision', 'submitted')
            ->whereNotNull('submitted_at')->whereNotNull('score')->whereIn('assessment_id', $assessmentIds)
            ->selectRaw('reviewer_id, COUNT(DISTINCT assessment_id) as topic_count')->groupBy('reviewer_id')
            ->pluck('topic_count', 'reviewer_id');
        return array_values(array_filter($s['reviewerIds'], fn ($id) => (int) ($counts[$id] ?? 0) === count($topics)));
    }

    public function returnForRevision(User $actor, int $batchId, string $reason, bool $evidence = false): void
    {
        // Keep the legacy endpoint guarded so old clients cannot reopen an assessment.
        DB::transaction(function () use ($actor, $batchId): void {
            $this->locked($actor, $batchId);
            abort(403, 'การประเมินผู้อำนวยการเป็นการส่งต่อเท่านั้น ไม่สามารถส่งกลับแก้ไขได้');
        });
    }

    public function finalize(User $actor, int $batchId, array $items): void
    {
        DB::transaction(function () use ($actor, $batchId, $items) {
            [$b,$s] = $this->locked($actor, $batchId);
            abort_unless((int) $s['deanId'] === $actor->id, 403);
            if ($b->status !== 'dean_pending' || ! $this->groupComplete($b, $s)) {
                $this->invalid('ต้องรอผู้ประเมินทุกคนส่งผลของหัวข้อนี้ก่อน');
            }
            $payload = $this->payload($s, $items, true);
            $before = $this->finalAuditItems($s, $actor->id);
            foreach ($this->reviewTopics($s) as $t) {
                $v = $this->reviewValues($t, $payload[$t['assessmentId']]);
                $gap = app(CompetencyGapCalculator::class)->calculate($t['method'], $v['score'], $t['expectedLevel']);
                DB::table('assessment_reviewer_indicator_results')->where('assessment_id', $t['assessmentId'])->where('reviewer_id', $actor->id)->delete();
                foreach (json_decode($v['checked'], true) as $key) {
                    DB::table('assessment_reviewer_indicator_results')->insert(['assessment_id' => $t['assessmentId'], 'competency_id' => $t['competencyId'], 'reviewer_id' => $actor->id, 'review_step' => 2, 'indicator_key' => $key, 'is_checked' => true, 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::table('scores')->updateOrInsert(['assessment_id' => $t['assessmentId'], 'competency_id' => $t['competencyId'], 'assessor_id' => $actor->id], ['assessor_role' => 'supervisor_2', 'score' => $v['score'], 'comment' => $v['comment'], 'status' => 'approved', 'submitted_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                DB::table('assessments')->where('id', $t['assessmentId'])->update(['score' => $v['score'], 'status' => 'approved', 'dean_approved_at' => now(), 'updated_at' => now()]);
                DB::table('competency_gaps')->updateOrInsert(['assessment_id' => $t['assessmentId'], 'competency_id' => $t['competencyId']], ['expected_level' => $gap['expectedLevel'], 'actual_level' => $gap['actualLevel'], 'gap' => $gap['gap'], 'requires_idp' => $gap['requiresIdp'], 'status' => 'approved', 'rejected_by' => null, 'reject_comment' => null, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('director_parallel_batches')->where('id', $batchId)->update(['status' => 'approved', 'updated_at' => now()]);
            $this->audit($batchId, $actor->id, 'approved', ['items' => $before], ['items' => $this->finalAuditItems($s, $actor->id)]);
        });
    }

    private function batchSubmissionProgress(object $batch, array $snapshot): array
    {
        $hidden = app(CompetencyLifecycleService::class)->hiddenSelfAssessmentIds((int) $batch->user_id, (int) $batch->assessment_round_id);
        $topicIds = array_values(array_diff(array_column($snapshot['topics'] ?? [], 'competencyId'), $hidden));
        $submitted = DB::table('assessments')->where('user_id', $batch->user_id)
            ->where('assessment_round_id', $batch->assessment_round_id)->whereIn('competency_id', $topicIds)
            ->whereIn('status', ['self_submitted', 'approved', 'dean_approved'])->distinct()->count('competency_id');

        return [
            'status' => $batch->status,
            'totalCount' => count($topicIds), 'submittedCount' => $submitted,
            'remainingCount' => max(0, count($topicIds) - $submitted),
            'reviewerCount' => count($snapshot['reviewerIds'] ?? []),
        ];
    }

    public function submissionProgress(User $director, int $roundId): ?array
    {
        if (! $this->configuredFor($director, $roundId)) {
            return null;
        }
        $batch = $this->latest($director->id, $roundId);
        if (! $batch) {
            return null;
        }

        return $this->batchSubmissionProgress($batch, json_decode($batch->snapshot, true));
    }

    public function inbox(User $actor, ?int $roundId = null): array
    {
        if (! $this->enabled() || ! $actor->is_active) {
            return ['items' => []];
        }
        $result = [];
        $query = DB::table('director_parallel_batches')->orderByDesc('id');
        if ($roundId) {
            $query->where('assessment_round_id', $roundId);
        }
        $batchRows = $query->get()->keyBy('id');
        foreach ($batchRows as $b) {
            $s = json_decode($b->snapshot, true);
            if (! is_array($s) || ! $this->validReviewers($s)) {
                continue;
            }
            $role = (int) $b->user_id === $actor->id ? 'director' : ((int) $s['deanId'] === $actor->id ? 'dean' : (in_array($actor->id, $s['reviewerIds'], true) ? 'reviewer' : null));
            if (! $role || ! $b->competency_id || $this->latestForCompetency($b->user_id, $b->assessment_round_id, $b->competency_id)?->id !== $b->id || $b->status === 'collecting') {
                continue;
            }
            $complete = $this->completed($b, $s);
            $total = count($s['reviewerIds']);
            $groupComplete = $this->groupComplete($b, $s);
            $names = User::whereIn('id', $s['reviewerIds'])->pluck('name', 'id');
            $reviewerProgress = collect($s['reviewerIds'])->map(fn ($id) => ['id' => $id, 'name' => $names[$id] ?? 'ไม่พบข้อมูลผู้ประเมิน', 'submitted' => in_array($id, $complete, true), 'reviewStep' => 1])->all();
            $pending = User::whereIn('id', array_diff($s['reviewerIds'], $complete))->pluck('name')->all();
            $topics = [];
            foreach (($b->status === 'collecting' || $role === 'director' || ($role === 'dean' && ! $groupComplete)) ? [] : $this->reviewTopics($s) as $t) {
                $own = DB::table('director_parallel_reviews')->where('batch_id', $b->id)->where('assessment_id', $t['assessmentId'])->where('reviewer_id', $actor->id)->first();
                $item = $t;
                $competency = DB::table('competencies')->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
                    ->where('competencies.id', $t['competencyId'])->first(['competencies.code', 'competency_types.code as group_code']);
                $item['code'] = $competency?->code;
                $item['group'] = $competency?->group_code;
                unset($item['selfChecked']);
                $item['checked'] = $own ? json_decode($own->checked, true) : $t['selfChecked'];
                $item['evidences'] = app(AssessmentLevelEvidenceService::class)->payloadsFor($t['assessmentId'], $t['competencyId']);
                $item['canScore'] = true;
                $item['ownReview'] = $own ? ['score' => (float) $own->score, 'checked' => json_decode($own->checked, true), 'comment' => $own->comment, 'submittedAt' => $own->submitted_at] : null;
                if ($role === 'dean') {
                    $item['reviewerResults'] = DB::table('director_parallel_reviews')->join('users', 'users.id', '=', 'director_parallel_reviews.reviewer_id')->where('batch_id', $b->id)->where('assessment_id', $t['assessmentId'])->whereIn('reviewer_id', $s['reviewerIds'])->where('decision', 'submitted')->whereNotNull('submitted_at')->get(['reviewer_id', 'users.name', 'score', 'checked', 'comment', 'submitted_at'])->map(fn ($r) => ['reviewerId' => (int) $r->reviewer_id, 'name' => $r->name, 'score' => (float) $r->score, 'checked' => json_decode($r->checked, true), 'comment' => $r->comment, 'submittedAt' => $r->submitted_at])->all();
                    $item['temporaryAverage'] = $this->provisionalMean($item['reviewerResults'], $total);
                    $item['averageLabel'] = 'คะแนนเฉลี่ยผู้ประเมิน';
                    if ($b->status === 'approved') {
                        $final = DB::table('scores')->where('assessment_id', $t['assessmentId'])->where('assessor_id', $actor->id)->first();
                        if ($final) {
                            $finalChecked = DB::table('assessment_reviewer_indicator_results')->where('assessment_id', $t['assessmentId'])
                                ->where('reviewer_id', $actor->id)->where('is_checked', true)->pluck('indicator_key')->all();
                            $item['checked'] = $finalChecked;
                            $item['ownReview'] = ['score' => (float) $final->score, 'checked' => $finalChecked, 'comment' => $final->comment, 'submittedAt' => $final->submitted_at];
                        }
                    }
                }
                $topics[] = $item;
            }
            $result[] = ['id' => (int) $b->id, 'competencyId' => (int) $b->competency_id, 'competencyName' => $this->reviewTopics($s)[0]['name'] ?? '', 'userId' => (int) $b->user_id, 'name' => User::find($b->user_id)?->name, 'directorName' => User::find($b->user_id)?->name, 'roundName' => DB::table('assessment_rounds')->where('id', $b->assessment_round_id)->value('name'), 'totalCount' => $total, 'pendingCount' => $total - count($complete), 'reviewerProgress' => $reviewerProgress, 'canViewResults' => $role === 'dean' && $groupComplete, 'completedCount' => count($complete), 'pendingNames' => $pending, 'roundId' => (int) $b->assessment_round_id, 'attempt' => (int) $b->topic_attempt, 'status' => $b->status, 'reason' => $role === 'dean' && ! $groupComplete ? null : ($s['reason'] ?? null), 'actorRole' => $role, 'canReview' => $role === 'reviewer' && $b->status === 'parallel_pending' && ! in_array($actor->id, $complete, true), 'canFinalize' => $role === 'dean' && $b->status === 'dean_pending' && $groupComplete, 'progress' => ['completed' => count($complete), 'total' => $total, 'pendingNames' => $pending], 'items' => $topics];
        }

        $assignedTopics = [];
        foreach ($result as &$item) {
            $director = app(AssessmentRoundSnapshotService::class)->userForRound(User::findOrFail($item['userId']), $item['roundId']);
            $item['directorPosition'] = $director->position;
            $item['directorOrganization'] = $director->department;
            $item['submittedAt'] = DB::table('assessments')->where('user_id', $item['userId'])->where('assessment_round_id', $item['roundId'])
                ->where('competency_id', $item['competencyId'])->value('self_submitted_at');
            $snapshot = json_decode($batchRows[$item['id']]->snapshot, true);
            $item['finalReviewerName'] = User::find($snapshot['deanId'])?->name;
            $personKey = $item['userId'].':'.$item['roundId'];
            if (! isset($assignedTopics[$personKey])) {
                $hidden = app(CompetencyLifecycleService::class)->hiddenSelfAssessmentIds($item['userId'], $item['roundId']);
                $definitions = DB::table('competencies')->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
                    ->whereIn('competencies.id', array_column($snapshot['topics'], 'competencyId'))
                    ->get(['competencies.id', 'competencies.code', 'competency_types.code as group_code'])->keyBy('id');
                // Definitions only: never expose unsent draft scores, checked behaviors or comments.
                $assignedTopics[$personKey] = collect($snapshot['topics'])
                    ->reject(fn ($topic) => in_array((int) $topic['competencyId'], $hidden, true))
                    ->map(fn ($topic) => [
                        'competencyId' => $topic['competencyId'], 'name' => $topic['name'],
                        'code' => $definitions[$topic['competencyId']]->code ?? '',
                        'group' => $definitions[$topic['competencyId']]->group_code ?? '',
                        'expectedLevel' => $topic['expectedLevel'], 'method' => $topic['method'],
                        'levels' => $topic['levels'],
                    ])->values()->all();
            }
            $item['allTopics'] = $assignedTopics[$personKey];
        }
        unset($item);

        return ['items' => $result];
    }

    /** Only the director's latest revision attempt can request employee evidence controls. */
    public function evidenceRequestsFor(User $director, int $roundId): array
    {
        if (! $this->enabled() || ! $director->hasRole('director')) {
            return [];
        }
        return DB::table('director_parallel_batches')->where('user_id', $director->id)->where('assessment_round_id', $roundId)
            ->whereNotNull('competency_id')->where('status', 'paused')->get()
            ->filter(fn ($batch) => $this->latestForCompetency($director->id, $roundId, (int) $batch->competency_id)?->id === $batch->id)
            ->flatMap(function ($batch) {
                $snapshot = json_decode($batch->snapshot, true);
                return ($snapshot['evidenceRequested'] ?? false) ? array_map('intval', $snapshot['evidenceCompetencyIds'] ?? []) : [];
            })->unique()->values()->all();
    }

    public function isInactiveFinalReviewerForAssessment(User $actor, int $assessmentId): bool
    {
        if (! $this->enabled() || $actor->is_active) {
            return false;
        }
        $assessment = DB::table('assessments')->where('id', $assessmentId)->first();
        $batch = $assessment ? ($this->latestForCompetency($assessment->user_id, $assessment->assessment_round_id, $assessment->competency_id) ?? $this->latest($assessment->user_id, $assessment->assessment_round_id)) : null;

        return $batch && (int) json_decode($batch->snapshot, true)['deanId'] === $actor->id;
    }

    /** Evidence access follows frozen actors rather than the mutable legacy reviewer chain. */
    public function canViewEvidence(User $actor, int $assessmentId): bool
    {
        if (! $this->enabled() || ! $actor->is_active) {
            return false;
        }
        $assessment = DB::table('assessments')->where('id', $assessmentId)->first();
        if (! $assessment) {
            return false;
        }
        $batch = $this->latestForCompetency($assessment->user_id, $assessment->assessment_round_id, $assessment->competency_id)
            ?? $this->latest($assessment->user_id, $assessment->assessment_round_id);
        if (! $batch) {
            return false;
        }
        $snapshot = json_decode($batch->snapshot, true);
        $allowed = (int) $batch->user_id === $actor->id || (int) $snapshot['deanId'] === $actor->id || in_array($actor->id, $snapshot['reviewerIds'], true);
        if (! $allowed) {
            return false;
        }
        foreach (($snapshot['topics'] ?? []) as $topic) {
            if ((int) $topic['competencyId'] === (int) $assessment->competency_id && (! isset($topic['assessmentId']) || (int) $topic['assessmentId'] === $assessmentId)) {
                return true;
            }
        }

        return false;
    }

    private function reviewTopics(array $snapshot): array
    {
        $topics = $snapshot['topics'] ?? [];
        if (! is_array($topics) || ! array_is_list($topics)
            || ! collect($topics)->every(fn ($topic) => is_array($topic) && is_int($topic['competencyId'] ?? null) && $topic['competencyId'] > 0)
            || (isset($snapshot['reviewTopicIds']) && ! is_array($snapshot['reviewTopicIds']))) {
            return [];
        }
        return isset($snapshot['reviewTopicIds'])
            ? array_values(array_filter($topics, fn ($topic) => in_array($topic['competencyId'], $snapshot['reviewTopicIds'], true)))
            : $topics;
    }

    private function reviewAuditItems(int $batchId, int $actorId): array
    {
        return DB::table('director_parallel_reviews')->where('batch_id', $batchId)->where('reviewer_id', $actorId)->orderBy('assessment_id')->get()->map(fn ($r) => ['assessmentId' => (int) $r->assessment_id, 'score' => $r->score === null ? null : (float) $r->score, 'checked' => json_decode($r->checked, true), 'comment' => $r->comment, 'decision' => $r->decision, 'submittedAt' => $r->submitted_at])->all();
    }

    private function finalAuditItems(array $snapshot, int $actorId): array
    {
        return collect($this->reviewTopics($snapshot))->map(function ($topic) use ($actorId) {
            $assessment = DB::table('assessments')->where('id', $topic['assessmentId'])->first();
            $score = DB::table('scores')->where('assessment_id', $topic['assessmentId'])->where('assessor_id', $actorId)->first();

            return ['assessmentId' => $topic['assessmentId'], 'score' => $assessment->score === null ? null : (float) $assessment->score, 'status' => $assessment->status, 'checked' => DB::table('assessment_reviewer_indicator_results')->where('assessment_id', $topic['assessmentId'])->where('reviewer_id', $actorId)->where('is_checked', true)->orderBy('indicator_key')->pluck('indicator_key')->all(), 'comment' => $score?->comment, 'deanScore' => $score?->score === null ? null : (float) $score->score];
        })->all();
    }

    public function configPayload(): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'users' => [], 'rounds' => [], 'routes' => []];
        }

        $payload = ['enabled' => true, 'users' => User::where('is_active', true)->with('role')->get()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'position' => $u->position, 'roleKey' => $u->role?->key ?: $u->role_key])->all(), 'rounds' => DB::table('assessment_rounds')->orderByDesc('id')->get(['id', 'name', 'is_active'])->all(), 'routes' => DB::table('director_parallel_routes')->get()->map(fn ($r) => ['id' => $r->id, 'userId' => $r->user_id, 'directorId' => $r->user_id, 'roundId' => $r->assessment_round_id, 'deanId' => $r->dean_id, 'enabled' => (bool) $r->enabled, 'locked' => $this->latest($r->user_id, $r->assessment_round_id) !== null, 'reviewerIds' => DB::table('director_parallel_route_members')->where('route_id', $r->id)->orderBy('id')->pluck('reviewer_id')->all()])->all()];
        $payload['directors'] = array_values(array_filter($payload['users'], fn ($u) => $u['roleKey'] === 'director'));
        $payload['deans'] = $payload['users'];
        $payload['reviewers'] = $payload['users'];

        return $payload;
    }

    public function routePayload(): array
    {
        return $this->configPayload();
    }

    public function approvalModule(User $actor): array
    {
        if (! $this->enabled() || ! $actor->is_active) {
            return ['enabled' => false, 'items' => []];
        }

        $items = collect($this->inbox($actor)['items'])
            ->filter(fn (array $batch): bool => in_array($batch['actorRole'], ['reviewer', 'dean'], true))
            ->values()->all();
        $assigned = DB::table('director_parallel_routes')->where('enabled', true)
            ->where(function ($query) use ($actor): void {
                $query->where('dean_id', $actor->id)->orWhereIn('id',
                    DB::table('director_parallel_route_members')->where('reviewer_id', $actor->id)->select('route_id'));
            })->exists();

        return ['enabled' => $assigned || $items !== [], 'items' => $items];
    }

    public function navigation(User $actor): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        $idpHref = app(DirectorParallelIdpService::class)->navigation($actor);
        return $idpHref ? ['id' => 'director-idp', 'href' => $idpHref, 'label' => 'ตรวจ IDP ผอ.'] : null;
    }

    private function provisionalMean(array $submittedReviews, int $total): ?float
    {
        // All frozen reviewers must submit; the dean still decides the final result.
        return $total >= 2 && count($submittedReviews) === $total ? array_sum(array_column($submittedReviews, 'score')) / $total : null;
    }

    private function audit(int $batchId, int $actorId, string $action, ?array $before, ?array $after): void
    {
        DB::table('director_parallel_audits')->insert(['batch_id' => $batchId, 'actor_id' => $actorId, 'action' => $action, 'before' => $before === null ? null : json_encode($before), 'after' => $after === null ? null : json_encode($after), 'occurred_at' => now()]);
    }

    private function invalid(string $message): never
    {
        throw ValidationException::withMessages(['assessment' => $message]);
    }
}
