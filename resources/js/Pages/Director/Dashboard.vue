<script setup>
import { computed, onMounted, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import SidebarBrand from '../../Components/SidebarBrand.vue';
import DirectorParallelNavigation from '../../Components/DirectorParallelNavigation.vue';
import DirectorParallelAssessmentReview from '../../Components/DirectorParallelAssessmentReview.vue';
import MobileSidebarClose from '../../Components/MobileSidebarClose.vue';
import PageTitleBlock from '../../Components/PageTitleBlock.vue';
import EmployeeAssess from '../Employee/EmployeeAssess.vue';
import EmployeeGap from '../Employee/EmployeeGap.vue';
import EmployeeIDP from '../Employee/EmployeeIDP.vue';
import EmployeeProgress from '../Employee/EmployeeProgress.vue';
import ReviewerDashboard from '../Head/Dashboard.vue';

const page = usePage();
const requestedTab = typeof window !== 'undefined' ? new URLSearchParams(window.location.search).get('page') : null;
const tab = ref(['review', 'own-results'].includes(requestedTab) ? requestedTab : 'self');
const showSidebar = ref(true);
const menuItems = [
    { id: 'self', label: 'ประเมินตนเอง' },
    { id: 'own-results', label: 'ผลการประเมินของฉัน' },
    { id: 'idp', label: 'แผน IDP ของฉัน' },
    { id: 'progress', label: 'ความก้าวหน้า IDP' },
    { id: 'support', label: 'ผลสายสนับสนุน' },
    { id: 'review', label: 'อนุมัติการประเมิน' },
];
const pageTitle = computed(() => menuItems.find((item) => item.id === tab.value)?.label || 'ผู้อำนวยการ');
function selectTab(id) {
    tab.value = id;
    if (typeof window !== 'undefined' && window.innerWidth <= 900) showSidebar.value = false;
}
const goProfile = () => router.visit(route('profile.edit'));
const logout = () => router.post(route('logout'));
const results = ref({ rows: [], summary: [], pendingReviews: [], detail: 'competency' });
const loading = ref(false);
const loadError = ref('');
const selected = ref(null);
const checked = ref([]);
const saving = ref(false);
const currentUser = computed(() => page.props.currentUser);
const error = computed(() => Object.values(page.props.errors || {}).join(' '));

async function loadResults() {
    loading.value = true;
    loadError.value = '';
    try {
        const response = await fetch(route('director.results'), { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error('ไม่สามารถโหลดผลการประเมินได้');
        results.value = await response.json();
    } catch (failure) {
        loadError.value = failure.message;
    } finally {
        loading.value = false;
    }
}
function openReview(row) {
    selected.value = row;
    checked.value = [...row.checked];
}
function approve() {
    saving.value = true;
    const row = selected.value;
    router.post(route('assessments.approve'), {
        user_id: row.userId,
        competency_id: row.competencyId,
        ...(row.canScore ? { checked: checked.value } : {}),
    }, {
        preserveScroll: true,
        onSuccess: async () => { selected.value = null; await loadResults(); },
        onFinish: () => { saving.value = false; },
    });
}
onMounted(loadResults);
</script>

<template>
    <Head title="ผู้อำนวยการ" />
    <div class="shell director-shell" :class="{ 'sidebar-hidden': !showSidebar }">
        <aside v-if="showSidebar" class="sidebar">
            <MobileSidebarClose @close="showSidebar = false" />
            <SidebarBrand />
            <button class="sb-user on" type="button" @click="goProfile">
                <div class="av director-avatar">{{ currentUser.n?.[0] || 'ผอ' }}</div>
                <div class="director-profile"><div class="u-name">{{ currentUser.t }}{{ currentUser.n }}</div><div class="u-role">{{ currentUser.p || 'ผู้อำนวยการ' }}</div></div>
            </button>
            <nav class="sb-nav" aria-label="เมนูผู้อำนวยการ">
                <DirectorParallelNavigation />
                <div class="nav-sec">ผู้อำนวยการ</div>
                <button v-for="item in menuItems" :key="item.id" type="button" class="nav-item"
                    :class="{ on: tab === item.id }" :aria-current="tab === item.id ? 'page' : undefined" @click="selectTab(item.id)">
                    {{ item.label }}<span v-if="item.id === 'review'"> ({{ results.pendingReviews.length }})</span>
                </button>
            </nav>
        </aside>
        <main class="main">
            <div class="topbar">
                <button class="btn btn-s btn-sm" type="button" aria-label="แสดงหรือซ่อนเมนู" :aria-expanded="showSidebar" @click="showSidebar = !showSidebar">☰</button>
                <PageTitleBlock :page-title="pageTitle" />
                <button class="btn btn-s btn-sm" type="button" @click="logout">ออกจากระบบ</button>
            </div>
            <div class="content">
        <header class="director-heading"><p>{{ currentUser.n }} · {{ page.props.activeCycleName }}</p><a :href="route('dashboard')" class="btn btn-s">รีเฟรชข้อมูล</a></header>
        <EmployeeAssess v-if="tab === 'self'" :user="currentUser" :set-users="() => {}"
            :parallel-submission="page.props.directorParallelSubmission"
            :parallel-enabled="page.props.directorParallelEnabled"
            :competencies="page.props.currentUserCompetencies" :fc-topic-selection="page.props.currentUserFcTopicSelection"
            :assessment-window="page.props.selfAssessmentWindow" :readiness="currentUser.readiness"
            :parallel-evidence-requested-ids="page.props.directorParallelEvidenceRequestedIds || []"
            :block-reasons="currentUser.structureIssues || []" />
        <template v-else-if="tab === 'own-results'">
            <EmployeeGap :user="currentUser" :gaps="page.props.currentUserCompetencyGaps" :competencies="page.props.currentUserCompetencies" :set-page="() => { tab = 'self'; }" />
            <DirectorParallelAssessmentReview v-if="page.props.directorParallelSelf?.items?.length" :director-parallel="page.props.directorParallelSelf" :actors="['director']" />
        </template>
        <EmployeeIDP v-else-if="tab === 'idp'" :user="currentUser" :gaps="page.props.currentUserCompetencyGaps" :idp="page.props.currentUserIdp" :learning-methods="page.props.learningMethods" :idp-learning-methods="page.props.idpLearningMethods" :learning-catalogs="page.props.hrCatalogItems" />
        <EmployeeProgress v-else-if="tab === 'progress'" :activities="page.props.currentUserApprovedIdpActivities || []" />
        <ReviewerDashboard v-else-if="tab === 'review' && page.props.assessmentApprovalModule?.enabled" embedded embedded-page="dh-assess" role-key="director" />
        <section v-else class="card">
            <p v-if="loading" role="status">กำลังโหลดข้อมูล…</p>
            <p v-if="loadError" role="alert">{{ loadError }}</p>
            <button v-if="loadError" class="btn btn-s" @click="loadResults">ลองใหม่</button>
            <template v-if="tab === 'support'">
                <div class="table-scroll" v-if="results.detail === 'competency'">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th>บุคลากร</th><th>สมรรถนะ</th><th>คาดหวัง</th>
                                <th>ผลประเมิน</th><th>Gap</th><th>สถานะ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in results.rows" :key="row.assessmentId">
                                <td>{{ row.name }}</td>
                                <td>{{ row.competencyName }}</td>
                                <td>{{ row.expected }}</td>
                                <td>{{ row.actual }}</td>
                                <td>{{ row.gap }}</td>
                                <td>{{ row.status }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="!loading && !results.rows.length">ยังไม่มีผลการประเมินในขอบเขตที่กำหนด</p>
                </div>
                <div class="table-scroll" v-else>
                    <table class="tbl">
                        <thead><tr><th>บุคลากร</th><th>จำนวนสมรรถนะ</th><th>อนุมัติแล้ว</th></tr></thead>
                        <tbody>
                            <tr v-for="row in results.summary" :key="row.userId">
                                <td>{{ row.name }}</td>
                                <td>{{ row.competencyCount }}</td>
                                <td>{{ row.approvedCount }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="!loading && !results.summary.length">ยังไม่มีผลการประเมินในขอบเขตที่กำหนด</p>
                </div>
            </template>
            <template v-else>
                <p v-if="!loading && !results.pendingReviews.length">ไม่มีผลการประเมินรอตรวจขั้นสุดท้าย</p>
                <div v-for="row in results.pendingReviews" :key="row.assessmentId" class="review-row">
                    <span>{{ row.name }} · {{ row.competencyName }}</span>
                    <button class="btn btn-p" @click="openReview(row)">ตรวจผล</button>
                </div>
                <form v-if="selected" @submit.prevent="approve" class="review-form">
                    <h2>{{ selected.name }} · {{ selected.competencyName }}</h2>
                    <p>คะแนนปัจจุบัน {{ selected.actual }} ? ระดับคาดหวัง {{ selected.expected }}</p>
                    <fieldset v-for="level in selected.levels" :key="level.level">
                        <legend>ระดับ {{ level.level }}</legend>
                        <label v-for="indicator in level.indicators" :key="indicator.key">
                            <input type="checkbox" v-model="checked" :value="indicator.key" :disabled="saving" />
                            {{ indicator.description }}
                        </label>
                    </fieldset>
                    <p v-if="error" class="error" role="alert">{{ error }}</p>
                    <button class="btn btn-p" :disabled="saving">{{ selected.canScore ? 'ยืนยันคะแนนและอนุมัติ' : 'อนุมัติผล' }}</button>
                    <button class="btn btn-s" type="button" :disabled="saving" @click="selected = null">ปิด</button>
                </form>
            </template>
        </section>
            </div>
        </main>
    </div>
</template>

<style scoped>
.director-heading, .review-row { display: flex; justify-content: space-between; gap: 12px; align-items: center; flex-wrap: wrap; }
.director-heading { margin-bottom: 20px; }
.director-avatar { background: #9A3412; }
.director-profile { overflow: hidden; min-width: 0; text-align: left; }
.card { padding: 20px; }
.table-scroll { overflow-x: auto; }
.review-row { padding: 12px 0; border-bottom: 1px solid #ddd; }
.review-form { margin-top: 20px; }
fieldset { margin: 12px 0; }
fieldset label { display: block; padding: 8px; }
.error { color: #b91c1c; }
@media (max-width: 900px) { .card { padding: 12px; } }
</style>
