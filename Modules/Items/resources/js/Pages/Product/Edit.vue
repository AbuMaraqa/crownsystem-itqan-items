<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';

import FormActions from '@/Components/form/FormActions.vue';
import PageHeader from '@/Components/ui/PageHeader.vue';
import AdminLayout from '@/Layouts/AdminLayout.vue';
import { t } from '@/lib/i18n';
import { route } from '@/lib/route';

import { productContext, savedProduct, toRequestBody } from './parts/productForm';
import type { ProductEditData, ProductForm } from './parts/types';
import ProductFields from './ProductFields.vue';

defineOptions({ layout: AdminLayout });

const props = defineProps<ProductEditData>();

const form = useForm<ProductForm>(savedProduct(props.product));
const context = productContext(props);

function submit(): void {
    if (form.processing) return;

    form.transform((data) => toRequestBody(data as ProductForm, { _method: 'put' }) as never).post(route('products.update', props.product.id), { forceFormData: true });
}
</script>

<template>
    <PageHeader :title="t('Edit Product')" :parents="[{ title: t('Products List'), href: route('products.index') }]" />
    <form @submit.prevent="submit">
        <ProductFields :form="form" :options="options" :context="context" collapsed />
        <FormActions :processing="form.processing" :cancel-href="route('products.index')" />
    </form>
</template>
