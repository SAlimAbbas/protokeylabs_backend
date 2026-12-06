<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            if (!Schema::hasColumn('reviews', 'image_url')) {
                $table->string('image_url', 500)->nullable()->after('body');
            }
            if (!Schema::hasColumn('reviews', 'image_path')) {
                $table->string('image_path', 500)->nullable()->after('image_url');
            }
        });
    }

    public function down(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            if (Schema::hasColumn('reviews', 'image_path')) {
                $table->dropColumn('image_path');
            }
            if (Schema::hasColumn('reviews', 'image_url')) {
                $table->dropColumn('image_url');
            }
        });
    }
};
