import assert from 'node:assert/strict';
import { test } from 'node:test';
import { readFileSync } from 'node:fs';
import { directorAssessmentRoster, directorAssessmentDecision } from '../../resources/js/utils/directorAssessmentRoster.js';
import { isPendingAssessmentReview } from '../../resources/js/utils/assessmentReviewRoster.js';

const topic = { competencyId: 12, assessmentId: 25, name: 'Leadership', method: 'faculty', expectedLevel: 4,
    checked: ['12:8:0'], levels: [{ id: 8, level: 1, indicators: [{ key: '12:8:0', description: 'Behavior' }] }],
    reviewerResults: [{ reviewerId: 8, score: 5, comment: 'Private peer comment' }], temporaryAverage: 5 };
const batch = { id: 4, userId: 20, name: 'Director', roundId: 2, competencyId: 12, competencyName: 'Leadership',
    actorRole: 'reviewer', canReview: true, status: 'parallel_pending', completedCount: 0, totalCount: 4,
    reviewerProgress: [{ id: 8, name: 'Reviewer', submitted: false }], items: [topic] };

test('all assigned topics appear with draft status while only submitted topics are actionable', () => {
    const definitions = [
        { competencyId: 10, name: 'Unsent topic', code: 'CC-10', group: 'CC', expectedLevel: 3, method: 'faculty', levels: topic.levels },
        { competencyId: 12, name: 'Leadership', expectedLevel: 4 },
    ];
    const [person] = directorAssessmentRoster([{ ...batch, allTopics: definitions }]);
    assert.equal(person.results.length, 2);
    const [unsent, submitted] = person.results;
    assert.equal(unsent.title, 'Unsent topic');
    assert.equal(unsent.status, 'draft');
    assert.equal(unsent.workflowStatus.label, 'ยังไม่ประเมินตนเอง');
    assert.equal(unsent.expected, 3);
    assert.equal(unsent.hasAssessment, false);
    assert.equal(unsent.parallel.actionable, false);
    assert.equal(unsent.parallel.batchId, null);
    assert.deepEqual(unsent.checkedIndicatorKeys, []);
    assert.equal(submitted.parallel.actionable, true);
    // Approving the one submitted topic must not mark the whole person's work complete.
    const [partial] = directorAssessmentRoster([{ ...batch, status: 'approved', canReview: false, allTopics: definitions }]);
    assert.equal(partial.assessmentAssignment.isApproved, false);
    const [both] = directorAssessmentRoster([
        { ...batch, allTopics: definitions },
        { ...batch, id: 6, competencyId: 10, competencyName: 'Unsent topic', allTopics: definitions },
    ]);
    assert.equal(both.results.length, 2);
    assert.ok(both.results.every(row => row.hasAssessment));
});

test('multiple director competencies become one person in the standard pending roster', () => {
    const rows = directorAssessmentRoster([batch, { ...batch, id: 5, competencyId: 13, competencyName: 'Service' }]);
    assert.equal(rows.length, 1);
    assert.equal(rows[0].results.length, 2);
    assert.ok(isPendingAssessmentReview(rows[0]));
    assert.equal(rows[0].results[0].levels[0].lvl, 1);
    assert.deepEqual(rows[0].results[0].checkedIndicatorKeys, ['12:8:0']);
    assert.ok(!JSON.stringify(rows).includes('Private peer comment'));
});

test('each competency keeps its own action permission and revision batch', () => {
    const [person] = directorAssessmentRoster([batch, { ...batch, id: 7, competencyId: 13, canReview: false }]);
    assert.equal(person.results[0].parallel.actionable, true);
    assert.equal(person.results[1].parallel.actionable, false);
    const [tracking] = directorAssessmentRoster([{ ...batch, canReview: false }]);
    assert.equal(isPendingAssessmentReview(tracking), false);
});

test('final reviewer cannot see peer results or act until this topic has all reviews', () => {
    const pending = { ...batch, actorRole: 'dean', canFinalize: false, canViewResults: true, completedCount: 3 };
    const [person] = directorAssessmentRoster([pending]);
    assert.equal(person.results[0].parallel.actionable, false);
    assert.deepEqual(person.results[0].parallel.reviewerResults, []);
    const [ready] = directorAssessmentRoster([{ ...pending, completedCount: 4, canFinalize: true }]);
    assert.deepEqual(ready.results[0].parallel.reviewerResults, topic.reviewerResults);
    assert.equal(ready.results[0].parallel.temporaryAverage, 5);
});

test('shared dialog actions send only the selected topic to the appropriate parallel endpoint', () => {
    const [person] = directorAssessmentRoster([batch]);
    const row = person.results[0];
    assert.deepEqual(directorAssessmentDecision(row, 'approve', [], 'My comment'), {
        action: 'save-review', batchId: 4,
        payload: { items: [{ assessment_id: 25, checked: [], comment: 'My comment' }], submit: true },
    });
    assert.throws(() => directorAssessmentDecision(row, 'reject', [], 'Return'), /ส่งต่อ/);
    assert.equal(directorAssessmentDecision({ ...row, parallel: { ...row.parallel, actorRole: 'dean' } }, 'approve', [], '').action, 'finalize');
});

test('director approval uses the existing staff person list and dialogs', () => {
    const head = readFileSync(new URL('../../resources/js/Pages/Head/Dashboard.vue', import.meta.url), 'utf8');
    assert.ok(head.includes('...directorAssessmentRoster(parallelAssessmentModule.value.items)'));
    assert.ok(!head.includes('DirectorParallelAssessmentReview'));
    const director = readFileSync(new URL('../../resources/js/Pages/Director/Dashboard.vue', import.meta.url), 'utf8');
    assert.match(director, /ReviewerDashboard v-else-if="tab === 'review' && page.props.assessmentApprovalModule\?\.enabled" embedded embedded-page="dh-assess"/);
});
