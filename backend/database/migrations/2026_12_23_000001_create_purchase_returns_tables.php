<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Goods sent back to the supplier they were bought from. A return is its own
 * document (PRN-...), posted to the supplier's ledger as PURCHASE_RETURN; the
 * original purchase bill stays as it was. Only new tables — no existing data
 * is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_no')->unique();
            $table->foreignId('shop_id')->constrained();
            $table->foreignId('purchase_invoice_id')->constrained();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('accounting_entity_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('return_date');
            $table->decimal('purchase_value', 12, 2)->default(0); // the units at the rate they were bought at
            $table->decimal('total_amount', 12, 2)->default(0);   // what the supplier takes them back for
            $table->decimal('refund_amount', 12, 2)->default(0);  // money the supplier paid back now
            $table->string('refund_mode', 30)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_cancelled')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['return_date']);
            $table->index(['supplier_id', 'return_date']);
        });

        Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->unsignedBigInteger('shop_id');               // shop the units left from
            $table->string('imei', 100)->nullable();             // one row per IMEI unit
            $table->unsignedInteger('quantity');
            $table->boolean('is_damaged')->default(false);       // a unit marked damaged on receipt
            $table->decimal('purchase_rate', 12, 2);             // per unit, incl. GST, as bought
            $table->decimal('return_rate', 12, 2);               // per unit, as returned
            $table->decimal('total', 12, 2);
            $table->unsignedBigInteger('stock_adjustment_id')->nullable();
            $table->timestamps();

            $table->index('imei');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
    }
};
