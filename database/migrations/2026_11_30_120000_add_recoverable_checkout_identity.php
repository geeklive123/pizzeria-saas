<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('online_checkout_guards', function (Blueprint $table): void {
            $table->uuid('public_id')->nullable()->unique('checkout_public_id_uq');
            $table->char('capability_hash', 64)->nullable();
            $table->timestamp('capability_revoked_at')->nullable();
        });

        Schema::create('online_checkout_identity_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('checkout_guard_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->string('event', 24);
            $table->timestamp('created_at');
            $table->foreign(['checkout_guard_id', 'company_id', 'branch_id'], 'checkout_identity_event_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_checkout_guards')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Las identidades de checkout y su auditoría deben conservarse.');
    }
};
