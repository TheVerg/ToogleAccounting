<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { money, fmtDate } from '@/lib/helpers';

const props = defineProps({ report: Object, filters: Object, scopeLabel: String });

const asOf = ref(props.filters.as_of);
const apply = () => router.get('/statements/currency-exposure', { as_of: asOf.value }, { preserveScroll: true });

const base = computed(() => props.report.base);
const rows = computed(() => props.report.rows);
const foreign = computed(() => rows.value.filter((r) => r.currency !== base.value));
const missingRate = computed(() => rows.value.filter((r) => r.rate === null).map((r) => r.currency));

// Blank instead of 0.00 keeps the grid readable.
const amount = (value, currency) => (Math.abs(value ?? 0) < 0.005 ? '' : money(value, currency));
const owed = (value, currency) => (Math.abs(value ?? 0) < 0.005 ? '' : `(${money(value, currency)})`);
const tone = (value) => (value === null ? '' : value < -0.005 ? 'text-red-700' : value > 0.005 ? 'text-green-700' : 'text-slate-500');
const rateText = (r) => (r.currency === base.value ? '—' : r.rate === null ? 'no rate' : `${Number(r.rate).toLocaleString('en-US', { maximumFractionDigits: 4 })} per ${base.value}`);
</script>

<template>
    <Head title="Currency Exposure" />
    <AppLayout>
        <template #title>Currency Exposure</template>

        <form class="mb-4 flex flex-wrap items-end gap-3 rounded-lg bg-white p-4 shadow-sm" @submit.prevent="apply">
            <div>
                <label class="mb-1 block text-xs uppercase tracking-wide text-gray-400">As at</label>
                <input v-model="asOf" type="date" class="rounded-md border-gray-300 py-1.5 text-sm" />
            </div>
            <button class="rounded-md bg-brand-600 px-4 py-2 text-sm font-medium text-white hover:bg-brand-700">Show</button>
            <p class="text-sm text-slate-500">{{ scopeLabel }} · base currency {{ base }} · {{ fmtDate(report.as_of) }}</p>
        </form>

        <p class="mb-4 rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
            For each currency: what you hold and are owed, less what you owe, <strong>in that currency</strong>.
            <strong>Book value</strong> is what that position is recorded at in your {{ base }} books;
            <strong>value at rate</strong> is what it is worth at the exchange rate on the date. The difference is the gain
            or loss the rate has already caused that your books have not recognised yet. It is booked when the money is
            settled, or at month-end revaluation.
        </p>

        <p v-if="missingRate.length" class="mb-4 rounded-md border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
            No exchange rate on or before {{ fmtDate(report.as_of) }} for {{ missingRate.join(', ') }}, so the value at rate can't be worked out.
            <Link href="/settings/exchange-rates" class="font-medium underline">Enter a rate</Link>.
        </p>

        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
            <table class="w-full text-sm">
                <thead>
                    <tr class="border-b border-slate-200 text-xs font-semibold uppercase tracking-wide text-slate-500">
                        <th class="px-4 py-3 text-left">Currency</th>
                        <th class="px-4 py-3 text-right">Cash &amp; bank</th>
                        <th class="px-4 py-3 text-right">Customers owe you</th>
                        <th class="px-4 py-3 text-right">You owe suppliers</th>
                        <th class="px-4 py-3 text-right">Tax owed</th>
                        <th class="px-4 py-3 text-right">Loans owed</th>
                        <th class="border-l border-slate-200 px-4 py-3 text-right">Net position</th>
                        <th class="border-l border-slate-200 px-4 py-3 text-right">Rate</th>
                        <th class="px-4 py-3 text-right">Book value ({{ base }})</th>
                        <th class="px-4 py-3 text-right">Value at rate ({{ base }})</th>
                        <th class="px-4 py-3 text-right">Not yet recognised</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="r in rows" :key="r.currency" class="border-b border-slate-100">
                        <td class="px-4 py-3 font-mono font-semibold">{{ r.currency }}<span v-if="r.currency === base" class="ml-2 rounded bg-slate-800 px-1.5 py-0.5 font-sans text-[10px] uppercase text-white">base</span></td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ amount(r.cash, r.currency) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ amount(r.receivables, r.currency) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-600">{{ owed(r.payables, r.currency) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-600">{{ owed(r.tax, r.currency) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums text-slate-600">{{ owed(r.loans, r.currency) }}</td>
                        <td class="whitespace-nowrap border-l border-slate-200 px-4 py-3 text-right font-semibold tabular-nums">{{ money(r.net, r.currency) }}</td>
                        <td class="whitespace-nowrap border-l border-slate-200 px-4 py-3 text-right text-xs text-slate-500">{{ rateText(r) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ money(r.book_value, base) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ r.value_at_rate === null ? '—' : money(r.value_at_rate, base) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums" :class="tone(r.unrecognised)">
                            {{ r.unrecognised === null ? '—' : r.currency === base ? '' : money(r.unrecognised, base) }}
                        </td>
                    </tr>
                    <tr v-if="!rows.length">
                        <td colspan="11" class="px-4 py-10 text-center text-slate-400">No cash, receivables or amounts owed on this date.</td>
                    </tr>
                </tbody>
                <tfoot v-if="rows.length">
                    <tr class="border-t-2 border-slate-300 font-bold">
                        <td class="px-4 py-3" colspan="6">Total in {{ base }} <span class="font-normal text-xs text-slate-500">(only {{ base }} amounts can be added across currencies)</span></td>
                        <td class="border-l border-slate-200"></td>
                        <td class="border-l border-slate-200"></td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ money(report.totals.book_value, base) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums">{{ report.totals.value_at_rate === null ? '—' : money(report.totals.value_at_rate, base) }}</td>
                        <td class="whitespace-nowrap px-4 py-3 text-right tabular-nums" :class="tone(report.totals.unrecognised)">{{ report.totals.unrecognised === null ? '—' : money(report.totals.unrecognised, base) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <p v-if="foreign.length" class="mt-3 text-xs text-slate-500">
            A positive net position in a weakening currency loses value; a negative one (you owe more than you hold) gains.
            Amounts in brackets are owed. Figures come from the ledger as at the date, including any month-end revaluations already posted.
        </p>
    </AppLayout>
</template>
