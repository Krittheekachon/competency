<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(defineProps<{
  total?: number;
  assessed?: number;
  passed?: number;
  withGap?: number;
}>(), {
  total: 0,
  assessed: 0,
  passed: 0,
  withGap: 0,
});

const RADIUS = 54;
const CIRCUMFERENCE = 2 * Math.PI * RADIUS;
const pending = computed(() => Math.max(Number(props.total) - Number(props.assessed), 0));
const segments = computed(() => {
  let offset = 0;
  return [
    { key: 'passed', label: 'ผ่านเกณฑ์', value: Number(props.passed), color: 'var(--color-success)' },
    { key: 'gap', label: 'มีช่องว่างสมรรถนะ', value: Number(props.withGap), color: 'var(--color-error)' },
    { key: 'pending', label: 'ยังประเมินไม่ครบ', value: pending.value, color: '#cbd5e1' },
  ].map((segment) => {
    const length = Number(props.total) ? (segment.value / Number(props.total)) * CIRCUMFERENCE : 0;
    const result = { ...segment, length, offset };
    offset += length;
    return result;
  });
});
const formatNumber = (value: number) => Number(value || 0).toLocaleString('th-TH');
</script>

<template>
  <section class="assessment-visual" aria-label="ภาพรวมผลการประเมิน">
    <div class="summary-donut" role="img" :aria-label="`ประเมินเสร็จแล้ว ${formatNumber(props.assessed)} จาก ${formatNumber(props.total)} คน`">
      <svg viewBox="0 0 140 140" aria-hidden="true">
        <circle cx="70" cy="70" :r="RADIUS" fill="none" stroke-width="16" class="summary-donut-track" />
        <template v-for="segment in segments" :key="segment.key">
          <circle
            v-if="segment.length > 0"
            cx="70"
            cy="70"
            :r="RADIUS"
            fill="none"
            stroke-width="16"
            :stroke="segment.color"
            :stroke-dasharray="`${segment.length} ${CIRCUMFERENCE - segment.length}`"
            :stroke-dashoffset="-segment.offset"
            transform="rotate(-90 70 70)"
          />
        </template>
      </svg>
      <div class="summary-donut-label">
        <strong>{{ formatNumber(props.assessed) }}<small>/{{ formatNumber(props.total) }}</small></strong>
        <span>คนประเมินเสร็จ</span>
      </div>
    </div>

    <div class="summary-board">
      <header>
        <h2>ผลการประเมิน</h2>
        <small>บุคลากรที่ต้องประเมิน {{ formatNumber(props.total) }} คน</small>
      </header>
      <ul>
        <li v-for="segment in segments" :key="segment.key" :class="{ empty: !segment.value }">
          <i :style="{ background: segment.color }" aria-hidden="true"></i>
          <span>{{ segment.label }}</span>
          <b>{{ formatNumber(segment.value) }}</b>
        </li>
      </ul>
    </div>
  </section>
</template>

<style scoped>
.assessment-visual { display: grid; grid-template-columns: auto minmax(0, 1fr); align-items: center; gap: 32px; border: 1px solid var(--color-border); border-radius: 12px; background: var(--color-surface); padding: 20px 24px; color: var(--color-text); }
.summary-donut { position: relative; width: 168px; height: 168px; }
.summary-donut svg { width: 100%; height: 100%; }
.summary-donut-track { stroke: oklch(94% 0 0); }
.summary-donut-label { position: absolute; inset: 0; display: grid; place-content: center; text-align: center; }
.summary-donut-label strong { font-size: 32px; font-weight: 800; line-height: 1.1; }
.summary-donut-label strong small { color: var(--color-text-muted); font-size: 16px; font-weight: 700; }
.summary-donut-label span { color: var(--color-text-secondary); font-size: 12px; }
.summary-board { display: grid; gap: 12px; min-width: 0; }
.summary-board header { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 4px 12px; }
.summary-board h2 { margin: 0; font-size: 16px; font-weight: 800; }
.summary-board header small { color: var(--color-text-secondary); font-size: 12px; }
.summary-board ul { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 8px; margin: 0; padding: 0; list-style: none; }
.summary-board li { display: grid; grid-template-columns: 10px minmax(0, 1fr); align-items: center; align-content: space-between; gap: 4px 8px; min-height: 78px; border: 1px solid var(--color-border); border-radius: 10px; padding: 12px 14px; }
.summary-board li i { width: 10px; height: 10px; border-radius: 3px; }
.summary-board li span { color: var(--color-text-secondary); font-size: 12px; font-weight: 700; line-height: 1.35; }
.summary-board li b { grid-column: 1 / -1; font-size: 26px; font-weight: 800; line-height: 1; }
.summary-board li.empty b { color: var(--color-text-muted); }
@media (max-width: 760px) {
  .assessment-visual { grid-template-columns: 1fr; justify-items: center; gap: 18px; padding: 18px; }
  .summary-board { width: 100%; }
}
@media (max-width: 480px) {
  .summary-board ul { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
