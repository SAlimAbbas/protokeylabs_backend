<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->index(['is_active', 'price'], 'products_active_price_idx');
            $table->index(['is_active', 'created_at'], 'products_active_created_idx');
            $table->index('category_id', 'products_category_idx');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->index(['user_id', 'created_at'], 'orders_user_created_idx');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE products ADD FULLTEXT products_search_fulltext (name, short_description, description)');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE products DROP INDEX products_search_fulltext');
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_user_created_idx');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex('products_active_price_idx');
            $table->dropIndex('products_active_created_idx');
            $table->dropIndex('products_category_idx');
        });
    }
};
