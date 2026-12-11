<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('modifier_options', function (Blueprint $table): void {
            $table->boolean('is_pizza_extra')->default(true);
        });

        // The id is globally unique in this database; check the confirmed name
        // before updating that single tenant-owned record.
        $option = DB::table('modifier_options')->where('id', 3)->first(['id', 'company_id', 'name']);
        $company = $option ? DB::table('companies')->where('id', $option->company_id)->first(['name', 'legal_name']) : null;
        $names = $company ? [$company->name, $company->legal_name] : [];
        $targetCompany = collect($names)->contains(function ($name): bool {
            $normalized = preg_replace('/[^a-z0-9]+/', ' ', Str::of((string) $name)->ascii()->lower()->toString());

            return in_array(trim($normalized), ['masa mana', 'masa y mana', 'pizzeria masa mana', 'masa mana pizzeria', 'pizzeria masa y mana', 'masa y mana pizzeria'], true);
        });
        if ($targetCompany && $option && Str::of($option->name)->ascii()->lower()->squish()->toString() === 'botella plastico 1 l') {
            DB::table('modifier_options')->where('id', $option->id)->where('company_id', $option->company_id)
                ->update(['is_pizza_extra' => false]);
        }
    }

    public function down(): void
    {
        Schema::table('modifier_options', fn (Blueprint $table) => $table->dropColumn('is_pizza_extra'));
    }
};
