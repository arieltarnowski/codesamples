<?php

namespace Samples\Inventory;

use Illuminate\Support\Facades\DB;
use Samples\Inventory\Models\SalesInvoice;
use Samples\Inventory\Models\StockItem;
use Samples\Inventory\Models\StockMovement;
use Samples\Inventory\Models\Warehouse;

/**
 * Keeps the stock in step with invoices. An invoice row picked from the warehouse and ticked
 * "Take from stock" takes its quantity off; changing the row, correcting the invoice or
 * deleting it gives back or takes the difference. Quotes never touch the stock.
 *
 * Everything is counted per original invoice: what its rows ask for now (after the latest
 * correction) against what its movements have already taken.
 */
class StockInvoices
{
    /** What could not be taken in full during this request, for the page to say out loud. */
    private static array $shortages = [];

    public function __construct(private readonly Stock $stock) {}

    /** @return list<string> */
    public static function pullShortages(): array
    {
        [$shortages, self::$shortages] = [self::$shortages, []];

        return $shortages;
    }

    public function sync(SalesInvoice $invoice): void
    {
        $root = $invoice->corrects_id ? SalesInvoice::find($invoice->corrects_id) : $invoice;

        if ($root === null) {
            return;
        }

        $this->settle($root, $this->wanted($root->currentItems()));
    }

    /** A deleted invoice sold nothing: everything it took comes back. */
    public function release(SalesInvoice $invoice): void
    {
        $invoice->corrects_id ? $this->sync($invoice) : $this->settle($invoice, []);
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, float> "item:warehouse" => quantity the rows ask to be off the stock
     */
    private function wanted(array $rows): array
    {
        $wanted = [];

        foreach ($rows as $row) {
            if (empty($row['stock_take']) || empty($row['stock_item_id']) || empty($row['stock_warehouse_id'])) {
                continue;
            }

            $key = (int) $row['stock_item_id'].':'.(int) $row['stock_warehouse_id'];
            $wanted[$key] = round(($wanted[$key] ?? 0) + (float) $row['quantity'], 3);
        }

        return $wanted;
    }

    /** @param  array<string, float>  $wanted */
    private function settle(SalesInvoice $root, array $wanted): void
    {
        DB::transaction(function () use ($root, $wanted) {
            // Two saves of one invoice at the same time must not both take the same stock.
            SalesInvoice::whereKey($root->id)->lockForUpdate()->first();

            $taken = [];

            $movements = StockMovement::query()
                ->where('source_type', $root->getMorphClass())->where('source_id', $root->id)
                ->selectRaw('stock_item_id, warehouse_id, sum(quantity) as moved')
                ->groupBy('stock_item_id', 'warehouse_id')->get();

            foreach ($movements as $movement) {
                $taken[$movement->stock_item_id.':'.$movement->warehouse_id] = round(-(float) $movement->moved, 3);
            }

            foreach (array_unique([...array_keys($wanted), ...array_keys($taken)]) as $key) {
                $difference = round(($wanted[$key] ?? 0) - ($taken[$key] ?? 0), 3);

                if ($difference == 0.0) {
                    continue;
                }

                [$itemId, $warehouseId] = array_map('intval', explode(':', $key));
                $item = StockItem::where('company_id', $root->company_id)->find($itemId);
                $warehouse = Warehouse::where('company_id', $root->company_id)->find($warehouseId);

                // The item or the warehouse is gone: there is no stock left to keep in step.
                if ($item === null || $warehouse === null) {
                    continue;
                }

                if ($difference > 0) {
                    $got = $this->stock->take($item, $warehouse, $difference, StockMovement::INVOICE, 'Invoice '.$root->number, $root);

                    if ($got < $difference) {
                        self::$shortages[] = sprintf(
                            '%s: %s had %s %s, the invoice asks for %s.',
                            $item->name, $warehouse->name, StockItem::number($got + ($taken[$key] ?? 0)), $item->unit, StockItem::number($wanted[$key]),
                        );
                    }
                } else {
                    $this->stock->receive($item, $warehouse, -$difference, StockMovement::INVOICE_RETURN, null, 'Invoice '.$root->number, $root);
                }
            }
        });
    }
}
