<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_checkout_guards', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->char('session_digest', 64);
            $table->timestamps();
            $table->unique(['company_id', 'branch_id', 'session_digest'], 'checkout_session_scope_uq');
            $table->unique(['id', 'company_id', 'branch_id'], 'checkout_scope_uq');
            $table->foreign(['branch_id', 'company_id'], 'checkout_branch_fk')->references(['id', 'company_id'])->on('branches')->restrictOnDelete();
        });
        Schema::table('online_order_requests', function (Blueprint $table): void {
            $table->unsignedBigInteger('checkout_guard_id')->nullable();
            $table->foreign(['checkout_guard_id', 'company_id', 'branch_id'], 'request_checkout_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_checkout_guards')->restrictOnDelete();
        });
        Schema::table('dynamic_qr_intents', function (Blueprint $table): void {
            // Never cleared automatically. A bank status or local expiry is not proof
            // that a QR cannot settle late.
            $table->unsignedBigInteger('active_checkout_guard_id')->nullable()->unique();
            $table->foreign(['active_checkout_guard_id', 'company_id', 'branch_id'], 'intent_checkout_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_checkout_guards')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Las identidades y obligaciones de checkout deben conservarse para auditoria.');
    }
};
