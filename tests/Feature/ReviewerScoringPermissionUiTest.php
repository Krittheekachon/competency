<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\BuildsFacultyAssessment;
use Tests\TestCase;

/** The reviewer screen enables score editing only for the types the admin granted on that reviewer's step. */
class ReviewerScoringPermissionUiTest extends TestCase
{
    use BuildsFacultyAssessment;
    use RefreshDatabase;

    public function test_all_director_reviewers_can_score_every_type_without_individual_grants(): void
    {
        $director = User::factory()->create(['role_id' => $this->roleId('director')]);
        $first = User::factory()->create(['role_id' => $this->roleId('employee')]);
        $second = User::factory()->create(['role_id' => $this->roleId('employee')]);
        $outsider = User::factory()->create();
        $this->assignReviewer($director, $first, 1, 'CC');
        $this->assignReviewer($director, $second, 2);

        $permissions = app(\App\Services\FacultyAssessmentPermissionResolver::class);
        foreach (['CC', 'MC', 'FC1', 'FC2'] as $type) {
            $this->assertTrue($permissions->canScore($first, $director, $type));
            $this->assertTrue($permissions->canScore($second, $director, $type));
            $this->assertFalse($permissions->canScore($outsider, $director, $type));
        }
    }

    public function test_can_edit_score_flag_follows_the_grant_per_reviewer_and_type(): void
    {
        $roundId = $this->activeFacultyRound();
        $employee = User::factory()->create(['role_id' => $this->roleId('employee')]);
        $scorer = User::factory()->create(['role_id' => $this->roleId('employee')]);
        $approver = User::factory()->create(['role_id' => $this->roleId('employee')]);
        [$ccId] = $this->makeAssessable($employee, $roundId);
        $this->assignReviewer($employee, $scorer, 1, 'CC');
        $this->assignReviewer($employee, $approver, 2);
        $this->submittedAssessment($employee, $roundId, $ccId, 2);

        $flag = function (User $reviewer) use ($ccId): ?bool {
            $this->actingAs($reviewer);
            $items = null;
            $this->get('/dashboard')->assertOk()->assertInertia(function ($page) use (&$items): void {
                $items = $page->toArray()['props']['assessmentApprovalModule']['items'] ?? [];
            });
            foreach ($items as $item) {
                foreach ($item['allCompetencies'] as $gap) {
                    if ((int) ($gap['id'] ?? $gap['competencyId'] ?? 0) === $ccId || ($gap['t'] ?? '') === 'CC') {
                        return $gap['canEditScore'];
                    }
                }
            }

            return null;
        };

        $this->assertTrue($flag($scorer), 'granted CC reviewer may edit CC scores');
        $this->assertFalse($flag($approver), 'reviewer without a grant is approval only');
    }
}
