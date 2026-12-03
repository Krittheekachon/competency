<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
const page = usePage();
const navigation = computed(() => page.props.directorParallelNavigation);
const idpHref = computed(() => navigation.value?.idpHref || (navigation.value?.id === 'director-idp' ? navigation.value.href : null));
</script>
<template>
    <div v-if="idpHref">
        <a class="nav-item" :href="idpHref">ตรวจ IDP ผอ.</a>
    </div>
</template>
