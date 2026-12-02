<script setup>
import { computed, ref } from 'vue';
const props = defineProps({ results: { type: Array, default: () => [] }, levels: { type: Array, default: () => [] },
    selfScore: { default: null }, finalScore: { default: null }, expected: { default: null }, approved: Boolean });
const score = value => value === null || value === undefined ? '—' : Number(value).toFixed(2);
const reviewers = computed(() => props.results.map(result => ({ ...result, checkedSet: new Set(result.checked || []) })));
const stateOf = (reviewer, key) => reviewer.checked === null || reviewer.checked === undefined
    ? 'none' : (reviewer.checkedSet.has(key) ? 'pass' : 'fail');
const levels = computed(() => props.levels.map(level => {
    const number = level.lvl ?? level.level;
    const rows = (level.indicators || []).map((indicator, index) => {
        const states = reviewers.value.map(reviewer => stateOf(reviewer, indicator.key));
        const passed = states.filter(state => state === 'pass').length;
        return { key: indicator.key, label: `${number}.${index + 1}`, description: indicator.description, states, passed,
            unanimous: reviewers.value.length > 0 && passed === reviewers.value.length };
    });
    return { number, rows, passed: rows.filter(row => row.unanimous).length, complete: rows.length > 0 && rows.every(row => row.unanimous) };
}));
const collapsed = ref(Object.fromEntries(levels.value.map(level => [level.number, level.complete])));
const toggleLevel = number => { collapsed.value = { ...collapsed.value, [number]: !collapsed.value[number] }; };
const total = computed(() => levels.value.reduce((sum, level) => sum + level.rows.length, 0));
const expectedDiff = computed(() => props.expected === null || props.expected === undefined || props.finalScore === null || props.finalScore === undefined
    ? null : Number(props.finalScore) - Number(props.expected));
const expectedHint = computed(() => expectedDiff.value === null ? '' : expectedDiff.value === 0
    ? `เท่ากับระดับที่คาดหวัง (${Number(props.expected)})`
    : expectedDiff.value > 0 ? `สูงกว่าที่คาดหวัง ${expectedDiff.value.toFixed(2)}` : `ต่ำกว่าที่คาดหวัง ${Math.abs(expectedDiff.value).toFixed(2)}`);
const selfDiff = computed(() => props.selfScore === null || props.selfScore === undefined || props.finalScore === null || props.finalScore === undefined
    ? null : Number(props.finalScore) - Number(props.selfScore));
const selfHint = computed(() => selfDiff.value === null ? '' : selfDiff.value === 0
    ? 'เท่ากับการประเมินตนเอง' : `ต่างจากการประเมินตนเอง ${selfDiff.value > 0 ? '+' : ''}${selfDiff.value.toFixed(2)}`);
const glyph = state => state === 'pass' ? '✓' : state === 'fail' ? '○' : '–';
const stateLabel = state => state === 'pass' ? 'ผ่าน' : state === 'fail' ? 'ไม่ผ่าน' : 'ไม่ได้ประเมิน';
</script>
<template>
    <section class="director-review-results" aria-label="ผลประเมินจากผู้ประเมินร่วม">
        <header>
            <div><h3>ผลประเมินจากผู้ประเมินร่วม</h3><p>ส่งผลครบ {{ results.length }} คนแล้ว · เทียบพฤติกรรมบ่งชี้ก่อนยืนยันคะแนนสุดท้าย</p></div>
        </header>

        <dl class="director-score-summary">
            <div>
                <dt>ผู้ถูกประเมินประเมินตนเอง</dt>
                <dd>{{ score(selfScore) }}<small>/ 5</small></dd>
                <p v-if="expected !== null && expected !== undefined" class="summary-hint">ระดับคาดหวัง {{ expected }}</p>
            </div>
            <div class="final">
                <dt>{{ approved ? 'คะแนนสุดท้ายที่อนุมัติ' : 'คะแนนสุดท้ายที่กำลังปรับ' }}</dt>
                <dd>{{ score(finalScore) }}<small>/ 5</small></dd>
                <p v-if="expectedHint" class="summary-hint" :class="{ below: expectedDiff < 0, above: expectedDiff > 0 }">{{ expectedHint }}</p>
                <p v-if="selfHint" class="summary-hint">{{ selfHint }}</p>
            </div>
        </dl>

        <div class="director-matrix-wrap">
            <table class="director-matrix">
                <caption class="sr-only">ตารางเปรียบเทียบผลการติ๊กพฤติกรรมบ่งชี้ของผู้ประเมิน {{ results.length }} คน</caption>
                <thead>
                    <tr>
                        <th scope="col" class="col-indicator">พฤติกรรมบ่งชี้</th>
                        <th v-for="reviewer in reviewers" :key="reviewer.reviewerId" scope="col" class="col-person">
                            <span class="person-name" :title="reviewer.name">{{ reviewer.name }}</span>
                            <span class="person-score">{{ score(reviewer.score) }}<small>/5</small></span>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="level in levels" :key="level.number">
                        <tr class="level-row">
                            <th :colspan="reviewers.length + 1" scope="colgroup">
                                <button type="button" class="level-toggle" :aria-expanded="!collapsed[level.number]" @click="toggleLevel(level.number)">
                                    <span class="level-chevron" :class="{ open: !collapsed[level.number] }" aria-hidden="true"></span>
                                    <span class="level-title">ระดับที่ {{ level.number }}</span>
                                    <span class="level-summary">ผ่าน {{ level.passed }} จาก {{ level.rows.length }} พฤติกรรม</span>
                                </button>
                            </th>
                        </tr>
                        <template v-if="!collapsed[level.number]">
                            <tr v-for="row in level.rows" :key="row.key" :class="{ incomplete: !row.unanimous }">
                                <th scope="row" class="col-indicator">
                                    <span class="indicator-line"><span class="indicator-label">{{ row.label }}</span><span class="indicator-text">{{ row.description }}</span></span>
                                    <span class="pass-badge" :class="{ complete: row.unanimous }">{{ row.passed }}/{{ reviewers.length }}</span>
                                </th>
                                <td v-for="(state, index) in row.states" :key="reviewers[index].reviewerId" class="cell" :class="state">
                                    <span class="mark" :class="state" aria-hidden="true">{{ glyph(state) }}</span>
                                    <span class="sr-only">{{ reviewers[index].name }}: {{ stateLabel(state) }}</span>
                                </td>
                            </tr>
                        </template>
                    </template>
                    <tr v-if="!total"><td :colspan="reviewers.length + 1" class="empty">ยังไม่มีข้อมูลพฤติกรรมในรอบนี้</td></tr>
                </tbody>
            </table>
        </div>

        <div class="director-cards">
            <section v-for="level in levels" :key="`c-${level.number}`" class="card-level">
                <button type="button" class="level-toggle" :aria-expanded="!collapsed[level.number]" @click="toggleLevel(level.number)">
                    <span class="level-chevron" :class="{ open: !collapsed[level.number] }" aria-hidden="true"></span>
                    <span class="level-title">ระดับที่ {{ level.number }}</span>
                    <span class="level-summary">ผ่าน {{ level.passed }} จาก {{ level.rows.length }} พฤติกรรม</span>
                </button>
                <template v-if="!collapsed[level.number]">
                    <article v-for="row in level.rows" :key="`c-${row.key}`" class="behavior-card" :class="{ incomplete: !row.unanimous }">
                        <p class="behavior-text"><b>{{ row.label }}</b><span>{{ row.description }}</span><span class="pass-badge" :class="{ complete: row.unanimous }">{{ row.passed }}/{{ reviewers.length }}</span></p>
                        <ul class="reviewer-states">
                            <li v-for="(state, index) in row.states" :key="`c-${row.key}-${index}`">
                                <span class="state-name">{{ reviewers[index].name }}</span>
                                <span class="mark" :class="state" aria-hidden="true">{{ glyph(state) }}</span>
                                <span class="sr-only">{{ stateLabel(state) }}</span>
                            </li>
                        </ul>
                    </article>
                </template>
            </section>
        </div>

        <p class="director-legend"><span class="mark pass" aria-hidden="true">✓</span> ผ่าน · <span class="mark fail" aria-hidden="true">○</span> ไม่ผ่าน · <span class="mark none" aria-hidden="true">–</span> ไม่ได้ประเมิน · แถบด้านซ้าย = ยังมีข้อที่ผู้ประเมินไม่ตรงกัน</p>

        <ul class="director-comments">
            <li v-for="reviewer in reviewers" :key="`m-${reviewer.reviewerId}`"><strong>{{ reviewer.name }}</strong><span :class="{ muted: !reviewer.comment }">{{ reviewer.comment || 'ไม่มีความคิดเห็น' }}</span></li>
        </ul>
        <p class="director-final-hint">คุณปรับผลจากพฤติกรรมด้านล่างและยืนยันคะแนนสุดท้ายได้</p>
    </section>
</template>
<style scoped>
.director-review-results { margin:0 0 20px; border:1px solid var(--border,#dde2e6); border-radius:12px; background:var(--color-surface,#fff); overflow:hidden; color:var(--text,#202428); }
.director-review-results>header { padding:16px 18px 12px; }
.director-review-results h3 { margin:0; font-size:14px; font-weight:700; letter-spacing:.01em; }
.director-review-results header p { margin:4px 0 0; color:var(--text3,#8a949e); font-size:12px; line-height:1.6; }

.director-score-summary { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); margin:0 18px 14px; border:1px solid var(--border,#dde2e6); border-radius:10px; overflow:hidden; background:#fff; }
.director-score-summary>div { padding:12px 14px; min-width:0; }
.director-score-summary>div+div { border-left:1px solid var(--border,#dde2e6); }
.director-score-summary dt { color:var(--text3,#8a949e); font-size:11px; line-height:1.5; }
.director-score-summary dd { margin:4px 0 0; font-size:22px; line-height:1.2; font-weight:600; font-variant-numeric:tabular-nums; color:var(--text,#202428); }
.director-score-summary small { margin-left:4px; color:var(--text3,#8a949e); font-size:11px; font-weight:400; }
.director-score-summary>div.final dd { font-weight:750; }
.summary-hint { margin:3px 0 0; color:var(--text3,#8a949e); font-size:11px; line-height:1.5; }
.summary-hint.below { color:var(--color-warning,#b45309); }
.summary-hint.above { color:var(--color-success,#15803d); }

.director-matrix-wrap { margin:0 18px; border:1px solid var(--border,#dde2e6); border-radius:10px; }
.director-matrix { width:100%; border-collapse:separate; border-spacing:0; font-size:13px; }
.director-matrix thead th { position:sticky; top:0; z-index:2; background:#f7f9fb; border-bottom:1px solid var(--border,#dde2e6); padding:8px 10px; text-align:left; font-weight:600; color:var(--text2,#555d66); font-size:11px; vertical-align:middle; }
.director-matrix thead th.col-person { text-align:center; min-width:104px; }
.person-name { display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden; color:var(--text,#202428); font-size:12px; font-weight:650; line-height:1.35; }
.person-score { display:block; margin-top:3px; color:var(--text,#202428); font-size:13px; font-weight:700; font-variant-numeric:tabular-nums; }
.person-score small { margin-left:1px; color:var(--text3,#8a949e); font-size:10px; font-weight:400; }

.director-matrix tbody th, .director-matrix tbody td { border-bottom:1px solid #eef1f3; padding:10px 12px; vertical-align:top; }
.director-matrix tbody tr:last-child th, .director-matrix tbody tr:last-child td { border-bottom:0; }
.director-matrix .level-row th { padding:0; background:#fbfcfd; border-top:1px solid var(--border,#dde2e6); border-bottom:1px solid var(--border,#dde2e6); }
.director-matrix .col-indicator { position:sticky; left:0; z-index:1; background:#fff; text-align:left; font-weight:400; min-width:280px; max-width:520px; }
.director-matrix thead .col-indicator { z-index:3; }
.director-matrix tr.incomplete .col-indicator { border-left:3px solid #f3c5b9; padding-left:9px; }
.indicator-line { display:flex; gap:8px; align-items:flex-start; }
.indicator-label { flex:0 0 auto; min-width:26px; color:var(--text3,#8a949e); font-size:11px; font-variant-numeric:tabular-nums; padding-top:1px; }
.indicator-text { min-width:0; color:var(--text,#202428); font-size:13px; line-height:1.6; }
.pass-badge { display:inline-block; margin-top:4px; margin-left:34px; padding:1px 7px; border:1px solid var(--border,#dde2e6); border-radius:999px; color:var(--text3,#8a949e); font-size:10px; font-weight:600; font-variant-numeric:tabular-nums; }
.pass-badge.complete { border-color:#bbf7d0; background:#f0fdf4; color:#15803d; }
.director-matrix .cell { text-align:center; }
.mark { display:inline-block; font-weight:700; line-height:1.2; }
.mark.pass { color:var(--color-success,#15803d); font-size:15px; }
.mark.fail { color:#b6bec6; font-size:14px; }
.mark.none { color:#d3d9df; font-size:13px; }
.director-matrix .empty { padding:16px 12px; color:var(--text3,#8a949e); text-align:center; }

.level-toggle { display:flex; align-items:center; gap:8px; width:100%; min-height:44px; padding:10px 12px; border:0; background:transparent; color:var(--text3,#8a949e); font-size:11px; font-weight:600; text-align:left; cursor:pointer; }
.level-toggle:hover { background:#f5f8fa; }
.level-toggle:focus-visible { outline:2px solid var(--color-focus,#1d4ed8); outline-offset:-2px; }
.level-chevron { width:6px; height:6px; flex:0 0 auto; border-right:1.5px solid currentColor; border-bottom:1.5px solid currentColor; transform:rotate(-45deg); transition:transform .15s ease; }
.level-chevron.open { transform:rotate(45deg); }
.level-title { color:var(--text2,#555d66); }
.level-summary { color:var(--text3,#8a949e); font-weight:500; }

.director-cards { display:none; margin:0 14px; }
.card-level { border:1px solid var(--border,#dde2e6); border-radius:10px; overflow:hidden; }
.card-level+.card-level { margin-top:10px; }
.card-level .level-toggle { background:#fbfcfd; }
.behavior-card { border-top:1px solid #eef1f3; padding:10px 12px; }
.behavior-card.incomplete { border-left:3px solid #f3c5b9; }
.behavior-text { display:flex; flex-wrap:wrap; gap:6px; margin:0; font-size:13px; line-height:1.6; }
.behavior-text b { color:var(--text3,#8a949e); font-size:11px; font-weight:600; }
.behavior-text span:nth-child(2) { flex:1 1 100%; color:var(--text,#202428); }
.behavior-text .pass-badge { margin:0; }
.reviewer-states { list-style:none; margin:8px 0 0; padding:0; display:grid; gap:2px; }
.reviewer-states li { display:flex; align-items:center; gap:8px; min-height:32px; font-size:12px; }
.state-name { flex:1 1 auto; min-width:0; color:var(--text2,#555d66); overflow-wrap:anywhere; }

.director-legend { margin:10px 18px 0; color:var(--text3,#8a949e); font-size:11px; line-height:1.8; }
.director-legend .mark { margin:0 2px 0 6px; }
.director-legend .mark:first-child { margin-left:0; }

.director-comments { list-style:none; margin:10px 18px 0; padding:0; display:grid; gap:6px; }
.director-comments li { display:flex; gap:8px; padding:8px 10px; border-radius:8px; background:#fbfcfd; font-size:12px; line-height:1.6; }
.director-comments strong { flex:0 0 auto; max-width:150px; color:var(--text2,#555d66); font-weight:650; overflow-wrap:anywhere; }
.director-comments span { min-width:0; color:var(--text,#202428); overflow-wrap:anywhere; }
.director-comments span.muted { color:var(--text3,#8a949e); }
.director-final-hint { margin:12px 0 0; padding:11px 18px; border-top:1px solid var(--border,#dde2e6); background:#fbfcfd; color:var(--text3,#8a949e); font-size:11px; line-height:1.7; }

.sr-only { position:absolute; width:1px; height:1px; padding:0; margin:-1px; overflow:hidden; clip:rect(0,0,0,0); white-space:nowrap; border:0; }

@media(max-width:760px) {
    .director-review-results>header { padding:14px 14px 10px; }
    .director-score-summary { margin:0 14px 12px; }
    .director-score-summary>div { padding:10px 12px; }
    .director-score-summary dd { font-size:20px; }
    .director-matrix-wrap { display:none; }
    .director-cards { display:block; }
    .director-legend { margin:10px 14px 0; }
    .director-comments { margin:10px 14px 0; }
    .director-comments li { flex-direction:column; gap:2px; }
    .director-comments strong { max-width:none; }
    .director-final-hint { padding:11px 14px; }
}
</style>
