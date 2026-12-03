// Adapt parallel work to the same person list and competency dialogs as other staff.
export function directorAssessmentRoster(batches = []) {
    const people = new Map();
    const assignedTopics = new Map();
    for (const batch of batches) {
        if (!['reviewer', 'dean'].includes(batch.actorRole)) continue;
        const key = `director-${batch.userId}`;
        if (!people.has(key)) people.set(key, {
            sso: key, db_id: batch.userId, t: '', n: batch.name, roundName: batch.roundName || '',
            p: batch.directorPosition || 'ผู้อำนวยการ', approvalOrg: batch.directorOrganization || '-',
            results: [], hasSubmittedAssessment: true, hasReviewableCompetencies: true,
            submittedAt: batch.submittedAt || '-', approvalTotalSteps: 2,
            assessmentAssignment: { isPending: false, isApproved: false },
        });
        const person = people.get(key);
        if (batch.roundName && person.roundName && person.roundName !== batch.roundName) person.roundName = 'หลายรอบ';
        else if (batch.roundName && !person.roundName) person.roundName = batch.roundName;
        if (!assignedTopics.has(key)) assignedTopics.set(key, batch.allTopics || []);
        const actionable = batch.actorRole === 'reviewer' ? batch.canReview === true : batch.canFinalize === true;
        const approved = batch.status === 'approved';
        const returned = batch.status === 'paused';
        const status = { label: actionable ? 'รอคุณประเมิน' : approved ? 'อนุมัติแล้ว' : returned ? 'ส่งกลับแก้ไข' : 'อยู่ระหว่างประเมิน',
            cls: actionable ? 'by' : approved ? 'bg' : returned ? 'br' : 'bgr',
            key: approved ? 'approved' : 'in_progress', isCurrentReviewer: actionable };
        const item = { ...(batch.allTopics || []).find(topic => Number(topic.competencyId) === Number(batch.competencyId)), ...(batch.items?.[0] || {}) };
        const showResults = batch.actorRole === 'dean' && batch.canViewResults === true
            && batch.totalCount >= 2 && batch.completedCount === batch.totalCount;
        person.results.push({
            id: batch.competencyId, competencyId: batch.competencyId, title: batch.competencyName,
            code: item.code || '', group: item.group || '', assessmentId: item.assessmentId,
            expected: item.expectedLevel ?? item.expected, selfScore: item.selfScore,
            hasAssessment: true, status: batch.status, canEditScore: Boolean(item.assessmentId),
            assessmentMethod: item.method || 'university',
            levels: (item.levels || []).map(level => ({ ...level, lvl: level.level })),
            checkedIndicatorKeys: [...(item.ownReview?.checked || item.checked || [])],
            note: item.ownReview?.comment || '', levelEvidences: item.evidences || [],
            workflowStatus: { ...status, totalSteps: 2, timeline: [
                ...(batch.reviewerProgress || []).map(reviewer => ({
                    kind: `reviewer-${reviewer.id}`, step: 1, name: reviewer.name,
                    label: 'ผู้ประเมินร่วม', state: reviewer.submitted ? 'complete' : 'active',
                })),
                { kind: 'final', step: 2, name: batch.finalReviewerName || 'ผู้อนุมัติผลลำดับสุดท้าย',
                    label: 'อนุมัติผลการประเมิน', state: approved ? 'complete' : batch.status === 'dean_pending' ? 'active' : 'waiting' },
            ] },
            parallel: { batchId: batch.id, actorRole: batch.actorRole, actionable,
                reviewerResults: showResults ? item.reviewerResults || [] : [],
                temporaryAverage: showResults ? item.temporaryAverage : null },
        });
        person.assessmentAssignment.isPending ||= actionable;
    }
    return [...people.values()].map(person => {
        const submittedIds = new Set(person.results.map(row => Number(row.competencyId)));
        for (const topic of assignedTopics.get(person.sso) || []) {
            if (submittedIds.has(Number(topic.competencyId))) continue;
            person.results.push({
                id: topic.competencyId, competencyId: topic.competencyId, title: topic.name,
                code: topic.code, group: topic.group, expected: topic.expectedLevel,
                hasAssessment: false, status: 'draft', canEditScore: false,
                assessmentMethod: topic.method,
                levels: (topic.levels || []).map(level => ({ ...level, lvl: level.level })),
                checkedIndicatorKeys: [], note: '', levelEvidences: [],
                workflowStatus: { label: 'ยังไม่ประเมินตนเอง', cls: 'bgr', key: 'draft', isCurrentReviewer: false, totalSteps: 2, timeline: [] },
                parallel: { batchId: null, actionable: false, reviewerResults: [], temporaryAverage: null },
            });
        }
        const order = new Map((assignedTopics.get(person.sso) || []).map((topic, index) => [Number(topic.competencyId), index]));
        person.results.sort((a, b) => (order.get(Number(a.competencyId)) ?? Infinity) - (order.get(Number(b.competencyId)) ?? Infinity));
        person.assessmentAssignment.isApproved = person.results.every(row => row.status === 'approved');
        person.statusMeta = person.assessmentAssignment.isPending ? { label: 'รอคุณประเมิน', cls: 'by', key: 'pending' }
            : person.assessmentAssignment.isApproved ? { label: 'อนุมัติแล้ว', cls: 'bg', key: 'approved' }
                : { label: 'อยู่ระหว่างประเมิน', cls: 'bgr', key: 'in_progress' };
        return person;
    });
}

export function directorAssessmentDecision(row, decision, checked, comment) {
    if (decision !== 'approve') throw new Error('การประเมินผู้อำนวยการส่งต่อได้เท่านั้น');
    return {
        action: row.parallel.actorRole === 'dean' ? 'finalize' : 'save-review',
        batchId: row.parallel.batchId,
        payload: { items: [{ assessment_id: row.assessmentId, checked, comment }],
            ...(row.parallel.actorRole === 'reviewer' ? { submit: true } : {}) },
    };
}
