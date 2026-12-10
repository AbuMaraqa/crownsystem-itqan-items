<?php

namespace Modules\Items\Services;

use Illuminate\Support\Facades\DB;
use Modules\Items\Support\ItemCode;
use Modules\Items\Support\Search\ItemsSearchIndex;

/**
 * إعادة ترقيم الكتالوج القائم الى الترقيم الموحّد (ItemCode)، مرة واحدة بعد النشر:
 *
 * 1. لون التصنيف بلا رقم يأخذ رقمه في تصنيفه.
 * 2. الصنف الذي ليس رقمه رقم شجرة تحت تصنيفه (مثل SKU-AB12CD34) يأخذ رقماً جديداً تحت
 *    تصنيفه الأول (وبلا تصنيف مرقّم تحت UNFILED). رقم الشجرة الصحيح يبقى ولو بثلاث خانات.
 * 3. صنف اللون رقم صنفه ثم رقم لون التصنيف؛ والمتغيّر العادي يتبع رقم صنفه.
 *
 * الرقم القديم يبقى باركوداً إضافياً للصنف، فيُعثر عليه بالبحث والقراءة. التشغيل الثاني لا
 * يغيّر شيئاً. الكتابة بـ SQL مباشر (MySQL وPostgreSQL) على دفعات، ثم يُحدَّث فهرس البحث.
 */
class ItemRenumberService
{
    private const CHUNK = 500;

    private const EXAMPLES = 10;

    public function __construct(
        private readonly LegacyBarcodeWriter $barcodes,
        private readonly ItemsSearchIndex $index,
    ) {}

    /**
     * @return array{colour_groups: int, items: array<int, array{0: string, 1: string}>, colours: array<int, array{0: string, 1: string}>, variations: array<int, array{0: string, 1: string}>, barcodes: int}
     *                                                                                                                                                                                                         الأرقام: معرّف الصنف => [القديم، الجديد]
     */
    public function plan(): array
    {
        return $this->build(ItemCode::numberColours(dryRun: true));
    }

    /**
     * ينفّذ الخطة في معاملة واحدة ثم يحدّث فهرس البحث.
     *
     * @return array{colour_groups: int, items: array<int, array{0: string, 1: string}>, colours: array<int, array{0: string, 1: string}>, variations: array<int, array{0: string, 1: string}>, barcodes: int}
     */
    public function execute(): array
    {
        $report = DB::transaction(function (): array {
            $numbered = ItemCode::numberColours();
            $report = $this->build([]);
            $report['colour_groups'] = count($numbered);

            $changes = $report['items'] + $report['colours'] + $report['variations'];

            // الأرقام المؤقتة أولاً، فلا يصطدم رقم جديد برقم قديم لصنف آخر يتغيّر بعده.
            $this->writeSkus(array_map(fn (array $pair): string => '~renumber-', $changes), true);
            $this->writeSkus(array_map(fn (array $pair): string => $pair[1], $changes));
            $report['barcodes'] = $this->keepOldNumbers($changes);

            return $report;
        });

        $ids = array_keys($report['items'] + $report['colours'] + $report['variations']);

        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $this->index->refreshProducts($chunk);
        }

        return $report;
    }

    /**
     * @param  array<int, int>  $predicted  أرقام ألوان التصنيفات التي لم تُكتب بعد
     * @return array{colour_groups: int, items: array<int, array{0: string, 1: string}>, colours: array<int, array{0: string, 1: string}>, variations: array<int, array{0: string, 1: string}>, barcodes: int}
     */
    private function build(array $predicted): array
    {
        $items = $this->planItems();
        [$colours, $variations] = $this->planChildren($items, $predicted);

        return [
            'colour_groups' => count($predicted),
            'items' => $items,
            'colours' => $colours,
            'variations' => $variations,
            'barcodes' => 0,
        ];
    }

    /**
     * الأصناف (بلا أب) التي ليس رقمها رقم شجرة تحت أحد تصنيفاتها.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function planItems(): array
    {
        $products = $this->table('products');
        $pivot = $this->table('products_categories');
        $categories = $this->table('categories');
        $counters = [];
        $changes = [];

        DB::table($products)
            ->whereNull('parent_id')
            ->whereNull('deleted_at')
            ->select(['id', 'sku'])
            ->chunkById(self::CHUNK, function ($rows) use ($pivot, $categories, &$counters, &$changes): void {
                $codes = DB::table($pivot)
                    ->join($categories, $categories.'.id', '=', $pivot.'.category_id')
                    ->whereIn($pivot.'.product_id', $rows->pluck('id'))
                    ->whereNull($categories.'.deleted_at')
                    ->whereNotNull($categories.'.code')
                    ->where($categories.'.code', '!=', '')
                    ->orderBy($pivot.'.id')
                    ->get([$pivot.'.product_id', $categories.'.code'])
                    ->groupBy('product_id')
                    ->map(fn ($group): array => $group->pluck('code')->map(fn ($code): string => trim((string) $code))->all());

                foreach ($rows as $row) {
                    $sku = (string) $row->sku;
                    $own = $codes->get($row->id, []);

                    $proper = $own === []
                        ? ItemCode::isUnfiled($sku)
                        : collect($own)->contains(fn (string $code): bool => ItemCode::isTreeNumber($sku, $code));

                    if ($proper) {
                        continue;
                    }

                    $code = $own[0] ?? ItemCode::UNFILED;
                    $counters[$code] ??= ItemCode::lastSequence($code, ItemCode::ITEM_DIGITS);
                    $next = ItemCode::sequence($code, ++$counters[$code], ItemCode::ITEM_DIGITS) ?? throw ItemCode::full($code);

                    $changes[(int) $row->id] = [$sku, $next];
                }
            }, 'id');

        return $changes;
    }

    /**
     * أبناء الأصناف: صنف اللون رقم صنفه (الجديد ان تغيّر) ثم رقم لون تصنيفه، والمتغيّر العادي يتبع
     * رقم صنفه. الرقم الذي يحمله صنف آخر لا يتغيّر يأخذ لاحقة (ItemCode::unique).
     *
     * @param  array<int, array{0: string, 1: string}>  $items
     * @param  array<int, int>  $predicted
     * @return array{0: array<int, array{0: string, 1: string}>, 1: array<int, array{0: string, 1: string}>}
     */
    private function planChildren(array $items, array $predicted): array
    {
        $products = $this->table('products');
        $groupsTable = $this->table('category_finishes');
        $categories = $this->table('categories');
        $pivot = $this->table('products_categories');

        $groups = DB::table($groupsTable)
            ->join($categories, $categories.'.id', '=', $groupsTable.'.category_id')
            ->get([$groupsTable.'.id', $groupsTable.'.category_id', $groupsTable.'.number', $categories.'.code'])
            ->keyBy('id');

        $candidates = [];
        $kinds = [];

        DB::table($products.' as child')
            ->join($products.' as parent', 'parent.id', '=', 'child.parent_id')
            ->whereNull('child.deleted_at')
            ->select(['child.id', 'child.sku', 'child.parent_id', 'child.category_finish_id', 'parent.sku as parent_sku'])
            ->chunkById(self::CHUNK, function ($rows) use ($items, $predicted, $groups, $pivot, &$candidates, &$kinds): void {
                $parentCategories = DB::table($pivot)
                    ->whereIn('product_id', $rows->pluck('parent_id')->unique())
                    ->get(['product_id', 'category_id'])
                    ->groupBy('product_id')
                    ->map(fn ($group): array => $group->pluck('category_id')->map(fn ($id): int => (int) $id)->all());

                foreach ($rows as $row) {
                    $sku = (string) $row->sku;
                    $oldParent = (string) $row->parent_sku;
                    $parentSku = $items[(int) $row->parent_id][1] ?? $oldParent;
                    $group = $row->category_finish_id ? $groups->get($row->category_finish_id) : null;

                    if ($group) {
                        $number = $group->number ?? ($predicted[(int) $group->id] ?? null);

                        if ($number === null) {
                            continue;
                        }

                        $own = in_array((int) $group->category_id, $parentCategories->get($row->parent_id, []), true);
                        $candidate = ItemCode::colour($parentSku, (int) $number, (string) $group->code, $own);
                        $kind = 'colours';
                    } else {
                        $kind = 'variations';

                        if (str_starts_with($sku, $parentSku.'-')) {
                            continue;
                        }

                        $candidate = ItemCode::rebase($sku, $oldParent, $parentSku) ?? $parentSku.'-?';
                    }

                    // الرقم الحالي هو المتوقع، او المتوقع بلاحقة لأن صنفاً آخر يحمله: لا تغيير.
                    if ($sku === $candidate) {
                        continue;
                    }

                    if (preg_match('/^'.preg_quote($candidate, '/').'-\d+$/', $sku) === 1 && ! $this->isFree($candidate, (int) $row->id)) {
                        continue;
                    }

                    $candidates[(int) $row->id] = [$sku, $candidate, $parentSku];
                    $kinds[(int) $row->id] = $kind;
                }
            }, 'child.id', 'id');

        return $this->resolve($candidates, $kinds);
    }

    /**
     * يحل تصادم الأرقام: رقم يحمله صنف لا يتغيّر (أو أُعطي لصنف قبله في هذا التشغيل) يأخذ
     * لاحقة. المتغيّر العادي بلا رقم سابق يأخذ التسلسل التالي تحت صنفه.
     *
     * @param  array<int, array{0: string, 1: string, 2: string}>  $candidates
     * @param  array<int, string>  $kinds
     * @return array{0: array<int, array{0: string, 1: string}>, 1: array<int, array{0: string, 1: string}>}
     */
    private function resolve(array $candidates, array $kinds): array
    {
        $products = $this->table('products');
        $result = ['colours' => [], 'variations' => []];
        $assigned = [];
        $variantCounters = [];

        foreach (array_chunk($candidates, self::CHUNK, true) as $chunk) {
            $wanted = array_values(array_filter(array_map(fn (array $entry): string => $entry[1], $chunk), fn (string $sku): bool => ! str_ends_with($sku, '-?')));
            $holders = DB::table($products)->whereIn('sku', $wanted ?: [''])->pluck('id', 'sku')->all();

            foreach ($chunk as $id => [$old, $candidate, $parentSku]) {
                $taken = function (string $sku) use ($id, $candidates, $assigned, $products): bool {
                    if (isset($assigned[$sku])) {
                        return true;
                    }

                    $holder = DB::table($products)->where('sku', $sku)->value('id');

                    // صنف يتغيّر رقمه في هذا التشغيل يترك رقمه القديم.
                    return $holder !== null && (int) $holder !== $id && ! isset($candidates[(int) $holder]);
                };

                if (str_ends_with($candidate, '-?')) {
                    $variantCounters[$parentSku] ??= $this->lastVariant($parentSku);
                    do {
                        $candidate = $parentSku.'-'.(++$variantCounters[$parentSku]);
                    } while ($taken($candidate));
                } elseif (isset($assigned[$candidate]) || (isset($holders[$candidate]) && (int) $holders[$candidate] !== $id && ! isset($candidates[(int) $holders[$candidate]]))) {
                    $candidate = ItemCode::unique($candidate, $id, $taken);
                }

                $assigned[$candidate] = true;

                if ($candidate !== $old) {
                    $result[$kinds[$id]][$id] = [$old, $candidate];
                }
            }
        }

        return [$result['colours'], $result['variations']];
    }

    private function isFree(string $sku, int $ignoreId): bool
    {
        return ! DB::table($this->table('products'))->where('sku', $sku)->where('id', '!=', $ignoreId)->exists();
    }

    private function lastVariant(string $parentSku): int
    {
        $prefix = str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $parentSku.'-').'%';

        return (int) (DB::table($this->table('products'))
            ->where('sku', 'like', $prefix)
            ->pluck('sku')
            ->map(fn (string $sku): string => substr($sku, strlen($parentSku) + 1))
            ->filter(fn (string $suffix): bool => ctype_digit($suffix))
            ->map(fn (string $suffix): int => (int) $suffix)
            ->max() ?? 0);
    }

    /**
     * كتابة الأرقام بدفعات: UPDATE ... SET sku = CASE id WHEN ? THEN ? ... END (MySQL وPostgreSQL).
     *
     * @param  array<int, string>  $skus  معرّف الصنف => الرقم
     * @param  bool  $temporary  يضاف معرّف الصنف الى الرقم (رقم مؤقت فريد)
     */
    private function writeSkus(array $skus, bool $temporary = false): void
    {
        $products = $this->table('products');

        $table = DB::getQueryGrammar()->wrapTable($products);

        foreach (array_chunk($skus, self::CHUNK, true) as $chunk) {
            $cases = [];
            $bindings = [];

            foreach ($chunk as $id => $sku) {
                $cases[] = 'WHEN ? THEN ?';
                $bindings[] = (int) $id;
                $bindings[] = $temporary ? $sku.$id : $sku;
            }

            $ids = array_map('intval', array_keys($chunk));
            $bindings[] = now()->toDateTimeString();

            DB::update(
                'UPDATE '.$table.' SET sku = CASE id '.implode(' ', $cases).' END, updated_at = ? WHERE id IN ('.implode(', ', array_fill(0, count($ids), '?')).')',
                [...$bindings, ...$ids],
            );
        }
    }

    /**
     * الرقم القديم باركود إضافي، إلا اذا كان باركود الصنف الرئيسي أو إضافياً له من قبل.
     *
     * @param  array<int, array{0: string, 1: string}>  $changes
     */
    private function keepOldNumbers(array $changes): int
    {
        $main = [];

        foreach (array_chunk(array_keys($changes), 1000) as $chunk) {
            $main += DB::table($this->table('products'))->whereIn('id', $chunk)->pluck('barcode', 'id')->all();
        }

        $rows = [];

        foreach ($changes as $id => [$old]) {
            if ($old === '' || mb_strtolower((string) ($main[$id] ?? '')) === mb_strtolower($old)) {
                continue;
            }

            $rows[$id][] = ['barcode' => $old, 'pack_quantity' => '1.000000', 'is_prefix' => false, 'sort_order' => ItemCode::OLD_NUMBER_BARCODE_ORDER];
        }

        return $this->barcodes->insert($this->barcodes->plan($rows));
    }

    private function table(string $name): string
    {
        return config('items.table_prefix').$name;
    }
}
