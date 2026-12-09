<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER online_qr_resolution_no_update BEFORE UPDATE ON online_qr_resolutions BEGIN SELECT RAISE(ABORT, 'Las resoluciones son inmutables'); END");
            DB::unprepared("CREATE TRIGGER online_qr_resolution_no_delete BEFORE DELETE ON online_qr_resolutions BEGIN SELECT RAISE(ABORT, 'Las resoluciones son inmutables'); END");
        } elseif ($driver === 'mysql') {
            DB::unprepared("CREATE TRIGGER online_qr_resolution_no_update BEFORE UPDATE ON online_qr_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las resoluciones son inmutables'");
            DB::unprepared("CREATE TRIGGER online_qr_resolution_no_delete BEFORE DELETE ON online_qr_resolutions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Las resoluciones son inmutables'");
        } else {
            throw new RuntimeException('Motor no compatible con resoluciones inmutables.');
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Las resoluciones financieras deben conservarse para auditoría.');
    }
};
