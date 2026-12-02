<?php

namespace Modules\Accounting\Entities\Concerns;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * مرفقات المستند (صور وملفات): مجموعة الوسائط attachments على قرص accounting. الموديل يطبق
 * HasMedia. النموذج في Pages/parts/attachments، والتحقق في ValidatesAttachments.
 */
trait HasAttachments
{
    use InteractsWithMedia;

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('attachments')->useDisk('accounting');
    }

    /**
     * ما تعرضه الصفحة عن كل مرفق محفوظ.
     *
     * @return list<array{id: int, url: string, name: string, extension: string, size: string, is_image: bool}>
     */
    public function attachmentRows(): array
    {
        return $this->getMedia('attachments')->map(fn (Media $media): array => [
            'id' => $media->id,
            'url' => $media->getUrl(),
            'name' => $media->name,
            'extension' => $media->extension,
            'size' => $media->human_readable_size,
            'is_image' => in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true),
        ])->values()->all();
    }

    /**
     * ملفات جديدة، ومعرفات المحذوفة، وترتيب المحفوظة. تُستدعى داخل معاملة حفظ المستند: فشل رفع
     * ملف يلغي الحفظ كله، والملفات المحذوفة لا تُمسح من القرص الا بعد نجاحه.
     *
     * @param  array{files?: array<int, mixed>, removed?: array<int, int|string>, order?: array<int, int|string>}  $changes
     */
    public function syncAttachments(array $changes): void
    {
        $saved = $this->getMedia('attachments');
        $removed = $saved->whereIn('id', array_map('intval', $changes['removed'] ?? []));
        $order = array_values(array_intersect(array_map('intval', $changes['order'] ?? []), $saved->pluck('id')->all()));

        if ($order !== []) {
            Media::setNewOrder($order);
        }

        foreach ($changes['files'] ?? [] as $file) {
            if ($file instanceof UploadedFile) {
                $this->addAttachment($file);
            }
        }

        if ($removed->isNotEmpty()) {
            DB::afterCommit(function () use ($removed): void {
                $removed->each->delete();
                $this->unsetRelation('media');
            });
        }

        $this->unsetRelation('media');
    }

    private function addAttachment(UploadedFile $file): void
    {
        $original = $file->getClientOriginalName();
        $name = Str::contains($original, '.') ? Str::beforeLast($original, '.') : $original;
        $stored = ltrim(Str::limit(Str::slug($name), 60, '').'-'.Str::random(20), '-');

        $this->addMedia($file)
            ->usingName(Str::limit($name, 200, ''))
            ->usingFileName($stored.'.'.strtolower($file->getClientOriginalExtension()))
            ->toMediaCollection('attachments');
    }
}
