<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money, fmtDate } from '@/lib/helpers';

const props = defineProps({ complianceReturn: Object, workspace: Object, versions: Array, tasks: Array, returnTypes: Array, currencies: Array });
const r = computed(() => props.complianceReturn);
const page = usePage();
const tab = ref('working');
const showAdjustment = ref(false);
const canManage = computed(() => page.props.auth.user?.permissions?.includes('compliance.manage'));
const canReview = computed(() => page.props.auth.user?.permissions?.includes('compliance.review') || page.props.auth.user?.is_system_admin);
const statusClass = { draft: 'bg-slate-100 text-slate-700', prepared: 'bg-blue-100 text-blue-800', reviewed: 'bg-amber-100 text-amber-800', approved: 'bg-green-100 text-green-800', filed: 'bg-emerald-100 text-emerald-800' };
const title = computed(() => `${r.value.return_type}${r.value.instalment ? ` instalment ${r.value.instalment}` : ''}`);
const isDraft = computed(() => r.value.status === 'draft');
const readOnly = computed(() => !r.value.has_workspace);

// The snapshot describes its own table and stat cards so this page stays type-agnostic.
const columns = computed(() => props.workspace.columns ?? []);
const rows = computed(() => props.workspace.rows ?? props.workspace.schedules ?? []);
const summary = computed(() => props.workspace.summary ?? []);
const exceptions = computed(() => props.workspace.exceptions ?? []);
const blocking = computed(() => exceptions.value.filter((e) => e.severity === 'blocking').length);
const cell = (row, column) => (column.format === 'money' ? money(row[column.key], row.currency) : row[column.key]);
const stat = (item) => (item.format === 'money' ? money(item.value, item.currency) : item.value);
const toneClass = { good: 'text-green-700', bad: 'text-red-700' };

const steps = computed(() => [
    { key: 'prepared', label: 'Prepared', by: r.value.prepared_by_name, at: r.value.prepared_at },
    { key: 'reviewed', label: 'Reviewed', by: r.value.reviewed_by_name, at: r.value.reviewed_at },
    { key: 'approved', label: 'Approved', by: r.value.approved_by_name, at: r.value.approved_at },
    { key: 'filed', label: 'Filed on TaRMS', by: r.value.filed_by_name, at: r.value.filed_at },
]);

const nextAction = computed(() => ({ draft: 'prepare', prepared: 'review', reviewed: 'approve', approved: 'file' })[r.value.status]);
const actionLabel = { prepare: 'Prepare (freeze figures)', review: 'Mark reviewed', approve: 'Approve', file: 'Record as filed' };
const actionAllowed = computed(() => nextAction.value && (nextAction.value === 'prepare' ? canManage.value : canReview.value));
const sameUserBlocked = computed(() => ['review', 'approve'].includes(nextAction.value) && r.value.prepared_by === page.props.auth.user?.id);

const transition = (action) => {
    const data = { action };
    if (action === 'file') {
        data.filing_reference = prompt('Enter the TaRMS filing reference or acknowledgement number:');
        if (!data.filing_reference) return;
    }
    if (action === 'reopen' && !confirm('Reopen this return as a draft? Its frozen figures are discarded and recalculated from the books.')) return;
    router.post(`/compliance/returns/${r.value.id}/transition`, data, { preserveScroll: true });
};
const recalculate = () => router.post(`/compliance/returns/${r.value.id}/recalculate`, {}, { preserveScroll: true });
const amend = () => {
    if (confirm('Create an amendment? The original stays as filed; the amendment starts as a new draft for the same period.')) {
        router.post(`/compliance/returns/${r.value.id}/amend`);
    }
};

const adjustmentForm = useForm({ currency: props.currencies[0] ?? 'USD', category: 'other', description: '', tax_amount: '' });
const addAdjustment = () => adjustmentForm.post(`/compliance/returns/${r.value.id}/adjustments`, { preserveScroll: true, onSuccess: () => { showAdjustment.value = false; adjustmentForm.reset('description', 'tax_amount'); } });
const removeAdjustment = (a) => confirm('Remove this adjustment?') && router.delete(`/compliance/returns/${r.value.id}/adjustments/${a.id}`, { preserveScroll: true });

const fmtDateTime = (value) => value ? new Date(value).toLocaleString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : '—';
</script>

<template>
    <Head :title="title" />
    <AppLayout>
        <template #title>
            <Link href="/compliance" class="text-slate-400 hover:text-slate-600">Tax Compliance</Link> · {{ title }}
        </template>
        <template #actions>
            <a :href="`/compliance/returns/${r.id}/pdf`" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Download PDF</a>
            <a v-if="r.has_snapshot && !readOnly" :href="`/compliance/returns/${r.id}/evidence-pack`" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Evidence pack</a>
        </template>

        <!-- Header -->
        <div class="mb-4 rounded-lg bg-white p-5 shadow-sm">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <p class="text-xs font-semibold uppercase text-slate-400">Period</p>
                    <p class="text-xl font-semibold text-slate-800">{{ fmtDate(r.period_from) }} – {{ fmtDate(r.period_to) }}</p>
                    <p class="mt-1 text-sm text-slate-600">
                        <span class="rounded-full px-2 py-0.5 text-xs font-medium" :class="statusClass[r.status]">{{ r.status }}</span>
                        <span v-if="r.amendment_no" class="ml-2 rounded bg-purple-100 px-1.5 py-0.5 text-xs text-purple-800">amendment {{ r.amendment_no }} of #{{ r.amends_return_id }}</span>
                        <span class="ml-2" :class="r.overdue ? 'font-semibold text-red-700' : ''">Due {{ fmtDate(r.due_date) }}{{ r.overdue ? ' — overdue' : '' }}</span>
                        <span v-if="r.filing_reference" class="ml-2">· ZIMRA ref <span class="font-mono">{{ r.filing_reference }}</span></span>
                    </p>
                    <p v-if="r.notes" class="mt-2 max-w-2xl text-sm text-slate-500">{{ r.notes }}</p>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <button v-if="isDraft && canManage && !readOnly" class="rounded-md border border-slate-300 px-3 py-1.5 font-medium hover:bg-slate-50" @click="recalculate">Recalculate</button>
                    <button v-if="isDraft && canManage && !readOnly" class="rounded-md border border-slate-300 px-3 py-1.5 font-medium hover:bg-slate-50" @click="showAdjustment = true">Add adjustment</button>
                    <button v-if="r.status === 'prepared' && canManage" class="rounded-md border border-slate-300 px-3 py-1.5 font-medium hover:bg-slate-50" @click="transition('reopen')">Reopen as draft</button>
                    <button v-if="['approved','filed'].includes(r.status) && canManage && !readOnly" class="rounded-md border border-slate-300 px-3 py-1.5 font-medium hover:bg-slate-50" @click="amend">Create amendment</button>
                    <button v-if="actionAllowed && !readOnly" :disabled="sameUserBlocked" :title="sameUserBlocked ? 'Another user must review and approve a return you prepared' : ''"
                        class="rounded-md bg-brand-600 px-3 py-1.5 font-medium text-white hover:bg-brand-700 disabled:cursor-not-allowed disabled:opacity-50" @click="transition(nextAction)">
                        {{ actionLabel[nextAction] }}
                    </button>
                </div>
            </div>

            <!-- Sign-off trail -->
            <ol class="mt-5 grid gap-px overflow-hidden rounded-md border border-slate-200 bg-slate-200 text-sm sm:grid-cols-4">
                <li v-for="s in steps" :key="s.key" class="bg-white p-3">
                    <p class="text-xs font-semibold uppercase" :class="s.at ? 'text-green-700' : 'text-slate-400'">{{ s.at ? '✓ ' : '' }}{{ s.label }}</p>
                    <p class="mt-1 text-slate-700">{{ s.by ?? '—' }}</p>
                    <p class="text-xs text-slate-400">{{ fmtDateTime(s.at) }}</p>
                </li>
            </ol>

            <p v-if="versions.length > 1" class="mt-3 text-xs text-slate-500">
                Versions of this return:
                <template v-for="(v, i) in versions" :key="v.id">
                    <span v-if="i" class="mx-1">→</span>
                    <Link v-if="v.id !== r.id" :href="`/compliance/returns/${v.id}`" class="text-brand-600 underline">{{ v.amendment_no ? `amendment ${v.amendment_no}` : 'original' }} ({{ v.status }})</Link>
                    <strong v-else>{{ v.amendment_no ? `amendment ${v.amendment_no}` : 'original' }} ({{ v.status }})</strong>
                </template>
            </p>
        </div>

        <div v-if="readOnly" class="mb-4 rounded-md border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <strong>{{ r.return_type }} has no working papers in this version.</strong>
            The figures below are VAT for the same period and are <em>not</em> this return — do not file from them.
            Track the obligation on the Calendar and file it directly with ZIMRA.
        </div>
        <p v-else-if="isDraft" class="mb-4 rounded-md border border-slate-200 bg-slate-50 px-4 py-3 text-sm text-slate-600">
            Draft: figures are calculated live from the books and change as you post. Fix anything under Exceptions,
            press <strong>Recalculate</strong>, then <strong>Prepare</strong> to freeze them for review.
        </p>
        <p v-else class="mb-4 rounded-md border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">
            Figures frozen when the return was prepared{{ workspace.generated_at ? ` (${fmtDateTime(workspace.generated_at)})` : '' }}.
            Later postings do not change them; corrections go through {{ r.status === 'prepared' ? 'reopening the draft' : 'an amendment' }}.
        </p>

        <div class="mb-4 grid gap-px overflow-hidden rounded-md border border-slate-200 bg-slate-200 sm:grid-cols-4">
            <div v-for="item in summary" :key="item.label" class="bg-white p-4">
                <p class="text-xs font-semibold uppercase text-slate-400">{{ item.label }}</p>
                <p class="mt-1 text-xl font-semibold" :class="toneClass[item.tone]">{{ stat(item) }}</p>
            </div>
        </div>

        <div class="mb-4 flex max-w-full flex-wrap rounded-md border border-slate-300 bg-white p-0.5 text-sm sm:w-fit">
            <button v-for="item in [['working', workspace.label ?? 'Working papers'], ['exceptions', `Exceptions (${exceptions.length})`], ['adjustments', `Adjustments (${r.adjustments.length})`], ['history', 'History'], ['tasks', `Tasks (${tasks.length})`]]"
                :key="item[0]" class="rounded px-3 py-1.5" :class="[tab === item[0] ? 'bg-slate-900 text-white' : 'text-slate-600', item[0] === 'exceptions' && blocking && tab !== item[0] ? 'text-red-700' : '']" @click="tab = item[0]">{{ item[1] }}</button>
        </div>

        <div v-if="tab === 'working'" class="overflow-x-auto bg-white shadow-sm">
            <table class="w-full text-sm">
                <thead class="border-b bg-slate-50 text-left text-xs uppercase text-slate-500">
                    <tr><th v-for="c in columns" :key="c.key" class="px-4 py-3" :class="c.align === 'right' && 'text-right'">{{ c.label }}</th></tr>
                </thead>
                <tbody>
                    <tr v-for="(row, i) in rows" :key="row.currency ?? i" class="border-b">
                        <td v-for="c in columns" :key="c.key" class="px-4 py-3" :class="[c.align === 'right' && 'text-right', (c.emphasis || c.key === 'currency') && 'font-semibold', c.tone === 'bad' && 'text-amber-700']">{{ cell(row, c) }}</td>
                    </tr>
                    <tr v-if="!rows.length"><td :colspan="columns.length || 1" class="px-4 py-8 text-center text-slate-400">No figures for this period.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-else-if="tab === 'exceptions'" class="bg-white shadow-sm">
            <div v-for="e in exceptions" :key="`${e.type}-${e.reference}`" class="grid min-w-0 gap-2 border-b px-4 py-3 text-sm md:grid-cols-[130px_180px_minmax(0,1fr)_120px]">
                <span class="font-semibold" :class="e.severity === 'blocking' ? 'text-red-700' : 'text-amber-700'">{{ e.severity }}</span><span class="font-mono text-xs">{{ e.reference }}</span><span class="min-w-0 [overflow-wrap:anywhere]">{{ e.message }}</span><span class="text-right">{{ e.currency ? money(e.amount, e.currency) : '' }}</span>
            </div>
            <p v-if="!exceptions.length" class="p-8 text-center text-sm text-green-700">No reconciliation exceptions.</p>
        </div>

        <div v-else-if="tab === 'adjustments'" class="overflow-x-auto bg-white shadow-sm">
            <table class="w-full text-sm">
                <thead class="border-b bg-slate-50 text-left text-xs uppercase text-slate-500"><tr><th class="px-4 py-3">Category</th><th class="px-4 py-3">Reason and reference</th><th class="px-4 py-3 text-right">Tax amount</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="a in r.adjustments" :key="a.id" class="border-b">
                        <td class="px-4 py-3">{{ a.category.replaceAll('_', ' ') }}</td>
                        <td class="px-4 py-3">{{ a.description }}</td>
                        <td class="px-4 py-3 text-right">{{ money(a.tax_amount, a.currency) }}</td>
                        <td class="px-4 py-3 text-right"><button v-if="isDraft && canManage" class="text-red-600" @click="removeAdjustment(a)">Remove</button></td>
                    </tr>
                    <tr v-if="!r.adjustments.length"><td colspan="4" class="px-4 py-8 text-center text-slate-400">No adjustments.</td></tr>
                </tbody>
            </table>
        </div>

        <div v-else-if="tab === 'history'" class="bg-white shadow-sm">
            <div v-for="e in r.events" :key="e.id" class="grid gap-2 border-b px-4 py-3 text-sm sm:grid-cols-[170px_150px_170px_1fr]">
                <span class="text-slate-500">{{ fmtDateTime(e.created_at) }}</span>
                <span class="font-medium">{{ e.action.replaceAll('_', ' ') }}</span>
                <span class="text-slate-600">{{ e.from_status && e.from_status !== e.to_status ? `${e.from_status} → ` : '' }}{{ e.to_status }}</span>
                <span>{{ e.user ?? '—' }}<span v-if="e.comment" class="block text-xs text-slate-500">{{ e.comment }}</span></span>
            </div>
            <p v-if="!r.events.length" class="p-8 text-center text-sm text-slate-400">No history.</p>
        </div>

        <div v-else class="bg-white shadow-sm">
            <div v-for="task in tasks" :key="task.id" class="grid gap-2 border-b px-4 py-3 text-sm md:grid-cols-[140px_1fr_130px_110px]">
                <span class="font-medium">{{ task.type.replaceAll('_', ' ') }}</span>
                <div><p>{{ task.title }}</p><p class="text-xs text-slate-400">{{ task.description }}</p></div>
                <span>{{ task.assignee?.name ?? 'Unassigned' }}</span>
                <button v-if="task.status === 'open' && canManage" class="text-left text-brand-600" @click="router.post(`/compliance/tasks/${task.id}/complete`, {}, { preserveScroll: true })">Complete</button>
                <span v-else class="text-green-700">{{ task.status }}</span>
            </div>
            <p v-if="!tasks.length" class="p-8 text-center text-sm text-slate-400">No tasks linked to this return. Add them from Client tasks on the compliance page.</p>
        </div>

        <Modal :show="showAdjustment" @close="showAdjustment = false">
            <form class="p-6" @submit.prevent="addAdjustment">
                <h2 class="mb-4 text-lg font-semibold">Adjustment</h2>
                <div class="grid gap-4">
                    <label class="text-sm font-medium text-slate-700">Currency
                        <select v-model="adjustmentForm.currency" class="mt-1 block w-full rounded-md border-slate-300"><option v-for="c in currencies" :key="c">{{ c }}</option></select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Adjustment category
                        <select v-model="adjustmentForm.category" class="mt-1 block w-full rounded-md border-slate-300">
                            <option value="imported_goods">Imported goods</option><option value="imported_services">Imported services</option>
                            <option value="vat_withholding">VAT withholding</option><option value="output_adjustment">Output adjustment</option>
                            <option value="input_adjustment">Input adjustment</option><option value="other">Other</option>
                        </select>
                    </label>
                    <label class="text-sm font-medium text-slate-700">Reason and supporting reference<input v-model="adjustmentForm.description" class="mt-1 block w-full rounded-md border-slate-300" required /></label>
                    <label class="text-sm font-medium text-slate-700">Tax amount<input v-model="adjustmentForm.tax_amount" type="number" step="0.01" class="mt-1 block w-full rounded-md border-slate-300" required /></label>
                </div>
                <p v-if="Object.keys(adjustmentForm.errors).length" class="mt-3 text-sm text-red-600">{{ Object.values(adjustmentForm.errors)[0] }}</p>
                <div class="mt-5 flex justify-end gap-2"><button type="button" class="rounded-md border px-4 py-2" @click="showAdjustment = false">Cancel</button><button class="rounded-md bg-brand-600 px-4 py-2 text-white">Add</button></div>
            </form>
        </Modal>
    </AppLayout>
</template>
