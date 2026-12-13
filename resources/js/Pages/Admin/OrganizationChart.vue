<script setup lang="ts">
import { computed, nextTick, onMounted, onBeforeUnmount, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import OrganizationChartBranch from './OrganizationChartBranch.vue';

const props = defineProps<{data: {nodes: any[]; people: any[]}}>();
const nodes = computed(() => props.data?.nodes || []);
const roots = computed(() => nodes.value.filter(n => !n.parentKey || !nodes.value.some(p => p.key === n.parentKey)));
const collapsed = ref(new Set<string>());
const zoom = ref(1);
const viewport = ref<HTMLElement>();
const tree = ref<HTMLElement>();
const dimensions = ref({width: 0, height: 0});
const selectedKey = ref('');
const activeKey = ref('');
const panel = ref<HTMLElement>();
let returnFocus: HTMLElement | null = null;
const treeWidth = ref(1000);
let resizeObserver: ResizeObserver | undefined;
const selected = computed(() => nodes.value.find(n => n.key === selectedKey.value));
const search = ref('');
const people = computed(() => (props.data?.people || []).filter(p => `${p.name} ${p.position || ''}`.toLowerCase().includes(search.value.toLowerCase())));
const form = useForm({node_key: '', head_user_id: '' as string | number, use_profile_members: true, member_ids: [] as number[]});
const headQuery = ref('');
const headOpen = ref(false);
const headActive = ref(-1);
const personLabel = (person: any) => `${person.name}${person.position ? ` · ${person.position}` : ''}${person.active ? '' : ' (ระงับใช้งาน)'}`;
const selectedHead = computed(() => (props.data?.people || []).find(person => String(person.id) === String(form.head_user_id)));
const headInput = computed(() => headOpen.value ? headQuery.value : (selectedHead.value ? personLabel(selectedHead.value) : ''));
const headResults = computed(() => {
  const query = headQuery.value.trim().toLocaleLowerCase();
  const list = [...(props.data?.people || [])].sort((x, y) => String(x.name).localeCompare(String(y.name), 'th'));
  return query ? list.filter(person => `${person.name} ${person.position || ''}`.toLocaleLowerCase().includes(query)) : list;
});
function openHead() { headQuery.value = ''; headActive.value = -1; headOpen.value = true; }
function typeHead(event: Event) { headQuery.value = (event.target as HTMLInputElement).value; headOpen.value = true; headActive.value = headResults.value.length ? 1 : -1; }
function chooseHead(id: number | '') {
  form.head_user_id = id;
  headOpen.value = false;
  form.clearErrors('head_user_id');
}
function headKeys(event: KeyboardEvent) {
  if (event.key === 'Enter') { event.preventDefault(); if (headOpen.value) { const person = headResults.value[headActive.value - 1]; if (headActive.value === 0) chooseHead(''); else if (person) chooseHead(person.id); } return; }
  if (event.key === 'Escape' && headOpen.value) { event.preventDefault(); event.stopPropagation(); headOpen.value = false; return; }
  if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
    event.preventDefault();
    if (!headOpen.value) { openHead(); return; }
    const max = headResults.value.length;
    headActive.value = event.key === 'ArrowDown' ? Math.min(headActive.value + 1, max) : Math.max(headActive.value - 1, 0);
    nextTick(() => panel.value?.querySelector('.org-combo-opt.active')?.scrollIntoView({ block: 'nearest' }));
  }
}
const edit = useForm({name: ''});
const add = useForm({name: ''});
const showAdd = ref(false);
const deleteConfirm = ref(false);
const labels: Record<string, string> = {workline: 'สายงาน', family: 'ภาควิชา/หน่วยงาน', department: 'ฝ่าย', work: 'งาน', unit: 'หน่วย'};
const resources: Record<string, string> = {workline: 'worklines', family: 'job-families', department: 'support-departments', work: 'support-works', unit: 'support-units'};
const childType = computed(() => !selected.value ? 'workline' : selected.value.type === 'workline' ? (['สายสนับสนุน', 'สายงานสนับสนุน'].includes(selected.value.name) ? 'department' : 'family') : ({department: 'work', work: 'unit'}[selected.value.type] || ''));

async function measure() {
  await nextTick();
  dimensions.value = {width: tree.value?.scrollWidth || 0, height: tree.value?.scrollHeight || 0};
}
async function fit() {
  await measure();
  zoom.value = Math.max(.01, Math.min(1,
    ((viewport.value?.clientWidth || 900) - 32) / Math.max(1, dimensions.value.width),
    ((viewport.value?.clientHeight || 600) - 32) / Math.max(1, dimensions.value.height),
  ));
  if (viewport.value) { viewport.value.scrollLeft = 0; viewport.value.scrollTop = 0; }
}
async function reveal(key: string) {
  await measure();
  const target = Array.from(tree.value?.querySelectorAll<HTMLElement>('[data-node-key]') || []).find(el => el.dataset.nodeKey === key);
  if (!target || !viewport.value) return;
  const bounds = target.getBoundingClientRect();
  const view = viewport.value.getBoundingClientRect();
  if (bounds.left < view.left || bounds.right > view.right) viewport.value.scrollLeft += bounds.left - view.left - 20;
  if (bounds.top < view.top || bounds.bottom > view.bottom) viewport.value.scrollTop += bounds.top - view.top - 20;
}
async function toggle(key: string) {
  const next = new Set(collapsed.value); next.has(key) ? next.delete(key) : next.add(key); collapsed.value = next;
  activeKey.value = key;
  await reveal(key);
}
function open(key: string) {
  returnFocus = document.activeElement as HTMLElement;
  activeKey.value = key;
  selectedKey.value = key; search.value = ''; showAdd.value = false; deleteConfirm.value = false;
  const node = selected.value;
  form.reset(); form.clearErrors(); edit.clearErrors(); add.clearErrors();
  form.node_key = key; form.head_user_id = node.head?.id || ''; form.use_profile_members = node.membershipSource === 'profile'; form.member_ids = node.members.map(p => p.id);
  edit.name = node.name; add.name = '';
}
function close() {
  selectedKey.value = ''; showAdd.value = false;
  nextTick(() => returnFocus?.isConnected && returnFocus.focus({preventScroll: true}));
}
function addRoot() {
  returnFocus = document.activeElement as HTMLElement;
  selectedKey.value = ''; showAdd.value = true; add.reset(); add.clearErrors();
}
function panelKeys(event: KeyboardEvent) {
  if (event.key === 'Escape') { event.preventDefault(); close(); }
  if (event.key !== 'Tab') return;
  const controls = Array.from(panel.value?.querySelectorAll<HTMLElement>('button:not(:disabled), input:not(:disabled), select:not(:disabled), summary, [tabindex="0"]') || []).filter(el => el.getClientRects().length);
  const first = controls[0], last = controls[controls.length - 1];
  if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last?.focus(); }
  else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first?.focus(); }
}
async function resetView() {
  const rootKeys = new Set(roots.value.map(node => node.key));
  collapsed.value = new Set(nodes.value.filter(node => !rootKeys.has(node.key)).map(node => node.key));
  zoom.value = 1; activeKey.value = '';
  await measure();
  if (viewport.value) { viewport.value.scrollLeft = 0; viewport.value.scrollTop = 0; }
}
async function expandAll() { collapsed.value = new Set(); await reveal(activeKey.value || roots.value[0]?.key); }
async function foldAll() { collapsed.value = new Set(nodes.value.map(node => node.key)); await reveal(roots.value[0]?.key); }
function context(node: any) {
  const path: Record<string, string> = {};
  while (node) { path[node.type] = node.name; node = nodes.value.find(p => p.key === node.parentKey); }
  return {workline_name: path.workline, division_name: path.department, work_name: path.work};
}
function savePeople() {
  form.transform(data => ({...data, head_user_id: data.head_user_id || null})).put(route('admin.organization-chart.people.update'), {preserveScroll: true});
}
function rename() {
  edit.transform(data => ({...context(selected.value), old_name: selected.value.name, name: data.name})).put(route(`admin.structure.${resources[selected.value.type]}.update`), {preserveScroll: true});
}
function create() {
  add.transform(data => ({...context(selected.value), name: data.name})).post(route(`admin.structure.${resources[childType.value]}.store`), {preserveScroll: true, onSuccess: () => {showAdd.value = false; add.reset();}});
}
function remove() {
  edit.transform(() => ({...context(selected.value), name: selected.value.name})).delete(route(`admin.structure.${resources[selected.value.type]}.destroy`), {preserveScroll: true, onSuccess: () => {selectedKey.value = '';}});
}
onMounted(async () => {
  resizeObserver = new ResizeObserver(() => { treeWidth.value = Math.max(260, (viewport.value?.clientWidth || 1000) - 32); measure(); });
  if (viewport.value) resizeObserver.observe(viewport.value);
  treeWidth.value = Math.max(260, (viewport.value?.clientWidth || 1000) - 32);
  await resetView();
});
onBeforeUnmount(() => resizeObserver?.disconnect());
watch([nodes, collapsed], measure);
watch(viewport, (current, previous) => {
  if (previous) resizeObserver?.unobserve(previous);
  if (current) resizeObserver?.observe(current);
});
watch(() => Boolean(selected.value || showAdd.value), async visible => {
  if (visible) { await nextTick(); panel.value?.querySelector<HTMLElement>('button')?.focus(); }
});
</script>

<template>
  <section class="org-chart">
    <div class="org-toolbar">
      <div><h3>แผนผังโครงสร้างองค์กร</h3></div>
      <div class="org-tools">
        <button class="btn btn-s" aria-label="ย่อแผนผัง" @click="zoom = Math.max(.01, zoom - .1)">−</button>
        <span>{{ Math.round(zoom * 100) }}%</span>
        <button class="btn btn-s" aria-label="ขยายแผนผัง" @click="zoom = Math.min(2, zoom + .1)">+</button>
        <button class="btn btn-s" @click="fit" title="ย่อหรือขยายเพื่อดูภาพรวมของกิ่งที่เปิดอยู่">พอดีหน้าจอ</button>
        <button class="btn btn-s" @click="resetView" title="ขนาดอ่านจริง 100% เปิดเฉพาะระดับบน">มุมมองเริ่มต้น</button>
        <button class="btn btn-s" @click="expandAll">ขยายทุกกิ่ง</button>
        <button class="btn btn-s" @click="foldAll">พับทุกกิ่ง</button>
        <button class="btn btn-p" @click="addRoot">+ เพิ่มสายงาน</button>
      </div>
    </div>
    <div v-if="!nodes.length" class="org-empty">ยังไม่มีข้อมูลโครงสร้างองค์กร เริ่มด้วยการเพิ่มสายงาน</div>
    <div v-else ref="viewport" class="org-viewport" tabindex="0" aria-label="แผนผังองค์กร เลื่อนแนวนอนและแนวตั้งเพื่อดูหน่วยงาน">
      <div :style="{width: `${dimensions.width * zoom + 32}px`, height: `${dimensions.height * zoom + 32}px`, minWidth: '100%'}">
        <div ref="tree" class="org-tree" :style="{transform: `scale(${zoom})`, width: `${treeWidth}px`}">
          <div class="org-root">โครงสร้างองค์กร</div>
          <ul class="org-children org-roots"><OrganizationChartBranch v-for="node in roots" :key="node.key" :node="node" :nodes="nodes" :collapsed="collapsed" :selected-key="activeKey" @select="open" @toggle="toggle" /></ul>
        </div>
      </div>
    </div>

    <div v-if="selected || showAdd" class="org-backdrop" @click.self="close">
      <section ref="panel" class="org-dialog" role="dialog" aria-modal="true" aria-labelledby="org-dialog-title" @keydown="panelKeys">
        <div class="org-dialog-head">
          <div><span class="org-panel-caption">{{ selected ? 'รายละเอียดและการจัดการ' : 'สร้างใหม่' }}</span><h3 id="org-dialog-title">{{ selected?.name || 'เพิ่มสายงาน' }}</h3></div>
          <button class="btn btn-s" aria-label="ปิดรายละเอียด" @click="close">ปิด ×</button>
        </div>
        <div class="org-dialog-body" :class="{ 'org-single': !selected }">
          <template v-if="selected">
            <div class="org-pane">
              <h4 class="org-section-title">รายชื่อบุคลากร ({{ selected.members.length }} คน)</h4>
              <p v-if="!selected.members.length" class="muted">ยังไม่มีบุคลากรในหน่วยงานนี้</p>
              <ul v-else class="org-people"><li v-for="person in selected.members" :key="person.id"><strong>{{ person.name }}</strong><span>{{ person.position || 'ยังไม่ระบุตำแหน่ง' }}{{ person.active ? '' : ' · ระงับใช้งาน' }}</span></li></ul>
            </div>
            <div class="org-pane">
              <form id="org-people-form" class="org-editor" @submit.prevent="savePeople">
                <h4 class="org-section-title"><label for="organization-head">หัวหน้าและสมาชิก</label></h4>
                <div class="org-combo">
                  <input id="organization-head" type="text" class="inp" role="combobox" aria-autocomplete="list" aria-controls="organization-head-list" :aria-expanded="headOpen" autocomplete="off" placeholder="ค้นหาหรือเลือกหัวหน้า" :value="headInput" :disabled="form.processing" @focus="openHead" @click="!headOpen && openHead()" @input="typeHead" @keydown="headKeys" @blur="headOpen = false">
                  <ul v-if="headOpen" id="organization-head-list" class="org-combo-list" role="listbox">
                    <li class="org-combo-opt" :class="{ active: headActive === 0 }" role="option" :aria-selected="!form.head_user_id" @mousedown.prevent="chooseHead('')">ยังไม่กำหนดหัวหน้า</li>
                    <li v-for="(person, i) in headResults" :key="person.id" class="org-combo-opt" :class="{ active: headActive === i + 1, chosen: String(form.head_user_id) === String(person.id) }" role="option" :aria-selected="String(form.head_user_id) === String(person.id)" @mousedown.prevent="chooseHead(person.id)">
                      <strong>{{ person.name }}</strong><span>{{ person.position || 'ยังไม่ระบุตำแหน่ง' }}{{ person.active ? '' : ' · ระงับใช้งาน' }}</span>
                    </li>
                    <li v-if="!headResults.length" class="org-combo-empty" role="status">ไม่พบบุคลากรที่ตรงกับคำค้น</li>
                  </ul>
                </div>
                <p v-if="form.errors.head_user_id" class="org-error">{{ form.errors.head_user_id }}</p>
                <label class="org-check"><input v-model="form.use_profile_members" type="checkbox"> ใช้สมาชิกตามข้อมูลสังกัดเดิม</label>
                <template v-if="!form.use_profile_members">
                  <p class="muted">กำหนดเฉพาะแผนผังนี้ ไม่ย้ายสังกัดในโปรไฟล์และไม่เปลี่ยนสายประเมิน</p>
                  <input v-model="search" class="inp" placeholder="ค้นหาชื่อ / ตำแหน่ง" aria-label="ค้นหาบุคลากร">
                  <div class="org-member-picker"><label v-for="person in people" :key="person.id"><input v-model="form.member_ids" :value="person.id" type="checkbox"> {{ person.name }}</label></div>
                  <span class="muted">เลือก {{ form.member_ids.length }} คน</span>
                </template>
                <p v-for="(error, field) in form.errors" :key="field" class="org-error">{{ error }}</p>
              </form>
              <form class="org-editor" @submit.prevent="rename">
                <h4 class="org-section-title">ชื่อหน่วยงาน</h4>
                <div class="org-inline"><input v-model="edit.name" class="inp" required maxlength="255" aria-label="ชื่อหน่วยงาน"><button class="btn btn-s" :disabled="edit.processing">บันทึกชื่อ</button></div>
                <p v-for="(error, field) in edit.errors" :key="field" class="org-error">{{ error }}</p>
              </form>
              <form v-if="showAdd" class="org-editor" @submit.prevent="create">
                <h4 class="org-section-title">เพิ่ม{{ labels[childType] }}</h4>
                <div class="org-inline"><input v-model="add.name" class="inp" required maxlength="255" :aria-label="`ชื่อ${labels[childType]}`" :placeholder="`ชื่อ${labels[childType]}`"><button class="btn btn-p" :disabled="add.processing">เพิ่ม</button></div>
                <p v-for="(error, field) in add.errors" :key="field" class="org-error">{{ error }}</p>
              </form>
              <div v-if="deleteConfirm" class="org-editor"><p>ยืนยันลบ “{{ selected.name }}”? ระบบจะไม่อนุญาตหากมีหน่วยงานย่อย หัวหน้า สมาชิก หรือข้อมูลอ้างอิง</p><button class="btn btn-s org-delete" :disabled="edit.processing" @click="remove">ยืนยันลบ</button></div>
            </div>
          </template>
          <form v-else class="org-editor" @submit.prevent="create"><label>ชื่อ{{ labels[childType] }}<input v-model="add.name" class="inp" required maxlength="255"></label><p v-for="(error, field) in add.errors" :key="field" class="org-error">{{ error }}</p><button class="btn btn-p" :disabled="add.processing">เพิ่ม{{ labels[childType] }}</button></form>
        </div>
        <div v-if="selected" class="org-dialog-foot">
          <button v-if="childType" class="btn btn-s" @click="showAdd = !showAdd">+ เพิ่ม{{ labels[childType] }}</button>
          <div class="org-foot-right">
            <button type="submit" form="org-people-form" class="btn btn-p" :disabled="form.processing">บันทึกหัวหน้าและสมาชิก</button>
            <button type="button" class="btn btn-s org-delete" @click="deleteConfirm = !deleteConfirm">ลบหน่วยงาน</button>
          </div>
        </div>
      </section>
    </div>
  </section>
</template>

<style src="./organization-chart.css"></style>
