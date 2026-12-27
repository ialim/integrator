<?php

namespace ArchFixtures\Money\Modules\Orders\Queries;

use Illuminate\Support\Facades\DB;

class OrderTotals
{
    public function wrong(object $orders, string $column): void
    {
        $orders->selectRaw('unit_price * quantity as line');
        $orders->whereRaw('cost_usd / 2 > ?', [1]);
        DB::select('select avg(price) from orders');
        $orders->orderByRaw("{$column} * vat_percent");
        DB::statement(<<<'SQL'
            UPDATE orders
            SET total = quantity
                * unit_price
            SQL);
        $orders->selectRaw('round('.'amount, 2)');
        $orders->addSelect(['x' => DB::raw('quantity * 1.075 * price')]);
    }

    public function allowed(object $orders): void
    {
        $orders->selectRaw('count(*), sum(unit_price)');
        DB::select('select * from orders where price > 0');
        $orders->selectRaw('orders.*, quantity * 2 as pairs, price');
        $orders->whereRaw("note = 'price * 2'");
        $orders->orWhereRaw('sku % ?', ['price']);
    }
}
