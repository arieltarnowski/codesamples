<?php

namespace Samples\Inventory;

use Samples\Inventory\Models\StockItem;

/**
 * Tells the rest of the system that an item dropped to its minimum: once, until the stock is
 * back above the mark. Who is told, and how, is up to the listeners of the event.
 */
class LowStock
{
    /** Called after stock went out. */
    public function check(StockItem $item): void
    {
        $item = $item->fresh(['levels']);

        if ($item === null || $item->low_notified_at !== null || ! $item->isLow()) {
            return;
        }

        $item->forceFill(['low_notified_at' => now()])->saveQuietly();

        event(new StockRanLow($item, $item->quantity()));
    }
}
