<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\CompetencyLifecycleService;
use Illuminate\Http\Request;

class CompetencyRetirementController extends Controller
{
    public function store(Request $request, int $competency, CompetencyLifecycleService $lifecycle)
    {
        abort_unless($lifecycle->enabled(), 404);
        $data = $request->validate([
            'effective_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'reason' => ['required', 'string', 'max:5000'],
            'impact_token' => ['required', 'string'],
            'acknowledge_in_progress' => ['required', 'boolean'],
        ], ['reason.required' => 'กรุณาระบุเหตุผล']);

        return response()->json(['eventId' => $lifecycle->change(
            $request->user(), $competency, (int) $data['effective_round_id'], 'retire',
            $data['reason'], $data['impact_token'], $data['acknowledge_in_progress'],
        )->id]);
    }

    public function preview(Request $request, int $competency, CompetencyLifecycleService $lifecycle)
    {
        abort_unless($lifecycle->enabled(), 404);
        $data = $request->validate([
            'effective_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'action' => ['required', 'in:retire,reactivate'],
        ]);

        return response()->json($lifecycle->preview(
            $request->user(), $competency, (int) $data['effective_round_id'], $data['action'],
        ));
    }
}

