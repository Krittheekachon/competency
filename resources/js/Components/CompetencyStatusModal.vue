<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

const props = defineProps({
    competency: { type: Object, required: true },
    action: { type: String, required: true },
    settings: { type: Object, required: true },
});
const emit = defineEmits(['close', 'changed']);
const dialog = ref(null);
const reasonField = ref(null);
const reason = ref('');
const acknowledgement = ref(false);
const preview = ref(null);
const errors = ref({});
const loading = ref(false);
const submitting = ref(false);
const requestVersion = ref(0);
const previousFocus = typeof document !== 'undefined' ? document.activeElement : null;
const isRetirement = computed(() => props.action === 'retire');
const rounds = computed(() => isRetirement.value && props.settings.openedRoundId
    ? props.settings.rounds.filter((round) => round.id === props.settings.openedRoundId)
    : props.settings.rounds);
const roundId = ref(rounds.value[0]?.id || '');
const canConfirm = computed(() => preview.value && reason.value.trim() && !loading.value && !submitting.value
    && (!preview.value.requiresAcknowledgement || acknowledgement.value)
    && preview.value.status === (isRetirement.value ? 'active' : 'retired'));

async function loadPreview() {
    const version = ++requestVersion.value;
    acknowledgement.value = false;
    preview.value = null;
    errors.value = {};
    if (!roundId.value) return;
    loading.value = true;
    try {
        const params = new URLSearchParams({ action: props.action, effective_round_id: roundId.value });
        const response = await fetch(`${route('competency-lifecycle.preview', props.competency.id)}?${params}`, {
            headers: { Accept: 'application/json' },
        });
        const data = await response.json();
        if (version !== requestVersion.value) return;
        if (!response.ok) {
            errors.value = data.errors || { request: [data.message || 'โหลดข้อมูลผลกระทบไม่สำเร็จ'] };
            return;
        }
        preview.value = data;
    } catch {
        if (version === requestVersion.value) errors.value = { request: ['ไม่สามารถเชื่อมต่อระบบได้ กรุณาลองใหม่'] };
    } finally {
        if (version === requestVersion.value) loading.value = false;
    }
}

async function confirm() {
    if (!canConfirm.value) return;
    submitting.value = true;
    try {
        const response = await fetch(route(`competency-lifecycle.${props.action}`, props.competency.id), {
            method: 'POST',
            headers: {
                Accept: 'application/json', 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify({
                effective_round_id: Number(roundId.value), reason: reason.value,
                impact_token: preview.value.impactToken, acknowledge_in_progress: acknowledgement.value,
            }),
        });
        const data = await response.json();
        if (!response.ok) {
            if (data.errors?.impact_token) {
                await loadPreview();
                errors.value = { ...errors.value, impact_token: data.errors.impact_token };
            } else {
                errors.value = data.errors || { request: [data.message || 'บันทึกสถานะไม่สำเร็จ'] };
            }
            return;
        }
        emit('changed');
        emit('close');
    } catch {
        await loadPreview();
        errors.value = { ...errors.value, request: ['ไม่สามารถบันทึกสถานะได้ กรุณาตรวจข้อมูลล่าสุดก่อนลองใหม่'] };
    } finally {
        submitting.value = false;
    }
}

function keyboard(event) {
    if (event.key === 'Escape' && !submitting.value) emit('close');
    if (event.key !== 'Tab') return;
    const controls = [...dialog.value.querySelectorAll('button:not(:disabled), select:not(:disabled), textarea, input:not(:disabled)')];
    const first = controls[0];
    const last = controls[controls.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
    if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
}

watch(roundId, loadPreview, { immediate: true });
onMounted(async () => { await nextTick(); reasonField.value?.focus(); });
onBeforeUnmount(() => { requestVersion.value++; previousFocus?.focus?.(); });
</script>

<template>
    <Teleport to="body">
        <div class="lifecycle-overlay" @keydown="keyboard">
            <section ref="dialog" class="card lifecycle-dialog" role="dialog" aria-modal="true" aria-labelledby="lifecycle-heading">
                <h2 id="lifecycle-heading">{{ isRetirement ? 'เลิกใช้สมรรถนะ' : 'เปิดใช้สมรรถนะอีกครั้ง' }}</h2>
                <p>{{ competency.n || competency.name }}</p>
                <p v-if="!rounds.length" role="status">ยังไม่มีรอบที่เริ่มมีผลให้เลือก กรุณาให้ HR สร้างรอบอนาคตก่อน</p>
                <label>
                    รอบที่เริ่มมีผล
                    <select v-model="roundId" class="sel" :disabled="submitting || !rounds.length">
                        <option v-for="round in rounds" :key="round.id" :value="round.id">{{ round.name }}</option>
                    </select>
                </label>
                <p v-if="loading" role="status">กำลังตรวจข้อมูลผลกระทบ…</p>
                <template v-if="preview">
                    <p v-if="isRetirement">การเลิกใช้มีผลตั้งแต่รอบการประเมิน {{ preview.round.name }} เป็นต้นไป หัวข้อนี้จะไม่ปรากฏในแบบประเมินและไม่สามารถประเมินได้ จนกว่า HR จะเปิดใช้อีกครั้ง</p>
                    <p v-else>การเปิดใช้อีกครั้งมีผลตั้งแต่รอบการประเมิน {{ preview.round.name }} เป็นต้นไป</p>
                    <dl>
                        <div><dt>ตำแหน่งที่มอบหมาย</dt><dd>{{ preview.impact.assignedPositions }}</dd></div>
                        <div><dt>หน่วยที่มีบุคลากรได้รับมอบหมาย</dt><dd>{{ preview.impact.assignedUnits }}</dd></div>
                        <div><dt>ผู้เริ่มประเมิน</dt><dd>{{ preview.impact.startedPeople }} คน</dd></div>
                        <div><dt>ผู้ส่งประเมิน</dt><dd>{{ preview.impact.submittedPeople }} คน</dd></div>
                        <div><dt>ผลย้อนหลัง</dt><dd>{{ preview.impact.historicalResults }} รายการ</dd></div>
                    </dl>
                    <p>ผลย้อนหลังยังเก็บไว้ครบ</p>
                    <p v-if="preview.status !== (isRetirement ? 'active' : 'retired')" role="status">หัวข้อนี้มีสถานะ {{ preview.status === 'retired' ? 'เลิกใช้' : 'เปิดใช้งาน' }} ในรอบที่เลือกแล้ว</p>
                    <label v-if="preview.requiresAcknowledgement" class="acknowledgement">
                        <input v-model="acknowledgement" type="checkbox" :disabled="submitting" />
                        เข้าใจว่าการเปลี่ยนสถานะมีผลกับรอบที่กำลังดำเนินการและมีผู้เริ่มหรือส่งประเมินแล้ว
                    </label>
                </template>
                <label>เหตุผล <textarea ref="reasonField" v-model="reason" class="inp" required maxlength="5000" :disabled="submitting" /></label>
                <div v-if="Object.keys(errors).length" role="alert" class="errors">
                    <p v-for="(messages, key) in errors" :key="key">{{ Array.isArray(messages) ? messages.join(' ') : messages }}</p>
                </div>
                <footer>
                    <button type="button" class="btn btn-s" :disabled="submitting" @click="emit('close')">ยกเลิก</button>
                    <button type="button" class="btn btn-p" :disabled="!canConfirm" @click="confirm">{{ submitting ? 'กำลังบันทึก…' : 'ยืนยัน' }}</button>
                </footer>
            </section>
        </div>
    </Teleport>
</template>

<style scoped>
.lifecycle-overlay { position: fixed; inset: 0; z-index: 2000; display: grid; place-items: center; padding: 20px; background: #0007; }
.lifecycle-dialog { width: min(640px, 100%); max-height: 90vh; overflow-y: auto; padding: 24px; }
h2 { margin-top: 0; font-size: 21px; }
label { display: block; margin: 14px 0; }
select, textarea { display: block; width: 100%; margin-top: 6px; }
textarea { min-height: 90px; }
dl div, footer { display: flex; justify-content: space-between; gap: 14px; margin: 8px 0; }
dd { margin: 0; font-weight: 600; }
.acknowledgement { display: flex; gap: 10px; align-items: flex-start; }
.errors { color: #991b1b; }
footer { justify-content: flex-end; margin-top: 20px; }
@media (max-width: 900px) { .lifecycle-overlay { padding: 12px; } .lifecycle-dialog { padding: 16px; } }
</style>
