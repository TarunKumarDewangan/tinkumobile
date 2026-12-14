<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demo Lab: a sandbox for the new purchase / sale screens. Everything lives in
 * demo_* tables — nothing here touches real products, stock, ledger, daybook
 * or reports. Drop these tables once the new screens move into the real app.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demo_parties', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20)->default('CUSTOMER'); // SUPPLIER | CUSTOMER
            $t->string('name');
            $t->string('phone', 20)->nullable();
            $t->string('address')->nullable();
            $t->string('gstin', 20)->nullable();
            $t->string('id_proof')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_products', function (Blueprint $t) {
            $t->id();
            $t->string('category', 20); // mobile_new | mobile_old | laptop_new | laptop_old | accessory
            $t->string('name');
            $t->string('brand')->nullable();
            $t->string('type')->nullable(); // accessory type, e.g. Neckband
            $t->json('attributes')->nullable();
            $t->string('barcode', 64)->nullable()->index();
            $t->string('hsn', 12)->nullable();
            $t->decimal('gst_rate', 5, 2)->default(18);
            $t->decimal('mrp', 12, 2)->default(0);
            $t->decimal('selling_price', 12, 2)->default(0);
            $t->decimal('wholesale_price', 12, 2)->default(0);
            $t->decimal('min_price', 12, 2)->default(0);
            $t->decimal('last_cost', 12, 2)->default(0);          // ex-GST
            $t->decimal('last_cost_incl_gst', 12, 2)->default(0);
            $t->integer('qty')->default(0); // stock of items without serial numbers
            $t->integer('low_stock_at')->default(0);
            $t->timestamps();
        });

        Schema::create('demo_purchases', function (Blueprint $t) {
            $t->id();
            $t->string('voucher_no', 30)->unique();
            $t->string('mode', 20); // bill | second_hand | exchange
            $t->foreignId('party_id')->nullable();
            $t->string('bill_no')->nullable();
            $t->date('date');
            $t->decimal('items_ex_gst', 12, 2)->default(0);
            $t->decimal('gst_total', 12, 2)->default(0);
            $t->decimal('bill_discount', 12, 2)->default(0);
            $t->decimal('round_off', 12, 2)->default(0);
            $t->decimal('grand_total', 12, 2)->default(0);
            $t->decimal('paid', 12, 2)->default(0);
            $t->json('payments')->nullable();
            $t->foreignId('sale_id')->nullable(); // exchange taken on this sale
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_purchase_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('purchase_id');
            $t->foreignId('product_id');
            $t->integer('qty')->default(1);
            $t->decimal('list_rate', 12, 2)->default(0);   // before discounts, ex-GST
            $t->decimal('trade_disc_pct', 6, 2)->default(0);
            $t->decimal('cash_disc_pct', 6, 2)->default(0);
            $t->decimal('rate_ex_gst', 12, 2)->default(0); // after discounts
            $t->decimal('gst_rate', 5, 2)->default(0);
            $t->decimal('line_ex_gst', 12, 2)->default(0);
            $t->decimal('line_gst', 12, 2)->default(0);
            $t->decimal('line_total', 12, 2)->default(0);
            $t->json('serials')->nullable();
            $t->json('attributes')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_units', function (Blueprint $t) {
            $t->id();
            $t->foreignId('product_id');
            $t->string('serial', 64)->index();
            $t->json('attributes')->nullable(); // colour, condition, charger, battery...
            $t->decimal('cost_ex_gst', 12, 2)->default(0);
            $t->decimal('cost_incl_gst', 12, 2)->default(0);
            $t->string('status', 12)->default('in_stock'); // in_stock | sold
            $t->foreignId('purchase_id')->nullable();
            $t->foreignId('sale_id')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_sales', function (Blueprint $t) {
            $t->id();
            $t->string('invoice_no', 30)->unique();
            $t->date('date');
            $t->foreignId('party_id')->nullable();
            $t->string('bill_type', 10)->default('pakka');
            $t->decimal('items_total', 12, 2)->default(0); // incl. GST, before discounts
            $t->decimal('gst_total', 12, 2)->default(0);
            $t->decimal('extra_discount', 12, 2)->default(0);
            $t->decimal('cash_discount', 12, 2)->default(0);
            $t->boolean('cash_discount_on_receipt')->default(true);
            $t->decimal('exchange_total', 12, 2)->default(0);
            $t->decimal('round_off', 12, 2)->default(0);
            $t->decimal('grand_total', 12, 2)->default(0); // what the customer owes
            $t->decimal('paid', 12, 2)->default(0);
            $t->json('payments')->nullable();
            $t->decimal('profit', 12, 2)->default(0);
            $t->text('notes')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_sale_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sale_id');
            $t->foreignId('product_id');
            $t->foreignId('unit_id')->nullable();
            $t->string('serial', 64)->nullable();
            $t->integer('qty')->default(1);
            $t->decimal('price', 12, 2)->default(0); // per unit, incl. GST
            $t->decimal('gst_rate', 5, 2)->default(0);
            $t->decimal('line_total', 12, 2)->default(0);
            $t->decimal('line_gst', 12, 2)->default(0);
            $t->decimal('cost_ex_gst', 12, 2)->default(0); // per unit
            $t->string('warranty')->nullable();
            $t->timestamps();
        });

        Schema::create('demo_ledger', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->foreignId('party_id')->nullable();
            $t->string('voucher_type', 24);
            $t->unsignedBigInteger('voucher_id');
            $t->string('particulars');
            $t->string('mode', 30)->nullable();
            $t->decimal('debit', 12, 2)->default(0);
            $t->decimal('credit', 12, 2)->default(0);
            $t->timestamps();
            $t->index(['voucher_type', 'voucher_id']);
        });
    }

    public function down(): void
    {
        foreach (['demo_ledger', 'demo_sale_items', 'demo_sales', 'demo_units', 'demo_purchase_items',
                  'demo_purchases', 'demo_products', 'demo_parties'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
