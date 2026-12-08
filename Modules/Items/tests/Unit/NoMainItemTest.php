<?php

namespace Modules\Items\tests\Unit;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * لا صنف رئيسي وهمي: الصنف (المقطع) أبو أصناف ألوانه بـ parent_id، وكيلو كل لون على لون تصنيفه
 * (التصنيف × اللون). عمود main_product_id حُذف.
 */
class NoMainItemTest extends TestCase
{
    use RefreshDatabase;

    public function test_products_have_no_main_product_column(): void
    {
        $this->assertFalse(Schema::hasColumn(config('items.table_prefix').'products', 'main_product_id'));
    }
}
