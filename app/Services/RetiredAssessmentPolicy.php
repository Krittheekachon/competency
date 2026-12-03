<?php

namespace App\Services;

class RetiredAssessmentPolicy
{
    // [TODO-CONFIRM] Bom/HR must confirm this policy before phase 2 applies it to result totals.
    public function canReview(string $status): bool
    {
        return in_array($status, ['self_submitted', 'unit_evaluated', 'dept_evaluated', 'evidence_required', 'approved', 'dean_approved'], true)
            || preg_match('/^review_step_[1-9][0-9]*$/', $status) === 1;
    }

    public function countsInResults(string $status): bool
    {
        return $this->canReview($status);
    }
}
