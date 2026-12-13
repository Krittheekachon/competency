<?php

namespace App\Http\Controllers;

use App\Models\Competency;
use App\Models\CompetencyType;
use App\Models\User;
use App\Services\AssessmentRoundReadinessService;
use App\Services\AssessmentLevelEvidenceService;
use App\Services\AssessmentMethodResolver;
use App\Services\CompetencyGapCalculator;
use App\Services\ExpectedLevelResolver;
use App\Services\PositionTitleResolver;
use App\Services\UserOrganizationPresenter;
use App\Services\FacultyAnalyticsService;
use App\Services\FacultyAssessmentPermissionResolver;
use App\Services\FacultyIdpPlanService;
use App\Services\FcSelectionRuleResolver;
use App\Services\ReviewerChainResolver;
use App\Services\ReviewerTemplateResolver;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

class DashboardController extends Controller
{
    private const SELF_ASSESSMENT_ROLE_KEYS = [
        'employee',
        'supervisor',
        'dept_head',
        'division_head',
        'academic_department_head',
        'deputy_dean',
        'assistant_dean',
        'manager_dept',
        'hr',
    ];

    private ?array $competencyLevelsByCompetency = null;

    private array $worklineIdCache = [];

    private array $jobFamilyNameCache = [];

    private array $supportUnitStructureCache = [];

    private array $reviewerChainPayloadCache = [];

    private array $dashboardUserPayloadCache = [];

    private array $assignedCompetenciesCache = [];

    private array $competencyGapsCache = [];

    private array $fcTopicSelectionCache = [];

    private array $currentUserIdpCache = [];

    private array $schemaTableCache = [];

    private array $schemaColumnCache = [];

    private ?int $activeRoundIdCache = null;

    private ?Collection $pendingSsoChangesCache = null;

    private bool $activeRoundIdResolved = false;

    public function __construct(
        private ReviewerChainResolver $reviewerChainResolver,
        private ReviewerTemplateResolver $reviewerTemplateResolver,
        private ExpectedLevelResolver $expectedLevelResolver,
        private FacultyAnalyticsService $facultyAnalyticsService,
        private AssessmentRoundReadinessService $assessmentRoundReadiness,
        private PositionTitleResolver $positionTitles,
        private UserOrganizationPresenter $organizationPresenter,
        private AssessmentMethodResolver $assessmentMethods,
        private FacultyAssessmentPermissionResolver $facultyPermissions,
        private CompetencyGapCalculator $gapCalculator,
        private AssessmentLevelEvidenceService $levelEvidences,
        private FcSelectionRuleResolver $fcSelectionRules,
        private FacultyIdpPlanService $facultyIdpPlans,
    ) {}

    /**
     * จัดการหน้า Dashboard ตาม Role ID
     */
    public function index(Request $request)
    {
        $this->resetRequestCaches();

        $currentUser = auth()->user()->loadMissing('role');
        $role = $this->roleKeyForUser($currentUser);
        if (in_array($role, ['hr', 'admin'], true)) {
            app(\App\Services\AssessmentRoundClosureService::class)->closeExpired();
        }
        if ($role === 'director') {
            return $this->directorDashboard($currentUser);
        }

        $competencyTypes = $role === 'admin'
            ? CompetencyType::orderBy('code')->get()->map(fn (CompetencyType $type) => [
                'id' => $type->id,
                'code' => $type->code,
                'fullName' => $type->full_name,
                'desc' => $type->description,
            ])
            : collect();
        $competencies = in_array($role, ['admin', 'hr'], true)
            ? $this->competencyPayload()
            : collect();
        $users = $this->dashboardUsersForRole($currentUser, $role);
        $facultyAnalytics = in_array($role, ['hr', 'dean'], true)
            ? $this->facultyAnalyticsService->build($request->integer('assessment_round_id') ?: null)
            : null;
        $activeRound = DB::table('assessment_rounds')
            ->where('is_active', true)
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->first(['id', 'name', 'assessment_method', 'assessment_method_version', 'self_assess_start', 'self_assess_end']);
        $activeCycleName = $activeRound?->name ?? 'รอบประเมินปัจจุบัน';
        $today = Carbon::today(config('app.timezone'));
        $selfAssessmentWindow = [
            'status' => ! $activeRound
                ? 'unavailable'
                : (! $activeRound->self_assess_start || ! $activeRound->self_assess_end
                    ? 'unavailable'
                    : ($today->lt(Carbon::parse($activeRound->self_assess_start)->startOfDay())
                        ? 'upcoming'
                        : ($today->gt(Carbon::parse($activeRound->self_assess_end)->startOfDay()) ? 'closed' : 'open'))),
            'startDate' => $activeRound?->self_assess_start,
            'endDate' => $activeRound?->self_assess_end,
        ];
        $learningMethods = $this->canonicalLearningMethods();
        $managerSummary = [
            'totalUsers' => User::count(),
            'evaluatedUsers' => 0,
            'passedUsers' => 0,
            'failedUsers' => 0,
            'trainingNeeds' => 0,
            'pendingAssessmentApprovals' => 0,
            'pendingIdpApprovals' => 0,
            'source' => 'database',
        ];
        $activeRoundId = $this->activeRoundId();
        $approvedIdpActivities = $this->currentUserApprovedIdpActivities($currentUser, null);
        $idpReviewItems = $this->idpReviewItemsForReviewer($currentUser, null);
        $idpProgressReviewItems = $this->idpActivityProgressReviewItems($currentUser);
        $idpReviewModule = $this->idpReviewModuleForReviewer($currentUser);
        $teamIdpAnalytics = null;
        if ($idpReviewModule['enabled'] ?? false) {
            $teamIdpRoundId = $request->integer('assessment_round_id') ?: $activeRoundId;
            $teamUserIds = collect([
                ...$this->reviewerChainResolver->userIdsForReviewer($currentUser, 'assessment'),
                ...$this->reviewerChainResolver->userIdsForReviewer($currentUser, 'idp'),
            ])->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $teamIdpDetails = $this->idpActivityProgressReviewItems(
                $currentUser,
                $teamUserIds,
                $teamIdpRoundId,
            );
            $teamIdpAnalytics = $this->facultyAnalyticsService->build($teamIdpRoundId, $teamUserIds);
            $teamIdpAnalytics['idpDetails'] = $teamIdpDetails;
        }
        if ($facultyAnalytics && isset($facultyAnalytics['round']['id'])) {
            $facultyUserIds = collect($facultyAnalytics['heatmap'] ?? [])
                ->flatMap(fn (array $row): array => $row['faculty']['people'] ?? [])
                ->pluck('userId')
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
            $facultyAnalytics['idpDetails'] = $this->idpActivityProgressReviewItems(
                $currentUser,
                $facultyUserIds,
                (int) $facultyAnalytics['round']['id'],
            );
        }
        $fcTopicApprovalModule = $this->fcTopicApprovalModuleForReviewer($currentUser);
        $reviewRoundId = $this->resolveReviewRoundId($request);
        $reviewRounds = $this->reviewRoundsPayload();
        $assessmentApprovalModule = $this->withDirectorAssessmentApprovals($this->assessmentApprovalModuleForReviewer($currentUser, $reviewRoundId), $currentUser, $reviewRoundId);
        $reviewerTeamUsers = ($assessmentApprovalModule['enabled'] ?? false)
            && ! in_array($role, ['supervisor', 'dept_head', 'division_head', 'academic_department_head', 'deputy_dean', 'assistant_dean'], true)
            ? $this->dashboardUsersForReviewer($currentUser, ['assessment'])
            : null;
        $selfServicePayload = [
            'idpFillMode' => app(\App\Services\IdpFillMode::class)->current(),
            'activeCycleName' => $activeCycleName,
            'reviewRoundId' => $reviewRoundId,
            'reviewRounds' => $reviewRounds,
            'selfAssessmentWindow' => $selfAssessmentWindow,
            'currentUser' => $this->currentUserPayload($currentUser),
            'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
            'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
            'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
            'currentUserIdp' => $this->currentUserIdpPayload($currentUser),
            'facultyIdpReadiness' => in_array($role, self::SELF_ASSESSMENT_ROLE_KEYS, true)
                && $activeRound && $this->facultyIdpPlans->isFacultyRound((int) $activeRound->id)
                ? $this->facultyIdpPlans->readiness((int) $currentUser->id, (int) $activeRound->id) : null,
            'learningMethods' => $learningMethods,
            'hrCatalogItems' => $this->learningCatalogItems(),
            'idpLearningMethods' => $this->idpLearningMethods(),
            'idpReviewItems' => $idpReviewItems,
            'idpReviewModule' => $idpReviewModule,
            'idpProgressReviewItems' => $idpProgressReviewItems,
            'teamIdpAnalytics' => $teamIdpAnalytics,
            'fcTopicApprovalModule' => $fcTopicApprovalModule,
            'assessmentApprovalModule' => $assessmentApprovalModule,
            'reviewRoundId' => $reviewRoundId,
            'reviewRounds' => $reviewRounds,
            'reviewerTeamUsers' => $reviewerTeamUsers,
            'activeAssessmentMethod' => $activeRound ? [
                'method' => $activeRound->assessment_method,
                'version' => (int) $activeRound->assessment_method_version,
                'label' => AssessmentMethodResolver::label($activeRound->assessment_method),
            ] : [
                'method' => AssessmentMethodResolver::STANDARD,
                'version' => 1,
                'label' => AssessmentMethodResolver::label(AssessmentMethodResolver::STANDARD),
            ],
        ];

        $lifecycle = app(\App\Services\CompetencyLifecycleService::class);
        if ($lifecycle->enabled() && in_array($role, ['admin', 'hr'], true)) {
            $selfServicePayload['competencyLifecycle'] = $lifecycle->dashboardPayload($currentUser);
        }
        $parallelNavigation = app(\App\Services\DirectorParallelAssessmentService::class)->navigation($currentUser);
        if ($parallelNavigation) {
            $selfServicePayload['directorParallelNavigation'] = $parallelNavigation;
        }

        return match ($role) {
            'admin' => Inertia::render('Admin/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'organizationChart' => app(\App\Services\OrganizationChartService::class)->payload(),
                'organizationReviewerDefaults' => app(\App\Services\OrganizationReviewerDefaults::class)->payload(),
                'roles' => $this->rolesPayload(),
                'employmentTypes' => $this->employmentTypesPayload(),
                'reviewerChainTemplates' => $this->reviewerTemplateResolver->payload(),
                'competencyTypes' => $competencyTypes,
                'competencies' => $competencies,
                ...$this->adminStructurePayload(),
                'learningMethods' => $learningMethods,
                'hrCatalogItems' => $this->learningCatalogItems(),
                'idpLearningMethods' => $this->idpLearningMethods(),
                'idpDeliveryTypeSettings' => $this->idpDeliveryTypeSettings(),
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
                'assessmentRounds' => $this->assessmentRoundsPayload(),
            ]),
            'supervisor' => Inertia::render('Super/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'roleKey' => 'supervisor',
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'idpReviewItems' => $idpReviewItems,
                'idpProgressReviewItems' => $idpProgressReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'dept_head' => Inertia::render('Super/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'roleKey' => 'dept_head',
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'idpReviewItems' => $idpReviewItems,
                'idpProgressReviewItems' => $idpProgressReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'division_head' => Inertia::render('Super/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'roleKey' => 'division_head',
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'idpReviewItems' => $idpReviewItems,
                'idpProgressReviewItems' => $idpProgressReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'academic_department_head' => Inertia::render('Super/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'roleKey' => 'academic_department_head',
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'idpReviewItems' => $idpReviewItems,
                'idpProgressReviewItems' => $idpProgressReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'deputy_dean', 'assistant_dean' => Inertia::render('Super/Dashboard', [
                ...$selfServicePayload,
                'users' => $users,
                'roleKey' => $role,
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'idpReviewItems' => $idpReviewItems,
                'idpProgressReviewItems' => $idpProgressReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'employee' => Inertia::render('Employee/Dashboard', [
                ...$selfServicePayload,
                'roleKey' => 'employee',
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'currentUserIdp' => $this->currentUserIdpPayload($currentUser),
                'activeCycleName' => $activeCycleName,
            'reviewRoundId' => $reviewRoundId,
            'reviewRounds' => $reviewRounds,
                'learningMethods' => $learningMethods,
                'hrCatalogItems' => $this->learningCatalogItems(),
                'idpLearningMethods' => $this->idpLearningMethods(),
                'idpReviewItems' => $idpReviewItems,
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'hr' => Inertia::render('HR/Dashboard', [
                ...$selfServicePayload,
                'facultyAnalytics' => $facultyAnalytics,
                'hrSummary' => [
                    'totalUsers' => User::count(),
                    'hrUsers' => User::where('role_id', $this->roleIdByKey('hr'))->count(),
                    'employeeUsers' => User::where('role_id', $this->roleIdByKey('employee'))->count(),
                    'source' => 'database',
                ],
                ...$this->hrStructurePayload(),
                'currentUser' => $this->currentUserPayload($currentUser),
                'currentUserCompetencies' => $this->assignedCompetenciesForUser($currentUser),
                'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($currentUser),
                'currentUserCompetencyGaps' => $this->competencyGapsForUser($currentUser),
                'competencies' => $competencies,
                'learningMethods' => $learningMethods,
                'activeCycleName' => $activeCycleName,
            'reviewRoundId' => $reviewRoundId,
            'reviewRounds' => $reviewRounds,
                'assessmentRounds' => $this->assessmentRoundsPayload(),
                'hrCatalogItems' => $this->learningCatalogItems(),
                'currentUserApprovedIdpActivities' => $approvedIdpActivities,
            ]),
            'dean' => Inertia::render('Executive/Dashboard', [
                'idpFillMode' => app(\App\Services\IdpFillMode::class)->current(),
                'facultyAnalytics' => $facultyAnalytics,
                'currentUser' => $this->currentUserPayload($currentUser),
                'fcTopicApprovalModule' => $fcTopicApprovalModule,
                'assessmentApprovalModule' => $assessmentApprovalModule,
                'reviewerTeamUsers' => $reviewerTeamUsers,
                'idpReviewModule' => $idpReviewModule,
                'idpReviewItems' => $idpReviewItems,
                'teamIdpAnalytics' => $teamIdpAnalytics,
                'managerSummary' => $managerSummary,
                'activeCycleName' => $activeCycleName,
            'reviewRoundId' => $reviewRoundId,
            'reviewRounds' => $reviewRounds,
                'departmentRows' => [],
                'problemCompetencyRows' => [],
                'idpProgressRows' => [],
                'idpNoProgressRows' => [],
                'trainingNeedRows' => [],
                'assessmentApprovals' => [],
                'idpApprovals' => [],
                'idpProgressReviewItems' => $idpProgressReviewItems,
            ]),
            default => Inertia::render('Dashboard'),
        };
    }

    private function directorDashboard(User $user)
    {
        $round = DB::table('assessment_rounds')->where('is_active', true)->orderByDesc('id')->first();
        $today = Carbon::today(config('app.timezone'));
        $windowStatus = 'unavailable';
        if ($round?->self_assess_start && $round?->self_assess_end) {
            $windowStatus = $today->lt(Carbon::parse($round->self_assess_start)) ? 'upcoming'
                : ($today->gt(Carbon::parse($round->self_assess_end)->startOfDay()) ? 'closed' : 'open');
        }

        $parallel = app(\App\Services\DirectorParallelAssessmentService::class);
        $parallelNavigation = $parallel->navigation($user);
        $evidenceRequests = $parallel->evidenceRequestsFor($user, (int) ($round?->id ?? 0));
        $approvalModule = $this->withDirectorAssessmentApprovals($this->assessmentApprovalModuleForReviewer($user), $user);

        return Inertia::render('Director/Dashboard', [
            ...(($approvalModule['directorParallel']['enabled'] ?? false) ? ['assessmentApprovalModule' => $approvalModule] : []),
            'directorParallelSelf' => ['items' => collect($parallel->inbox($user)['items'])->where('actorRole', 'director')->values()->all()],
            'directorParallelSubmission' => $parallel->submissionProgress($user, (int) ($round?->id ?? 0)),
            'directorParallelEnabled' => $parallel->configuredFor($user, (int) ($round?->id ?? 0)),
            ...($parallelNavigation ? ['directorParallelNavigation' => $parallelNavigation] : []),
            ...($evidenceRequests ? ['directorParallelEvidenceRequestedIds' => $evidenceRequests] : []),
            'roleKey' => 'director',
            'currentUser' => $this->currentUserPayload($user),
            'currentUserCompetencies' => $this->assignedCompetenciesForUser($user),
            'currentUserFcTopicSelection' => $this->fcTopicSelectionPayloadForUser($user),
            'currentUserCompetencyGaps' => $this->competencyGapsForUser($user),
            'currentUserIdp' => $this->currentUserIdpPayload($user),
            'currentUserApprovedIdpActivities' => $this->currentUserApprovedIdpActivities($user, null),
            'idpFillMode' => app(\App\Services\IdpFillMode::class)->current(),
            'learningMethods' => $this->canonicalLearningMethods(),
            'hrCatalogItems' => $this->learningCatalogItems(),
            'idpLearningMethods' => $this->idpLearningMethods(),
            'facultyIdpReadiness' => $round && $this->facultyIdpPlans->isFacultyRound((int) $round->id)
                ? $this->facultyIdpPlans->readiness((int) $user->id, (int) $round->id) : null,
            'activeCycleName' => $round?->name,
            'activeAssessmentMethod' => $this->assessmentMethods->forActiveRound(),
            'selfAssessmentWindow' => [
                'status' => $windowStatus,
                'startDate' => $round?->self_assess_start,
                'endDate' => $round?->self_assess_end,
            ],
        ]);
    }

    /**
     * Read-only IDP history of the signed-in user across every assessment round.
     * One plan per IDP item (latest item per competency gap), matching the item-level approval flow.
     */
    public function idpHistory(Request $request): JsonResponse
    {
        $user = $request->user();
        $items = DB::table('idp_items')
            ->join('idps', 'idps.id', '=', 'idp_items.idp_id')
            ->where('idps.user_id', $user->id)
            ->select(
                'idp_items.id',
                'idp_items.competency_gap_id',
                'idp_items.status',
                'idp_items.submitted_at',
                'idp_items.approved_at',
                'idp_items.current_review_step',
                'idps.assessment_round_id',
                'idps.year',
            )
            ->orderByDesc('idp_items.id')
            ->get()
            ->unique('competency_gap_id')
            ->values();
        $itemIds = $items->pluck('id');

        $coveredGapIdsByItem = $items->mapWithKeys(fn (object $item): array => [
            (int) $item->id => collect([(int) $item->competency_gap_id]),
        ]);
        if ($this->schemaHasTable('idp_item_competency_gaps')) {
            DB::table('idp_item_competency_gaps')
                ->whereIn('idp_item_id', $itemIds)
                ->get(['idp_item_id', 'competency_gap_id'])
                ->each(function (object $row) use ($coveredGapIdsByItem): void {
                    $coveredGapIdsByItem[(int) $row->idp_item_id]->push((int) $row->competency_gap_id);
                });
        }
        $gapsById = DB::table('competency_gaps')
            ->join('competencies', 'competencies.id', '=', 'competency_gaps.competency_id')
            ->whereIn('competency_gaps.id', $coveredGapIdsByItem->flatten()->unique()->values())
            ->get([
                'competency_gaps.id',
                'competencies.name',
                'competency_gaps.actual_level',
                'competency_gaps.expected_level',
            ])
            ->keyBy('id');

        $activityColumns = [
            'idp_activities.id',
            'idp_activities.idp_item_id',
            'idp_activities.activity_name',
            'idp_activities.description',
            'idp_activities.weight_percent',
            'idp_activities.start_date',
            'idp_activities.end_date',
            'learning_method_types.key as method_key',
            'learning_method_types.label as method_label',
        ];
        foreach (['form_code', 'form_details'] as $column) {
            if ($this->schemaHasColumn('idp_activities', $column)) {
                $activityColumns[] = 'idp_activities.'.$column;
            }
        }
        $activitiesByItem = DB::table('idp_activities')
            ->leftJoin('learning_method_types', 'idp_activities.method_type_id', '=', 'learning_method_types.id')
            ->whereIn('idp_activities.idp_item_id', $itemIds)
            ->orderBy('idp_activities.id')
            ->get($activityColumns)
            ->groupBy('idp_item_id');

        $reviewsByItem = DB::table('idp_item_reviews')
            ->join('users', 'users.id', '=', 'idp_item_reviews.reviewer_id')
            ->whereIn('idp_item_reviews.idp_item_id', $itemIds)
            ->orderBy('idp_item_reviews.decided_at')
            ->orderBy('idp_item_reviews.id')
            ->get([
                'idp_item_reviews.idp_item_id',
                'idp_item_reviews.review_step',
                'idp_item_reviews.decision',
                'idp_item_reviews.comment',
                'idp_item_reviews.decided_at',
                'users.title as reviewer_title',
                'users.name as reviewer_name',
            ])
            ->groupBy('idp_item_id');

        $idpChain = collect($this->reviewerChainPayloadForUser($user, 'idp'))->keyBy('step');
        $fillMode = app(\App\Services\IdpFillMode::class);

        $plans = $items->map(function (object $item) use ($coveredGapIdsByItem, $gapsById, $activitiesByItem, $reviewsByItem, $idpChain, $fillMode): array {
            $activities = collect($activitiesByItem->get($item->id, []))->map(fn (object $activity): array => [
                'id' => (int) $activity->id,
                'name' => $activity->activity_name ?? '',
                'description' => $activity->description ?? '',
                'methodKey' => $activity->method_key ?? '',
                'methodLabel' => $activity->method_label ?? '',
                'formCode' => $activity->form_code ?? '',
                'formDetails' => $this->decodeJsonObject($activity->form_details ?? null),
                'startDate' => $activity->start_date,
                'endDate' => $activity->end_date,
                'weightPercent' => $activity->weight_percent === null ? null : (float) $activity->weight_percent,
            ])->values();
            $status = (string) ($item->status ?? 'draft');
            $step = $item->current_review_step ? (int) $item->current_review_step : null;
            $isPending = ! in_array($status, ['draft', 'approved', 'revision_required'], true);
            $pendingReviewer = $isPending && $step ? $idpChain->get($step) : null;

            return [
                'id' => (int) $item->id,
                'roundId' => $item->assessment_round_id ? (string) $item->assessment_round_id : 'none',
                'year' => $item->year ? (int) $item->year : null,
                'status' => $status,
                'submittedAt' => $item->submitted_at,
                'approvedAt' => $item->approved_at,
                'fillMode' => $fillMode->fromActivities($activities) ?? 'form',
                'gaps' => $coveredGapIdsByItem[(int) $item->id]->unique()->map(function (int $gapId) use ($gapsById): ?array {
                    $gap = $gapsById->get($gapId);

                    return $gap ? [
                        'id' => (int) $gap->id,
                        'name' => $gap->name,
                        'actualLevel' => $gap->actual_level === null ? null : (float) $gap->actual_level,
                        'expectedLevel' => $gap->expected_level === null ? null : (float) $gap->expected_level,
                    ] : null;
                })->filter()->values()->all(),
                'activities' => $activities->all(),
                'reviews' => collect($reviewsByItem->get($item->id, []))->map(fn (object $review): array => [
                    'step' => (int) $review->review_step,
                    'reviewerName' => trim(($review->reviewer_title ?: '').$review->reviewer_name),
                    'decision' => $review->decision,
                    'comment' => $review->comment ?? '',
                    'decidedAt' => $review->decided_at,
                ])->values()->all(),
                'pendingReviewer' => $isPending ? [
                    'step' => $step,
                    'name' => $pendingReviewer['name'] ?? ($step ? 'ผู้อนุมัติลำดับ '.$step : 'ผู้อนุมัติ'),
                ] : null,
            ];
        })->values();

        return response()->json([
            'periods' => $this->historyPeriodsForUser($user, $plans->pluck('roundId')),
            'plans' => $plans->all(),
        ]);
    }

    /**
     * Rounds the signed-in user can look back on, newest first. Results for the current round
     * stay on the dashboard props; other rounds load through evaluationHistory().
     */
    public function evaluationHistoryPeriods(Request $request): JsonResponse
    {
        return response()->json([
            'periods' => $this->historyPeriodsForUser($request->user()),
        ]);
    }

    public function evaluationHistory(Request $request, int $round): JsonResponse
    {
        abort_unless(DB::table('assessment_rounds')->where('id', $round)->exists(), 404);

        return response()->json([
            'rows' => $this->competencyGapsForUser($request->user(), $round),
        ]);
    }

    private function historyPeriodsForUser(User $user, ?Collection $extraRoundIds = null): array
    {
        $currentRoundId = $this->currentRoundId();
        $roundIds = DB::table('assessments')->where('user_id', $user->id)
            ->whereNotNull('assessment_round_id')->distinct()->pluck('assessment_round_id')
            ->merge(DB::table('idps')->where('user_id', $user->id)
                ->whereNotNull('assessment_round_id')->distinct()->pluck('assessment_round_id'))
            ->when($currentRoundId, fn (Collection $ids) => $ids->push($currentRoundId))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();

        $periods = DB::table('assessment_rounds')
            ->whereIn('id', $roundIds)
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get(['id', 'name', 'year', 'self_assess_start', 'self_assess_end', 'supervisor_assess_end'])
            ->map(fn (object $round): array => [
                'id' => (string) $round->id,
                'label' => $round->name ?: 'รอบปี '.$round->year,
                'year' => $round->year ? (int) $round->year : null,
                'startDate' => $round->self_assess_start,
                'endDate' => $round->supervisor_assess_end ?? $round->self_assess_end,
                'current' => (int) $round->id === $currentRoundId,
            ])
            ->values();

        if ($extraRoundIds?->contains('none')) {
            $periods->push(['id' => 'none', 'label' => 'ไม่ระบุรอบ', 'year' => null, 'startDate' => null, 'endDate' => null, 'current' => false]);
        }

        return $periods->all();
    }

    private function canonicalLearningMethods(): array
    {
        return [
            [
                'key' => 'experiential-learning',
                'label' => 'Experiential Learning',
                'desc' => 'การเรียนรู้ผ่านประสบการณ์จากการทำงานจริง เช่น OJT โครงการพิเศษ หรือ Job Rotation',
            ],
            [
                'key' => 'social-learning',
                'label' => 'Social Learning',
                'desc' => 'การเรียนรู้ผ่านบุคคลอื่น การปฏิสัมพันธ์ แลกเปลี่ยนความคิดเห็น ประสบการณ์ร่วมกัน หรือการมีผู้คอยให้คำแนะนำ',
            ],
            [
                'key' => 'formal-learning',
                'label' => 'Formal Learning',
                'desc' => 'การเรียนรู้อย่างเป็นทางการ มีแบบแผน หรือการเรียนในห้องเรียน',
            ],
        ];
    }

    private function resetRequestCaches(): void
    {
        $this->competencyLevelsByCompetency = null;
        $this->worklineIdCache = [];
        $this->jobFamilyNameCache = [];
        $this->supportUnitStructureCache = [];
        $this->reviewerChainPayloadCache = [];
        $this->dashboardUserPayloadCache = [];
        $this->assignedCompetenciesCache = [];
        $this->competencyGapsCache = [];
        $this->fcTopicSelectionCache = [];
        $this->currentUserIdpCache = [];
        $this->schemaTableCache = [];
        $this->schemaColumnCache = [];
        $this->activeRoundIdCache = null;
        $this->activeRoundIdResolved = false;
        $this->pendingSsoChangesCache = null;
        $this->expectedLevelResolver->resetRequestCache();
    }

    private function assessmentRoundsPayload(): array
    {
        $eligibleUserCount = DB::table('users')
            ->join('roles', 'users.role_id', '=', 'roles.id')
            ->where('users.is_active', true)
            ->whereIn('roles.key', self::SELF_ASSESSMENT_ROLE_KEYS)
            ->count('users.id');

        $submittedUsersByRound = DB::table('assessments')
            ->join('users', 'assessments.user_id', '=', 'users.id')
            ->join('roles', 'users.role_id', '=', 'roles.id')
            ->where('users.is_active', true)
            ->whereIn('roles.key', self::SELF_ASSESSMENT_ROLE_KEYS)
            ->whereNotNull('assessments.self_submitted_at')
            ->select([
                'assessments.assessment_round_id',
                DB::raw('COUNT(DISTINCT assessments.user_id) as submitted_user_count'),
            ])
            ->groupBy('assessments.assessment_round_id');

        return DB::table('assessment_rounds')
            ->leftJoinSub($submittedUsersByRound, 'submitted_users', function ($join): void {
                $join->on('assessment_rounds.id', '=', 'submitted_users.assessment_round_id');
            })
            ->select([
                'assessment_rounds.id',
                'assessment_rounds.name',
                'assessment_rounds.year',
                'assessment_rounds.assessment_method',
                'assessment_rounds.assessment_method_version',
                'assessment_rounds.topic_assignment_mode',
                'assessment_rounds.competency_assignment_mode',
                'assessment_rounds.idp_fill_mode',
                'assessment_rounds.expected_level_mode',
                'assessment_rounds.expected_level_fixed',
                'assessment_rounds.self_assess_start',
                'assessment_rounds.self_assess_end',
                'assessment_rounds.supervisor_assess_end',
                'assessment_rounds.is_active',
                'assessment_rounds.closed_at',
                DB::raw('COALESCE(submitted_users.submitted_user_count, 0) as submitted_user_count'),
            ])
            ->orderByDesc('assessment_rounds.is_active')
            ->orderByDesc('assessment_rounds.year')
            ->orderByDesc('assessment_rounds.id')
            ->get()
            ->map(fn (object $round): array => [
                'id' => (int) $round->id,
                'name' => $round->name,
                'year' => (int) $round->year,
                'assessmentMethod' => $round->assessment_method,
                'assessmentMethodVersion' => (int) $round->assessment_method_version,
                'topicAssignmentMode' => $round->topic_assignment_mode,
                'topicAssignmentLocked' => $this->fcSelectionRules->topicAssignmentLocked((int) $round->id),
                'competencyAssignmentMode' => $round->competency_assignment_mode ?? 'position',
                'idpFillMode' => $round->idp_fill_mode ?? 'form',
                'competencyAssignmentLocked' => $round->self_assess_start !== null
                    && now()->startOfDay()->greaterThanOrEqualTo(\Carbon\Carbon::parse($round->self_assess_start)->startOfDay()),
                'assessmentMethodLabel' => AssessmentMethodResolver::label($round->assessment_method),
                'expectedLevelMode' => $round->expected_level_mode,
                'expectedLevelFixed' => $round->expected_level_fixed === null ? null : (int) $round->expected_level_fixed,
                'managementLevelWarnings' => app(\App\Services\ManagementExpectedLevelPolicy::class)->missingLevelsForRound((int) $round->id),
                'expectedLevelLocked' => DB::table('competency_gaps')
                    ->join('assessments', 'assessments.id', '=', 'competency_gaps.assessment_id')
                    ->where('assessments.assessment_round_id', $round->id)
                    ->exists(),
                'selfAssessStart' => $round->self_assess_start,
                'selfAssessEnd' => $round->self_assess_end,
                'supervisorAssessEnd' => $round->supervisor_assess_end,
                'isActive' => (bool) $round->is_active,
                'isClosed' => $round->closed_at !== null,
                'submittedUserCount' => (int) $round->submitted_user_count,
                'assessmentMethodLocked' => (int) $round->submitted_user_count > 0,
                'eligibleUserCount' => (int) $eligibleUserCount,
                'readiness' => $this->assessmentRoundReadiness->check((int) $round->id),
            ])
            ->all();
    }

    private function normalizeRoleKey(string $roleKey): string
    {
        return match ($roleKey) {
            'manager' => 'dean',
            'manager_dept' => 'dept_head',
            default => $roleKey,
        };
    }

    private function dashboardUserPayload(User $user): array
    {
        $cacheKey = (int) $user->id;

        if (array_key_exists($cacheKey, $this->dashboardUserPayloadCache)) {
            return $this->dashboardUserPayloadCache[$cacheKey];
        }

        $department = $this->currentDepartmentForUser($user);
        $organization = $this->organizationPresenter->canonicalOrUnassignedForUser($user);
        $approvalOrganization = $organization['display'];
        $roleKey = $this->roleKeyForUser($user);
        $assignedCompetencies = $this->assignedCompetenciesForUser($user);
        $competencyGaps = $this->competencyGapsForUser($user);
        $evalStatus = $this->evaluationStatusFromGaps($competencyGaps);
        $reviewerSteps = $this->reviewerChainPayloadForUser($user);
        $idpReviewerSteps = $this->reviewerChainPayloadForUser($user, 'idp');
        $structureIssues = $roleKey === 'admin'
            ? []
            : [
                ...$this->structureIssuesForUser($user, $department),
                ...$this->reportingLineIssuesForUser($user),
            ];
        $ssoReview = $this->pendingSsoChangeForUser($user);
        $readiness = $this->readinessStatusForUser(
            $user,
            $roleKey,
            $structureIssues,
            $assignedCompetencies,
            $reviewerSteps,
            $ssoReview,
        );

        return $this->dashboardUserPayloadCache[$cacheKey] = [
            'db_id' => $user->id,
            'sso' => $user->sso ?: (string) $user->id,
            't' => $user->title ?: '',
            'n' => $user->name,
            'fn' => $user->first_name_th ?: $user->name,
            'ln' => $user->last_name_th ?: '',
            'fe' => $user->first_name_en ?: '',
            'le' => $user->last_name_en ?: '',
            'em' => $user->email,
            'username' => $user->username ?: '',
            'ph' => $user->phone ?: '',
            'w' => $user->workline ?: '',
            'd' => $department,
            'organization' => $organization,
            'approvalOrg' => $approvalOrganization,
            'p' => $user->position ?: '',
            'l' => $user->level ?: '',
            'position_id' => $user->position_id,
            'position_title_id' => $this->positionTitles->forUser($user),
            'level_id' => $user->level_id,
            'employmentTypeId' => $user->employment_type_id ? (int) $user->employment_type_id : null,
            'employmentTypeName' => $user->employment_type_id
                ? DB::table('employment_types')->where('id', $user->employment_type_id)->value('name_th')
                : null,
            'r' => $roleKey,
            'reviewer_template_id' => $user->reviewer_template_id,
            'idp_reviewer_template_id' => $user->idp_reviewer_template_id ?? null,
            'displayOrganization' => $approvalOrganization,
            'sup' => $reviewerSteps[0]['name'] ?? '',
            'evaluator2' => $reviewerSteps[1]['name'] ?? '',
            'evaluator3' => $reviewerSteps[2]['name'] ?? '',
            'reviewerSteps' => $reviewerSteps,
            'idpReviewerSteps' => $idpReviewerSteps,
            'supervisorChain' => $reviewerSteps,
            'assignedCompetencies' => $assignedCompetencies,
            'competencyGaps' => $competencyGaps,
            'fcTopicSelection' => $this->fcTopicSelectionPayloadForUser($user),
            'gaps' => collect($competencyGaps)
                ->filter(fn (array $gap): bool => (float) ($gap['gap'] ?? 0) < 0)
                ->pluck('n')
                ->values()
                ->all(),
            'evalStatus' => $evalStatus,
            'act' => (bool) $user->is_active,
            'structureStatus' => $structureIssues === [] ? 'ok' : 'invalid',
            'structureIssues' => $structureIssues,
            'readiness' => $readiness,
            'ssoProfile' => [
                'workline' => $user->sso_workline,
                'worklineType' => $user->sso_workline_type,
                'facultyName' => $user->sso_faculty_name,
                'positionName' => $user->sso_position_name,
                'positionTypeName' => $user->sso_position_type_name,
                'levelId' => $user->sso_level_id,
                'levelName' => $user->sso_level_name,
                'personStatus' => $user->sso_person_status,
                'syncedAt' => $user->sso_profile_synced_at?->toIso8601String(),
            ],
            'ssoReview' => $ssoReview,
        ];
    }

    private function readinessStatusForUser(
        User $user,
        string $roleKey,
        array $structureIssues,
        array $assignedCompetencies,
        array $reviewerSteps,
        ?array $ssoReview,
    ): array {
        if ($ssoReview) {
            return ['key' => 'sso_changed', 'label' => 'ข้อมูล SSO เปลี่ยนจากที่จัดไว้'];
        }

        return app(\App\Services\AssessmentReadinessService::class)->status(
            app(\App\Services\AssessmentReadinessService::class)->organizationReady($user),
            $ssoReview !== null,
            $assignedCompetencies,
            $reviewerSteps,
            $roleKey !== 'admin',
        );
    }

    private function pendingSsoChangeForUser(User $user): ?array
    {
        if (! Schema::hasTable('sso_profile_changes')) {
            return null;
        }

        $this->pendingSsoChangesCache ??= DB::table('sso_profile_changes')
            ->whereIn('status', ['pending', 'restructure'])
            ->orderByDesc('id')
            ->get()
            ->unique('user_id')
            ->keyBy('user_id');

        $change = $this->pendingSsoChangesCache->get($user->id);
        if (! $change) {
            return null;
        }

        return [
            'id' => (int) $change->id,
            'status' => $change->status,
            'incoming' => json_decode((string) $change->incoming_profile, true) ?: [],
            'previous' => $change->previous_profile
                ? (json_decode((string) $change->previous_profile, true) ?: [])
                : null,
            'createdAt' => $change->created_at,
        ];
    }

    private function currentUserPayload(User $user): array
    {
        $payload = $this->dashboardUserPayload($user);

        unset(
            $payload['assignedCompetencies'],
            $payload['competencyGaps'],
            $payload['fcTopicSelection'],
        );

        return $payload;
    }

    private function dashboardUsersForRole(User $currentUser, string $role): Collection
    {
        if ($role === 'admin') {
            $users = User::with('role')
                ->orderByDesc('id')
                ->get();
            $this->warmReviewerChainPayloads($users);

            return $users->map(fn (User $user): array => $this->dashboardUserPayload($user));
        }

        if (! in_array($role, ['supervisor', 'dept_head', 'division_head', 'academic_department_head', 'deputy_dean', 'assistant_dean'], true)) {
            return collect();
        }

        return $this->dashboardUsersForReviewer($currentUser, ['assessment', 'idp']);
    }

    private function dashboardUsersForReviewer(User $currentUser, array $chainTypes): Collection
    {
        $visibleUserIds = collect([$currentUser->id]);
        foreach ($chainTypes as $chainType) {
            $visibleUserIds = $visibleUserIds->merge(
                $this->reviewerChainResolver->userIdsForReviewer($currentUser, $chainType)
            );
        }
        $visibleUserIds = $visibleUserIds->map(fn ($id): int => (int) $id)->unique()->values();

        $users = User::with('role')
            ->whereIn('id', $visibleUserIds)
            ->where(function ($query) use ($currentUser): void {
                $query->where('is_active', true)->orWhere('id', $currentUser->id);
            })
            ->orderByDesc('id')
            ->get();
        $this->warmReviewerChainPayloads($users);

        return $users->map(function (User $user): array {
                $payload = $this->dashboardUserPayload($user);
                unset(
                    $payload['em'],
                    $payload['username'],
                    $payload['ph'],
                    $payload['reviewer_template_id'],
                    $payload['idp_reviewer_template_id'],
                );

                return $payload;
            });
    }

    private function evaluationStatusFromGaps(array $competencyGaps): string
    {
        if ($competencyGaps === []) {
            return 'draft';
        }

        $statuses = collect($competencyGaps)
            ->pluck('status')
            ->filter()
            ->values();

        if ($statuses->contains('revision_required')) {
            return 'revision_required';
        }

        if ($statuses->contains('self_submitted')) {
            return 'self_submitted';
        }

        if ($statuses->contains('unit_evaluated')) {
            return 'unit_evaluated';
        }

        if ($statuses->contains('dept_evaluated')) {
            return 'dept_evaluated';
        }

        $dynamicReviewStatus = $statuses->first(
            fn (string $status): bool => str_starts_with($status, 'review_step_')
        );

        if ($dynamicReviewStatus) {
            return $dynamicReviewStatus;
        }

        if ($statuses->contains('approved') || $statuses->contains('dean_approved')) {
            return 'approved';
        }

        return 'draft';
    }

    private function displayNameForUser(?User $user): string
    {
        if (! $user) {
            return '';
        }

        return trim(($user->title ?: '').$user->name);
    }

    private function supervisorChainForUser(User $user): array
    {
        return $this->reviewerChainPayloadForUser($user);
    }

    private function reviewerChainPayloadForUser(User $user, string $chainType = 'assessment'): array
    {
        if ($chainType === 'idp' && $user->hasRole('director')) {
            $idpParallel = app(\App\Services\DirectorParallelIdpService::class);
            if ($idpParallel->configured($user)) return $idpParallel->steps($user);
        }
        $parallel = app(\App\Services\DirectorParallelAssessmentService::class);
        $assessmentRoundId = (int) ($user->assessment_round_id ?? 0) ?: (int) $this->activeRoundId();
        if ($chainType === 'assessment' && $parallel->configuredFor($user, $assessmentRoundId)) {
            return $parallel->configuredReviewerSteps($user, $assessmentRoundId);
        }
        $roundId = (int) ($user->assessment_round_id ?? 0) ?: 'current';
        $cacheKey = $user->id.':'.$chainType.':'.$roundId;

        if (array_key_exists($cacheKey, $this->reviewerChainPayloadCache)) {
            return $this->reviewerChainPayloadCache[$cacheKey];
        }

        return $this->reviewerChainPayloadCache[$cacheKey]
            = $this->reviewerChainResolver->payloadForUser($user, $chainType);
    }

    private function warmReviewerChainPayloads(Collection $users): void
    {
        foreach (['assessment', 'idp'] as $chainType) {
            foreach ($this->reviewerChainResolver->payloadsForUsers($users, $chainType) as $userId => $payload) {
                $this->reviewerChainPayloadCache[$userId.':'.$chainType.':current'] = $payload;
            }
        }
    }

    private function decodeJsonObject(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (! is_string($value) || $value === '') {
            return [];
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function isoUtcTimestamp(mixed $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        return Carbon::parse((string) $value, 'UTC')->utc()->toISOString();
    }

    private function currentDepartmentForUser(User $user): string
    {
        if ($this->usesSupportUnitStructure($user)) {
            $supportDepartment = DB::table('positions')
                ->join('support_units', 'positions.support_unit_id', '=', 'support_units.id')
                ->join('support_works', 'support_units.support_work_id', '=', 'support_works.id')
                ->join('support_departments', 'support_works.support_department_id', '=', 'support_departments.id')
                ->where('positions.id', $user->position_id)
                ->select('support_departments.name as department_name', 'support_works.name as work_name', 'support_units.name as unit_name')
                ->first();

            if ($supportDepartment) {
                return implode(' > ', [
                    $supportDepartment->department_name,
                    $supportDepartment->work_name,
                    $supportDepartment->unit_name,
                ]);
            }
        }

        if ($this->hasStoredSupportHierarchy($user)) {
            return $user->department ?: '';
        }

        $currentJobFamily = $this->currentJobFamilyNameForUser($user);

        if (! $currentJobFamily) {
            return $user->department ?: '';
        }

        $suffix = $this->departmentSuffix($user->department ?: '');

        return $currentJobFamily.$suffix;
    }

    private function currentJobFamilyNameForUser(User $user): ?string
    {
        $cacheKey = $user->position_id
            ? 'position:'.$user->position_id
            : 'structure:'.implode('|', [$user->workline, $user->position]);

        if (array_key_exists($cacheKey, $this->jobFamilyNameCache)) {
            return $this->jobFamilyNameCache[$cacheKey];
        }

        if ($user->position_id) {
            return $this->jobFamilyNameCache[$cacheKey] = DB::table('positions')
                ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
                ->where('positions.id', $user->position_id)
                ->value('job_families.name');
        }

        if (! $user->workline || ! $user->position) {
            return $this->jobFamilyNameCache[$cacheKey] = null;
        }

        $matches = DB::table('positions')
            ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
            ->join('worklines', 'job_families.workline_id', '=', 'worklines.id')
            ->where('worklines.name', $user->workline)
            ->where('positions.name', $user->position)
            ->pluck('job_families.name')
            ->unique()
            ->values();

        return $this->jobFamilyNameCache[$cacheKey] = $matches->count() === 1
            ? $matches->first()
            : null;
    }

    private function departmentSuffix(string $department): string
    {
        $parts = explode(' > ', $department, 2);

        return isset($parts[1]) ? ' > '.$parts[1] : '';
    }

    private function structureIssuesForUser(User $user, string $department): array
    {
        if ($user->hasRole('director')) {
            return app(\App\Services\DirectorAssessmentAccess::class)->organizationReady($user)
                ? [] : ['กรุณาตรวจตำแหน่งของ ผอ. และระดับที่รอบนี้กำหนด โดยไม่ระบุสังกัด'];
        }
        $issues = [];
        $roleKey = $this->roleKeyForUser($user);

        if ($roleKey === 'dean') {
            return $issues;
        }

        if (! $user->workline) {
            $issues[] = 'ยังไม่ได้กำหนดสายงาน';

            return $issues;
        }

        $worklineId = DB::table('worklines')->where('name', $user->workline)->value('id');
        if (! $worklineId) {
            $issues[] = 'สายงานนี้ไม่มีในโครงสร้างปัจจุบัน';

            return $issues;
        }

        if (in_array($roleKey, ['deputy_dean', 'assistant_dean'], true)
            && app(\App\Services\SsoWorklineNormalizer::class)->structureType($user->workline) === 'management') {
            if (! DB::table('position_titles')->where('id', $user->position_title_id)->where('workline_id', $worklineId)->exists()) {
                $issues[] = 'กรุณาเลือกตำแหน่งจากทะเบียนของสายบริหาร';
            }
            if (! app(\App\Services\ManagementExpectedLevelPolicy::class)->allowsMissingLevel($user)
                && (! $user->level || ! DB::table('levels')->where('workline_id', $worklineId)->where('name', $user->level)->exists())) {
                $issues[] = 'ยังไม่ได้กำหนดระดับตำแหน่งในสายบริหาร';
            }
            return $issues;
        }

        if ($this->usesSupportUnitStructure($user) || $this->isSupportDepartmentPath($user, $department) || $this->hasStoredSupportHierarchy($user)) {
            return $this->supportStructureIssuesForUser($user, (int) $worklineId, $department);
        }

        $jobFamilyName = $this->jobFamilyNameFromDepartment($department);
        $jobFamilyId = $jobFamilyName
            ? DB::table('job_families')
                ->where('workline_id', $worklineId)
                ->where('name', $jobFamilyName)
                ->value('id')
            : null;

        if (! $jobFamilyId) {
            $issues[] = 'กลุ่มงานนี้ไม่มีในโครงสร้างปัจจุบัน';
        }

        if ($user->position) {
            $positionExists = $jobFamilyId
                ? DB::table('positions')
                    ->where('job_family_id', $jobFamilyId)
                    ->where('name', $user->position)
                    ->exists()
                : false;
            $usesJobFamilyAsPosition = $roleKey === 'dean'
                && $jobFamilyName !== ''
                && $user->position === $jobFamilyName;

            if (! $positionExists && ! $usesJobFamilyAsPosition) {
                $issues[] = 'ตำแหน่งนี้ไม่มีในกลุ่มงานปัจจุบัน';
            }
        } else {
            $issues[] = 'ยังไม่ได้กำหนดตำแหน่ง';
        }

        if ($user->level) {
            $levelExists = DB::table('levels')
                ->where('workline_id', $worklineId)
                ->where('name', $user->level)
                ->whereNull('job_family_id')
                ->exists();

            if (! $levelExists) {
                $issues[] = 'ระดับตำแหน่งนี้ไม่มีในโครงสร้างปัจจุบัน';
            }
        } elseif (! app(\App\Services\ManagementExpectedLevelPolicy::class)->allowsMissingLevel($user)) {
            $issues[] = 'ยังไม่ได้กำหนดระดับตำแหน่ง';
        }

        return $issues;
    }

    private function supportStructureIssuesForUser(User $user, int $worklineId, string $department): array
    {
        $issues = [];
        // ฝ่าย > งาน > หน่วย for everyone; ฝ่าย > งาน for a head of งาน.
        $resolver = app(\App\Services\SupportUnitResolver::class);
        $isPlaced = $resolver->isPlaced($department, $user->role?->key);
        $supportUnitId = $isPlaced ? ($resolver->fromDepartmentPath($department)['unitId'] ?? null) : null;

        if (! $isPlaced) {
            $issues[] = 'ฝ่าย งาน หรือหน่วยนี้ไม่มีในโครงสร้างสายสนับสนุนปัจจุบัน';
        }

        if (! $user->position) {
            $issues[] = 'ยังไม่ได้กำหนดตำแหน่ง';
        } else {
            $globalPositionExists = DB::table('positions')
                ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
                ->where('job_families.workline_id', $worklineId)
                ->whereNull('positions.support_unit_id')
                ->where('positions.name', $user->position)
                ->when($user->position_id, fn ($query) => $query->where('positions.id', $user->position_id))
                ->exists();
            $workName = $isPlaced ? ($resolver->fromDepartmentPath($department)['workName'] ?? null) : null;
            $unitPositionExists = $isPlaced && DB::table('positions')
                ->join('support_units', 'positions.support_unit_id', '=', 'support_units.id')
                ->join('support_works', 'support_units.support_work_id', '=', 'support_works.id')
                ->when($supportUnitId, fn ($query) => $query->where('support_units.id', $supportUnitId), fn ($query) => $query->where('support_works.name', $workName))
                ->where('positions.name', $user->position)
                ->when($user->position_id, fn ($query) => $query->where('positions.id', $user->position_id))
                ->exists();

            if (! $globalPositionExists && ! $unitPositionExists) {
                $issues[] = 'ตำแหน่งนี้ไม่มีในหน่วยงานสายสนับสนุนปัจจุบัน';
            }
        }

        if (! $user->level) {
            $issues[] = 'ยังไม่ได้กำหนดระดับตำแหน่ง';
        } else {
            $levelExists = DB::table('levels')
                ->where('workline_id', $worklineId)
                ->where('name', $user->level)
                ->whereNull('job_family_id')
                ->exists();

            if (! $levelExists) {
                $issues[] = 'ระดับตำแหน่งนี้ไม่มีในโครงสร้างปัจจุบัน';
            }
        }

        return $issues;
    }

    private function usesSupportUnitStructure(User $user): bool
    {
        if (! in_array($user->workline, ['สายสนับสนุน', 'สายงานสนับสนุน'], true) || ! $user->position_id) {
            return false;
        }

        $cacheKey = (int) $user->position_id;
        if (array_key_exists($cacheKey, $this->supportUnitStructureCache)) {
            return $this->supportUnitStructureCache[$cacheKey];
        }

        return $this->supportUnitStructureCache[$cacheKey] = DB::table('positions')
            ->where('id', $user->position_id)
            ->whereNotNull('support_unit_id')
            ->exists();
    }

    private function hasStoredSupportHierarchy(User $user): bool
    {
        if (! in_array($user->workline, ['สายสนับสนุน', 'สายงานสนับสนุน'], true) || blank($user->department)) {
            return false;
        }

        $parts = array_values(array_filter(array_map('trim', explode(' > ', $user->department))));
        if ($parts === []) {
            return false;
        }

        return DB::table('support_departments')->where('name', $parts[0])->exists();
    }

    private function isSupportDepartmentPath(User $user, string $department): bool
    {
        return in_array($user->workline, ['สายสนับสนุน', 'สายงานสนับสนุน'], true)
            && count(array_filter(array_map('trim', explode(' > ', $department)))) === 3;
    }

    private function jobFamilyNameFromDepartment(string $department): string
    {
        return trim(explode(' > ', $department)[0] ?? '');
    }

    private function reportingLineIssuesForUser(User $user): array
    {
        $roleKey = $this->roleKeyForUser($user);

        if (in_array($roleKey, ['admin', 'dean'], true)) {
            return [];
        }

        $issues = [];

        if ($this->reviewerChainPayloadForUser($user, 'assessment') === []) {
            $issues[] = 'ยังไม่ได้กำหนดลำดับการประเมิน';
        }

        if ($this->reviewerChainPayloadForUser($user, 'idp') === []) {
            $issues[] = 'ยังไม่ได้กำหนดลำดับ IDP';
        }

        return $issues;
    }

    private function evaluatorRoleIssuesForUser(User $user): array
    {
        return [];
    }

    private function adminStructurePayload(): array
    {
        $jobFamilies = DB::table('job_families')
            ->leftJoin('worklines', 'job_families.workline_id', '=', 'worklines.id')
            ->select('job_families.id', 'job_families.name', 'worklines.name as workline_name')
            ->orderBy('worklines.name')
            ->orderBy('job_families.name')
            ->get();

        $positionsByFamily = DB::table('positions')
            ->select('id', 'job_family_id', 'support_unit_id', 'name')
            ->orderBy('name')
            ->get()
            ->groupBy('job_family_id');

        $globalPositionsByFamily = DB::table('positions')
            ->whereNull('support_unit_id')
            ->select('id', 'job_family_id', 'name')
            ->orderBy('name')
            ->get()
            ->groupBy('job_family_id');

        $supportDepartments = DB::table('support_departments')
            ->select('id', 'name')
            ->orderBy('name')
            ->get();

        $supportWorksByDepartment = DB::table('support_works')
            ->select('id', 'support_department_id', 'name')
            ->orderBy('name')
            ->get()
            ->groupBy('support_department_id');

        $supportUnitsByWork = DB::table('support_units')
            ->select('id', 'support_work_id', 'name')
            ->orderBy('name')
            ->get()
            ->groupBy('support_work_id');

        $globalPositionKeys = DB::table('positions')
            ->whereNull('support_unit_id')
            ->select('job_family_id', 'name')
            ->get()
            ->mapWithKeys(fn (object $position) => [$position->job_family_id.'|||'.$position->name => true]);

        $positionsBySupportUnit = DB::table('positions')
            ->whereNotNull('support_unit_id')
            ->select('support_unit_id', 'job_family_id', 'name')
            ->orderBy('name')
            ->get()
            ->reject(fn (object $position) => $globalPositionKeys->has($position->job_family_id.'|||'.$position->name))
            ->groupBy('support_unit_id');

        $supportUnitContextById = $supportDepartments
            ->flatMap(fn (object $department) => ($supportWorksByDepartment[$department->id] ?? collect())
                ->flatMap(fn (object $work) => ($supportUnitsByWork[$work->id] ?? collect())
                    ->mapWithKeys(fn (object $unit) => [
                        'unit:'.$unit->id => [
                            'key' => implode('|||', [$department->name, $work->name, $unit->name]),
                            'name' => $unit->name,
                        ],
                    ])))
            ->all();

        $supportOrg = $supportDepartments
            ->mapWithKeys(fn (object $department) => [
                $department->name => ($supportWorksByDepartment[$department->id] ?? collect())
                    ->map(fn (object $work) => [
                        'work' => $work->name,
                        'units' => ($supportUnitsByWork[$work->id] ?? collect())
                            ->map(fn (object $unit) => [
                                'id' => (int) $unit->id,
                                'key' => $supportUnitContextById['unit:'.$unit->id]['key'],
                                'name' => $unit->name,
                                'positions' => ($positionsBySupportUnit[$unit->id] ?? collect())->pluck('name')->values(),
                            ])->values(),
                    ])
                    ->values(),
            ])
            ->all();

        $jobFamiliesWithPositions = $jobFamilies->map(fn (object $family) => [
            'id' => $family->id,
            'name' => $family->name,
            'worklineName' => $family->workline_name,
            'positions' => ($globalPositionsByFamily[$family->id] ?? collect())
                ->pluck('name')
                ->values(),
        ]);

        return [
            'worklines' => DB::table('worklines')->orderBy('name')->pluck('name'),
            'organizationWorklines' => DB::table('worklines')->orderBy('name')->get(['id', 'name']),
            'jobFamiliesByWorkline' => $jobFamiliesWithPositions
                ->groupBy('worklineName')
                ->map(fn ($families) => $families->mapWithKeys(fn (array $family) => [
                    $family['name'] => $family['positions'],
                ]))
                ->all(),
            'academicJobFamilies' => $jobFamiliesWithPositions
                ->where('worklineName', 'สายวิชาการ')
                ->pluck('name')
                ->values(),
            'supportJobFamilies' => $jobFamiliesWithPositions
                ->where('worklineName', 'สายสนับสนุน')
                ->pluck('name')
                ->values(),
            'adminJobFamilies' => $jobFamiliesWithPositions
                ->whereIn('worklineName', ['บริหาร', 'สายบริหาร', 'สายงานบริหาร'])
                ->pluck('name')
                ->values(),
            'supportPositionGroups' => $jobFamiliesWithPositions
                ->where('worklineName', 'สายสนับสนุน')
                ->mapWithKeys(fn (array $family) => [$family['name'] => $family['positions']])
                ->all(),
            'supportOrg' => $supportOrg,
            'positionLookup' => $jobFamilies
                ->flatMap(fn (object $family) => ($positionsByFamily[$family->id] ?? collect())
                    ->map(fn (object $position) => [
                        'id' => $position->id,
                        'name' => $position->name,
                        'jobFamilyName' => $family->name,
                        'worklineName' => $family->workline_name,
                        'supportUnitKey' => $position->support_unit_id
                            ? ($supportUnitContextById['unit:'.$position->support_unit_id]['key'] ?? null)
                            : null,
                        'supportUnitName' => $position->support_unit_id
                            ? ($supportUnitContextById['unit:'.$position->support_unit_id]['name'] ?? null)
                            : null,
                    ]))
                ->values(),
            'positionTitles' => Schema::hasTable('position_titles')
                ? DB::table('position_titles')
                    ->leftJoin('worklines as catalog_worklines', 'position_titles.workline_id', '=', 'catalog_worklines.id')
                    ->leftJoin('positions', 'position_titles.id', '=', 'positions.position_title_id')
                    ->select([
                        'position_titles.id',
                        'position_titles.workline_type',
                        'position_titles.workline_id',
                        'catalog_worklines.name as catalog_workline_name',
                        'position_titles.name',
                        'position_titles.position_type_name',
                        'position_titles.source',
                        'position_titles.last_seen_at',
                        'position_titles.is_workline_position',
                        DB::raw('COUNT(positions.id) as placement_count'),
                    ])
                    ->groupBy([
                        'position_titles.id',
                        'position_titles.workline_type',
                        'position_titles.workline_id',
                        'catalog_worklines.name',
                        'position_titles.name',
                        'position_titles.position_type_name',
                        'position_titles.source',
                        'position_titles.last_seen_at',
                        'position_titles.is_workline_position',
                    ])
                    ->orderBy('position_titles.workline_type')
                    ->orderBy('position_titles.name')
                    ->get()
                    ->map(fn (object $title): array => [
                        'id' => (int) $title->id,
                        'worklineType' => $title->workline_type,
                        'worklineId' => $title->workline_id ? (int) $title->workline_id : null,
                        'worklineName' => $title->catalog_workline_name ?: 'ยังไม่ผูกสายงาน',
                        'name' => $title->name,
                        'positionTypeName' => $title->position_type_name,
                        'source' => $title->source,
                        'placementCount' => (int) $title->placement_count,
                        'isWorklinePosition' => (bool) $title->is_workline_position,
                        'isUnassigned' => (int) $title->placement_count === 0 && ! $title->is_workline_position,
                        'lastSeenAt' => $title->last_seen_at,
                    ])
                    ->values()
                : collect(),
            'levelsByWorkline' => DB::table('levels')
                ->leftJoin('worklines', 'levels.workline_id', '=', 'worklines.id')
                ->select('levels.name', 'worklines.name as workline_name')
                ->whereNull('levels.job_family_id')
                ->orderBy('levels.name')
                ->get()
                ->filter(fn (object $level) => $level->workline_name !== null)
                ->groupBy('workline_name')
                ->map(fn ($levels) => $levels->pluck('name')->values())
                ->all(),
            'levelExpectationsByWorkline' => DB::table('levels')
                ->leftJoin('worklines', 'levels.workline_id', '=', 'worklines.id')
                ->select('levels.name', 'levels.expected_level', 'worklines.name as workline_name')
                ->whereNull('levels.job_family_id')
                ->orderBy('levels.name')
                ->get()
                ->filter(fn (object $level) => $level->workline_name !== null)
                ->groupBy('workline_name')
                ->map(fn ($levels) => $levels->mapWithKeys(fn (object $level) => [
                    $level->name => $level->expected_level,
                ]))
                ->all(),
        ];
    }

    private function hrStructurePayload(): array
    {
        $structure = $this->adminStructurePayload();

        unset($structure['levelsByWorkline']);
        unset($structure['levelExpectationsByWorkline']);

        $positionCompetencyRows = DB::table('position_competencies')
            ->select('assessment_round_id', 'position_id', 'position_title_id', 'competency_id')
            ->orderBy('competency_id')
            ->get()
            ->flatMap(function (object $row) {
                // Bound by title alone (workline-level position): keyed "title:{id}" for the HR page.
                $positionIds = ! $row->position_id && $row->position_title_id
                    ? ['title:'.$row->position_title_id]
                    : ($row->position_title_id
                        ? $this->positionTitles->positionIds((int) $row->position_title_id)
                        : [(int) $row->position_id]);

                return collect($positionIds)->map(fn ($positionId): object => (object) [
                    'assessment_round_id' => $row->assessment_round_id,
                    'position_id' => $positionId,
                    'competency_id' => $row->competency_id,
                ]);
            });

        $structure['positionCompetencies'] = $positionCompetencyRows
            ->groupBy('assessment_round_id')
            ->map(fn ($roundItems) => $roundItems
                ->groupBy('position_id')
                ->map(fn ($items) => $items->pluck('competency_id')->values()))
            ->all();

        $structure['employmentTypes'] = $this->schemaHasTable('employment_types')
            ? DB::table('employment_types')->where('is_active', true)
                ->orderBy('sort_order')->orderBy('name_th')
                ->get(['id', 'key', 'name_th', 'name_en'])->all()
            : [];

        $structure['employmentTypeCompetencies'] = $this->schemaHasTable('employment_type_competencies')
            ? DB::table('employment_type_competencies')
                ->select('assessment_round_id', 'employment_type_id', 'competency_id')
                ->get()
                ->groupBy('assessment_round_id')
                ->map(fn ($roundRows) => $roundRows->groupBy('employment_type_id')
                    ->map(fn ($items) => $items->pluck('competency_id')->values()))
                ->all()
            : [];
        $structure['positionFcSelectionRules'] = $this->schemaHasTable('position_fc_selection_rules')
            ? DB::table('position_fc_selection_rules')
                ->select('assessment_round_id', 'position_id', 'position_title_id', 'required_fc_count')
                ->get()
                ->flatMap(function (object $rule) {
                    $positionIds = $rule->position_title_id
                        ? $this->positionTitles->positionIds((int) $rule->position_title_id)
                        : [(int) $rule->position_id];

                    if ($positionIds === [] && $rule->position_title_id) {
                        return collect([(object) [
                            'assessment_round_id' => $rule->assessment_round_id,
                            'position_id' => 'title:'.$rule->position_title_id,
                            'required_fc_count' => $rule->required_fc_count,
                        ]]);
                    }

                    return collect($positionIds)->map(fn (int $positionId): object => (object) [
                        'assessment_round_id' => $rule->assessment_round_id,
                        'position_id' => $positionId,
                        'required_fc_count' => $rule->required_fc_count,
                    ]);
                })
                ->groupBy('assessment_round_id')
                ->map(fn ($roundRules) => $roundRules->mapWithKeys(fn (object $rule) => [
                    $rule->position_id => (int) $rule->required_fc_count,
                ]))
                ->all()
            : [];

        // {roundId: {positionId: {supportUnitId: requiredCount}}}
        $structure['positionFcUnitRules'] = $this->schemaHasTable('position_fc_unit_rules')
            ? DB::table('position_fc_unit_rules')
                ->get(['assessment_round_id', 'position_title_id', 'support_unit_id', 'required_fc_count'])
                ->flatMap(fn (object $rule) => collect($this->positionTitles->positionIds((int) $rule->position_title_id))
                    ->map(fn (int $positionId): object => (object) [
                        'assessment_round_id' => $rule->assessment_round_id,
                        'position_id' => $positionId,
                        'support_unit_id' => (int) $rule->support_unit_id,
                        'required_fc_count' => (int) $rule->required_fc_count,
                    ]))
                ->groupBy('assessment_round_id')
                ->map(fn ($roundRules) => $roundRules
                    ->groupBy('position_id')
                    ->map(fn ($positionRules) => $positionRules->mapWithKeys(fn (object $rule) => [
                        $rule->support_unit_id => $rule->required_fc_count,
                    ])))
                ->all()
            : [];

        return $structure;
    }

    private function competencyPayload()
    {
        return DB::table('competencies')
            ->leftJoin('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
            ->select(
                'competencies.id',
                'competencies.competency_type_id',
                'competencies.code',
                'competencies.name',
                'competencies.detail',
                'competencies.assessment_method',
                'competency_types.code as type_code',
                'competency_types.full_name as type_full_name'
            )
            ->orderBy('competencies.code')
            ->get()
            ->map(function (object $competency) {
                $levels = $this->competencyLevelsPayload((int) $competency->id);

                return [
                    'id' => $competency->id,
                    'competencyTypeId' => $competency->competency_type_id,
                    'cd' => $competency->code,
                    'n' => $competency->name,
                    't' => $competency->type_code,
                    'typeName' => $competency->type_full_name,
                    'tg' => 'tag-'.strtolower((string) $competency->type_code),
                    'det' => $competency->detail ?? '',
                    'method' => $competency->assessment_method ?? AssessmentMethodResolver::STANDARD,
                    'lv' => count($levels),
                    'grp' => '',
                    'levels' => $levels,
                ];
            });
    }

    private function assignedCompetenciesForUser(User $user): array
    {
        $cacheKey = (int) $user->id;

        if (array_key_exists($cacheKey, $this->assignedCompetenciesCache)) {
            return $this->assignedCompetenciesCache[$cacheKey];
        }

        $activeRoundId = $this->activeRoundId();
        if (! $activeRoundId) {
            return $this->assignedCompetenciesCache[$cacheKey] = [];
        }

        $levelIds = collect();
        $positionTitleId = $this->positionTitles->forUser($user);
        $positionIds = $positionTitleId
            ? collect($this->positionTitles->positionIds($positionTitleId))
            : $this->positionIdsForUser($user);

        if ($user->level_id) {
            $levelIds->push($user->level_id);
        }

        foreach ([$user->level, $user->position] as $levelName) {
            if (! $levelName) {
                continue;
            }

            $worklineId = $this->worklineIdFromUser($user);

            $matchingLevels = DB::table('levels')
                ->where('name', $levelName)
                ->where(function ($query) use ($worklineId) {
                    $query->whereNull('workline_id');

                    if ($worklineId) {
                        $query->orWhere('workline_id', $worklineId);
                    }
                })
                ->pluck('id');

            $levelIds = $levelIds->merge($matchingLevels);
        }

        $levelIds = $levelIds->filter()->unique()->values();

        if ($levelIds->isEmpty() && $positionIds->isEmpty() && ! $positionTitleId) {
            return $this->assignedCompetenciesCache[$cacheKey] = [];
        }

        $jobFamilyIds = collect();

        if ($user->position_id) {
            $positionFamilyId = DB::table('positions')->where('id', $user->position_id)->value('job_family_id');
            if ($positionFamilyId) {
                $jobFamilyIds->push($positionFamilyId);
            }
        }

        if ($user->workline) {
            $worklineId = $this->worklineIdFromUser($user);
            if ($worklineId) {
                $jobFamilyIds = $jobFamilyIds->merge(
                    DB::table('job_families')->where('workline_id', $worklineId)->pluck('id')
                );
            }
        }

        $jobFamilyIds = $jobFamilyIds->filter()->unique()->values();

        $expectationRows = collect();

        // A workline-level title has no position rows but is still bound to competencies by title.
        $positionRows = ($positionIds->isEmpty() && ! $positionTitleId)
            ? collect()
            : DB::table('position_competencies')
                ->join('competencies', 'position_competencies.competency_id', '=', 'competencies.id')
                ->leftJoin('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
                ->where(function ($query) use ($positionTitleId, $positionIds): void {
                    if ($positionTitleId) {
                        $query->where('position_competencies.position_title_id', $positionTitleId);
                    } else {
                        $query->whereIn('position_competencies.position_id', $positionIds);
                    }
                })
                ->when($activeRoundId, fn ($query) => $query->where('position_competencies.assessment_round_id', $activeRoundId))
                ->select(
                    'competencies.id',
                    'competencies.competency_type_id',
                    DB::raw(Competency::DISPLAY_CODE_SQL.' as code'),
                    'competencies.name',
                    'competencies.detail',
                    'competency_types.code as type_code',
                    DB::raw('NULL as expected_level')
                )
                ->get();

        $employmentTypes = app(\App\Services\EmploymentTypeCompetencyResolver::class);
        if ($activeRoundId) {
            $typeIds = $employmentTypes->competencyIds($user, (int) $activeRoundId);
            if ($typeIds->isNotEmpty()) {
                $positionRows = DB::table('employment_type_competencies')
                    ->join('competencies', 'employment_type_competencies.competency_id', '=', 'competencies.id')
                    ->leftJoin('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
                    ->where('employment_type_competencies.assessment_round_id', $activeRoundId)
                    ->whereIn('employment_type_competencies.competency_id', $typeIds)
                    ->select(
                        'competencies.id',
                        'competencies.competency_type_id',
                        DB::raw(Competency::DISPLAY_CODE_SQL.' as code'),
                        'competencies.name',
                        'competencies.detail',
                        'competency_types.code as type_code',
                        DB::raw('NULL as expected_level')
                    )
                    ->get();
            }
        }
        $fcSelection = $this->fcTopicSelectionPayloadForUser($user);
        $selectedApprovedFcIds = collect($fcSelection['selectedCompetencyIds'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->values();
        $shouldFilterFc = (int) ($fcSelection['requiredCount'] ?? 0) > 0;

        $retiredIds = app(\App\Services\CompetencyLifecycleService::class)->hiddenSelfAssessmentIds((int) $user->id, (int) $activeRoundId);
        $assignedRows = $expectationRows
            ->merge($positionRows)
            ->reject(fn (object $item): bool => in_array((int) $item->id, $retiredIds, true))
            ->sortBy('code')
            ->unique('id')
            ->when($shouldFilterFc, fn ($items) => $items->filter(function (object $item) use ($selectedApprovedFcIds): bool {
                if (! str_starts_with((string) ($item->type_code ?? ''), 'FC')) {
                    return true;
                }

                return $selectedApprovedFcIds->contains((int) $item->id);
            }));
        $expectedLevels = $this->expectedLevelResolver->forUserCompetencies(
            $user,
            $assignedRows->pluck('id'),
        );
        $assessmentsByCompetency = DB::table('assessments')
            ->where('user_id', $user->id)
            ->whereIn('competency_id', $assignedRows->pluck('id'))
            ->when($activeRoundId, fn ($query) => $query->where('assessment_round_id', $activeRoundId))
            ->get(['id', 'competency_id', 'status', 'last_draft_saved_at'])
            ->keyBy('competency_id');
        $gapStatusesByAssessmentCompetency = $assessmentsByCompetency->isEmpty()
            ? collect()
            : DB::table('competency_gaps')
                ->whereIn('assessment_id', $assessmentsByCompetency->pluck('id'))
                ->whereIn('competency_id', $assignedRows->pluck('id'))
                ->get(['assessment_id', 'competency_id', 'status'])
                ->keyBy(fn (object $gap): string => $gap->assessment_id.':'.$gap->competency_id);

        $methodsByCompetency = $this->assessmentMethods->methodsForCompetencies($activeRoundId ? (int) $activeRoundId : null, $assignedRows->pluck('id'));

        return $this->assignedCompetenciesCache[$cacheKey] = $assignedRows
            ->map(function (object $item) use ($assessmentsByCompetency, $expectedLevels, $gapStatusesByAssessmentCompetency, $methodsByCompetency): array {
                $payload = $this->compactCompetencyPayload($item);
                // How this competency is assessed; MC keeps the university format inside a faculty round.
                $payload['assessmentMethod'] = $methodsByCompetency[(int) $item->id] ?? AssessmentMethodResolver::STANDARD;
                $payload['expectedLevel'] = $payload['expectedLevel']
                    ?? ($expectedLevels[(int) $item->id] ?? null);
                $assessment = $assessmentsByCompetency->get((int) $item->id);
                $gapStatus = $assessment
                    ? $gapStatusesByAssessmentCompetency
                        ->get($assessment->id.':'.$item->id)?->status
                    : null;

                $payload['assessmentStatus'] = $gapStatus ?? $assessment?->status ?? 'draft';
                $lastDraftSavedAt = $assessment?->last_draft_saved_at;
                $payload['lastDraftSavedAt'] = $lastDraftSavedAt
                    ? Carbon::parse($lastDraftSavedAt)->toISOString()
                    : null;

                return $payload;
            })
            ->values()
            ->all();
    }

    private function fcTopicSelectionPayloadForUser(User $user): array
    {
        $cacheKey = (int) $user->id;

        if (array_key_exists($cacheKey, $this->fcTopicSelectionCache)) {
            return $this->fcTopicSelectionCache[$cacheKey];
        }

        $positionId = (int) ($user->position_id ?? 0);
        $positionTitleId = $this->positionTitles->forUser($user);
        $roundId = $this->activeRoundId();

        if (! $roundId || ! $positionTitleId || ! $this->schemaHasTable('position_fc_selection_rules')) {
            return $this->fcTopicSelectionCache[$cacheKey] = [
                'requiredCount' => 0,
                'status' => 'not_required',
                'availableCompetencies' => [],
                'selectedCompetencyIds' => [],
                'reviewComment' => '',
            ];
        }

        $requiredCount = $this->fcSelectionRules->requiredCount((int) $positionTitleId, $positionId ?: null, (int) $roundId, $user->department);

        $retiredIds = app(\App\Services\CompetencyLifecycleService::class)->retiredIds((int) $roundId);
        $availableCompetencies = DB::table('position_competencies')
            ->whereNotIn('position_competencies.competency_id', $retiredIds)
            ->join('competencies', 'position_competencies.competency_id', '=', 'competencies.id')
            ->join('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
            ->where('position_competencies.position_title_id', $positionTitleId)
            ->when($roundId, fn ($query) => $query->where('position_competencies.assessment_round_id', $roundId))
            ->whereIn('competency_types.code', ['FC', 'FC1', 'FC2'])
            ->select(
                'competencies.id',
                'competencies.competency_type_id',
                DB::raw(Competency::DISPLAY_CODE_SQL.' as code'),
                'competencies.name',
                'competencies.detail',
                'competency_types.code as type_code',
                DB::raw('NULL as expected_level')
            )
            ->orderBy('competencies.code')
            ->get()
            ->map(fn (object $item): array => $this->compactCompetencyPayload($item))
            ->values()
            ->all();

        $selection = $this->schemaHasTable('fc_topic_selections')
            ? DB::table('fc_topic_selections')
                ->where('user_id', $user->id)
                ->where('position_title_id', $positionTitleId)
                ->when($roundId, fn ($query) => $query->where('assessment_round_id', $roundId))
                ->first()
            : null;

        $selectedIds = $selection && $this->schemaHasTable('fc_topic_selection_items')
            ? DB::table('fc_topic_selection_items')
                ->where('fc_topic_selection_id', $selection->id)
                ->pluck('competency_id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all()
            : [];

        return $this->fcTopicSelectionCache[$cacheKey] = [
            'id' => $selection?->id,
            'requiredCount' => $requiredCount,
            'status' => $requiredCount > 0 ? ($selection?->status ?? 'draft') : 'not_required',
            'positionId' => $positionId,
            'positionTitleId' => $positionTitleId,
            'availableCompetencies' => $availableCompetencies,
            'selectedCompetencyIds' => $selectedIds,
            'submittedTo' => $selection?->submitted_to,
            'submittedAt' => $selection?->submitted_at ? Carbon::parse($selection->submitted_at)->toISOString() : null,
            'reviewedBy' => $selection?->reviewed_by,
            'reviewComment' => $selection?->review_comment ?? '',
            'reviewedAt' => $selection?->reviewed_at ? Carbon::parse($selection->reviewed_at)->toISOString() : null,
        ];
    }

    private function idpReviewModuleForReviewer(User $reviewer): array
    {
        if (! $this->schemaHasTable('user_reviewer_steps')) {
            return ['enabled' => false, 'assignmentCount' => 0];
        }

        $query = DB::table('user_reviewer_steps')
            ->where('reviewer_id', $reviewer->id);

        if ($this->schemaHasColumn('user_reviewer_steps', 'chain_type')) {
            $query->where('chain_type', 'idp');
        }

        $assignmentCount = $query->distinct()->count('user_id');

        return [
            'enabled' => $assignmentCount > 0,
            'assignmentCount' => $assignmentCount,
        ];
    }

    private function fcTopicApprovalModuleForReviewer(User $reviewer): array
    {
        $roundId = $this->activeRoundId();

        if (! $roundId || ! $this->fcSelectionRules->selectionApplies($roundId)) {
            return ['enabled' => false, 'items' => []];
        }

        if (! $this->schemaHasColumn('assessment_rounds', 'snapshot_required')) {
            return ['enabled' => false, 'items' => []];
        }

        $round = DB::table('assessment_rounds')->where('id', $roundId)->first(['snapshot_required']);
        if (! $round) {
            return ['enabled' => false, 'items' => []];
        }

        $snapshotRequired = filter_var($round->snapshot_required, FILTER_VALIDATE_BOOLEAN);
        $stepTable = $snapshotRequired ? 'user_round_reviewer_steps' : 'user_reviewer_steps';
        if (! $this->schemaHasTable($stepTable)) {
            return ['enabled' => false, 'items' => []];
        }

        $hasChainType = $this->schemaHasColumn($stepTable, 'chain_type');
        if ($snapshotRequired && ! $hasChainType) {
            return ['enabled' => false, 'items' => []];
        }

        $firstStepQuery = DB::table($stepTable)
            ->select('user_id')
            ->selectRaw('MIN(step_order) as first_step')
            ->where('step_order', '>', 0)
            ->where('reviewer_id', '>', 0)
            ->when($snapshotRequired, fn ($query) => $query->where('assessment_round_id', $roundId))
            ->when($hasChainType, fn ($query) => $query->where('chain_type', 'assessment'))
            ->groupBy('user_id');
        $firstReviewerQuery = DB::table($stepTable.' as reviewer_steps')
            ->joinSub($firstStepQuery, 'first_steps', fn ($join) => $join
                ->on('reviewer_steps.user_id', '=', 'first_steps.user_id')
                ->on('reviewer_steps.step_order', '=', 'first_steps.first_step'))
            ->where('reviewer_steps.reviewer_id', $reviewer->id)
            ->when($snapshotRequired, fn ($query) => $query->where('reviewer_steps.assessment_round_id', $roundId))
            ->when($hasChainType, fn ($query) => $query->where('reviewer_steps.chain_type', 'assessment'));

        $employeeIds = $firstReviewerQuery->pluck('reviewer_steps.user_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values();
        if (config('director_parallel_assessment.enabled', false)) {
            $parallelOwners = DB::table('fc_topic_selections')->where('assessment_round_id', $roundId)
                ->where('submitted_to', $reviewer->id)->where('status', 'submitted')->pluck('user_id');
            $parallel = app(\App\Services\DirectorParallelAssessmentService::class);
            $eligible = User::query()->whereIn('id', $parallelOwners)->get()
                ->filter(fn (User $owner) => $parallel->configuredFor($owner, (int) $roundId))->pluck('id');
            $employeeIds = $employeeIds->merge($eligible)->unique()->values();
        }

        if ($employeeIds->isEmpty()) {
            return ['enabled' => false, 'items' => []];
        }

        if (! $this->schemaHasTable('fc_topic_selections')) {
            return ['enabled' => true, 'items' => []];
        }

        $employees = User::query()->whereIn('id', $employeeIds)->get()->keyBy('id');
        $selections = DB::table('fc_topic_selections')
            ->whereIn('user_id', $employeeIds)
            ->where('status', 'submitted')
            ->where('assessment_round_id', $roundId)
            ->orderBy('submitted_at')
            ->get();

        $selectionIds = $selections->pluck('id');
        $topicsBySelection = $selectionIds->isEmpty() || ! $this->schemaHasTable('fc_topic_selection_items')
            ? collect()
            : DB::table('fc_topic_selection_items')
                ->join('competencies', 'fc_topic_selection_items.competency_id', '=', 'competencies.id')
                ->leftJoin('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
                ->whereIn('fc_topic_selection_items.fc_topic_selection_id', $selectionIds)
                ->orderBy('competencies.code')
                ->get([
                    'fc_topic_selection_items.fc_topic_selection_id as selection_id',
                    'competencies.id',
                    'competencies.competency_type_id',
                    DB::raw(Competency::DISPLAY_CODE_SQL.' as code'),
                    'competencies.name',
                    'competencies.detail',
                    'competency_types.code as type_code',
                ])
                ->groupBy('selection_id');

        return [
            'enabled' => true,
            'items' => $selections->map(function (object $selection) use ($employees, $topicsBySelection): array {
                $employee = $employees->get($selection->user_id);
                $organization = $employee ? $this->organizationPresenter->forUser($employee) : null;

                return [
                    'id' => (int) $selection->id,
                    'employeeId' => (int) $selection->user_id,
                    'employeeName' => $employee ? trim(($employee->title ?: '').$employee->name) : '-',
                    'position' => $employee?->position ?: '-',
                    'department' => $organization['display'] ?? '-',
                    'departmentLabel' => ($organization['type'] ?? null) === 'support' ? 'งาน / หน่วย' : 'ภาควิชา',
                    'submittedAt' => $selection->submitted_at ? Carbon::parse($selection->submitted_at)->toISOString() : null,
                    'topics' => collect($topicsBySelection->get($selection->id, []))->map(fn (object $topic): array => [
                        'id' => (int) $topic->id,
                        'code' => $topic->code,
                        'name' => $topic->name,
                        'detail' => $topic->detail ?: '',
                        'type' => $topic->type_code ?: 'FC',
                        'levels' => $this->competencyLevelsPayload((int) $topic->id),
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    private function withDirectorAssessmentApprovals(array $module, User $reviewer, ?int $roundId = null): array
    {
        $parallel = app(\App\Services\DirectorParallelAssessmentService::class)->approvalModule($reviewer);
        if ($roundId && ! empty($parallel['items'])) {
            $parallel['items'] = array_values(array_filter($parallel['items'], fn ($item) => (int) ($item['roundId'] ?? 0) === $roundId));
        }
        if ($parallel['enabled']) {
            // A submitted director topic has one runtime flow, even when old
            // sequential reviewer assignments still reference the same person.
            $parallelUsers = array_column($parallel['items'], 'userId');
            $module['items'] = array_values(array_filter($module['items'] ?? [],
                fn ($item) => ! in_array((int) $item['employeeId'], $parallelUsers, true)));
            $remaining = collect($module['items']);
            $module['pendingCount'] = $remaining->sum(fn ($item) => count($item['competencies'] ?? []));
            $module['pendingPeopleCount'] = $remaining->where('isPending', true)->count();
            $module['forwardedCount'] = $remaining->where('isForwarded', true)->count();
            $module['approvedCount'] = $remaining->where('isApproved', true)->count();
            $module['enabled'] = true;
            $module['directorParallel'] = $parallel;
        }

        return $module;
    }

    private function assessmentApprovalModuleForReviewer(User $reviewer, ?int $roundId = null): array
    {
        if (! $this->schemaHasTable('user_reviewer_steps')) {
            return ['enabled' => false, 'items' => [], 'pendingCount' => 0];
        }

        $stepQuery = DB::table('user_reviewer_steps')
            ->where('reviewer_id', $reviewer->id)
            ->orderBy('step_order');

        if ($this->schemaHasColumn('user_reviewer_steps', 'chain_type')) {
            $stepQuery->where('chain_type', 'assessment');
        }

        $assignedSteps = $stepQuery->get(['user_id', 'step_order']);
        if ($assignedSteps->isEmpty()) {
            return ['enabled' => false, 'items' => [], 'pendingCount' => 0];
        }

        $employees = User::query()
            ->whereIn('id', $assignedSteps->pluck('user_id')->unique())
            ->where('is_active', true)
            ->get()
            ->keyBy('id');

        $items = $assignedSteps
            ->map(function (object $assigned) use ($employees, $reviewer, $roundId): ?array {
                $employee = $employees->get($assigned->user_id);
                if (! $employee) {
                    return null;
                }

                $step = (int) $assigned->step_order;
                $expectedStatus = $this->reviewerChainResolver->pendingStatusForStep($step);
                $allCompetencies = collect($this->competencyGapsForUser($employee, $roundId));
                $assessmentIds = $allCompetencies->pluck('assessmentId')->filter()->unique()->values();
                $reviewerIndicatorKeys = DB::table('assessment_reviewer_indicator_results')
                    ->where('reviewer_id', $reviewer->id)
                    ->whereIn('assessment_id', $assessmentIds)
                    ->where('is_checked', true)
                    ->get(['assessment_id', 'indicator_key'])
                    ->groupBy('assessment_id')
                    ->map(fn ($rows): array => $rows->pluck('indicator_key')->values()->all());
                $reviewerScoredAssessmentIds = DB::table('scores')
                    ->where('assessor_id', $reviewer->id)
                    ->whereIn('assessment_id', $assessmentIds)
                    ->whereNotNull('score')
                    ->pluck('assessment_id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
                $allCompetencies = $allCompetencies->map(function (array $gap) use (
                    $employee,
                    $reviewerIndicatorKeys,
                    $reviewerScoredAssessmentIds,
                    $reviewer,
                ): array {
                    $assessmentId = (int) ($gap['assessmentId'] ?? 0);
                    $hasReviewerScore = in_array($assessmentId, $reviewerScoredAssessmentIds, true);

                    return [
                        ...$gap,
                        // University-format competencies (MC in a faculty round) are approval-only.
                        'canEditScore' => ($gap['assessmentMethod'] ?? null) === AssessmentMethodResolver::FACULTY
                            && $this->facultyPermissions->canScore(
                            $reviewer,
                            $employee,
                            (string) ($gap['t'] ?? ''),
                        ),
                        'reviewerCheckedIndicatorKeys' => $hasReviewerScore
                            ? $reviewerIndicatorKeys->get($assessmentId, [])
                            : ($gap['reviewedIndicatorKeys'] ?? $gap['checkedIndicatorKeys'] ?? []),
                    ];
                });
                $competencies = $allCompetencies
                    ->filter(fn (array $gap): bool => ($gap['status'] ?? 'draft') === $expectedStatus)
                    ->values()
                    ->all();
                $reviewedStatuses = ['revision_required', 'approved'];
                if ($step <= 1) {
                    $reviewedStatuses = [...$reviewedStatuses, 'unit_evaluated', 'dept_evaluated'];
                } elseif ($step === 2) {
                    $reviewedStatuses[] = 'dept_evaluated';
                }
                for ($nextStep = max(4, $step + 1); $nextStep <= 12; $nextStep++) {
                    $reviewedStatuses[] = 'review_step_'.$nextStep;
                }
                $reviewedCount = $allCompetencies
                    ->filter(fn (array $gap): bool => in_array($gap['status'] ?? 'draft', $reviewedStatuses, true))
                    ->count();
                $totalCompetencies = $allCompetencies->count();
                $hasRevision = $allCompetencies->contains(fn (array $gap): bool => ($gap['status'] ?? '') === 'revision_required');
                $allApproved = $totalCompetencies > 0
                    && $allCompetencies->every(fn (array $gap): bool => ($gap['status'] ?? '') === 'approved');
                $nextStatus = $this->reviewerChainResolver->nextStatusAfterStep($employee, $step);
                $hasForwarded = $allCompetencies->contains(fn (array $gap): bool => ($gap['status'] ?? '') === $nextStatus);

                $organization = $this->organizationPresenter->forUser($employee);

                return [
                    'employeeId' => (int) $employee->id,
                    'employeeName' => $this->displayNameForUser($employee),
                    'position' => $employee->position ?: '-',
                    'organizationLabel' => $organization['type'] === 'support' ? 'งาน / หน่วย' : 'ภาควิชา',
                    'organization' => $organization['display'] ?: '-',
                    'reviewStep' => $step,
                    'totalSteps' => count($this->reviewerChainResolver->stepsForUser($employee)),
                    'nextStatus' => $nextStatus,
                    'submittedAt' => $allCompetencies->pluck('updatedAt')->filter()->max(),
                    'competencies' => $competencies,
                    'allCompetencies' => $allCompetencies->values()->all(),
                    'assignedCompetencies' => $this->assignedCompetenciesForUser($employee),
                    'statusLabel' => $totalCompetencies === 0
                        ? 'ยังไม่ประเมิน'
                        : 'ตรวจสอบแล้ว '.$reviewedCount.'/'.$totalCompetencies,
                    'statusClass' => $hasRevision ? 'br' : ($reviewedCount >= $totalCompetencies ? 'bg' : 'by'),
                    'isPending' => $competencies !== [],
                    'isForwarded' => $hasForwarded,
                    'isApproved' => $allApproved,
                ];
            })
            ->filter()
            ->sortByDesc(fn (array $item) => $item['submittedAt'] ?? '')
            ->values()
            ->all();

        return [
            'enabled' => true,
            'items' => $items,
            'pendingCount' => collect($items)->sum(fn (array $item): int => count($item['competencies'])),
            'pendingPeopleCount' => collect($items)->where('isPending', true)->count(),
            'forwardedCount' => collect($items)->where('isForwarded', true)->count(),
            'approvedCount' => collect($items)->where('isApproved', true)->count(),
        ];
    }

    private function positionIdsForUser(User $user): Collection
    {
        $positionIds = collect();

        if ($user->position_id) {
            $positionIds->push($user->position_id);
        }

        if (! $user->position) {
            return $positionIds->filter()->unique()->values();
        }

        $worklineId = $this->worklineIdFromUser($user);

        $matchedIds = DB::table('positions')
            ->join('job_families', 'positions.job_family_id', '=', 'job_families.id')
            ->where('positions.name', $user->position)
            ->when($worklineId, fn ($query) => $query->where('job_families.workline_id', $worklineId))
            ->when($user->department, function ($query) use ($user) {
                $departmentRoot = trim(explode(' > ', $user->department)[0] ?? $user->department);

                $query->where(function ($nested) use ($user, $departmentRoot) {
                    $nested->where('job_families.name', $user->department)
                        ->orWhere('job_families.name', $departmentRoot);
                });
            })
            ->pluck('positions.id');

        return $positionIds->merge($matchedIds)->filter()->unique()->values();
    }

    private function worklineIdFromUser(User $user): ?int
    {
        if (! $user->workline) {
            return null;
        }

        $workline = trim($user->workline);

        if (array_key_exists($workline, $this->worklineIdCache)) {
            return $this->worklineIdCache[$workline];
        }

        $withoutPrefix = preg_replace('/^สาย/u', '', $workline) ?: $workline;
        $candidates = collect([
            $workline,
            $withoutPrefix,
            'สาย'.$withoutPrefix,
            'สายงาน'.$withoutPrefix,
        ])->filter()->unique()->values();

        $id = DB::table('worklines')
            ->whereIn('name', $candidates)
            ->value('id');

        return $this->worklineIdCache[$workline] = $id ? (int) $id : null;
    }

    private function compactCompetencyPayload(object $competency): array
    {
        $levels = $this->competencyLevelsPayload((int) $competency->id);

        return [
            'id' => $competency->id,
            'competencyTypeId' => $competency->competency_type_id,
            'cd' => $competency->code,
            'n' => $competency->name,
            't' => $competency->type_code,
            'tg' => 'tag-'.strtolower((string) $competency->type_code),
            'det' => $competency->detail ?? '',
            'expectedLevel' => $competency->expected_level,
            'lv' => count($levels),
            'levels' => $levels,
        ];
    }

    private function competencyLevelsPayload(int $competencyId): array
    {
        if ($this->competencyLevelsByCompetency === null) {
            $levels = DB::table('competency_levels')
                ->orderBy('competency_id')
                ->orderBy('level')
                ->get();
            $indicatorsByLevel = DB::table('comp_level_indicators')
                ->whereIn('competency_level_id', $levels->pluck('id'))
                ->orderBy('id')
                ->get()
                ->groupBy('competency_level_id');

            $this->competencyLevelsByCompetency = $levels
                ->groupBy('competency_id')
                ->map(fn ($competencyLevels) => $competencyLevels
                    ->map(function (object $level) use ($indicatorsByLevel): array {
                        $indicators = $indicatorsByLevel[$level->id] ?? collect();

                        return [
                            'id' => $level->id,
                            'lvl' => $level->level,
                            'label' => "ระดับที่ {$level->level}",
                            'description' => $level->description ?? '',
                            'indicators' => $indicators->pluck('description')->values()->all(),
                            'weights' => $indicators->pluck('weight')
                                ->map(fn ($weight) => $weight === null ? null : (float) $weight)
                                ->values()
                                ->all(),
                        ];
                    })
                    ->values()
                    ->all())
                ->all();
        }

        return $this->competencyLevelsByCompetency[$competencyId] ?? [];
    }

    private function competencyGapsForUser(User $user, ?int $forRoundId = null): array
    {
        $roundId = $forRoundId ?? $this->currentRoundId();
        $cacheKey = (int) $user->id.':'.(int) $roundId;

        if (array_key_exists($cacheKey, $this->competencyGapsCache)) {
            return $this->competencyGapsCache[$cacheKey];
        }

        $gapRows = DB::table('assessments')
            ->join('competencies', 'assessments.competency_id', '=', 'competencies.id')
            ->leftJoin('competency_gaps', function ($join) {
                $join->on('competency_gaps.assessment_id', '=', 'assessments.id')
                    ->on('competency_gaps.competency_id', '=', 'assessments.competency_id');
            })
            ->leftJoin('scores as evaluator_scores', 'competency_gaps.supervisor_2_score_id', '=', 'evaluator_scores.id')
            ->leftJoin('users as rejecting_reviewer', 'competency_gaps.rejected_by', '=', 'rejecting_reviewer.id')
            ->leftJoin('competency_types', 'competencies.competency_type_id', '=', 'competency_types.id')
            ->where('assessments.user_id', $user->id)
            ->when($roundId, fn ($query) => $query->where('assessments.assessment_round_id', $roundId))
            ->where(function ($query) {
                $query->whereNotNull('assessments.last_draft_saved_at')
                    ->orWhere('assessments.status', '<>', 'draft')
                    ->orWhereNotNull('competency_gaps.id');
            })
            ->select(
                'assessments.id as assessment_id',
                'competency_gaps.id as competency_gap_id',
                'competencies.id as competency_id',
                DB::raw(Competency::DISPLAY_CODE_SQL.' as code'),
                'competencies.name',
                'competencies.detail',
                'competency_types.code as type_code',
                'assessments.score',
                'competency_gaps.expected_level',
                'competency_gaps.actual_level',
                'competency_gaps.gap',
                'competency_gaps.requires_idp',
                'competency_gaps.status',
                'competency_gaps.reject_comment',
                'competency_gaps.rejected_by',
                'rejecting_reviewer.title as reject_reviewer_title',
                'rejecting_reviewer.name as reject_reviewer_name',
                'assessments.note',
                'evaluator_scores.comment as evaluator_comment',
                'assessments.updated_at'
            )
            ->orderBy('competencies.code')
            ->get();

        $checkedIndicatorKeysByAssessmentCompetency = DB::table('assessment_indicator_results')
            ->whereIn('assessment_id', $gapRows->pluck('assessment_id')->filter()->unique()->values())
            ->where('is_checked', true)
            ->get(['assessment_id', 'competency_id', 'indicator_key'])
            ->groupBy(fn (object $row): string => $row->assessment_id.':'.$row->competency_id)
            ->map(fn ($rows): array => $rows->pluck('indicator_key')->values()->all());
        $resolvedExpectedLevels = $this->expectedLevelResolver->forUserCompetencies(
            $user,
            $gapRows->whereNull('expected_level')->pluck('competency_id'),
        );
        $assessmentMethod = $roundId
            ? $this->assessmentMethods->forRoundId((int) $roundId)['method']
            : AssessmentMethodResolver::STANDARD;
        $isFacultyRound = $assessmentMethod === AssessmentMethodResolver::FACULTY;
        // Each competency keeps its own method: MC stays in the university format inside a faculty round.
        $methodsByCompetency = $this->assessmentMethods->methodsForCompetencies($roundId ? (int) $roundId : null, $gapRows->pluck('competency_id'));
        $finalReviewerIndicatorKeys = $isFacultyRound
            ? $this->latestFacultyReviewerIndicatorKeys($gapRows->pluck('assessment_id')->filter()->unique()->values())
            : collect();
        $levelEvidencesByAssessmentCompetency = $isFacultyRound
            ? $this->levelEvidences->payloadsForAssessments($gapRows->pluck('assessment_id')->filter()->unique()->values())
            : collect();

        $reviewHistoryByAssessmentCompetency = DB::table('assessment_review_events as review_events')
            ->join('users as score_reviewers', 'review_events.reviewer_id', '=', 'score_reviewers.id')
            ->whereIn('review_events.assessment_id', $gapRows->pluck('assessment_id')->filter()->unique()->values())
            ->whereIn('review_events.decision', ['approved', 'rejected', 'evidence_requested'])
            ->select(
                'review_events.id',
                'review_events.assessment_id',
                'review_events.competency_id',
                'review_events.reviewer_id',
                'review_events.review_step',
                'review_events.comment',
                'review_events.decision',
                'review_events.decided_at',
                'score_reviewers.title as reviewer_title',
                'score_reviewers.name as reviewer_name',
                'score_reviewers.position as reviewer_position',
            )
            ->orderBy('review_events.decided_at')
            ->orderBy('review_events.id')
            ->get()
            ->groupBy(fn (object $event): string => $event->assessment_id.':'.$event->competency_id)
            ->map(fn ($events): array => $events
                ->map(fn (object $event): array => [
                    'id' => (int) $event->id,
                    'reviewerId' => (int) $event->reviewer_id,
                    'reviewerName' => trim(
                        (string) ($event->reviewer_title ?? '')
                        .(string) ($event->reviewer_name ?? '')
                    ),
                    'reviewerPosition' => $event->reviewer_position ?? '',
                    'reviewStep' => $event->review_step !== null ? (int) $event->review_step : null,
                    'comment' => trim((string) $event->comment),
                    'decision' => $event->decision,
                    'submittedAt' => $event->decided_at,
                ])
                ->values()
                ->all());

        return $this->competencyGapsCache[$cacheKey] = $gapRows
            ->map(function (object $gap) use ($checkedIndicatorKeysByAssessmentCompetency, $resolvedExpectedLevels, $reviewHistoryByAssessmentCompetency, $user, $assessmentMethod, $methodsByCompetency, $finalReviewerIndicatorKeys, $levelEvidencesByAssessmentCompetency): array {
                $gapMethod = $methodsByCompetency[(int) $gap->competency_id] ?? $assessmentMethod;
                $isFacultyMethod = $gapMethod === AssessmentMethodResolver::FACULTY;
                $checkedIndicatorKeys = $checkedIndicatorKeysByAssessmentCompetency
                    ->get($gap->assessment_id.':'.$gap->competency_id, []);
                $expected = $gap->expected_level === null
                    ? ($resolvedExpectedLevels[(int) $gap->competency_id] ?? null)
                    : (float) $gap->expected_level;
                $actual = $gap->actual_level === null ? (float) $gap->score : (float) $gap->actual_level;
                $gapValue = $gap->gap === null && $expected !== null
                    ? round($actual - (float) $expected, 2)
                    : ($gap->gap === null ? null : (float) $gap->gap);
                $achievementPercentage = $expected !== null && (float) $expected > 0
                    ? round(($actual / (float) $expected) * 100, 2)
                    : null;
                $requiresIdp = $gap->gap === null && $gapValue !== null
                    ? $this->gapCalculator->calculate($gapMethod, $actual, $expected)['requiresIdp']
                    : (bool) $gap->requires_idp;
                $resultIndicatorKeys = $finalReviewerIndicatorKeys
                    ->get($gap->assessment_id.':'.$gap->competency_id, $checkedIndicatorKeys);
                $missingIndicators = $requiresIdp && $expected !== null
                    ? $this->missingIndicatorsForAssessment(
                        (int) $gap->assessment_id,
                        (int) $gap->competency_id,
                        (float) $expected,
                        $actual,
                        $resultIndicatorKeys,
                        $isFacultyMethod,
                    )
                    : [];

                $status = $gap->status === 'dean_approved' ? 'approved' : ($gap->status ?? 'draft');
                $rejectReviewerName = trim(
                    (string) ($gap->reject_reviewer_title ?? '')
                    .(string) ($gap->reject_reviewer_name ?? '')
                );

                return [
                    'assessmentId' => (int) $gap->assessment_id,
                    'id' => (int) $gap->competency_gap_id,
                    'competencyId' => (int) $gap->competency_id,
                    'cd' => $gap->code,
                    'n' => $gap->name,
                    't' => $gap->type_code ?: '-',
                    'tg' => 'tag-'.strtolower((string) ($gap->type_code ?: 'cc')),
                    'det' => $gap->detail ?? '',
                    'expected' => $expected,
                    'actual' => $actual,
                    'selfScore' => $gap->score === null ? null : (float) $gap->score,
                    'gap' => $gapValue,
                    'achievementPercentage' => $achievementPercentage,
                    'assessmentMethod' => $gapMethod,
                    'note' => $gap->note ?? '',
                    'reviewerComment' => $gap->evaluator_comment ?? '',
                    'reviewHistory' => $reviewHistoryByAssessmentCompetency
                        ->get($gap->assessment_id.':'.$gap->competency_id, []),
                    // Employee-facing comments keep one (latest) entry per reviewer; the full log stays in reviewHistory.
                    'reviewerComments' => collect($reviewHistoryByAssessmentCompetency
                        ->get($gap->assessment_id.':'.$gap->competency_id, []))
                        ->groupBy(fn (array $review): string => $review['reviewerId'].':'.($review['reviewStep'] ?? ''))
                        ->map(fn ($reviews): array => $reviews->last())
                        ->sortBy(fn (array $review): int => $review['reviewStep'] ?? 9999)
                        ->filter(fn (array $review): bool => $review['comment'] !== '')
                        ->values()
                        ->all(),
                    'rejectComment' => $gap->reject_comment ?? '',
                    'rejectReviewerId' => $gap->rejected_by ? (int) $gap->rejected_by : null,
                    'rejectReviewerName' => $rejectReviewerName,
                    'levels' => $this->competencyLevelsPayload((int) $gap->competency_id),
                    'checkedIndicatorKeys' => $checkedIndicatorKeys,
                    'checkedIndicatorCount' => count($checkedIndicatorKeys),
                    // Faculty method: behaviours ticked by the latest reviewer who scored, null until someone scores.
                    'reviewedIndicatorKeys' => $isFacultyMethod
                        ? $finalReviewerIndicatorKeys->get($gap->assessment_id.':'.$gap->competency_id)
                        : null,
                    'levelEvidences' => $levelEvidencesByAssessmentCompetency
                        ->get($gap->assessment_id.':'.$gap->competency_id, []),
                    'requiresIdp' => $requiresIdp,
                    'developmentRecommendation' => $requiresIdp
                        ? 'เห็นควรเข้าอบรมพัฒนาทักษะด้านนี้'
                        : null,
                    'missingIndicators' => $missingIndicators,
                    'missingIndicatorCount' => match (true) {
                        ! $requiresIdp || $gapValue === null => 0,
                        $isFacultyMethod => collect($missingIndicators)
                            ->sum(fn (array $level): int => count($level['indicators'] ?? [])),
                        default => (int) ceil(abs($gapValue) / 0.25),
                    },
                    'status' => $status,
                    'workflow' => $this->assessmentWorkflowPayload(
                        $user,
                        $status,
                        $gap->rejected_by ? (int) $gap->rejected_by : null,
                        $rejectReviewerName,
                    ),
                    'updatedAt' => $gap->updated_at,
                ];
            })
            ->values()
            ->all();
    }

    private function assessmentWorkflowPayload(
        User $user,
        string $status,
        ?int $rejectReviewerId = null,
        string $rejectReviewerName = '',
    ): array {
        $status = $status === 'dean_approved' ? 'approved' : ($status ?: 'draft');
        $reviewerSteps = $this->reviewerChainPayloadForUser($user);
        $currentReviewer = collect($reviewerSteps)->first(
            fn (array $step): bool => $this->reviewerChainResolver->pendingStatusForStep((int) $step['step']) === $status
        );
        $rejectReviewer = $rejectReviewerId
            ? collect($reviewerSteps)->first(fn (array $step): bool => (int) $step['id'] === $rejectReviewerId)
            : null;
        $rejectStep = $rejectReviewer ? (int) $rejectReviewer['step'] : null;

        if ($status === 'draft') {
            $key = 'self_pending';
            $label = 'ยังไม่ประเมินตนเอง';
        } elseif ($status === 'revision_required') {
            $key = 'revision_required';
            $label = $rejectReviewerName !== ''
                ? 'ถูกส่งกลับโดย '.$rejectReviewerName
                : 'ถูกส่งกลับแก้ไข';
        } elseif ($status === 'evidence_required') {
            $key = 'evidence_required';
            $label = 'รอบุคลากรแนบหลักฐานระดับ 5';
        } elseif ($status === 'approved') {
            $key = 'approved';
            $label = 'ผ่านครบทุกลำดับ';
        } elseif ($currentReviewer) {
            $key = 'pending_review';
            $label = ($rejectReviewerName !== '' ? 'ส่งกลับให้ประเมินใหม่ · ' : '')
                .'รอการประเมินลำดับที่ '.(int) $currentReviewer['step'].' · '.$currentReviewer['name'];
        } else {
            $key = 'pending_review';
            $label = 'อยู่ระหว่างการประเมิน';
        }

        $timeline = [[
            'kind' => 'self',
            'step' => 0,
            'label' => 'ประเมินตนเอง',
            'name' => $this->displayNameForUser($user),
            'position' => $user->position ?: '',
            'state' => in_array($status, ['draft', 'revision_required', 'evidence_required'], true) ? 'active' : 'complete',
        ]];

        foreach ($reviewerSteps as $reviewerStep) {
            $step = (int) $reviewerStep['step'];
            $state = 'waiting';

            if ($status === 'approved') {
                $state = 'complete';
            } elseif ($currentReviewer) {
                $currentStep = (int) $currentReviewer['step'];
                $state = $step < $currentStep ? 'complete' : ($step === $currentStep ? 'active' : 'waiting');
            } elseif (in_array($status, ['revision_required', 'evidence_required'], true) && $rejectStep !== null) {
                $state = $step < $rejectStep ? 'complete' : ($step === $rejectStep ? 'returned' : 'waiting');
            }

            $timeline[] = [
                'kind' => 'reviewer',
                'step' => $step,
                'label' => 'ผู้ประเมินลำดับที่ '.$step,
                'name' => $reviewerStep['name'],
                'position' => $reviewerStep['position'] ?? '',
                'reviewerId' => (int) $reviewerStep['id'],
                'state' => $state,
            ];
        }

        return [
            'key' => $key,
            'label' => $label,
            'currentStep' => $currentReviewer ? (int) $currentReviewer['step'] : null,
            'currentReviewerId' => $currentReviewer ? (int) $currentReviewer['id'] : null,
            'currentReviewerName' => $currentReviewer['name'] ?? null,
            'totalSteps' => count($reviewerSteps),
            'timeline' => $timeline,
        ];
    }

    private function latestFacultyReviewerIndicatorKeys(Collection $assessmentIds): Collection
    {
        if ($assessmentIds->isEmpty()) {
            return collect();
        }

        $latestScorers = DB::table('scores')
            ->whereIn('assessment_id', $assessmentIds)
            ->where('status', 'approved')
            ->whereNotNull('score')
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get(['assessment_id', 'competency_id', 'assessor_id'])
            ->unique(fn (object $score): string => $score->assessment_id.':'.$score->competency_id);

        if ($latestScorers->isEmpty()) {
            return collect();
        }

        $results = DB::table('assessment_reviewer_indicator_results')
            ->whereIn('assessment_id', $latestScorers->pluck('assessment_id'))
            ->whereIn('reviewer_id', $latestScorers->pluck('assessor_id')->unique())
            ->where('is_checked', true)
            ->get(['assessment_id', 'competency_id', 'reviewer_id', 'indicator_key'])
            ->groupBy(fn (object $row): string => $row->assessment_id.':'.$row->competency_id.':'.$row->reviewer_id);

        return $latestScorers->mapWithKeys(fn (object $score): array => [
            $score->assessment_id.':'.$score->competency_id => ($results
                ->get($score->assessment_id.':'.$score->competency_id.':'.$score->assessor_id) ?? collect())
                ->pluck('indicator_key')
                ->values()
                ->all(),
        ]);
    }

    private function missingIndicatorsForAssessment(
        int $assessmentId,
        int $competencyId,
        float $expectedLevel,
        float $actualLevel,
        ?array $checkedIndicatorKeys = null,
        bool $facultyMethod = false,
    ): array
    {
        $checkedIndicatorKeys ??= DB::table('assessment_indicator_results')
            ->where('assessment_id', $assessmentId)
            ->where('competency_id', $competencyId)
            ->where('is_checked', true)
            ->pluck('indicator_key')
            ->all();
        $checkedKeys = collect($checkedIndicatorKeys)->flip();
        $maxExpectedLevel = max(1, (int) ceil($expectedLevel));
        // Faculty levels come from cumulative level 1/3/5 behaviors, so every unchecked one up to Expected is a target.
        $requiredIndicatorCount = $facultyMethod
            ? ($actualLevel < $expectedLevel ? PHP_INT_MAX : 0)
            : max(0, (int) ceil(($expectedLevel - $actualLevel) / 0.25));

        if ($requiredIndicatorCount === 0) {
            return [];
        }

        $missingRows = collect($this->competencyLevelsPayload($competencyId))
            ->filter(fn (array $level): bool => (int) $level['lvl'] <= $maxExpectedLevel)
            ->filter(fn (array $level): bool => ! $facultyMethod || in_array((int) $level['lvl'], [1, 3, 5], true))
            ->flatMap(function (array $level) use ($checkedKeys, $competencyId) {
                return collect($level['indicators'] ?? [])
                    ->values()
                    ->filter(function (string $indicator, int $index) use ($checkedKeys, $competencyId, $level): bool {
                        return ! $checkedKeys->has($competencyId.':'.$level['id'].':'.$index);
                    })
                    ->map(fn (string $indicator, int $index): array => [
                        'level' => (int) $level['lvl'],
                        'levelLabel' => 'ระดับ '.$level['lvl'],
                        'code' => $level['lvl'].'.'.($index + 1),
                        'description' => $indicator,
                    ])
                    ->values();
            })
            ->take($requiredIndicatorCount)
            ->values();

        return $missingRows
            ->groupBy('level')
            ->map(function ($indicators, int $level): array {
                return [
                    'level' => $level,
                    'label' => $indicators->first()['levelLabel'] ?? 'ระดับ '.$level,
                    'indicators' => $indicators
                        ->map(fn (array $indicator): array => [
                            'code' => $indicator['code'],
                            'description' => $indicator['description'],
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    private function currentUserIdpPayload(User $user): ?array
    {
        $cacheKey = (int) $user->id;

        if (array_key_exists($cacheKey, $this->currentUserIdpCache)) {
            return $this->currentUserIdpCache[$cacheKey];
        }

        $idp = DB::table('idps')
            ->where('user_id', $user->id)
            ->orderByDesc('id')
            ->first();

        if (! $idp) {
            return $this->currentUserIdpCache[$cacheKey] = null;
        }

        $items = DB::table('idp_items')
            ->where('idp_items.idp_id', $idp->id)
            ->select(
                'idp_items.id',
                'idp_items.competency_gap_id',
                'idp_items.goal',
                'idp_items.success_criteria',
                'idp_items.status',
                'idp_items.submission_version',
                'idp_items.current_review_step',
                'idp_items.submitted_at',
                'idp_items.approved_at',
                'idp_items.reject_comment'
            )
            ->orderBy('idp_items.id')
            ->get();
        $latestRejectionsByItem = DB::table('idp_item_reviews')
            ->join('users', 'idp_item_reviews.reviewer_id', '=', 'users.id')
            ->whereIn('idp_item_reviews.idp_item_id', $items->pluck('id'))
            ->where('idp_item_reviews.decision', 'rejected')
            ->select(
                'idp_item_reviews.id',
                'idp_item_reviews.idp_item_id',
                'idp_item_reviews.submission_version',
                'users.name as reviewer_name',
                'users.title as reviewer_title'
            )
            ->orderByDesc('idp_item_reviews.submission_version')
            ->orderByDesc('idp_item_reviews.id')
            ->get()
            ->unique('idp_item_id')
            ->keyBy('idp_item_id');
        $activityColumns = [
            'idp_activities.id',
            'idp_activities.idp_item_id',
            'idp_activities.learning_catalog_id',
            'idp_activities.idp_learning_method_id',
            'idp_activities.activity_name',
            'idp_activities.weight_percent',
            'idp_activities.start_date',
            'idp_activities.end_date',
            'idp_activities.description as activity_description',
            'idp_activities.document_reference_number',
            'learning_method_types.key as method_key',
        ];

        if ($this->schemaHasColumn('idp_activities', 'form_code')) {
            $activityColumns[] = 'idp_activities.form_code';
        }

        if ($this->schemaHasColumn('idp_activities', 'form_details')) {
            $activityColumns[] = 'idp_activities.form_details';
        }

        $activitiesByItem = DB::table('idp_activities')
            ->leftJoin('learning_method_types', 'idp_activities.method_type_id', '=', 'learning_method_types.id')
            ->whereIn('idp_activities.idp_item_id', $items->pluck('id'))
            ->select($activityColumns)
            ->orderBy('idp_activities.id')
            ->get()
            ->groupBy('idp_item_id');

        $payloadItems = $items
            ->groupBy('competency_gap_id')
            ->map(function ($legacyItems) use ($activitiesByItem, $latestRejectionsByItem): array {
                $latest = $legacyItems->sortByDesc('id')->first();
                $latestRejection = $latestRejectionsByItem->get($latest->id);

                return [
                    'id' => (int) $latest->id,
                    'competencyGapId' => (int) $latest->competency_gap_id,
                    'goal' => $latest->goal ?? '',
                    'successCriteria' => $latest->success_criteria ?? '',
                    'status' => $latest->status ?? 'draft',
                    'submissionVersion' => (int) ($latest->submission_version ?? 0),
                    'currentReviewStep' => $latest->current_review_step
                        ? (int) $latest->current_review_step
                        : null,
                    'submittedAt' => $latest->submitted_at,
                    'approvedAt' => $latest->approved_at,
                    'rejectComment' => $latest->reject_comment ?? '',
                    'rejectReviewerName' => $latestRejection
                        ? trim(($latestRejection->reviewer_title ?: '').$latestRejection->reviewer_name)
                        : '',
                    'activities' => collect($activitiesByItem[$latest->id] ?? [])
                        ->map(fn (object $activity): array => [
                            'id' => (int) $activity->id,
                            'methodKey' => $activity->method_key ?? '',
                            'developmentToolId' => $activity->idp_learning_method_id
                                ? (int) $activity->idp_learning_method_id
                                : null,
                            'learningCatalogId' => $activity->learning_catalog_id
                                ? (int) $activity->learning_catalog_id
                                : null,
                            'activityName' => $activity->activity_name ?? '',
                            'activityDescription' => $activity->activity_description ?? '',
                            'documentReferenceNumber' => $activity->document_reference_number ?? '',
                            'weightPercent' => $activity->weight_percent === null
                                ? ''
                                : (float) $activity->weight_percent,
                            'startDate' => $activity->start_date ?? '',
                            'endDate' => $activity->end_date ?? '',
                            'formCode' => $activity->form_code ?? '',
                            'formDetails' => $this->decodeJsonObject($activity->form_details ?? null),
                        ])
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();

        return $this->currentUserIdpCache[$cacheKey] = [
            'id' => (int) $idp->id,
            'assessmentRoundId' => $idp->assessment_round_id ? (int) $idp->assessment_round_id : null,
            'fillMode' => app(\App\Services\IdpFillMode::class)->fromActivities(collect($payloadItems)->flatMap(fn (array $item) => $item['activities'] ?? []))
                ?? app(\App\Services\IdpFillMode::class)->current(),
            'year' => (int) $idp->year,
            'status' => $idp->status,
            'submittedAt' => $idp->submitted_at,
            'items' => $payloadItems,
        ];
    }

    /**
     * Faculty-method plan items cover several competencies; label them as one plan instead of
     * their anchor competency. Progress rows for covered gaps without their own item are dropped.
     */
    private function withFacultyPlanLabels(array $rows, string $itemKey, bool $hideCoveredGapsWithoutItem = false): array
    {
        $labels = $this->facultyIdpPlans->labelsForItems(
            collect($rows)->pluck($itemKey)->filter(fn ($id): bool => is_numeric($id))->map(fn ($id): int => (int) $id)->unique()->values()
        );
        if ($labels->isEmpty()) {
            return $rows;
        }

        $coveredGapIds = $hideCoveredGapsWithoutItem
            ? DB::table('idp_item_competency_gaps')
                ->whereIn('idp_item_id', $labels->keys())
                ->pluck('competency_gap_id')
                ->map(fn ($id): int => (int) $id)
                ->flip()
            : collect();

        return collect($rows)
            ->reject(fn (array $row): bool => $hideCoveredGapsWithoutItem
                && empty($row[$itemKey])
                && $coveredGapIds->has((int) ($row['competencyGapId'] ?? 0)))
            ->map(function (array $row) use ($labels, $itemKey): array {
                $label = $labels->get((int) ($row[$itemKey] ?? 0));

                return $label ? [
                    ...$row,
                    'competencyCode' => $label['code'],
                    'competencyName' => $label['name'],
                    'planCompetencies' => $label['competencies'],
                ] : $row;
            })
            ->values()
            ->all();
    }

    private function idpReviewItemsForReviewer(User $reviewer, ?int $assessmentRoundId): array
    {
        $items = DB::table('idp_items')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('director_idp_attempts')->whereColumn('director_idp_attempts.idp_item_id', 'idp_items.id')->where('director_idp_attempts.stage', 'plan');
            })
            ->join('idps', 'idp_items.idp_id', '=', 'idps.id')
            ->join('users', 'idps.user_id', '=', 'users.id')
            ->join('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
            ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
            ->join('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->when($assessmentRoundId, fn ($query) => $query->where('assessments.assessment_round_id', $assessmentRoundId))
            ->where(function ($assignmentQuery) use ($reviewer): void {
                $assignmentQuery
                    ->whereExists(function ($query) use ($reviewer): void {
                        $query->selectRaw('1')->from('user_reviewer_steps')
                            ->whereColumn('user_reviewer_steps.user_id', 'users.id')
                            ->where('user_reviewer_steps.reviewer_id', $reviewer->id)
                            ->where('user_reviewer_steps.chain_type', 'idp');
                    })
                    ->orWhereExists(function ($query) use ($reviewer): void {
                        $query->selectRaw('1')->from('user_round_reviewer_steps')
                            ->whereColumn('user_round_reviewer_steps.user_id', 'users.id')
                            ->whereColumn('user_round_reviewer_steps.assessment_round_id', 'assessments.assessment_round_id')
                            ->where('user_round_reviewer_steps.reviewer_id', $reviewer->id)
                            ->where('user_round_reviewer_steps.chain_type', 'idp');
                    });
            })
            ->select(
                'idp_items.id',
                'idp_items.goal',
                'idp_items.success_criteria',
                'idp_items.submission_version',
                'idp_items.current_review_step',
                'idp_items.status',
                'assessments.assessment_round_id',
                'idps.user_id as owner_id',
                'idp_items.submitted_at',
                'users.sso as user_sso',
                'users.name as user_name',
                'users.title as user_title',
                'users.position as user_position',
                'users.department as user_department',
                DB::raw(Competency::DISPLAY_CODE_SQL.' as competency_code'),
                'competencies.name as competency_name',
                'competency_gaps.gap'
            )
            ->orderBy('idp_items.submitted_at')
            ->get();

        $activities = DB::table('idp_activities')
            ->leftJoin('learning_method_types', 'idp_activities.method_type_id', '=', 'learning_method_types.id')
            ->whereIn('idp_activities.idp_item_id', $items->pluck('id'))
            ->select(
                'idp_activities.id',
                'idp_activities.idp_item_id',
                'idp_activities.activity_name',
                'idp_activities.weight_percent',
                'idp_activities.start_date',
                'idp_activities.end_date',
                'idp_activities.document_reference_number',
                'idp_activities.form_code',
                'idp_activities.form_details',
                'learning_method_types.label as method_label'
            )
            ->orderBy('idp_activities.id')
            ->get()
            ->groupBy('idp_item_id');
        $history = DB::table('idp_item_reviews')
            ->join('users', 'idp_item_reviews.reviewer_id', '=', 'users.id')
            ->whereIn('idp_item_reviews.idp_item_id', $items->pluck('id'))
            ->select(
                'idp_item_reviews.idp_item_id',
                'idp_item_reviews.submission_version',
                'idp_item_reviews.review_step',
                'idp_item_reviews.decision',
                'idp_item_reviews.comment',
                'idp_item_reviews.decided_at',
                'users.name as reviewer_name',
                'users.title as reviewer_title'
            )
            ->orderByDesc('idp_item_reviews.submission_version')
            ->orderBy('idp_item_reviews.review_step')
            ->get()
            ->groupBy('idp_item_id');

        $owners = User::query()
            ->whereIn('id', $items->pluck('owner_id')->unique())
            ->get()
            ->keyBy('id');
        $reviewerStepsByOwner = $items
            ->unique(fn (object $item): string => $item->assessment_round_id.':'.$item->owner_id)
            ->mapWithKeys(function (object $item) use ($owners): array {
                $owner = clone $owners->get((int) $item->owner_id);
                $owner->setAttribute('assessment_round_id', (int) $item->assessment_round_id);

                return [$item->assessment_round_id.':'.$item->owner_id => $this->reviewerChainPayloadForUser($owner, 'idp')];
            });

        $planSkillsByItem = $this->facultyPlanSkillsForItems($items->pluck('id'));

        return $this->withFacultyPlanLabels($items->map(function (object $item) use ($activities, $history, $reviewer, $reviewerStepsByOwner, $owners, $planSkillsByItem): array {
            $reviewerSteps = collect($reviewerStepsByOwner->get($item->assessment_round_id.':'.$item->owner_id, []));
            $owner = $owners->get((int) $item->owner_id);
            $currentReviewer = $reviewerSteps->firstWhere('step', (int) $item->current_review_step);
            $latestRejection = ($history[$item->id] ?? collect())
                ->first(fn (object $review): bool => $review->decision === 'rejected');

            return [
                'id' => (int) $item->id,
                'userId' => (int) $item->owner_id,
                'userSso' => $item->user_sso ?: '',
                'userName' => trim(($item->user_title ?: '').$item->user_name),
                'userPosition' => $item->user_position ?: '',
                'userDepartment' => $owner ? $this->organizationPresenter->forUser($owner)['display'] : '',
                'competencyCode' => $item->competency_code,
                'competencyName' => $item->competency_name,
                'gap' => $item->gap === null ? null : (float) $item->gap,
                'goal' => $item->goal ?: '',
                'successCriteria' => $item->success_criteria ?: '',
                'submissionVersion' => (int) $item->submission_version,
                'currentReviewStep' => (int) $item->current_review_step,
                'currentReviewerId' => $currentReviewer ? (int) $currentReviewer['id'] : null,
                'currentReviewerName' => $currentReviewer['name'] ?? null,
                'rejectReviewerName' => $latestRejection
                    ? trim(($latestRejection->reviewer_title ?: '').$latestRejection->reviewer_name)
                    : null,
                'status' => $item->status,
                'canReview' => $reviewerSteps
                    ->contains(fn (array $step): bool => (int) $step['id'] === $reviewer->id
                        && $step['step'] === (int) $item->current_review_step
                        && $item->status === 'review_step_'.$step['step']),
                'submittedAt' => $item->submitted_at,
                // Faculty plan: each covered skill with its result and unmet behaviours (empty for other plans).
                'planSkills' => $planSkillsByItem->get((int) $item->id, []),
                'activities' => ($activities[$item->id] ?? collect())
                    ->map(fn (object $activity): array => [
                        'id' => (int) $activity->id,
                        'name' => $activity->activity_name ?: '',
                        'methodLabel' => $activity->method_label ?: '',
                        'weightPercent' => (float) ($activity->weight_percent ?? 0),
                        'startDate' => $activity->start_date ?: '',
                        'endDate' => $activity->end_date ?: '',
                        'documentReferenceNumber' => $activity->document_reference_number ?: '',
                        'formCode' => $activity->form_code ?: '',
                        'formDetails' => $this->decodeJsonObject($activity->form_details ?? null),
                    ])
                    ->values()
                    ->all(),
                'reviewHistory' => ($history[$item->id] ?? collect())
                    ->map(fn (object $review): array => [
                        'submissionVersion' => (int) $review->submission_version,
                        'reviewStep' => (int) $review->review_step,
                        'reviewerName' => trim(($review->reviewer_title ?: '').$review->reviewer_name),
                        'decision' => $review->decision,
                        'comment' => $review->comment ?: '',
                        'decidedAt' => $review->decided_at,
                    ])
                    ->values()
                    ->all(),
            ];
        })->values()->all(), 'id');
    }

    /**
     * Skills covered by faculty-method plans: what the employee picked from, as shown on their planner.
     *
     * @return Collection<int, array<int, array<string, mixed>>> keyed by idp_item_id
     */
    private function facultyPlanSkillsForItems(Collection $itemIds): Collection
    {
        if ($itemIds->isEmpty() || ! $this->schemaHasTable('idp_item_competency_gaps')) {
            return collect();
        }

        $rows = DB::table('idp_item_competency_gaps')
            ->join('competency_gaps', 'idp_item_competency_gaps.competency_gap_id', '=', 'competency_gaps.id')
            ->join('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->whereIn('idp_item_competency_gaps.idp_item_id', $itemIds)
            ->orderBy('competency_gaps.id')
            ->get([
                'idp_item_competency_gaps.idp_item_id',
                'competency_gaps.id as gap_id',
                'competency_gaps.assessment_id',
                'competency_gaps.competency_id',
                'competency_gaps.expected_level',
                'competency_gaps.actual_level',
                'competencies.name',
            ]);
        if ($rows->isEmpty()) {
            return collect();
        }

        $reviewerKeys = $this->latestFacultyReviewerIndicatorKeys($rows->pluck('assessment_id')->unique()->values());

        return $rows->groupBy('idp_item_id')->map(fn (Collection $skills): array => $skills->map(function (object $row) use ($reviewerKeys): array {
            $expected = $row->expected_level === null ? null : (float) $row->expected_level;
            $actual = $row->actual_level === null ? null : (float) $row->actual_level;

            return [
                'gapId' => (int) $row->gap_id,
                'name' => $row->name,
                'actual' => $actual,
                'expected' => $expected,
                'missingIndicators' => $expected !== null && $actual !== null
                    ? $this->missingIndicatorsForAssessment(
                        (int) $row->assessment_id,
                        (int) $row->competency_id,
                        $expected,
                        $actual,
                        $reviewerKeys->get($row->assessment_id.':'.$row->competency_id),
                        true,
                    )
                    : [],
            ];
        })->values()->all());
    }

    private function idpActivityProgressReviewItems(
        User $reviewer,
        ?array $visibleUserIds = null,
        ?int $assessmentRoundId = null,
    ): array {
        $liveAssignments = $visibleUserIds === null
            ? DB::table('user_reviewer_steps')
                ->where('reviewer_id', $reviewer->id)
                ->where('chain_type', 'idp')
                ->get(['user_id', 'step_order'])
                ->mapWithKeys(fn (object $row): array => ['current:'.$row->user_id => (int) $row->step_order])
            : collect();
        $snapshotAssignments = $visibleUserIds === null
            ? DB::table('user_round_reviewer_steps')
                ->where('reviewer_id', $reviewer->id)
                ->where('chain_type', 'idp')
                ->when($assessmentRoundId, fn ($query) => $query->where('assessment_round_id', $assessmentRoundId))
                ->get(['assessment_round_id', 'user_id', 'step_order'])
                ->mapWithKeys(fn (object $row): array => [$row->assessment_round_id.':'.$row->user_id => (int) $row->step_order])
            : collect();
        $assignments = $liveAssignments->merge($snapshotAssignments);
        $userIds = $visibleUserIds === null
            ? collect([
                ...$liveAssignments->keys()->map(fn (string $key): int => (int) (string) str($key)->after(':')),
                ...$snapshotAssignments->keys()->map(fn (string $key): int => (int) (string) str($key)->after(':')),
            ])->unique()->values()
            : collect($visibleUserIds)->map(fn ($id): int => (int) $id)->unique()->values();
        if ($userIds->isEmpty()) {
            return [];
        }

        $latestItemIds = DB::table('idp_items')
            ->whereNotNull('competency_gap_id')
            ->selectRaw('competency_gap_id, MAX(id) as item_id')
            ->groupBy('competency_gap_id');

        $items = DB::table('competency_gaps')
            ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
            ->join('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->join('users', 'assessments.user_id', '=', 'users.id')
            ->leftJoinSub($latestItemIds, 'latest_idp_items', function ($join): void {
                $join->on('latest_idp_items.competency_gap_id', '=', 'competency_gaps.id');
            })
            ->leftJoin('idp_items', 'latest_idp_items.item_id', '=', 'idp_items.id')
            ->leftJoin('idp_item_completion_submissions', 'idp_items.id', '=', 'idp_item_completion_submissions.idp_item_id')
            ->whereIn('assessments.user_id', $userIds)
            ->when($assessmentRoundId, fn ($query) => $query->where('assessments.assessment_round_id', $assessmentRoundId))
            ->where('competency_gaps.requires_idp', true)
            ->where('competency_gaps.gap', '<', 0)
            ->whereIn('competency_gaps.status', ['approved', 'dean_approved'])
            ->whereIn('assessments.status', ['approved', 'dean_approved'])
            ->select(
                'competency_gaps.id as gap_id',
                'idp_items.id as item_id',
                'idp_items.status as plan_status',
                'idp_items.current_review_step as plan_current_review_step',
                'idp_items.goal',
                'idp_items.success_criteria',
                DB::raw(Competency::DISPLAY_CODE_SQL.' as competency_code'),
                'competencies.name as competency_name',
                'assessments.assessment_round_id',
                'users.id as user_id',
                'users.title as user_title',
                'users.name as user_name',
                'users.position as user_position',
                'users.department as user_department',
                'idp_item_completion_submissions.public_id as completion_public_id',
                'idp_item_completion_submissions.status as completion_status',
                'idp_item_completion_submissions.result as completion_result',
                'idp_item_completion_submissions.current_review_step',
                'idp_item_completion_submissions.submission_version',
                'idp_item_completion_submissions.submitted_at',
                'idp_item_completion_submissions.updated_at as completion_updated_at'
            )
            ->orderBy('users.name')
            ->orderBy('competencies.code')
            ->get();

        $itemIds = $items
            ->filter(fn (object $item): bool => $item->item_id !== null)
            ->pluck('item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $activities = $this->progressActivitiesForItems($itemIds, false);

        $completionIds = DB::table('idp_item_completion_submissions')
            ->whereIn('idp_item_id', $items->pluck('item_id')->filter())
            ->pluck('id', 'idp_item_id');
        $history = DB::table('idp_item_completion_reviews')
            ->leftJoin('users', 'idp_item_completion_reviews.reviewer_id', '=', 'users.id')
            ->whereIn('idp_item_completion_reviews.completion_submission_id', $completionIds->values())
            ->select(
                'idp_item_completion_reviews.completion_submission_id',
                'idp_item_completion_reviews.submission_version',
                'idp_item_completion_reviews.review_step',
                'idp_item_completion_reviews.decision',
                'idp_item_completion_reviews.comment',
                'idp_item_completion_reviews.review_data',
                'idp_item_completion_reviews.decided_at',
                'users.title as reviewer_title',
                'users.name as reviewer_name'
            )
            ->orderBy('idp_item_completion_reviews.id')
            ->get()
            ->groupBy('completion_submission_id');

        $owners = User::query()
            ->whereIn('id', $items->pluck('user_id')->unique())
            ->get()
            ->keyBy('id');
        $reviewerStepsByOwner = $items
            ->unique(fn (object $item): string => $item->assessment_round_id.':'.$item->user_id)
            ->mapWithKeys(function (object $item) use ($owners): array {
                $owner = clone $owners->get((int) $item->user_id);
                $owner->setAttribute('assessment_round_id', (int) $item->assessment_round_id);

                return [$item->assessment_round_id.':'.$item->user_id => $this->reviewerChainPayloadForUser($owner, 'idp')];
            });

        return $this->withFacultyPlanLabels($items->map(function (object $item) use ($assignments, $activities, $completionIds, $history, $reviewerStepsByOwner, $visibleUserIds, $owners): array {
            $itemId = $item->item_id ? (int) $item->item_id : null;
            $planApproved = $item->plan_status === 'approved';
            $completionId = $itemId ? ($completionIds[$itemId] ?? null) : null;
            $itemActivities = $itemId ? ($activities[$itemId] ?? []) : [];
            if (! $planApproved) {
                $itemActivities = array_map(fn (array $activity): array => [
                    ...$activity,
                    'updates' => [],
                    'completion' => null,
                ], $itemActivities);
            }
            $completionStatus = $planApproved ? ($item->completion_status ?: 'in_progress') : 'not_started';
            $schedule = $this->idpSchedulePayload($planApproved ? $itemActivities : [], $completionStatus, $item->submitted_at);
            $assignmentKey = $item->assessment_round_id.':'.$item->user_id;
            $reviewerStep = (int) ($assignments[$assignmentKey] ?? $assignments['current:'.$item->user_id] ?? 0);
            $ownerReviewers = collect($reviewerStepsByOwner->get($assignmentKey, []));
            $firstReviewerStep = (int) ($ownerReviewers->min('step') ?? 0);
            $planReviewStep = preg_match('/^review_step_(\d+)$/', (string) $item->plan_status, $planStepMatch)
                ? (int) ($item->plan_current_review_step ?: $planStepMatch[1])
                : null;
            $planReviewer = $planReviewStep ? $ownerReviewers->firstWhere('step', $planReviewStep) : null;
            $currentReviewer = $item->current_review_step
                ? $ownerReviewers->firstWhere('step', (int) $item->current_review_step)
                : null;
            $owner = $owners->get((int) $item->user_id);
            $organization = $owner ? $this->organizationPresenter->forUser($owner)['display'] : '';

            return [
                'id' => $itemId ?? 'gap-'.(int) $item->gap_id,
                'itemId' => $itemId,
                'competencyGapId' => (int) $item->gap_id,
                'planStatus' => $item->plan_status ?: 'not_started',
                'planCurrentReviewStep' => $planReviewStep,
                'planCurrentReviewerName' => $planReviewer['name'] ?? null,
                'completionPublicId' => $planApproved ? $item->completion_public_id : null,
                'completionStatus' => $completionStatus,
                'completionResult' => $planApproved ? $item->completion_result : null,
                'submissionVersion' => $planApproved ? (int) ($item->submission_version ?? 0) : 0,
                'currentReviewStep' => $planApproved && $item->current_review_step ? (int) $item->current_review_step : null,
                'currentReviewerName' => $planApproved ? ($currentReviewer['name'] ?? null) : null,
                'canReview' => $visibleUserIds === null
                    && $planApproved
                    && filled($item->completion_public_id)
                    && $reviewerStep === $firstReviewerStep
                    && $item->completion_status === 'review_step_'.$reviewerStep,
                'userId' => (int) $item->user_id,
                'userName' => trim(($item->user_title ?: '').$item->user_name),
                'userPosition' => $item->user_position ?: $organization,
                'userDepartment' => $organization,
                'competencyCode' => $item->competency_code,
                'competencyName' => $item->competency_name,
                'goal' => $item->goal ?? '',
                'successCriteria' => $item->success_criteria ?? '',
                'submittedAt' => $planApproved ? $this->isoUtcTimestamp($item->submitted_at) : null,
                'completionUpdatedAt' => $planApproved ? $this->isoUtcTimestamp($item->completion_updated_at) : null,
                ...$schedule,
                'activities' => $itemActivities,
                'reviewHistory' => ($planApproved && $completionId ? ($history[$completionId] ?? collect()) : collect())->map(fn (object $review): array => [
                    'submissionVersion' => (int) $review->submission_version,
                    'reviewStep' => (int) $review->review_step,
                    'reviewerName' => trim(($review->reviewer_title ?: '').$review->reviewer_name),
                    'decision' => $review->decision,
                    'comment' => $review->comment ?? '',
                    'reviewData' => $this->decodeJsonObject($review->review_data ?? null),
                    'decidedAt' => $this->isoUtcTimestamp($review->decided_at),
                ])->values()->all(),
            ];
        })->sort(function (array $left, array $right): int {
            if ($left['isOverdue'] !== $right['isOverdue']) {
                return $left['isOverdue'] ? -1 : 1;
            }

            return [$left['dueDate'] ?: '9999-12-31', $left['userName'], $left['competencyCode']]
                <=> [$right['dueDate'] ?: '9999-12-31', $right['userName'], $right['competencyCode']];
        })->values()->all(), 'itemId', hideCoveredGapsWithoutItem: true);
    }

    private function idpSchedulePayload(array $activities, string $completionStatus, ?string $submittedAt): array
    {
        $dueDate = collect($activities)
            ->pluck('endDate')
            ->filter(fn ($date): bool => filled($date))
            ->map(fn ($date): string => substr((string) $date, 0, 10))
            ->sort()
            ->last();

        if (! $dueDate) {
            return [
                'dueDate' => null,
                'isOverdue' => false,
                'daysOverdue' => 0,
                'submittedLateByDays' => 0,
            ];
        }

        $timezone = config('app.timezone', 'Asia/Bangkok');
        $deadline = Carbon::createFromFormat('Y-m-d', $dueDate, $timezone)->startOfDay();
        $today = Carbon::today($timezone);
        $isWaitingForReview = preg_match('/^review_step_\d+$/', $completionStatus) === 1;
        $employeeStillOwnsAction = ! $isWaitingForReview && $completionStatus !== 'approved';
        $isOverdue = $employeeStillOwnsAction && $today->greaterThan($deadline);
        $submittedDate = $submittedAt ? Carbon::parse($submittedAt)->setTimezone($timezone)->startOfDay() : null;

        return [
            'dueDate' => $dueDate,
            'isOverdue' => $isOverdue,
            'daysOverdue' => $isOverdue ? $deadline->diffInDays($today) : 0,
            'submittedLateByDays' => $submittedDate?->greaterThan($deadline)
                ? $deadline->diffInDays($submittedDate)
                : 0,
        ];
    }

    private function currentUserApprovedIdpActivities(User $user, ?int $assessmentRoundId): array
    {
        $assessmentRoundId ??= DB::table('idps')
            ->join('idp_items', 'idps.id', '=', 'idp_items.idp_id')
            ->join('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
            ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
            ->where('idps.user_id', $user->id)
            ->orderByDesc('idps.id')
            ->value('assessments.assessment_round_id');

        if (! $assessmentRoundId) {
            return [];
        }

        $activityRows = DB::table('idp_activities')
            ->join('idp_items', 'idp_activities.idp_item_id', '=', 'idp_items.id')
            ->join('idps', 'idp_items.idp_id', '=', 'idps.id')
            ->join('competency_gaps', 'idp_items.competency_gap_id', '=', 'competency_gaps.id')
            ->join('assessments', 'competency_gaps.assessment_id', '=', 'assessments.id')
            ->join('competencies', 'competency_gaps.competency_id', '=', 'competencies.id')
            ->leftJoin('learning_method_types', 'idp_activities.method_type_id', '=', 'learning_method_types.id')
            ->where('idps.user_id', $user->id)
            ->where('assessments.assessment_round_id', $assessmentRoundId)
            ->where('idp_items.status', 'approved')
            ->select(
                'idp_activities.id',
                'learning_method_types.key as method_key',
                'idp_activities.idp_item_id',
                'idp_activities.activity_name',
                'idp_activities.weight_percent',
                'idp_activities.start_date',
                'idp_activities.end_date',
                'idp_activities.document_reference_number',
                'idp_activities.form_code',
                'idp_activities.form_details',
                'idp_activities.status as activity_status',
                'idp_items.goal',
                'idp_items.success_criteria',
                'competency_gaps.expected_level',
                'competency_gaps.actual_level',
                'competency_gaps.gap',
                DB::raw(Competency::DISPLAY_CODE_SQL.' as competency_code'),
                'competencies.name as competency_name'
            )
            ->orderBy('competencies.code')
            ->orderBy('idp_activities.id')
            ->get();

        $progress = $this->progressActivitiesForItems(
            $activityRows->pluck('idp_item_id')->unique()->map(fn ($id): int => (int) $id)->all(),
            false
        );
        $progressByActivity = collect($progress)->flatten(1)->keyBy('id');

        return $this->withFacultyPlanLabels($activityRows->map(function (object $activity) use ($progressByActivity): array {
            $activityProgress = $progressByActivity[(int) $activity->id] ?? [];

            return [
                'id' => (int) $activity->id,
                'idpItemId' => (int) $activity->idp_item_id,
                'competencyCode' => $activity->competency_code,
                'competencyName' => $activity->competency_name,
                'name' => $activity->activity_name,
                'weightPercent' => (float) ($activity->weight_percent ?? 0),
                'startDate' => $activity->start_date,
                'endDate' => $activity->end_date,
                'documentReferenceNumber' => $activity->document_reference_number ?? '',
                'formCode' => $activity->form_code ?? '',
                'methodKey' => $activity->method_key ?? '',
                'planDetails' => $this->decodeJsonObject($activity->form_details ?? null),
                'activityStatus' => $activity->activity_status ?? 'planned',
                'goal' => $activity->goal ?? '',
                'successCriteria' => $activity->success_criteria ?? '',
                'expectedLevel' => (float) ($activity->expected_level ?? 0),
                'actualLevel' => (float) ($activity->actual_level ?? 0),
                'gap' => (float) ($activity->gap ?? 0),
                'updates' => $activityProgress['updates'] ?? [],
                'completion' => $activityProgress['completion'] ?? null,
            ];
        })->values()->all(), 'idpItemId');
    }

    private function progressActivitiesForItems(array $itemIds, bool $includeDrafts): array
    {
        if ($itemIds === []) {
            return [];
        }

        $activities = DB::table('idp_activities')->whereIn('idp_item_id', $itemIds)
            ->orderBy('id')->get(['id', 'idp_item_id', 'activity_name', 'form_code', 'form_details', 'start_date', 'end_date']);
        $activityIds = $activities->pluck('id');
        $updatesQuery = DB::table('idp_activity_updates')->whereIn('activity_id', $activityIds);
        if (! $includeDrafts) {
            $updatesQuery->where('status', 'submitted');
        }
        $updates = $updatesQuery->orderBy('period_start')->orderBy('id')->get();

        $evidences = DB::table('idp_activity_update_evidences')
            ->whereIn('activity_update_id', $updates->pluck('id'))->orderBy('id')->get()->groupBy('activity_update_id');
        $completions = DB::table('idp_item_completion_submissions')
            ->whereIn('idp_item_id', $itemIds)->get()->keyBy('idp_item_id');
        $completionReviewRows = DB::table('idp_item_completion_reviews')
            ->leftJoin('users', 'idp_item_completion_reviews.reviewer_id', '=', 'users.id')
            ->whereIn('idp_item_completion_reviews.completion_submission_id', $completions->pluck('id'))
            ->select(
                'idp_item_completion_reviews.id',
                'idp_item_completion_reviews.completion_submission_id',
                'idp_item_completion_reviews.submission_version',
                'idp_item_completion_reviews.review_step',
                'idp_item_completion_reviews.decision',
                'idp_item_completion_reviews.comment',
                'idp_item_completion_reviews.review_data',
                'idp_item_completion_reviews.decided_at',
                'users.title as reviewer_title',
                'users.name as reviewer_name'
            )
            ->orderByDesc('idp_item_completion_reviews.id')
            ->get();
        $completionReviews = $completionReviewRows
            ->unique('completion_submission_id')
            ->keyBy('completion_submission_id');
        $completionReviewHistory = $completionReviewRows
            ->groupBy('completion_submission_id')
            ->map(fn ($reviews) => $reviews->reverse()->values());
        $ownerIdsByItem = DB::table('idp_items')
            ->join('idps', 'idp_items.idp_id', '=', 'idps.id')
            ->whereIn('idp_items.id', $itemIds)
            ->pluck('idps.user_id', 'idp_items.id');
        $reviewerStepsByOwner = User::query()
            ->whereIn('id', $ownerIdsByItem->values()->unique())
            ->get()
            ->mapWithKeys(fn (User $owner): array => [
                $owner->id => $this->reviewerChainPayloadForUser($owner, 'idp'),
            ]);

        return $activities->groupBy('idp_item_id')->map(function ($itemActivities, $itemId) use ($updates, $evidences, $completions, $completionReviews, $completionReviewHistory, $ownerIdsByItem, $reviewerStepsByOwner): array {
            $completion = $completions[$itemId] ?? null;
            $completionReview = $completion ? ($completionReviews[$completion->id] ?? null) : null;
            $reviewData = $completionReview ? $this->decodeJsonObject($completionReview->review_data ?? null) : [];
            $ownerId = (int) ($ownerIdsByItem[$itemId] ?? 0);
            $currentReviewer = $completion
                ? collect($reviewerStepsByOwner->get($ownerId, []))->firstWhere('step', (int) $completion->current_review_step)
                : null;

            $reviewHistory = $completion
                ? ($completionReviewHistory[$completion->id] ?? collect())
                : collect();

            return $itemActivities->map(function (object $activity) use ($updates, $evidences, $completion, $completionReview, $reviewData, $currentReviewer, $reviewHistory): array {
                return [
                    'id' => (int) $activity->id,
                    'name' => $activity->activity_name ?: 'กิจกรรมพัฒนา',
                    'formCode' => $activity->form_code ?: '',
                    'planDetails' => $this->decodeJsonObject($activity->form_details ?? null),
                    'startDate' => $activity->start_date ?: '',
                    'endDate' => $activity->end_date ?: '',
                    'updates' => $updates->where('activity_id', $activity->id)->map(function (object $update) use ($evidences): array {
                        return [
                            'publicId' => $update->public_id,
                            'topicIndex' => (int) ($update->topic_index ?? 0),
                            'periodStart' => $update->period_start ?: '',
                            'periodEnd' => $update->period_end ?: '',
                            'progressNote' => $update->progress_note ?: '',
                            'status' => $update->status,
                            'submittedAt' => $this->isoUtcTimestamp($update->submitted_at),
                            'evidences' => ($evidences[$update->id] ?? collect())->map(fn (object $evidence): array => [
                                'publicId' => $evidence->public_id,
                                'kind' => $evidence->kind,
                                'name' => $evidence->original_name ?: ($evidence->description ?: 'หลักฐานประกอบ'),
                                'description' => $evidence->description ?: '',
                                'url' => $evidence->kind === 'link'
                                    ? $evidence->url
                                    : route('idp-progress.evidence.show', ['evidence' => $evidence->public_id]),
                            ])->values()->all(),
                        ];
                    })->values()->all(),
                    'completion' => $completion ? [
                        'publicId' => $completion->public_id,
                        'status' => $completion->status,
                        'result' => $completion->result,
                        'currentReviewStep' => $completion->current_review_step ? (int) $completion->current_review_step : null,
                        'currentReviewerName' => $currentReviewer['name'] ?? null,
                        'submissionVersion' => (int) $completion->submission_version,
                        'submittedAt' => $this->isoUtcTimestamp($completion->submitted_at),
                        'approvedAt' => $this->isoUtcTimestamp($completion->approved_at),
                        'updatedAt' => $this->isoUtcTimestamp($completion->updated_at),
                        'reviewHistory' => $reviewHistory->map(fn (object $review): array => [
                            'submissionVersion' => (int) $review->submission_version,
                            'reviewStep' => (int) $review->review_step,
                            'reviewerName' => trim(($review->reviewer_title ?: '').$review->reviewer_name),
                            'decision' => $review->decision,
                            'comment' => $review->comment ?: '',
                            'reviewData' => $this->decodeJsonObject($review->review_data ?? null),
                            'decidedAt' => $this->isoUtcTimestamp($review->decided_at),
                        ])->values()->all(),
                        'review' => $completionReview ? [
                            'reviewerName' => trim(($completionReview->reviewer_title ?: '').$completionReview->reviewer_name),
                            'decision' => $completionReview->decision,
                            'comment' => $completionReview->comment ?: '',
                            'operationStatus' => $reviewData['operationStatus'] ?? null,
                            'operationReason' => $reviewData['operationReason'] ?? '',
                            'achievementStatus' => $reviewData['achievementStatus'] ?? null,
                            'achievementNote' => $reviewData['achievementNote'] ?? '',
                            'decidedAt' => $this->isoUtcTimestamp($completionReview->decided_at),
                        ] : null,
                    ] : null,
                ];
            })->values()->all();
        })->all();
    }

    private function activeRoundId(): ?int
    {
        if ($this->activeRoundIdResolved) {
            return $this->activeRoundIdCache;
        }

        $roundId = DB::table('assessment_rounds')
            ->where('is_active', true)
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->value('id');

        $this->activeRoundIdResolved = true;

        return $this->activeRoundIdCache = $roundId ? (int) $roundId : null;
    }

    /**
     * Round shown as "current" on self-service result pages: the active round, else the latest one.
     */
    private function employmentTypesPayload(): array
    {
        if (! $this->schemaHasTable('employment_types')) {
            return [];
        }

        return DB::table('employment_types')
            ->orderBy('sort_order')->orderBy('name_th')
            ->get(['id', 'key', 'name_th', 'name_en', 'is_active'])
            ->map(fn (object $type): array => [
                'id' => (int) $type->id,
                'key' => $type->key,
                'name_th' => $type->name_th,
                'name_en' => $type->name_en,
                'isActive' => (bool) $type->is_active,
            ])->all();
    }
    private function resolveReviewRoundId(Request $request): ?int
    {
        $requested = (int) $request->integer('round');

        if ($requested > 0 && DB::table('assessment_rounds')->where('id', $requested)->exists()) {
            return $requested;
        }

        return $this->currentRoundId();
    }

    private function reviewRoundsPayload(): array
    {
        return DB::table('assessment_rounds')
            ->orderByDesc('year')->orderByDesc('id')
            ->get(['id', 'name', 'year', 'is_active'])
            ->map(fn ($round): array => [
                'id' => (int) $round->id,
                'name' => (string) $round->name,
                'year' => $round->year,
                'isActive' => (bool) $round->is_active,
            ])->all();
    }
    private function currentRoundId(): ?int
    {
        $roundId = $this->activeRoundId()
            ?? DB::table('assessment_rounds')->orderByDesc('year')->orderByDesc('id')->value('id');

        return $roundId ? (int) $roundId : null;
    }

    private function schemaHasTable(string $table): bool
    {
        return $this->schemaTableCache[$table] ??= Schema::hasTable($table);
    }

    private function schemaHasColumn(string $table, string $column): bool
    {
        $cacheKey = $table.'.'.$column;

        return $this->schemaColumnCache[$cacheKey] ??= Schema::hasColumn($table, $column);
    }

    private function roleKeyFromId(int $roleId): string
    {
        $roleKey = DB::table('roles')->where('id', $roleId)->value('key');

        return $roleKey ? $this->normalizeRoleKey($roleKey) : 'employee';
    }

    private function roleKeyForUser(User $user): string
    {
        $roleKey = $user->relationLoaded('role')
            ? $user->role?->key
            : DB::table('roles')->where('id', $user->role_id)->value('key');

        return $this->normalizeRoleKey($roleKey ?: $this->roleKeyFromId($user->role_id));
    }

    private function rolesPayload()
    {

        return DB::table('roles')
            ->orderBy('id')
            ->get(['id', 'key', 'name_th', 'name_en'])
            ->map(fn (object $role) => [
                'id' => $role->id,
                'key' => $role->key,
                'label' => $role->name_th,
                'labelEn' => $role->name_en,
            ]);
    }

    private function roleIdByKey(string $roleKey): ?int
    {
        return DB::table('roles')->where('key', $roleKey)->value('id');
    }

    private function learningCatalogItems()
    {
        $competencyIdsByCatalog = DB::table('learning_catalog_competency')
            ->select('learning_catalog_id', 'competency_id')
            ->orderBy('competency_id')
            ->get()
            ->groupBy('learning_catalog_id')
            ->map(fn ($items) => $items->pluck('competency_id')->values());
        $formCodesByDeliveryType = $this->schemaHasColumn('learning_catalog_delivery_types', 'form_code')
            ? DB::table('learning_catalog_delivery_types')->pluck('form_code', 'key')
            : collect(['e_learning' => 'form_10_training', 'in_class' => 'form_10_training']);

        $columns = [
            'learning_catalogs.id',
            'learning_catalogs.code',
            'learning_catalogs.name',
            'learning_catalogs.delivery_type',
            'learning_catalogs.source_type',
            'learning_catalogs.provider',
            'learning_catalogs.cost',
            'learning_catalogs.hours',
            'learning_catalogs.expected_levels',
            'learning_catalogs.description',
            'learning_catalogs.is_active',
            'learning_method_types.key as method_key',
            'learning_method_types.label as method_label',
        ];

        return DB::table('learning_catalogs')
            ->leftJoin('learning_method_types', 'learning_catalogs.method_type_id', '=', 'learning_method_types.id')
            ->select($columns)
            ->orderBy('learning_catalogs.name')
            ->get()
            ->map(fn (object $item) => [
                'id' => $item->id,
                'code' => $item->code ?? '',
                'name' => $item->name,
                'methodKey' => $item->method_key,
                'methodLabel' => $item->method_label,
                'deliveryType' => $item->delivery_type ?? 'e_learning',
                'formCode' => $formCodesByDeliveryType[$item->delivery_type ?? 'e_learning'] ?? 'form_10_training',
                'sourceType' => $item->source_type ?? 'internal',
                'provider' => $item->provider ?? '',
                'cost' => $item->cost,
                'hours' => $item->hours,
                'expectedLevels' => $this->decodeExpectedLevels($item->expected_levels),
                'competencyIds' => $competencyIdsByCatalog[$item->id] ?? [],
                'description' => $item->description ?? '',
                'isActive' => (bool) $item->is_active,
            ]);
    }

    private function decodeExpectedLevels($levels): array
    {
        if (! $levels) {
            return [];
        }

        $decoded = is_string($levels) ? json_decode($levels, true) : $levels;

        return collect(is_array($decoded) ? $decoded : [])
            ->map(fn ($level) => (int) $level)
            ->filter(fn ($level) => $level >= 1 && $level <= 5)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    private function idpLearningMethods()
    {
        $columns = ['id', 'focus_type', 'title', 'template_file_name', 'is_active'];
        if ($this->schemaHasColumn('idp_learning_methods', 'form_code')) {
            $columns[] = 'form_code';
        }

        return DB::table('idp_learning_methods')
            ->select($columns)
            ->whereIn('focus_type', ['experiential', 'social'])
            ->orderBy('focus_type')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (object $item) => [
                'id' => $item->id,
                'focusType' => $item->focus_type,
                'title' => $item->title,
                'formCode' => $item->form_code ?? '',
                'templateFileName' => $item->template_file_name ?? '',
                'isActive' => (bool) $item->is_active,
            ]);
    }

    private function idpDeliveryTypeSettings(): array
    {
        $defaults = [
            'e_learning' => [
                'value' => 'e_learning',
                'code' => '',
                'label' => 'การฝึกอบรมออนไลน์ (e-Learning)',
                'formCode' => 'form_9_field_trip',
            ],
            'in_class' => [
                'value' => 'in_class',
                'code' => '',
                'label' => 'การฝึกอบรมในห้องเรียน (In Class Training)',
                'formCode' => 'form_10_training',
            ],
        ];

        if (! $this->schemaHasTable('learning_catalog_delivery_types')) {
            return array_values($defaults);
        }

        $deliveryColumns = ['key', 'code', 'name_th', 'name_en', 'is_active'];
        if ($this->schemaHasColumn('learning_catalog_delivery_types', 'form_code')) {
            $deliveryColumns[] = 'form_code';
        }

        $deliveryTypes = DB::table('learning_catalog_delivery_types')
            ->whereIn('key', array_keys($defaults))
            ->get($deliveryColumns)
            ->keyBy('key');

        return collect($defaults)
            ->map(function (array $item, string $deliveryType) use ($deliveryTypes) {
                $row = $deliveryTypes[$deliveryType] ?? null;

                return [
                    ...$item,
                    'code' => $row->code ?? $item['code'],
                    'label' => $row
                        ? trim($row->name_th.' '.($row->name_en ? "({$row->name_en})" : ''))
                        : $item['label'],
                    'formCode' => $row->form_code ?? 'form_10_training',
                    'isActive' => $row ? (bool) $row->is_active : true,
                ];
            })
            ->values()
            ->all();
    }
}
