<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('online_unissued_resolutions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('online_order_request_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('dynamic_qr_intent_id')->unique()->constrained('dynamic_qr_intents')->restrictOnDelete();
            $table->foreignId('resolved_by')->constrained('users')->restrictOnDelete();
            $table->text('evidence');
            $table->text('technical_evidence');
            $table->timestamp('resolved_at');
            $table->foreign(['online_order_request_id', 'company_id', 'branch_id'], 'unissued_request_scope_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_order_requests')->restrictOnDelete();
        });
        $driver = DB::getDriverName();
        foreach (['update', 'delete'] as $verb) {
            $trigger = 'online_unissued_no_'.$verb;
            if ($driver === 'sqlite') {
                DB::unprepared("CREATE TRIGGER $trigger BEFORE ".strtoupper($verb)." ON online_unissued_resolutions BEGIN SELECT RAISE(ABORT, 'Las resoluciones son inmutables'); END");
            } elseif ($driver === 'mysql') {
                DB::unprepared("CREATE TRIGGER $trigger BEFORE ".strtoupper($verb)." ON online_unissued_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las resoluciones son inmutables'");
            } else {
                throw new RuntimeException('Motor no compatible con resoluciones inmutables.');
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Las resoluciones financieras deben conservarse.');
    }
};
