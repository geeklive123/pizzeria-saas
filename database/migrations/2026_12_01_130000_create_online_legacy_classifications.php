<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_legacy_classifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('online_order_request_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('branch_id');
            $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
            $table->string('classification', 40);
            $table->text('evidence');
            $table->timestamp('created_at');
            $table->foreign(['online_order_request_id', 'company_id', 'branch_id'], 'online_legacy_class_request_fk')
                ->references(['id', 'company_id', 'branch_id'])->on('online_order_requests')->restrictOnDelete();
        });
        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER online_legacy_class_no_update BEFORE UPDATE ON online_legacy_classifications BEGIN SELECT RAISE(ABORT, 'Las clasificaciones son inmutables'); END");
            DB::unprepared("CREATE TRIGGER online_legacy_class_no_delete BEFORE DELETE ON online_legacy_classifications BEGIN SELECT RAISE(ABORT, 'Las clasificaciones son inmutables'); END");
        } elseif (DB::getDriverName() === 'mysql') {
            DB::unprepared("CREATE TRIGGER online_legacy_class_no_update BEFORE UPDATE ON online_legacy_classifications FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las clasificaciones son inmutables'");
            DB::unprepared("CREATE TRIGGER online_legacy_class_no_delete BEFORE DELETE ON online_legacy_classifications FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las clasificaciones son inmutables'");
        } else {
            throw new RuntimeException('Motor no compatible con evidencia inmutable.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Las clasificaciones históricas no pueden eliminarse automaticamente.');
    }
};
