<?php

namespace Modules\Accounting\Http\Requests\Admin\Concerns;

use Illuminate\Http\UploadedFile;

/**
 * مرفقات مستند في طلب حفظه (Pages/parts/attachments). مع ملفات جديدة يصل النموذج نصاً واحداً
 * (form_json) بجانبها: حقوله مفردةً تتجاوز max_input_vars في الطلبيات الكبيرة فتسقط سطور منها.
 */
trait ValidatesAttachments
{
    /** الانواع المسموحة: لا html ولا svg ولا ملفات تنفيذية، فالملفات تُفتح من الموقع نفسه. */
    public const ATTACHMENT_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'csv', 'ppt', 'pptx', 'txt', 'zip', 'rar', 'dwg', 'dxf',
    ];

    /** حد max_file_uploads في PHP: ما زاد عنه يسقط بلا خطأ. */
    public const MAX_ATTACHMENTS = 20;

    private const ATTACHMENT_KEYS = ['attachments', 'removed_attachments', 'attachment_order'];

    protected function prepareForValidation(): void
    {
        $form = json_decode((string) $this->input('form_json'), true);

        if (! is_array($form)) {
            return;
        }

        // ما تفعله وسائط Laravel بالحقول العادية: نص بلا فراغات، والفارغ null.
        array_walk_recursive($form, function (mixed &$value): void {
            if (is_string($value)) {
                $value = trim($value);
                $value = $value === '' ? null : $value;
            }
        });

        unset($form['attachments']);
        $this->merge($form);
    }

    /**
     * @return array<string, mixed>
     */
    protected function attachmentsRules(): array
    {
        return [
            'attachments' => ['nullable', 'array', 'max:'.self::MAX_ATTACHMENTS],
            'attachments.*' => ['file', 'extensions:'.implode(',', self::ATTACHMENT_EXTENSIONS), 'max:20480'],
            'removed_attachments' => ['nullable', 'array'],
            'removed_attachments.*' => ['integer'],
            'attachment_order' => ['nullable', 'array'],
            'attachment_order.*' => ['integer'],
        ];
    }

    /**
     * كل ملف مرفوض يُسمى باسمه في رسالته.
     *
     * @return array<string, string>
     */
    protected function attachmentsAttributes(): array
    {
        $names = ['attachments' => __('Order Attachments')];

        foreach ((array) $this->file('attachments', []) as $index => $file) {
            $names["attachments.{$index}"] = $file instanceof UploadedFile ? '«'.$file->getClientOriginalName().'»' : __('File');
        }

        return $names;
    }

    /**
     * ما يقرؤه HasAttachments::syncAttachments.
     *
     * @return array{files: array<int, mixed>, removed: array<int, int>, order: array<int, int>}
     */
    protected function attachmentChanges(): array
    {
        $data = $this->validated();

        return [
            'files' => array_values((array) $this->file('attachments', [])),
            'removed' => (array) ($data['removed_attachments'] ?? []),
            'order' => (array) ($data['attachment_order'] ?? []),
        ];
    }
}
