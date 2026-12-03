<script setup>
defineProps({ status: { type: String, required: true } });
</script>

<template>
    <span v-if="status === 'retired'" class="lifecycle-badge">เลิกใช้</span>
</template>

<style scoped>
.lifecycle-badge { display: inline-block; padding: 3px 8px; border-radius: 6px; background: #fef2f2; color: #991b1b; font-size: 12px; font-weight: 600; }
</style>
