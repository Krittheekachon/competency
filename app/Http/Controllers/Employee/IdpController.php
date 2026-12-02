<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Services\AssessmentRoundWindow;
use App\Services\FacultyIdpPlanService;
use App\Services\IdpItemReviewWorkflow;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class IdpController extends Controller
{
    private const CANONICAL_LEARNING_METHOD_KEYS = [
        'experiential-learning',
        'social-learning',
        'formal-learning',
        'other-learning',
    ];

    public function __construct(
        private readonly IdpItemReviewWorkflow $reviewWorkflow,
        private readonly AssessmentRoundWindow $assessmentRoundWindow,
        private readonly NotificationService $notifications,
        private readonly FacultyIdpPlanService $facultyPlans,
    ) {
    }

    public function saveDraft(Request $request): RedirectResponse|JsonResponse
    {
        $this->persist($request, 'draft');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'บันทึกร่างแผน IDP แล้ว',
                'savedAt' => now()->toIso8601String(),
            ]);
        }

        return back()->with('success', 'บันทึกร่างแผน IDP แล้ว');
    }

    public function submit(Request $request): RedirectResponse
    {
        $submittedItemIds = $this->persist($request, 'submitted');
        foreach ($submittedItemIds as $idpItemId) {
            $this->notifications->notifyIdpReviewerForItem($request->user(), $idpItemId);
        }

        return back()->with('success', 'ส่งแผน IDP ให้หัวหน้าอนุมัติแล้ว');
    }

    public function submitItem(Request $request): RedirectResponse
    {
        $request->merge([
            'items' => [$request->input('item', [])],
        ]);
        $submittedItemIds = $this->persist($request, 'submitted');
        foreach ($submittedItemIds as $idpItemId) {
            $this->notifications->notifyIdpReviewerForItem($request->user(), $idpItemId);
        }

        return back()->with('success', 'ส่งแผนสมรรถนะนี้ให้หัวหน้าอนุมัติแล้ว');
    }

    private function persist(Request $request, string $status): array
    {
        $required = $status === 'submitted' ? 'required' : 'nullable';
        $validated = $request->validate([
            'items' => ['present', 'array'],
            'items.*.competencyGapId' => ['required', 'integer'],
            'items.*.goal' => ['nullable', 'string'],
            'items.*.successCriteria' => ['nullable', 'string'],
            'items.*.activities' => ['present', 'array'],
            'items.*.activities.*.methodKey' => [$required, 'string', 'max:255'],
            'items.*.activities.*.developmentToolId' => ['nullable', 'integer', 'exists:idp_learning_methods,id'],
            'items.*.activities.*.learningCatalogId' => ['nullable', 'integer', 'exists:learning_catalogs,id'],
            'items.*.activities.*.activityName' => ['nullable', 'string', 'max:255'],
            'items.*.activities.*.activityDescription' => ['nullable', 'string'],
            'items.*.activities.*.documentReferenceNumber' => ['nullable', 'string', 'max:255'],
            'items.*.activities.*.weightPercent' => ['nullable', 'integer'],
            'items.*.activities.*.startDate' => ['nullable', 'date'],
            'items.*.activities.*.endDate' => ['nullable', 'date'],
            'items.*.activities.*.formCode' => ['nullable', 'string', 'max:120'],
            'items.*.activities.*.formDetails' => ['nullable', 'array'],
        ]);

        $items = collect($validated['items'] ?? [])->values();
        $this->validateUniqueGaps($items);
        $validGaps = $this->validGapsForCurrentUser($items->pluck('competencyGapId')->unique()->values());

        if ($items->isNotEmpty() && $validGaps->count() !== $items->pluck('competencyGapId')->unique()->count()) {
            throw ValidationException::withMessages([
                'items' => 'ไม่สามารถจัดทำ IDP จาก Gap ที่ไม่ใช่ของผู้ใช้ปัจจุบัน หรือผลประเมินยังไม่อนุมัติ',
            ]);
        }

        $roundIds = $validGaps->pluck('assessment_round_id')->map(fn ($id): int => (int) $id)->unique()->values();
        if ($roundIds->count() > 1) {
            throw ValidationException::withMessages([
                'items' => 'กรุณาจัดทำ IDP แยกตามรอบการประเมิน',
            ]);
        }
        $roundId = (int) ($roundIds->first() ?: $this->assessmentRoundWindow->activeRound()->id);

        // Faculty rounds keep one plan per person covering every failed competency; the server picks
        // the anchor gap and the covered gaps, never the client.
        $planGaps = null;
        if ($this->facultyPlans->isFacultyRound($roundId)) {
            if ($items->count() > 1) {
                throw ValidationException::withMessages([
                    'items' => 'วิธีประเมินของคณะจัดทำ IDP เป็นแผนเดียวต่อคน',
                ]);
            }

            $planGaps = $this->facultyPlans->failedGaps((int) auth()->id(), $roundId);
            if ($items->isNotEmpty()) {
                $anchorGapId = $this->facultyPlanAnchorGapId($roundId, $planGaps, (int) $items->first()['competencyGapId']);
                $items = $items->map(fn (array $item): array => [...$item, 'competencyGapId' => $anchorGapId]);
                $validGaps = $planGaps;
            }
        }

        if ($status === 'submitted' && $items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'ไม่มีรายการ Gap ที่ต้องจัดทำ IDP',
            ]);
        }

        $submittedMethodKeys = $items
            ->flatMap(fn (array $item) => $item['activities'] ?? [])
            ->pluck('methodKey')
            ->filter()
            ->unique()
            ->values();

        $invalidMethodKeys = $submittedMethodKeys->diff(self::CANONICAL_LEARNING_METHOD_KEYS);
        if ($invalidMethodKeys->isNotEmpty()) {
            throw ValidationException::withMessages([
                'items' => 'ประเภทการเรียนรู้ต้องเป็น Experiential, Social, Formal หรืออื่นๆ เท่านั้น',
            ]);
        }

        $methodIdsByKey = DB::table('learning_method_types')
            ->whereIn('key', $submittedMethodKeys)
            ->pluck('id', 'key');
        $toolColumns = ['id', 'focus_type', 'title'];
        if (Schema::hasColumn('idp_learning_methods', 'form_code')) {
            $toolColumns[] = 'form_code';
        }
        $toolsById = DB::table('idp_learning_methods')
            ->whereIn('id', $items->flatMap(fn (array $item) => $item['activities'] ?? [])->pluck('developmentToolId')->filter()->unique())
            ->where('is_active', true)
            ->get($toolColumns)
            ->keyBy('id');
        $catalogCompetencies = DB::table('learning_catalog_competency')
            ->join('learning_catalogs', 'learning_catalog_competency.learning_catalog_id', '=', 'learning_catalogs.id')
            ->whereIn('learning_catalog_id', $items->flatMap(fn (array $item) => $item['activities'] ?? [])->pluck('learningCatalogId')->filter()->unique())
            ->where('learning_catalogs.is_active', true)
            ->get(['learning_catalog_competency.learning_catalog_id', 'learning_catalog_competency.competency_id'])
            ->groupBy('learning_catalog_id')
            ->map(fn ($rows) => $rows->pluck('competency_id')->map(fn ($id) => (int) $id));
        $catalogsById = DB::table('learning_catalogs')
            ->whereIn('id', $items->flatMap(fn (array $item) => $item['activities'] ?? [])->pluck('learningCatalogId')->filter()->unique())
            ->where('is_active', true)
            ->get(['id', 'code', 'name', 'delivery_type', 'cost', 'hours', 'expected_levels', 'description'])
            ->keyBy('id');

        $items = $this->withAuthoritativeActivityData($items, $toolsById, $catalogsById, $planGaps !== null);
        $items = $items->map(function (array $item, int $index) use ($status): array {
            $mode = app(\App\Services\IdpFillMode::class)->forUserGap((int) auth()->id(), (int) $item['competencyGapId']);
            $item['_fillMode'] = $mode;
            if ($mode === 'form') {
                validator(['items' => [$index => $item]], [
                    "items.$index.goal" => [$status === 'submitted' ? 'required' : 'nullable', 'string'],
                    "items.$index.successCriteria" => [$status === 'submitted' ? 'required' : 'nullable', 'string'],
                    "items.$index.activities.*.weightPercent" => [$status === 'submitted' ? 'required' : 'nullable', 'integer', 'min:1', 'max:100'],
                ])->validate();
                $item['activities'] = array_map(function (array $activity): array {
                    // A client-supplied quick marker must not change a form plan's saved mode.
                    unset($activity['formDetails']['_behaviorPlan']);
                    return $activity;
                }, $item['activities'] ?? []);
                return $item;
            }
            $activities = array_values($item['activities'] ?? []);
            if (count($activities) > 100) {
                throw ValidationException::withMessages(["items.$index.activities" => 'เลือกวิธีพัฒนาได้ไม่เกิน 100 วิธีต่อแผน']);
            }
            $descriptions = collect($activities)->flatMap(fn (array $activity) => $activity['formDetails']['behaviors'] ?? [])
                ->pluck('description')->filter()->unique()->values();
            $topics = $descriptions->isNotEmpty() ? $descriptions->implode("\n") : collect($activities)->pluck('activityName')->filter()->implode("\n");
            $item['goal'] = filled($item['goal'] ?? null) ? $item['goal'] : ($topics !== '' ? 'พัฒนา: '.$topics : null);
            $item['successCriteria'] = filled($item['successCriteria'] ?? null) ? $item['successCriteria'] : ($topics !== '' ? 'สามารถปฏิบัติได้: '.$topics : null);
            $item['activities'] = array_map(function (array $activity, int $activityIndex) use ($activities): array {
                $activity['weightPercent'] = intdiv(100, count($activities)) + ($activityIndex === 0 ? 100 % count($activities) : 0);
                $activity['formDetails'] = [...($activity['formDetails'] ?? []), '_behaviorPlan' => true];
                return $activity;
            }, $activities, array_keys($activities));
            return $item;
        });

        $this->validateActivities(
            $items,
            $status,
            $validGaps,
            $methodIdsByKey,
            $toolsById,
            $catalogCompetencies,
            $catalogsById,
            $planGaps,
        );
        $owner = DB::table('users')
            ->where('id', auth()->id())
            ->first(['id']);
        $owner->assessment_round_id = $roundId;

        $submittedItemIds = [];
        DB::transaction(function () use ($items, $status, $methodIdsByKey, $toolsById, $catalogsById, $owner, $roundId, $planGaps, &$submittedItemIds): void {
            // Serialize both first creation and subsequent edits for this owner, including legacy plans.
            DB::table('users')->where('id', $owner->id)->lockForUpdate()->first();
            if ($planGaps !== null) {
                DB::table('assessments')->where('user_id', $owner->id)->where('assessment_round_id', $roundId)->orderBy('id')->lockForUpdate()->get(['id']);
                $state = $this->facultyPlans->readiness((int) $owner->id, $roundId);
                if ($state['missingGaps'] !== [] || $status === 'submitted') {
                    $this->facultyPlans->assertReadyToSubmit((int) $owner->id, $roundId);
                }
                $planGaps = $this->facultyPlans->failedGaps((int) $owner->id, $roundId);
                if ($items->isNotEmpty() && $planGaps->isEmpty()) {
                    throw ValidationException::withMessages(['items' => 'ไม่พบ Gap ที่อนุมัติแล้วและต้องจัดทำ IDP ในรอบนี้']);
                }
                if ($items->isNotEmpty()) {
                    $anchor = $this->facultyPlanAnchorGapId($roundId, $planGaps, (int) $items->first()['competencyGapId']);
                    $items = $items->map(fn ($item) => [...$item, 'competencyGapId' => $anchor]);
                }
                $freshCatalogCompetencies = DB::table('learning_catalog_competency')
                    ->whereIn('learning_catalog_id', $catalogsById->keys())->get()->groupBy('learning_catalog_id')
                    ->map(fn ($rows) => $rows->pluck('competency_id')->map(fn ($id) => (int) $id));
                $this->validateActivities($items, $status, $planGaps, $methodIdsByKey, $toolsById, $freshCatalogCompetencies, $catalogsById, $planGaps);
            }
            $idpId = $this->currentUserIdpId($roundId);
            foreach ($items as $item) {
                $gapId = (int) $item['competencyGapId'];
                $existing = DB::table('idp_items')
                    ->where('idp_id', $idpId)
                    ->where('competency_gap_id', $gapId)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($existing && ($existing->status === 'approved'
                    || $this->reviewWorkflow->isUnderReview($existing->status))) {
                    continue;
                }

                $isSubmission = $status === 'submitted';
                $firstReviewStep = $isSubmission
                    ? $this->reviewWorkflow->firstStep($owner)
                    : null;
                $itemStatus = $isSubmission
                    ? $this->reviewWorkflow->statusForStep($firstReviewStep)
                    : (($existing->status ?? null) === 'revision_required'
                        ? 'revision_required'
                        : 'draft');
                $values = [
                    'behavior_key' => $planGaps !== null
                        ? FacultyIdpPlanService::BEHAVIOR_KEY
                        : 'competency-gap:'.$item['competencyGapId'],
                    'behavior_description' => null,
                    'goal' => $item['goal'] ?? null,
                    'success_criteria' => $item['successCriteria'] ?? null,
                    'status' => $itemStatus,
                    'submission_version' => $isSubmission
                        ? ((int) ($existing->submission_version ?? 0) + 1)
                        : (int) ($existing->submission_version ?? 0),
                    'current_review_step' => $firstReviewStep,
                    'submitted_at' => $isSubmission
                        ? now()
                        : ($existing->submitted_at ?? null),
                    'updated_at' => now(),
                ];

                if ($isSubmission) {
                    $values = [
                        ...$values,
                        'approved_by' => null,
                        'approved_at' => null,
                        'rejected_by' => null,
                        'rejected_at' => null,
                        'reject_comment' => null,
                    ];
                }

                if ($existing) {
                    DB::table('idp_items')->where('id', $existing->id)->update($values);
                    $itemId = (int) $existing->id;
                    DB::table('idp_activities')->where('idp_item_id', $itemId)->delete();
                } else {
                    $itemId = DB::table('idp_items')->insertGetId([
                        'idp_id' => $idpId,
                        'competency_gap_id' => $gapId,
                        ...$values,
                        'created_at' => now(),
                    ]);
                }

                if ($planGaps !== null) {
                    $this->facultyPlans->syncCompetencyGaps($itemId, $planGaps->keys());
                }

                if ($isSubmission) {
                    $submittedItemIds[] = $itemId;
                }

                foreach ($item['activities'] ?? [] as $activity) {
                    $tool = ! empty($activity['developmentToolId'])
                        ? $toolsById->get($activity['developmentToolId'])
                        : null;
                    $catalog = ! empty($activity['learningCatalogId'])
                        ? $catalogsById->get($activity['learningCatalogId'])
                        : null;
                    $activityName = $catalog?->name;
                    if ($tool) {
                        $activityName = $tool->title;
                    } elseif (! $catalog && ($activity['methodKey'] ?? '') === 'other-learning') {
                        $activityName = trim((string) ($activity['activityName'] ?? '')) ?: null;
                    }

                    DB::table('idp_activities')->insert([
                        'idp_item_id' => $itemId,
                        'learning_catalog_id' => $activity['learningCatalogId'] ?? null,
                        'method_type_id' => $methodIdsByKey[$activity['methodKey'] ?? ''] ?? null,
                        'idp_learning_method_id' => $activity['developmentToolId'] ?? null,
                        'activity_name' => $activityName,
                        'weight_percent' => $activity['weightPercent'] ?? null,
                        'start_date' => in_array(($activity['formCode'] ?? null), ['form_3_project_assignment', 'form_4_ojt', 'form_5_coaching', 'form_6_mentoring', 'form_7_group_activity', 'form_8_feedback', 'form_9_field_trip', 'form_10_training'], true)
                            ? collect($activity['formDetails']['planRows'] ?? [])->pluck('developmentStart')->filter()->sort()->first()
                            : ($activity['startDate'] ?? null),
                        'end_date' => in_array(($activity['formCode'] ?? null), ['form_3_project_assignment', 'form_4_ojt', 'form_5_coaching', 'form_6_mentoring', 'form_7_group_activity', 'form_8_feedback', 'form_9_field_trip', 'form_10_training'], true)
                            ? collect($activity['formDetails']['planRows'] ?? [])->pluck('developmentEnd')->filter()->sort()->last()
                            : ($activity['endDate'] ?? null),
                        'description' => $tool ? null : $catalog?->description,
                        'document_reference_number' => in_array(($activity['formCode'] ?? null), ['form_3_project_assignment', 'form_4_ojt', 'form_5_coaching', 'form_6_mentoring', 'form_7_group_activity', 'form_8_feedback', 'form_9_field_trip', 'form_10_training'], true)
                            ? null
                            : ($activity['documentReferenceNumber'] ?? null),
                        'form_code' => $activity['formCode'] ?? null,
                        'form_details' => isset($activity['formDetails'])
                            ? json_encode($activity['formDetails'], JSON_UNESCAPED_UNICODE)
                            : null,
                        'status' => 'planned',
                        'result' => 'pending',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                if ($isSubmission) {
                    app(\App\Services\DirectorParallelIdpService::class)->capture('plan', $itemId, $itemId, (int) $values['submission_version']);
                }
            }

            $this->reviewWorkflow->syncParentStatus($idpId);
        });

        return array_values(array_unique($submittedItemIds));
    }

    private function validateUniqueGaps(Collection $items): void
    {
        if ($items->pluck('competencyGapId')->filter()->count() !== $items->pluck('competencyGapId')->filter()->unique()->count()) {
            throw ValidationException::withMessages([
                'items' => 'หนึ่งสมรรถนะสามารถมีแผน IDP ได้เพียงหนึ่งแผน',
            ]);
        }
    }

    private function withAuthoritativeActivityData(Collection $items, Collection $toolsById, Collection $catalogsById, bool $facultyPlan = false): Collection
    {
        return $items->map(function (array $item) use ($toolsById, $catalogsById, $facultyPlan): array {
            $item['activities'] = collect($item['activities'] ?? [])->map(function (array $activity) use ($toolsById, $catalogsById, $facultyPlan): array {
                $tool = ! empty($activity['developmentToolId'])
                    ? $toolsById->get($activity['developmentToolId'])
                    : null;
                $catalog = ! empty($activity['learningCatalogId'])
                    ? $catalogsById->get($activity['learningCatalogId'])
                    : null;

                // A faculty plan keeps only the course name and description; the single row stays trackable.
                if ($catalog && $facultyPlan) {
                    return [
                        ...$activity,
                        'activityName' => $catalog->name ?? '',
                        'activityDescription' => $catalog->description ?? '',
                        'formCode' => 'form_10_training',
                        'formDetails' => [
                            ...array_intersect_key($activity['formDetails'] ?? [], array_flip(['_behaviorPlan', 'behaviors'])),
                            '_formCode' => 'form_10_training',
                            '_saved' => true,
                            '_courseOnly' => true,
                            'planRows' => [[
                                'courseName' => $catalog->name ?? '',
                                'courseDescription' => $catalog->description ?? '',
                            ]],
                        ],
                    ];
                }

                if ($catalog) {
                    $details = is_array($activity['formDetails'] ?? null) ? $activity['formDetails'] : [];
                    $rows = collect($details['planRows'] ?? [])->values();
                    $userRow = is_array($rows->first()) ? $rows->first() : [];
                    $details['planRows'] = [[
                        ...$userRow,
                        'trainingType' => $catalog->delivery_type === 'in_class' ? 'In-class Training' : 'e-Learning',
                        'courseCode' => $catalog->code ?? '',
                        'courseName' => $catalog->name ?? '',
                        'courseDescription' => $catalog->description ?? '',
                        'hours' => $catalog->hours,
                        'cost' => $catalog->cost,
                    ]];
                    $details['_formCode'] = 'form_10_training';

                    return [
                        ...$activity,
                        'activityName' => $catalog->name ?? '',
                        'activityDescription' => $catalog->description ?? '',
                        'formCode' => 'form_10_training',
                        'formDetails' => $details,
                    ];
                }

                if ($tool) {
                    return [
                        ...$activity,
                        'activityName' => $tool->title ?? '',
                        'activityDescription' => '',
                        'formCode' => $tool->form_code ?? '',
                    ];
                }

                // "อื่นๆ": the employee's own method name is the only data it carries.
                if (($activity['methodKey'] ?? '') === 'other-learning') {
                    return [
                        ...$activity,
                        'activityName' => mb_substr(trim((string) ($activity['activityName'] ?? '')), 0, 255),
                        'formCode' => '',
                    ];
                }

                return [
                    ...$activity,
                    'activityName' => '',
                    'activityDescription' => '',
                    'formCode' => '',
                ];
            })->values()->all();

            return $item;
        })->values();
    }

    private function decodeExpectedLevels(mixed $levels): array
    {
        $decoded = is_string($levels) ? json_decode($levels, true) : $levels;

        return collect(is_array($decoded) ? $decoded : [])
            ->map(fn ($level) => (int) $level)
            ->filter(fn (int $level) => $level >= 1 && $level <= 5)
            ->unique()
            ->values()
            ->all();
    }

    private function validateActivities(
        Collection $items,
        string $status,
        Collection $validGaps,
        Collection $methodIdsByKey,
        Collection $toolsById,
        Collection $catalogCompetencies,
        Collection $catalogsById,
        ?Collection $planGaps = null,
    ): void {
        foreach ($items as $itemIndex => $item) {
            $activities = collect($item['activities'] ?? [])->values();

            if ($status === 'submitted' && $activities->isEmpty()) {
                throw ValidationException::withMessages([
                    "items.$itemIndex.activities" => 'ต้องมีกิจกรรมพัฒนาอย่างน้อยหนึ่งรายการ',
                ]);
            }

            if ($status === 'submitted' && round((float) $activities->sum('weightPercent'), 2) !== 100.0) {
                throw ValidationException::withMessages([
                    "items.$itemIndex.activities" => $planGaps !== null
                        ? 'น้ำหนักกิจกรรมในแผนต้องรวม 100%'
                        : 'น้ำหนักกิจกรรมของแต่ละสมรรถนะต้องรวม 100%',
                ]);
            }

            // A faculty plan accepts Formal courses linked to any competency it covers.
            $coveredGaps = $planGaps ?? collect([$validGaps[$item['competencyGapId']] ?? null])->filter();
            $competencyIds = $coveredGaps->pluck('competency_id')->map(fn ($id): int => (int) $id)->values();
            $expectedLevels = $coveredGaps->pluck('expected_level')->map(fn ($level): int => (int) $level)->values();

            foreach ($activities as $activityIndex => $activity) {
                $prefix = "items.$itemIndex.activities.$activityIndex";
                $methodKey = $activity['methodKey'] ?? '';
                $focusType = $this->focusTypeForMethodKey($methodKey);
                $toolId = $activity['developmentToolId'] ?? null;
                $tool = $toolId ? $toolsById->get($toolId) : null;
                $catalogId = $activity['learningCatalogId'] ?? null;
                $catalog = $catalogId ? $catalogsById->get($catalogId) : null;

                if ($toolId && $catalogId) {
                    throw ValidationException::withMessages([
                        "$prefix.developmentToolId" => 'หนึ่งกิจกรรมเลือกได้เพียงเครื่องมือหรือหลักสูตรอย่างใดอย่างหนึ่ง',
                    ]);
                }

                if ($methodKey !== '' && (! in_array($methodKey, self::CANONICAL_LEARNING_METHOD_KEYS, true) || ! $methodIdsByKey->has($methodKey))) {
                    throw ValidationException::withMessages([
                        "$prefix.methodKey" => 'ไม่พบประเภทการเรียนรู้ที่เลือก',
                    ]);
                }

                if (in_array($focusType, ['experiential', 'social'], true)) {
                    if ($status === 'submitted' && ! $toolId) {
                        throw ValidationException::withMessages([
                            "$prefix.developmentToolId" => 'กรุณาเลือกเครื่องมือหรือแนวทางการพัฒนา',
                        ]);
                    }
                    if ($toolId && (! $tool || ($tool->focus_type ?? null) !== $focusType)) {
                        throw ValidationException::withMessages([
                            "$prefix.developmentToolId" => 'เครื่องมือพัฒนาไม่ตรงกับประเภทการเรียนรู้',
                        ]);
                    }
                    if ($catalogId) {
                        throw ValidationException::withMessages([
                            "$prefix.learningCatalogId" => 'Learning Catalog ใช้ได้กับ Formal Learning เท่านั้น',
                        ]);
                    }
                }

                if ($focusType === 'other') {
                    if ($toolId || $catalogId) {
                        throw ValidationException::withMessages([
                            "$prefix.methodKey" => 'วิธีพัฒนาอื่นๆ ต้องระบุชื่อเอง ไม่ต้องเลือกเครื่องมือหรือหลักสูตร',
                        ]);
                    }
                    if ($status === 'submitted' && blank($activity['activityName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.activityName" => 'กรุณาระบุวิธีพัฒนาอื่นๆ',
                        ]);
                    }
                }

                if ($focusType === 'formal') {
                    if ($status === 'submitted' && ! $catalogId) {
                        throw ValidationException::withMessages([
                            "$prefix.learningCatalogId" => 'กรุณาเลือกหลักสูตรจาก Learning Catalog',
                        ]);
                    }
                    if ($catalogId && (! $catalog || ($catalogCompetencies[$catalogId] ?? collect())->intersect($competencyIds)->isEmpty())) {
                        throw ValidationException::withMessages([
                            "$prefix.learningCatalogId" => 'หลักสูตรนี้ไม่ได้ผูกกับสมรรถนะที่ต้องพัฒนา',
                        ]);
                    }
                    $catalogExpectedLevels = $this->decodeExpectedLevels($catalog?->expected_levels ?? null);
                    if ($catalogId && $catalogExpectedLevels && $expectedLevels->intersect($catalogExpectedLevels)->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.learningCatalogId" => 'หลักสูตรนี้ไม่รองรับระดับความคาดหวังของผู้ใช้',
                        ]);
                    }
                    if ($toolId) {
                        throw ValidationException::withMessages([
                            "$prefix.developmentToolId" => 'Formal Learning ต้องเลือกจาก Learning Catalog',
                        ]);
                    }
                }

                // Behavior-first plans generate their goal and method details in the UI.
                // Keep all ownership, method, catalog and weight checks above unchanged.
                if (($item['_fillMode'] ?? 'form') === 'quick') {
                    $behaviors = $activity['formDetails']['behaviors'] ?? [];
                    if (! is_array($behaviors)) {
                        throw ValidationException::withMessages(["$prefix.formDetails" => 'รายการพฤติกรรมไม่ถูกต้อง']);
                    }
                    foreach ($behaviors as $behavior) {
                        if (! is_array($behavior)
                            || ! $coveredGaps->contains('id', $behavior['gapId'] ?? null)
                            || blank($behavior['description'] ?? null)) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails" => 'พฤติกรรมที่เลือกต้องอยู่ในสมรรถนะของแผนนี้',
                            ]);
                        }
                    }
                    continue;
                }

                $requiresForm = $focusType === 'formal'
                    || (in_array($focusType, ['experiential', 'social'], true)
                        && ! empty($tool?->form_code));

                if ($status === 'submitted' && $requiresForm && empty($activity['formCode'])) {
                    throw ValidationException::withMessages([
                        "$prefix.formCode" => 'กรุณากรอกรายละเอียดฟอร์มกิจกรรม',
                    ]);
                }

                if ($status === 'submitted' && $requiresForm && empty($activity['formDetails']['_saved'])) {
                    throw ValidationException::withMessages([
                        "$prefix.formDetails" => 'กรุณาบันทึกฟอร์มกิจกรรมก่อนส่งแผน',
                    ]);
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_3_project_assignment') {
                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มงานที่ได้รับมอบหมายอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'assignmentTopic' => 'หัวข้องานโครงการ/งานพิเศษที่ได้รับมอบหมาย',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                            'developmentApproach' => 'วิธีดำเนินการ',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }

                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_4_ojt') {
                    $details = $activity['formDetails']['detail'] ?? [];
                    $trainerType = $details['trainerType'] ?? null;
                    if (! in_array($trainerType, ['ผู้บังคับบัญชา', 'ผู้เชี่ยวชาญ'], true)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.trainerType" => 'กรุณาเลือกประเภทผู้สอนงาน',
                        ]);
                    }
                    if ($trainerType === 'ผู้เชี่ยวชาญ' && blank($details['trainerExpertName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.trainerExpertName" => 'กรุณากรอกชื่อผู้เชี่ยวชาญ',
                        ]);
                    }

                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มหัวข้อฝึกปฏิบัติอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'skillTopic' => 'หัวข้อทักษะ/ประเด็นการฝึกปฏิบัติงาน',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'hours' => 'จำนวนชั่วโมง',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                            'developmentApproach' => 'วิธีการ',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (! is_numeric($row['hours'] ?? null) || (float) $row['hours'] <= 0) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.hours" => 'จำนวนชั่วโมงต้องมากกว่า 0',
                            ]);
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }

                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_5_coaching') {
                    $details = $activity['formDetails']['detail'] ?? [];
                    $coachType = $details['coachType'] ?? null;
                    if (! in_array($coachType, ['ผู้บังคับบัญชา', 'ผู้เชี่ยวชาญ'], true)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.coachType" => 'กรุณาเลือกประเภทผู้สอนงาน',
                        ]);
                    }
                    if ($coachType === 'ผู้เชี่ยวชาญ' && blank($details['coachExpertName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.coachExpertName" => 'กรุณากรอกชื่อผู้เชี่ยวชาญ',
                        ]);
                    }

                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มหัวข้อการสอนงานอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'topic' => 'หัวข้อทักษะ/ประเด็นการสอนงาน',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'sessionCount' => 'จำนวนครั้ง',
                            'sessionDuration' => 'ระยะเวลาต่อครั้ง',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                            'developmentApproach' => 'วิธีดำเนินการ',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        $approaches = collect($row['coachingApproaches'] ?? [])->filter()->unique()->values();
                        if ($approaches->isEmpty() || $approaches->diff(['A', 'B', 'C', 'D'])->isNotEmpty()) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.coachingApproaches" => 'กรุณาเลือกแนวทางการสอนงาน A–D อย่างน้อย 1 ข้อ',
                            ]);
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }

                        if (filter_var($row['sessionCount'] ?? null, FILTER_VALIDATE_INT) === false || (int) $row['sessionCount'] < 1) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.sessionCount" => 'จำนวนครั้งต้องไม่น้อยกว่า 1',
                            ]);
                        }
                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_6_mentoring') {
                    $details = $activity['formDetails']['detail'] ?? [];
                    $mentorType = $details['mentorType'] ?? null;
                    if (! in_array($mentorType, ['ผู้บังคับบัญชา', 'ผู้เชี่ยวชาญ'], true)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.mentorType" => 'กรุณาเลือกประเภทผู้สอนงาน',
                        ]);
                    }
                    if ($mentorType === 'ผู้เชี่ยวชาญ' && blank($details['mentorExpertName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.mentorExpertName" => 'กรุณากรอกชื่อผู้เชี่ยวชาญ',
                        ]);
                    }

                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มหัวข้อที่ต้องการพัฒนาอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'skillTopic' => 'หัวข้อทักษะ/ประเด็นที่ต้องการพัฒนา',
                            'technique' => 'เทคนิค',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'sessionCount' => 'จำนวนครั้ง',
                            'sessionDuration' => 'ระยะเวลาต่อครั้ง',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }

                        if (filter_var($row['sessionCount'] ?? null, FILTER_VALIDATE_INT) === false || (int) $row['sessionCount'] < 1) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.sessionCount" => 'จำนวนครั้งต้องไม่น้อยกว่า 1',
                            ]);
                        }
                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_7_group_activity') {
                    $details = $activity['formDetails']['detail'] ?? [];
                    $facilitatorType = $details['facilitatorType'] ?? null;
                    if (! in_array($facilitatorType, ['ผู้บังคับบัญชา', 'ผู้เชี่ยวชาญ'], true)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.facilitatorType" => 'กรุณาเลือกประเภทผู้อำนวยการ/ผู้นำกิจกรรม',
                        ]);
                    }
                    if ($facilitatorType === 'ผู้เชี่ยวชาญ' && blank($details['facilitatorExpertName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.facilitatorExpertName" => 'กรุณากรอกชื่อผู้เชี่ยวชาญ',
                        ]);
                    }

                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มกิจกรรมอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'learningTopic' => 'หัวข้อทักษะ/ประเด็นที่ต้องการพัฒนา',
                            'technique' => 'เทคนิค',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'assessmentTools' => 'เครื่องมือและเงื่อนไขการประเมิน',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }
                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_8_feedback') {
                    $details = $activity['formDetails']['detail'] ?? [];
                    $providerType = $details['feedbackProviderType'] ?? null;
                    if (! in_array($providerType, ['ผู้บังคับบัญชา', 'ผู้เชี่ยวชาญ'], true)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.feedbackProviderType" => 'กรุณาเลือกประเภทผู้ให้ข้อมูล',
                        ]);
                    }
                    if ($providerType === 'ผู้เชี่ยวชาญ' && blank($details['feedbackExpertName'] ?? null)) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.detail.feedbackExpertName" => 'กรุณากรอกชื่อผู้เชี่ยวชาญ',
                        ]);
                    }

                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มหัวข้อการพัฒนาอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'skillTopic' => 'หัวข้อทักษะ/ประเด็นที่ต้องการพัฒนา',
                            'feedbackSource' => 'แหล่งข้อมูลป้อนกลับ',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'sessionCount' => 'จำนวนครั้ง',
                            'sessionDuration' => 'ระยะเวลาต่อครั้ง',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }

                        if (filter_var($row['sessionCount'] ?? null, FILTER_VALIDATE_INT) === false || (int) $row['sessionCount'] < 1) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.sessionCount" => 'จำนวนครั้งต้องไม่น้อยกว่า 1',
                            ]);
                        }
                    }
                }

                if ($status === 'submitted' && ($activity['formCode'] ?? null) === 'form_9_field_trip') {
                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มรายการศึกษาดูงานอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'skillTopic' => 'หัวข้อทักษะ/ประเด็นที่ต้องการพัฒนา',
                            'learningPlace' => 'สถานที่/แหล่งศึกษาดูงาน',
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'assessmentTools' => 'เครื่องมือและเงื่อนไขการประเมิน',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }
                    }
                }

                if ($status === 'submitted' && $planGaps === null && ($activity['formCode'] ?? null) === 'form_10_training') {
                    $rows = collect($activity['formDetails']['planRows'] ?? [])->values();
                    if ($rows->isEmpty()) {
                        throw ValidationException::withMessages([
                            "$prefix.formDetails.planRows" => 'กรุณาเพิ่มหลักสูตรอบรมอย่างน้อย 1 รายการ',
                        ]);
                    }

                    foreach ($rows as $rowIndex => $row) {
                        foreach ([
                            'developmentStart' => 'วันที่เริ่มต้น',
                            'developmentEnd' => 'วันที่สิ้นสุด',
                            'developmentGoal' => 'เป้าหมายในการพัฒนา',
                        ] as $field => $label) {
                            if (blank($row[$field] ?? null)) {
                                throw ValidationException::withMessages([
                                    "$prefix.formDetails.planRows.$rowIndex.$field" => "กรุณากรอก{$label}",
                                ]);
                            }
                        }

                        if (($row['developmentEnd'] ?? '') < ($row['developmentStart'] ?? '')) {
                            throw ValidationException::withMessages([
                                "$prefix.formDetails.planRows.$rowIndex.developmentEnd" => 'วันที่สิ้นสุดต้องไม่ก่อนวันที่เริ่มต้น',
                            ]);
                        }
                    }
                }
            }
        }
    }

    private function focusTypeForMethodKey(string $methodKey): string
    {
        return match ($methodKey) {
            'experiential-learning' => 'experiential',
            'social-learning' => 'social',
            'formal-learning' => 'formal',
            'other-learning' => 'other',
            default => '',
        };
    }

    private function facultyPlanAnchorGapId(int $roundId, Collection $planGaps, int $requestedGapId): int
    {
        $existingAnchor = (int) DB::table('idp_items')
            ->join('idps', 'idp_items.idp_id', '=', 'idps.id')
            ->where('idps.user_id', auth()->id())
            ->where('idps.assessment_round_id', $roundId)
            ->where('idp_items.behavior_key', FacultyIdpPlanService::BEHAVIOR_KEY)
            ->orderByDesc('idp_items.id')
            ->value('idp_items.competency_gap_id');

        if ($existingAnchor) {
            return $existingAnchor;
        }

        return $planGaps->has($requestedGapId) ? $requestedGapId : (int) $planGaps->keys()->first();
    }

    private function validGapsForCurrentUser(Collection $gapIds): Collection
    {
        if ($gapIds->isEmpty()) {
            return collect();
        }

        return DB::table('competency_gaps')
            ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
            ->where('assessments.user_id', auth()->id())
            ->whereIn('competency_gaps.id', $gapIds)
            ->where('competency_gaps.requires_idp', true)
            ->where('competency_gaps.gap', '<', 0)
            ->whereIn('competency_gaps.status', ['approved', 'dean_approved'])
            ->whereIn('assessments.status', ['approved', 'dean_approved'])
            ->get([
                'competency_gaps.id',
                'competency_gaps.competency_id',
                'competency_gaps.expected_level',
                'assessments.assessment_round_id',
            ])
            ->keyBy('id');
    }

    private function currentUserIdpId(int $roundId): int
    {
        $year = (int) DB::table('assessment_rounds')->where('id', $roundId)->value('year');
        $existing = DB::table('idps')
            ->where('user_id', auth()->id())
            ->where(function ($query) use ($roundId): void {
                $query->where('assessment_round_id', $roundId)
                    ->orWhere(function ($legacy) use ($roundId): void {
                        $legacy->whereNull('assessment_round_id')
                            ->whereExists(function ($linkedAssessment) use ($roundId): void {
                                $linkedAssessment->selectRaw('1')
                                    ->from('idp_items')
                                    ->join('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
                                    ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
                                    ->whereColumn('idp_items.idp_id', 'idps.id')
                                    ->where('assessments.assessment_round_id', $roundId);
                            });
                    });
            })
            ->orderByDesc('id')
            ->value('id');
        if ($existing) {
            return (int) $existing;
        }

        // ON CONFLICT DO NOTHING avoids aborting PostgreSQL's transaction on a unique collision.
        DB::table('idps')->insertOrIgnore([
            'user_id' => auth()->id(),
            'assessment_round_id' => $roundId,
            'year' => $year,
            'status' => 'draft',
            'submitted_at' => null,
            'updated_at' => now(),
            'created_at' => now(),
        ]);
        return (int) DB::table('idps')->where('user_id', auth()->id())->where('assessment_round_id', $roundId)->value('id');
    }

}
