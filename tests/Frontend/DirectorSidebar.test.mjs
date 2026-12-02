import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { parse, compileScript } from '@vue/compiler-sfc';
import * as Vue from 'vue';
import { renderToString } from '@vue/server-renderer';

async function renderDirector() {
    const { descriptor } = parse(readFileSync(new URL('../../resources/js/Pages/Director/Dashboard.vue', import.meta.url), 'utf8'));
    const script = compileScript(descriptor, { id: 'director-sidebar-test', inlineTemplate: true }).content
        .replace(/import\s*\{([^}]+)\}\s*from\s*['"]vue['"];?/g, (_, bindings) => `const {${bindings.replace(/\bas\b/g, ':')}} = Vue;`)
        .replace(/^import .*;\r?\n/gm, '')
        .replace('export default', 'return');
    const page = { props: {
        currentUser: { n: 'Director fixture', t: '', p: 'ผู้อำนวยการ', readiness: { key: 'ready' } },
        currentUserCompetencies: [], currentUserCompetencyGaps: [], activeCycleName: 'Test round',
    } };
    const noop = { render: () => null };
    const component = new Function('Vue', 'Head', 'router', 'usePage', 'EmployeeAssess', 'EmployeeGap', 'SidebarBrand', 'MobileSidebarClose', 'PageTitleBlock', 'DirectorParallelNavigation', script)(
        Vue, noop, {}, () => page, { render: () => Vue.h('div', { 'data-self-assessment': true }) }, noop,
        { render: () => Vue.h('div', 'EN-IDP') }, noop, { props: ['pageTitle'], render() { return Vue.h('div', this.pageTitle); } }, noop,
    );
    const app = Vue.createSSRApp(component);
    app.config.globalProperties.route = (name) => `/${name}`;
    return renderToString(app);
}

test('director has the same sidebar and shell structure as other roles', async () => {
    const html = await renderDirector();
    assert.match(html, /class="[^"]*\bshell\b/);
    assert.match(html, /class="sidebar"/);
    assert.match(html, /class="sb-nav"/);
    assert.match(html, /class="topbar"/);
});

test('director sidebar retains four existing menus and self-assessment view', async () => {
    const html = await renderDirector();
    for (const label of ['ประเมินตนเอง', 'ผลการประเมินของฉัน', 'ผลสายสนับสนุน', 'อนุมัติการประเมิน']) assert.ok(html.includes(label));
    assert.match(html, /data-self-assessment/);
    assert.ok(html.includes('ออกจากระบบ'));
});
