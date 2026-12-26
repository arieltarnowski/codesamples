<?php

namespace Samples\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Samples\Inventory\StockInvoices;

/** Cut down to what the stock needs to know about an invoice: its rows and what it corrects. */
class SalesInvoice extends Model
{
    protected $fillable = ['company_id', 'corrects_id', 'number', 'items'];

    protected function casts(): array
    {
        return ['items' => 'array'];
    }

    protected static function booted(): void
    {
        static::saved(fn (SalesInvoice $invoice) => app(StockInvoices::class)->sync($invoice));
        static::deleted(fn (SalesInvoice $invoice) => app(StockInvoices::class)->release($invoice));
    }

    public function corrections(): HasMany
    {
        return $this->hasMany(self::class, 'corrects_id');
    }

    /** The rows that count now: those of the latest correction, if there is one. */
    public function currentItems(): array
    {
        $latest = $this->corrections()->orderByDesc('id')->first();

        return (array) ($latest?->items ?? $this->items);
    }
}
