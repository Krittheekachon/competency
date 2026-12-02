import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { renderToString } from '@vue/server-renderer';
import { dropdownPlacement } from '../../resources/js/Components/dropdownPlacement.js';

async function render(file, props = {}, pageProps = {}) {
    const { descriptor } = parse(readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8'));
    const script = compileScript(descriptor, { id: 'parallel-test', inlineTemplate: true }).content
        .replace(/import\s*\{([^}]+)\}\s*from\s*['"]vue['"];?/g, (_, bindings) => `const {${bindings.replace(/\bas\b/g, ':')}} = Vue;`)
        .replace(/^import .*;\r?\n/gm, '').replace('export default', 'return');
    const noop = { render: () => null };
    const component = new Function('Vue', 'Head', 'router', 'usePage', 'SidebarBrand', 'MobileSidebarClose', 'PageTitleBlock', 'dropdownPlacement', script)(Vue, noop, {}, () => ({ props: pageProps }), noop, noop, noop, dropdownPlacement);
    const app = Vue.createSSRApp(component, props);
    app.config.globalProperties.route = name => `/${name}`;
    return renderToString(app);
}
const item = { assessmentId: 3, name: 'Leadership', method: 'faculty', levels: [], ownReview: {}, reviewerResults: [{ reviewerId: 9, name: 'Private peer score', score: 5 }] };
const batch = { id: 1, director: { name: 'Director' }, round: { name: 'Round' }, completedCount: 3, totalCount: 4, reviewerProgress: [{ id: 9, name: 'Pending reviewer', submitted: false }], items: [item], canReview: true, canFinalize: true };
test('reviewers and directors cannot render peer scores even with an overbroad payload', async () => {
    for (const actorRole of ['reviewer', 'director']) {
        const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...batch, actorRole }] }, actors: [actorRole] });
        assert.ok(!html.includes('Private peer score'));
    }
});
test('dean sees progress only and cannot finalize before all reviewers submit', async () => {
    const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...batch, actorRole: 'dean' }] } });
    assert.ok(html.includes('Pending reviewer'));
    assert.ok(!html.includes('Private peer score'));
    assert.ok(!html.includes('data-finalize')); 
});

test('final reviewer score comparison identifies each reviewer and separates final score from the average', async () => {
    const html = await render('Components/DirectorReviewerResults.vue', {
        selfScore: 3, average: 2.5, finalScore: 4,
        results: [{ reviewerId: 1, name: 'Reviewer One', score: 1, comment: 'Needs development', checked: ['b1'] },
            { reviewerId: 2, name: 'Reviewer Two', score: 4, comment: 'Strong work', checked: [] }],
        levels: [{ level: 1, indicators: [{ key: 'b1', description: 'First behavior' }] }],
    });
    for (const value of ['Reviewer One', 'Reviewer Two', '1.00', '4.00', '2.50', 'Needs development', 'Strong work', 'First behavior', 'คะแนนสุดท้ายที่กำลังปรับ']) assert.ok(html.includes(value));
    assert.ok(!html.includes('ส่งคืน'));
    const approved = await render('Components/DirectorReviewerResults.vue', { results: [], approved: true, finalScore: 0 });
    assert.ok(approved.includes('คะแนนสุดท้ายที่อนุมัติ'));
    assert.ok(approved.includes('0.00'));
});

test('clickable reviewer forms show all behaviors with their own disabled checked state', async () => {
    const html = await render('Components/DirectorReviewerResults.vue', {
        results: [{ reviewerId: 1, name: 'First reviewer', score: 1, checked: ['b1'] },
            { reviewerId: 2, name: 'Second reviewer', score: 0, checked: [] }],
        levels: [{ level: 1, indicators: [{ key: 'b1', description: 'Selected behavior' }, { key: 'b2', description: 'Unselected behavior' }] }],
    });
    const inputs = [...html.matchAll(/<input\b[^>]*>/g)].map(match => match[0]);
    assert.equal(inputs.length, 4);
    assert.ok(inputs.every(input => /\bdisabled\b/.test(input)));
    assert.ok(/\bchecked\b/.test(inputs[0]));
    assert.ok(inputs.slice(1).every(input => !/\bchecked\b/.test(input)));
    assert.ok(html.includes('ฟอร์มการประเมินของ First reviewer'));
    assert.ok(html.includes('ฟอร์มการประเมินของ Second reviewer'));
    assert.equal((html.match(/Unselected behavior/g) || []).length, 2);
    assert.ok(html.includes('ดูฟอร์มการประเมิน'));
});
test('parallel navigation has no separate assessment page and preserves IDP access', async () => {
    const html = await render('Components/DirectorParallelNavigation.vue');
    assert.ok(!html.includes('nav-item'));
    const enabled = await render('Components/DirectorParallelNavigation.vue', {}, { directorParallelNavigation: { label: 'Parallel review', href: '/parallel' } });
    assert.ok(!enabled.includes('/parallel'));
    const idp = await render('Components/DirectorParallelNavigation.vue', {}, { directorParallelNavigation: { id: 'director-idp', label: 'IDP', href: '/director-idp' } });
    assert.ok(idp.includes('/director-idp'));
});

test('director reviews render inside the approval page without their own shell or sidebar', async () => {
    const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...batch, actorRole: 'reviewer' }] } });
    assert.ok(html.includes('director-parallel-review'));
    assert.ok(html.includes('Leadership'));
    assert.ok(!html.includes('class="sidebar"'));
    assert.ok(!html.includes('class="topbar"'));
});

test('a submitted competency is immediately reviewable without other competencies in the payload', async () => {
    const submitted = { ...batch, status: 'parallel_pending', actorRole: 'reviewer', competencyId: 7, competencyName: 'Leadership', items: [item] };
    const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [submitted] } });
    assert.ok(html.includes('Leadership'));
    assert.ok(!html.includes('Private peer score'));
    assert.ok(html.includes('parallel-actions'));
    assert.ok(!html.includes('class="parallel-return"'));
    assert.ok(!html.includes('ทั้งชุด'));
});

function setup(file, props = {}, router = {}) {
    const { descriptor } = parse(readFileSync(new URL(`../../resources/js/${file}`, import.meta.url), 'utf8'));
    const script = compileScript(descriptor, { id: 'parallel-setup-test' }).content.replace(/^import .*;\r?\n/gm, '').replace('export default', 'return');
    const component = new Function('computed', 'ref', 'watch', 'onMounted', 'onBeforeUnmount', 'Head', 'router', 'usePage', 'SidebarBrand', 'MobileSidebarClose', 'PageTitleBlock', 'dropdownPlacement', script)(Vue.computed, Vue.ref, Vue.watch, () => {}, () => {}, {}, router, () => ({ props: {} }), {}, {}, {}, dropdownPlacement);
    return component.setup(props, { expose() {} });
}

test('embedded settings bind the edited director and require an explicit round before saving', async () => {
    for (const name of ['DirectorParallelSettings', 'DirectorParallelIdpSettings']) {
        const props = Vue.reactive({ directorUserId: 90 });
        const view = setup(`Components/${name}.vue`, props);
        assert.equal(view.directorId.value, 90);
        assert.equal(view.roundId.value, '');
        let calls = 0;
        globalThis.fetch = async () => { calls++; throw new Error('unexpected save'); };
        await view.save();
        assert.equal(calls, 0);
        props.directorUserId = 92;
        await Vue.nextTick();
        assert.equal(view.directorId.value, 92);
        const html = await render(`Components/${name}.vue`, { directorUserId: 90 });
        assert.ok(!html.includes('class="director-panel card"'));
        assert.ok(html.includes('parallel-round'));
    }
});
test('reviewer submission includes every competency and retains edited draft after validation failure', async () => {
    let sent;
    const view = setup('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [] } });
    globalThis.document = { querySelector: () => ({ content: 'csrf-fixture' }) };
    globalThis.fetch = async (...args) => { sent = args; return { ok: false, json: async () => ({ errors: { 'items.0.checked': 'invalid' } }) }; };
    globalThis.route = (name, id) => `${name}/${id}`;
    const fixture = { ...batch, actorRole: 'reviewer', items: [item, { ...item, assessmentId: 4 }] };
    view.draft(fixture, item).checked = ['behavior-1'];
    await view.send(fixture, 'save-review', true);
    assert.equal(sent[0], 'director-parallel.save-review/1');
    assert.deepEqual(JSON.parse(sent[1].body), { items: [{ assessment_id: 3, checked: ['behavior-1'], comment: '' }, { assessment_id: 4, checked: [], comment: '' }], submit: true });
    assert.equal(sent[1].headers['X-CSRF-TOKEN'], 'csrf-fixture');
    assert.deepEqual(view.draft(fixture, item).checked, ['behavior-1']);
    assert.equal(view.errors.value['items.0.checked'], 'invalid');
});
test('parallel return actions never send a request', () => {
    let calls = 0;
    globalThis.fetch = async () => { calls++; throw new Error('unexpected request'); };
    const view = setup('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [] } });
    view.send(batch, 'return');
    assert.equal(calls, 0);
    assert.equal(view.errors.value.reason, undefined);
});
test('parallel reviewers can adjust standard behaviors while director cannot edit submitted work', () => {
    const view = setup('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [] } });
    assert.equal(view.editable({ ...batch, actorRole: 'reviewer' }, { ...item, method: 'standard' }), true);
    assert.equal(view.editable({ ...batch, actorRole: 'director' }, item), false);
    assert.equal(view.editable({ ...batch, actorRole: 'dean', completedCount: 3 }, item), false);
    assert.equal(view.editable({ ...batch, actorRole: 'dean', canViewResults: true, completedCount: 4 }, item), true);
});
test('settings do not auto-select or save a director and round', () => {
    let writes = 0;
    globalThis.fetch = async () => { writes++; throw new Error('unexpected write'); };
    const view = setup('Components/DirectorParallelSettings.vue');
    assert.equal(view.directorId.value, '');
    assert.equal(view.roundId.value, '');
    assert.equal(view.enabled.value, false);
    view.save();
    assert.equal(writes, 0);
    view.directorId.value = 1; view.roundId.value = 2; view.deanId.value = 8; view.reviewerIds.value = [1, 2, 3, 3];
    assert.equal(view.valid.value, false);
});

test('settings accept dynamic counts and lock started routes without locking scope selection', () => {
    const view = setup('Components/DirectorParallelSettings.vue');
    view.directorId.value = 90; view.roundId.value = 2; view.deanId.value = 91;
    for (const ids of [[1, 2], [1, 2, 3], [1, 2, 3, 4, 5]]) {
        view.reviewerIds.value = ids;
        assert.equal(view.valid.value, true);
    }
    view.data.value.routes = [{ directorId: 90, roundId: 2, locked: true }];
    assert.equal(view.locked.value, true);
    assert.equal(view.valid.value, false);
    view.roundId.value = 3;
    assert.equal(view.locked.value, false);
});

test('reviewer search adds unique eligible people and keeps selection order for FC approval', async () => {
    const view = setup('Components/DirectorParallelSettings.vue', { directorUserId: 90 });
    view.roundId.value = 2;
    view.data.value.reviewers = [
        { id: 90, name: 'Director', position: 'Executive' },
        { id: 91, name: 'Final approver', position: 'Executive' },
        { id: 1, name: 'Alice', position: 'Research' },
        { id: 2, name: 'Bob', position: 'Research' },
    ];
    await Vue.nextTick();
    view.deanId.value = 91;
    assert.equal(view.reviewerPickerOpen.value, false);
    view.reviewerSearch.value = 'research';
    assert.deepEqual(view.filteredReviewers.value.map(row => row.id), [1, 2]);
    view.chooseReviewer(view.data.value.reviewers[2]);
    assert.deepEqual(view.reviewerIds.value, [1]);
    assert.equal(view.reviewerPickerOpen.value, false);
    view.chooseReviewer(view.data.value.reviewers[2]);
    assert.deepEqual(view.reviewerIds.value, [1]);
    assert.deepEqual(view.filteredReviewers.value.map(row => row.id), [2]);
    view.chooseReviewer(view.data.value.reviewers[3]);
    assert.deepEqual(view.reviewerIds.value, [1, 2]);
    view.removeReviewer(1);
    assert.deepEqual(view.reviewerIds.value, [2]);
    view.chooseReviewer(view.data.value.reviewers[2]);
    assert.deepEqual(view.reviewerIds.value, [2, 1]);
});

test('reviewers support keyboard picking and cannot be added or removed after locking', async () => {
    const view = setup('Components/DirectorParallelSettings.vue', { directorUserId: 90 });
    view.roundId.value = 2;
    view.data.value.reviewers = [{ id: 1, name: 'Alice' }, { id: 2, name: 'Bob' }];
    await Vue.nextTick();
    const key = key => ({ key, preventDefault() {}, stopPropagation() {} });
    view.handleReviewerKeydown(key('ArrowDown'));
    view.handleReviewerKeydown(key('Enter'));
    assert.deepEqual(view.reviewerIds.value, [1]);
    view.data.value.routes = [{ directorId: 90, roundId: 2, locked: true }];
    view.openReviewerPicker();
    assert.equal(view.reviewerPickerOpen.value, false);
    view.chooseReviewer(view.data.value.reviewers[1]);
    view.removeReviewer(1);
    assert.deepEqual(view.reviewerIds.value, [1]);
});

test('final approver search matches names and positions and excludes the director and selected reviewers', async () => {
    const view = setup('Components/DirectorParallelSettings.vue', { directorUserId: 90 });
    view.roundId.value = 2;
    view.data.value.deans = [
        { id: 90, name: 'Director', position: 'Dean' },
        { id: 1, name: 'Reviewer', position: 'Dean' },
        { id: 91, name: 'Alice Example', position: 'Faculty Dean' },
        { id: 92, name: 'Bob Example', position: 'Executive' },
    ];
    await Vue.nextTick();
    view.reviewerIds.value = [1, 2];
    view.deanSearch.value = 'DEAN';
    assert.deepEqual(view.filteredDeans.value.map(row => row.id), [91]);
    view.deanSearch.value = 'bob';
    assert.deepEqual(view.filteredDeans.value.map(row => row.id), [92]);
    view.chooseDean(view.data.value.deans[3]);
    assert.equal(view.deanId.value, 92);
    assert.equal(view.selectedDeanLabel.value, 'Bob Example · Executive');
    view.deanSearch.value = 'no match';
    assert.equal(view.filteredDeans.value.length, 0);
    assert.equal(view.deanId.value, 92);
});

test('final approver supports keyboard selection and cannot change while locked', async () => {
    const view = setup('Components/DirectorParallelSettings.vue', { directorUserId: 90 });
    view.roundId.value = 2;
    view.data.value.deans = [{ id: 91, name: 'Alice' }, { id: 92, name: 'Bob' }];
    await Vue.nextTick();
    const key = key => ({ key, preventDefault() {}, stopPropagation() {} });
    view.handleDeanKeydown(key('ArrowDown'));
    assert.equal(view.deanPickerOpen.value, true);
    view.handleDeanKeydown(key('ArrowDown'));
    view.handleDeanKeydown(key('Enter'));
    assert.equal(view.deanId.value, 92);
    assert.equal(view.deanPickerOpen.value, false);
    view.data.value.routes = [{ directorId: 90, roundId: 2, locked: true }];
    view.openDeanPicker();
    assert.equal(view.deanPickerOpen.value, false);
    view.chooseDean(view.data.value.deans[0]);
    assert.equal(view.deanId.value, 92);
});

test('director IDP settings save to their own endpoint without changing assessment routing', async () => {
    const view = setup('Components/DirectorParallelIdpSettings.vue');
    view.directorId.value = 90; view.roundId.value = 2; view.deanId.value = 91; view.reviewerIds.value = [1, 2, 3]; view.enabled.value = true;
    let sent;
    globalThis.document = { querySelector: () => ({ content: 'csrf-fixture' }) };
    globalThis.route = (name, id) => `${name}/${id}`;
    globalThis.fetch = async (...args) => { sent = args; return { ok: false, json: async () => ({ errors: { request: 'fixture' } }) }; };
    await view.save();
    assert.equal(sent[0], 'admin.director-idp.update/90');
    assert.deepEqual(JSON.parse(sent[1].body), { assessment_round_id: 2, reviewer_ids: [1, 2, 3], dean_id: 91, enabled: true });
});

test('dynamic dean progress hides overbroad scores and unlocks only completed groups', async () => {
    for (const count of [2, 3, 5]) {
        const fixture = { ...batch, actorRole: 'dean', totalCount: count, completedCount: count - 1, canViewResults: true };
        let html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [fixture] } });
        assert.ok(!html.includes('Private peer score'));
        html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...fixture, completedCount: count }] } });
        assert.ok(html.includes('Private peer score'));
        assert.ok(html.includes(`${count}/${count}`));
    }
});

test('dean can inspect each reviewer checked behavior details', async () => {
    const competency = { ...item, levels: [{ level: 1, indicators: [{ key: 'behavior-1', description: 'Reviewed behavior detail' }] }], reviewerResults: [{ reviewerId: 9, name: 'Reviewer nine', checked: ['behavior-1'], score: 1, submittedAt: '2026-01-01' }] };
    const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...batch, actorRole: 'dean', canViewResults: true, completedCount: 4, items: [competency] }] } });
    assert.match(html, /data-reviewer-behaviors[^>]*>[\s\S]*Reviewed behavior detail/);
});



test('reviewer and dean can read evidence links without uploads or peer disclosure', async () => {
    for (const actorRole of ['reviewer', 'dean']) {
        const competency = { ...item, reviewerResults: [], evidences: [{ id: 'file-1', kind: 'file', name: 'Supporting document.pdf', url: '/evidence/file-1' }, { id: 'link-1', kind: 'link', name: 'Supporting link', url: 'https://example.test/proof' }] };
        const html = await render('Components/DirectorParallelAssessmentReview.vue', { directorParallel: { items: [{ ...batch, actorRole, canViewResults: true, completedCount: 4, items: [competency] }] } });
        assert.ok(html.includes('href="/evidence/file-1"'));
        assert.ok(html.includes('href="https://example.test/proof"'));
        assert.ok(html.includes('rel="noopener noreferrer"'));
        assert.ok(!html.includes('type="file"'));
        assert.ok(!html.includes('Private peer score'));
    }
});
