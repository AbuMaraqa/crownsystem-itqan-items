<?php

namespace Modules\Items\Console\Commands;

use Illuminate\Console\Command;
use Modules\Items\Services\ItemRenumberService;

/**
 * يعيد ترقيم الكتالوج الى الترقيم الموحّد (ItemRenumberService). بلا --execute يعرض الأعداد
 * والأمثلة فقط، ومع --execute يكتب في معاملة واحدة ثم يحدّث فهرس البحث. تشغيله مرة ثانية لا يغيّر شيئاً.
 */
class RenumberItems extends Command
{
    protected $signature = 'items:renumber
        {--execute : Write the new numbers (without it, only report)}';

    protected $description = 'Renumber the catalogue to the unified numbering: number the category colours, give items a tree number under their category and colour items <item number>-<colour number>. The old number stays as an extra barcode.';

    public function handle(ItemRenumberService $renumber): int
    {
        $execute = (bool) $this->option('execute');
        $report = $execute ? $renumber->execute() : $renumber->plan();

        $this->line('Category colours to number: '.$report['colour_groups']);
        $this->report('Items to renumber', $report['items']);
        $this->report('Colour items to renumber', $report['colours']);
        $this->report('Variations to renumber', $report['variations']);

        if ($execute) {
            $this->info('Done. Old numbers kept as barcodes: '.$report['barcodes'].'. Search index refreshed.');
        } else {
            $this->warn('Report only. Run with --execute to renumber.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<int, array{0: string, 1: string}>  $changes
     */
    private function report(string $title, array $changes): void
    {
        $this->line($title.': '.count($changes));

        foreach (array_slice($changes, 0, 10, true) as $id => [$old, $new]) {
            $this->line('  #'.$id.' '.$old.' → '.$new);
        }
    }
}
