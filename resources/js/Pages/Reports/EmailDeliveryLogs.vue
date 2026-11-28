<script setup>
import { computed, reactive, ref, watch } from 'vue';
import { Head, Link, router } from '@inertiajs/vue3';
import axios from 'axios';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';

const props = defineProps({
    filters: Object,
    summary: Object,
    logs: Object,
});

const pageRoute = 'reports.email-delivery-logs.index';
const form = reactive({ year: '', month: '', status: '', search: '' });
const selected = ref([]);
const olderThanDays = ref('');
const busy = ref(false);
const notice = ref('');
const error = ref('');
const months = Array.from({ length: 12 }, (_, month) =>
    new Intl.DateTimeFormat('en', { month: 'long', timeZone: 'UTC' })
        .format(new Date(Date.UTC(2026, month, 1))));
const statuses = {
    queued: { label: 'Pending', color: 'bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100' },
    sent: { label: 'Sent', color: 'bg-emerald-100 text-emerald-900 dark:bg-emerald-900 dark:text-emerald-100' },
    failed: { label: 'Failed', color: 'bg-red-100 text-red-900 dark:bg-red-900 dark:text-red-100' },
};
const cards = { total: 'Total', sent: 'Sent', pending: 'Pending', failed: 'Failed' };
const inputStyle = 'w-full rounded-md border-gray-300 dark:border-gray-600 dark:bg-gray-800';
const buttonStyle = 'rounded-md border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50 dark:border-gray-600 dark:hover:bg-gray-700';

watch(() => props.filters, (filters) => {
    for (const key of Object.keys(form)) form[key] = filters[key] ?? '';
}, { immediate: true });
watch(() => props.logs, () => { selected.value = []; });

const allChecked = computed(() => props.logs.data.length > 0 && selected.value.length === props.logs.data.length);
const selectedFailed = computed(() => props.logs.data
    .filter(log => log.status === 'failed' && selected.value.includes(log.id))
    .map(log => log.id));
const canRetry = computed(() => selected.value.length ? selectedFailed.value.length > 0 : props.summary.failed > 0);
const canClear = computed(() => Number(olderThanDays.value) > 0 || Object.values(props.filters).some(Boolean));

function toggleAll(event) {
    selected.value = event.target.checked ? props.logs.data.map(log => log.id) : [];
}

function applyFilters() {
    const filters = { ...form, search: form.search.trim() };
    router.get(route(pageRoute), Object.fromEntries(Object.entries(filters).filter(([, value]) => value !== '')), {
        preserveScroll: true,
    });
}

function refresh() {
    router.reload({ only: ['logs', 'summary', 'filters'] });
}

async function runAction(action, payload) {
    busy.value = true;
    error.value = '';
    notice.value = '';
    try {
        if (action === 'resend') {
            const { data } = await axios.post(route('reports.email-delivery-logs.resend'), payload);
            notice.value = `Queued ${data.queued_count} for retry. Skipped ${data.skipped_count}.`;
        } else {
            const { data } = await axios.delete(route('reports.email-delivery-logs.bulk-delete'), { data: payload });
            notice.value = `Deleted ${data.deleted_count} delivery logs.`;
        }
        selected.value = [];
        router.get(route(pageRoute), props.filters, { preserveState: true, preserveScroll: true, replace: true });
    } catch (exception) {
        error.value = exception.response?.data?.message ?? 'The delivery log action failed.';
    } finally {
        busy.value = false;
    }
}

function retryFailed() {
    runAction('resend', selected.value.length ? { ids: selectedFailed.value } : props.filters);
}

function deleteLogs(onlySelected) {
    const message = onlySelected ? 'Delete the selected delivery logs?' : 'Delete all delivery logs matching the applied filters?';
    if (!window.confirm(`${message} Pending emails will still be delivered.`)) return;
    const payload = onlySelected ? { ids: selected.value } : {
        ...props.filters,
        ...(olderThanDays.value !== '' && { older_than_days: olderThanDays.value }),
    };
    runAction('bulk-delete', payload);
}
</script>

<template>
    <Head title="Email Delivery Log" />

    <AuthenticatedLayout>
        <template #header>
            <h1 class="text-xl font-semibold text-gray-900 dark:text-gray-100">Email Delivery Log</h1>
        </template>

        <div class="mx-auto max-w-screen-2xl space-y-5 px-4 py-6 text-gray-900 sm:px-6 dark:text-gray-100">
            <div class="flex justify-end">
                <button type="button" :class="buttonStyle" :disabled="busy" @click="refresh">Refresh</button>
            </div>

            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <div v-for="(label, key) in cards" :key="key" class="rounded-lg border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-800">
                    <dt class="text-sm text-gray-600 dark:text-gray-300">{{ label }}</dt>
                    <dd class="mt-1 text-2xl font-semibold tabular-nums">{{ summary[key] }}</dd>
                </div>
            </dl>

            <section class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                <form class="grid gap-3 border-b border-gray-200 p-4 sm:grid-cols-2 lg:grid-cols-[8rem_10rem_9rem_1fr_auto] dark:border-gray-700" @submit.prevent="applyFilters">
                    <label class="space-y-1 text-sm">
                        <span>Year</span>
                        <input v-model="form.year" type="number" min="2020" max="2100" placeholder="All years" :class="inputStyle">
                    </label>
                    <label class="space-y-1 text-sm">
                        <span>Month</span>
                        <select v-model="form.month" :class="inputStyle">
                            <option value="">All months</option>
                            <option v-for="(month, index) in months" :key="month" :value="index + 1">{{ month }}</option>
                        </select>
                    </label>
                    <label class="space-y-1 text-sm">
                        <span>Status</span>
                        <select v-model="form.status" :class="inputStyle">
                            <option value="">All</option>
                            <option value="sent">Sent</option>
                            <option value="queued">Pending</option>
                            <option value="failed">Failed</option>
                        </select>
                    </label>
                    <label class="space-y-1 text-sm">
                        <span>Search</span>
                        <input v-model="form.search" type="search" maxlength="100" placeholder="Employee code, name, or email" :class="inputStyle">
                    </label>
                    <button type="submit" class="self-end rounded-md bg-emerald-700 px-4 py-2.5 text-sm font-medium text-white hover:bg-emerald-800 disabled:opacity-50" :disabled="busy">Apply Filters</button>
                </form>

                <div class="flex flex-wrap items-end gap-2 border-b border-gray-200 p-4 dark:border-gray-700">
                    <button type="button" :class="buttonStyle" :disabled="busy || !canRetry" @click="retryFailed">Retry Failed</button>
                    <button type="button" :class="buttonStyle" :disabled="busy || !selected.length" @click="deleteLogs(true)">Delete Selected</button>
                    <label class="space-y-1 text-sm">
                        <span>Older than (days)</span>
                        <input v-model="olderThanDays" type="number" min="1" max="36500" :class="[inputStyle, 'block max-w-36']">
                    </label>
                    <button type="button" :class="buttonStyle" :disabled="busy || !canClear" @click="deleteLogs(false)">Clear Filtered Logs</button>
                    <span v-if="selected.length" class="self-center text-sm">{{ selected.length }} selected</span>
                    <p v-if="notice" role="status" class="w-full text-sm text-emerald-800 dark:text-emerald-300">{{ notice }}</p>
                    <p v-if="error" role="alert" class="w-full text-sm text-red-700 dark:text-red-300">{{ error }}</p>
                </div>

                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead class="bg-gray-50 text-gray-700 dark:bg-gray-900 dark:text-gray-300">
                            <tr>
                                <th scope="col" class="px-4 py-3">
                                    <input type="checkbox" aria-label="Select all logs on this page" :checked="allChecked" :indeterminate="selected.length > 0 && !allChecked" :disabled="!logs.data.length || busy" @change="toggleAll">
                                </th>
                                <th v-for="column in ['Code', 'Employee', 'Email', 'Period', 'Status', 'Queued / Sent / Failed At', 'Error Reason']" :key="column" scope="col" class="whitespace-nowrap px-3 py-3 font-semibold">{{ column }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            <tr v-for="log in logs.data" :key="log.id" class="align-top">
                                <td class="px-4 py-3"><input v-model="selected" type="checkbox" :value="log.id" :aria-label="`Select delivery to ${log.recipient_email}`" :disabled="busy"></td>
                                <td class="px-3 py-3">{{ log.employee_code || '—' }}</td>
                                <td class="px-3 py-3">{{ log.employee_name }}</td>
                                <td class="px-3 py-3">{{ log.recipient_email }}</td>
                                <td class="whitespace-nowrap px-3 py-3">{{ months[log.month_id - 1] }} {{ log.salary_year }}</td>
                                <td class="px-3 py-3"><span :class="['inline-flex rounded-full px-2 py-1 text-xs font-medium', statuses[log.status].color]">{{ statuses[log.status].label }}</span></td>
                                <td class="whitespace-nowrap px-3 py-3 tabular-nums">
                                    <div v-if="log.queued_at">Queued {{ log.queued_at }}</div>
                                    <div v-if="log.sent_at">Sent {{ log.sent_at }}</div>
                                    <div v-if="log.failed_at">Failed {{ log.failed_at }}</div>
                                </td>
                                <td class="min-w-40 break-words px-3 py-3">{{ log.error_message || '—' }}</td>
                            </tr>
                            <tr v-if="!logs.data.length">
                                <td colspan="8" class="p-8 text-center text-gray-600 dark:text-gray-300">No delivery logs match the filters.</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <nav v-if="logs.last_page > 1" aria-label="Delivery log pagination" class="flex items-center justify-between border-t border-gray-200 p-4 text-sm dark:border-gray-700">
                    <span>{{ logs.from }}–{{ logs.to }} of {{ logs.total }}</span>
                    <div class="flex gap-2">
                        <Link v-if="logs.prev_page_url" :href="logs.prev_page_url" :class="buttonStyle">Previous</Link>
                        <Link v-if="logs.next_page_url" :href="logs.next_page_url" :class="buttonStyle">Next</Link>
                    </div>
                </nav>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
