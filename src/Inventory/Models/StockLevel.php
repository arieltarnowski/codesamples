<?php

namespace Samples\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/** How many of one item lie in one warehouse. Changed only through Samples\Inventory\Stock. */
class StockLevel extends Model
{
    protected $fillable = ['stock_item_id', 'warehouse_id', 'quantity'];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3'];
    }
}
