<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Resolves how many FC topics a user must pre-select in a round (always 0 in a faculty-format round).
 *
 * A unit rule (position_fc_unit_rules) for the user's support unit (position unit, else the
 * users.department path) overrides the
 * position rule (position_fc_selection_rules). FC choices always come from the position.
 */
class FcSelectionRuleResolver
{
    public const HR_ASSIGNED = 'hr_assigned';
    public const EMPLOYEE_CHOICE = 'employee_choice';

    /** A round stops accepting a different topic-assignment mode once people start working in it. */
    public function topicAssignmentLocked(int $roundId): bool
    {
        return DB::table('user_round_profiles')->where('assessment_round_id', $roundId)->exists()
            || DB::table('fc_topic_selections')->where('assessment_round_id', $roundId)->exists()
            || DB::table('competency_gaps')->join('assessments', 'assessments.id', '=', 'competency_gaps.assessment_id')
                ->where('assessments.assessment_round_id', $roundId)->exists()
            || DB::table('assessments')->where('assessment_round_id', $roundId)
                ->whereNotNull('self_submitted_at')->exists();
    }
    public function __construct(
        private PositionTitleResolver $positionTitles,
        private SupportUnitResolver $supportUnits,
        private AssessmentMethodResolver $methods,
    ) {}

    /**
     * Faculty-format rounds never ask employees to pick FC topics: they are assessed on every FC bound to
     * their position. Pre-selection and first-reviewer approval exist only in the other formats.
     */
    public function selectionApplies(int $roundId): bool
    {
        return $roundId > 0 && ! $this->methods->isFaculty($roundId);
    }

    public function requiredCount(int $positionTitleId, ?int $positionId, int $roundId, ?string $department = null): int
    {
        return $this->requiredCountsForUsers(collect([(object) [
            'id' => 0,
            'position_id' => $positionId,
            'position_title_id' => $positionTitleId,
            'department' => $department,
        ]]), $roundId)->get(0, 0);
    }

    /**
     * @param  Collection<int, object>  $users  rows with id, position_id and optionally position_title_id and department
     * @return Collection<int, int> required count keyed by user id
     */
    public function requiredCountsForUsers(Collection $users, int $roundId): Collection
    {
        if ($users->isEmpty() || $roundId <= 0) {
            return collect();
        }

        if (! $this->selectionApplies($roundId)) {
            return $users->mapWithKeys(fn (object $user): array => [(int) $user->id => 0]);
        }        if (DB::table('assessment_rounds')->where('id', $roundId)->value('topic_assignment_mode') === self::HR_ASSIGNED) {
            return $users->mapWithKeys(fn (object $user): array => [(int) $user->id => 0]);
        }

        // Global support positions carry no unit; the unit then comes from users.department.
        $context = $users->mapWithKeys(fn (object $user): array => [
            (int) $user->id => [
                'titleId' => $this->positionTitleId($user),
                'unitId' => (int) ($this->supportUnits->unitIdFor(
                    $user->position_id ? (int) $user->position_id : null,
                    $user->department ?? null,
                ) ?? 0),
            ],
        ]);
        $titleIds = $context->pluck('titleId')->filter()->unique()->values();

        if ($titleIds->isEmpty()) {
            return $users->mapWithKeys(fn (object $user): array => [(int) $user->id => 0]);
        }

        $positionRules = DB::table('position_fc_selection_rules')
            ->where('assessment_round_id', $roundId)
            ->whereIn('position_title_id', $titleIds)
            ->pluck('required_fc_count', 'position_title_id');
        $unitRules = DB::table('position_fc_unit_rules')
            ->where('assessment_round_id', $roundId)
            ->whereIn('position_title_id', $titleIds)
            ->get(['position_title_id', 'support_unit_id', 'required_fc_count'])
            ->mapWithKeys(fn (object $rule): array => [
                $rule->position_title_id.':'.$rule->support_unit_id => (int) $rule->required_fc_count,
            ]);

        return $context->map(function (array $item) use ($positionRules, $unitRules): int {
            if (! $item['titleId']) {
                return 0;
            }

            return $unitRules->get($item['titleId'].':'.$item['unitId'])
                ?? (int) ($positionRules[$item['titleId']] ?? 0);
        });
    }

    private function positionTitleId(object $user): ?int
    {
        if (! empty($user->position_title_id)) {
            return (int) $user->position_title_id;
        }

        return ! empty($user->position_id)
            ? $this->positionTitles->forPositionId((int) $user->position_id)
            : null;
    }
}
