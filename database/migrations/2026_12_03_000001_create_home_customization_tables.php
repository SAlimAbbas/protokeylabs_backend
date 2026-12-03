<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table) {
            $table->id();
            $table->string('title', 120);
            $table->string('desktop_image', 500);
            $table->string('mobile_image', 500);
            $table->string('link_type', 24)->default('none');
            $table->string('link_target', 255)->nullable();
            $table->string('link_url', 500)->nullable();
            $table->boolean('open_in_new_tab')->default(false);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sort_order'], 'banners_active_sort_idx');
        });

        Schema::create('collections', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 140)->unique();
            $table->text('description')->nullable();
            $table->string('cover_image', 500)->nullable();
            $table->string('type', 24)->default('rule');
            $table->string('rule', 32)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unsignedSmallInteger('product_limit')->default(12);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'sort_order'], 'collections_active_sort_idx');
        });

        Schema::create('collection_product', function (Blueprint $table) {
            $table->id();
            $table->foreignId('collection_id')->constrained('collections')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['collection_id', 'product_id'], 'col_prod_unique_idx');
            $table->index(['collection_id', 'position'], 'col_prod_pos_idx');
        });

        Schema::create('home_sections', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('title', 160)->nullable();
            $table->string('subtitle', 300)->nullable();
            $table->foreignId('collection_id')->nullable()->constrained('collections')->nullOnDelete();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order'], 'home_sections_active_sort_idx');
        });

        Schema::create('faqs', function (Blueprint $table) {
            $table->id();
            $table->string('question', 500);
            $table->text('answer');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order'], 'faqs_active_sort_idx');
        });

        // Default homepage layout so the homepage never goes blank after deploy (no sample products/banners/reviews).
        $now = now();
        $featuredCollectionId = DB::table('collections')->insertGetId([
            'name' => 'Featured figures',
            'slug' => 'featured',
            'description' => 'Featured hand-painted resin statues from the studio.',
            'type' => 'rule',
            'rule' => 'featured',
            'product_limit' => 12,
            'is_active' => true,
            'sort_order' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('home_sections')->insert([
            [
                'type' => 'banner_hero',
                'title' => null,
                'subtitle' => null,
                'collection_id' => null,
                'config' => null,
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'type' => 'series_strip',
                'title' => 'Browse by series',
                'subtitle' => 'Explore sculpted lines across anime and gaming titles.',
                'collection_id' => null,
                'config' => null,
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'type' => 'product_carousel',
                'title' => 'Featured figures',
                'subtitle' => '8K resin statues hand-painted in small production batches.',
                'collection_id' => $featuredCollectionId,
                'config' => null,
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'type' => 'commission_cta',
                'title' => 'Custom character commissions',
                'subtitle' => 'Submit reference art, choose scale and finish preferences, and request a sculpted quote from our workshop.',
                'collection_id' => null,
                'config' => json_encode([
                    'cta_label' => 'Request custom quote',
                    'href' => '/custom-order',
                ]),
                'is_active' => true,
                'sort_order' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('faqs');
        Schema::dropIfExists('home_sections');
        Schema::dropIfExists('collection_product');
        Schema::dropIfExists('collections');
        Schema::dropIfExists('banners');
    }
};
