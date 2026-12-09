<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_commercial_versions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('online_order_request_id')->unique();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->json('snapshot');
            $table->char('snapshot_hash', 64);
            $table->timestamp('created_at');
            $table->foreign(['online_order_request_id', 'company_id', 'branch_id'], 'online_commercial_request_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_order_requests')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER online_commercial_no_update BEFORE UPDATE ON online_commercial_versions BEGIN SELECT RAISE(ABORT, 'Las versiones comerciales son inmutables'); END");
            DB::unprepared("CREATE TRIGGER online_commercial_no_delete BEFORE DELETE ON online_commercial_versions BEGIN SELECT RAISE(ABORT, 'Las versiones comerciales son inmutables'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER online_commercial_no_update BEFORE UPDATE ON online_commercial_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las versiones comerciales son inmutables'");
            DB::unprepared("CREATE TRIGGER online_commercial_no_delete BEFORE DELETE ON online_commercial_versions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las versiones comerciales son inmutables'");
        } else {
            throw new RuntimeException('Motor no compatible con evidencia comercial inmutable.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Las versiones comerciales son evidencia y no pueden eliminarse automaticamente.');
    }
};
