<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('shipping_zones')) {
            Schema::create('shipping_zones', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->decimal('standard_rate_usd', 10, 2)->default(9.99);
                $table->decimal('express_rate_usd', 10, 2)->nullable();
                $table->decimal('free_shipping_threshold_usd', 10, 2)->nullable();
                $table->unsignedSmallInteger('estimated_days_min')->default(5);
                $table->unsignedSmallInteger('estimated_days_max')->default(10);
                $table->boolean('cod_allowed')->default(true);
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->index(['is_active', 'sort_order'], 'shipping_zones_active_sort_idx');
            });
        }

        if (!Schema::hasTable('shipping_zone_countries')) {
            Schema::create('shipping_zone_countries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('zone_id')->constrained('shipping_zones')->cascadeOnDelete();
                $table->string('country_iso2', 2)->unique();
                $table->string('country_name', 120);
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('currency_rates')) {
            Schema::create('currency_rates', function (Blueprint $table) {
                $table->id();
                $table->string('code', 3)->unique();
                $table->decimal('rate', 16, 6);
                $table->timestamp('fetched_at');
                $table->timestamps();
            });
        }

        Schema::table('orders', function (Blueprint $table) {
            if (!Schema::hasColumn('orders', 'shipping_country_code')) {
                $table->string('shipping_country_code', 2)->nullable()->after('shipping_country');
            }
            if (!Schema::hasColumn('orders', 'shipping_state_code')) {
                $table->string('shipping_state_code', 32)->nullable()->after('shipping_state');
            }
            if (!Schema::hasColumn('orders', 'display_currency')) {
                $table->string('display_currency', 3)->default('USD')->after('total');
            }
            if (!Schema::hasColumn('orders', 'fx_rate')) {
                $table->decimal('fx_rate', 14, 6)->default(1)->after('display_currency');
            }
            if (!Schema::hasColumn('orders', 'display_total')) {
                $table->decimal('display_total', 12, 2)->nullable()->after('fx_rate');
            }
        });

        Schema::table('addresses', function (Blueprint $table) {
            if (!Schema::hasColumn('addresses', 'country_code')) {
                $table->string('country_code', 2)->nullable()->after('country');
            }
            if (!Schema::hasColumn('addresses', 'state_code')) {
                $table->string('state_code', 32)->nullable()->after('state');
            }
        });

        if (Schema::hasTable('settings') && !Setting::where('key', 'ship_to_unlisted_countries')->exists()) {
            Setting::create([
                'key' => 'ship_to_unlisted_countries',
                'value' => '0',
                'group' => 'shipping',
                'is_public' => true,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('addresses', function (Blueprint $table) {
            foreach (['country_code', 'state_code'] as $col) {
                if (Schema::hasColumn('addresses', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('orders', function (Blueprint $table) {
            foreach (['shipping_country_code', 'shipping_state_code', 'display_currency', 'fx_rate', 'display_total'] as $col) {
                if (Schema::hasColumn('orders', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('currency_rates');
        Schema::dropIfExists('shipping_zone_countries');
        Schema::dropIfExists('shipping_zones');
    }
};
