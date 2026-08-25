<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_variations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('scale', 50); // e.g. '1/8', '1/6', '1/4', '1/12', 'Chibi'
            $table->string('scale_label')->nullable(); // e.g. '1/8 Scale (20-24 cm)'
            $table->decimal('height_cm', 6, 1)->nullable(); // e.g. 24.0
            $table->decimal('price', 10, 2);
            $table->decimal('compare_price', 10, 2)->nullable();
            $table->string('sku', 100)->nullable();
            $table->integer('stock_qty')->default(5);
            $table->boolean('is_default')->default(false);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['product_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_variations');
    }
};
