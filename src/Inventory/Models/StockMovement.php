<?php

namespace Samples\Inventory\Models;

use Illuminate\Database\Eloquent\Model;

/** One change of a stock level, kept for good: the history a person reads when a number looks wrong. */
class StockMovement extends Model
{
    public const UPDATED_AT = null;

    public const IN = 'in';

    public const OUT = 'out';

    public const ADJUST = 'adjust';

    public const TRANSFER = 'transfer';

    public const INVOICE = 'invoice';

    public const INVOICE_RETURN = 'invoice_return';

    protected $fillable = [
        'company_id', 'stock_item_id', 'warehouse_id', 'type', 'quantity', 'balance_after',
        'unit_price', 'note', 'source_type', 'source_id', 'user_id',
    ];

    protected function casts(): array
    {
        return ['quantity' => 'decimal:3', 'balance_after' => 'decimal:3', 'unit_price' => 'decimal:2'];
    }
}
