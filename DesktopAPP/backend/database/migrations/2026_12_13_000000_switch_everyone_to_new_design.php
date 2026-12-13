<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The new screen design becomes everyone's design once: each account's saved
 * choice is set to 'new' (the account choice is applied on every device at the
 * next page load). Anyone can still switch back with the "New design" toggle.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where(fn($q) => $q->whereNull('ui_design')->orWhere('ui_design', '!=', 'new'))
            ->update(['ui_design' => 'new']);
    }

    public function down(): void
    {
        // the earlier choices aren't kept, so there's nothing to put back
    }
};
