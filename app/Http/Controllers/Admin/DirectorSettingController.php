<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DirectorAssessmentAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class DirectorSettingController extends Controller
{
    public function index(Request $request, DirectorAssessmentAccess $access)
    {
        $payload = [
            ...(config('director_parallel_assessment.enabled', false) ? ['parallelEnabled' => true] : []),
            'directors' => User::query()->whereHas('role', fn ($query) => $query->where('key', 'director'))
                ->orderBy('id')->get()->map(fn (User $user): array => [
                    'id' => $user->id, 'name' => trim(($user->title ?: '').$user->name),
                    ...$access->settings($user),
                ]),
            'units' => DB::table('support_units')->join('support_works', 'support_units.support_work_id', '=', 'support_works.id')
                ->join('support_departments', 'support_works.support_department_id', '=', 'support_departments.id')
                ->orderBy('support_departments.name')->orderBy('support_works.name')->orderBy('support_units.name')
                ->get(['support_units.id', 'support_units.name', 'support_works.name as work', 'support_departments.name as department']),
        ];

        return $request->expectsJson()
            ? response()->json($payload)
            : Inertia::render('Admin/DirectorSettings', $payload);
    }

    public function update(Request $request, User $director)
    {
        abort_unless($director->hasRole('director'), 404);
        $data = $request->validate([
            'scope' => ['required', Rule::in(['all_support', 'units'])],
            'support_unit_ids' => ['present', 'array'],
            'support_unit_ids.*' => ['integer', 'distinct', 'exists:support_units,id'],
            'detail' => ['required', Rule::in(['summary', 'competency'])],
        ], [
            'support_unit_ids.*.exists' => 'กรุณาเลือกหน่วยงานที่มีอยู่ในระบบ',
            'detail.in' => 'กรุณาเลือกระดับรายละเอียดที่กำหนด',
            'scope.in' => 'กรุณาเลือกขอบเขตที่กำหนด',
        ]);
        DB::transaction(function () use ($data, $director): void {
            User::whereKey($director->id)->lockForUpdate()->firstOrFail();
            DB::table('director_view_settings')->updateOrInsert(['director_id' => $director->id], [
                'scope' => $data['scope'],
                'support_unit_ids' => json_encode(array_values($data['support_unit_ids']), JSON_THROW_ON_ERROR),
                'detail' => $data['detail'], 'updated_at' => now(), 'created_at' => now(),
            ]);
        });

        return back()->with('flash', ['type' => 'success', 'message' => 'บันทึกขอบเขตการดูผลของ ผอ. แล้ว']);
    }
}
