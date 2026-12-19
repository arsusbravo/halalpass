<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useTrans } from '@/composables/useTrans';
import { getCsrfToken } from '@/composables/useCsrf';
import { type BreadcrumbItem } from '@/types';
import { computed, ref } from 'vue';

const { t } = useTrans();

const form = useForm({
    names: ''
});

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Ingredients', href: '/ingredients' },
    { title: 'Bulk Add', href: '#' },
];

const ingredientCount = computed(() => {
    if (!form.names.trim()) return 0;
    return form.names.trim().split('\n').filter(line => line.trim()).length;
});

const previewNames = computed(() => {
    if (!form.names.trim()) return [];
    return form.names.trim().split('\n').filter(line => line.trim()).map(line => line.trim());
});

type BulkClassification = { risk_level: string; reason: string; error?: boolean };
const bulkClassifications = ref<Record<string, BulkClassification>>({});
const bulkClassifying = ref(false);
const bulkClassifyProgress = ref(0);

async function classifyAllWithAi() {
    const names = previewNames.value;
    if (names.length === 0) return;
    bulkClassifying.value = true;
    bulkClassifyProgress.value = 0;
    bulkClassifications.value = {};
    for (let i = 0; i < names.length; i++) {
        const name = names[i];
        try {
            const res = await fetch('/ai/classify-ingredient', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': getCsrfToken(), 'Accept': 'application/json' },
                body: JSON.stringify({ name }),
            });
            if (res.ok) {
                const data = await res.json();
                bulkClassifications.value[name] = { risk_level: data.risk_level, reason: data.reason };
            } else {
                bulkClassifications.value[name] = { risk_level: '', reason: '', error: true };
            }
        } catch {
            bulkClassifications.value[name] = { risk_level: '', reason: '', error: true };
        }
        bulkClassifyProgress.value = Math.round(((i + 1) / names.length) * 100);
    }
    bulkClassifying.value = false;
}

const riskBadgeClass: Record<string, string> = {
    no_risk:     'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
    low_risk:    'bg-blue-100 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300',
    medium_risk: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
    high_risk:   'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300',
};

function submit() {
    form.post('/ingredients/bulk');
}
</script>

<template>
    <Head :title="t('Bulk Add Ingredients')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="lg:mx-auto lg:max-w-xl p-4">
            <h2 class="mb-2 text-xl font-semibold text-gray-900 dark:text-gray-100">{{ t('Bulk Add Ingredients') }}</h2>
            <p class="mb-6 text-sm text-gray-500">{{ t('Add multiple ingredients at once. Enter one ingredient name per line.') }}</p>

            <form @submit.prevent="submit" class="space-y-5">
                <!-- Textarea -->
                <div>
                    <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Ingredient Names') }} *</label>
                    <textarea
                        v-model="form.names"
                        rows="10"
                        required
                        :placeholder="t('Tepung Terigu\nMinyak Goreng\nGaram\nGula Pasir\nMSG\nKecap Manis\nBawang Putih\nCabai Merah')"
                        class="w-full rounded-lg border border-gray-300 px-3 py-2 font-mono text-sm leading-relaxed dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                    />
                    <p v-if="form.errors.names" class="mt-1 text-xs text-red-600">{{ form.errors.names }}</p>
                    <p class="mt-1 text-xs text-gray-400">{{ t('One ingredient per line. Empty lines are ignored.') }}</p>
                </div>

                <!-- Preview -->
                <div v-if="ingredientCount > 0" class="rounded-lg border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-800/50">
                    <div class="mb-3 flex items-center justify-between gap-2">
                        <p class="text-sm font-semibold text-gray-700 dark:text-gray-300">{{ t('Preview') }}</p>
                        <div class="flex items-center gap-2">
                            <span class="rounded-full bg-emerald-100 px-2.5 py-0.5 text-xs font-semibold text-emerald-700 dark:bg-emerald-900 dark:text-emerald-300">
                                {{ ingredientCount }} {{ t('ingredients') }}
                            </span>
                            <button
                                type="button"
                                @click="classifyAllWithAi"
                                :disabled="bulkClassifying"
                                class="inline-flex items-center gap-1.5 rounded-lg border border-violet-300 px-3 py-1 text-xs font-medium text-violet-700 hover:bg-violet-50 disabled:opacity-50 dark:border-violet-700 dark:text-violet-400 dark:hover:bg-violet-950/30"
                            >
                                <svg v-if="bulkClassifying" class="h-3 w-3 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
                                {{ bulkClassifying ? `${bulkClassifyProgress}%` : t('Classify with AI') }}
                            </button>
                        </div>
                    </div>

                    <!-- Progress bar -->
                    <div v-if="bulkClassifying" class="mb-3 h-1.5 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700">
                        <div class="h-full rounded-full bg-violet-500 transition-all duration-300" :style="{ width: bulkClassifyProgress + '%' }" />
                    </div>

                    <div class="max-h-48 space-y-1 overflow-y-auto">
                        <div v-for="(name, i) in previewNames" :key="i" class="flex items-center gap-2 text-sm">
                            <span class="w-6 shrink-0 text-right text-xs text-gray-400">{{ i + 1 }}.</span>
                            <span class="flex-1 text-gray-700 dark:text-gray-300">{{ name }}</span>
                            <span
                                v-if="bulkClassifications[name]?.risk_level"
                                :class="['shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold', riskBadgeClass[bulkClassifications[name].risk_level]]"
                                :title="bulkClassifications[name].reason"
                            >
                                {{ bulkClassifications[name].risk_level.replace('_', ' ') }}
                            </span>
                            <span v-else-if="bulkClassifications[name]?.error" class="shrink-0 text-xs text-red-400">?</span>
                        </div>
                    </div>
                </div>

                <!-- Submit -->
                <div class="flex gap-3 pt-2">
                    <button type="submit" :disabled="form.processing || ingredientCount === 0" class="rounded-lg bg-emerald-600 px-6 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50">
                        {{ form.processing ? t('Creating...') : t('Create :count Ingredients', { count: ingredientCount }) }}
                    </button>
                    <a href="/ingredients" class="rounded-lg border border-gray-300 px-6 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300">{{ t('Cancel') }}</a>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
