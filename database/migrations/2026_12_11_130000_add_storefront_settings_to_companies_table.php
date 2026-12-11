<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('companies', 'storefront_settings')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->json('storefront_settings')->nullable()->after('table_charge_mode');
            });
        }

        // Seed initial online store WhatsApp contact only for an existing unconfigured Masa & Maña tenant row
        $initialRaw = trim((string) config('storefront.checkout_whatsapp.number', '59157718695'));
        $digits = preg_replace('/\D+/', '', $initialRaw);
        if (is_string($digits) && strlen($digits) >= 8) {
            $formattedWhatsapp = str_starts_with($digits, '591') && strlen($digits) === 11
                ? '+591 '.substr($digits, 3)
                : '+'.$digits;

            DB::table('companies')
                ->where('name', 'Masa & Maña')
                ->whereNull('storefront_settings')
                ->update([
                    'storefront_settings' => json_encode([
                        'configured' => false,
                        'whatsapp_number' => $formattedWhatsapp,
                        'whatsapp_enabled' => true,
                    ], JSON_UNESCAPED_UNICODE),
                ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('companies', 'storefront_settings')) {
            Schema::table('companies', function (Blueprint $table): void {
                $table->dropColumn('storefront_settings');
            });
        }
    }
};
