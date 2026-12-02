import type { InertiaForm } from '@inertiajs/vue3';

/** A saved file of a document (HasAttachments::attachmentRows). */
export interface Attachment {
    id: number;
    url: string;
    name: string;
    extension: string;
    size: string;
    is_image: boolean;
}

/** The part of a document form that ValidatesAttachments reads. */
export interface AttachmentFields {
    /** New files; saved ones the user removes or reorders. */
    attachments: File[];
    removed_attachments: number[];
    attachment_order: number[];
}

/** Most new files of one save (PHP `max_file_uploads`; more would be dropped in silence). */
export const MAX_ATTACHMENTS = 20;

/** The server's ValidatesAttachments::ATTACHMENT_EXTENSIONS. */
export const ATTACHMENT_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'zip', 'rar', 'dwg', 'dxf'];

export function noAttachmentChanges(): AttachmentFields {
    return { attachments: [], removed_attachments: [], attachment_order: [] };
}

/** How many files the document has after the open changes. */
export function attachmentCount(form: AttachmentFields, existing: Attachment[] = []): number {
    return existing.filter((file) => !form.removed_attachments.includes(file.id)).length + form.attachments.length;
}

/**
 * Sends a document form with its files. Files go as multipart, which only POST carries (the method
 * travels as `_method`), and the rest goes beside them as one JSON field: PHP drops the fields
 * after `max_input_vars`, so a long order sent field by field would lose lines.
 */
export function submitWithAttachments<T extends AttachmentFields>(form: InertiaForm<T>, method: 'post' | 'put', url: string): void {
    const hasFiles = form.attachments.length > 0;

    form.transform((data) => {
        if (!hasFiles) return data;

        const { attachments, ...rest } = data;

        return { _method: method, form_json: JSON.stringify(rest), attachments };
    });

    if (hasFiles) form.post(url, { preserveScroll: true, forceFormData: true });
    else form[method](url, { preserveScroll: true });
}
