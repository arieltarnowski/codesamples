<?php

namespace Samples\Inventory;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Samples\Inventory\Models\StockItem;
use Samples\Inventory\Models\StockLevel;
use Samples\Inventory\Models\StockMovement;
use Samples\Inventory\Models\Warehouse;

/**
 * The only place a stock level changes. Every change leaves a movement, so the history of an
 * item always adds up to the number on the list.
 */
class Stock
{
    /** Puts stock in. */
    public function receive(StockItem $item, Warehouse $warehouse, float $quantity, string $type = StockMovement::IN, ?float $price = null, ?string $note = null, ?Model $source = null): ?StockMovement
    {
        return $quantity > 0 ? $this->move($item, $warehouse, $quantity, $type, $price, $note, $source) : null;
    }

    /**
     * Takes stock out. There may be less than asked for: what lies there is taken and the
     * caller hears how much that was, so it can warn without stopping the work.
     *
     * @return float the quantity really taken
     */
    public function take(StockItem $item, Warehouse $warehouse, float $quantity, string $type = StockMovement::OUT, ?string $note = null, ?Model $source = null): float
    {
        if ($quantity <= 0) {
            return 0.0;
        }

        return DB::transaction(function () use ($item, $warehouse, $quantity, $type, $note, $source) {
            $taken = min($quantity, max(0.0, (float) $this->level($item, $warehouse, lock: true)->quantity));

            if ($taken > 0) {
                $this->move($item, $warehouse, -$taken, $type, null, $note, $source);
                // Told once the taking is saved for good, never from inside a transaction that may roll back.
                DB::afterCommit(fn () => rescue(fn () => app(LowStock::class)->check($item)));
            }

            return round($taken, 3);
        });
    }

    /** Sets the level to what was counted on the shelf. */
    public function setTo(StockItem $item, Warehouse $warehouse, float $counted, ?string $note = null): ?StockMovement
    {
        return DB::transaction(function () use ($item, $warehouse, $counted, $note) {
            $difference = round(max(0.0, $counted) - (float) $this->level($item, $warehouse, lock: true)->quantity, 3);

            if ($difference < 0) {
                DB::afterCommit(fn () => rescue(fn () => app(LowStock::class)->check($item)));
            }

            return $difference == 0.0 ? null : $this->move($item, $warehouse, $difference, StockMovement::ADJUST, null, $note);
        });
    }

    /** Moves stock between two warehouses; returns how much really went. */
    public function transfer(StockItem $item, Warehouse $from, Warehouse $to, float $quantity): float
    {
        if ($from->is($to)) {
            return 0.0;
        }

        return DB::transaction(function () use ($item, $from, $to, $quantity) {
            $moved = $this->take($item, $from, $quantity, StockMovement::TRANSFER, 'To: '.$to->name);
            $this->receive($item, $to, $moved, StockMovement::TRANSFER, null, 'From: '.$from->name);

            return $moved;
        });
    }

    private function level(StockItem $item, Warehouse $warehouse, bool $lock = false): StockLevel
    {
        abort_unless((int) $item->company_id === (int) $warehouse->company_id, 403);

        StockLevel::firstOrCreate(['stock_item_id' => $item->id, 'warehouse_id' => $warehouse->id]);

        return StockLevel::where('stock_item_id', $item->id)->where('warehouse_id', $warehouse->id)
            ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
    }

    private function move(StockItem $item, Warehouse $warehouse, float $quantity, string $type, ?float $price, ?string $note, ?Model $source = null): StockMovement
    {
        return DB::transaction(function () use ($item, $warehouse, $quantity, $type, $price, $note, $source) {
            $level = $this->level($item, $warehouse, lock: true);
            $level->update(['quantity' => round((float) $level->quantity + $quantity, 3)]);

            // Back above the mark: the next time it runs low the company is told again.
            if ($quantity > 0 && ($fresh = $item->fresh()) && $fresh->low_notified_at !== null && ! $fresh->isLow()) {
                $fresh->forceFill(['low_notified_at' => null])->saveQuietly();
            }

            return StockMovement::create([
                'company_id' => $item->company_id,
                'stock_item_id' => $item->id,
                'warehouse_id' => $warehouse->id,
                'type' => $type,
                'quantity' => $quantity,
                'balance_after' => $level->quantity,
                'unit_price' => $price,
                'note' => $note !== null ? mb_substr($note, 0, 300) : null,
                'source_type' => $source?->getMorphClass(),
                'source_id' => $source?->getKey(),
                'user_id' => auth()->id(),
            ]);
        });
    }
}
