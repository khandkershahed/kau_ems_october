<script setup>
import { ref, computed } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import { exportBudgetWorkbook } from '@/utils/budgetExcelExport';

const props = defineProps({
    fiscalYear: { type: Object, required: true },
    fiscalYears: { type: Array, default: () => [] },
    availableFiscalYears: { type: Array, default: () => [] },
    lines: { type: Array, default: () => [] },
    topTableSummary: { type: Object, required: true },
    vacantPosts: { type: Array, default: () => [] },
    warningCount: { type: Number, default: 0 },
    summary: { type: Object, required: true },
});

const ALLOWANCE_DEFS = [
    { key: 'charge_allowance', label: 'Charge Allowance (দায়িত্ব ভাতা)', kind: 'monthly' },
    { key: 'conveyance_allowance', label: 'Conveyance Allowance (যাতায়াত ভাতা)', kind: 'monthly' },
    { key: 'education_allowance', label: 'Education Allowance (শিক্ষা সহায়ক ভাতা)', kind: 'monthly' },
    { key: 'hill_allowance', label: 'Hill Allowance (পাহাড়ি ভাতা)', kind: 'monthly' },
    { key: 'house_rent_allowance', label: 'House Rent Allowance (বাড়ি ভাড়া ভাতা)', kind: 'monthly' },
    { key: 'medical_allowance', label: 'Medical Allowance (চিকিৎসা ভাতা)', kind: 'monthly' },
    { key: 'mobile_allowance', label: 'Mobile Allowance (মোবাইল ভাতা)', kind: 'monthly' },
    { key: 'telephone_allowance', label: 'Telephone Allowance (টেলিফোন ভাতা)', kind: 'monthly' },
    { key: 'tiffin_allowance', label: 'Tiffin Allowance (টিফিন ভাতা)', kind: 'monthly' },
    { key: 'washing_allowance', label: 'Washing Allowance (ধোলাই ভাতা)', kind: 'monthly' },
    { key: 'intern_allowance', label: 'Intern Allowance (ইন্টার্ন ভাতা)', kind: 'monthly' },
    { key: 'festival_bonus', label: 'Festival Bonus (উৎসব ভাতা)', kind: 'multiplier' },
    { key: 'recreation_allowance', label: 'Recreation Allowance (শ্রান্তি বিনোদন ভাতা)', kind: 'recreation' },
    { key: 'bangla_new_year_allowance', label: 'Bangla New Year Allowance (বাংলা নববর্ষ ভাতা)', kind: 'percentage' },
    { key: 'others_allowance', label: 'Others Allowance (অন্যান্য ভাতা)', kind: 'monthly' },
];

const fyOptions = computed(() =>
    props.fiscalYears.length > 0 ? props.fiscalYears : props.availableFiscalYears
);

const activeTab = ref('detail'); // 'top' | 'detail' | 'vacant'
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

function fmtMonths(val) {
    const n = Number(val || 0);
    return Number.isInteger(n) ? String(n) : n.toFixed(2).replace(/\.?0+$/, '');
}

function handleFyChange() {
    router.get(route('budget.index'), { fiscal_year: selectedFy.value }, { preserveState: false });
}

function handleRecalculate() {
    if (isRecalculating.value) return;
    isRecalculating.value = true;
    router.post(
        route('budget.recalculate'),
        { fiscal_year: props.fiscalYear.code, reset_overrides: false },
        {
            preserveScroll: true,
            onFinish: () => { isRecalculating.value = false; },
        }
    );
}

const isExporting = ref(false);

async function handleExportExcel(mode = 'unicode') {
    if (isExporting.value) return;
    isExporting.value = true;
    try {
        await exportBudgetWorkbook(
            {
                fiscalYear: props.fiscalYear,
                lines: props.lines,
                vacantPosts: props.vacantPosts,
            },
            { mode }
        );
    } finally {
        isExporting.value = false;
    }
}

// -----------------------------------------------------------------------------
// Full-Screen Excel-Like Sheet View Modal (NO auto-save; explicit batch save)
// -----------------------------------------------------------------------------
const showSheetView = ref(false);
const sheetRows = ref([]);
const sheetDirtyIds = ref(new Set());
const sheetSearch = ref('');
const sheetCategory = ref('');
const sheetSaving = ref(false);
const sheetError = ref('');
const sheetRowErrors = ref({});
const sheetSuccess = ref('');

function cloneLineForSheet(line) {
    const copy = {
        id: line.id,
        employee_code: line.employee_code,
        employee_name: line.employee_name,
        designation_name: line.designation_name,
        category_bucket: line.category_bucket,
        sub_category_bucket: line.sub_category_bucket,
        grade_name: line.grade_name,
        present_post_joining_date: line.present_post_joining_date || line.joining_date || '',
        appointment_type: line.appointment_type || '',
        promotion_count: Number(line.promotion_count || 0),
        upgradation_count: Number(line.upgradation_count || 0),
        annual_basic_total: Number(line.annual_basic_total || 0),
        special_benefit_total: Number(line.special_benefit_total || 0),
        override_note: line.override_note || '',
        _original: line,
    };
    for (const def of ALLOWANCE_DEFS) {
        copy[def.key] = Number(line[def.key] || 0);
    }
    return copy;
}

function openSheetView() {
    sheetRows.value = props.lines.map(cloneLineForSheet);
    sheetDirtyIds.value = new Set();
    sheetRowErrors.value = {};
    sheetError.value = '';
    sheetSuccess.value = '';
    showSheetView.value = true;
}

function markSheetDirty(row) {
    const next = new Set(sheetDirtyIds.value);
    next.add(row.id);
    sheetDirtyIds.value = next;
    sheetSuccess.value = '';
}

function sheetRowAllowancesTotal(row) {
    return ALLOWANCE_DEFS.reduce((acc, def) => acc + Number(row[def.key] || 0), 0);
}

function sheetRowGrandTotal(row) {
    return Number(row.annual_basic_total || 0)
        + Number(row.special_benefit_total || 0)
        + sheetRowAllowancesTotal(row);
}

const filteredSheetRows = computed(() => {
    const q = sheetSearch.value.trim().toLowerCase();
    return sheetRows.value.filter((row) => {
        if (sheetCategory.value && row.category_bucket !== sheetCategory.value) return false;
        if (q) {
            const hay = `${row.employee_code} ${row.employee_name} ${row.designation_name || ''}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });
});

const sheetFooterTotals = computed(() => {
    let basic = 0;
    let sb = 0;
    let allow = 0;
    let grand = 0;
    for (const r of filteredSheetRows.value) {
        const a = sheetRowAllowancesTotal(r);
        basic += Number(r.annual_basic_total || 0);
        sb += Number(r.special_benefit_total || 0);
        allow += a;
        grand += Number(r.annual_basic_total || 0) + Number(r.special_benefit_total || 0) + a;
    }
    return { basic, sb, allow, grand };
});

function discardSheetChanges() {
    sheetRows.value = props.lines.map(cloneLineForSheet);
    sheetDirtyIds.value = new Set();
    sheetRowErrors.value = {};
    sheetError.value = '';
    sheetSuccess.value = '';
}

function openSliceModalFromSheet(row) {
    openEditModal(row._original);
}

async function saveSheetChanges() {
    if (sheetDirtyIds.value.size === 0 || sheetSaving.value) return;
    sheetSaving.value = true;
    sheetError.value = '';
    sheetRowErrors.value = {};
    sheetSuccess.value = '';

    const dirtyRows = sheetRows.value
        .filter((r) => sheetDirtyIds.value.has(r.id))
        .map((r) => {
            const payload = {
                id: r.id,
                present_post_joining_date: r.present_post_joining_date || null,
                appointment_type: r.appointment_type || null,
                promotion_count: Number(r.promotion_count || 0),
                upgradation_count: Number(r.upgradation_count || 0),
                annual_basic_total: Number(r.annual_basic_total || 0),
                special_benefit_total: Number(r.special_benefit_total || 0),
                override_note: r.override_note || null,
            };
            for (const def of ALLOWANCE_DEFS) {
                payload[def.key] = Number(r[def.key] || 0);
            }
            return payload;
        });

    try {
        const { data } = await axios.post(route('budget.lines.bulk-update'), {
            fiscal_year: props.fiscalYear.code,
            lines: dirtyRows,
        });
        sheetDirtyIds.value = new Set();
        sheetSuccess.value = data?.message || `Saved ${dirtyRows.length} row(s).`;
        router.reload({
            only: ['lines', 'topTableSummary', 'summary', 'warningCount'],
            preserveScroll: true,
        });
    } catch (err) {
        sheetError.value = err.response?.data?.message || 'Failed to save changes. Please verify edited cells.';
        if (err.response?.data?.row_errors) {
            sheetRowErrors.value = err.response.data.row_errors;
        }
    } finally {
        sheetSaving.value = false;
    }
}

// -----------------------------------------------------------------------------
// New Fiscal Year Modal (DB-driven)
// -----------------------------------------------------------------------------
const showNewFyModal = ref(false);
const isCreatingFy = ref(false);
const newFyForm = ref({
    code: '2027-28',
    start_date: '2027-07-01',
    end_date: '2028-06-30',
    notes: '',
});

function submitNewFiscalYear() {
    if (isCreatingFy.value) return;
    isCreatingFy.value = true;
    router.post(
        route('budget.fiscal-years.store'),
        newFyForm.value,
        {
            onSuccess: () => { showNewFyModal.value = false; },
            onFinish: () => { isCreatingFy.value = false; },
        }
    );
}

// -----------------------------------------------------------------------------
// Clickable Bilingual Warning Popover
// -----------------------------------------------------------------------------
const activeWarningLine = ref(null);

function normalizeWarnings(list) {
    if (!Array.isArray(list)) return [];
    return list.map((w) => {
        if (w && typeof w === 'object' && 'en' in w) {
            return {
                code: w.code || 'WARNING',
                en: w.en || '',
                bn: w.bn || w.en || '',
                severity: w.severity || 'warning',
            };
        }
        const text = String(w || '');
        return { code: 'WARNING', en: text, bn: text, severity: 'warning' };
    });
}

function openWarningPopover(line) {
    activeWarningLine.value = line;
}

// -----------------------------------------------------------------------------
// Wide Dynamic Edit / Override Modal (max-w-6xl)
// -----------------------------------------------------------------------------
const showEditModal = ref(false);
const editingLine = ref(null);
const editForm = ref({});
const isSavingLine = ref(false);

function buildInitialAllowanceBreakdown(line, def) {
    const existing = line.allowance_overrides_json?.[def.key];
    const currentTotal = Number(line[def.key] || 0);

    if (def.kind === 'monthly') {
        if (existing?.slices && Array.isArray(existing.slices) && existing.slices.length > 0) {
            return {
                kind: 'monthly',
                source: existing.source || '2026-11 Current',
                slices: existing.slices.map((s, idx) => ({
                    label: s.label || `Slice ${idx + 1}`,
                    months: Number(s.months ?? 0),
                    rate: Number(s.rate ?? 0),
                })),
            };
        }
        if (existing && (existing.months !== undefined || existing.monthly_rate !== undefined)) {
            return {
                kind: 'monthly',
                source: existing.source || 'Override',
                slices: [{
                    label: 'Override',
                    months: Number(existing.months ?? 12),
                    rate: Number(existing.monthly_rate ?? (currentTotal / 12)),
                }],
            };
        }
        return {
            kind: 'monthly',
            source: existing?.source || 'Derived (÷ 12)',
            slices: [{
                label: 'Jul–Jun',
                months: 12,
                rate: Math.round((currentTotal / 12) * 100) / 100,
            }],
        };
    }

    if (def.kind === 'multiplier') {
        return {
            kind: 'multiplier',
            count: Number(existing?.count ?? 2),
            base: Number(existing?.base ?? line.june_2026_basic ?? 0),
            source: existing?.source || 'June 2026 Basic × 2',
        };
    }

    if (def.kind === 'percentage') {
        return {
            kind: 'percentage',
            percent: Number(existing?.percent ?? 20),
            base: Number(existing?.base ?? line.june_2026_basic ?? 0),
            source: existing?.source || 'June 2026 Basic × 20%',
        };
    }

    // recreation
    return {
        kind: 'recreation',
        count: Number(existing?.count ?? (currentTotal > 0 ? 1 : 0)),
        base: Number(existing?.base ?? (currentTotal > 0 ? currentTotal : line.basic_slice_1_rate ?? 0)),
        source: existing?.source || '3-yr anniversary',
    };
}

function openEditModal(line) {
    editingLine.value = line;

    const rawBasicSlices = Array.isArray(line.basic_slices_json) && line.basic_slices_json.length > 0
        ? line.basic_slices_json
        : [
            { label: 'Slice 1', months: Number(line.basic_slice_1_months || 0), rate: Number(line.basic_slice_1_rate || 0) },
            { label: 'Slice 2', months: Number(line.basic_slice_2_months || 0), rate: Number(line.basic_slice_2_rate || 0) },
            { label: 'Slice 3', months: Number(line.basic_slice_3_months || 0), rate: Number(line.basic_slice_3_rate || 0) },
        ];

    const rawSbSlices = Array.isArray(line.special_benefit_slices_json) && line.special_benefit_slices_json.length > 0
        ? line.special_benefit_slices_json
        : [{ label: 'Jul–Jun', months: Number(line.special_benefit_months || 0), rate: Number(line.special_benefit_rate || 0) }];

    const allowanceOverrides = {};
    for (const def of ALLOWANCE_DEFS) {
        allowanceOverrides[def.key] = buildInitialAllowanceBreakdown(line, def);
    }

    editForm.value = {
        present_post_joining_date: line.present_post_joining_date || line.joining_date || '',
        appointment_type: line.appointment_type || '',
        promotion_count: Number(line.promotion_count || 0),
        upgradation_count: Number(line.upgradation_count || 0),
        basic_slices: rawBasicSlices.map((s, idx) => ({
            label: s.label || `Slice ${idx + 1}`,
            months: Number(s.months ?? 0),
            rate: Number(s.rate ?? 0),
        })),
        special_benefit_slices: rawSbSlices.map((s, idx) => ({
            label: s.label || `SB Slice ${idx + 1}`,
            months: Number(s.months ?? 0),
            rate: Number(s.rate ?? 0),
        })),
        allowance_overrides: allowanceOverrides,
        override_note: line.override_note || '',
    };
    showEditModal.value = true;
}

function addBasicSlice() {
    const idx = editForm.value.basic_slices.length + 1;
    editForm.value.basic_slices.push({ label: `Custom Slice ${idx}`, months: 0, rate: 0 });
}

function removeBasicSlice(index) {
    if (editForm.value.basic_slices.length <= 1) return;
    editForm.value.basic_slices.splice(index, 1);
}

function addSbSlice() {
    const idx = editForm.value.special_benefit_slices.length + 1;
    editForm.value.special_benefit_slices.push({ label: `SB Slice ${idx}`, months: 0, rate: 0 });
}

function removeSbSlice(index) {
    if (editForm.value.special_benefit_slices.length <= 1) return;
    editForm.value.special_benefit_slices.splice(index, 1);
}

function addAllowanceSlice(key) {
    const entry = editForm.value.allowance_overrides[key];
    if (!entry || entry.kind !== 'monthly') return;
    entry.slices.push({ label: `Slice ${entry.slices.length + 1}`, months: 0, rate: 0 });
}

function removeAllowanceSlice(key, index) {
    const entry = editForm.value.allowance_overrides[key];
    if (!entry || entry.kind !== 'monthly' || entry.slices.length <= 1) return;
    entry.slices.splice(index, 1);
}

const editSliceMonthsTotal = computed(() =>
    (editForm.value.basic_slices || []).reduce((acc, s) => acc + Number(s.months || 0), 0)
);

const editAnnualBasicPreview = computed(() =>
    (editForm.value.basic_slices || []).reduce((acc, s) => acc + (Number(s.months || 0) * Number(s.rate || 0)), 0)
);

const editSbPreview = computed(() =>
    (editForm.value.special_benefit_slices || []).reduce((acc, s) => acc + (Number(s.months || 0) * Number(s.rate || 0)), 0)
);

function allowanceEffectiveValue(key) {
    const entry = editForm.value.allowance_overrides?.[key];
    if (!entry) return 0;
    if (entry.kind === 'monthly') {
        return (entry.slices || []).reduce((acc, s) => acc + (Number(s.months || 0) * Number(s.rate || 0)), 0);
    }
    if (entry.kind === 'multiplier' || entry.kind === 'recreation') {
        return Number(entry.count || 0) * Number(entry.base || 0);
    }
    if (entry.kind === 'percentage') {
        return Number(entry.base || 0) * (Number(entry.percent || 0) / 100);
    }
    return 0;
}

const editAllowancesPreview = computed(() =>
    ALLOWANCE_DEFS.reduce((acc, def) => acc + allowanceEffectiveValue(def.key), 0)
);

const editGrandPreview = computed(() =>
    editAnnualBasicPreview.value + editSbPreview.value + editAllowancesPreview.value
);

const editingWarnings = computed(() => normalizeWarnings(editingLine.value?.warnings_json));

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
        fiscal_year: props.fiscalYear.code,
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
    <Head :title="`FY ${fiscalYear.code} Revised Budget`" />

    <AuthenticatedLayout>
        <div class="mx-auto w-full max-w-[1600px] space-y-4 px-3 py-5 sm:px-6 lg:px-8">
            <!-- Header matching Salary Estimations Workspace -->
            <header class="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white px-5 py-4 shadow-sm lg:flex-row lg:items-center lg:justify-between">
                <div>
                    <h1 class="text-xl font-bold tracking-tight text-slate-900">
                        FY {{ fiscalYear.code }} Revised Budget
                    </h1>
                    <p class="mt-0.5 text-xs text-slate-500">
                        Fiscal Period: {{ fiscalYear.start_date }} to {{ fiscalYear.end_date }} · Existing Active Staff (ছক-০৩ / ছক-৩.১) &amp; Vacant Posts (ছক-৩.২)
                    </p>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <div class="flex items-center gap-1.5 rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1">
                        <span class="text-xs font-semibold text-slate-600">FY:</span>
                        <select
                            v-model="selectedFy"
                            @change="handleFyChange"
                            class="rounded-md border-slate-300 bg-white py-1 pl-2 pr-7 text-xs font-semibold text-slate-800 focus:border-indigo-500 focus:ring-indigo-500"
                        >
                            <option v-for="fy in fyOptions" :key="fy.id" :value="fy.code">
                                {{ fy.code }} ({{ fy.status }})
                            </option>
                        </select>
                        <button
                            type="button"
                            @click="showNewFyModal = true"
                            class="rounded-md border border-slate-300 bg-white px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100"
                            title="Create a new draft Fiscal Year"
                        >
                            + New FY
                        </button>
                    </div>

                    <button
                        type="button"
                        @click="handleRecalculate"
                        :disabled="isRecalculating"
                        class="inline-flex items-center rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white shadow-sm hover:bg-indigo-700 disabled:opacity-50"
                    >
                        {{ isRecalculating ? 'Recalculating...' : 'Recalculate Budget' }}
                    </button>

                    <button
                        type="button"
                        @click="openSheetView"
                        class="inline-flex items-center rounded-lg border border-slate-300 bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white shadow-sm hover:bg-slate-800"
                    >
                        Sheet View
                    </button>

                    <button
                        type="button"
                        @click="handleExportExcel('unicode')"
                        :disabled="isExporting"
                        class="inline-flex items-center rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white shadow-sm hover:bg-emerald-700 disabled:opacity-50"
                    >
                        Excel (Unicode + EN)
                    </button>

                    <button
                        type="button"
                        @click="handleExportExcel('bijoy')"
                        :disabled="isExporting"
                        class="inline-flex items-center rounded-lg bg-teal-700 px-3 py-2 text-xs font-semibold text-white shadow-sm hover:bg-teal-800 disabled:opacity-50"
                    >
                        Excel (Pure Bijoy)
                    </button>
                </div>
            </header>

            <!-- 4 KPI Cards (matching Workspace.vue) -->
            <section class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Revised budget summary">
                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3.5 shadow-sm">
                    <div class="text-xs font-medium text-slate-500">Existing Active Staff</div>
                    <div class="mt-1 flex items-baseline justify-between">
                        <span class="text-2xl font-bold text-slate-900">{{ summary.total_employees }}</span>
                        <button
                            v-if="warningCount > 0"
                            type="button"
                            @click="activeTab = 'detail'; warningsOnly = true"
                            class="rounded-full bg-amber-50 px-2.5 py-0.5 text-xs font-semibold text-amber-700 hover:bg-amber-100"
                        >
                            ⚠ {{ warningCount }} Warning(s)
                        </button>
                        <span v-else class="rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-semibold text-emerald-700">Clean</span>
                    </div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3.5 shadow-sm">
                    <div class="text-xs font-medium text-slate-500">Annual Basic Pay (Col O)</div>
                    <div class="mt-1 font-mono text-2xl font-bold text-slate-900">৳{{ fmt(summary.annual_basic) }}</div>
                </div>

                <div class="rounded-xl border border-slate-200 bg-white px-4 py-3.5 shadow-sm">
                    <div class="text-xs font-medium text-slate-500">Total Allowances (Col AF)</div>
                    <div class="mt-1 font-mono text-2xl font-bold text-indigo-700">৳{{ fmt(summary.total_allowances) }}</div>
                </div>

                <div class="rounded-xl border border-emerald-200 bg-emerald-50/70 px-4 py-3.5 shadow-sm">
                    <div class="text-xs font-semibold text-emerald-800">Grand Total (Col AG)</div>
                    <div class="mt-1 font-mono text-2xl font-extrabold text-emerald-900">৳{{ fmt(summary.grand_total) }}</div>
                </div>
            </section>

            <!-- Main Tabbed Panel -->
            <section class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
                <div class="flex flex-wrap gap-1 border-b border-slate-200 bg-slate-50/70 px-4 pt-2">
                    <button
                        type="button"
                        @click="activeTab = 'top'"
                        :class="['rounded-t-lg px-4 py-2.5 text-xs font-semibold transition', activeTab === 'top' ? 'border border-b-0 border-slate-200 bg-white text-indigo-700' : 'text-slate-600 hover:text-slate-900']"
                    >
                        Top Table (ছক-০৩)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'detail'"
                        :class="['rounded-t-lg px-4 py-2.5 text-xs font-semibold transition', activeTab === 'detail' ? 'border border-b-0 border-slate-200 bg-white text-indigo-700' : 'text-slate-600 hover:text-slate-900']"
                    >
                        Existing Staff Detail (ছক-৩.১)
                    </button>
                    <button
                        type="button"
                        @click="activeTab = 'vacant'"
                        :class="['rounded-t-lg px-4 py-2.5 text-xs font-semibold transition', activeTab === 'vacant' ? 'border border-b-0 border-slate-200 bg-white text-indigo-700' : 'text-slate-600 hover:text-slate-900']"
                    >
                        Vacant / Proposed Posts (ছক-৩.২)
                        <span class="ml-1.5 rounded-full bg-slate-200 px-1.5 py-0.5 text-[11px] font-bold text-slate-700">{{ vacantPosts.length }}</span>
                    </button>
                </div>

                <!-- Tab 1: Top Table (ছক-০৩) -->
                <div v-if="activeTab === 'top'" class="overflow-x-auto p-4">
                    <div class="mb-3 rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                        Strictly existing active staff summary. Vacant / proposed posts (ছক-৩.২) are excluded from Top Table totals.
                    </div>
                    <table class="min-w-full divide-y divide-slate-200 text-xs">
                        <thead class="bg-slate-50 text-slate-700">
                            <tr>
                                <th class="px-4 py-2.5 text-left font-semibold">Category / শ্রেণি</th>
                                <th class="px-4 py-2.5 text-left font-semibold">Sub-Category</th>
                                <th class="px-4 py-2.5 text-right font-semibold">Staff</th>
                                <th class="px-4 py-2.5 text-right font-semibold">Annual Basic (O)</th>
                                <th class="px-4 py-2.5 text-right font-semibold">Special Benefit (P)</th>
                                <th class="px-4 py-2.5 text-right font-semibold">Total Allowances (AF)</th>
                                <th class="px-4 py-2.5 text-right font-semibold">Grand Total (AG)</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100">
                            <template v-for="group in topTableSummary.groups" :key="group.category">
                                <tr v-for="row in group.rows" :key="`${group.category}-${row.sub_category}`" class="hover:bg-slate-50">
                                    <td class="px-4 py-2 font-medium text-slate-900">{{ group.category }}</td>
                                    <td class="px-4 py-2 text-slate-700">{{ row.sub_category }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ row.count }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(row.annual_basic) }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(row.special_benefit) }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(row.total_allowances) }}</td>
                                    <td class="px-4 py-2 text-right font-mono font-semibold tabular-nums">{{ fmt(row.grand_total) }}</td>
                                </tr>
                                <tr class="bg-indigo-50/50 font-semibold text-indigo-900">
                                    <td class="px-4 py-2" colspan="2">Subtotal — {{ group.category }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ group.subtotal.count }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(group.subtotal.annual_basic) }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(group.subtotal.special_benefit) }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(group.subtotal.total_allowances) }}</td>
                                    <td class="px-4 py-2 text-right font-mono tabular-nums">{{ fmt(group.subtotal.grand_total) }}</td>
                                </tr>
                            </template>
                            <tr class="bg-slate-900 font-bold text-white">
                                <td class="px-4 py-3" colspan="2">GRAND TOTAL (Existing Staff Only)</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ topTableSummary.grand_total.count }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ fmt(topTableSummary.grand_total.annual_basic) }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ fmt(topTableSummary.grand_total.special_benefit) }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ fmt(topTableSummary.grand_total.total_allowances) }}</td>
                                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ fmt(topTableSummary.grand_total.grand_total) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Tab 2: Existing Staff Detail (ছক-৩.১) -->
                <div v-if="activeTab === 'detail'" class="space-y-3 p-4">
                    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-slate-50/70 p-3">
                        <input
                            v-model="searchQuery"
                            type="text"
                            placeholder="Search name, ID, designation, dept..."
                            class="w-64 rounded-lg border-slate-300 bg-white text-xs focus:border-indigo-500 focus:ring-indigo-500"
                        />
                        <select v-model="filterCategory" class="rounded-lg border-slate-300 bg-white text-xs">
                            <option value="">All Categories</option>
                            <option value="Teacher">Teacher</option>
                            <option value="Officer">Officer</option>
                            <option value="Class 3">Class 3</option>
                            <option value="Class 4">Class 4</option>
                        </select>
                        <select v-model="filterGrade" class="rounded-lg border-slate-300 bg-white text-xs">
                            <option value="">All Grades</option>
                            <option v-for="g in uniqueGrades" :key="g" :value="g">{{ g }}</option>
                        </select>
                        <select v-model="filterJobStatus" class="rounded-lg border-slate-300 bg-white text-xs">
                            <option value="">All Job Statuses</option>
                            <option v-for="s in uniqueJobStatuses" :key="s" :value="s">{{ s }}</option>
                        </select>
                        <button
                            type="button"
                            @click="warningsOnly = !warningsOnly"
                            :class="['rounded-full border px-3 py-1 text-xs font-medium transition', warningsOnly ? 'border-amber-400 bg-amber-100 text-amber-900' : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-100']"
                        >
                            ⚠ Warnings Only
                        </button>
                        <button
                            type="button"
                            @click="overriddenOnly = !overriddenOnly"
                            :class="['rounded-full border px-3 py-1 text-xs font-medium transition', overriddenOnly ? 'border-indigo-400 bg-indigo-100 text-indigo-900' : 'border-slate-300 bg-white text-slate-600 hover:bg-slate-100']"
                        >
                            Overridden Only
                        </button>
                        <span class="ml-auto text-xs font-medium text-slate-500">
                            Showing {{ filteredLines.length }} of {{ lines.length }}
                        </span>
                    </div>

                    <div class="overflow-x-auto rounded-lg border border-slate-200">
                        <table class="min-w-full divide-y divide-slate-200 text-xs">
                            <thead class="bg-slate-50 text-slate-700">
                                <tr>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left font-semibold">Code</th>
                                    <th class="min-w-[220px] px-3 py-2.5 text-left font-semibold">Employee</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left font-semibold">Category / Grade</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-left font-semibold">Job Status</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-semibold">Basic (O)</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-semibold">SB (P)</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-semibold">Allowances (AF)</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-semibold">Grand Total (AG)</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-center font-semibold">Flags</th>
                                    <th class="whitespace-nowrap px-3 py-2.5 text-right font-semibold">Action</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="line in filteredLines" :key="line.id" class="hover:bg-slate-50">
                                    <td class="whitespace-nowrap px-3 py-2 font-mono text-slate-700">{{ line.employee_code }}</td>
                                    <td class="px-3 py-2">
                                        <div class="font-semibold text-slate-900">{{ line.employee_name }}</div>
                                        <div class="text-[11px] text-slate-500">{{ line.designation_name }} · {{ line.department_name || '—' }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2">
                                        <div class="font-medium text-slate-800">{{ line.category_bucket }} / {{ line.sub_category_bucket }}</div>
                                        <div class="text-[11px] text-slate-500">{{ line.grade_name }}</div>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2">
                                        <span class="rounded-full bg-slate-100 px-2 py-0.5 text-[11px] font-medium text-slate-700">
                                            {{ line.job_status || 'permanent' }}
                                        </span>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ fmt(line.annual_basic_total) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ fmt(line.special_benefit_total) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ fmt(line.total_allowances) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right font-mono font-bold tabular-nums text-slate-900">{{ fmt(line.grand_total) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-center space-x-1">
                                        <span v-if="line.is_overridden" class="inline-flex rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-800">
                                            Overridden
                                        </span>
                                        <button
                                            v-if="line.warnings_json?.length"
                                            type="button"
                                            @click="openWarningPopover(line)"
                                            class="inline-flex items-center rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800 hover:bg-amber-200"
                                            title="Click to view English & Bangla warning details"
                                        >
                                            ⚠ {{ line.warnings_json.length }}
                                        </button>
                                    </td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right">
                                        <button
                                            type="button"
                                            @click="openEditModal(line)"
                                            class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-[11px] font-semibold text-indigo-700 hover:bg-indigo-100"
                                        >
                                            Edit / Override
                                        </button>
                                    </td>
                                </tr>
                                <tr v-if="filteredLines.length === 0">
                                    <td colspan="10" class="px-4 py-10 text-center text-slate-500">
                                        No budget lines match the current filter. Click <strong>Recalculate Budget</strong> to generate lines.
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Tab 3: Vacant / Proposed Posts (ছক-৩.২) -->
                <div v-if="activeTab === 'vacant'" class="space-y-3 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="text-xs text-slate-600">
                            Proposed / Vacant Posts total: <span class="font-mono font-bold text-slate-900">৳{{ fmt(vacantGrandTotal) }}</span> (kept separate from Top Table)
                        </div>
                        <button
                            type="button"
                            @click="openNewVacantModal"
                            class="rounded-lg bg-indigo-600 px-3.5 py-2 text-xs font-semibold text-white hover:bg-indigo-700"
                        >
                            + Add Vacant Post
                        </button>
                    </div>
                    <div class="overflow-x-auto rounded-lg border border-slate-200">
                        <table class="min-w-full divide-y divide-slate-200 text-xs">
                            <thead class="bg-slate-50 text-slate-700">
                                <tr>
                                    <th class="px-3 py-2.5 text-left font-semibold">Category</th>
                                    <th class="px-3 py-2.5 text-left font-semibold">Designation / Grade</th>
                                    <th class="px-3 py-2.5 text-left font-semibold">Memo / Source</th>
                                    <th class="px-3 py-2.5 text-right font-semibold">Posts</th>
                                    <th class="px-3 py-2.5 text-right font-semibold">Starting Basic</th>
                                    <th class="px-3 py-2.5 text-right font-semibold">Annual Basic</th>
                                    <th class="px-3 py-2.5 text-right font-semibold">Grand Total</th>
                                    <th class="px-3 py-2.5 text-right font-semibold">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-100">
                                <tr v-for="post in vacantPosts" :key="post.id" class="hover:bg-slate-50">
                                    <td class="px-3 py-2">{{ post.category }} / {{ post.sub_category }}</td>
                                    <td class="px-3 py-2">
                                        <div class="font-semibold text-slate-900">{{ post.designation }}</div>
                                        <div class="text-[11px] text-slate-500">Grade {{ post.grade_number }}</div>
                                    </td>
                                    <td class="px-3 py-2">
                                        <div>{{ post.memo_no || '—' }}</div>
                                        <div class="text-[11px] text-slate-500">{{ post.ad_date_source || '' }}</div>
                                    </td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ post.post_count }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ fmt(post.starting_basic) }}</td>
                                    <td class="px-3 py-2 text-right font-mono tabular-nums">{{ fmt(post.annual_basic_total) }}</td>
                                    <td class="px-3 py-2 text-right font-mono font-bold tabular-nums">{{ fmt(post.grand_total) }}</td>
                                    <td class="whitespace-nowrap px-3 py-2 text-right space-x-2">
                                        <button type="button" @click="openEditVacantModal(post)" class="font-medium text-indigo-600 hover:underline">Edit</button>
                                        <button type="button" @click="deleteVacantPost(post)" class="font-medium text-rose-600 hover:underline">Delete</button>
                                    </td>
                                </tr>
                                <tr v-if="vacantPosts.length === 0">
                                    <td colspan="8" class="px-4 py-10 text-center text-slate-500">No vacant / proposed posts added yet.</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>
        </div>

        <!-- Full-Screen Excel-Like Sheet View Modal (Explicit Manual Save Only) -->
        <div v-if="showSheetView" class="fixed inset-0 z-50 flex flex-col bg-white">
            <!-- Top Bar -->
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 bg-slate-900 px-4 py-3 text-white">
                <div class="flex flex-wrap items-center gap-3">
                    <div>
                        <h2 class="text-sm font-bold">Excel-Like Sheet View — FY {{ fiscalYear.code }} (ছক-৩.১)</h2>
                        <p class="text-[11px] text-slate-300">Manual batch save only (no auto-save). Edit cells inline, then click Save Changes.</p>
                    </div>
                    <span
                        v-if="sheetDirtyIds.size > 0"
                        class="rounded-full bg-amber-400 px-2.5 py-0.5 text-xs font-bold text-slate-900"
                    >
                        Unsaved Changes: {{ sheetDirtyIds.size }} row(s)
                    </span>
                    <span v-else class="rounded-full bg-emerald-500/20 px-2.5 py-0.5 text-xs font-medium text-emerald-200">
                        All Saved
                    </span>
                </div>

                <div class="flex flex-wrap items-center gap-2">
                    <input
                        v-model="sheetSearch"
                        type="text"
                        placeholder="Search code/name..."
                        class="w-44 rounded-md border-slate-600 bg-slate-800 px-2.5 py-1 text-xs text-white placeholder-slate-400"
                    />
                    <select
                        v-model="sheetCategory"
                        class="rounded-md border-slate-600 bg-slate-800 py-1 pl-2 pr-7 text-xs text-white"
                    >
                        <option value="">All Categories</option>
                        <option value="Teacher">Teacher</option>
                        <option value="Officer">Officer</option>
                        <option value="Class 3">Class 3</option>
                        <option value="Class 4">Class 4</option>
                    </select>
                    <button
                        type="button"
                        @click="discardSheetChanges"
                        :disabled="sheetDirtyIds.size === 0 || sheetSaving"
                        class="rounded-md border border-slate-500 px-3 py-1.5 text-xs font-medium text-slate-200 hover:bg-slate-800 disabled:opacity-40"
                    >
                        Discard
                    </button>
                    <button
                        type="button"
                        @click="saveSheetChanges"
                        :disabled="sheetDirtyIds.size === 0 || sheetSaving"
                        class="rounded-md bg-emerald-500 px-3.5 py-1.5 text-xs font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-40"
                    >
                        {{ sheetSaving ? 'Saving...' : `Save Changes (${sheetDirtyIds.size})` }}
                    </button>
                    <button
                        type="button"
                        @click="showSheetView = false"
                        class="rounded-md border border-slate-500 px-3 py-1.5 text-xs font-medium text-white hover:bg-slate-800"
                    >
                        Close
                    </button>
                </div>
            </div>

            <!-- Feedback Banners -->
            <div v-if="sheetError" class="border-b border-rose-200 bg-rose-50 px-4 py-2 text-xs font-medium text-rose-800">
                {{ sheetError }}
            </div>
            <div v-if="sheetSuccess" class="border-b border-emerald-200 bg-emerald-50 px-4 py-2 text-xs font-medium text-emerald-800">
                {{ sheetSuccess }}
            </div>

            <!-- Scrollable Spreadsheet Grid -->
            <div class="flex-1 overflow-auto">
                <table class="min-w-max border-collapse text-[11px]">
                    <thead class="sticky top-0 z-20 bg-slate-100 text-slate-800 shadow-sm">
                        <tr>
                            <th class="sticky left-0 z-30 w-24 border border-slate-300 bg-slate-200 px-2 py-2 text-left font-bold">Code</th>
                            <th class="sticky left-24 z-30 w-52 border border-slate-300 bg-slate-200 px-2 py-2 text-left font-bold">Employee Name</th>
                            <th class="border border-slate-300 px-2 py-2 font-semibold">Joining (I)</th>
                            <th class="border border-slate-300 px-2 py-2 font-semibold">Type (J)</th>
                            <th class="border border-slate-300 px-2 py-2 font-semibold">Promo (K)</th>
                            <th class="border border-slate-300 px-2 py-2 font-semibold">Upgrad (L)</th>
                            <th class="border border-slate-300 bg-indigo-50 px-2 py-2 font-bold">Basic (O)</th>
                            <th class="border border-slate-300 bg-indigo-50 px-2 py-2 font-bold">SB (P)</th>
                            <th v-for="def in ALLOWANCE_DEFS" :key="def.key" class="border border-slate-300 px-2 py-2 font-semibold">
                                {{ def.label.split(' (')[0] }}
                            </th>
                            <th class="border border-slate-300 bg-emerald-50 px-2 py-2 font-bold text-emerald-900">Total Allow (AF)</th>
                            <th class="border border-slate-300 bg-emerald-100 px-2 py-2 font-bold text-emerald-950">Grand Total (AG)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in filteredSheetRows"
                            :key="row.id"
                            :class="[
                                sheetRowErrors[row.id] ? 'bg-rose-50' : sheetDirtyIds.has(row.id) ? 'bg-amber-50' : 'bg-white hover:bg-slate-50',
                            ]"
                        >
                            <td class="sticky left-0 z-10 border border-slate-200 bg-inherit px-2 py-1 font-mono font-medium text-slate-800">
                                {{ row.employee_code }}
                            </td>
                            <td class="sticky left-24 z-10 border border-slate-200 bg-inherit px-2 py-1">
                                <div class="truncate font-semibold text-slate-900" :title="row.employee_name">{{ row.employee_name }}</div>
                                <div v-if="sheetRowErrors[row.id]" class="text-[10px] font-medium text-rose-700">
                                    {{ sheetRowErrors[row.id].join(' ') }}
                                </div>
                            </td>
                            <td class="border border-slate-200 p-0.5">
                                <input type="date" v-model="row.present_post_joining_date" @input="markSheetDirty(row)" class="w-28 border-0 bg-transparent px-1 py-0.5 text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td class="border border-slate-200 p-0.5">
                                <input type="text" v-model="row.appointment_type" @input="markSheetDirty(row)" class="w-24 border-0 bg-transparent px-1 py-0.5 text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td class="border border-slate-200 p-0.5">
                                <input type="number" min="0" v-model.number="row.promotion_count" @input="markSheetDirty(row)" class="w-12 border-0 bg-transparent px-1 py-0.5 text-right font-mono text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td class="border border-slate-200 p-0.5">
                                <input type="number" min="0" v-model.number="row.upgradation_count" @input="markSheetDirty(row)" class="w-12 border-0 bg-transparent px-1 py-0.5 text-right font-mono text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td class="border border-slate-200 bg-indigo-50/30 p-0.5">
                                <div class="flex items-center">
                                    <input type="number" min="0" step="0.01" v-model.number="row.annual_basic_total" @input="markSheetDirty(row)" class="w-24 border-0 bg-transparent px-1 py-0.5 text-right font-mono text-[11px] font-semibold focus:ring-1 focus:ring-indigo-500" />
                                    <button type="button" @click="openSliceModalFromSheet(row)" class="px-1 text-[10px] text-indigo-600 hover:underline" title="Edit N-slices">⋮</button>
                                </div>
                            </td>
                            <td class="border border-slate-200 bg-indigo-50/30 p-0.5">
                                <input type="number" min="0" step="0.01" v-model.number="row.special_benefit_total" @input="markSheetDirty(row)" class="w-20 border-0 bg-transparent px-1 py-0.5 text-right font-mono text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td v-for="def in ALLOWANCE_DEFS" :key="def.key" class="border border-slate-200 p-0.5">
                                <input type="number" min="0" step="0.01" v-model.number="row[def.key]" @input="markSheetDirty(row)" class="w-20 border-0 bg-transparent px-1 py-0.5 text-right font-mono text-[11px] focus:ring-1 focus:ring-indigo-500" />
                            </td>
                            <td class="border border-slate-200 bg-emerald-50/50 px-2 py-1 text-right font-mono font-semibold text-emerald-900">
                                {{ fmt(sheetRowAllowancesTotal(row)) }}
                            </td>
                            <td class="border border-slate-200 bg-emerald-100/60 px-2 py-1 text-right font-mono font-bold text-emerald-950">
                                {{ fmt(sheetRowGrandTotal(row)) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <!-- Sticky Grand Total Footer -->
            <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-300 bg-slate-900 px-4 py-2.5 text-xs text-white">
                <span>Showing <strong>{{ filteredSheetRows.length }}</strong> row(s)</span>
                <div class="flex flex-wrap items-center gap-5 font-mono">
                    <span>Basic (O): <strong>৳{{ fmt(sheetFooterTotals.basic) }}</strong></span>
                    <span>SB (P): <strong>৳{{ fmt(sheetFooterTotals.sb) }}</strong></span>
                    <span>Allowances (AF): <strong>৳{{ fmt(sheetFooterTotals.allow) }}</strong></span>
                    <span class="text-sm text-emerald-300">Grand Total (AG): <strong>৳{{ fmt(sheetFooterTotals.grand) }}</strong></span>
                </div>
            </div>
        </div>

        <!-- Bilingual Warning Details Popover Modal -->
        <div v-if="activeWarningLine" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4" @click.self="activeWarningLine = null">
            <div class="w-full max-w-xl rounded-xl border border-amber-200 bg-white shadow-2xl">
                <div class="flex items-start justify-between border-b border-amber-100 bg-amber-50 px-5 py-3.5 rounded-t-xl">
                    <div>
                        <h3 class="text-sm font-bold text-amber-900">
                            ⚠ Audit Warnings — {{ activeWarningLine.employee_name }} ({{ activeWarningLine.employee_code }})
                        </h3>
                        <p class="text-[11px] text-amber-800">সতর্কবার্তার বিস্তারিত (English ও বাংলা)</p>
                    </div>
                    <button type="button" @click="activeWarningLine = null" class="text-xl leading-none text-amber-700 hover:text-amber-900">&times;</button>
                </div>
                <div class="max-h-[60vh] space-y-2.5 overflow-y-auto p-5">
                    <div
                        v-for="(w, idx) in normalizeWarnings(activeWarningLine.warnings_json)"
                        :key="idx"
                        :class="['rounded-lg border p-3 text-xs', w.severity === 'error' ? 'border-rose-200 bg-rose-50' : 'border-amber-200 bg-amber-50/70']"
                    >
                        <div class="mb-1 flex items-center gap-2">
                            <span :class="['rounded px-1.5 py-0.5 font-mono text-[10px] font-bold', w.severity === 'error' ? 'bg-rose-200 text-rose-900' : 'bg-amber-200 text-amber-900']">
                                {{ w.code }}
                            </span>
                        </div>
                        <div class="font-medium text-slate-900">{{ w.en }}</div>
                        <div class="mt-1 text-slate-700">{{ w.bn }}</div>
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t px-5 py-3">
                    <button
                        type="button"
                        @click="openEditModal(activeWarningLine); activeWarningLine = null"
                        class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700"
                    >
                        Open Edit / Override
                    </button>
                    <button type="button" @click="activeWarningLine = null" class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                        Close
                    </button>
                </div>
            </div>
        </div>

        <!-- Wide Dynamic Edit / Override Modal (max-w-6xl) -->
        <div v-if="showEditModal && editingLine" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4">
            <div class="max-h-[92vh] w-full max-w-6xl overflow-y-auto rounded-xl bg-white shadow-2xl">
                <div class="sticky top-0 z-10 flex items-start justify-between border-b border-slate-200 bg-white px-6 py-4">
                    <div>
                        <h2 class="text-lg font-bold text-slate-900">Edit / Override Budget Line — FY {{ fiscalYear.code }}</h2>
                        <p class="text-xs text-slate-500">
                            {{ editingLine.employee_code }} · {{ editingLine.employee_name }} · {{ editingLine.designation_name }} · {{ editingLine.grade_name }}
                        </p>
                    </div>
                    <button type="button" @click="showEditModal = false" class="text-2xl leading-none text-slate-400 hover:text-slate-700">&times;</button>
                </div>

                <div class="space-y-5 p-6">
                    <!-- Prominent EN + BN Warning Banner -->
                    <div v-if="editingWarnings.length > 0" class="rounded-lg border border-amber-300 bg-amber-50 p-3.5">
                        <div class="mb-2 text-xs font-bold text-amber-900">
                            ⚠ {{ editingWarnings.length }} Data / Calculation Warning(s) (সতর্কবার্তা):
                        </div>
                        <div class="space-y-1.5">
                            <div v-for="(w, idx) in editingWarnings" :key="idx" class="rounded border border-amber-200 bg-white px-3 py-2 text-xs">
                                <span class="mr-2 rounded bg-amber-100 px-1.5 py-0.5 font-mono text-[10px] font-bold text-amber-900">{{ w.code }}</span>
                                <span class="font-medium text-slate-900">{{ w.en }}</span>
                                <div class="mt-0.5 text-slate-600">{{ w.bn }}</div>
                            </div>
                        </div>
                    </div>

                    <!-- Cols I-L -->
                    <div class="grid grid-cols-2 gap-3 rounded-lg border border-slate-200 bg-slate-50 p-4 text-xs sm:grid-cols-4">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Present Post Joining (Col I)</label>
                            <input type="date" v-model="editForm.present_post_joining_date" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Appointment Type (Col J)</label>
                            <input type="text" v-model="editForm.appointment_type" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Promotions (Col K)</label>
                            <input type="number" min="0" v-model.number="editForm.promotion_count" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Upgradations (Col L)</label>
                            <input type="number" min="0" v-model.number="editForm.upgradation_count" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                    </div>

                    <!-- Dynamic Basic Pay Slices (N slices, decimal months) -->
                    <div class="space-y-3 rounded-lg border border-slate-200 bg-slate-50/60 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 class="text-sm font-bold text-slate-900">Dynamic Basic Pay Slices (Col O — মূল বেতন)</h3>
                                <p class="text-[11px] text-slate-500">Add as many slices as needed (supports decimal months like 5.5).</p>
                            </div>
                            <div class="flex items-center gap-3">
                                <span
                                    :class="['rounded-full px-2.5 py-0.5 text-xs font-bold', Math.abs(editSliceMonthsTotal - 12) < 0.001 ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800']"
                                >
                                    Months Sum: {{ fmtMonths(editSliceMonthsTotal) }} / 12
                                </span>
                                <span class="font-mono text-sm font-bold text-slate-900">৳{{ fmt(editAnnualBasicPreview) }}</span>
                                <button
                                    type="button"
                                    @click="addBasicSlice"
                                    class="rounded-md bg-indigo-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-indigo-700"
                                >
                                    + Add Slice
                                </button>
                            </div>
                        </div>

                        <div class="space-y-2">
                            <div
                                v-for="(slice, idx) in editForm.basic_slices"
                                :key="idx"
                                class="grid grid-cols-12 items-center gap-2 rounded-md border border-slate-200 bg-white px-3 py-2 text-xs"
                            >
                                <input v-model="slice.label" type="text" placeholder="Label (e.g. Jul–Dec 2026)" class="col-span-4 rounded border-slate-300 text-xs" />
                                <input v-model.number="slice.months" type="number" min="0" step="0.5" placeholder="Months" class="col-span-2 rounded border-slate-300 text-xs font-mono" />
                                <span class="col-span-1 text-center text-slate-400">×</span>
                                <input v-model.number="slice.rate" type="number" min="0" step="0.01" placeholder="Monthly Rate" class="col-span-2 rounded border-slate-300 text-xs font-mono" />
                                <div class="col-span-2 text-right font-mono font-semibold text-slate-800">
                                    ৳{{ fmt(Number(slice.months || 0) * Number(slice.rate || 0)) }}
                                </div>
                                <div class="col-span-1 text-right">
                                    <button
                                        v-if="editForm.basic_slices.length > 1"
                                        type="button"
                                        @click="removeBasicSlice(idx)"
                                        class="rounded px-2 py-1 text-rose-600 hover:bg-rose-50"
                                        title="Remove slice"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Dynamic Special Benefit Slices (Col P) -->
                    <div class="space-y-3 rounded-lg border border-slate-200 bg-slate-50/60 p-4">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h3 class="text-sm font-bold text-slate-900">Special Benefit Slices (Col P — বিশেষ সুবিধা)</h3>
                            <div class="flex items-center gap-3">
                                <span class="font-mono text-sm font-bold text-slate-900">৳{{ fmt(editSbPreview) }}</span>
                                <button
                                    type="button"
                                    @click="addSbSlice"
                                    class="rounded-md bg-slate-700 px-2.5 py-1 text-xs font-semibold text-white hover:bg-slate-800"
                                >
                                    + Add Slice
                                </button>
                            </div>
                        </div>

                        <div class="space-y-2">
                            <div
                                v-for="(slice, idx) in editForm.special_benefit_slices"
                                :key="idx"
                                class="grid grid-cols-12 items-center gap-2 rounded-md border border-slate-200 bg-white px-3 py-2 text-xs"
                            >
                                <input v-model="slice.label" type="text" placeholder="Label" class="col-span-4 rounded border-slate-300 text-xs" />
                                <input v-model.number="slice.months" type="number" min="0" step="0.5" class="col-span-2 rounded border-slate-300 text-xs font-mono" />
                                <span class="col-span-1 text-center text-slate-400">×</span>
                                <input v-model.number="slice.rate" type="number" min="0" step="0.01" class="col-span-2 rounded border-slate-300 text-xs font-mono" />
                                <div class="col-span-2 text-right font-mono font-semibold text-slate-800">
                                    ৳{{ fmt(Number(slice.months || 0) * Number(slice.rate || 0)) }}
                                </div>
                                <div class="col-span-1 text-right">
                                    <button
                                        v-if="editForm.special_benefit_slices.length > 1"
                                        type="button"
                                        @click="removeSbSlice(idx)"
                                        class="rounded px-2 py-1 text-rose-600 hover:bg-rose-50"
                                    >
                                        ✕
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 1-Column Structured Allowances Table (no truncation) -->
                    <div class="space-y-2">
                        <div class="flex items-center justify-between">
                            <h3 class="text-sm font-bold text-slate-900">All 15 Allowances (Col AF — মোট ভাতা)</h3>
                            <span class="font-mono text-sm font-bold text-indigo-700">Total AF: ৳{{ fmt(editAllowancesPreview) }}</span>
                        </div>

                        <div class="overflow-x-auto rounded-lg border border-slate-200">
                            <table class="min-w-full divide-y divide-slate-200 text-xs">
                                <thead class="bg-slate-50 text-slate-700">
                                    <tr>
                                        <th class="w-72 px-3 py-2 text-left font-semibold">Allowance Component</th>
                                        <th class="px-3 py-2 text-left font-semibold">Calculation Breakdown (Pre-filled)</th>
                                        <th class="w-40 px-3 py-2 text-left font-semibold">Source</th>
                                        <th class="w-36 px-3 py-2 text-right font-semibold">Annual Total</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    <tr v-for="def in ALLOWANCE_DEFS" :key="def.key" class="align-top hover:bg-slate-50/70">
                                        <td class="px-3 py-2.5 font-medium text-slate-900">{{ def.label }}</td>
                                        <td class="px-3 py-2">
                                            <!-- Monthly Allowances (N slices) -->
                                            <div v-if="def.kind === 'monthly'" class="space-y-1.5">
                                                <div
                                                    v-for="(sl, sIdx) in editForm.allowance_overrides[def.key].slices"
                                                    :key="sIdx"
                                                    class="flex flex-wrap items-center gap-1.5"
                                                >
                                                    <input v-model="sl.label" type="text" placeholder="Label" class="w-28 rounded border-slate-300 text-xs" />
                                                    <input v-model.number="sl.months" type="number" min="0" step="0.5" placeholder="Mos" class="w-16 rounded border-slate-300 text-xs font-mono" />
                                                    <span class="text-slate-400">×</span>
                                                    <input v-model.number="sl.rate" type="number" min="0" step="0.01" placeholder="Rate" class="w-28 rounded border-slate-300 text-xs font-mono" />
                                                    <button
                                                        v-if="editForm.allowance_overrides[def.key].slices.length > 1"
                                                        type="button"
                                                        @click="removeAllowanceSlice(def.key, sIdx)"
                                                        class="rounded px-1.5 py-0.5 text-rose-600 hover:bg-rose-50"
                                                    >
                                                        ✕
                                                    </button>
                                                </div>
                                                <button
                                                    type="button"
                                                    @click="addAllowanceSlice(def.key)"
                                                    class="text-[11px] font-semibold text-indigo-600 hover:underline"
                                                >
                                                    + Slice
                                                </button>
                                            </div>

                                            <!-- Festival Bonus / Recreation: Count × Base -->
                                            <div v-else-if="def.kind === 'multiplier' || def.kind === 'recreation'" class="flex flex-wrap items-center gap-2">
                                                <label class="text-[11px] text-slate-500">Count:</label>
                                                <input v-model.number="editForm.allowance_overrides[def.key].count" type="number" min="0" step="0.5" class="w-20 rounded border-slate-300 text-xs font-mono" />
                                                <span class="text-slate-400">×</span>
                                                <label class="text-[11px] text-slate-500">Base Basic:</label>
                                                <input v-model.number="editForm.allowance_overrides[def.key].base" type="number" min="0" step="0.01" class="w-32 rounded border-slate-300 text-xs font-mono" />
                                            </div>

                                            <!-- Bangla New Year: Percent % × Base -->
                                            <div v-else-if="def.kind === 'percentage'" class="flex flex-wrap items-center gap-2">
                                                <label class="text-[11px] text-slate-500">Percent %:</label>
                                                <input v-model.number="editForm.allowance_overrides[def.key].percent" type="number" min="0" step="0.5" class="w-20 rounded border-slate-300 text-xs font-mono" />
                                                <span class="text-slate-400">% ×</span>
                                                <label class="text-[11px] text-slate-500">Base Basic:</label>
                                                <input v-model.number="editForm.allowance_overrides[def.key].base" type="number" min="0" step="0.01" class="w-32 rounded border-slate-300 text-xs font-mono" />
                                            </div>
                                        </td>
                                        <td class="px-3 py-2.5 text-[11px] text-slate-500">
                                            {{ editForm.allowance_overrides[def.key]?.source || '—' }}
                                        </td>
                                        <td class="px-3 py-2.5 text-right font-mono font-semibold text-slate-900">
                                            ৳{{ fmt(allowanceEffectiveValue(def.key)) }}
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div>
                        <label class="mb-1 block text-xs font-semibold text-slate-700">Override Note (recorded in audit trail)</label>
                        <textarea v-model="editForm.override_note" rows="2" class="w-full rounded-md border-slate-300 text-xs" placeholder="Reason for FY-scoped override..."></textarea>
                    </div>
                </div>

                <!-- Sticky Footer -->
                <div class="sticky bottom-0 flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 bg-slate-50 px-6 py-3.5">
                    <div class="text-xs text-slate-600">
                        Basic (O): <strong class="font-mono">৳{{ fmt(editAnnualBasicPreview) }}</strong> ·
                        SB (P): <strong class="font-mono">৳{{ fmt(editSbPreview) }}</strong> ·
                        Allowances (AF): <strong class="font-mono">৳{{ fmt(editAllowancesPreview) }}</strong> ·
                        <span class="text-sm font-bold text-emerald-800">Grand Total (AG): <span class="font-mono">৳{{ fmt(editGrandPreview) }}</span></span>
                    </div>
                    <div class="flex gap-2">
                        <button type="button" @click="showEditModal = false" class="rounded-lg border border-slate-300 bg-white px-4 py-2 text-xs font-medium text-slate-700 hover:bg-slate-100">Cancel</button>
                        <button type="button" @click="saveLineOverride" :disabled="isSavingLine" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                            {{ isSavingLine ? 'Saving...' : 'Save Override' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- New Fiscal Year Modal -->
        <div v-if="showNewFyModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <div class="w-full max-w-md rounded-xl bg-white p-6 shadow-2xl space-y-4">
                <div class="flex items-center justify-between border-b pb-3">
                    <h2 class="text-base font-bold text-slate-900">Create New Fiscal Year (Draft)</h2>
                    <button type="button" @click="showNewFyModal = false" class="text-xl leading-none text-slate-400">&times;</button>
                </div>
                <div class="space-y-3 text-xs">
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Fiscal Year Code</label>
                        <input v-model="newFyForm.code" type="text" placeholder="2027-28" class="w-full rounded-md border-slate-300 text-xs" />
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">Start Date</label>
                            <input v-model="newFyForm.start_date" type="date" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                        <div>
                            <label class="mb-1 block font-semibold text-slate-700">End Date</label>
                            <input v-model="newFyForm.end_date" type="date" class="w-full rounded-md border-slate-300 text-xs" />
                        </div>
                    </div>
                    <div>
                        <label class="mb-1 block font-semibold text-slate-700">Notes</label>
                        <textarea v-model="newFyForm.notes" rows="2" class="w-full rounded-md border-slate-300 text-xs"></textarea>
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t pt-3">
                    <button type="button" @click="showNewFyModal = false" class="rounded-lg border px-4 py-2 text-xs text-slate-700">Cancel</button>
                    <button type="button" @click="submitNewFiscalYear" :disabled="isCreatingFy" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                        {{ isCreatingFy ? 'Creating...' : 'Create FY' }}
                    </button>
                </div>
            </div>
        </div>

        <!-- Vacant Post Modal -->
        <div v-if="showVacantModal" class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4">
            <div class="w-full max-w-2xl rounded-xl bg-white p-6 shadow-2xl space-y-4">
                <div class="flex items-center justify-between border-b pb-3">
                    <h2 class="text-base font-bold text-slate-900">{{ editingVacant ? 'Edit Vacant Post' : 'Add Vacant / Proposed Post' }}</h2>
                    <button type="button" @click="showVacantModal = false" class="text-xl leading-none text-slate-400">&times;</button>
                </div>
                <div class="grid grid-cols-2 gap-3 text-xs">
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Category</label>
                        <select v-model="vacantForm.category" class="w-full rounded border-slate-300 text-xs">
                            <option value="Teacher">Teacher</option>
                            <option value="Officer">Officer</option>
                            <option value="Class 3">Class 3</option>
                            <option value="Class 4">Class 4</option>
                        </select>
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Sub-Category</label>
                        <input v-model="vacantForm.sub_category" type="text" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Designation</label>
                        <input v-model="vacantForm.designation" type="text" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Grade (1–20)</label>
                        <input v-model.number="vacantForm.grade_number" type="number" min="1" max="20" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Memo No</label>
                        <input v-model="vacantForm.memo_no" type="text" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Ad Date / Source</label>
                        <input v-model="vacantForm.ad_date_source" type="text" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Starting Basic</label>
                        <input v-model.number="vacantForm.starting_basic" type="number" min="0" step="0.01" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Post Count</label>
                        <input v-model.number="vacantForm.post_count" type="number" min="1" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Months</label>
                        <input v-model.number="vacantForm.months" type="number" min="0" max="12" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Special Benefit Total</label>
                        <input v-model.number="vacantForm.special_benefit_total" type="number" min="0" step="0.01" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">House Rent Total</label>
                        <input v-model.number="vacantForm.house_rent_total" type="number" min="0" step="0.01" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                    <div>
                        <label class="mb-1 block font-medium text-slate-700">Medical Total</label>
                        <input v-model.number="vacantForm.medical_total" type="number" min="0" step="0.01" class="w-full rounded border-slate-300 text-xs" />
                    </div>
                </div>
                <div class="flex justify-end gap-2 border-t pt-3">
                    <button type="button" @click="showVacantModal = false" class="rounded-lg border px-4 py-2 text-xs text-slate-700 hover:bg-slate-50">Cancel</button>
                    <button type="button" @click="saveVacantPost" :disabled="isSavingVacant" class="rounded-lg bg-indigo-600 px-4 py-2 text-xs font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">
                        {{ isSavingVacant ? 'Saving...' : 'Save Post' }}
                    </button>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
