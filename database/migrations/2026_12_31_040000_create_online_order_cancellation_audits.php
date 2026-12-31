<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('online_order_cancellation_audits')) {
            Schema::create('online_order_cancellation_audits', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique('online_order_cancel_audit_ulid_uq');
                $table->unsignedBigInteger('company_id');
                $table->unsignedBigInteger('branch_id');
                $table->unsignedBigInteger('online_order_request_id')->unique('online_order_cancel_audit_req_uq');
                $table->unsignedBigInteger('online_qr_operation_id')->nullable();
                $table->unsignedBigInteger('order_id')->nullable()->unique('online_order_cancel_audit_order_uq');
                $table->unsignedBigInteger('dynamic_qr_intent_id')->nullable()->unique('online_order_cancel_audit_intent_uq');
                $table->unsignedBigInteger('cash_session_id')->nullable();
                $table->foreignId('cancelled_by')->constrained('users')->restrictOnDelete();
                $table->string('actor_role', 24);
                $table->boolean('had_operational_effects')->default(false);
                $table->string('bank_qr_id')->nullable();
                $table->string('bank_status', 20)->nullable();
                $table->dateTime('bank_checked_at')->nullable();
                $table->text('reason');
                $table->text('bank_evidence');
                $table->text('inventory_snapshot');
                $table->dateTime('cancelled_at');

                $table->index(['company_id', 'branch_id', 'cancelled_at'], 'online_order_cancel_audit_branch_ix');
                $table->foreign(['online_order_request_id', 'company_id', 'branch_id'], 'online_order_cancel_audit_req_fk')
                    ->references(['id', 'company_id', 'branch_id'])->on('online_order_requests')->restrictOnDelete();
                $table->foreign('online_qr_operation_id', 'online_order_cancel_audit_op_fk')
                    ->references('id')->on('online_qr_operations')->restrictOnDelete();
                $table->foreign('order_id', 'online_order_cancel_audit_order_fk')
                    ->references('id')->on('orders')->restrictOnDelete();
                $table->foreign('dynamic_qr_intent_id', 'online_order_cancel_audit_intent_fk')
                    ->references('id')->on('dynamic_qr_intents')->restrictOnDelete();
                $table->foreign('cash_session_id', 'online_order_cancel_audit_cash_fk')
                    ->references('id')->on('cash_sessions')->restrictOnDelete();
            });
        } else {
            $this->ensureIndexesAndForeignKeys();
        }

        $this->ensureImmutabilityTriggers();
    }

    public function down(): void
    {
        throw new RuntimeException('Las auditorías de cancelación de pedidos online deben conservarse.');
    }

    private function ensureIndexesAndForeignKeys(): void
    {
        $existingIndexes = array_map(
            static fn (array $index): string => strtolower((string) ($index['name'] ?? '')),
            Schema::getIndexes('online_order_cancellation_audits'),
        );

        Schema::table('online_order_cancellation_audits', function (Blueprint $table) use ($existingIndexes): void {
            if (! in_array('online_order_cancel_audit_ulid_uq', $existingIndexes, true)) {
                $table->unique('ulid', 'online_order_cancel_audit_ulid_uq');
            }
            if (! in_array('online_order_cancel_audit_req_uq', $existingIndexes, true)) {
                $table->unique('online_order_request_id', 'online_order_cancel_audit_req_uq');
            }
            if (! in_array('online_order_cancel_audit_order_uq', $existingIndexes, true)) {
                $table->unique('order_id', 'online_order_cancel_audit_order_uq');
            }
            if (! in_array('online_order_cancel_audit_intent_uq', $existingIndexes, true)) {
                $table->unique('dynamic_qr_intent_id', 'online_order_cancel_audit_intent_uq');
            }
            if (! in_array('online_order_cancel_audit_branch_ix', $existingIndexes, true)) {
                $table->index(['company_id', 'branch_id', 'cancelled_at'], 'online_order_cancel_audit_branch_ix');
            }
        });

        if (DB::connection()->getDriverName() !== 'mysql') {
            return;
        }

        $existingForeignKeys = array_map(
            static fn (array $fk): string => strtolower((string) ($fk['name'] ?? '')),
            Schema::getForeignKeys('online_order_cancellation_audits'),
        );

        Schema::table('online_order_cancellation_audits', function (Blueprint $table) use ($existingForeignKeys): void {
            if (! in_array('online_order_cancellation_audits_cancelled_by_foreign', $existingForeignKeys, true)) {
                $table->foreign('cancelled_by')->references('id')->on('users')->restrictOnDelete();
            }
            if (! in_array('online_order_cancel_audit_req_fk', $existingForeignKeys, true)) {
                $table->foreign(['online_order_request_id', 'company_id', 'branch_id'], 'online_order_cancel_audit_req_fk')
                    ->references(['id', 'company_id', 'branch_id'])->on('online_order_requests')->restrictOnDelete();
            }
            if (! in_array('online_order_cancel_audit_op_fk', $existingForeignKeys, true)) {
                $table->foreign('online_qr_operation_id', 'online_order_cancel_audit_op_fk')
                    ->references('id')->on('online_qr_operations')->restrictOnDelete();
            }
            if (! in_array('online_order_cancel_audit_order_fk', $existingForeignKeys, true)) {
                $table->foreign('order_id', 'online_order_cancel_audit_order_fk')
                    ->references('id')->on('orders')->restrictOnDelete();
            }
            if (! in_array('online_order_cancel_audit_intent_fk', $existingForeignKeys, true)) {
                $table->foreign('dynamic_qr_intent_id', 'online_order_cancel_audit_intent_fk')
                    ->references('id')->on('dynamic_qr_intents')->restrictOnDelete();
            }
            if (! in_array('online_order_cancel_audit_cash_fk', $existingForeignKeys, true)) {
                $table->foreign('cash_session_id', 'online_order_cancel_audit_cash_fk')
                    ->references('id')->on('cash_sessions')->restrictOnDelete();
            }
        });
    }

    private function ensureImmutabilityTriggers(): void
    {
        $driver = DB::connection()->getDriverName();
        foreach (['update', 'delete'] as $verb) {
            $trigger = 'online_order_cancel_audits_no_'.$verb;
            if ($driver === 'sqlite') {
                if (DB::table('sqlite_master')->where('type', 'trigger')->where('name', $trigger)->exists()) {
                    continue;
                }
                DB::unprepared("CREATE TRIGGER {$trigger} BEFORE ".strtoupper($verb)." ON online_order_cancellation_audits BEGIN SELECT RAISE(ABORT, 'Las auditorías de cancelación online son inmutables'); END");
            } elseif ($driver === 'mysql') {
                if (DB::table('information_schema.TRIGGERS')
                    ->where('TRIGGER_SCHEMA', DB::connection()->getDatabaseName())
                    ->where('TRIGGER_NAME', $trigger)
                    ->exists()) {
                    continue;
                }
                try {
                    DB::unprepared("CREATE TRIGGER {$trigger} BEFORE ".strtoupper($verb)." ON online_order_cancellation_audits FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las auditorías de cancelación online son inmutables'");
                } catch (QueryException $exception) {
                    $mysqlErrno = (int) ($exception->errorInfo[1] ?? 0);
                    if ($mysqlErrno === 1359) {
                        continue;
                    }
                    // Shared hosting (e.g. SiteGround) may withhold TRIGGER / SUPER privileges (1142, 1227, 1419).
                    // Preserve migration completion while keeping Eloquent model-level immutability active.
                    if (in_array($mysqlErrno, [1142, 1227, 1419], true)) {
                        Log::warning('online_order_cancellation_audits_trigger_skipped_privilege', [
                            'trigger' => $trigger,
                            'mysql_errno' => $mysqlErrno,
                        ]);

                        continue;
                    }

                    throw $exception;
                }
            } else {
                throw new RuntimeException('Motor no compatible con auditorías inmutables de cancelación online.');
            }
        }
    }
};
