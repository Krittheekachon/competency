<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { dropdownPlacement } from './dropdownPlacement';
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
const deanSearch = ref('');
const deanPickerOpen = ref(false);
const activeDeanIndex = ref(0);
const deanPicker = ref(null);
const reviewerPicker = ref(null);
const deanPlacement = ref({ opensUp: false, maxHeight: 240 });
const reviewerPlacement = ref({ opensUp: false, maxHeight: 240 });
function positionMenu(element, count, placement, open) {
    if (!element || typeof window === 'undefined') return;
    const viewport = window.visualViewport;
    const bounds = { top: viewport?.offsetTop || 0, bottom: viewport ? viewport.offsetTop + viewport.height : window.innerHeight };
    let parent = element.parentElement;
    while (parent) {
        const style = window.getComputedStyle(parent);
        if (/(auto|scroll|hidden|clip)/.test(style.overflowY)) {
            const rect = parent.getBoundingClientRect();
            bounds.top = Math.max(bounds.top, rect.top + parent.clientTop);
            bounds.bottom = Math.min(bounds.bottom, rect.top + parent.clientTop + parent.clientHeight);
        }
        parent = parent.parentElement;
    }
    const anchor = element.getBoundingClientRect();
    if (anchor.top < bounds.top || anchor.bottom > bounds.bottom) {
        open.value = false;
        return;
    }
    const next = dropdownPlacement(anchor, bounds, count);
    if (placement.value.opensUp !== next.opensUp || placement.value.maxHeight !== next.maxHeight) placement.value = next;
}
function updateDropdownPositions() {
    if (deanPickerOpen.value) positionMenu(deanPicker.value, filteredDeans.value.length, deanPlacement, deanPickerOpen);
    if (reviewerPickerOpen.value) positionMenu(reviewerPicker.value, filteredReviewers.value.length, reviewerPlacement, reviewerPickerOpen);
}
const selectedDeanLabel = computed(() => {
    const row = data.value.deans.find(row => Number(row.id) === Number(deanId.value));
    return row ? `${row.name}${row.position ? ` · ${row.position}` : ''}` : '';
});
const filteredDeans = computed(() => {
    const keyword = deanSearch.value.trim().toLocaleLowerCase();
    return data.value.deans.filter(row => Number(row.id) !== Number(directorId.value)
        && !reviewerIds.value.map(Number).includes(Number(row.id))
        && `${row.name} ${row.position || ''}`.toLocaleLowerCase().includes(keyword));
});
watch(deanSearch, () => { activeDeanIndex.value = 0; });
function openDeanPicker() {
    if (saving.value || locked.value || !directorId.value || !roundId.value) return;
    deanPickerOpen.value = true;
    positionMenu(deanPicker.value, filteredDeans.value.length, deanPlacement, deanPickerOpen);
}
function chooseDean(row) {
    if (saving.value || locked.value || !directorId.value || !roundId.value
        || !filteredDeans.value.some(candidate => Number(candidate.id) === Number(row.id))) return;
    deanId.value = row.id;
    deanSearch.value = '';
    deanPickerOpen.value = false;
}
function closeDeanPicker(event) {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        deanPickerOpen.value = false;
        deanSearch.value = '';
    }
}
function handleDeanKeydown(event) {
    if (event.key === 'Escape' && deanPickerOpen.value) {
        event.preventDefault(); event.stopPropagation();
        deanPickerOpen.value = false; deanSearch.value = ''; return;
    }
    if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        const wasOpen = deanPickerOpen.value;
        openDeanPicker();
        const count = filteredDeans.value.length;
        if (count) activeDeanIndex.value = wasOpen ? (activeDeanIndex.value + (event.key === 'ArrowDown' ? 1 : -1) + count) % count : 0;
    }
    if (event.key === 'Enter' && deanPickerOpen.value) {
        event.preventDefault();
        const row = filteredDeans.value[activeDeanIndex.value];
        if (row) chooseDean(row);
    }
}
const enabled = ref(false);
const reviewerSearch = ref('');
const reviewerPickerOpen = ref(false);
const activeReviewerIndex = ref(0);
const filteredReviewers = computed(() => {
    const keyword = reviewerSearch.value.trim().toLocaleLowerCase();
    return data.value.reviewers.filter(row => Number(row.id) !== Number(directorId.value)
        && Number(row.id) !== Number(deanId.value)
        && !reviewerIds.value.map(Number).includes(Number(row.id))
        && `${row.name} ${row.position || ''}`.toLocaleLowerCase().includes(keyword));
});
watch(reviewerSearch, () => { activeReviewerIndex.value = 0; });
function openReviewerPicker() {
    if (saving.value || locked.value || !directorId.value || !roundId.value) return;
    reviewerPickerOpen.value = true;
    positionMenu(reviewerPicker.value, filteredReviewers.value.length, reviewerPlacement, reviewerPickerOpen);
}
function chooseReviewer(row) {
    if (saving.value || locked.value || !directorId.value || !roundId.value
        || !filteredReviewers.value.some(candidate => Number(candidate.id) === Number(row.id))) return;
    reviewerIds.value = [...reviewerIds.value, row.id];
    reviewerSearch.value = ''; reviewerPickerOpen.value = false;
}
function removeReviewer(id) {
    if (saving.value || locked.value) return;
    reviewerIds.value = reviewerIds.value.filter(value => Number(value) !== Number(id));
}
function closeReviewerPicker(event) {
    if (!event.currentTarget.contains(event.relatedTarget)) {
        reviewerPickerOpen.value = false; reviewerSearch.value = '';
    }
}
function handleReviewerKeydown(event) {
    if (event.key === 'Escape' && reviewerPickerOpen.value) {
        event.preventDefault(); event.stopPropagation();
        reviewerPickerOpen.value = false; reviewerSearch.value = ''; return;
    }
    if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        const wasOpen = reviewerPickerOpen.value;
        openReviewerPicker();
        const count = filteredReviewers.value.length;
        if (count) activeReviewerIndex.value = wasOpen ? (activeReviewerIndex.value + (event.key === 'ArrowDown' ? 1 : -1) + count) % count : 0;
    }
    if (event.key === 'Enter' && reviewerPickerOpen.value) {
        event.preventDefault();
        const row = filteredReviewers.value[activeReviewerIndex.value];
        if (row) chooseReviewer(row);
    }
}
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
    deanSearch.value = ''; deanPickerOpen.value = false;
    reviewerSearch.value = ''; reviewerPickerOpen.value = false;
}
watch([directorId, roundId], existing);
async function load() {
    loading.value = true; error.value = '';
    try {
        const response = await fetch(route('admin.director-parallel.index'), { headers: { Accept: 'application/json' } });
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
        const response = await fetch(route('admin.director-parallel.update', directorId.value), {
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
watch([filteredDeans, filteredReviewers, reviewerIds], updateDropdownPositions, { flush: 'post' });
onMounted(() => {
    load();
    window.addEventListener('resize', updateDropdownPositions);
    window.addEventListener('scroll', updateDropdownPositions, true);
    window.visualViewport?.addEventListener('resize', updateDropdownPositions);
    window.visualViewport?.addEventListener('scroll', updateDropdownPositions);
});
onBeforeUnmount(() => {
    window.removeEventListener('resize', updateDropdownPositions);
    window.removeEventListener('scroll', updateDropdownPositions, true);
    window.visualViewport?.removeEventListener('resize', updateDropdownPositions);
    window.visualViewport?.removeEventListener('scroll', updateDropdownPositions);
});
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
        <div class="form-column">
        <header class="card-heading">
            <div><h2 id="parallel-settings-title">{{ data.directors.find(row => Number(row.id) === Number(directorId))?.name }}</h2><p class="form-subtitle">การประเมินผู้อำนวยการแบบขนาน</p></div>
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
            <p v-if="!roundId" class="selection-hint round-hint" role="status">เลือกรอบประเมินเพื่อตั้งค่า</p>
            <template v-if="directorId && roundId">
                <fieldset class="reviewer-fieldset" :disabled="saving || locked || !directorId || !roundId">
                    <legend>ผู้ประเมินร่วม <span class="selection-count" :class="reviewerIds.length < 2 ? 'count-incomplete' : 'count-complete'">{{ reviewerIds.length }} คน · ขั้นต่ำ 2</span></legend>
                    <p class="field-help">ทุกคนประเมินพร้อมกัน ผู้ที่เลือกคนแรกเป็นผู้อนุมัติหัวข้อ FC</p>
                    <div ref="reviewerPicker" class="dean-picker reviewer-picker" @focusout="closeReviewerPicker">
                        <input id="parallel-reviewers" class="inp" type="text" role="combobox" autocomplete="off" aria-label="ค้นหาผู้ประเมินด้วยชื่อหรือตำแหน่ง" aria-autocomplete="list" aria-controls="parallel-reviewer-options" :aria-expanded="reviewerPickerOpen" :aria-activedescendant="reviewerPickerOpen && filteredReviewers[activeReviewerIndex] ? `parallel-reviewer-option-${filteredReviewers[activeReviewerIndex].id}` : undefined" v-model="reviewerSearch" placeholder="ค้นหาชื่อหรือตำแหน่งผู้ประเมิน" @focus="openReviewerPicker" @click="openReviewerPicker" @input="openReviewerPicker" @keydown="handleReviewerKeydown" />
                        <div v-if="reviewerPickerOpen" class="dean-picker-menu" :class="{ 'opens-up': reviewerPlacement.opensUp }" :style="{ '--dropdown-max-height': `${reviewerPlacement.maxHeight}px` }">
                            <ul id="parallel-reviewer-options" role="listbox" aria-label="ผู้ประเมินที่เลือกเพิ่มได้">
                                <li v-for="(row, index) in filteredReviewers" :id="`parallel-reviewer-option-${row.id}`" :key="row.id" role="option" :aria-selected="false" :class="{ active: activeReviewerIndex === index }" @mousedown.prevent @click="chooseReviewer(row)">
                                    <span><strong>{{ row.name }}</strong><small v-if="row.position">{{ row.position }}</small></span>
                                </li>
                            </ul>
                            <p v-if="!filteredReviewers.length" class="selection-hint" role="status">ไม่พบผู้ประเมินที่เลือกเพิ่มได้</p>
                        </div>
                    </div>
                    <ol v-if="reviewerIds.length" class="selected-chips" aria-label="ผู้ประเมินที่เลือกตามลำดับ">
                        <li v-for="(id, index) in reviewerIds" :key="id" class="selected-chip">
                            <span>{{ data.reviewers.find(row => Number(row.id) === Number(id))?.name || `ผู้ประเมิน ${id}` }}</span>
                            <span v-if="index === 0" class="fc-badge">ผู้อนุมัติ FC</span>
                            <button type="button" class="remove-reviewer" :aria-label="`นำ ${data.reviewers.find(row => Number(row.id) === Number(id))?.name || 'ผู้ประเมิน'} ออกจากรายชื่อ`" @click="removeReviewer(id)">×</button>
                        </li>
                    </ol>
                </fieldset>
                <div v-if="Object.keys(errors).some(key => key === 'reviewer_ids' || key.startsWith('reviewer_ids.'))" class="feedback feedback-error" role="alert">
                    <p v-for="(validation, key) in Object.fromEntries(Object.entries(errors).filter(([key]) => key === 'reviewer_ids' || key.startsWith('reviewer_ids.')))" :key="key">{{ validation }}</p>
                </div>
                <div class="field-group">
                    <label for="parallel-dean">ผู้อนุมัติผลลำดับสุดท้าย</label>
                    <div ref="deanPicker" class="dean-picker" @focusout="closeDeanPicker">
                        <div class="dean-picker-control">
                            <input id="parallel-dean" class="inp" type="text" role="combobox" autocomplete="off" aria-autocomplete="list" aria-controls="parallel-dean-options" :aria-expanded="deanPickerOpen" :aria-activedescendant="deanPickerOpen && filteredDeans[activeDeanIndex] ? `parallel-dean-option-${filteredDeans[activeDeanIndex].id}` : undefined" :value="deanPickerOpen ? deanSearch : selectedDeanLabel" :disabled="saving || locked || !directorId || !roundId" placeholder="ค้นหาชื่อหรือตำแหน่งผู้อนุมัติ" @focus="openDeanPicker" @click="openDeanPicker" @input="deanSearch = $event.target.value; openDeanPicker()" @keydown="handleDeanKeydown" />
                        </div>
                        <div v-if="deanPickerOpen" class="dean-picker-menu" :class="{ 'opens-up': deanPlacement.opensUp }" :style="{ '--dropdown-max-height': `${deanPlacement.maxHeight}px` }">
                            <ul id="parallel-dean-options" role="listbox" aria-label="ผู้อนุมัติผลลำดับสุดท้าย">
                                <li v-for="(row, index) in filteredDeans" :id="`parallel-dean-option-${row.id}`" :key="row.id" role="option" :aria-selected="Number(deanId) === Number(row.id)" :class="{ active: activeDeanIndex === index, chosen: Number(deanId) === Number(row.id) }" @mousedown.prevent @click="chooseDean(row)">
                                    <span><strong>{{ row.name }}</strong><small v-if="row.position">{{ row.position }}</small></span><span v-if="Number(deanId) === Number(row.id)" class="dean-chosen-mark" aria-hidden="true">✓</span>
                                </li>
                            </ul>
                            <p v-if="!filteredDeans.length" class="selection-hint" role="status">ไม่พบผู้อนุมัติที่เลือกได้</p>
                        </div>
                    </div>
                    <p v-if="errors.dean_id" class="field-error" role="alert">{{ errors.dean_id }}</p>
                </div>
                <div class="field-group">
                    <label class="enable-control"><span class="enable-copy"><strong>ใช้การประเมินแบบขนาน</strong><small>สำหรับผู้อำนวยการและรอบที่เลือก</small></span><input v-model="enabled" type="checkbox" role="switch" :aria-checked="enabled" :disabled="saving || locked || !directorId || !roundId" /></label>
                    <p v-if="errors.enabled" class="field-error" role="alert">{{ errors.enabled }}</p>
                </div>
            </template>
            <div v-if="Object.keys(errors).some(key => !['assessment_round_id', 'reviewer_ids', 'dean_id', 'enabled'].includes(key) && !key.startsWith('reviewer_ids.'))" class="feedback feedback-error" role="alert">
                <p v-for="(validation, key) in Object.fromEntries(Object.entries(errors).filter(([key]) => !['assessment_round_id', 'reviewer_ids', 'dean_id', 'enabled'].includes(key) && !key.startsWith('reviewer_ids.')))" :key="key">{{ validation }}</p>
            </div>
            <div v-if="success" class="feedback feedback-success" role="status">{{ success }}</div>
            <footer class="save-footer">
                <p v-if="saving || loading || !valid" class="save-reason" role="status">
                    {{ saving ? 'กำลังบันทึก…' : loading ? 'กำลังโหลดการตั้งค่า…' : !roundId ? 'ยังไม่ได้เลือกรอบประเมิน' : reviewerIds.length < 2 ? 'เลือกผู้ประเมินอย่างน้อย 2 คน' : !deanId ? 'ยังไม่ได้เลือกผู้อนุมัติสุดท้าย' : locked ? 'รอบนี้ถูกล็อกแล้ว' : 'ตรวจสอบรายชื่อผู้ประเมิน ต้องไม่ซ้ำกันและไม่ใช่ผู้อำนวยการหรือผู้อนุมัติสุดท้ายที่เลือก' }}
                </p>
                <button class="btn btn-p" :disabled="saving || loading || !valid">{{ saving ? 'กำลังบันทึก…' : 'บันทึกการตั้งค่า' }}</button>
            </footer>
        </form>
        </div>
        <aside class="settings-info" aria-label="คำแนะนำและลำดับการประเมิน">
            <h3>เส้นทางการประเมิน</h3>
            <ol class="workflow" aria-label="ลำดับการประเมิน">
                <li><span class="workflow-step" aria-hidden="true">1</span><div><strong>ประเมินพร้อมกัน</strong><span>ผู้ประเมิน {{ reviewerIds.length }} คน</span></div></li>
                <li><span class="workflow-step" aria-hidden="true">2</span><div><strong>อนุมัติผล</strong><span>{{ data.deans.find(row => Number(row.id) === Number(deanId))?.name || 'ยังไม่ได้เลือกผู้อนุมัติสุดท้าย' }}</span></div></li>
            </ol>
            <div class="fc-approver-note"><span>ผู้อนุมัติหัวข้อ FC</span><strong>{{ data.reviewers.find(row => Number(row.id) === Number(reviewerIds[0]))?.name || 'ผู้ประเมินคนแรกที่เลือก' }}</strong><small>ใช้เมื่อรอบกำหนดให้เลือกหัวข้อ FC ก่อนประเมิน</small></div>
            <div class="lock-notice" :class="{ 'lock-notice-strong': locked }" role="status">
                <strong>{{ locked ? 'ล็อกการตั้งค่าแล้ว' : 'แก้ไขได้ก่อนเริ่มประเมิน' }}</strong>
                <p>{{ locked ? 'รอบนี้เริ่มประเมินแล้ว จึงไม่สามารถเปลี่ยนรายชื่อหรือการตั้งค่าได้' : 'เมื่อเริ่มประเมิน รายชื่อและการตั้งค่าของรอบนี้จะถูกล็อก' }}</p>
            </div>
        </aside>
        </section>
        <div v-else class="director-placeholder card" role="status"><strong>เลือกผู้อำนวยการทางซ้ายเพื่อตั้งค่า</strong><span>กำหนดผู้ประเมินและผู้อนุมัติสุดท้ายสำหรับแต่ละรอบประเมิน</span></div>
    </div>
</template>
<style scoped>
.parallel-layout { --accent:#c94329; --border:#e2e6ea; --muted:#66717e; display:grid; grid-template-columns:250px minmax(0,1fr); gap:20px; align-items:start; min-width:0; color:#26313d; font-size:14px; line-height:1.6; }
.parallel-layout.embedded { grid-template-columns:minmax(0,1fr); }
.parallel-layout.embedded .parallel-settings { padding:0; border:0; border-radius:0; }
.director-panel { display:grid; gap:12px; padding:16px; position:sticky; top:12px; border:1px solid var(--border); border-radius:10px; background:#fff; min-width:0; }
.director-panel h2 { margin:0; font-size:15px; font-weight:700; }
.director-list { margin:0; padding:0; list-style:none; display:grid; gap:4px; max-height:60vh; overflow-y:auto; }
.director-item { display:flex; align-items:center; justify-content:space-between; gap:8px; width:100%; padding:10px 12px; min-height:44px; text-align:left; border:1px solid transparent; border-radius:7px; background:#fff; font:inherit; cursor:pointer; }
.director-item > span { min-width:0; overflow-wrap:anywhere; font-weight:600; }
.director-item:hover:not(:disabled) { background:#f5f6f7; }
.director-item.selected { border-color:#d6dce3; background:#f2f4f6; }
.director-item:disabled { cursor:not-allowed; opacity:.6; }
.parallel-settings { display:grid; grid-template-columns:minmax(0,1fr) 250px; gap:28px; align-items:start; min-width:0; padding:22px; border:1px solid var(--border); border-radius:10px; background:#fff; }
.form-column { min-width:0; }
.card-heading { display:flex; align-items:flex-start; justify-content:space-between; gap:12px; padding-bottom:18px; margin-bottom:18px; border-bottom:1px solid var(--border); }
.card-heading h2 { margin:0; font-size:17px; font-weight:700; line-height:1.5; }
.form-subtitle { margin:3px 0 0; font-size:13px; color:var(--muted); }
.status-badge { flex-shrink:0; padding:3px 9px; border-radius:5px; font-size:12px; font-weight:600; }
.is-disabled { color:#626d7b; background:#f0f2f5; }
.is-enabled { color:#286148; background:#edf6f0; }
.is-locked { color:#855713; background:#fff4df; }
.settings-form { display:grid; gap:18px; min-width:0; }
.field-group { display:grid; gap:7px; min-width:0; }
.field-group > label, legend { font-weight:600; font-size:14px; }
.sel, .inp { box-sizing:border-box; width:100%; min-width:0; min-height:40px; border:1px solid #d6dde4; border-radius:7px; background:#fff; padding:8px 11px; font:inherit; font-size:13px; color:#26313d; }
.sel:disabled,.inp:disabled { background:#f5f6f8; color:var(--muted); cursor:not-allowed; }
.sel:focus,.inp:focus { border-color:#959fa9; }
.dean-picker { position:relative; min-width:0; }
.dean-picker-control { position:relative; }
.dean-picker-menu { position:absolute; top:calc(100% + 6px); left:0; right:0; z-index:20; box-sizing:border-box; max-height:var(--dropdown-max-height, 240px); overflow-y:auto; overscroll-behavior:contain; border:1px solid #d6dde4; border-radius:8px; background:#fff; box-shadow:0 8px 24px #17212e16; }
.dean-picker-menu.opens-up { top:auto; bottom:calc(100% + 6px); }
.dean-picker-menu ul { list-style:none; margin:0; padding:4px; }
.dean-picker-menu li { display:flex; align-items:center; justify-content:space-between; gap:12px; padding:9px 11px; min-height:44px; border-radius:5px; cursor:pointer; }
.dean-picker-menu li.active,.dean-picker-menu li:hover { background:#f1f5f3; }
.dean-picker-menu li > span:first-child { display:grid; gap:2px; min-width:0; overflow-wrap:anywhere; }
.dean-picker-menu strong { font-size:13px; font-weight:500; }
.dean-picker-menu small { font-size:12px; color:var(--muted); }
.dean-chosen-mark { color:#35624f; font-size:16px; }
.reviewer-fieldset { min-width:0; margin:0; padding:0; border:0; background:transparent; }
.reviewer-fieldset legend { width:100%; padding:0; display:flex; align-items:center; gap:4px; line-height:1.6; }
.selection-count { margin-left:auto; font-size:12px; font-weight:500; white-space:nowrap; }
.count-complete { color:#286148; }
.count-incomplete { color:#855713; }
.field-help { margin:8px 0 12px; font-size:13px; color:var(--muted); line-height:1.7; }
.selected-chips { display:flex; flex-wrap:wrap; gap:6px; list-style:none; margin:10px 0 0; padding:0; }
.selected-chip { display:flex; align-items:center; flex-wrap:wrap; gap:6px; max-width:100%; padding:3px 5px 3px 10px; border:1px solid #e2e6ea; border-radius:5px; background:#f6f7f8; font-size:12px; line-height:1.6; }
.selected-chip > span:first-child { overflow-wrap:anywhere; min-width:0; }
.remove-reviewer { display:inline-grid; place-items:center; width:28px; height:28px; padding:0; flex-shrink:0; border:0; border-radius:4px; background:transparent; color:var(--muted); font-size:18px; line-height:1; cursor:pointer; }
.remove-reviewer:hover:not(:disabled) { color:#26313d; background:#e5e9ed; }
.remove-reviewer:disabled { opacity:.45; cursor:not-allowed; }
.fc-badge { padding:2px 6px; border-radius:4px; background:#faf0e9; color:#945537; font-size:11px; font-weight:600; white-space:nowrap; }
input[type='checkbox'] { width:17px; height:17px; margin:0; flex-shrink:0; accent-color:#35624f; color:#35624f; border-radius:4px; }
.enable-control { display:flex; align-items:center; justify-content:space-between; gap:16px; padding:14px 0; border-top:1px solid var(--border); border-bottom:1px solid var(--border); cursor:pointer; }
.enable-copy { display:grid; gap:2px; }
.enable-copy strong { font-size:13px; font-weight:600; }
.enable-copy small { color:var(--muted); font-size:12px; font-weight:400; }
.enable-control input[role='switch'] { appearance:none; position:relative; width:38px; height:22px; border:1px solid #bbc2cb; border-radius:999px; background:#c8cdd3; cursor:pointer; transition:background .15s ease; }
.enable-control input[role='switch']::before { content:''; position:absolute; top:2px; left:2px; width:16px; height:16px; border-radius:50%; background:#fff; box-shadow:0 1px 3px #0002; transition:transform .15s ease; }
.enable-control input[role='switch']:checked { background:#35624f; border-color:#35624f; background-image:none; }
.enable-control input[role='switch']:checked::before { transform:translateX(16px); }
.enable-control input:disabled { opacity:.55; cursor:not-allowed; }
.settings-info { min-width:0; padding-left:22px; border-left:1px solid var(--border); position:sticky; top:16px; }
.settings-info h3 { margin:0 0 20px; font-size:14px; font-weight:600; }
.workflow { list-style:none; margin:0; padding:0; }
.workflow li { position:relative; display:flex; align-items:flex-start; gap:12px; min-height:82px; padding:0 0 20px; }
.workflow li:first-child::after { content:''; position:absolute; top:30px; bottom:6px; left:12px; width:1px; background:#d9dfe5; }
.workflow-step { display:inline-grid; place-items:center; flex:0 0 25px; height:25px; border:1px solid #d9dfe5; border-radius:50%; font-size:12px; font-weight:600; color:#526170; background:#f7f8fa; }
.workflow li > div { display:grid; gap:4px; min-width:0; }
.workflow strong { font-size:13px; font-weight:600; }
.workflow li > div > span { color:var(--muted); font-size:13px; overflow-wrap:anywhere; }
.fc-approver-note { display:grid; gap:4px; padding:14px 0; border-top:1px solid var(--border); font-size:13px; }
.fc-approver-note > span { color:var(--muted); font-size:12px; }
.fc-approver-note strong { font-weight:600; overflow-wrap:anywhere; }
.fc-approver-note small { color:var(--muted); font-size:12px; line-height:1.7; }
.lock-notice { margin-top:8px; padding:12px; border:1px solid #e6e9ed; border-radius:7px; background:#f7f8fa; font-size:12px; line-height:1.7; color:var(--muted); }
.lock-notice strong { color:#526170; font-size:12px; font-weight:600; }
.lock-notice p { margin:4px 0 0; }
.lock-notice-strong { border-color:#ead6b5; background:#fffbf3; color:#855713; }
.lock-notice-strong strong { color:#855713; }
.selection-hint,.save-reason,.list-empty { color:var(--muted); font-size:13px; line-height:1.6; }
.selection-hint { padding:16px; text-align:center; margin:0; }
.round-hint { padding:0; text-align:left; }
.feedback { border:1px solid; border-radius:7px; padding:10px 12px; font-size:13px; line-height:1.7; overflow-wrap:anywhere; }
.feedback p { margin:0; }.feedback p + p { margin-top:4px; }
.feedback-error { color:#991b1b; background:#fef2f2; border-color:#fecaca; }
.feedback-success { color:#286148; background:#f0f7f3; border-color:#cee4d8; }
.field-error { margin:0; color:#b91c1c; font-size:13px; }
.save-footer { display:flex; flex-wrap:wrap; justify-content:flex-end; align-items:center; gap:12px; padding-top:2px; }
.save-reason { flex:1; margin:0; font-size:12px; }
.save-footer .btn { min-height:42px; padding:9px 16px; border-radius:7px; font-size:13px; white-space:nowrap; transition:transform .15s ease; }
.save-footer .btn:hover:not(:disabled) { transform:translateY(-1px); }
.save-footer .btn:active:not(:disabled) { transform:translateY(0); }
.director-placeholder { display:grid; gap:6px; place-content:center; min-height:320px; padding:24px; text-align:center; border:1px dashed var(--border); border-radius:10px; color:var(--muted); background:#fafbfc; }
.director-placeholder strong { color:#26313d; font-size:14px; }.director-placeholder span { font-size:13px; }
:is(input,select,button,summary):focus-visible { outline:2px solid #526f61; outline-offset:3px; }
@media(max-width:1200px) { .parallel-layout:not(.embedded) { grid-template-columns:210px minmax(0,1fr); }.parallel-layout:not(.embedded) .parallel-settings { grid-template-columns:minmax(0,1fr); }.parallel-layout:not(.embedded) .settings-info { position:static; padding:18px 0 0; border-left:0; border-top:1px solid var(--border); } }
@media(max-width:900px) { .parallel-layout { grid-template-columns:minmax(0,1fr); gap:14px; }.director-panel { position:static; }.director-list { max-height:200px; }.parallel-settings { grid-template-columns:minmax(0,1fr); padding:18px; gap:22px; }.settings-info { position:static; padding:18px 0 0; border-left:0; border-top:1px solid var(--border); }.settings-info h3 { margin-bottom:16px; }.form-column { max-width:none; } }
@media(max-width:480px) { .parallel-settings { padding:14px; }.card-heading { flex-wrap:wrap; }.reviewer-fieldset legend { flex-wrap:wrap; }.selection-count { margin-left:0; } .save-footer { align-items:stretch; flex-direction:column; } .save-footer .btn { width:100%; min-height:44px; }.remove-reviewer { width:36px; height:36px; } }
@media(prefers-reduced-motion:reduce) { .parallel-layout *, .parallel-layout *::before { transition:none !important; scroll-behavior:auto !important; } }
</style>
