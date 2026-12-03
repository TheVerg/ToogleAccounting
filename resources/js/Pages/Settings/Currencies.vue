<script setup>
import AppLayout from '@/Layouts/AppLayout.vue';
import Modal from '@/Components/Modal.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({ register: Array, companies: Array, canManage: Boolean, isPlatformAdmin: Boolean });

const active = computed(() => props.register.filter((c) => c.is_active));
const selectedId = ref(props.companies[0]?.id ?? null);
const company = computed(() => props.companies.find((c) => c.id === selectedId.value));

// Local selection per company, saved explicitly.
const draft = ref({});
const codesFor = (c) => draft.value[c.id] ?? c.enabled;
const isOn = (code) => codesFor(company.value).includes(code);
const dirty = computed(() => company.value && draft.value[company.value.id]
    && [...draft.value[company.value.id]].sort().join() !== [...company.value.enabled].sort().join());
const toggle = (code) => {
    if (!props.canManage || code === company.value.base) return;
    const current = codesFor(company.value);
    draft.value[company.value.id] = current.includes(code) ? current.filter((c) => c !== code) : [...current, code];
};
const saving = ref(false);
const save = () => {
    saving.value = true;
    router.put(`/settings/currencies/companies/${company.value.id}`, { codes: codesFor(company.value) }, {
        preserveScroll: true,
        onSuccess: () => { delete draft.value[company.value.id]; },
        onFinish: () => { saving.value = false; },
    });
};
const reset = () => { delete draft.value[company.value.id]; };

const search = ref('');
const visible = computed(() => {
    const q = search.value.trim().toLowerCase();
    return active.value.filter((c) => !q || c.code.toLowerCase().includes(q) || c.name.toLowerCase().includes(q));
});

// Platform admin: maintain the shared list.
const showAdd = ref(false);
const addForm = useForm({ code: '', name: '', symbol: '', decimal_places: 2 });
const addCurrency = () => addForm.post('/settings/currencies', { preserveScroll: true, onSuccess: () => { showAdd.value = false; addForm.reset(); } });
const setActive = (c, value) => router.put(`/settings/currencies/${c.id}`, { name: c.name, symbol: c.symbol, is_active: value }, { preserveScroll: true });
</script>

<template>
    <Head title="Currencies" />
    <AppLayout>
        <template #title>Settings · Currencies</template>
        <template #actions>
            <Link href="/settings/exchange-rates" class="rounded-md border border-slate-300 bg-white px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Exchange rates</Link>
            <button v-if="isPlatformAdmin" class="rounded-md bg-brand-600 px-3 py-2 text-sm font-medium text-white hover:bg-brand-700" @click="showAdd = true">+ Add to currency list</button>
        </template>

        <p class="mb-4 rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800">
            Choose the currencies each company trades in. Only these appear when entering invoices, expenses, accounts and
            exchange rates, and each one gets its own row on the VAT return. The <strong>base currency</strong> is always on.
            Tax rates are the same in every currency — VAT is 15.5% whether you invoice in USD or ZWG — and the tax is
            declared in the currency it was charged in. Switching a currency off hides it from new entries only;
            existing records keep their currency.
        </p>

        <div v-if="!companies.length" class="rounded-lg bg-white p-8 text-center text-sm text-slate-400 shadow-sm">No companies yet.</div>

        <div v-else class="grid gap-4 lg:grid-cols-[260px_minmax(0,1fr)]">
            <!-- Companies -->
            <div class="rounded-lg bg-white shadow-sm">
                <p class="border-b px-4 py-3 text-xs font-semibold uppercase text-slate-400">Companies</p>
                <button v-for="c in companies" :key="c.id" class="block w-full border-b px-4 py-3 text-left text-sm last:border-0"
                    :class="c.id === selectedId ? 'bg-brand-50' : 'hover:bg-slate-50'" @click="selectedId = c.id">
                    <span class="font-medium text-slate-800">{{ c.name }}</span>
                    <span class="mt-1 flex flex-wrap gap-1">
                        <span v-for="code in codesFor(c)" :key="code" class="rounded px-1.5 py-0.5 text-[11px] font-medium"
                            :class="code === c.base ? 'bg-slate-800 text-white' : 'bg-slate-100 text-slate-600'">{{ code }}</span>
                    </span>
                </button>
            </div>

            <!-- Currencies for the selected company -->
            <div v-if="company" class="rounded-lg bg-white shadow-sm">
                <div class="flex flex-wrap items-center justify-between gap-3 border-b px-4 py-3">
                    <div>
                        <p class="font-semibold text-slate-800">{{ company.name }}</p>
                        <p class="text-xs text-slate-500">Base currency {{ company.base }} · {{ codesFor(company).length }} enabled</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <input v-model="search" placeholder="Search currencies" class="rounded-md border-slate-300 py-1.5 text-sm" />
                        <template v-if="canManage && dirty">
                            <button class="rounded-md border border-slate-300 px-3 py-1.5 text-sm" @click="reset">Cancel</button>
                            <button :disabled="saving" class="rounded-md bg-brand-600 px-3 py-1.5 text-sm font-medium text-white hover:bg-brand-700" @click="save">Save</button>
                        </template>
                    </div>
                </div>
                <p v-if="!canManage" class="border-b bg-slate-50 px-4 py-2 text-xs text-slate-500">Only the organisation owner can change which currencies a company uses.</p>
                <div class="grid sm:grid-cols-2 xl:grid-cols-3">
                    <label v-for="c in visible" :key="c.code" class="flex items-center gap-3 border-b px-4 py-3 text-sm"
                        :class="[canManage && c.code !== company.base ? 'cursor-pointer hover:bg-slate-50' : '', isOn(c.code) ? '' : 'text-slate-500']">
                        <input type="checkbox" :checked="isOn(c.code)" :disabled="!canManage || c.code === company.base"
                            class="rounded border-slate-300 text-brand-600" @change="toggle(c.code)" />
                        <span class="w-10 font-mono font-semibold" :class="isOn(c.code) ? 'text-slate-800' : ''">{{ c.code }}</span>
                        <span class="flex-1">{{ c.name }}</span>
                        <span v-if="c.code === company.base" class="rounded bg-slate-800 px-1.5 py-0.5 text-[10px] uppercase text-white">base</span>
                        <span v-else-if="c.symbol" class="text-xs text-slate-400">{{ c.symbol }}</span>
                    </label>
                </div>
                <p v-if="!visible.length" class="p-6 text-center text-sm text-slate-400">No currency matches “{{ search }}”.</p>
            </div>
        </div>

        <!-- Platform admin: the shared list -->
        <div v-if="isPlatformAdmin" class="mt-6 rounded-lg bg-white shadow-sm">
            <p class="border-b px-4 py-3 text-sm font-semibold text-slate-800">Currency list (platform admin)
                <span class="ml-1 text-xs font-normal text-slate-500">— shared by every organisation. Switched-off currencies can't be newly enabled.</span>
            </p>
            <table class="w-full text-sm">
                <thead class="border-b bg-slate-50 text-left text-xs uppercase text-slate-500"><tr><th class="px-4 py-2">Code</th><th class="px-4 py-2">Name</th><th class="px-4 py-2">Symbol</th><th class="px-4 py-2">Status</th><th></th></tr></thead>
                <tbody>
                    <tr v-for="c in register" :key="c.id" class="border-b">
                        <td class="px-4 py-2 font-mono font-semibold">{{ c.code }}</td><td class="px-4 py-2">{{ c.name }}</td><td class="px-4 py-2">{{ c.symbol }}</td>
                        <td class="px-4 py-2"><span :class="c.is_active ? 'text-green-700' : 'text-slate-400'">{{ c.is_active ? 'available' : 'switched off' }}</span></td>
                        <td class="px-4 py-2 text-right"><button class="text-brand-600" @click="setActive(c, !c.is_active)">{{ c.is_active ? 'Switch off' : 'Switch on' }}</button></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Modal :show="showAdd" @close="showAdd = false">
            <form class="p-6" @submit.prevent="addCurrency">
                <h2 class="mb-4 text-lg font-semibold">Add a currency to the list</h2>
                <div class="grid gap-4 sm:grid-cols-2">
                    <label class="text-sm font-medium text-slate-700">ISO code<input v-model="addForm.code" maxlength="3" class="mt-1 block w-full rounded-md border-slate-300 uppercase" required /></label>
                    <label class="text-sm font-medium text-slate-700">Symbol<input v-model="addForm.symbol" maxlength="10" class="mt-1 block w-full rounded-md border-slate-300" /></label>
                    <label class="text-sm font-medium text-slate-700 sm:col-span-2">Name<input v-model="addForm.name" class="mt-1 block w-full rounded-md border-slate-300" required /></label>
                </div>
                <p v-if="Object.keys(addForm.errors).length" class="mt-3 text-sm text-red-600">{{ Object.values(addForm.errors)[0] }}</p>
                <div class="mt-5 flex justify-end gap-2"><button type="button" class="rounded-md border px-4 py-2" @click="showAdd = false">Cancel</button><button class="rounded-md bg-brand-600 px-4 py-2 text-white">Add</button></div>
            </form>
        </Modal>
    </AppLayout>
</template>
