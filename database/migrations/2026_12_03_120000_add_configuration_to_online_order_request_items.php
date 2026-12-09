<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_order_request_items', function (Blueprint $table): void {
            $table->json('configuration')->nullable();
        });
    }

    public function down(): void
    {
        throw new LogicException('La configuración de pedidos online es evidencia comercial y no puede eliminarse mediante rollback.');
    }
};
