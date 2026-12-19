<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import AppLayout from '@/layouts/AppLayout.vue';
import { useTrans } from '@/composables/useTrans';
import { getCsrfToken } from '@/composables/useCsrf';
import type { BreadcrumbItem } from '@/types';
import { computed, ref } from 'vue';

const { t } = useTrans();
const props = defineProps<{
    certificate?: { id: number; ingredient_id: number; sh_number: string; issuing_body: string; issuing_body_name: string | null; issue_date: string | null; expiry_date: string; notes: string | null; original_filename: string | null };
    ingredients: Array<{ id: number; name: string; code: string | null }>;
    preselectedIngredientId?: string | null;
}>();
const isEditing = computed(() => !!props.certificate);
const form = useForm({
    ingredient_id: props.certificate?.ingredient_id ?? (props.preselectedIngredientId ? Number(props.preselectedIngredientId) : ''),
    sh_number: props.certificate?.sh_number ?? '', issuing_body: props.certificate?.issuing_body ?? 'MUI', issuing_body_name: props.certificate?.issuing_body_name ?? '',
    issue_date: props.certificate?.issue_date ?? '', expiry_date: props.certificate?.expiry_date ?? '', notes: props.certificate?.notes ?? '',
    document: null as File | null,
});
const breadcrumbs = computed<BreadcrumbItem[]>(() => [{ title: 'Dashboard', href: '/dashboard' }, { title: 'Certificates', href: '/certificates' }, { title: isEditing.value ? 'Edit' : 'Create', href: '#' }]);
const fileInput = ref<HTMLInputElement>();
function onFileChange(e: Event) { const files = (e.target as HTMLInputElement).files; if (files?.length) form.document = files[0]; }
function submit() {
    if (isEditing.value) {
        form.post(`/certificates/${props.certificate!.id}`, { _method: 'put', forceFormData: true } as any);
    } else {
        form.post('/certificates', { forceFormData: true });
    }
}

const aiLoading = ref(false);
const aiError = ref<string | null>(null);
const isImageFile = computed(() => {
    if (!form.document) return false;
    return ['image/jpeg', 'image/png'].includes(form.document.type);
});

async function extractWithAi() {
    if (!form.document || !isImageFile.value) return;
    aiLoading.value = true;
    aiError.value = null;
    try {
        const formData = new FormData();
        formData.append('image', form.document);
        const res = await fetch('/ai/extract-certificate', {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': getCsrfToken(), 'Accept': 'application/json' },
            body: formData,
        });
        if (!res.ok) {
            const err = await res.json().catch(() => ({}));
            aiError.value = err.error ?? t('AI extraction failed. Please fill in manually.');
            return;
        }
        const data = await res.json();
        if (data.sh_number)         form.sh_number         = data.sh_number;
        if (data.issuing_body)      form.issuing_body      = data.issuing_body;
        if (data.issuing_body_name) form.issuing_body_name = data.issuing_body_name;
        if (data.issue_date)        form.issue_date        = data.issue_date;
        if (data.expiry_date)       form.expiry_date       = data.expiry_date;
    } catch {
        aiError.value = t('AI service unavailable. Please fill in manually.');
    } finally {
        aiLoading.value = false;
    }
}
</script>

<template>
    <Head :title="isEditing ? t('Edit Certificate') : t('Add Certificate')" />
    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="lg:mx-auto p-4">
            <h2 class="mb-6 text-xl font-semibold text-gray-900 dark:text-gray-100">{{ isEditing ? t('Edit Certificate') : t('Add Certificate') }}</h2>
            <form @submit.prevent="submit" class="space-y-4">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Ingredient') }} *</label>
                        <select v-model="form.ingredient_id" required class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                            <option value="">{{ t('Select...') }}</option>
                            <option v-for="ing in ingredients" :key="ing.id" :value="ing.id">{{ ing.name }} {{ ing.code ? `(${ing.code})` : '' }}</option>
                        </select>
                        <p v-if="form.errors.ingredient_id" class="mt-1 text-xs text-red-600">{{ form.errors.ingredient_id }}</p>
                    </div>
                    <div class="sm:col-span-2"><label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('SH Number') }} *</label><input v-model="form.sh_number" required class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /><p v-if="form.errors.sh_number" class="mt-1 text-xs text-red-600">{{ form.errors.sh_number }}</p>
                    <div v-if="form.ingredient_id" class="mt-1">
                        <p><a :href="'https://halalmui.org/search-product?productname=' + (ingredients.find(i => i.id === form.ingredient_id)?.name ?? '')" target="_blank" class="flex items-center gap-1 text-sm text-green-500">{{ t('Find certificate number') }}<svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg></a></p>
                    </div></div>
                    <div>
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Issuing Body') }} *</label>
                        <select v-model="form.issuing_body" required class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100">
                            <option value="MUI">MUI</option><option value="LPH">LPH</option><option value="FOREIGN_HCB">Foreign HCB</option>
                        </select>
                    </div>
                    <div><label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Issuing Body Name') }}</label><input v-model="form.issuing_body_name" placeholder="e.g. LPPOM MUI, JAKIM" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></div>
                    <div><label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Issue Date') }}</label><input v-model="form.issue_date" type="date" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></div>
                    <div><label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Expiry Date') }} *</label><input v-model="form.expiry_date" type="date" required class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /><p v-if="form.errors.expiry_date" class="mt-1 text-xs text-red-600">{{ form.errors.expiry_date }}</p></div>
                    <div class="sm:col-span-2">
                        <label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Upload Document') }}</label>
                        <input ref="fileInput" type="file" accept=".pdf,.jpg,.jpeg,.png" @change="onFileChange" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm file:mr-3 file:rounded file:border-0 file:bg-emerald-50 file:px-3 file:py-1 file:text-sm file:text-emerald-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" />
                        <p v-if="isEditing && props.certificate?.original_filename" class="mt-1 text-xs text-gray-500">{{ t('Current') }}: {{ props.certificate.original_filename }}</p>
                        <p v-if="form.errors.document" class="mt-1 text-xs text-red-600">{{ form.errors.document }}</p>
                        <div v-if="isImageFile" class="mt-2 flex items-center gap-2">
                            <button type="button" @click="extractWithAi" :disabled="aiLoading" class="inline-flex items-center gap-1.5 rounded-lg bg-violet-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-violet-700 disabled:opacity-50">
                                <svg v-if="aiLoading" class="h-3.5 w-3.5 animate-spin" fill="none" viewBox="0 0 24 24"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/><path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"/></svg>
                                <svg v-else class="h-3.5 w-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.347.347A3.5 3.5 0 0112 15.5a3.5 3.5 0 01-2.45-1.003l-.347-.347z"/></svg>
                                {{ aiLoading ? t('Extracting...') : t('Extract with AI') }}
                            </button>
                            <span class="text-xs text-gray-400">{{ t('Auto-fills certificate fields from image') }}</span>
                        </div>
                        <p v-if="aiError" class="mt-1 text-xs text-amber-600">{{ aiError }}</p>
                    </div>
                    <div class="sm:col-span-2"><label class="mb-1 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ t('Notes') }}</label><textarea v-model="form.notes" rows="2" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" /></div>
                </div>
                <div class="flex gap-3 pt-4">
                    <button type="submit" :disabled="form.processing" class="rounded-lg bg-emerald-600 px-6 py-2 text-sm font-medium text-white hover:bg-emerald-700 disabled:opacity-50">{{ form.processing ? t('Loading...') : (isEditing ? t('Update') : t('Create')) }}</button>
                    <a href="/certificates" class="rounded-lg border border-gray-300 px-6 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300">{{ t('Cancel') }}</a>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
