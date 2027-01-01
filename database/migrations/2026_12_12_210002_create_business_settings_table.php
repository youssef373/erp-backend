<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Creates the business settings table.
 *
 * Stores key/value business configuration such as the PO approval limit
 * (per supplier), the stock count adjustment threshold (global), and the
 * tax rate (per product). Each setting has a type so the value can be cast
 * back to its native PHP type when read.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('business_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key');
            $table->text('value');
            $table->string('type'); // 'integer' | 'decimal' | 'boolean' | 'string'
            $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->unique(['key', 'supplier_id', 'product_id']);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('business_settings');
    }
};
