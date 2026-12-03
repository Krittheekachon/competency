<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class CompetencyRetirementImpactService
{
    public function forRound(int $competencyId, object $round): array
    {
        $assignments = DB::table('position_competencies')->where('competency_id', $competencyId)
            ->where('assessment_round_id', $round->id)->orderBy('id')->get();
        $people = DB::table('users')->leftJoin('user_round_profiles as profile', function ($join) use ($round): void {
            $join->on('profile.user_id', '=', 'users.id')->where('profile.assessment_round_id', $round->id);
        })->where(function ($query) use ($assignments): void {
            $query->whereIn(DB::raw('COALESCE(profile.position_title_id, users.position_title_id)'), $assignments->pluck('position_title_id')->filter())
                ->orWhereIn(DB::raw('COALESCE(profile.position_id, users.position_id)'), $assignments->pluck('position_id')->filter());
        })->get([
            DB::raw('COALESCE(profile.position_id, users.position_id) as position_id'),
            DB::raw('COALESCE(profile.department, users.department) as department'),
        ]);
        $unitIds = $people->map(fn ($person) => app(SupportUnitResolver::class)->unitIdFor(
            $person->position_id ? (int) $person->position_id : null, $person->department,
        ))->filter()->unique();
        $activities = DB::table('assessments')->where('competency_id', $competencyId)
            ->where('assessment_round_id', $round->id)->orderBy('id')->get([
                'id', 'user_id', 'status', 'score', 'note', 'last_draft_saved_at', 'self_submitted_at', 'updated_at',
            ]);
        $withIndicators = DB::table('assessment_indicator_results')->whereIn('assessment_id', $activities->pluck('id'))->pluck('assessment_id')->flip();
        $started = $activities->filter(fn ($row) => $row->last_draft_saved_at !== null || $row->self_submitted_at !== null
            || (float) $row->score !== 0.0 || filled($row->note) || $row->status !== 'draft' || $withIndicators->has($row->id));
        $submitted = $activities->filter(fn ($row) => $row->self_submitted_at !== null || app(RetiredAssessmentPolicy::class)->canReview($row->status));
        $previousRoundIds = DB::table('assessment_rounds')->get()->filter(fn ($candidate) =>
            (int) $candidate->id !== (int) $round->id && CompetencyLifecycleService::roundKey($candidate) < CompetencyLifecycleService::roundKey($round)
        )->pluck('id');
        $impact = [
            'assignedPositions' => $assignments->map(fn ($row) => $row->position_title_id ? 'title:'.$row->position_title_id : 'position:'.$row->position_id)->unique()->count(),
            'assignedUnits' => $unitIds->count(),
            'startedPeople' => $started->pluck('user_id')->unique()->count(),
            'submittedPeople' => $submitted->pluck('user_id')->unique()->count(),
            'historicalResults' => DB::table('assessments')->where('competency_id', $competencyId)->whereIn('assessment_round_id', $previousRoundIds)->count(),
        ];

        return [
            'impact' => $impact,
            'requiresAcknowledgement' => $impact['startedPeople'] > 0 || $impact['submittedPeople'] > 0,
            'revision' => hash('sha256', json_encode([$assignments, $activities, $withIndicators, $impact], JSON_THROW_ON_ERROR)),
        ];
    }
}
