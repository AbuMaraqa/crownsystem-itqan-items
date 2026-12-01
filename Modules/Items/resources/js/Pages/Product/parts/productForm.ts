import type { ProductContext, ProductEditData, ProductForm, ProductRowFields, VariationRow } from './types';

/** An empty set of the fields an item and a variation share. */
export function emptyRow(): ProductRowFields {
    return {
        name: '',
        slug: '',
        short_description: '',
        description: '',
        sku: '',
        barcode: '',
        base_price: '',
        max_limit: '',
        min_limit_1: '',
        min_limit_2: '',
        category_id: [],
        image: null,
        gallery: [],
        images: [],
        gallery_images: [],
        removed_image: [],
        removed_gallery: [],
    };
}

/** A new item. */
export function emptyProduct(): ProductForm {
    return {
        ...emptyRow(),
        weight_per_meter: '',
        length: '',
        pricing_type: 'simple',
        item_type_profile_id: null,
        bundle_count: '',
        profile_thickness: null,
        is_open_profile: null,
        area: '',
        item_type: 'goods',
        service_kind: 'general',
        service_cost_source: 'internal',
        revenue_account_id: null,
        cost_account_id: null,
        site_area: '',
        shelf: '',
        synonym_product_id: null,
        supplier_ids: [],
        brand_id: null,
        unit_id: null,
        tags: [],
        labels: [],
        manufacturers: [],
        branches: [],
        addons: [],
        accessories: [],
        cutting_recipes: [],
        variations: [],
        attributes: {},
    };
}

/** The saved row as a form row: the server sends no file fields or removal lists. */
export function withUploadState<T extends object>(row: T): T & Pick<ProductRowFields, 'image' | 'gallery' | 'removed_image' | 'removed_gallery'> {
    return { ...row, image: null, gallery: [], removed_image: [], removed_gallery: [] };
}

/** A saved item as form values (the Edit page and the item tree's card). */
export function savedProduct(product: ProductEditData['product']): ProductForm {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    const { id: _id, variations, attributes, ...values } = product;

    return {
        ...withUploadState(values),
        variations: variations.map((row) => withUploadState(row)),
        attributes: Array.isArray(attributes) ? {} : attributes,
    } as ProductForm;
}

/** What the fields know beyond the form: of a saved item, or of a new one (no data). */
export function productContext(data: ProductEditData | null): ProductContext {
    if (!data) {
        return { productId: null, lookupRoute: 'products.lookup', labels: {}, madeFrom: [], stock: null, stockLinks: [], variantStock: {} };
    }

    return {
        productId: data.product.id,
        lookupRoute: 'products.edit-lookup',
        labels: Array.isArray(data.labels) ? {} : data.labels,
        madeFrom: data.madeFrom,
        stock: data.stock,
        stockLinks: data.stockLinks,
        variantStock: Array.isArray(data.variantStock) ? {} : data.variantStock,
    };
}

export const isWeight = (form: Pick<ProductForm, 'pricing_type'>): boolean => form.pricing_type === 'weight';

export const isService = (form: Pick<ProductForm, 'item_type'>): boolean => form.item_type === 'service';

function isFile(value: unknown): value is File {
    return typeof File !== 'undefined' && value instanceof File;
}

function files(value: File | File[] | null): File[] {
    return (Array.isArray(value) ? value : [value]).filter(isFile);
}

/** What a weight item does not show, so the form does not send it (the server drops it too). Its colours are variations. */
const COMMERCE = ['tags', 'labels', 'brand_id', 'manufacturers', 'addons'] as const;

/**
 * The request body: everything but the files as one JSON field (see ProductRequest), the files under
 * their own form paths so a file's error comes back on its field.
 */
export function toRequestBody(data: ProductForm, extra: Record<string, unknown> = {}): Record<string, unknown> {
    // eslint-disable-next-line @typescript-eslint/no-unused-vars
    const { image, gallery, images: _images, gallery_images: _galleryImages, attributes: _attributes, variations, ...rest } = data;
    const variationFiles: Record<number, { image?: File; gallery?: File[] }> = {};

    const rows = variations.map((row: VariationRow, index: number) => {
        // eslint-disable-next-line @typescript-eslint/no-unused-vars
        const { image: rowImage, gallery: rowGallery, images: _rowImages, gallery_images: _rowGallery, ...fields } = row;
        const [first] = files(rowImage);
        const many = files(rowGallery);

        if (first || many.length) {
            variationFiles[index] = { ...(first ? { image: first } : {}), ...(many.length ? { gallery: many } : {}) };
        }

        return fields;
    });

    const payload: Record<string, unknown> = { ...rest, variations: rows };

    if (isWeight(data)) {
        for (const key of COMMERCE) delete payload[key];
    }

    const [mainImage] = files(image);

    return {
        ...extra,
        payload: JSON.stringify(payload),
        ...(mainImage ? { image: mainImage } : {}),
        gallery: files(gallery),
        variations: variationFiles,
    };
}
