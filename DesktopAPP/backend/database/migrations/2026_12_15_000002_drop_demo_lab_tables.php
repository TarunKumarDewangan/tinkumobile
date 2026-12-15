<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** Demo Lab was removed; its sandbox tables (demo data only) go with it. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['demo_ledger', 'demo_sale_items', 'demo_sales', 'demo_units', 'demo_purchase_items',
            'demo_purchases', 'demo_products', 'demo_parties'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    public function down(): void
    {
        // nothing to restore
    }
};
