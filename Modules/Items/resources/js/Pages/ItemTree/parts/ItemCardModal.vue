<script setup lang="ts">
import { useForm, type InertiaForm } from '@inertiajs/vue3';
import { computed, ref, shallowRef, watch } from 'vue';

import Button from '@/Components/ui/Button.vue';
import Modal from '@/Components/ui/Modal.vue';
import { can, t } from '@/lib/i18n';
import { Check, Plus, Returns } from '@/lib/icons';
import { route } from '@/lib/route';

import { emptyProduct, productContext, savedProduct, toRequestBody } from '../../Product/parts/productForm';
import type { ProductContext, ProductEditData, ProductForm, ProductFormOptions } from '../../Product/parts/types';
import ProductFields from '../../Product/ProductFields.vue';
import { getJson, type CardRequest } from './types';

/**
 * The item card of the tree is the item page's card itself (ProductFields): the same data
 * (Support\ProductFormData), the same rules (ProductRequest) and the same save (ProductService).
 * It saves without leaving the tree; the tree then shows the saved item and opens it again.
 */
const props = defineProps<{
    /** What to open; a new object opens the card again. */
    request: CardRequest | null;
    /** The tree's selected category: a new item goes into it. */
    context: { categoryId: number | null };
}>();

const open = defineModel<boolean>('open', { required: true });
/** The tab the card is on; it stays after a save. */
const tab = defineModel<string>('tab', { default: 'general' });
const emit = defineEmits<{ create: [] }>();

const loading = ref(false);
const failed = ref(false);
const options = shallowRef<ProductFormOptions | null>(null);
const fieldsContext = shallowRef<ProductContext>(productContext(null));
const form = shallowRef<InertiaForm<ProductForm>>(useForm<ProductForm>(emptyProduct()));
/** A new form mounts new fields, so nothing of the previous item stays in them. */
const loaded = ref(0);
const productId = computed(() => fieldsContext.value.productId);

async function load(request: CardRequest): Promise<void> {
    loading.value = true;
    failed.value = false;

    try {
        if (request.productId) {
            const data = await getJson<ProductEditData>(route('products.tree.items.edit', request.productId));

            options.value = data.options;
            fieldsContext.value = productContext(data);
            form.value = useForm<ProductForm>(savedProduct(data.product));
        } else {
            const data = await getJson<{ options: ProductFormOptions }>(route('products.tree.items.create'));
            const categoryId = request.underCategory ? request.categoryId : (request.categoryId ?? props.context.categoryId);

            options.value = data.options;
            fieldsContext.value = productContext(null);
            form.value = useForm<ProductForm>({ ...emptyProduct(), category_id: categoryId ? [categoryId] : [] });
        }

        if (!tabs.includes(request.tab ?? tab.value)) tab.value = 'general';
        else if (request.tab) tab.value = request.tab;
        loaded.value++;
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}

/** The card's tabs (ProductFields); an unknown one opens the first. */
const tabs = ['general', 'variations', 'price', 'inventory', 'accessories', 'cutting_recipes', 'store'];

watch(
    () => props.request,
    (request) => {
        if (request) void load(request);
    },
);

function submit(): void {
    const current = form.value;

    if (current.processing) return;

    const url = productId.value ? route('products.tree.items.update', productId.value) : route('products.tree.items.store');

    current
        .transform((data) => toRequestBody(data as ProductForm, productId.value ? { _method: 'put' } : {}) as never)
        .post(url, { forceFormData: true, preserveState: true, preserveScroll: true });
}
</script>

<template>
    <Modal v-model:open="open" :title="productId ? t('Edit Item') : t('New Item')" width="max-w-6xl">
        <p v-if="loading && !options" class="py-10 text-center text-sm text-muted">{{ t('Loading...') }}</p>
        <p v-else-if="failed" class="py-10 text-center text-sm text-danger">{{ t('The card could not be loaded.') }}</p>

        <form v-else-if="options" id="item-card-form" :class="{ 'opacity-60': loading }" @submit.prevent="submit">
            <ProductFields :key="loaded" v-model:tab="tab" :form="form" :options="options" :context="fieldsContext" collapsed />
        </form>

        <template #footer>
            <Button v-if="can('Product Create')" @click="emit('create')"><Plus class="size-4" />{{ t('New') }}</Button>
            <Button @click="open = false"><Returns class="size-4" />{{ t('Back') }}</Button>
            <Button variant="primary" type="submit" form="item-card-form" :loading="form.processing" :disabled="!options"><Check class="size-4" />{{ t('Save') }}</Button>
        </template>
    </Modal>
</template>
