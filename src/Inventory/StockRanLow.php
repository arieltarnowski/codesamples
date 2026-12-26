<?php

namespace Samples\Inventory;

use Samples\Inventory\Models\StockItem;

class StockRanLow
{
    public function __construct(public readonly StockItem $item, public readonly float $left) {}
}
