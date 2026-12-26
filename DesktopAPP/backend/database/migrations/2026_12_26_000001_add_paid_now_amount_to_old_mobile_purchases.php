<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('old_mobile_purchases', function (Blueprint $table) {
            // Pay Later with a part paid on the spot: how much of the price was
            // handed over at purchase time. The rest stays payable to the seller
            // until settled from the Entity Ledger. Null = nothing paid now.
            $table->decimal('paid_now_amount', 12, 2)->nullable()->after('pay_later');
        });
    }

    public function down(): void
    {
        Schema::table('old_mobile_purchases', function (Blueprint $table) {
            $table->dropColumn('paid_now_amount');
        });
    }
};
