<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('auth_version')->default(1)->after('remember_token');
            $table->string('pending_email')->nullable()->after('email');
        });

        Schema::table('admin_users', function (Blueprint $table) {
            $table->unsignedInteger('auth_version')->default(1)->after('remember_token');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unique('razorpay_order_id');
            $table->timestamp('expires_at')->nullable()->after('cancelled_at');
            $table->string('refund_id')->nullable()->after('razorpay_signature');
            $table->timestamp('refunded_at')->nullable()->after('expires_at');
        });

        Schema::create('webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 32)->default('razorpay');
            $table->string('event_id')->unique();
            $table->string('event_type', 64)->nullable();
            $table->json('payload')->nullable();
            $table->timestamp('processed_at');
            $table->timestamps();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_email')->nullable();
            $table->string('action', 100);
            $table->string('target_type', 64)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['action', 'created_at']);
            $table->index(['actor_type', 'actor_id']);
        });

        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('subject');
            $table->text('message');
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('webhook_events');

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['razorpay_order_id']);
            $table->dropColumn(['expires_at', 'refund_id', 'refunded_at']);
        });

        Schema::table('admin_users', function (Blueprint $table) {
            $table->dropColumn('auth_version');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['auth_version', 'pending_email']);
        });
    }
};
