<?php

namespace Samples\Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Orchestra\Testbench\TestCase;
use Samples\Inventory\Models\SalesInvoice;
use Samples\Inventory\Models\StockItem;
use Samples\Inventory\Models\StockMovement;
use Samples\Inventory\Models\Warehouse;
use Samples\Inventory\Stock;
use Samples\Inventory\StockInvoices;
use Samples\Inventory\StockRanLow;
use Symfony\Component\HttpKernel\Exception\HttpException;

class InventoryTest extends TestCase
{
    use RefreshDatabase;

    private Stock $stock;

    private Warehouse $depot;

    private StockItem $item;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->stock = app(Stock::class);
        $this->depot = Warehouse::create(['company_id' => 1, 'name' => 'Depot']);
        $this->item = StockItem::create(['company_id' => 1, 'name' => 'Filter 250x300', 'code' => 'FLT-250', 'min_quantity' => 3]);
    }

    private function row(float $quantity): array
    {
        return ['name' => 'Filter', 'quantity' => $quantity, 'stock_take' => true, 'stock_item_id' => $this->item->id, 'stock_warehouse_id' => $this->depot->id];
    }

    private function quantity(): float
    {
        return $this->item->fresh()->quantity();
    }

    public function test_the_movements_always_add_up_to_the_level(): void
    {
        $van = Warehouse::create(['company_id' => 1, 'name' => 'Van']);

        $this->stock->receive($this->item, $this->depot, 10);
        $this->stock->transfer($this->item, $this->depot, $van, 4);
        $this->stock->setTo($this->item, $van, 3);

        $this->assertSame(6.0, $this->item->fresh()->quantity($this->depot->id));
        $this->assertSame(3.0, $this->item->fresh()->quantity($van->id));
        $this->assertSame(9.0, (float) $this->item->movements()->sum('quantity'));
    }

    public function test_taking_more_than_there_is_takes_what_lies_there(): void
    {
        $this->stock->receive($this->item, $this->depot, 3);

        $this->assertSame(3.0, $this->stock->take($this->item, $this->depot, 5));
        $this->assertSame(0.0, $this->quantity());
    }

    public function test_stock_never_crosses_between_companies(): void
    {
        $foreign = Warehouse::create(['company_id' => 2, 'name' => 'Other company']);

        $this->expectException(HttpException::class);
        $this->stock->receive($this->item, $foreign, 1);
    }

    public function test_an_invoice_moves_only_the_difference_and_a_correction_gives_it_back(): void
    {
        $this->stock->receive($this->item, $this->depot, 10);

        $invoice = SalesInvoice::create(['company_id' => 1, 'number' => '1/2026', 'items' => [$this->row(4)]]);
        $this->assertSame(6.0, $this->quantity());

        // Saving again takes nothing twice; a changed quantity moves only the difference.
        $invoice->touch();
        $this->assertSame(6.0, $this->quantity());
        $invoice->update(['items' => [$this->row(5)]]);
        $this->assertSame(5.0, $this->quantity());

        SalesInvoice::create(['company_id' => 1, 'number' => '1/2026/C', 'corrects_id' => $invoice->id, 'items' => []]);
        $this->assertSame(10.0, $this->quantity());
        $this->assertSame(1, $this->item->movements()->where('type', StockMovement::INVOICE_RETURN)->count());
    }

    public function test_a_shortage_warns_and_a_deleted_invoice_returns_only_what_it_took(): void
    {
        $this->stock->receive($this->item, $this->depot, 2);

        $invoice = SalesInvoice::create(['company_id' => 1, 'number' => '2/2026', 'items' => [$this->row(5)]]);
        $this->assertSame(0.0, $this->quantity());
        $this->assertSame(['Filter 250x300: Depot had 2 pcs, the invoice asks for 5.'], StockInvoices::pullShortages());

        $invoice->delete();
        $this->assertSame(2.0, $this->quantity());
    }

    public function test_running_low_is_announced_once_until_the_stock_is_back(): void
    {
        Event::fake([StockRanLow::class]);

        $this->stock->receive($this->item, $this->depot, 10);
        $this->stock->take($this->item, $this->depot, 7);
        $this->stock->take($this->item, $this->depot, 1);
        Event::assertDispatchedTimes(StockRanLow::class, 1);

        $this->stock->receive($this->item, $this->depot, 10);
        $this->stock->take($this->item, $this->depot, 10);
        Event::assertDispatchedTimes(StockRanLow::class, 2);
    }
}
