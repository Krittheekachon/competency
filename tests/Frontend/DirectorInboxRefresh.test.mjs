import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import * as roster from '../../resources/js/utils/directorAssessmentRoster.js';
import * as staffRoster from '../../resources/js/utils/assessmentReviewRoster.js';
import * as tabs from '../../resources/js/utils/assessmentHubTab.js';

const batch = { id: 1, userId: 175, roundId: 13, name: 'Director', actorRole: 'reviewer',
    competencyId: 36, competencyName: 'First topic', canReview: true, status: 'parallel_pending',
    items: [{ competencyId: 36, assessmentId: 2013, method: 'faculty', levels: [], checked: [] }] };
const latest = { items: [{ ...batch, allTopics: [
    { competencyId: 36, name: 'First topic', expectedLevel: 4 },
    { competencyId: 37, name: 'Unsent topic', expectedLevel: 4, levels: [] },
] }] };

function dashboard(fetcher) {
    const { descriptor } = parse(readFileSync(new URL('../../resources/js/Pages/Head/Dashboard.vue', import.meta.url), 'utf8'));
    const compiled = compileScript(descriptor, { id: 'inbox-refresh' });
    const code = compiled.content.replace(/^import .*;\r?\n/gm, '').replace('export default', 'return');
    const scope = Vue.effectScope();
    const page = Vue.reactive({ props: { currentUser: { db_id: 159, sso: 'reviewer', n: 'Reviewer', r: 'deputy_dean' },
        users: [], assessmentApprovalModule: { enabled: true, items: [], directorParallel: { enabled: true, items: [batch] } } } });
    const values = { ...Vue, ...roster, ...staffRoster, ...tabs,
        usePage: () => page, useRemember: value => Vue.ref(value), router: {},
        NAV_CONFIG: {}, PAGE_TITLES: {}, ROLES_CONFIG: { dept_head: {} } };
    const names = Object.keys(compiled.imports);
    const noop = { render: () => null };
    const component = new Function(...names, 'fetch', 'route', code)(...names.map(name => values[name] ?? noop), fetcher, name => `/${name}`);
    const state = scope.run(() => component.setup({ embedded: true, embeddedPage: 'dh-assess', roleKey: 'deputy_dean' }, { expose() {} }));
    return { state, page, stop: () => scope.stop() };
}

test('opening a director reloads all topics even when the current Inertia page has old one-topic props', async () => {
    const calls = [];
    const { state, stop } = dashboard(async (...args) => { calls.push(args); return { ok: true, json: async () => latest }; });
    try {
        assert.equal(state.supervisorApprovalRows.value[0].results.length, 1);
        await state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        assert.equal(state.selectedSupervisorApproval.value.results.length, 2);
        assert.equal(state.selectedSupervisorApproval.value.results[1].workflowStatus.label, 'ยังไม่ประเมินตนเอง');
        assert.equal(state.selectedSupervisorApproval.value.results[1].parallel.actionable, false);
        assert.equal(calls[0][0], '/director-parallel.inbox');
        assert.equal(calls[0][1].cache, 'no-store');
        assert.equal(state.parallelInboxLoading.value, false);
    } finally { stop(); }
});

test('failed loading is visible and retry replaces old data without changing the staff layout', async () => {
    let attempts = 0;
    const { state, stop } = dashboard(async () => ++attempts === 1 ? { ok: false } : { ok: true, json: async () => latest });
    try {
        await state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        assert.ok(state.parallelInboxError.value);
        await state.openSupervisorApprovalModal(state.selectedSupervisorApproval.value);
        assert.equal(state.parallelInboxError.value, '');
        assert.equal(state.selectedSupervisorApproval.value.results.length, 2);
    } finally { stop(); }
});

test('a late response after closing the person dialog cannot overwrite the active roster', async () => {
    let finish;
    const { state, stop } = dashboard(() => new Promise(resolve => { finish = resolve; }));
    try {
        const loading = state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        assert.equal(state.parallelInboxLoading.value, true);
        state.closeSupervisorApprovalModal();
        finish({ ok: true, json: async () => latest });
        await loading;
        assert.equal(state.selectedSupervisorApproval.value, null);
        assert.equal(state.refreshedParallelInbox.value, null);
    } finally { stop(); }
});

test('opening an ordinary staff member keeps the existing behavior without a parallel request', async () => {
    let calls = 0;
    const { state, stop } = dashboard(async () => { calls++; });
    try {
        await state.openSupervisorApprovalModal({ sso: 'ordinary-staff', results: [{ hasAssessment: true }] });
        assert.equal(calls, 0);
        assert.equal(state.parallelInboxLoading.value, false);
    } finally { stop(); }
});

test('old sequential director assignments cannot duplicate or bypass the parallel person dialog', async () => {
    const { state, page, stop } = dashboard(async () => ({ ok: true, json: async () => latest }));
    try {
        page.props.assessmentApprovalModule.items = [{ employeeId: 175, employeeName: 'Old sequential director', allCompetencies: [] }];
        await Vue.nextTick();
        assert.equal(state.supervisorApprovalRows.value.length, 1);
        assert.ok(state.supervisorApprovalRows.value[0].results[0].parallel);
        await state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        assert.equal(state.selectedSupervisorApproval.value.results.length, 2);
    } finally { stop(); }
});

test('director dialogs prevent return decisions and score standard behaviors using the university rule', async () => {
    const { state, stop } = dashboard(async () => ({ ok: true, json: async () => latest }));
    try {
        await state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        const row = state.selectedSupervisorApproval.value.results[0];
        state.requestApprovalDecision('reject', row);
        assert.equal(state.approvalDecision.value, null);
        state.requestApprovalDecision('approve', row);
        assert.equal(state.approvalDecision.value, 'approve');
        const standard = { ...row, assessmentMethod: 'standard', levels: [{ id: 9, lvl: 1, indicators: ['A', 'B', 'C'] }],
            checkedIndicatorKeys: ['36:9:0', '36:9:2'] };
        assert.equal(state.reviewerScoreForRow(standard), 0.5);
    } finally { stop(); }
});

test('new Inertia data replaces the locally refreshed inbox after an assessment update', async () => {
    const { state, page, stop } = dashboard(async () => ({ ok: true, json: async () => latest }));
    try {
        await state.openSupervisorApprovalModal(state.supervisorApprovalRows.value[0]);
        page.props.assessmentApprovalModule.directorParallel = { enabled: true, items: [{ ...latest.items[0], status: 'approved', canReview: false }] };
        await Vue.nextTick();
        assert.equal(state.refreshedParallelInbox.value, null);
        assert.equal(state.selectedSupervisorApproval.value.results[0].status, 'approved');
    } finally { stop(); }
});
