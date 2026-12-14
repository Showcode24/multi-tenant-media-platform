<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shared catalogue: one logical title (catalog_items, published to apps under public_id) mapped to the
 * stream ID it has on each provider line (catalog_item_sources). Provider stream IDs are only ever used
 * on the line they belong to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_items', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 10);                         // movie | live
            $table->unsignedBigInteger('public_id');            // the stream_id apps see and request
            $table->string('name', 512);
            $table->string('match_key', 191);                   // normalised name (+ year) used to match lines
            $table->string('category_id', 32)->nullable();
            $table->unsignedBigInteger('category_line_id')->nullable(); // line whose category IDs category_id uses
            $table->string('container_extension', 10)->nullable();
            $table->longText('payload')->nullable();            // provider entry (no direct_source), for listings
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['kind', 'public_id']);
            $table->index(['kind', 'match_key']);
            $table->index(['kind', 'active', 'category_id']);
        });

        Schema::create('catalog_item_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('catalog_item_id')->constrained('catalog_items')->cascadeOnDelete();
            $table->foreignId('provider_line_id')->constrained('provider_lines')->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('provider_stream_id', 32);
            $table->string('container_extension', 10)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
            $table->unique(['provider_line_id', 'kind', 'provider_stream_id'], 'cis_line_kind_stream_unique');
            $table->index('catalog_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_item_sources');
        Schema::dropIfExists('catalog_items');
    }
};
