<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class DirectorAssessmentAccess
{
    public function settings(User $director): array
    {
        $row = DB::table('director_view_settings')->where('director_id', $director->id)->first();

        return [
            'scope' => $row?->scope ?? 'all_support',
            'supportUnitIds' => json_decode($row?->support_unit_ids ?? '[]', true),
            'detail' => $row?->detail ?? 'competency',
        ];
    }

    public function canView(User $director, User $employee): bool
    {
        if (! $director->hasRole('director') || ! $employee->is_active
            || app(SsoWorklineNormalizer::class)->structureType($employee->workline) !== 'support') {
            return false;
        }
        $settings = $this->settings($director);
        if ($settings['scope'] === 'all_support') {
            return true;
        }
        if ($settings['scope'] !== 'units') {
            return false;
        }
        $unitId = app(SupportUnitResolver::class)->fromDepartmentPath((string) $employee->department)['unitId'] ?? null;

        return $unitId && in_array((int) $unitId, array_map('intval', $settings['supportUnitIds']), true);
    }

    public function isFinalReviewer(User $director, User $employee): bool
    {
        if ((int) $director->id === (int) $employee->id || ! $this->canView($director, $employee)) {
            return false;
        }
        $steps = app(ReviewerChainResolver::class)->stepsForUser($employee);
        $last = $steps === [] ? null : $steps[array_key_last($steps)];

        return $last && (int) $last['reviewer_id'] === (int) $director->id;
    }

    public function canDecide(User $director, User $employee, string $status): bool
    {
        if (! $this->isFinalReviewer($director, $employee)) {
            return false;
        }
        $chains = app(ReviewerChainResolver::class);
        $step = $chains->stepForReviewer($employee, (int) $director->id);

        return $step !== null && $status === $chains->pendingStatusForStep($step);
    }

    public function organizationReady(User $director): bool
    {
        return blank($director->department) && $director->position_title_id
            && DB::table('position_titles')->join('worklines', 'position_titles.workline_id', '=', 'worklines.id')
                ->where('position_titles.id', $director->position_title_id)
                ->where('position_titles.name', $director->position)->where('worklines.name', $director->workline)->exists()
            && (app(ManagementExpectedLevelPolicy::class)->allowsMissingLevel($director)
            || DB::table('levels')->join('worklines', 'levels.workline_id', '=', 'worklines.id')
                ->where('levels.id', $director->level_id)->where('levels.name', $director->level)
                ->whereNull('levels.job_family_id')->where('worklines.name', $director->workline)->exists());
    }
}
