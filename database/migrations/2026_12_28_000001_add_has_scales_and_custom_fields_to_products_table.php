<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            if (!Schema::hasColumn('products', 'has_scales')) {
                $table->boolean('has_scales')->default(true)->after('material');
            }
            if (!Schema::hasColumn('products', 'custom_fields')) {
                $table->json('custom_fields')->nullable()->after('has_scales');
            }
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $drop = [];
            if (Schema::hasColumn('products', 'custom_fields')) {
                $drop[] = 'custom_fields';
            }
            if (Schema::hasColumn('products', 'has_scales')) {
                $drop[] = 'has_scales';
            }
            if (!empty($drop)) {
                $table->dropColumn($drop);
            }
        });
    }
};
