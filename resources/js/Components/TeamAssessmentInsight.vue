<script setup lang="ts">
import { computed } from 'vue';

type Failing = { key: string; title: string; group: string; count: number; percent: number; avgGap: number };

const props = defineProps<{
  total: number;
  passed: number;
  failed: number;
  progress: number;
  notStarted: number;
  pendingReview: number;
  topFailing: Failing[];
  activeKey: string;
}>();
const emit = defineEmits<{ (e: 'select', key: string): void }>();

const RADIUS = 52;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;
const started = computed(() => props.passed + props.failed + props.progress);
const assessed = computed(() => props.passed + props.failed);
const percent = computed(() => (props.total ? Math.round((assessed.value / props.total) * 100) : 0));
const segments = computed(() => {
  let offset = 0;
  return [
    { key: 'passed', label: 'ผ่านทั้งหมด', value: props.passed, color: '#16a34a' },
    { key: 'failed', label: 'มีสมรรถนะที่ตก', value: props.failed, color: '#dc2626' },
    { key: 'progress', label: 'กำลังดำเนินการ', value: props.progress, color: '#3b82f6' },
    { key: 'notstarted', label: 'ยังไม่เริ่ม', value: props.notStarted, color: '#cbd5e1' },
  ].map((segment) => {
    const length = props.total ? (segment.value / props.total) * CIRCUMFERENCE : 0;
    const result = { ...segment, length, offset };
    offset += length;
    return result;
  });
});
const maxCount = computed(() => Math.max(1, ...props.topFailing.map((item) => item.count)));
</script>

<template>
  <section class="tai" aria-label="ภาพรวมการประเมินของทีม">
    <article class="tai-card">
      <header class="tai-head">
        <div>
          <h2>ความคืบหน้าการประเมิน</h2>
        </div>
        <button
          v-if="pendingReview > 0"
          type="button"
          class="tai-pending"
          :class="{ active: activeKey === 'pending' }"
          @click="emit('select', activeKey === 'pending' ? 'all' : 'pending')"
        >
          รอคุณตรวจ <b>{{ pendingReview }}</b>
        </button>
      </header>

      <div class="tai-progress">
        <div class="tai-donut" role="img" :aria-label="`เริ่มประเมินแล้ว ${started} จาก ${total} คน ผ่าน ${passed} มีสมรรถนะที่ตก ${failed} กำลังดำเนินการ ${progress} ยังไม่เริ่ม ${notStarted}`">
          <svg viewBox="0 0 140 140" aria-hidden="true">
            <circle class="tai-track" cx="70" cy="70" :r="RADIUS" fill="none" stroke-width="18" />
            <template v-for="segment in segments" :key="segment.key">
              <circle
                v-if="segment.length > 0"
                cx="70"
                cy="70"
                :r="RADIUS"
                fill="none"
                stroke-width="18"
                :stroke="segment.color"
                :stroke-dasharray="`${segment.length} ${CIRCUMFERENCE - segment.length}`"
                :stroke-dashoffset="-segment.offset"
                transform="rotate(-90 70 70)"
              />
            </template>
          </svg>
          <div class="tai-donut-label">
            <strong>{{ started }}<small>/{{ total }} คน</small></strong>
            <span>เริ่มประเมินแล้ว</span>
          </div>
        </div>

        <ul class="tai-legend">
          <li v-for="segment in segments" :key="segment.key">
            <button
              type="button"
              :class="{ active: activeKey === segment.key }"
              :aria-pressed="activeKey === segment.key"
              @click="emit('select', activeKey === segment.key ? 'all' : segment.key)"
            >
              <i :style="{ background: segment.color }" aria-hidden="true"></i>
              <span>{{ segment.label }}</span>
              <b>{{ segment.value }} <small>คน</small></b>
            </button>
          </li>
        </ul>
      </div>

    </article>

    <article class="tai-card">
      <header class="tai-head">
        <div>
          <h2>สมรรถนะที่ตกมากที่สุด 3 อันดับ</h2>
        </div>
      </header>

      <ol v-if="topFailing.length" class="tai-top">
        <li v-for="(item, index) in topFailing" :key="item.key">
          <span class="tai-rank" :class="`rank-${index + 1}`">{{ index + 1 }}</span>
          <div class="tai-top-body">
            <div class="tai-top-title">
              <span class="tai-tag" :class="{ fc: item.group === 'FC' }">{{ item.group }}</span>
              <strong>{{ item.title }}</strong>
            </div>
            <div class="tai-top-track" role="img" :aria-label="`ตก ${item.count} คน`">
              <span :style="{ width: `${(item.count / maxCount) * 100}%` }"></span>
            </div>
          </div>
          <div class="tai-top-value">
            <strong>{{ item.count }} <small>คน</small></strong>
          </div>
        </li>
      </ol>
      <div v-else class="tai-empty">
        <span aria-hidden="true">{{ assessed ? '✓' : '–' }}</span>
        <strong>{{ assessed ? 'ยังไม่มีสมรรถนะที่ตก' : 'ยังไม่มีผลประเมินที่เสร็จสมบูรณ์' }}</strong>
        <p>{{ assessed ? 'บุคลากรที่ประเมินเสร็จแล้วผ่านทุกสมรรถนะ' : 'เมื่อมีผลที่อนุมัติครบ ระบบจะสรุปสมรรถนะที่ตกมากที่สุดที่นี่' }}</p>
      </div>
    </article>
  </section>
</template>

<style scoped>
.tai { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px; margin: 0 0 16px; }
.tai-card { display: grid; gap: 14px; align-content: start; padding: 16px 18px; border: 1px solid #dbe3ec; border-radius: 12px; background: #fff; }
.tai-head { display: flex; align-items: flex-start; justify-content: space-between; gap: 12px; }
.tai-head h2 { margin: 0; color: #1f2937; font-size: 16px; }
.tai-pending { flex: none; display: inline-flex; align-items: center; gap: 8px; padding: 6px 12px; border: 1px solid #fcd34d; border-radius: 999px; background: #fffbeb; color: #92400e; font: inherit; font-size: 13px; font-weight: 800; cursor: pointer; }
.tai-pending b { min-width: 22px; padding: 0 6px; border-radius: 999px; background: #f59e0b; color: #fff; font-size: 12px; text-align: center; }
.tai-pending.active { border-color: #f59e0b; box-shadow: 0 0 0 2px #fde68a; }
.tai-progress { display: flex; align-items: center; gap: 22px; }
.tai-donut { position: relative; flex: none; width: 150px; height: 150px; }
.tai-donut svg { width: 100%; height: 100%; }
.tai-track { stroke: #f1f5f9; }
.tai-donut-label { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; }
.tai-donut-label strong { color: #0f172a; font-size: 26px; line-height: 1.1; }
.tai-donut-label strong small { color: #94a3b8; font-size: 14px; font-weight: 700; }
.tai-donut-label span { color: #64748b; font-size: 11px; }
.tai-legend { flex: 1; min-width: 0; margin: 0; padding: 0; list-style: none; display: grid; gap: 4px; }
.tai-legend button { display: grid; grid-template-columns: 12px minmax(0, 1fr) auto; align-items: center; gap: 10px; width: 100%; padding: 7px 10px; border: 1px solid transparent; border-radius: 8px; background: transparent; font: inherit; text-align: left; cursor: pointer; }
.tai-legend button:hover { background: #f8fafc; }
.tai-legend button.active { border-color: #93c5fd; background: #eff6ff; }
.tai-legend i { width: 12px; height: 12px; border-radius: 4px; }
.tai-legend span { color: #334155; font-size: 14px; }
.tai-legend b { color: #0f172a; font-size: 15px; }
.tai-legend b small { color: #94a3b8; font-size: 11px; font-weight: 600; }
.tai-top { margin: 0; padding: 0; list-style: none; display: grid; gap: 14px; }
.tai-top li { display: grid; grid-template-columns: 30px minmax(0, 1fr) auto; align-items: center; gap: 12px; }
.tai-rank { display: grid; place-items: center; width: 30px; height: 30px; border-radius: 999px; background: #f1f5f9; color: #475569; font-weight: 900; }
.tai-rank.rank-1 { background: #fee2e2; color: #b91c1c; }
.tai-rank.rank-2 { background: #ffedd5; color: #c2410c; }
.tai-rank.rank-3 { background: #fef3c7; color: #a16207; }
.tai-top-body { display: grid; gap: 6px; min-width: 0; }
.tai-top-title { display: flex; align-items: center; gap: 8px; min-width: 0; }
.tai-top-title strong { overflow: hidden; color: #1f2937; font-size: 14px; text-overflow: ellipsis; white-space: nowrap; }
.tai-tag { flex: none; padding: 1px 7px; border-radius: 6px; background: #dbeafe; color: #1d4ed8; font-size: 11px; font-weight: 900; }
.tai-tag.fc { background: #ede9fe; color: #6d28d9; }
.tai-top-track { height: 10px; overflow: hidden; border-radius: 999px; background: #f1f5f9; }
.tai-top-track span { display: block; height: 100%; border-radius: 999px; background: linear-gradient(90deg, #f87171, #dc2626); }
.tai-top-value { display: grid; justify-items: end; gap: 1px; white-space: nowrap; }
.tai-top-value strong { color: #b91c1c; font-size: 18px; }
.tai-top-value strong small { color: #94a3b8; font-size: 12px; font-weight: 700; }
.tai-empty { display: grid; justify-items: center; gap: 4px; padding: 26px 12px; text-align: center; color: #94a3b8; }
.tai-empty span { display: grid; place-items: center; width: 40px; height: 40px; border-radius: 999px; background: #f1f5f9; color: #64748b; font-weight: 900; }
.tai-empty strong { color: #475569; font-size: 14px; }
.tai-empty p { margin: 0; font-size: 12px; }
@media (max-width: 1100px) { .tai { grid-template-columns: 1fr; } }
@media (max-width: 520px) {
  .tai-progress { flex-direction: column; align-items: stretch; }
  .tai-donut { align-self: center; }
  .tai-top li { grid-template-columns: 30px minmax(0, 1fr); }
  .tai-top-value { grid-column: 2; justify-items: start; }
}
</style>
