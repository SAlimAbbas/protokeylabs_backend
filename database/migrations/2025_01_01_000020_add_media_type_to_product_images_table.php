<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->string('media_type', 20)->default('image')->after('url'); // 'image' or 'video'
            $table->string('thumbnail_url')->nullable()->after('media_type');
        });
    }

    public function down(): void
    {
        Schema::table('product_images', function (Blueprint $table) {
            $table->dropColumn(['media_type', 'thumbnail_url']);
        });
    }
};
