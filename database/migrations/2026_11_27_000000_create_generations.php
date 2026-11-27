<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('request_id');
            $table->uuid('correlation_id')->unique();
            $table->string('provider_id')->nullable()->unique();
            $table->string('status')->default('queued');
            $table->text('prompt');
            $table->string('size');
            $table->string('quality');
            $table->json('reference_images');
            $table->string('estimated_charge_usd');
            $table->string('provider_cost_usd')->nullable();
            $table->string('final_charge_usd')->nullable();
            $table->json('rates')->nullable();
            $table->json('usage')->nullable();
            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('next_sync_at')->nullable()->index();
            $table->unsignedTinyInteger('sync_attempts')->default(0);
            $table->boolean('submission_uncertain')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'request_id']);
            $table->index(['user_id', 'id']);
        });

        Schema::create('pixelforge_events', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->timestamp('received_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pixelforge_events');
        Schema::dropIfExists('generations');
    }
};
