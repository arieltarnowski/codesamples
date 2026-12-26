<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('name', 80);
            $table->timestamps();
        });

        Schema::create('stock_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('code', 60)->nullable();
            $table->string('name', 200);
            $table->string('unit', 20)->default('pcs');
            // At or below this total the company is told; null means nobody asked to be told.
            $table->decimal('min_quantity', 12, 3)->nullable();
            $table->timestamp('low_notified_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
        });

        Schema::create('stock_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3)->default(0);
            $table->timestamps();

            $table->unique(['stock_item_id', 'warehouse_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->foreignId('stock_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            // Signed: what came in is positive, what went out negative.
            $table->decimal('quantity', 12, 3);
            $table->decimal('balance_after', 12, 3);
            $table->decimal('unit_price', 12, 2)->nullable();
            $table->string('note', 300)->nullable();
            // What caused it, for example an invoice.
            $table->nullableMorphs('source');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['stock_item_id', 'created_at']);
        });

        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->foreignId('corrects_id')->nullable()->constrained('sales_invoices');
            $table->string('number', 60);
            $table->json('items');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['sales_invoices', 'stock_movements', 'stock_levels', 'stock_items', 'warehouses'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
