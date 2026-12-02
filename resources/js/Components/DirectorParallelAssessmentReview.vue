<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
const props = defineProps({
    directorParallel: { type: Object, default: () => ({ items: [] }) },
    actors: { type: Array, default: () => ['reviewer', 'dean'] },
});
const inbox = ref(props.directorParallel);
watch(() => props.directorParallel, value => { inbox.value = value; });
const loading = ref(false);
const busy = ref(false);
const loadError = ref('');
const errors = ref({});
const message = ref('');
const drafts = ref({});
const batches = computed(() => (inbox.value.items || []).filter(batch => props.actors.includes(batch.actorRole || batch.role)).map(batch => ({
    ...batch,
    director: batch.director || { id: batch.userId, name: batch.name },
    round: batch.round || { id: batch.roundId, name: batch.roundName || `รอบ ${batch.roundId || ''}` },
    completedCount: batch.completedCount ?? batch.progress?.completed ?? 0,
    pendingNames: batch.pendingNames || batch.progress?.pendingNames || [],
    totalCount: batch.totalCount ?? batch.progress?.total ?? 0,
    reviewerProgress: batch.reviewerProgress || [],
    actorRole: batch.actorRole || batch.role,
    items: batch.items || batch.competencies || [],
})));
function draft(batch, item) {
    const key = `${batch.id}:${item.assessmentId}`;
    if (!drafts.value[key]) drafts.value[key] = { assessment_id: item.assessmentId, checked: [...(item.ownReview?.checked || item.checked || [])], comment: item.ownReview?.comment || '' };
    return drafts.value[key];
}
function checkedDescriptions(item, result) {
    return (item.levels || []).flatMap(level => level.indicators || []).filter(indicator => (result.checked || []).includes(indicator.key)).map(indicator => indicator.description);
}
function resultsVisible(batch) { return batch.canViewResults === true && batch.totalCount >= 2 && batch.completedCount === batch.totalCount; }
function ready(batch) { return resultsVisible(batch) && batch.canFinalize === true; }
function editable(batch, item) {
    return !busy.value && (batch.actorRole === 'reviewer' ? (batch.canReview ?? batch.canSubmit) : batch.actorRole === 'dean' && ready(batch));
}
function canReturn(batch) { return !busy.value && (batch.actorRole === 'reviewer' ? (batch.canReview ?? batch.canSubmit) : batch.actorRole === 'dean' && ready(batch)); }
async function refresh() {
    loading.value = true;
    loadError.value = '';
    try {
        const response = await fetch(route('director-parallel.inbox'), { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('ไม่สามารถโหลดรายการได้ กรุณาลองใหม่');
        inbox.value = await response.json();
    } catch (failure) { loadError.value = failure.message; }
    finally { loading.value = false; }
}
async function send(batch, action, submit = false) {
    if (action === 'return') return;
    errors.value = {};
    message.value = '';
    if (action === 'finalize' && !ready(batch)) return;
    const payload = { items: batch.items.map(item => ({ ...draft(batch, item), checked: [...draft(batch, item).checked] })), ...(action === 'save-review' ? { submit } : {}) };
    busy.value = true;
    try {
        const response = await fetch(route(`director-parallel.${action}`, batch.id), {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            body: JSON.stringify(payload),
        });
        const result = await response.json();
        if (!response.ok) { errors.value = result.errors || { request: result.message || 'ไม่สามารถบันทึกข้อมูลได้' }; return; }
        drafts.value = {}; message.value = 'บันทึกข้อมูลเรียบร้อยแล้ว'; await refresh();
        router.reload({ only: ['assessmentApprovalModule', 'directorParallelSelf'], preserveScroll: true });
    } catch { errors.value = { request: 'ไม่สามารถบันทึกข้อมูลได้ กรุณาลองใหม่' }; }
    finally { busy.value = false; }
}
</script>
<template>
    <section class="director-parallel-review" aria-label="ผลการประเมินผู้อำนวยการ">
                <div class="parallel-toolbar"><div><h2>ผลการประเมินผู้อำนวยการ</h2><p>ตรวจและส่งผลแยกทีละหัวข้อสมรรถนะ</p></div><button class="btn btn-s" :disabled="loading || busy" @click="refresh">รีเฟรชข้อมูล</button></div>
                <p v-if="loading" role="status">กำลังโหลดข้อมูล…</p><p v-if="loadError" class="error" role="alert">{{ loadError }}</p><p v-if="message" role="status">{{ message }}</p>
                <p v-if="!loading && !batches.length" class="card">ยังไม่มีรายการประเมินแบบขนานที่ได้รับมอบหมาย</p>
                <section v-for="batch in batches" :key="batch.id" class="card parallel-batch">
                    <header class="parallel-batch-head">
                        <div><p class="parallel-context">{{ batch.director?.name }} <span>· {{ batch.round?.name }}</span></p><h3>{{ batch.competencyName || batch.items[0]?.name }}</h3></div>
                        <span class="parallel-state" :class="{ done: batch.status === 'approved' }">{{ batch.status === 'approved' ? 'อนุมัติแล้ว' : batch.status === 'paused' ? 'ส่งคืนแก้ไข' : batch.status === 'dean_pending' ? 'รออนุมัติผล' : 'อยู่ระหว่างประเมิน' }}</span>
                    </header>
                    <details class="parallel-reviewers">
                        <summary><span>ความคืบหน้าผู้ประเมิน <strong>{{ batch.completedCount }}/{{ batch.totalCount }} คน</strong></span><span class="parallel-attempt">ครั้งที่ {{ batch.attempt || 1 }} · ดูรายชื่อ</span></summary>
                        <ul class="parallel-progress"><li v-for="reviewer in batch.reviewerProgress || []" :key="reviewer.id"><span>{{ reviewer.name }}</span><span :class="{ submitted: reviewer.submitted }">{{ reviewer.submitted ? 'ส่งแล้ว' : 'ยังไม่ส่ง' }}</span></li></ul>
                    </details>
                    <p v-if="batch.reason" class="parallel-reason">เหตุผลส่งคืนหัวข้อนี้ / ขอหลักฐาน: {{ batch.reason }}</p>
                    <p v-if="batch.actorRole === 'dean' && !resultsVisible(batch)" role="status">ผู้อนุมัติสุดท้ายจะเห็นคะแนนและความคิดเห็นเมื่อผู้ประเมินทุกคนส่งครบแล้วเท่านั้น</p>
                    <template v-if="batch.actorRole === 'reviewer' || (batch.actorRole === 'dean' && resultsVisible(batch))">
                        <article v-for="(item, index) in batch.items" :key="item.assessmentId" class="parallel-item">
                            <div class="parallel-scores"><div><span>ระดับคาดหวัง</span><strong>{{ item.expected ?? item.expectedLevel }}</strong></div><div><span>ประเมินตนเอง</span><strong>{{ item.selfScore }}</strong></div><p v-if="editable(batch, item)">เลือกพฤติกรรมที่สอดคล้องกับผลการประเมินของคุณ</p></div>
                            <section class="parallel-evidence" aria-label="หลักฐานประกอบการประเมิน">
                                <h4>หลักฐานประกอบการประเมิน</h4>
                                <ul v-if="item.evidences?.length"><li v-for="attachment in item.evidences" :key="attachment.id"><a :href="attachment.url" target="_blank" rel="noopener noreferrer">{{ attachment.name }}</a> <small>{{ attachment.kind === 'link' ? 'ลิงก์' : 'ไฟล์' }}</small></li></ul>
                                <p v-else>ยังไม่มีหลักฐานแนบ</p>
                            </section>
                            <template v-if="batch.actorRole === 'dean'">
                                <p>คะแนนเฉลี่ยผู้ประเมิน: {{ item.temporaryAverage ?? '—' }}</p>
                                <div class="table-scroll"><table class="tbl"><thead><tr><th>ผู้ประเมิน</th><th>คะแนน</th><th>สถานะ</th><th>ความเห็น</th><th>พฤติกรรมที่เลือก</th></tr></thead><tbody><tr v-for="result in item.reviewerResults || []" :key="result.reviewerId"><td>{{ result.name }}</td><td>{{ result.score ?? '—' }}</td><td>{{ result.submittedAt ? 'ส่งแล้ว' : 'ยังไม่ส่ง' }}</td><td>{{ result.comment || '—' }}</td><td data-reviewer-behaviors><ul><li v-for="description in checkedDescriptions(item, result)" :key="description">{{ description }}</li></ul><span v-if="!result.checked?.length">—</span></td></tr></tbody></table></div>
                            </template>
                            <p v-if="item.method !== 'faculty'">แบบมหาวิทยาลัย: คะแนนตามพฤติกรรมที่เลือก ข้อละ 0.25 คะแนน สูงสุด 5 คะแนน</p>
                            <fieldset v-for="level in item.levels || []" :key="level.level" :disabled="!editable(batch, item)"><legend>ระดับ {{ level.level }}</legend><label v-for="indicator in level.indicators" :key="indicator.key" class="parallel-indicator" :class="{ selected: draft(batch, item).checked.includes(indicator.key) }"><input v-model="draft(batch, item).checked" type="checkbox" :value="indicator.key" /><span>{{ indicator.description }}</span></label></fieldset>
                            <label class="parallel-field">ความเห็นประกอบการประเมิน<textarea v-model="draft(batch, item).comment" class="inp" placeholder="ระบุความเห็นเพิ่มเติม (ถ้ามี)" :disabled="!canReturn(batch)" /></label>
                            <p v-if="errors[`items.${index}.checked`]" class="error" role="alert">{{ errors[`items.${index}.checked`] }}</p><p v-if="errors[`items.${index}.comment`]" class="error" role="alert">{{ errors[`items.${index}.comment`] }}</p>
                        </article>
                        <div class="parallel-actions" v-if="batch.actorRole === 'reviewer'"><button class="btn btn-s" :disabled="busy || !(batch.canReview ?? batch.canSubmit)" @click="send(batch, 'save-review')">บันทึกร่าง</button><button class="btn btn-p" :disabled="busy || !(batch.canReview ?? batch.canSubmit)" @click="send(batch, 'save-review', true)">ส่งผลหัวข้อนี้</button></div>
                        <button v-if="batch.actorRole === 'dean'" class="btn btn-p" data-finalize :disabled="busy || !ready(batch)" @click="send(batch, 'finalize')">อนุมัติผลหัวข้อนี้</button>

                    </template>
                    <p v-else>ติดตามสถานะผู้ประเมินได้ที่นี่ โดยไม่แสดงคะแนนของผู้ประเมิน</p>
                    <p v-for="(error, key) in errors" :key="key" class="error" role="alert">{{ error }}</p>
                </section>
    </section>
</template>
<style scoped>
.director-parallel-review { color:#243a47; font-size:14px; line-height:1.7; }
.parallel-toolbar { display:flex; align-items:center; justify-content:space-between; gap:16px; margin:0 0 18px; }
.parallel-toolbar h2 { margin:0; font-size:17px; font-weight:650; }
.parallel-toolbar p { margin:3px 0 0; color:#6a7884; font-size:13px; }
.parallel-toolbar .btn { flex-shrink:0; }
.parallel-batch { margin-bottom:24px; padding:0; min-width:0; overflow:hidden; border:1px solid #dce3e9; border-radius:12px; background:#fff; box-shadow:0 2px 6px #20334205; }
.parallel-batch-head { display:flex; justify-content:space-between; align-items:flex-start; gap:20px; padding:22px 24px 18px; }
.parallel-context { margin:0 0 6px; font-size:13px; font-weight:600; }
.parallel-context span { color:#71808d; font-weight:400; }
.parallel-batch-head h3 { margin:0; font-size:18px; font-weight:650; line-height:1.6; }
.parallel-state { padding:4px 10px; border-radius:6px; background:#f0f4f7; color:#586c7d; font-size:12px; white-space:nowrap; }
.parallel-state.done { background:#edf5f0; color:#35624f; }
.parallel-reviewers { margin:0 24px 20px; border:1px solid #e1e7eb; border-radius:8px; background:#fafbfc; }
.parallel-reviewers summary { display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap; gap:8px; padding:11px 14px; cursor:pointer; font-size:13px; list-style:none; }
.parallel-reviewers summary::-webkit-details-marker { display:none; }
.parallel-reviewers strong { margin-left:8px; color:#35624f; font-variant-numeric:tabular-nums; }
.parallel-attempt { color:#72818d; font-size:12px; }
.parallel-progress { list-style:none; margin:0; padding:0 14px 10px; display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); column-gap:28px; }
.parallel-progress li { display:flex; justify-content:space-between; gap:12px; padding:8px 0; border-top:1px solid #e8edf0; font-size:13px; }
.parallel-progress li>span:last-child { color:#7b8792; white-space:nowrap; font-size:12px; }
.parallel-progress li>span.submitted { color:#35624f; }
.parallel-item { margin:0 24px; padding:0 0 20px; min-width:0; }
.parallel-scores { display:flex; align-items:center; flex-wrap:wrap; gap:24px; border-top:1px solid #e7ecf0; padding:18px 0; }
.parallel-scores>div { display:flex; align-items:center; gap:12px; }
.parallel-scores span { font-size:13px; color:#647582; }
.parallel-scores strong { font-size:22px; line-height:1.2; color:#243a47; font-variant-numeric:tabular-nums; }
.parallel-scores p { margin:0 0 0 auto; font-size:12px; color:#758490; }
.parallel-evidence { padding:12px 14px; margin:0 0 22px; border-radius:8px; background:#f7f9fb; overflow-wrap:anywhere; }
.parallel-evidence h4 { margin:0; font-size:13px; font-weight:600; }
.parallel-evidence p { margin:3px 0 0; color:#7a8792; font-size:13px; }
.parallel-evidence ul { margin:6px 0 0; padding-left:20px; }.parallel-evidence li { margin:6px 0; }
fieldset { min-width:0; margin:0 0 20px; padding:0; border:1px solid #dfe6eb; border-radius:8px; overflow:hidden; }
legend { float:left; width:100%; box-sizing:border-box; padding:10px 14px; background:#f5f7f9; border-bottom:1px solid #dfe6eb; font-size:13px; font-weight:650; }
.parallel-indicator { clear:both; display:flex; align-items:flex-start; gap:12px; margin:0; padding:13px 16px; cursor:pointer; font-size:14px; line-height:1.85; }
.parallel-indicator+.parallel-indicator { border-top:1px solid #edf0f3; }
.parallel-indicator.selected { background:#f4f8f6; }
.parallel-indicator input,.parallel-evidence-check input { flex-shrink:0; width:17px; height:17px; margin:4px 0 0; accent-color:#35624f; }
.parallel-indicator input:focus-visible { outline:2px solid #35624f; outline-offset:3px; }
fieldset:disabled .parallel-indicator { cursor:default; }
.parallel-field { display:block; font-size:13px; font-weight:600; }
textarea.inp { display:block; box-sizing:border-box; width:100%; margin:8px 0 0; min-height:88px; padding:11px 12px; border:1px solid #d8e1e8; border-radius:7px; font:inherit; font-weight:400; line-height:1.7; resize:vertical; background:#fff; }
textarea.inp:focus { outline:2px solid #35624f30; border-color:#35624f; }
textarea.inp:disabled { background:#f8fafb; color:#7b8792; }
.parallel-actions { display:flex; align-items:center; justify-content:flex-end; gap:10px; margin:0 24px; padding:0 0 22px; }
.parallel-batch>button[data-finalize] { display:block; margin:0 24px 22px auto; }
.parallel-return { border-top:1px solid #e5eaee; background:#fafbfc; }
.parallel-return>summary { padding:14px 24px; cursor:pointer; color:#6b7781; font-size:13px; }
.parallel-return-body { padding:0 24px 20px; }
.parallel-return-body>p { margin:8px 0 14px; font-size:12px; color:#7a8792; }
.parallel-evidence-check { display:flex; align-items:flex-start; gap:10px; margin-top:12px; font-size:13px; }
.parallel-reason { margin:0 24px 20px; padding:12px 14px; border-left:3px solid #cf7a46; background:#fff8f2; white-space:pre-wrap; }
.parallel-batch>p { margin:14px 24px 20px; font-size:13px; color:#71808b; }
.table-scroll { overflow-x:auto; margin:12px 0 22px; }.error { color:#b91c1c; }
@media(max-width:900px) {
 .parallel-toolbar { align-items:flex-start; }.parallel-toolbar h2 { font-size:16px; }.parallel-toolbar p { max-width:220px; }
 .parallel-batch-head { padding:18px 16px 14px; gap:12px; flex-wrap:wrap; }.parallel-batch-head h3 { font-size:16px; }
 .parallel-reviewers { margin:0 16px 16px; }.parallel-progress { grid-template-columns:1fr; }
 .parallel-item { margin:0 16px; overflow-wrap:anywhere; }.parallel-scores { gap:18px; }.parallel-scores p { flex-basis:100%; margin:0; }
 .parallel-indicator { padding:12px; }.parallel-actions { margin:0 16px; }.parallel-actions .btn { flex:1; }
 .parallel-return>summary { padding:14px 16px; }.parallel-return-body { padding:0 16px 18px; }
}
</style>




