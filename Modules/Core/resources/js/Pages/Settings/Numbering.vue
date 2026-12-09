<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';

import FormActions from '@/Components/form/FormActions.vue';
import type { Option } from '@/Components/form/SelectInput.vue';
import SelectInput from '@/Components/form/SelectInput.vue';
import TextInput from '@/Components/form/TextInput.vue';
import Toggle from '@/Components/form/Toggle.vue';
import Alert from '@/Components/ui/Alert.vue';
import Card from '@/Components/ui/Card.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { can, t } from '@/lib/i18n';
import { route } from '@/lib/route';

defineOptions({ layout: AdminLayout });

type NumberingRow = {
    type: string;
    label: string;
    default_prefix: string;
    has_branch: boolean;
    prefix: string;
    digits: number;
    reset: string;
    per_branch: boolean;
    example: string;
};

/** Numbering of each document type: prefix, digits, when the counter restarts, one counter per branch. */
const props = defineProps<{ types: NumberingRow[]; resetOptions: Option[] }>();

const form = useForm({
    types: props.types.map(({ type, prefix, digits, reset, per_branch }) => ({ type, prefix, digits, reset, per_branch })),
});

const errorOf = (index: number, field: string): string | undefined => (form.errors as Record<string, string | undefined>)[`types.${index}.${field}`];

/** The first number with the row's current values, as the server composes it. */
function example(index: number): string {
    const row = form.types[index];
    const now = new Date();
    const period = row.reset === 'yearly' ? `${now.getFullYear()}` : row.reset === 'monthly' ? `${now.getFullYear()}${String(now.getMonth() + 1).padStart(2, '0')}` : '';
    const digits = Math.min(Math.max(Number(row.digits) || 0, 1), 10);

    return [row.prefix.toUpperCase(), row.per_branch && props.types[index].has_branch ? 'B1' : '', period, '1'.padStart(digits, '0')].filter((part) => part !== '').join('-');
}

function submit(): void {
    form.put(route('settings.numbering.update'), { preserveScroll: true });
}
</script>

<template>
    <PageHeader :title="t('Numbering Settings')" />
    <form @submit.prevent="submit">
        <Card>
            <Alert tone="info" class="mb-4">{{ t('Changes apply to new documents only; documents already saved keep their numbers.') }}</Alert>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="border-b border-line text-start text-muted">
                            <th class="px-2 py-2 text-start font-medium">{{ t('Document') }}</th>
                            <th class="px-2 py-2 text-start font-medium">{{ t('Prefix') }}</th>
                            <th class="px-2 py-2 text-start font-medium">{{ t('Number of digits') }}</th>
                            <th class="px-2 py-2 text-start font-medium">{{ t('Restart numbering') }}</th>
                            <th class="px-2 py-2 text-start font-medium">{{ t('Counter per branch') }}</th>
                            <th class="px-2 py-2 text-start font-medium">{{ t('Example') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="(row, index) in form.types" :key="row.type" class="border-b border-line align-top last:border-0">
                            <td class="px-2 py-2 font-medium text-ink">{{ types[index].label }}</td>
                            <td class="w-36 px-2 py-2">
                                <TextInput v-model="row.prefix" dir="ltr" :maxlength="20" :placeholder="types[index].default_prefix" :error="errorOf(index, 'prefix')" :disabled="!can('Document Numbering Update')" />
                            </td>
                            <td class="w-28 px-2 py-2">
                                <TextInput v-model.number="row.digits" type="number" min="3" max="10" dir="ltr" :error="errorOf(index, 'digits')" :disabled="!can('Document Numbering Update')" />
                            </td>
                            <td class="w-40 px-2 py-2">
                                <SelectInput v-model="row.reset" :options="resetOptions" :error="errorOf(index, 'reset')" :disabled="!can('Document Numbering Update')" />
                            </td>
                            <td class="px-2 py-2 pt-3">
                                <Toggle v-if="types[index].has_branch" v-model="row.per_branch" :aria-label="t('Counter per branch')" :disabled="!can('Document Numbering Update')" />
                                <span v-else class="text-muted">—</span>
                            </td>
                            <td class="px-2 py-2 pt-3"><bdi class="font-mono text-ink" dir="ltr">{{ example(index) }}</bdi></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Card>
        <FormActions v-if="can('Document Numbering Update')" :processing="form.processing" />
    </form>
</template>
