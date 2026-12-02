<script setup>
import { computed, onMounted, ref, watch } from 'vue';
const props = defineProps({ directorUserId: { type: [Number, String], default: null } });
const data = ref({ directors: [], reviewers: [], deans: [], rounds: [], routes: [] });
const loading = ref(false);
const saving = ref(false);
const error = ref('');
const errors = ref({});
const success = ref('');
const directorId = ref(props.directorUserId || '');
watch(() => props.directorUserId, value => { directorId.value = value || ''; });
const roundId = ref('');
const reviewerIds = ref([]);
const deanId = ref('');
const enabled = ref(false);
const reviewerSearch = ref('');
const directorSearch = ref('');
function directorStatus(id) {
    const saved = data.value.routes.find(row => Number(row.directorId ?? row.userId) === Number(id) && Number(row.roundId) === Number(roundId.value));
    return saved?.locked ? 'is-locked' : saved?.enabled ? 'is-enabled' : 'is-disabled';
}
const locked = computed(() => data.value.routes.some(row => Number(row.directorId ?? row.userId) === Number(directorId.value) && Number(row.roundId) === Number(roundId.value) && row.locked));
const valid = computed(() => !locked.value && !!directorId.value && !!roundId.value && !!deanId.value && reviewerIds.value.length >= 2 && new Set(reviewerIds.value).size === reviewerIds.value.length && !reviewerIds.value.map(Number).includes(Number(directorId.value)) && !reviewerIds.value.map(Number).includes(Number(deanId.value)));
function existing() {
    const saved = data.value.routes.find(row => Number(row.directorId ?? row.userId) === Number(directorId.value) && Number(row.roundId) === Number(roundId.value));
    reviewerIds.value = [...(saved?.reviewerIds || [])]; deanId.value = saved?.deanId || ''; enabled.value = saved?.enabled || false;
    errors.value = {}; success.value = '';
}
watch([directorId, roundId], existing);
async function load() {
    loading.value = true; error.value = '';
    try {
        const response = await fetch(route('admin.director-idp.index'), { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('ไม่สามารถโหลดการตั้งค่าได้');
        const result = await response.json();
        data.value = { directors: [], reviewers: [], deans: [], rounds: [], routes: [], ...result };
    } catch (failure) { error.value = failure.message; }
    finally { loading.value = false; }
}
async function save() {
    if (!valid.value || saving.value) return;
    saving.value = true; errors.value = {}; success.value = '';
    try {
        const response = await fetch(route('admin.director-idp.update', directorId.value), {
            method: 'PUT',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            body: JSON.stringify({ assessment_round_id: roundId.value, reviewer_ids: [...reviewerIds.value], dean_id: deanId.value, enabled: enabled.value }),
        });
        const result = await response.json();
        if (!response.ok) { errors.value = result.errors || { request: result.message || 'ไม่สามารถบันทึกการตั้งค่าได้' }; return; }
        await load(); success.value = 'บันทึกการตั้งค่าเรียบร้อยแล้ว';
    } catch { errors.value = { request: 'ไม่สามารถบันทึกการตั้งค่าได้ กรุณาลองใหม่' }; }
    finally { saving.value = false; }
}
onMounted(load);
</script>
<template>
    <div class="parallel-layout" :class="{ embedded: props.directorUserId }">
        <p v-if="props.directorUserId && loading" role="status">กำลังโหลดการตั้งค่า…</p>
        <div v-if="props.directorUserId && error" class="feedback feedback-error" role="alert">{{ error }} <button type="button" class="btn btn-s" @click="load">ลองใหม่</button></div>
        <aside v-if="!props.directorUserId" class="director-panel card" aria-labelledby="director-list-title">
            <h2 id="director-list-title">ผู้อำนวยการ</h2>
            <input v-model="directorSearch" type="search" class="inp" placeholder="ค้นหาผู้อำนวยการ" aria-label="ค้นหาชื่อผู้อำนวยการ" />
            <p v-if="loading" role="status">กำลังโหลดการตั้งค่า…</p>
            <div v-if="error" class="feedback feedback-error" role="alert">{{ error }} <button type="button" class="btn btn-s" @click="load">ลองใหม่</button></div>
            <p v-if="!loading && !error && !data.directors.length" class="list-empty" role="status">ยังไม่มีผู้อำนวยการให้ตั้งค่า</p>
            <template v-else-if="data.directors.length">
                <ul class="director-list">
                    <li v-for="row in data.directors.filter(row => row.name.toLocaleLowerCase().includes(directorSearch.trim().toLocaleLowerCase()))" :key="row.id">
                        <button type="button" class="director-item" :class="{ selected: Number(directorId) === Number(row.id) }" :aria-pressed="Number(directorId) === Number(row.id)" :disabled="saving" @click="directorId = row.id">
                            <span>{{ row.name }}</span>
                            <small v-if="roundId" class="status-badge" :class="directorStatus(row.id)">{{ directorStatus(row.id) === 'is-locked' ? 'ล็อก' : directorStatus(row.id) === 'is-enabled' ? 'เปิด' : 'ปิด' }}</small>
                        </button>
                    </li>
                </ul>
                <p v-if="!data.directors.some(row => row.name.toLocaleLowerCase().includes(directorSearch.trim().toLocaleLowerCase()))" class="list-empty" role="status">ไม่พบผู้อำนวยการ</p>
            </template>
        </aside>
        <section v-if="directorId" class="parallel-settings" aria-labelledby="parallel-settings-title">
        <header class="card-heading">
            <div><h2 id="parallel-settings-title">{{ data.directors.find(row => Number(row.id) === Number(directorId))?.name }}</h2><p class="form-subtitle">ผู้ประเมิน IDP ของ ผอ.</p></div>
            <span class="status-badge" :class="locked ? 'is-locked' : enabled ? 'is-enabled' : 'is-disabled'">
                {{ locked ? 'ล็อกแล้ว' : enabled ? 'เปิดใช้งาน' : 'ปิดใช้งาน' }}
            </span>
        </header>
        <form class="settings-form" @submit.prevent="save">
            <div class="field-group round-field">
                <label for="parallel-round">รอบประเมิน</label>
                <select id="parallel-round" v-model="roundId" class="sel" :disabled="saving"><option value="">เลือกรอบประเมิน</option><option v-for="row in data.rounds" :key="row.id" :value="row.id">{{ row.name }}</option></select>
                <p v-if="errors.assessment_round_id" class="field-error" role="alert">{{ errors.assessment_round_id }}</p>
            </div>
        <ul class="rules-list">
            <li>ผู้ประเมินทุกคนอยู่ลำดับที่ 1 และประเมินพร้อมกัน</li>
            <li>ผู้อนุมัติสุดท้ายอยู่ลำดับที่ 2</li>
            <li>ใช้กับอนุมัติแผน ความก้าวหน้า และปิดแผน IDP โดยรอผู้ประเมินทุกคนก่อนผู้อนุมัติสุดท้าย</li>
        </ul>
        <div class="lock-notice" :class="{ 'lock-notice-strong': locked }" role="status">
            <strong>{{ locked ? 'เริ่มชุดประเมินแล้ว — ไม่สามารถแก้ไขการตั้งค่าได้' : 'ข้อควรทราบก่อนเริ่มประเมิน' }}</strong>
            <p>{{ locked ? 'รายชื่อถูกตรึงตามข้อมูล ณ วันที่เริ่มประเมิน ไม่สามารถเปลี่ยนรายชื่อหรือการตั้งค่าของรอบนี้ได้' : 'หลังเริ่มชุดประเมินแล้ว ไม่สามารถเปลี่ยนรายชื่อหรือการตั้งค่าของรอบนั้นได้' }}</p>
        </div>
            <p v-if="!roundId" class="selection-hint" role="status">เลือกรอบประเมินเพื่อตั้งค่า</p>
            <template v-if="directorId && roundId">
                <fieldset class="reviewer-fieldset" :disabled="saving || locked || !directorId || !roundId">
                    <legend>ผู้ประเมินลำดับที่ 1 <span class="selection-count" :class="reviewerIds.length < 2 ? 'count-incomplete' : 'count-complete'">เลือกแล้ว {{ reviewerIds.length }} คน (ขั้นต่ำ 2)</span></legend>
                    <ol v-if="reviewerIds.length" class="selected-chips" aria-label="ผู้ประเมินที่เลือกตามลำดับ">
                        <li v-for="(id, index) in reviewerIds" :key="id" class="selected-chip">
                            <span>{{ index + 1 }}. {{ data.reviewers.find(row => Number(row.id) === Number(id))?.name || `ผู้ประเมิน ${id}` }}</span>
                        </li>
                    </ol>
                    <input v-model="reviewerSearch" type="search" class="inp reviewer-search" placeholder="ค้นหาชื่อหรือตำแหน่ง เช่น รองผู้อนุมัติสุดท้าย" aria-label="ค้นหาผู้ประเมินด้วยชื่อหรือตำแหน่ง" />
                    <div class="reviewer-list">
                        <label v-for="row in data.reviewers.filter(row => `${row.name} ${row.position || ''}`.toLocaleLowerCase().includes(reviewerSearch.trim().toLocaleLowerCase()))" :key="row.id" class="reviewer-option" :class="{ selected: reviewerIds.includes(row.id), unavailable: saving || locked || Number(row.id) === Number(directorId) || Number(row.id) === Number(deanId) }">
                            <input v-model="reviewerIds" type="checkbox" :value="row.id" :disabled="Number(row.id) === Number(directorId) || Number(row.id) === Number(deanId)" />
                            <span class="reviewer-info"><span>{{ row.name }}</span><small v-if="row.position">{{ row.position }}</small></span>
                            <span v-if="Number(row.id) === Number(directorId)" class="reason-badge">เป็นผู้อำนวยการ</span>
                            <span v-else-if="Number(row.id) === Number(deanId)" class="reason-badge">เป็นผู้อนุมัติสุดท้าย</span>
                        </label>
                        <p v-if="!data.reviewers.some(row => `${row.name} ${row.position || ''}`.toLocaleLowerCase().includes(reviewerSearch.trim().toLocaleLowerCase()))" class="selection-hint" role="status">ไม่พบผู้ประเมินที่ตรงกับคำค้นหา</p>
                    </div>
                </fieldset>
                <div v-if="Object.keys(errors).some(key => key === 'reviewer_ids' || key.startsWith('reviewer_ids.'))" class="feedback feedback-error" role="alert">
                    <p v-for="(validation, key) in Object.fromEntries(Object.entries(errors).filter(([key]) => key === 'reviewer_ids' || key.startsWith('reviewer_ids.')))" :key="key">{{ validation }}</p>
                </div>
                <div class="field-group">
                    <label for="parallel-dean">ผู้อนุมัติลำดับสุดท้าย</label>
                    <select id="parallel-dean" v-model="deanId" class="sel" :disabled="saving || locked || !directorId || !roundId"><option value="">เลือกผู้อนุมัติสุดท้าย</option><option v-for="row in data.deans" :key="row.id" :value="row.id" :disabled="Number(row.id) === Number(directorId) || reviewerIds.map(Number).includes(Number(row.id))">{{ row.name }}{{ row.position ? ` · ${row.position}` : '' }}</option></select>
                    <p v-if="errors.dean_id" class="field-error" role="alert">{{ errors.dean_id }}</p>
                </div>
                <ol class="workflow" aria-label="ลำดับการประเมิน">
                    <li><strong>ลำดับ 1: ผู้ประเมิน {{ reviewerIds.length }} คน</strong><span>ประเมินพร้อมกัน</span></li>
                    <li class="workflow-arrow" aria-hidden="true">→</li>
                    <li><strong>ลำดับ 2: ผู้อนุมัติสุดท้าย</strong><span>{{ data.deans.find(row => Number(row.id) === Number(deanId))?.name || 'ยังไม่ได้เลือกผู้อนุมัติสุดท้าย' }}</span></li>
                </ol>
                <div class="field-group">
                    <label class="enable-control"><input v-model="enabled" type="checkbox" role="switch" :aria-checked="enabled" :disabled="saving || locked || !directorId || !roundId" /><span>เปิดใช้ IDP แบบขนานสำหรับผู้อำนวยการและรอบนี้</span></label>
                    <p v-if="errors.enabled" class="field-error" role="alert">{{ errors.enabled }}</p>
                </div>
            </template>
            <div v-if="Object.keys(errors).some(key => !['assessment_round_id', 'reviewer_ids', 'dean_id', 'enabled'].includes(key) && !key.startsWith('reviewer_ids.'))" class="feedback feedback-error" role="alert">
                <p v-for="(validation, key) in Object.fromEntries(Object.entries(errors).filter(([key]) => !['assessment_round_id', 'reviewer_ids', 'dean_id', 'enabled'].includes(key) && !key.startsWith('reviewer_ids.')))" :key="key">{{ validation }}</p>
            </div>
            <div v-if="success" class="feedback feedback-success" role="status">{{ success }}</div>
            <footer class="save-footer">
                <p v-if="saving || loading || !valid" class="save-reason" role="status">
                    {{ saving ? 'กำลังบันทึก…' : loading ? 'กำลังโหลดการตั้งค่า…' : locked ? 'รอบนี้ถูกล็อกแล้ว' : !directorId || !roundId ? 'เลือกผู้อำนวยการและรอบประเมินเพื่อตั้งค่า' : reviewerIds.length < 2 ? 'เลือกผู้ประเมินอย่างน้อย 2 คน' : !deanId ? 'ยังไม่ได้เลือกผู้อนุมัติสุดท้าย' : 'ตรวจสอบรายชื่อผู้ประเมิน ต้องไม่ซ้ำกันและไม่ใช่ผู้อำนวยการหรือผู้อนุมัติสุดท้ายที่เลือก' }}
                </p>
                <button class="btn btn-p" :disabled="saving || loading || !valid">บันทึกการตั้งค่าแบบขนาน</button>
            </footer>
        </form>
        </section>
        <div v-else class="director-placeholder card" role="status"><strong>เลือกผู้อำนวยการทางซ้ายเพื่อตั้งค่า</strong><span>กำหนดผู้ประเมินและผู้อนุมัติสุดท้ายสำหรับแต่ละรอบประเมิน</span></div>
    </div>
</template>
<style scoped>
.parallel-layout.embedded { grid-template-columns:minmax(0,1fr); }
.parallel-layout { --accent:#c94329; --border:#dce1e7; --muted:#64748b; display:grid; grid-template-columns:320px minmax(0,1fr); gap:14px; align-items:start; min-width:0; color:#1f2937; }
.director-panel { display:grid; gap:12px; padding:14px; position:sticky; top:12px; border:1px solid var(--border); border-radius:10px; background:#fff; min-width:0; }.director-panel h2 { margin:0; font-size:15px; font-weight:700; }
.director-list { margin:0; padding:3px; list-style:none; display:grid; gap:6px; max-height:60vh; overflow-y:auto; }
.director-item { display:flex; align-items:center; justify-content:space-between; gap:8px; width:100%; padding:10px 12px; text-align:left; border:1px solid var(--border); border-radius:10px; background:#fff; font:inherit; cursor:pointer; }.director-item > span { min-width:0; overflow-wrap:anywhere; font-weight:700; }.director-item:hover:not(:disabled) { border-color:var(--accent); }.director-item.selected { border-color:var(--accent); background:#fff7f4; box-shadow:0 0 0 2px #fde4dc; }.director-item:disabled { cursor:not-allowed; opacity:.6; }
.list-empty { margin:0; color:var(--muted); font-size:13px; }
.director-placeholder { display:grid; gap:6px; place-content:center; justify-items:center; min-height:420px; padding:24px; text-align:center; color:var(--muted); background:#fff; border:1px solid var(--border); border-radius:10px; }.director-placeholder strong { font-size:16px; }.director-placeholder span { font-size:13px; }
.parallel-settings { background:#f9fafb; border:1px solid var(--border); border-radius:10px; padding:24px; margin:0; display:grid; gap:16px; min-width:0; }
.parallel-settings > *, .settings-form { width:100%; max-width:760px; justify-self:start; box-sizing:border-box; }.form-subtitle { color:var(--muted); font-size:13px; margin-top:4px !important; }
.parallel-settings p, .parallel-settings h2 { margin:0; }
.card-heading { display:flex; align-items:flex-start; justify-content:space-between; gap:16px; }
.card-heading h2 { font-size:18px; font-weight:700; line-height:1.5; }
.status-badge, .fc-badge, .reason-badge, .selection-count { font-size:12px; font-weight:600; border-radius:999px; padding:4px 10px; }
.status-badge { flex-shrink:0; }
.is-disabled { background:#e5e7eb; color:#4b5563; }.is-enabled, .count-complete { background:#dcfce7; color:#166534; }.is-locked { background:#fef3c7; color:#92400e; }.count-incomplete { background:#fee2e2; color:#991b1b; }
.rules-list { margin:0; padding-left:20px; line-height:1.5; font-size:13px; }.rules-list li + li { margin-top:2px; }
.lock-notice { background:#fffbeb; border:1px solid #fde68a; border-radius:8px; padding:10px 12px; color:#854d0e; line-height:1.5; font-size:13px; }.lock-notice-strong { background:#fef3c7; border-color:#d97706; border-left-width:4px; }.lock-notice p { margin-top:4px; }
.settings-form, .field-group { display:grid; gap:16px; min-width:0; }.field-group { gap:8px; }
.field-group > label, legend { font-weight:600; }.sel, .inp { width:100%; min-width:0; background:#fff; }
.selection-hint, .save-reason { color:var(--muted); font-size:13px; line-height:1.6; }
.selection-hint { padding:12px; text-align:center; }
.reviewer-fieldset { min-width:0; margin:0; padding:16px; border:1px solid var(--border); border-radius:8px; background:#fff; }
.reviewer-fieldset legend { padding:0 6px; line-height:2.2; }.selection-count { display:inline-block; margin-left:6px; line-height:1.5; }
.selected-chips { display:flex; flex-wrap:wrap; gap:8px; list-style:none; margin:0 0 12px; padding:0; }
.selected-chip { display:flex; flex-wrap:wrap; align-items:center; gap:6px; padding:6px 10px; background:#fff1ed; border:1px solid #efc0b5; border-radius:8px; font-size:13px; }
.fc-badge { background:#fff1ed; color:#9a3412; }.reason-badge { background:#e5e7eb; color:#4b5563; }
.reviewer-search { margin-bottom:12px; }.reviewer-list { display:grid; gap:8px; max-height:320px; overflow-y:auto; padding:4px; scrollbar-gutter:stable; }
.reviewer-option { display:flex; align-items:center; gap:12px; border:1px solid var(--border); border-radius:8px; padding:12px; cursor:pointer; background:#fff; transition:background .15s,border-color .15s; }
.reviewer-option:hover:not(.unavailable) { border-color:var(--accent); background:#fff8f5; }.reviewer-option.selected { border-color:var(--accent); background:#fff1ed; }.reviewer-option.unavailable { opacity:.6; cursor:not-allowed; }
.reviewer-info { flex:1; min-width:0; display:grid; gap:2px; overflow-wrap:anywhere; }.reviewer-info small { color:var(--muted); }
input[type='checkbox'] { width:18px; height:18px; margin:0; flex-shrink:0; accent-color:var(--accent); }
.workflow { display:flex; align-items:stretch; gap:12px; list-style:none; padding:0; margin:0; }.workflow > li:not(.workflow-arrow) { flex:1; min-width:0; border:1px solid var(--border); background:#fff; border-radius:8px; padding:12px; display:grid; gap:4px; overflow-wrap:anywhere; }.workflow span { color:var(--muted); font-size:13px; }.workflow-arrow { align-self:center; color:var(--accent); font-size:22px; }
.enable-control { display:flex; gap:12px; align-items:center; cursor:pointer; padding:12px 0; line-height:1.6; }
.feedback { border:1px solid; border-radius:8px; padding:12px 16px; line-height:1.6; overflow-wrap:anywhere; }.feedback p + p { margin-top:4px; }.feedback-error { color:#991b1b; background:#fef2f2; border-color:#fecaca; }.feedback-success { color:#166534; background:#f0fdf4; border-color:#bbf7d0; }.field-error { color:#b91c1c; font-size:13px; }
.save-footer { display:flex; justify-content:flex-end; align-items:center; gap:16px; border-top:1px solid var(--border); padding-top:16px; }.save-reason { text-align:right; }.save-footer .btn { flex-shrink:0; }
:is(input, select, button):focus-visible { outline:3px solid var(--accent); outline-offset:3px; }.reviewer-option:focus-within { outline:2px solid var(--accent); outline-offset:2px; }
@media(max-width:900px) { .parallel-layout { grid-template-columns:minmax(0,1fr); }.director-panel { position:static; }.director-list { max-height:260px; }.director-placeholder { min-height:260px; }.parallel-settings { padding:20px; overflow-wrap:anywhere; }.card-heading { flex-wrap:wrap; }.reviewer-option { flex-wrap:wrap; }.workflow { flex-direction:column; }.workflow-arrow { transform:rotate(90deg); }.save-footer { flex-direction:column; align-items:stretch; }.save-reason { text-align:left; }.save-footer .btn { white-space:normal; }.selection-count { margin-left:0; } }
</style>


