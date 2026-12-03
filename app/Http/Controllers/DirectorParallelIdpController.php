<?php

namespace App\Http\Controllers;

use App\Services\DirectorParallelIdpService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DirectorParallelIdpController extends Controller
{
    public function settings(Request $request, DirectorParallelIdpService $service)
    {
        abort_unless($request->user()->isAdmin(), 403);

        return response()->json($service->settings());
    }

    public function configure(Request $request, int $director, DirectorParallelIdpService $service)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $service->configure($request->user(), $director, $request->all());

        return response()->json(['message' => 'บันทึกผู้ประเมิน IDP ของ ผอ. แล้ว']);
    }

    public function review(Request $request, DirectorParallelIdpService $service)
    {
        return Inertia::render('Director/IdpReview', ['items' => $service->inbox($request->user())]);
    }

    public function progress(Request $request, int $attempt, DirectorParallelIdpService $service)
    {
        $data = $request->validate(['decision' => 'required|in:approved,rejected', 'comment' => 'nullable|string|max:5000']);
        $service->reviewProgress($attempt, $request->user(), $data['decision'], $data);

        return back()->with('success', 'บันทึกผลตรวจความก้าวหน้าแล้ว');
    }
}
