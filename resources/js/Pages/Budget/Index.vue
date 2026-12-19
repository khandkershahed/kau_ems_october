<script setup>
import { ref, computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { exportBudgetWorkbook } from '@/utils/budgetExcelExport';

const props = defineProps({
    fiscalYear: { type: Object, required: true },
    availableFiscalYears: { type: Array, default: () => [] },
    lines: { type: Array, default: () => [] },
    topTableSummary: { type: Object, required: true },
    vacantPosts: { type: Array, default: () => [] },
    warningCount: { type: Number, default: 0 },
    summary: { type: Object, required: true },
});

const ALLOWANCE_DEFS = [
    { key: 'charge_allowance', label: 'Charge Allowance (দায়িত্ব ভাতা)' },
    { key: 'conveyance_allowance', label: 'Conveyance Allowance (যাতায়াত ভাতা)' },
    { key: 'education_allowance', label: 'Education Allowance (শিক্ষা সহায়ক ভাতা)' },
    { key: 'hill_allowance', label: 'Hill Allowance (পাহাড়ি ভাতা)' },
    { key: 'house_rent_allowance', label: 'House Rent Allowance (বাড়ি ভাড়া ভাতা)' },
    { key: 'medical_allowance', label: 'Medical Allowance (চিকিৎসা ভাতা)' },
    { key: 'mobile_allowance', label: 'Mobile Allowance (মোবাইল ভাতা)' },
    { key: 'telephone_allowance', label: 'Telephone Allowance (টেলিফোন ভাতা)' },
    { key: 'tiffin_allowance', label: 'Tiffin Allowance (টিফিন ভাতা)' },
    { key: 'washing_allowance', label: 'Washing Allowance (ধোলাই ভাতা)' },
    { key: 'intern_allowance', label: 'Intern Allowance (ইন্টার্ন ভাতা)' },
    { key: 'festival_bonus', label: 'Festival Bonus (উৎসব ভাতা)' },
    { key: 'recreation_allowance', label: 'Recreation Allowance (শ্রান্তি বিনোদন ভাতা)' },
    { key: 'bangla_new_year_allowance', label: 'Bangla New Year (বাংলা নববর্ষ ভাতা)' },
    { key: 'others_allowance', label: 'Others Allowance (অন্যান্য ভাতা)' },
];

const activeTab = ref('top'); // 'top' | 'detail' | 'vacant'
const selectedFy = ref(props.fiscalYear.code);
const isRecalculating = ref(false);

// Filters for Existing Staff tab
const searchQuery = ref('');
const filterCategory = ref('');
const filterGrade = ref('');
const filterJobStatus = ref('');
const warningsOnly = ref(false);
const overriddenOnly = ref(false);

const uniqueGrades = computed(() => {
    const set = new Set(props.lines.map((l) => l.grade_name).filter(Boolean));
    return Array.from(set).sort((a, b) => a.localeCompare(b, undefined, { numeric: true }));
});

const uniqueJobStatuses = computed(() => {
    const set = new Set(props.lines.map((l) => l.job_status).filter(Boolean));
    return Array.from(set).sort();
});

const filteredLines = computed(() => {
    const q = searchQuery.value.trim().toLowerCase();
    return props.lines.filter((line) => {
        if (filterCategory.value && line.category_bucket !== filterCategory.value) return false;
        if (filterGrade.value && line.grade_name !== filterGrade.value) return false;
        if (filterJobStatus.value && line.job_status !== filterJobStatus.value) return false;
        if (warningsOnly.value && (!line.warnings_json || line.warnings_json.length === 0)) return false;
        if (overriddenOnly.value && !line.is_overridden) return false;
        if (q) {
            const hay = `${line.employee_code} ${line.employee_name} ${line.designation_name || ''} ${line.department_name || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
});

function fmt(val) {
    const n = Number(val || 0);
    return n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

function handleFyChange() {
    router.get(route('budget.index'), { fy: selectedFy.value }, { preserveState: true });
}

function handleRecalculate() {
    if (isRecalculating.value) return;
    isRecalculating.value = true;
    router.post(
        route('budget.recalculate'),
        { fy: props.fiscalYear.code, reset_overrides: false },
        {
            preserveScroll: true,
            onFinish: () => { isRecalculating.value = false; },
        }
    );
}

function handleExportExcel() {
    exportBudgetWorkbook({
        fiscalYear: props.fiscalYear,
        lines: props.lines,
        vacantPosts: props.vacantPosts,
    });
}

// -----------------------------------------------------------------------------
// Edit / Override Modal (Existing Staff Line)
// -----------------------------------------------------------------------------
const showEditModal = ref(false);
const editingLine = ref(null);
const editForm = ref({});
const isSavingLine = ref(false);

function openEditModal(line) {
    editingLine.value = line;
    const overrides = {};
    for (const def of ALLOWANCE_DEFS) {
        const existing = line.allowance_overrides_json?.[def.key] || {};
        overrides[def.key] = {
            months: existing.months ?? '',
            monthly_rate: existing.monthly_rate ?? '',
            override_total: existing.override_total ?? '',
        };
    }

    const form = {
        present_post_joining_date: line.present_post_joining_date || line.joining_date || '',
        appointment_type: line.appointment_type || '',
        promotion_count: Number(line.promotion_count || 0),
        upgradation_count: Number(line.upgradation_count || 0),
        basic_slice_1_months: Number(line.basic_slice_1_months || 0),
        basic_slice_1_rate: Number(line.basic_slice_1_rate || 0),
        basic_slice_2_months: Number(line.basic_slice_2_months || 0),
        basic_slice_2_rate: Number(line.basic_slice_2_rate || 0),
        basic_slice_3_months: Number(line.basic_slice_3_months || 0),
        basic_slice_3_rate: Number(line.basic_slice_3_rate || 0),
        special_benefit_months: Number(line.special_benefit_months || 0),
        special_benefit_rate: Number(line.special_benefit_rate || 0),
        override_note: line.override_note || '',
        allowance_overrides_json: overrides,
    };
    for (const def of ALLOWANCE_DEFS) {
        form[def.key] = Number(line[def.key] || 0);
    }
    editForm.value = form;
    showEditModal.value = true;
}

const editSliceMonthsTotal = computed(() =>
    Number(editForm.value.basic_slice_1_months || 0)
    + Number(editForm.value.basic_slice_2_months || 0)
    + Number(editForm.value.basic_slice_3_months || 0)
);

const editAnnualBasicPreview = computed(() =>
    Number(editForm.value.basic_slice_1_months || 0) * Number(editForm.value.basic_slice_1_rate || 0)
    + Number(editForm.value.basic_slice_2_months || 0) * Number(editForm.value.basic_slice_2_rate || 0)
    + Number(editForm.value.basic_slice_3_months || 0) * Number(editForm.value.basic_slice_3_rate || 0)
);

const editSbPreview = computed(() =>
    Number(editForm.value.special_benefit_months || 0) * Number(editForm.value.special_benefit_rate || 0)
);

function allowanceEffectiveValue(key) {
    const meta = editForm.value.allowance_overrides_json?.[key] || {};
    if (meta.override_total !== '' && meta.override_total !== null && meta.override_total !== undefined) {
        return Number(meta.override_total || 0);
    }
    if (
        meta.months !== '' && meta.monthly_rate !== ''
        && meta.months !== null && meta.monthly_rate !== null
        && meta.months !== undefined && meta.monthly_rate !== undefined
    ) {
        return Number(meta.months || 0) * Number(meta.monthly_rate || 0);
    }
    return Number(editForm.value[key] || 0);
}

const editAllowancesPreview = computed(() =>
    ALLOWANCE_DEFS.reduce((acc, def) => acc + allowanceEffectiveValue(def.key), 0)
);

const editGrandPreview = computed(() =>
    editAnnualBasicPreview.value + editSbPreview.value + editAllowancesPreview.value
);

function saveLineOverride() {
    if (!editingLine.value || isSavingLine.value) return;
    isSavingLine.value = true;
    router.patch(
        route('budget.lines.update', editingLine.value.id),
        editForm.value,
        {
            preserveScroll: true,
            onSuccess: () => { showEditModal.value = false; },
            onFinish: () => { isSavingLine.value = false; },
        }
    );
}

// -----------------------------------------------------------------------------
// Vacant / Proposed Posts CRUD Modal (ছক-৩.২)
// -----------------------------------------------------------------------------
const showVacantModal = ref(false);
const editingVacant = ref(null);
const isSavingVacant = ref(false);
const vacantForm = ref({
    category: 'Teacher',
    sub_category: 'Lecturer',
    designation: '',
    grade_number: 9,
    memo_no: '',
    ad_date_source: '',
    expected_joining_date: '',
    pay_scale_label: 'Govt. Pay Scale 2026',
    starting_basic: 0,
    post_count: 1,
    months: 12,
    special_benefit_total: 0,
    house_rent_total: 0,
    medical_total: 0,
    others_total: 0,
});

function openNewVacantModal() {
    editingVacant.value = null;
    vacantForm.value = {
        category: 'Teacher',
        sub_category: 'Lecturer',
        designation: '',
        grade_number: 9,
        memo_no: '',
        ad_date_source: '',
        expected_joining_date: '',
        pay_scale_label: 'Govt. Pay Scale 2026',
        starting_basic: 0,
        post_count: 1,
        months: 12,
        special_benefit_total: 0,
        house_rent_total: 0,
        medical_total: 0,
        others_total: 0,
    };
    showVacantModal.value = true;
}

function openEditVacantModal(post) {
    editingVacant.value = post;
    const allow = post.allowance_totals_json || {};
    vacantForm.value = {
        category: post.category,
        sub_category: post.sub_category,
        designation: post.designation,
        grade_number: post.grade_number,
        memo_no: post.memo_no || '',
        ad_date_source: post.ad_date_source || '',
        expected_joining_date: post.expected_joining_date || '',
        pay_scale_label: post.pay_scale_label || '',
        starting_basic: Number(post.starting_basic || 0),
        post_count: Number(post.post_count || 1),
        months: 12,
        special_benefit_total: Number(post.special_benefit_total || 0),
        house_rent_total: Number(allow.house_rent_allowance || 0),
        medical_total: Number(allow.medical_allowance || 0),
        others_total: Number(allow.others_allowance || 0),
    };
    showVacantModal.value = true;
}

function saveVacantPost() {
    if (isSavingVacant.value) return;
    isSavingVacant.value = true;
    const payload = {
        fy: props.fiscalYear.code,
        category: vacantForm.value.category,
        sub_category: vacantForm.value.sub_category,
        designation: vacantForm.value.designation,
        grade_number: Number(vacantForm.value.grade_number),
        memo_no: vacantForm.value.memo_no || null,
        ad_date_source: vacantForm.value.ad_date_source || null,
        expected_joining_date: vacantForm.value.expected_joining_date || null,
        pay_scale_label: vacantForm.value.pay_scale_label || null,
        starting_basic: Number(vacantForm.value.starting_basic || 0),
        post_count: Number(vacantForm.value.post_count || 1),
        months: Number(vacantForm.value.months || 12),
        special_benefit_total: Number(vacantForm.value.special_benefit_total || 0),
        allowance_totals_json: {
            house_rent_allowance: Number(vacantForm.value.house_rent_total || 0),
            medical_allowance: Number(vacantForm.value.medical_total || 0),
            others_allowance: Number(vacantForm.value.others_total || 0),
        },
    };

    const opts = {
        preserveScroll: true,
        onSuccess: () => { showVacantModal.value = false; },
        onFinish: () => { isSavingVacant.value = false; },
    };

    if (editingVacant.value) {
        router.patch(route('budget.vacant-posts.update', editingVacant.value.id), payload, opts);
    } else {
        router.post(route('budget.vacant-posts.store'), payload, opts);
    }
}

function deleteVacantPost(post) {
    if (!confirm(`Delete vacant post "${post.designation}"?`)) return;
    router.delete(route('budget.vacant-posts.destroy', post.id), { preserveScroll: true });
}

const vacantGrandTotal = computed(() =>
    props.vacantPosts.reduce((acc, p) => acc + Number(p.grand_total || 0), 0)
);
</script>

<template>
    <Head title="FY 2026-27 Revised Budget" />

    <AuthenticatedLayout>
        <div class="py-6 max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
            <!-- Header Bar -->
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-5 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-4">
                <div>
                    <h1 class="text-2xl font-bold text-gray-900">FY {{ fiscalYear.code }} Revised Budget</h1>
                    <p class="text-sm text-gray-500 mt-1">
                        Period: {{ fiscalYear.start_date }} to {{ fiscalYear.end_date }} · Existing Staff (ছক-০৩ / ছক-৩.১) &amp; Vacant Posts (ছক-৩.২)
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <select
                        v-model="selectedFy"
                        @change="handleFyChange"
                        class="rounded-lg border-gray-300 text-sm focus:ring-indigo-500 focus:border-indigo-500"
                    >
                        <option v-for="fy in availableFiscalYears" :key="fy.id" :value="fy.code">
                            FY {{ fy.code }} ({{ fy.status }})
                        </option>
                    </select>
                    <button
                        type="button"
                        @click="handleRecalculate"
                        :disabled="isRecalculating"
                        class="inline-flex items-center px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700 disabled:opacity-50"
                    >
                        {{ isRecalculating ? 'Recalculating...' : 'Recalculate Budget' }}
                    </button>
                    <button
                        type="button"
                        @click="handleExportExcel"
                        class="inline-flex items-center px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-medium hover:bg-emerald-700"
                    >
                        Export Editable Excel (.xlsx)
                    </button>
                </div>
            </div>

            <!-- 4 KPI Cards (Existing Staff Only) -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Existing Staff Count</div>
                    <div class="text-2xl font-bold text-gray-900 mt-1">{{ summary.total_employees }}</div>
                    <div v-if="warningCount > 0" class="text-xs text-amber-600 mt-1">{{ warningCount }} employee(s) with warnings</div>
                </div>
                <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Annual Basic (Col O)</div>
                    <div class="text-2xl font-bold text-gray-900 mt-1">৳ {{ fmt(summary.annual_basic) }}</div>
                </div>
                <div class="bg-white rounded-xl border border-gray-200 p-4 shadow-sm">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Total Allowances (Col AF)</div>
                    <div class="text-2xl font-bold text-gray-900 mt-1">৳ {{ fmt(summary.total_allowances) }}</div>
                </div>
                <div class="bg-white rounded-xl border border-indigo-200 bg-indigo-50/40 p-4 shadow-sm">
                    <div class="text-xs font-medium text-indigo-700 uppercase tracking-wide">Grand Total (Col AG)</div>
                    <div class="text-2xl font-bold text-indigo-900 mt-1">৳ {{ fmt(summary.grand_total) }}</div>
                </div>
            </div>

            <!-- Tabs -->
            <div class="bg-white rounded-xl border border-gray-200 shadow-sm overflow-hidden">
                <div class="border-b border-gray-200 px-4 flex gap-6">
                    <button
                        type="button"
                        @click="activeTab = 'top'"
                        :class="['py-3 text-sm font-medium border-b-2 transition', activeTab === 'top' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700']"
                    >
                        Top Table (ছক-০৩)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'detail'"
                        :class="['py-3 text-sm font-medium border-b-2 transition', activeTab === 'detail' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700']"
                    >
                        Existing Staff (ছক-৩.১)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'vacant'"
                        :class="['py-3 text-sm font-medium border-b-2 transition', activeTab === 'vacant' ? 'border-indigo-600 text-indigo-600' : 'border-transparent text-gray-500 hover:text-gray-700']"
                    >
                        Vacant / Proposed Posts (ছক-৩.২)
                        <span class="ml-1 inline-flex items-center px-2 py-0.5 rounded-full text-xs bg-gray-100 text-gray-700">{{ vacantPosts.length }}</span>
                    </button>
                </div>

                <!-- Tab 1: Top Table (ছক-০৩) — Existing Staff ONLY -->
                <div v-if="activeTab === 'top'" class="p-4 overflow-x-auto">
                    <div class="mb-3 text-xs text-gray-500">
                        Strictly existing active staff summary. Vacant/proposed posts (ছক-৩.২) are intentionally excluded from this table.
                    </div>
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-4 py-2.5 text-left font-semibold text-gray-700">Category / শ্রেণি</th>
                                <th class="px-4 py-2.5 text-left font-semibold text-gray-700">Sub-Category</th>
                                <th class="px-4 py-2.5 text-right font-semibold text-gray-700">Staff</th>
                                <th class="px-4 py-2.5 text-right font-semibold text-gray-700">Annual Basic (O)</th>
                                <th class="px-4 py-2.5 text-right font-semibold text-gray-700">Special Benefit (P)</th>
                                <th class="px-4 py-2.5 text-right font-semibold text-gray-700">Total Allowances (AF)</th>
                                <th class="px-4 py-2.5 text-right font-semibold text-gray-700">Grand Total (AG)</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            <template v-for="group in topTableSummary.groups" :key="group.category">
                                <tr v-for="row in group.rows" :key="`${group.category}-${row.sub_category}`" class="hover:bg-gray-50">
                                    <td class="px-4 py-2 font-medium text-gray-900">{{ group.category }}</td>
                                    <td class="px-4 py-2 text-gray-700">{{ row.sub_category }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ row.count }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(row.annual_basic) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(row.special_benefit) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(row.total_allowances) }}</td>
                                    <td class="px-4 py-2 text-right font-semibold tabular-nums">{{ fmt(row.grand_total) }}</td>
                                </tr>
                                <tr class="bg-indigo-50/50 font-semibold text-indigo-900">
                                    <td class="px-4 py-2" colspan="2">Subtotal — {{ group.category }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ group.subtotal.count }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(group.subtotal.annual_basic) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(group.subtotal.special_benefit) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(group.subtotal.total_allowances) }}</td>
                                    <td class="px-4 py-2 text-right tabular-nums">{{ fmt(group.subtotal.grand_total) }}</td>
                                </tr>
                            </template>
                            <tr class="bg-gray-900 text-white font-bold">
                                <td class="px-4 py-3" colspan="2">GRAND TOTAL (Existing Staff Only)</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ topTableSummary.grand_total.count }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ fmt(topTableSummary.grand_total.annual_basic) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ fmt(topTableSummary.grand_total.special_benefit) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ fmt(topTableSummary.grand_total.total_allowances) }}</td>
                                <td class="px-4 py-3 text-right tabular-nums">{{ fmt(topTableSummary.grand_total.grand_total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Tab 2: Existing Staff Detail (ছক-৩.১) -->
                <div v-if="activeTab === 'detail'" class="p-4 space-y-4">
                    <div class="flex flex-wrap items-center gap-3">
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Search name, code, designation, dept..."
                            class="w-64 rounded-lg border-gray-300 text-sm focus:ring-indigo-500 focus:border-indigo-500"
                        />
                        <select v-model="filterCategory" class="rounded-lg border-gray-300 text-sm">
                            <option value="">All Categories</option>
                            <option value="Teacher">Teacher</option>
                            <option value="Officer">Officer</option>
                            <option value="Class 3">Class 3</option>
                            <option value="Class 4">Class 4</option>
                        </select>
                        <select v-model="filterGrade" class="rounded-lg border-gray-300 text-sm">
                            <option value="">All Grades</option>
                            <option v-for="g in uniqueGrades" :key="g" :value="g">{{ g }}</option>
                        </select>
                        <select v-model="filterJobStatus" class="rounded-lg border-gray-300 text-sm">
                            <option value="">All Job Statuses</option>
                            <option v-for="s in uniqueJobStatuses" :key="s" :value="s">{{ s }}</option>
                        </select>
                        <label class="inline-flex items-center gap-1.5 text-sm text-gray-700">
                            <input type="checkbox" v-model="warningsOnly" class="rounded border-gray-300 text-amber-600" />
                            Warnings Only
                        </label>
                        <label class="inline-flex items-center gap-1.5 text-sm text-gray-700">
                            <input type="checkbox" v-model="overriddenOnly" class="rounded border-gray-300 text-indigo-600" />
                            Overridden Only
                        </label>
                        <span class="ml-auto text-xs text-gray-500">Showing {{ filteredLines.length }} of {{ lines.length }}</span>
                    </div>

                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Code</th>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Employee</th>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Category / Grade</th>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Status</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Basic (O)</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">SB (P)</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Allowances (AF)</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Grand Total (AG)</th>
                                    <th class="px-3 py-2 text-center font-semibold text-gray-700">Flags</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="line in filteredLines" :key="line.id" class="hover:bg-gray-50">
                                    <td class="px-3 py-2 font-mono text-gray-700">{{ line.employee_code }}</td>
                                    <td class="px-3 py-2">
                                        <div class="font-medium text-gray-900">{{ line.employee_name }}</div>
                                        <div class="text-gray-500">{{ line.designation_name }} · {{ line.department_name }}</div>
                                    </td>
                                    <td class="px-3 py-2">
                                        <div>{{ line.category_bucket }} / {{ line.sub_category_bucket }}</div>
                                        <div class="text-gray-500">{{ line.grade_name }}</div>
                                    </td>
                                    <td class="px-3 py-2">{{ line.job_status || 'permanent' }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ fmt(line.annual_basic_total) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ fmt(line.special_benefit_total) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ fmt(line.total_allowances) }}</td>
                                    <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ fmt(line.grand_total) }}</td>
                                    <td class="px-3 py-2 text-center space-x-1 whitespace-nowrap">
                                        <span v-if="line.is_overridden" class="inline-flex px-1.5 py-0.5 rounded bg-indigo-100 text-indigo-800 font-medium">Overridden</span>
                                        <span
                                            v-if="line.warnings_json?.length"
                                            :title="line.warnings_json.join('\n')"
                                            class="inline-flex px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 font-medium cursor-help"
                                        >
                                            ⚠ {{ line.warnings_json.length }}
                                        </span>
                                    </td>
                                    <td class="px-3 py-2 text-right">
                                        <button
                                            type="button"
                                            @click="openEditModal(line)"
                                            class="px-2.5 py-1 rounded bg-indigo-50 text-indigo-700 hover:bg-indigo-100 font-medium"
                                        >
                                            Edit / Override
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="filteredLines.length === 0">
                                    <td colspan="10" class="px-4 py-8 text-center text-gray-500">
                                        No budget lines match the current filter. Click "Recalculate Budget" to generate lines.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Tab 3: Vacant / Proposed Posts (ছক-৩.২) -->
                <div v-if="activeTab === 'vacant'" class="p-4 space-y-4">
                    <div class="flex items-center justify-between">
                        <div class="text-sm text-gray-600">
                            Proposed / Vacant Posts total: <span class="font-bold text-gray-900">৳ {{ fmt(vacantGrandTotal) }}</span> (separate from Top Table)
                        </div>
                        <button
                            type="button"
                            @click="openNewVacantModal"
                            class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700"
                        >
                            + Add Vacant Post
                        </button>
                    </div>
                    <div class="overflow-x-auto border border-gray-200 rounded-lg">
                        <table class="min-w-full divide-y divide-gray-200 text-xs">
                            <thead class="bg-gray-50">
                                <tr>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Category</th>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Designation / Grade</th>
                                    <th class="px-3 py-2 text-left font-semibold text-gray-700">Memo / Source</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Posts</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Starting Basic</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Annual Basic</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Grand Total</th>
                                    <th class="px-3 py-2 text-right font-semibold text-gray-700">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-100">
                                <tr v-for="post in vacantPosts" :key="post.id" class="hover:bg-gray-50">
                                    <td class="px-3 py-2">{{ post.category }} / {{ post.sub_category }}</td>
                                    <td class="px-3 py-2">
                                        <div class="font-medium text-gray-900">{{ post.designation }}</div>
                                        <div class="text-gray-500">Grade {{ post.grade_number }}</div>
                                    </td>
                                    <td class="px-3 py-2">
                                        <div>{{ post.memo_no || '—' }}</div>
                                        <div class="text-gray-500">{{ post.ad_date_source || '' }}</div>
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ post.post_count }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ fmt(post.starting_basic) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ fmt(post.annual_basic_total) }}</td>
                                    <td class="px-3 py-2 text-right font-semibold tabular-nums">{{ fmt(post.grand_total) }}</td>
                                    <td class="px-3 py-2 text-right space-x-2 whitespace-nowrap">
                                        <button type="button" @click="openEditVacantModal(post)" class="text-indigo-600 hover:underline">Edit</button>
                                        <button type="button" @click="deleteVacantPost(post)" class="text-red-600 hover:underline">Delete</button>
                                    </td>
                                </tr>
                                <tr v-if="vacantPosts.length === 0">
                                    <td colspan="8" class="px-4 py-8 text-center text-gray-500">No vacant/proposed posts added yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        <!-- Edit / Override Modal -->
        <div v-if="showEditModal && editingLine" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="bg-white rounded-xl shadow-xl max-w-4xl w-full max-h-[90vh] overflow-y-auto p-6 space-y-5">
                <div class="flex items-start justify-between border-b pb-3">
                    <div>
                        <h2 class="text-lg font-bold text-gray-900">Edit / Override Budget Line</h2>
                        <p class="text-xs text-gray-500">{{ editingLine.employee_code }} — {{ editingLine.employee_name }} ({{ editingLine.designation_name }})</p>
                    </div>
                    <button type="button" @click="showEditModal = false" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
                </div>

                <!-- Cols I-L -->
                <div class="grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Present Post Joining (I)</label>
                        <input type="date" v-model="editForm.present_post_joining_date" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Appointment Type (J)</label>
                        <input type="text" v-model="editForm.appointment_type" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Promotions (K)</label>
                        <input type="number" min="0" v-model.number="editForm.promotion_count" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Upgradations (L)</label>
                        <input type="number" min="0" v-model.number="editForm.upgradation_count" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                </div>

                <!-- 3-Slice Basic Pay -->
                <div class="border rounded-lg p-3 space-y-2 bg-gray-50">
                    <div class="flex items-center justify-between">
                        <h3 class="text-sm font-semibold text-gray-800">3-Slice Basic Pay (Col O)</h3>
                        <span :class="['text-xs font-medium', editSliceMonthsTotal === 12 ? 'text-emerald-700' : 'text-amber-700']">
                            Months Sum: {{ editSliceMonthsTotal }} / 12 {{ editSliceMonthsTotal === 12 ? '✓' : '⚠ Warning' }}
                        </span>
                    </div>
                    <div class="grid grid-cols-3 gap-3 text-xs">
                        <div class="space-y-1">
                            <label class="font-medium text-gray-600">Slice 1 Months × Rate</label>
                            <div class="flex gap-1">
                                <input type="number" min="0" v-model.number="editForm.basic_slice_1_months" class="w-16 rounded border-gray-300 text-xs" />
                                <input type="number" min="0" step="0.01" v-model.number="editForm.basic_slice_1_rate" class="w-full rounded border-gray-300 text-xs" />
                            </div>
                        </div>
                        <div class="space-y-1">
                            <label class="font-medium text-gray-600">Slice 2 Months × Rate</label>
                            <div class="flex gap-1">
                                <input type="number" min="0" v-model.number="editForm.basic_slice_2_months" class="w-16 rounded border-gray-300 text-xs" />
                                <input type="number" min="0" step="0.01" v-model.number="editForm.basic_slice_2_rate" class="w-full rounded border-gray-300 text-xs" />
                            </div>
                        </div>
                        <div class="space-y-1">
                            <label class="font-medium text-gray-600">Slice 3 Months × Rate</label>
                            <div class="flex gap-1">
                                <input type="number" min="0" v-model.number="editForm.basic_slice_3_months" class="w-16 rounded border-gray-300 text-xs" />
                                <input type="number" min="0" step="0.01" v-model.number="editForm.basic_slice_3_rate" class="w-full rounded border-gray-300 text-xs" />
                            </div>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-3 text-xs pt-2 border-t">
                        <div>
                            <label class="font-medium text-gray-600">Special Benefit (Col P) — Months × Rate</label>
                            <div class="flex gap-1 mt-1">
                                <input type="number" min="0" v-model.number="editForm.special_benefit_months" class="w-16 rounded border-gray-300 text-xs" />
                                <input type="number" min="0" step="0.01" v-model.number="editForm.special_benefit_rate" class="w-full rounded border-gray-300 text-xs" />
                            </div>
                        </div>
                        <div class="text-right self-end">
                            <div class="text-gray-600">Annual Basic: <strong>৳ {{ fmt(editAnnualBasicPreview) }}</strong> · SB: <strong>৳ {{ fmt(editSbPreview) }}</strong></div>
                            <div class="text-indigo-700 font-bold">Grand Total (AG): ৳ {{ fmt(editGrandPreview) }}</div>
                        </div>
                    </div>
                </div>

                <!-- 15 Allowances -->
                <div class="space-y-2">
                    <h3 class="text-sm font-semibold text-gray-800">Allowances (Col AF = ৳ {{ fmt(editAllowancesPreview) }})</h3>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-2 text-xs">
                        <div v-for="def in ALLOWANCE_DEFS" :key="def.key" class="flex items-center gap-2 border rounded p-2">
                            <div class="w-40 truncate font-medium text-gray-700" :title="def.label">{{ def.label }}</div>
                            <input
                                type="number"
                                min="0"
                                step="1"
                                placeholder="Mos"
                                v-model="editForm.allowance_overrides_json[def.key].months"
                                class="w-14 rounded border-gray-300 text-xs"
                            />
                            <input
                                type="number"
                                min="0"
                                step="0.01"
                                placeholder="Rate"
                                v-model="editForm.allowance_overrides_json[def.key].monthly_rate"
                                class="w-24 rounded border-gray-300 text-xs"
                            />
                            <div class="ml-auto text-right font-mono text-gray-800 w-24">{{ fmt(allowanceEffectiveValue(def.key)) }}</div>
                        </div>
                    </div>
                </div>

                <div>
                    <label class="block text-xs font-medium text-gray-700 mb-1">Override Note</label>
                    <textarea v-model="editForm.override_note" rows="2" class="w-full rounded border-gray-300 text-xs" placeholder="Reason for FY-scoped override..."></textarea>
                </div>

                <div class="flex justify-end gap-2 border-t pt-3">
                    <button type="button" @click="showEditModal = false" class="px-4 py-2 rounded-lg border text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="button" @click="saveLineOverride" :disabled="isSavingLine" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700 disabled:opacity-50">
                        {{ isSavingLine ? 'Saving...' : 'Save Override' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Vacant Post Modal -->
        <div v-if="showVacantModal" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4">
            <div class="bg-white rounded-xl shadow-xl max-w-2xl w-full p-6 space-y-4">
                <div class="flex items-center justify-between border-b pb-3">
                    <h2 class="text-lg font-bold text-gray-900">{{ editingVacant ? 'Edit Vacant Post' : 'Add Vacant / Proposed Post' }}</h2>
                    <button type="button" @click="showVacantModal = false" class="text-gray-400 hover:text-gray-600 text-xl leading-none">&times;</button>
                </div>
                <div class="grid grid-cols-2 gap-3 text-xs">
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Category</label>
                        <select v-model="vacantForm.category" class="w-full rounded border-gray-300 text-xs">
                            <option value="Teacher">Teacher</option>
                            <option value="Officer">Officer</option>
                            <option value="Class 3">Class 3</option>
                            <option value="Class 4">Class 4</option>
                        </select>
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Sub-Category</label>
                        <input v-model="vacantForm.sub_category" type="text" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Designation</label>
                        <input v-model="vacantForm.designation" type="text" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Grade (1–20)</label>
                        <input v-model.number="vacantForm.grade_number" type="number" min="1" max="20" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Memo No</label>
                        <input v-model="vacantForm.memo_no" type="text" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Ad Date / Source</label>
                        <input v-model="vacantForm.ad_date_source" type="text" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Starting Basic</label>
                        <input v-model.number="vacantForm.starting_basic" type="number" min="0" step="0.01" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Post Count</label>
                        <input v-model.number="vacantForm.post_count" type="number" min="1" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Months</label>
                        <input v-model.number="vacantForm.months" type="number" min="0" max="12" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Special Benefit Total</label>
                        <input v-model.number="vacantForm.special_benefit_total" type="number" min="0" step="0.01" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">House Rent Total</label>
                        <input v-model.number="vacantForm.house_rent_total" type="number" min="0" step="0.01" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                    <div>
                        <label class="block font-medium text-gray-700 mb-1">Medical Total</label>
                        <input v-model.number="vacantForm.medical_total" type="number" min="0" step="0.01" class="w-full rounded border-gray-300 text-xs" />
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t pt-3">
                    <button type="button" @click="showVacantModal = false" class="px-4 py-2 rounded-lg border text-sm text-gray-700 hover:bg-gray-50">Cancel</button>
                    <button type="button" @click="saveVacantPost" :disabled="isSavingVacant" class="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-medium hover:bg-indigo-700 disabled:opacity-50">
                        {{ isSavingVacant ? 'Saving...' : 'Save Post' }}
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
