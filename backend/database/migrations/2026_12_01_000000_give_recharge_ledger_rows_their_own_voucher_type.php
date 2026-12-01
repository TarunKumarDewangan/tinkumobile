<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Recharge purchases/sales used to post their ledger rows as PURCHASE/SALE
 * with their own id as voucher_id — the same type + id space as Purchase /
 * Sale Invoices. Posting a recharge then deleted the ledger row of the bill
 * with the same id (different party), and the ledger showed that bill's
 * products under the recharge row. They now have their own types; move the
 * existing rows over. A row is a recharge row only if its narration says so
 * AND a recharge with that id exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('ledgers')
            ->where('voucher_type', 'PURCHASE')
            ->where('particulars', 'like', 'Recharge stock purchased:%')
            ->whereIn('voucher_id', DB::table('recharge_purchases')->select('id'))
            ->update(['voucher_type' => 'RECHARGE_PURCHASE']);

        DB::table('ledgers')
            ->where('voucher_type', 'SALE')
            ->where('particulars', 'like', 'Recharge sale:%')
            ->whereIn('voucher_id', DB::table('recharge_sales')->select('id'))
            ->update(['voucher_type' => 'RECHARGE_SALE']);
    }

    public function down(): void
    {
        DB::table('ledgers')->where('voucher_type', 'RECHARGE_PURCHASE')->update(['voucher_type' => 'PURCHASE']);
        DB::table('ledgers')->where('voucher_type', 'RECHARGE_SALE')->update(['voucher_type' => 'SALE']);
    }
};
