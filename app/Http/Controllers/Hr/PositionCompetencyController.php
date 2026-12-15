<?php

namespace App\Http\Controllers\Hr;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AssessmentMethodResolver;
use App\Services\CompetencyAssessmentSyncService;
use App\Services\CompetencyLifecycleService;
use App\Services\PositionTitleResolver;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PositionCompetencyController extends Controller
{
    private const FACULTY_NO_FC_SELECTION = 'รอบรูปแบบคณะไม่ต้องเลือกหัวข้อ FC บุคลากรจะประเมิน FC ทุกข้อที่ผูกกับตำแหน่ง';

    public function __construct(
        private CompetencyAssessmentSyncService $competencyAssessmentSync,
        private PositionTitleResolver $positionTitles,
        private AssessmentMethodResolver $assessmentMethods,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'position_id' => ['nullable', 'integer', 'exists:positions,id', 'required_without_all:position_title_id,employment_type_id'],
            // A workline-level position (e.g. dean) has no position row, so it is bound by its title.
            'position_title_id' => ['nullable', 'integer', 'exists:position_titles,id', 'required_without_all:position_id,employment_type_id'],
            'employment_type_id' => ['nullable', 'integer', 'exists:employment_types,id', 'required_without_all:position_id,position_title_id'],
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'competency_id' => ['nullable', 'integer', 'exists:competencies,id'],
            'competency_ids' => ['nullable', 'array'],
            'competency_ids.*' => ['integer', 'exists:competencies,id'],
        ]);

        $competencyIds = collect($data['competency_ids'] ?? [])
            ->push($data['competency_id'] ?? null)
            ->filter()
            ->unique()
            ->values();

        if ($competencyIds->isEmpty()) {
            return back()->withErrors(['competency_id' => 'กรุณาเลือกสมรรถนะอย่างน้อย 1 รายการ']);
        }

        $roundId = (int) $data['assessment_round_id'];
        $lifecycle = app(CompetencyLifecycleService::class);
        $lifecycle->assertAssignable($competencyIds->all(), $roundId);
        $mismatched = $this->assessmentMethods->mismatchedCompetencyCodes($roundId, $competencyIds);
        if ($mismatched !== []) {
            $format = AssessmentMethodResolver::formatLabel($this->assessmentMethods->forRoundId($roundId)['method']);

            return back()->withErrors([
                'competency_id' => "รอบนี้ใช้สมรรถนะ{$format}เท่านั้น ผูกไม่ได้: ".implode(', ', $mismatched),
            ]);
        }

        if (! empty($data['employment_type_id'])) {
            $this->assertRoundEditable($roundId);

            $now = now();
            DB::transaction(function () use ($lifecycle, $competencyIds, $roundId, $data, $now): void {
                $lifecycle->lockCompetencies($competencyIds->all());
                $lifecycle->assertAssignable($competencyIds->all(), $roundId);
                DB::table('employment_type_competencies')->insertOrIgnore($competencyIds->map(fn (int $competencyId): array => [
                    'assessment_round_id' => $roundId,
                    'employment_type_id' => (int) $data['employment_type_id'],
                    'competency_id' => $competencyId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
                $this->syncUsersForEmploymentType((int) $data['employment_type_id']);
            });

            return back()->with('success', 'ผูกสมรรถนะกับประเภทพนักงานเรียบร้อยแล้ว');
        }
        $now = now();
        $byTitle = empty($data['position_id']);
        $positionTitleId = $byTitle
            ? $this->worklinePositionTitleId((int) $data['position_title_id'])
            : $this->positionTitleId((int) $data['position_id']);

        $rows = $competencyIds->map(fn (int $competencyId) => [
            'assessment_round_id' => $data['assessment_round_id'],
            'position_id' => $byTitle ? null : $data['position_id'],
            'position_title_id' => $positionTitleId,
            'competency_id' => $competencyId,
            'created_at' => $now,
            'updated_at' => $now,
        ])->all();

        DB::transaction(function () use ($lifecycle, $competencyIds, $roundId, $rows, $byTitle, $positionTitleId, $data): void {
            $lifecycle->lockCompetencies($competencyIds->all());
            $lifecycle->assertAssignable($competencyIds->all(), $roundId);
            DB::table('position_competencies')->insertOrIgnore($rows);
            $byTitle
                ? $this->syncUsersForTitleIfActive($positionTitleId, (int) $data['assessment_round_id'])
                : $this->syncUsersForPositionIfActive((int) $data['position_id'], (int) $data['assessment_round_id']);
        });

        return back()->with('success', 'ผูกสมรรถนะกับตำแหน่งเรียบร้อยแล้ว');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'position_id' => ['nullable', 'integer', 'exists:positions,id', 'required_without_all:position_title_id,employment_type_id'],
            'position_title_id' => ['nullable', 'integer', 'exists:position_titles,id', 'required_without_all:position_id,employment_type_id'],
            'employment_type_id' => ['nullable', 'integer', 'exists:employment_types,id', 'required_without_all:position_id,position_title_id'],
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'competency_id' => ['required', 'integer', 'exists:competencies,id'],
        ]);

        if (! empty($data['employment_type_id'])) {
            DB::table('employment_type_competencies')
                ->where('assessment_round_id', $data['assessment_round_id'])
                ->where('employment_type_id', $data['employment_type_id'])
                ->where('competency_id', $data['competency_id'])
                ->delete();
            $this->syncUsersForEmploymentType((int) $data['employment_type_id']);

            return back()->with('success', 'ลบสมรรถนะออกจากประเภทพนักงานเรียบร้อยแล้ว');
        }

        $byTitle = empty($data['position_id']);
        $positionTitleId = $byTitle
            ? $this->worklinePositionTitleId((int) $data['position_title_id'])
            : $this->positionTitleId((int) $data['position_id']);
        DB::table('position_competencies')
            ->where('position_title_id', $positionTitleId)
            ->where('competency_id', $data['competency_id'])
            ->where('assessment_round_id', $data['assessment_round_id'])
            ->delete();
        $byTitle
            ? $this->syncUsersForTitleIfActive($positionTitleId, (int) $data['assessment_round_id'])
            : $this->syncUsersForPositionIfActive((int) $data['position_id'], (int) $data['assessment_round_id']);

        return back()->with('success', 'ลบสมรรถนะออกจากตำแหน่งเรียบร้อยแล้ว');
    }

    public function updateAssignmentMode(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'competency_assignment_mode' => ['required', 'string', Rule::in(['position', 'employment_type'])],
        ]);

        $this->assertRoundEditable((int) $data['assessment_round_id']);

        DB::table('assessment_rounds')->where('id', $data['assessment_round_id'])->update([
            'competency_assignment_mode' => $data['competency_assignment_mode'],
            'updated_at' => now(),
        ]);

        return back()->with('success', 'เปลี่ยนรูปแบบการกำหนดสมรรถนะของรอบเรียบร้อยแล้ว');
    }

    private function assertRoundEditable(int $roundId): void
    {
        $start = DB::table('assessment_rounds')->where('id', $roundId)->value('self_assess_start');

        if ($start && now()->startOfDay()->greaterThan(Carbon::parse($start)->startOfDay())) {
            throw ValidationException::withMessages([
                'assessment_round_id' => 'รอบประเมินเริ่มแล้ว ไม่สามารถแก้ไขการกำหนดสมรรถนะได้',
            ]);
        }
    }

    private function syncUsersForEmploymentType(int $employmentTypeId): void
    {
        User::query()
            ->where('employment_type_id', $employmentTypeId)
            ->where('is_active', true)
            ->chunkById(100, function ($users): void {
                foreach ($users as $user) {
                    $this->competencyAssessmentSync->syncUser($user);
                }
            });
    }

    private function isFacultyRound(int $roundId): bool
    {
        return $this->assessmentMethods->isFaculty($roundId);
    }

    public function updateFcSelectionRule(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'position_id' => ['nullable', 'integer', 'exists:positions,id', 'required_without:position_title_id'],
            'position_title_id' => ['nullable', 'integer', 'exists:position_titles,id', 'required_without:position_id'],
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'required_fc_count' => ['required', 'integer', 'min:0'],
        ]);

        $positionTitleId = empty($data['position_id'])
            ? $this->worklinePositionTitleId((int) $data['position_title_id'])
            : $this->positionTitleId((int) $data['position_id']);

        if ($this->isFacultyRound((int) $data['assessment_round_id'])) {
            return back()->withErrors(['required_fc_count' => self::FACULTY_NO_FC_SELECTION]);
        }

        $availableFcCount = $this->availableFcCount($positionTitleId, (int) $data['assessment_round_id']);

        if ((int) $data['required_fc_count'] > $availableFcCount) {
            return back()->withErrors([
                'required_fc_count' => 'จำนวน FC ที่ต้องเลือกมากกว่าจำนวน FC ที่ผูกกับตำแหน่งนี้',
            ]);
        }

        DB::table('position_fc_selection_rules')->updateOrInsert(
            [
                'assessment_round_id' => $data['assessment_round_id'],
                'position_title_id' => $positionTitleId,
            ],
            [
                'position_id' => $data['position_id'] ?? null,
                'required_fc_count' => (int) $data['required_fc_count'],
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return back()->with('success', 'บันทึกจำนวน FC ที่ต้องเลือกเรียบร้อยแล้ว');
    }

    public function updateFcUnitRule(Request $request): RedirectResponse
    {
        $data = $this->validatedFcUnitRule($request, true);
        if ($this->isFacultyRound((int) $data['assessment_round_id'])) {
            return back()->withErrors(['unit_required_fc_count' => self::FACULTY_NO_FC_SELECTION]);
        }
        $positionTitleId = $this->positionTitleId((int) $data['position_id']);

        if ((int) $data['required_fc_count'] > $this->availableFcCount($positionTitleId, (int) $data['assessment_round_id'])) {
            return back()->withErrors([
                'unit_required_fc_count' => 'จำนวน FC ที่ต้องเลือกมากกว่าจำนวน FC ที่ผูกกับตำแหน่งนี้',
            ]);
        }

        DB::table('position_fc_unit_rules')->updateOrInsert(
            [
                'assessment_round_id' => $data['assessment_round_id'],
                'position_title_id' => $positionTitleId,
                'support_unit_id' => $data['support_unit_id'],
            ],
            [
                'required_fc_count' => (int) $data['required_fc_count'],
                'updated_at' => now(),
                'created_at' => now(),
            ]
        );

        return back()->with('success', 'บันทึกจำนวน FC เฉพาะหน่วยเรียบร้อยแล้ว');
    }

    public function destroyFcUnitRule(Request $request): RedirectResponse
    {
        $data = $this->validatedFcUnitRule($request, false);

        DB::table('position_fc_unit_rules')
            ->where('assessment_round_id', $data['assessment_round_id'])
            ->where('position_title_id', $this->positionTitleId((int) $data['position_id']))
            ->where('support_unit_id', $data['support_unit_id'])
            ->delete();

        return back()->with('success', 'หน่วยนี้กลับไปใช้จำนวน FC ตามตำแหน่งแล้ว');
    }

    public function copyFromRound(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'source_round_id' => ['required', 'integer', 'exists:assessment_rounds,id', 'different:target_round_id'],
            'target_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
        ]);

        $now = now();
        // Only competencies of the target round's format can be carried across.
        $targetMethod = $this->assessmentMethods->forRoundId((int) $data['target_round_id'])['method'];
        $sourceQuery = DB::table('position_competencies')
            ->join('competencies', 'competencies.id', '=', 'position_competencies.competency_id')
            ->where('position_competencies.assessment_round_id', $data['source_round_id']);
        $sourceRows = $this->assessmentMethods->whereCompatibleWithMethod($sourceQuery, $targetMethod)
            ->get(['position_competencies.position_id', 'position_competencies.position_title_id', 'position_competencies.competency_id']);
        $sourceRules = DB::table('position_fc_selection_rules')
            ->where('assessment_round_id', $data['source_round_id'])
            ->get(['position_id', 'position_title_id', 'required_fc_count']);
        $sourceUnitRules = DB::table('position_fc_unit_rules')
            ->where('assessment_round_id', $data['source_round_id'])
            ->get(['position_title_id', 'support_unit_id', 'required_fc_count']);
        $copiedCount = DB::transaction(function () use ($data, $sourceRows, $sourceRules, $sourceUnitRules, $now): int {
            $lifecycle = app(CompetencyLifecycleService::class);
            $ids = $sourceRows->pluck('competency_id')->unique()->map(fn ($id) => (int) $id)->all();
            $lifecycle->lockCompetencies($ids);
            $lifecycle->assertCopyRoundDated((int) $data['target_round_id'], $ids, 'target_round_id');
            $retiredIds = $lifecycle->retiredIds((int) $data['target_round_id'], $ids);
            $sourceRows = $sourceRows->reject(fn ($row) => in_array((int) $row->competency_id, $retiredIds, true));
            DB::table('position_competencies')
                ->where('assessment_round_id', $data['target_round_id'])
                ->delete();
            DB::table('position_fc_selection_rules')
                ->where('assessment_round_id', $data['target_round_id'])
                ->delete();
            DB::table('position_fc_unit_rules')
                ->where('assessment_round_id', $data['target_round_id'])
                ->delete();

            if ($sourceUnitRules->isNotEmpty()) {
                DB::table('position_fc_unit_rules')->insert($sourceUnitRules->map(fn (object $rule): array => [
                    'assessment_round_id' => $data['target_round_id'],
                    'position_title_id' => $rule->position_title_id,
                    'support_unit_id' => $rule->support_unit_id,
                    'required_fc_count' => $rule->required_fc_count,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            if ($sourceRows->isNotEmpty()) {
                DB::table('position_competencies')->insert($sourceRows->map(fn (object $row): array => [
                    'assessment_round_id' => $data['target_round_id'],
                    'position_id' => $row->position_id,
                    'position_title_id' => $row->position_title_id,
                    'competency_id' => $row->competency_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            foreach ($sourceRules as $rule) {
                DB::table('position_fc_selection_rules')->insert([
                    'assessment_round_id' => $data['target_round_id'],
                    'position_id' => $rule->position_id,
                    'position_title_id' => $rule->position_title_id,
                    'required_fc_count' => $rule->required_fc_count,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $sourceRows->count();
        });

        if ($this->isActiveRound((int) $data['target_round_id'])) {
            $this->competencyAssessmentSync->syncAllActiveUsers();
        }

        return back()->with('success', "นำเข้าสมรรถนะประจำตำแหน่ง {$copiedCount} รายการเรียบร้อยแล้ว");
    }

    private function validatedFcUnitRule(Request $request, bool $withCount): array
    {
        return $request->validate([
            'position_id' => ['required', 'integer', 'exists:positions,id'],
            'assessment_round_id' => ['required', 'integer', 'exists:assessment_rounds,id'],
            'support_unit_id' => ['required', 'integer', 'exists:support_units,id'],
            ...($withCount ? ['required_fc_count' => ['required', 'integer', 'min:0']] : []),
        ], [
            'required_fc_count.min' => 'จำนวน FC ต้องไม่น้อยกว่า 0',
        ]);
    }

    private function availableFcCount(?int $positionTitleId, int $roundId): int
    {
        return DB::table('position_competencies')
            ->join('competencies', 'position_competencies.competency_id', '=', 'competencies.id')
            ->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
            ->where('position_competencies.position_title_id', $positionTitleId)
            ->where('position_competencies.assessment_round_id', $roundId)
            ->whereIn('competency_types.code', ['FC', 'FC1', 'FC2'])
            ->count();
    }

    /** Only workline-level positions (no position rows) may be bound by title alone. */
    private function worklinePositionTitleId(int $titleId): int
    {
        $isWorklinePosition = DB::table('position_titles')->where('id', $titleId)->value('is_workline_position');
        if (! $isWorklinePosition || DB::table('positions')->where('position_title_id', $titleId)->exists()) {
            throw ValidationException::withMessages([
                'position_title_id' => 'กำหนดสมรรถนะตามชื่อตำแหน่งได้เฉพาะตำแหน่งระดับสายงาน (สายบริหาร) ตำแหน่งอื่นให้เลือกจากภาควิชา/หน่วยงาน',
            ]);
        }

        return $titleId;
    }

    private function syncUsersForTitleIfActive(int $positionTitleId, int $roundId): void
    {
        if (! $this->isActiveRound($roundId)) {
            return;
        }

        User::query()
            ->where('is_active', true)
            ->where('position_title_id', $positionTitleId)
            ->get()
            ->each(fn (User $user) => $this->competencyAssessmentSync->syncUser($user));
    }

    private function syncUsersForPositionIfActive(int $positionId, int $roundId): void
    {
        if ($this->isActiveRound($roundId)) {
            $this->syncUsersForPosition($positionId);
        }
    }

    private function isActiveRound(int $roundId): bool
    {
        return DB::table('assessment_rounds')->where('id', $roundId)->where('is_active', true)->exists();
    }

    private function syncUsersForPosition(int $positionId): void
    {
        $positionTitleId = $this->positionTitleId($positionId);
        $position = DB::table('positions')
            ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
            ->join('worklines', 'job_families.workline_id', '=', 'worklines.id')
            ->where('positions.id', $positionId)
            ->select(
                'positions.id',
                'positions.name',
                'job_families.name as job_family_name',
                'worklines.name as workline_name',
            )
            ->first();

        if (! $position) {
            return;
        }

        User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($position, $positionTitleId) {
                $query->where('position_title_id', $positionTitleId)
                    ->orWhereIn('position_id', $this->positionTitles->positionIds($positionTitleId))
                    ->orWhere(function ($nested) use ($position) {
                        $nested->where('position', $position->name)
                            ->where('workline', $position->workline_name);
                    });
            })
            ->get()
            ->each(fn (User $user) => $this->competencyAssessmentSync->syncUser($user));
    }

    private function positionTitleId(int $positionId): int
    {
        $positionTitleId = $this->positionTitles->forPositionId($positionId);

        abort_unless($positionTitleId, 422, 'ตำแหน่งนี้ยังไม่ได้เชื่อมกับตำแหน่งกลาง');

        return $positionTitleId;
    }
}
