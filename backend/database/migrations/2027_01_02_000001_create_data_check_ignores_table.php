<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Cases on the Check page the owner has looked at and marked as fine. */
    public function up(): void
    {
        if (Schema::hasTable('data_check_ignores')) return;
        Schema::create('data_check_ignores', function (Blueprint $table) {
            $table->id();
            $table->string('issue_key', 120)->unique();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_check_ignores');
    }
};
