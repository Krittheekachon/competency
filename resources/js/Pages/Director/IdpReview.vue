<script setup>
import { reactive } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import IdpActivityFormReadonly from '../../Components/IdpActivityFormReadonly.vue';
const props = defineProps({ items: { type: Array, default: () => [] } });
const page = usePage();
const drafts = reactive({});
const busy = reactive({});
const stageNames = { plan: 'อนุมัติแผน IDP', progress: 'ตรวจความก้าวหน้า', completion: 'ปิดแผน IDP' };
function activityDetails(activity) {
    let formDetails = activity.form_details || {};
    if (typeof formDetails === 'string') {
        try { formDetails = JSON.parse(formDetails); } catch { formDetails = {}; }
    }
    return { ...activity, name: activity.activity_name, formCode: activity.form_code, formDetails };
}
function draft(item) {
    return drafts[item.id] ||= { comment: '', operationStatus: 'as_planned', operationReason: '', achievementStatus: 'met', achievementNote: '' };
}
function send(item, decision) {
    if (!item.canReview || busy[item.id]) return;
    const value = draft(item);
    if (decision === 'rejected' && !value.comment.trim()) return;
    const payload = item.stage === 'plan' ? { idpItemId: item.itemId, comment: value.comment }
        : item.stage === 'completion' ? { completionPublicId: item.completionPublicId, ...value }
        : { decision, comment: value.comment };
    const endpoint = item.stage === 'plan' ? route(decision === 'approved' ? 'idp-items.approve' : 'idp-items.reject')
        : item.stage === 'completion' ? route(decision === 'approved' ? 'idp-completions.approve' : 'idp-completions.reject')
        : route('director-idp.progress', item.id);
    busy[item.id] = true;
    router.post(endpoint, payload, { preserveScroll: true, onFinish: () => { busy[item.id] = false; } });
}
</script>

<template>
    <Head title="ตรวจ IDP ผอ." />
    <main class="idp-review-page">
        <header class="review-heading"><div><h1>ตรวจ IDP ผอ.</h1><p>ลำดับ 1: ผู้ประเมินทุกคนพร้อมกัน → ลำดับ 2: ผู้อนุมัติสุดท้าย</p></div><Link :href="route('dashboard')" class="btn btn-s">กลับหน้าหลัก</Link></header>
        <div v-if="Object.keys(page.props.errors || {}).length" class="feedback error" role="alert"><p v-for="(message, key) in page.props.errors" :key="key">{{ message }}</p></div>
        <p v-if="!items.length" class="card">ยังไม่มีรายการ IDP ผอ. ที่ได้รับมอบหมาย</p>
        <section v-for="item in items" :key="item.id" class="card review-item">
            <h2>{{ item.directorName }} · {{ item.roundName }}</h2>
            <p>{{ stageNames[item.stage] }} · ครั้งที่ {{ item.version }} · สถานะ {{ item.status }}</p>
            <p>ผู้ประเมินส่งแล้ว {{ item.completedCount }}/{{ item.totalCount }} คน</p>
            <p v-if="item.returnReason" class="feedback error" role="status">เหตุผลส่งคืน: {{ item.returnReason }}</p>
            <ul class="progress-list"><li v-for="person in item.reviewerProgress" :key="person.id">{{ person.name }} — {{ person.submitted ? 'อนุมัติแล้ว' : 'รอผล' }}</li></ul>
            <p v-if="item.actorRole === 'dean' && !item.content" role="status">รอผู้ประเมินทุกคนส่งครบก่อนเปิดรายละเอียดและความคิดเห็น</p>
            <template v-if="item.content">
                <dl class="plan-summary"><dt>เป้าหมาย</dt><dd>{{ item.content.goal || '—' }}</dd><dt>เกณฑ์ความสำเร็จ</dt><dd>{{ item.content.successCriteria || '—' }}</dd></dl>
                <div class="table-scroll"><table class="tbl"><thead><tr><th>กิจกรรม</th><th>น้ำหนัก</th><th>ช่วงเวลา</th></tr></thead><tbody><tr v-for="activity in item.content.activities" :key="activity.id"><td>{{ activity.activity_name || '—' }}</td><td>{{ activity.weight_percent }}%</td><td>{{ activity.start_date }} – {{ activity.end_date }}</td></tr></tbody></table></div>
                <details v-for="activity in item.content.activities.filter(activity => activity.form_code)" :key="`form-${activity.id}`"><summary>รายละเอียด {{ activity.activity_name }}</summary><IdpActivityFormReadonly :activity="activityDetails(activity)" :employee="{ name: item.directorName }" :competency="{}" /></details>
                <section v-if="item.content.progress" class="progress-note"><h3>รายงานความก้าวหน้า</h3><p>{{ item.content.progress.period_start }} – {{ item.content.progress.period_end }}</p><p>{{ item.content.progress.progress_note }}</p></section>
                <section v-for="update in item.content.updates || []" :key="update.id" class="progress-note"><h3>ความก้าวหน้าหัวข้อ {{ Number(update.topic_index) + 1 }}</h3><p>{{ update.period_start }} – {{ update.period_end }}</p><p>{{ update.progress_note }}</p></section>
                <ul v-if="item.evidences?.length"><li v-for="evidence in item.evidences" :key="evidence.id"><a :href="evidence.url" target="_blank" rel="noopener noreferrer">{{ evidence.name }}</a></li></ul>
            </template>
            <div v-if="item.results.length" class="table-scroll"><table class="tbl"><thead><tr><th>ผู้ประเมิน</th><th>ผล</th><th>ความคิดเห็น</th></tr></thead><tbody><tr v-for="(result, index) in item.results" :key="index"><td>{{ result.name }}</td><td>{{ result.decision === 'approved' ? 'อนุมัติ' : 'ส่งคืน' }}</td><td>{{ result.comment || '—' }}</td></tr></tbody></table></div>
            <form v-if="item.canReview" class="review-form" @submit.prevent="send(item, 'approved')">
                <template v-if="item.stage === 'completion'">
                    <label>การดำเนินการ<select v-model="draft(item).operationStatus" class="sel"><option value="as_planned">เป็นไปตามแผน</option><option value="not_as_planned">ไม่เป็นไปตามแผน</option></select></label>
                    <label v-if="draft(item).operationStatus === 'not_as_planned'">เหตุผล<textarea v-model="draft(item).operationReason" class="inp" required /></label>
                    <label>ผลสำเร็จ<select v-model="draft(item).achievementStatus" class="sel"><option value="exceeded">เกินเป้าหมาย</option><option value="met">บรรลุเป้าหมาย</option><option value="not_met">ไม่บรรลุเป้าหมาย</option></select></label>
                    <label v-if="draft(item).achievementStatus === 'not_met'">สิ่งที่ควรพัฒนาต่อ<textarea v-model="draft(item).achievementNote" class="inp" required /></label>
                </template>
                <label>ความคิดเห็น / เหตุผลส่งคืน<textarea v-model="draft(item).comment" class="inp" maxlength="5000" /></label>
                <div class="actions"><button type="button" class="btn btn-s" :disabled="busy[item.id] || !draft(item).comment.trim()" @click="send(item, 'rejected')">ส่งคืนให้ ผอ. แก้ไข</button><button type="submit" class="btn btn-p" :disabled="busy[item.id]">{{ item.actorRole === 'dean' ? 'ยืนยันผลสุดท้าย' : 'ยืนยันส่งผล' }}</button></div>
            </form>
        </section>
    </main>
</template>

<style scoped>
.idp-review-page { max-width:1100px; margin:24px auto; padding:0 20px; display:grid; gap:16px; }.review-heading { display:flex; align-items:center; justify-content:space-between; gap:16px; }.review-heading h1 { font-size:22px; font-weight:700; margin:0; }.review-heading p { color:#64748b; }.review-item { display:grid; gap:14px; padding:24px; min-width:0; }.review-item h2 { font-size:18px; font-weight:700; margin:0; }.review-item p { margin:0; }.progress-list { display:flex; flex-wrap:wrap; gap:8px 24px; padding-left:20px; margin:0; }.plan-summary { display:grid; grid-template-columns:auto 1fr; gap:8px 16px; }.plan-summary dt { font-weight:700; }.plan-summary dd { margin:0; white-space:pre-wrap; }.review-form { display:grid; gap:16px; }.review-form label { display:grid; gap:6px; }.actions { display:flex; justify-content:flex-end; flex-wrap:wrap; gap:12px; }.table-scroll { overflow:auto; }.progress-note { background:#f9fafb; border:1px solid #e5e7eb; border-radius:8px; padding:16px; white-space:pre-wrap; }.feedback { padding:16px; border-radius:8px; }.error { background:#fef2f2; color:#991b1b; }
@media(max-width:900px) { .idp-review-page { margin:12px auto; padding:0 12px; }.review-heading { align-items:flex-start; flex-direction:column; }.review-item { padding:16px; }.plan-summary { grid-template-columns:1fr; } }
</style>
