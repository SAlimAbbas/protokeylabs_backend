<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contact_messages') && !Schema::hasColumn('contact_messages', 'read_at')) {
            Schema::table('contact_messages', function (Blueprint $table) {
                $table->timestamp('read_at')->nullable()->after('ip_address');
            });
        }

        if (!Schema::hasTable('admin_notifications')) {
            Schema::create('admin_notifications', function (Blueprint $table) {
                $table->id();
                $table->string('type', 64)->index();
                $table->string('title', 180);
                $table->text('message');
                $table->string('link', 255)->nullable();
                $table->json('data')->nullable();
                $table->timestamp('read_at')->nullable()->index();
                $table->timestamps();

                $table->index(['read_at', 'created_at']);
            });
        }

        if (!Schema::hasTable('user_notifications')) {
            Schema::create('user_notifications', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('type', 64);
                $table->string('title', 180);
                $table->text('message');
                $table->string('link', 255)->nullable();
                $table->json('data')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'read_at', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_notifications');
        Schema::dropIfExists('admin_notifications');

        if (Schema::hasTable('contact_messages') && Schema::hasColumn('contact_messages', 'read_at')) {
            Schema::table('contact_messages', function (Blueprint $table) {
                $table->dropColumn('read_at');
            });
        }
    }
};
