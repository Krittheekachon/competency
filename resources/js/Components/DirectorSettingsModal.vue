<script setup>
import { onMounted, onBeforeUnmount, ref } from 'vue';
import DirectorParallelSettings from './DirectorParallelSettings.vue';

const emit = defineEmits(['close']);
const dialog = ref(null);

onMounted(() => {
    dialog.value.showModal();
});
onBeforeUnmount(() => {
    dialog.value?.close();
});
</script>

<template>
    <Teleport to="body">
        <dialog ref="dialog" class="director-settings-dialog" aria-labelledby="director-settings-title" @close="emit('close')" @click="event => { if (event.target === dialog) dialog.close(); }">
            <div class="dialog-layout">
                <header class="dialog-header">
                    <div><h2 id="director-settings-title">ตั้งค่าลำดับการประเมิน ผอ.</h2><p>กำหนดผู้ประเมินและคณบดีสำหรับแต่ละรอบประเมิน</p></div>
                    <button type="button" class="btn btn-s close-button" aria-label="ปิดหน้าต่างตั้งค่า ผอ." autofocus @click="dialog.close()">✕</button>
                </header>
                <div class="dialog-body">
                    <DirectorParallelSettings />
                </div>
            </div>
        </dialog>
    </Teleport>
</template>

<style scoped>
.director-settings-dialog { width:min(960px,calc(100vw - 48px)); max-width:none; max-height:calc(100dvh - 48px); margin:auto; padding:0; border:1px solid #e5e7eb; border-radius:12px; background:#fff; color:#1f2937; box-shadow:0 24px 64px #0003; }
.director-settings-dialog::backdrop { background:#11182799; }
.dialog-layout { display:flex; flex-direction:column; max-height:calc(100dvh - 50px); }
.dialog-header { display:flex; justify-content:space-between; align-items:flex-start; gap:16px; padding:20px 24px; border-bottom:1px solid #e5e7eb; flex-shrink:0; }
.dialog-header h2 { margin:0; font-size:20px; font-weight:700; }.dialog-header p { margin:4px 0 0; color:#64748b; font-size:13px; }
.close-button { flex-shrink:0; }.dialog-body { padding:24px; overflow-y:auto; overscroll-behavior:contain; min-height:100px; }
.dialog-body :deep(.parallel-settings) { margin-top:0; }
button:focus-visible { outline:3px solid #c94329; outline-offset:3px; }
@media(max-width:900px) { .director-settings-dialog { width:calc(100vw - 24px); max-height:calc(100dvh - 24px); }.dialog-layout { max-height:calc(100dvh - 26px); }.dialog-header,.dialog-body { padding:16px; }.dialog-header h2 { font-size:18px; } }
</style>
