<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_MATERIALS_HTML = '<ul><li>Sculpted at 8K UV Resin precision to eliminate visible layer stepping.</li><li>Hand-airbrushed with high-pigment acrylic lacquers and UV-resistant top coat.</li><li>Base features embedded magnetic keyways for effortless assembly without glue.</li></ul>';

    public function up(): void
    {
        if (!Schema::hasColumn('products', 'materials_and_finish')) {
            Schema::table('products', function (Blueprint $table) {
                $table->text('materials_and_finish')->nullable()->after('description');
            });
        }

        if (Schema::hasTable('settings') && !Setting::where('key', 'materials_and_finish')->exists()) {
            Setting::create([
                'key' => 'materials_and_finish',
                'value' => self::DEFAULT_MATERIALS_HTML,
                'group' => 'general',
                'is_public' => true,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'materials_and_finish')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropColumn('materials_and_finish');
            });
        }
    }
};
