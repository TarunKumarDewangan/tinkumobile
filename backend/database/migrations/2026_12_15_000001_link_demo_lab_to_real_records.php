<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Demo Lab can start from a real supplier / customer / product. The real
 * record is only read and copied into the demo tables; these columns remember
 * which real record a demo copy came from, so it is copied once.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('demo_parties', function (Blueprint $t) {
            $t->unsignedBigInteger('real_entity_id')->nullable()->index()->after('kind');
        });
        Schema::table('demo_products', function (Blueprint $t) {
            $t->unsignedBigInteger('real_product_id')->nullable()->index()->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('demo_parties', fn(Blueprint $t) => $t->dropColumn('real_entity_id'));
        Schema::table('demo_products', fn(Blueprint $t) => $t->dropColumn('real_product_id'));
    }
};
