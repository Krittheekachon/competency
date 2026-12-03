<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReviewerChainResolver
{
    private ?bool $hasReviewerStepsTable = null;

    private ?bool $hasChainTypeColumn = null;

    /** @return list<array{step: int, reviewer_id: int, scoring_types: list<string>}> */
    public function scoringStepsForUser(
        object $user,
        string $chainType = 'assessment',
        bool $allowUncapturedSnapshot = false,
    ): array
    {
        $userId = (int) ($user->user_id ?? $user->id ?? 0);
        $roundId = (int) ($user->assessment_round_id ?? 0) ?: null;

        if ($userId > 0 && $roundId) {
            if (! Schema::hasTable('assessment_rounds')
                || ! Schema::hasColumn('assessment_rounds', 'snapshot_required')) {
                return [];
            }

            $round = DB::table('assessment_rounds')
                ->where('id', $roundId)
                ->first(['snapshot_required']);

            if (! $round) {
                return [];
            }

            $hasProfileSnapshot = Schema::hasTable('user_round_profiles')
                && DB::table('user_round_profiles')
                    ->where('assessment_round_id', $roundId)
                    ->where('user_id', $userId)
                    ->exists();

            $hasReviewerSnapshots = Schema::hasTable('user_round_reviewer_steps')
                && DB::table('user_round_reviewer_steps')
                    ->where('assessment_round_id', $roundId)
                    ->where('user_id', $userId)
                    ->exists();

            if ($hasProfileSnapshot) {
                if (! Schema::hasTable('user_round_reviewer_steps')) {
                    return [];
                }

                $steps = DB::table('user_round_reviewer_steps')
                    ->where('assessment_round_id', $roundId)
                    ->where('user_id', $userId)
                    ->where('chain_type', $chainType)
                    ->orderBy('step_order')
                    ->get(['step_order', 'reviewer_id', 'scoring_types'])
                    ->map(fn (object $row): array => [
                        'step' => (int) $row->step_order,
                        'reviewer_id' => (int) $row->reviewer_id,
                        'scoring_types' => self::parseScoringTypes($row->scoring_types),
                    ])
                    ->all();

                // Empty or malformed snapshots fail closed. Sparse reviewer steps
                // are valid in this system (for example, direct step-3 routing).
                if ($steps === []) {
                    return [];
                }

                foreach ($steps as $step) {
                    if ($step['step'] <= 0 || $step['reviewer_id'] <= 0) {
                        return [];
                    }
                }

                return $steps;
            }

            // An orphaned reviewer snapshot indicates incomplete round data; never substitute current assignments.
            if ($hasReviewerSnapshots) {
                return [];
            }

            // Only legacy rounds or the pre-capture assessment guard may read current assignments.
            if (filter_var($round->snapshot_required, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false
                && ! $allowUncapturedSnapshot) {
                return [];
            }
        }

        if ($userId > 0 && $this->hasReviewerStepsTable()) {
            $rows = $this->rowsForUser($userId, $chainType);

            if ($rows->isNotEmpty()) {
                return $rows
                    ->map(fn (object $row): array => [
                        'step' => (int) $row->step_order,
                        'reviewer_id' => (int) $row->reviewer_id,
                        'scoring_types' => self::parseScoringTypes($row->scoring_types ?? null),
                    ])
                    ->filter(fn (array $step): bool => $step['step'] > 0 && $step['reviewer_id'] > 0)
                    ->values()
                    ->all();
            }
        }

        return [];
    }

    /** Same steps as stepsForUser(), without the scoring grants, for callers that only route approvals. */
    public function stepsForUser(
        object $user,
        string $chainType = 'assessment',
        bool $allowUncapturedSnapshot = false,
    ): array {
        return array_map(
            fn (array $step): array => ['step' => $step['step'], 'reviewer_id' => $step['reviewer_id']],
            $this->scoringStepsForUser($user, $chainType, $allowUncapturedSnapshot),
        );
    }

    /** @return list<string> competency type groups (CC, FC, MC) this reviewer may score for the user */
    public function scoringTypesForReviewer(object $user, int $reviewerId): array
    {
        foreach ($this->scoringStepsForUser($user) as $step) {
            if ((int) $step['reviewer_id'] === $reviewerId) {
                return $step['scoring_types'];
            }
        }

        return [];
    }

    /** @return array<int, ?string> reviewer_id => stored scoring_types, so a chain rewrite keeps admin's grants */
    public static function storedScoringByReviewer(int $userId, string $chainType): array
    {
        return DB::table('user_reviewer_steps')
            ->where('user_id', $userId)
            ->where('chain_type', $chainType)
            ->pluck('scoring_types', 'reviewer_id')
            ->map(fn ($value): ?string => $value === null ? null : (string) $value)
            ->all();
    }

    public static function parseScoringTypes(?string $value): array
    {
        return array_values(array_intersect(['CC', 'FC', 'MC'], array_map('trim', explode(',', strtoupper((string) $value)))));
    }

    public function payloadForUser(User $user, string $chainType = 'assessment'): array
    {
        $steps = $this->scoringStepsForUser($user, $chainType);

        if ($steps === []) {
            return [];
        }

        $reviewers = User::query()
            ->with('role')
            ->whereIn('id', collect($steps)->pluck('reviewer_id'))
            ->get()
            ->keyBy('id');

        return $this->payloadFromSteps($steps, $reviewers, $chainType);
    }

    public function payloadsForUsers(iterable $users, string $chainType = 'assessment'): array
    {
        $users = collect($users)->keyBy(fn (object $user): int => (int) $user->id);

        if ($users->isEmpty() || ! $this->hasReviewerStepsTable()) {
            return [];
        }

        $query = DB::table('user_reviewer_steps')
            ->whereIn('user_id', $users->keys())
            ->orderBy('user_id')
            ->orderBy('step_order');

        if ($this->hasChainTypeColumn()) {
            $query->where('chain_type', $chainType);
        } elseif ($chainType !== 'assessment') {
            return $users->mapWithKeys(fn (object $user): array => [(int) $user->id => []])->all();
        }

        $rowsByUser = $query->get(['user_id', 'step_order', 'reviewer_id', 'scoring_types'])->groupBy('user_id');
        $reviewers = User::query()
            ->with('role')
            ->whereIn('id', $rowsByUser->flatten(1)->pluck('reviewer_id')->unique())
            ->get()
            ->keyBy('id');

        return $users->mapWithKeys(function (object $user) use ($rowsByUser, $reviewers, $chainType): array {
            $steps = collect($rowsByUser->get((int) $user->id, []))
                ->map(fn (object $row): array => [
                    'step' => (int) $row->step_order,
                    'reviewer_id' => (int) $row->reviewer_id,
                    'scoring_types' => self::parseScoringTypes($row->scoring_types),
                ])
                ->filter(fn (array $step): bool => $step['step'] > 0 && $step['reviewer_id'] > 0)
                ->values()
                ->all();

            return [(int) $user->id => $this->payloadFromSteps($steps, $reviewers, $chainType)];
        })->all();
    }

    private function payloadFromSteps(array $steps, Collection $reviewers, string $chainType): array
    {
        return collect($steps)
            ->map(function (array $step) use ($reviewers, $chainType): ?array {
                $reviewer = $reviewers->get($step['reviewer_id']);

                if (! $reviewer) {
                    return null;
                }

                return [
                    'id' => (int) $reviewer->id,
                    'chainType' => $chainType,
                    'step' => (int) $step['step'],
                    'label' => 'ผู้ประเมินลำดับ '.(int) $step['step'],
                    'name' => trim(($reviewer->title ?: '').$reviewer->name),
                    'position' => $reviewer->position ?: '',
                    'role' => $this->normalizeRoleKey((string) ($reviewer->role?->key ?? '')),
                    'scoringTypes' => $chainType === 'assessment' ? array_values($step['scoring_types'] ?? []) : [],
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    public function firstReviewerId(object $user, string $chainType = 'assessment'): ?int
    {
        if ($chainType === 'assessment' && config('director_parallel_assessment.enabled', false)) {
            $owner = $user instanceof User ? $user : User::find((int) ($user->user_id ?? $user->id ?? 0));
            $roundId = (int) ($user->assessment_round_id ?? 0)
                ?: (int) DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->value('id');
            $parallel = app(DirectorParallelAssessmentService::class);
            if ($owner && $parallel->configuredFor($owner, $roundId)) {
                return $parallel->configuredReviewerSteps($owner, $roundId)[0]['reviewer_id'] ?? null;
            }
        }
        $firstStep = $this->stepsForUser($user, $chainType)[0] ?? null;

        return $firstStep ? (int) $firstStep['reviewer_id'] : null;
    }

    public function stepForReviewer(object $user, int $reviewerId, string $chainType = 'assessment'): ?int
    {
        foreach ($this->stepsForUser($user, $chainType) as $step) {
            if ((int) $step['reviewer_id'] === $reviewerId) {
                return (int) $step['step'];
            }
        }

        return null;
    }

    public function userIdsForReviewer(object $reviewer, string $chainType = 'assessment'): array
    {
        $reviewerId = (int) ($reviewer->reviewer_id ?? $reviewer->id ?? 0);

        if ($reviewerId <= 0 || ! $this->hasReviewerStepsTable()) {
            return [];
        }

        $query = DB::table('user_reviewer_steps')
            ->where('reviewer_id', $reviewerId);

        if ($this->hasChainTypeColumn()) {
            $query->where('chain_type', $chainType);
        }

        $currentUserIds = $query
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id);

        $snapshotUserIds = Schema::hasTable('user_round_reviewer_steps')
            ? DB::table('user_round_reviewer_steps')
                ->where('reviewer_id', $reviewerId)
                ->where('chain_type', $chainType)
                ->distinct()
                ->pluck('user_id')
                ->map(fn ($id): int => (int) $id)
            : collect();

        return $currentUserIds->merge($snapshotUserIds)->unique()->sort()->values()->all();
    }

    public function pendingStatusForStep(int $step): string
    {
        return match ($step) {
            1 => 'self_submitted',
            2 => 'unit_evaluated',
            3 => 'dept_evaluated',
            default => 'review_step_'.$step,
        };
    }

    public function nextStatusAfterStep(object $user, int $currentStep, string $chainType = 'assessment'): string
    {
        foreach ($this->stepsForUser($user, $chainType) as $step) {
            if ((int) $step['step'] > $currentStep) {
                return $this->pendingStatusForStep((int) $step['step']);
            }
        }

        return 'approved';
    }

    public function submittedAtColumnForStep(int $step): string
    {
        return match ($step) {
            1 => 'supervisor_1_submitted_at',
            2 => 'supervisor_2_submitted_at',
            3 => 'dean_approved_at',
            default => 'updated_at',
        };
    }

    private function rowsForUser(int $userId, string $chainType)
    {
        $query = DB::table('user_reviewer_steps')
            ->where('user_id', $userId);

        if ($this->hasChainTypeColumn()) {
            $query->where('chain_type', $chainType);
        }

        return $query
            ->orderBy('step_order')
            ->get(['step_order', 'reviewer_id', 'scoring_types']);
    }

    private function hasReviewerStepsTable(): bool
    {
        return $this->hasReviewerStepsTable ??= Schema::hasTable('user_reviewer_steps');
    }

    private function hasChainTypeColumn(): bool
    {
        return $this->hasChainTypeColumn ??= $this->hasReviewerStepsTable()
            && Schema::hasColumn('user_reviewer_steps', 'chain_type');
    }

    private function normalizeRoleKey(string $roleKey): string
    {
        return match ($roleKey) {
            'manager' => 'dean',
            'manager_dept' => 'dept_head',
            default => $roleKey,
        };
    }
}
