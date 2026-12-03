<script setup>
import { Head, Link } from '@inertiajs/vue3';
</script>

<template>
    <Head title="ลำดับการประเมิน ผอ." />
    <main class="settings-notice card">
        <h1>ย้ายการตั้งค่าลำดับการประเมิน ผอ. แล้ว</h1>
        <p>ตั้งค่าได้ที่เมนู “ลำดับการประเมิน &amp; IDP” แท็บ “ผอ.”</p>
        <Link :href="route('dashboard', { page: 'admin-idp-chains', tab: 'director' })" class="btn btn-p">เปิดแท็บ ผอ.</Link>
    </main>
</template>

<style scoped>
.settings-notice { max-width:800px; margin:24px auto; padding:24px; display:grid; gap:16px; }
.settings-notice h1,.settings-notice p { margin:0; }.settings-notice .btn { justify-self:start; }
@media(max-width:900px) { .settings-notice { margin:12px; padding:16px; } }
</style>
