<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('custom_order_requests', function (Blueprint $table) {
            $table->string('size_preference', 50)->change();
            $table->string('phone', 20)->nullable()->change();
        });

        Schema::table('reviews', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
            if (!Schema::hasColumn('reviews', 'author_name')) {
                $table->string('author_name', 120)->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('reviews', 'is_verified')) {
                $table->boolean('is_verified')->default(false)->after('is_approved');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $drop = [];
            if (Schema::hasColumn('reviews', 'is_verified')) {
                $drop[] = 'is_verified';
            }
            if (Schema::hasColumn('reviews', 'author_name')) {
                $drop[] = 'author_name';
            }
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });
    }
};
