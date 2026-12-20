<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sales App v1.1: push tokens, in-app notification feed, order edit history.
 * (japspos has no team chat, so no chat tables.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sale_app_device_tokens')) {
            Schema::create('sale_app_device_tokens', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id')->index();
                $table->string('token', 512);
                $table->string('platform', 20)->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
                $table->unique('token', 'sale_app_device_tokens_token_unique');
            });
        }

        if (! Schema::hasTable('sale_app_notifications')) {
            Schema::create('sale_app_notifications', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('user_id');
                $table->string('type', 40);
                $table->string('title', 191);
                $table->string('body', 500)->nullable();
                $table->boolean('important')->default(false);
                $table->text('data')->nullable();
                $table->timestamp('read_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'read_at']);
            });
        }

        if (! Schema::hasTable('sale_order_revisions')) {
            Schema::create('sale_order_revisions', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->unsignedInteger('transaction_id')->index();
                $table->unsignedInteger('user_id')->nullable();
                $table->string('source', 30)->default('sales_app');
                $table->decimal('old_total', 22, 4)->default(0);
                $table->decimal('new_total', 22, 4)->default(0);
                $table->longText('old_lines')->nullable();
                $table->longText('new_lines')->nullable();
                $table->text('changes')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_order_revisions');
        Schema::dropIfExists('sale_app_notifications');
        Schema::dropIfExists('sale_app_device_tokens');
    }
};
