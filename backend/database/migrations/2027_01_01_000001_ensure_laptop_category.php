<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Master Purchase has a LAPTOP row type, which needs a "laptop" category.
 * Adds it only if the shop does not have one yet; never touches other rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        $exists = DB::table('categories')->whereRaw('LOWER(slug) = ?', ['laptop'])->exists();
        if (!$exists) {
            DB::table('categories')->insert([
                'name'       => 'LAPTOP',
                'slug'       => 'laptop',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Leave the category: products may already point at it.
    }
};
