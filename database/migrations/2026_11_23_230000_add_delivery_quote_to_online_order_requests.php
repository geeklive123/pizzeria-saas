<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_order_requests', function (Blueprint $table): void {
            $table->decimal('delivery_route_distance_m', 12, 3)->nullable();
            $table->decimal('delivery_amount', 12, 2)->nullable();
            $table->string('delivery_quote_provider', 30)->nullable();
            $table->string('delivery_tariff_version', 40)->nullable();
            $table->timestamp('delivery_quote_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('online_order_requests', function (Blueprint $table): void {
            $table->dropColumn(['delivery_route_distance_m', 'delivery_amount', 'delivery_quote_provider', 'delivery_tariff_version', 'delivery_quote_expires_at']);
        });
    }
};
