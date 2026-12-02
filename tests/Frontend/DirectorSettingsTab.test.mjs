import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { renderToString } from '@vue/server-renderer';

const source = readFileSync(new URL('../../resources/js/Pages/Admin/AdminReviewerChains.vue', import.meta.url), 'utf8');
function component(inlineTemplate = false) {
    const { descriptor } = parse(source);
    const script = compileScript(descriptor, { id: 'director-settings-tab', inlineTemplate }).content
        .replace(/import\s*\{([^}]+)\}\s*from\s*['"]vue['"];?/g, (_, bindings) => `const {${bindings.replace(/\bas\b/g, ':')}} = Vue;`)
        .replace(/^import .*;\r?\n/gm, '').replace('export default', 'return');
    return new Function('Vue', 'router', 'UserMultiPicker', 'DirectorParallelSettings', 'DirectorParallelIdpSettings', script)(
        Vue, {}, { render: () => null }, { template: '<div data-parallel-settings>Parallel settings</div>' }, { render: () => null },
    );
}

test('third tab renders parallel settings across the content area without chain list or modal', async () => {
    globalThis.window = { location: { search: '?tab=director' } };
    try {
        const html = await renderToString(Vue.createSSRApp(component(true), { users: [], templates: [], setUsers() {} }));
        assert.ok(html.includes('data-parallel-settings'));
        assert.ok(html.includes('settings-tab-director'));
        assert.ok(!html.includes('rc-list-tools'));
        assert.ok(!html.includes('rc-detail'));
        assert.ok(!html.includes('role="dialog"'));
        assert.ok(!html.includes('ตั้งค่า ผอ. / ผู้ประเมิน'));
    } finally {
        delete globalThis.window;
    }
});

test('standard tabs retain their existing switching behavior and dirty-draft guard', () => {
    globalThis.window = { location: { search: '' }, confirm: () => false };
    try {
        const view = component().setup({ users: [], templates: [], setUsers() {} }, { expose() {} });
        view.switchSettingsTab('idp');
        assert.equal(view.chainType.value, 'idp');
        assert.equal(view.activeTab.value, 'idp');
        view.switchSettingsTab('assessment');
        view.startCreate();
        view.draft.value.name = 'Unsaved chain';
        view.switchSettingsTab('director');
        assert.equal(view.activeTab.value, 'assessment');
        assert.equal(view.draft.value.name, 'Unsaved chain');
        window.confirm = () => true;
        view.switchSettingsTab('director');
        assert.equal(view.activeTab.value, 'director');
        assert.equal(view.directorMode.value, 'assessment');
        view.directorMode.value = 'idp';
        assert.equal(view.chainType.value, 'assessment');
        assert.equal(view.chainType.value, 'assessment');
        view.switchSettingsTab('assessment');
        assert.equal(view.activeTab.value, 'assessment');
        assert.equal(view.draft.value.name, 'Unsaved chain');
    } finally {
        delete globalThis.window;
    }
});
