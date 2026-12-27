<?php

namespace ArchFixtures\Money\Modules\Orders\Queries;

class OrderReport
{
    public function wrong(object $orders, object $table): void
    {
        $orders->selectRaw('coalesce(unit_price, 0) * quantity');
        $orders->selectRaw('quantity * coalesce(discounted, unit_price)');
        $orders->selectRaw('case when paid then unit_price else 0 end * quantity');
        $orders->selectRaw('(unit_price)::numeric(14, 4) / 2');
        $orders->selectRaw('sum(unit_price) filter (where paid) / 2');
        $orders->selectRaw('(select max(price) from offers where open) * 2');
        $orders->selectRaw('avg(case when paid then unit_price end)');
        $table->decimal('line')->storedAs('unit_price * quantity');
        $table->decimal('line')->virtualAs('unit_price * quantity');
        $table->decimal('line')->generatedAs('unit_price * quantity');
    }

    public function allowed(object $orders, object $table): void
    {
        $orders->selectRaw('coalesce(quantity, 0) * 2, coalesce(unit_price, 0)');
        $orders->selectRaw('case when unit_price > 0 then 1 else 0 end * quantity');
        $orders->selectRaw('coalesce(unit_price, 0) + sum(quantity * 2)');
        $table->integer('pairs')->storedAs('quantity * 2');
    }
}
