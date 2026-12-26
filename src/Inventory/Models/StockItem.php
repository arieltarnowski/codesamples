<?php

namespace Samples\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Something the company keeps in stock. The code works like a SKU and is unique within a company. */
class StockItem extends Model
{
    protected $fillable = ['company_id', 'code', 'name', 'unit', 'min_quantity', 'low_notified_at'];

    protected $attributes = ['unit' => 'pcs'];

    protected function casts(): array
    {
        return ['min_quantity' => 'decimal:3', 'low_notified_at' => 'datetime'];
    }

    public function levels(): HasMany
    {
        return $this->hasMany(StockLevel::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /** How many lie in one warehouse, or in all of them together. */
    public function quantity(?int $warehouseId = null): float
    {
        $levels = $this->relationLoaded('levels') ? $this->levels : $this->levels()->get();

        return round((float) $levels->when($warehouseId, fn ($all) => $all->where('warehouse_id', $warehouseId))->sum('quantity'), 3);
    }

    /** Asked to be told, and the total is at or under the mark. */
    public function isLow(): bool
    {
        return $this->min_quantity !== null && $this->quantity() <= (float) $this->min_quantity;
    }

    /** "12", "2.5" - without the zeros a decimal column carries. */
    public static function number(float|string|null $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 3, '.', ' '), '0'), '.');
    }
}
