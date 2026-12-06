<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('brands')) {
            Schema::create('brands', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('slug', 140)->unique();
                $table->boolean('is_active')->default(true)->index();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'brand_id')) {
                $table->foreignId('brand_id')
                    ->nullable()
                    ->after('category_id')
                    ->constrained('brands')
                    ->nullOnDelete();
            }
            $table->index(['is_active', 'category_id', 'brand_id', 'price'], 'idx_products_facet_filter');
        });

        if (!Schema::hasTable('attributes')) {
            Schema::create('attributes', function (Blueprint $table) {
                $table->id();
                $table->string('name', 120);
                $table->string('slug', 140)->unique();
                $table->string('type', 32)->default('checkbox'); // checkbox | range
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['type', 'sort_order'], 'idx_attributes_type_sort');
            });
        }

        if (!Schema::hasTable('attribute_values')) {
            Schema::create('attribute_values', function (Blueprint $table) {
                $table->id();
                $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
                $table->string('value', 160);
                $table->string('slug', 160);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['attribute_id', 'slug'], 'uq_attribute_values_attr_slug');
                $table->index(['attribute_id', 'sort_order'], 'idx_attribute_values_attr_sort');
            });
        }

        if (!Schema::hasTable('product_attribute_values')) {
            Schema::create('product_attribute_values', function (Blueprint $table) {
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->foreignId('attribute_value_id')->constrained('attribute_values')->cascadeOnDelete();

                $table->primary(['product_id', 'attribute_value_id'], 'pk_product_attribute_values');
                $table->index(['attribute_value_id', 'product_id'], 'idx_pav_value_product');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('attribute_values');
        Schema::dropIfExists('attributes');

        Schema::table('products', function (Blueprint $table) {
            try {
                $table->dropIndex('idx_products_facet_filter');
            } catch (\Throwable) {
            }
            if (Schema::hasColumn('products', 'brand_id')) {
                $table->dropConstrainedForeignId('brand_id');
            }
        });

        Schema::dropIfExists('brands');
    }
};
