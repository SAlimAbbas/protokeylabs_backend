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
            $table->decimal('price_inr', 12, 2)->nullable()->after('compare_price');
            $table->decimal('compare_price_inr', 12, 2)->nullable()->after('price_inr');
            $table->unsignedSmallInteger('estimated_weeks_min')->default(4)->after('stock_qty');
            $table->unsignedSmallInteger('estimated_weeks_max')->default(8)->after('estimated_weeks_min');
        });

        Schema::table('product_variations', function (Blueprint $table) {
            $table->string('version', 120)->nullable()->after('scale_label');
            $table->decimal('price_inr', 12, 2)->nullable()->after('compare_price');
            $table->decimal('compare_price_inr', 12, 2)->nullable()->after('price_inr');
            $table->json('image_urls')->nullable()->after('sort_order');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('version', 120)->nullable()->after('scale');
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->string('version', 120)->nullable()->after('scale');
        });

        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->unsignedSmallInteger('estimated_weeks_min')->nullable()->after('estimated_days_max');
            $table->unsignedSmallInteger('estimated_weeks_max')->nullable()->after('estimated_weeks_min');
        });

        DB::table('shipping_zones')->get(['id', 'estimated_days_min', 'estimated_days_max'])->each(function ($zone) {
            $minW = max(1, (int) ceil(((int) ($zone->estimated_days_min ?? 7)) / 7));
            $maxW = max($minW, (int) ceil(((int) ($zone->estimated_days_max ?? 14)) / 7));
            DB::table('shipping_zones')->where('id', $zone->id)->update([
                'estimated_weeks_min' => $minW,
                'estimated_weeks_max' => $maxW,
            ]);
        });

        // Release unique slug/sku/code on any previously soft-deleted records so they can be re-created cleanly.
        $softTables = [
            'series' => ['slug' => 255],
            'categories' => ['slug' => 255],
            'products' => ['slug' => 255, 'sku' => 100],
            'collections' => ['slug' => 140],
            'coupons' => ['code' => 255],
        ];
        foreach ($softTables as $table => $cols) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $rows = DB::table($table)->whereNotNull('deleted_at')->get();
            foreach ($rows as $row) {
                $updates = [];
                $suffix = '__del_' . $row->id . '_' . time();
                foreach ($cols as $col => $maxLen) {
                    $val = (string) ($row->{$col} ?? '');
                    if ($val !== '' && !str_contains($val, '__del_')) {
                        $keep = max(1, $maxLen - strlen($suffix));
                        $updates[$col] = mb_substr($val, 0, $keep) . $suffix;
                    }
                }
                if (!empty($updates)) {
                    DB::table($table)->where('id', $row->id)->update($updates);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('shipping_zones', function (Blueprint $table) {
            $table->dropColumn(['estimated_weeks_min', 'estimated_weeks_max']);
        });

        Schema::table('cart_items', function (Blueprint $table) {
            $table->dropColumn('version');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('version');
        });

        Schema::table('product_variations', function (Blueprint $table) {
            $table->dropColumn(['version', 'price_inr', 'compare_price_inr', 'image_urls']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['price_inr', 'compare_price_inr', 'estimated_weeks_min', 'estimated_weeks_max']);
        });
    }
};
