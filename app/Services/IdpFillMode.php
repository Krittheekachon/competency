<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class IdpFillMode
{
    public const MODES = ['quick', 'form'];

    /** Mode of the round that is currently open (the default when none is open). */
    public function current(): string
    {
        $roundId = DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->value('id');

        return $roundId ? $this->forRound((int) $roundId) : 'form';
    }

    public function forRound(int $roundId): string
    {
        $mode = DB::table('assessment_rounds')->where('id', $roundId)->value('idp_fill_mode');

        return in_array($mode, self::MODES, true) ? $mode : 'form';
    }

    /** Saves the mode on one round, or on the open round when none is given. */
    public function save(string $mode, ?int $roundId = null): void
    {
        $query = DB::table('assessment_rounds');
        $roundId !== null
            ? $query->where('id', $roundId)
            : $query->where('is_active', true);

        $query->update(['idp_fill_mode' => $mode, 'updated_at' => now()]);
    }

    public function fromActivities(iterable $activities): ?string
    {
        $found = false;
        foreach ($activities as $activity) {
            $found = true;
            $details = is_array($activity) ? ($activity['formDetails'] ?? []) : ($activity->form_details ?? []);
            if (is_string($details)) $details = json_decode($details, true) ?: [];
            if (($details['_behaviorPlan'] ?? false) !== true) return 'form';
        }
        return $found ? 'quick' : null;
    }

    public function forUserGap(int $userId, int $gapId): string
    {
        $itemId = DB::table('idp_items')->join('idps', 'idps.id', '=', 'idp_items.idp_id')
            ->where('idps.user_id', $userId)->where('idp_items.competency_gap_id', $gapId)
            ->orderByDesc('idp_items.id')->value('idp_items.id');
        $saved = $itemId ? $this->fromActivities(DB::table('idp_activities')->where('idp_item_id', $itemId)->get(['form_details'])) : null;
        if ($saved !== null) {
            return $saved;
        }

        $roundId = DB::table('competency_gaps')->join('assessments', 'assessments.id', '=', 'competency_gaps.assessment_id')
            ->where('competency_gaps.id', $gapId)->value('assessments.assessment_round_id');

        return $roundId ? $this->forRound((int) $roundId) : $this->current();
    }
}
