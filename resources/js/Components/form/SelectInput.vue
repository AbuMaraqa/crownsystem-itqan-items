<script setup lang="ts">
/**
 * A form's select: `SelectBox` (searchable, see there) with its label, error and hint.
 *
 *   <SelectInput v-model="form.unit_id" :label="t('Unit')" :options="units" :placeholder="t('None')" :error="form.errors.unit_id" />
 */
import { useId } from 'vue';

import Field from './Field.vue';
import SelectBox from './SelectBox.vue';

export interface Option {
    value: string | number;
    label: string;
    /** 'group': a price group to open, 'back': the way out of it (Support\ItemSearch::picker()). */
    kind?: string;
    group_id?: number;
    items?: number;
    /** It matches the whole typed code. */
    exact?: boolean;
}

defineProps<{
    label?: string;
    error?: string;
    hint?: string;
    required?: boolean;
    options: Option[];
    /** Text of the empty choice. Without it a value must be chosen. */
    placeholder?: string;
    disabled?: boolean;
    /** Also search the option value (a code). */
    matchValue?: boolean;
}>();

const model = defineModel<string | number | null>();
const id = useId();
</script>

<template>
    <Field :id="id" :label="label" :error="error" :hint="hint" :required="required">
        <SelectBox :id="id" v-model="model" :options="options" :placeholder="placeholder" :disabled="disabled" :invalid="!!error" :match-value="matchValue" />
    </Field>
</template>
