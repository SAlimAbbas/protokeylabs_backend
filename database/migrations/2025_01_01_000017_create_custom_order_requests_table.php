<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('custom_order_requests', function (Blueprint $table) {
            $table->id();
            $table->string('reference_number')->unique();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('email');
            $table->string('phone', 20);
            $table->string('character_name');
            $table->string('series_reference')->nullable();
            $table->enum('size_preference', ['chibi', 'standard', 'large']);
            $table->string('budget_range', 50)->nullable();
            $table->text('notes')->nullable();
            $table->json('reference_images')->nullable();
            $table->enum('status', [
                'new', 'reviewing', 'quoted', 'accepted', 'in_production', 'shipped', 'rejected', 'completed'
            ])->default('new');
            $table->text('admin_notes')->nullable();
            $table->decimal('quoted_price', 10, 2)->nullable();
            $table->timestamp('quoted_at')->nullable();
            $table->timestamps();
            $table->index('email');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('custom_order_requests');
    }
};
