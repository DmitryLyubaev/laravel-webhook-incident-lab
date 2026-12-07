<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->string('order_id', 64)->primary();
            $table->string('event_id', 64)->unique();
            $table->char('delivery_key', 64)->unique();
            $table->string('sku', 64);
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('total_cents');
            $table->string('state', 20);
            $table->unsignedInteger('run')->default(1);
            $table->string('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('delivery_attempts', function (Blueprint $table): void {
            $table->id();
            $table->string('order_id', 64);
            $table->unsignedInteger('run');
            $table->unsignedInteger('number');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('outcome', 20);
            $table->string('error')->nullable();
            $table->timestamp('created_at');
            $table->unique(['order_id', 'run', 'number']);
            $table->foreign('order_id')->references('order_id')->on('orders')->cascadeOnDelete();
        });

        Schema::create('jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });

        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
        Schema::dropIfExists('jobs');
        Schema::dropIfExists('delivery_attempts');
        Schema::dropIfExists('orders');
    }
};
