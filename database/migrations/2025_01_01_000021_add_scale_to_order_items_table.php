<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->string('scale', 50)->nullable()->after('product_name');
            $table->foreignId('variation_id')->nullable()->after('product_id')->constrained('product_variations')->nullOnDelete();
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->string('scale', 50)->nullable()->after('product_id');
            $table->foreignId('variation_id')->nullable()->after('scale')->constrained('product_variations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['variation_id']);
            $table->dropColumn(['scale', 'variation_id']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropForeign(['variation_id']);
            $table->dropColumn(['scale', 'variation_id']);
        });
    }
};
