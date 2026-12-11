<?php

namespace App\Actions;

use App\Models\Branch;
use App\Models\Company;
use Illuminate\Support\Facades\DB;

class UpdateStorefrontSettingsAction
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function execute(Company $company, Branch $branch, array $data): void
    {
        DB::transaction(function () use ($company, $branch, $data): void {
            $current = is_array($company->storefront_settings) ? $company->storefront_settings : [];
            $branches = is_array($current['branches'] ?? null) ? $current['branches'] : [];
            $branchKey = (string) $branch->getKey();

            $branches[$branchKey] = array_replace(
                is_array($branches[$branchKey] ?? null) ? $branches[$branchKey] : [],
                [
                    'configured' => true,
                    'contact_phone' => $data['contact_phone'] ?? null,
                ]
            );

            $nextSettings = array_replace($current, [
                'configured' => true,
                'commercial_description' => $data['commercial_description'] ?? null,
                'contact_phone' => $data['contact_phone'] ?? null,
                'contact_email' => $data['contact_email'] ?? null,
                'whatsapp_number' => $data['whatsapp_number'] ?? null,
                'whatsapp_enabled' => (bool) ($data['whatsapp_enabled'] ?? false),
                'facebook_url' => $data['facebook_url'] ?? null,
                'facebook_enabled' => (bool) ($data['facebook_enabled'] ?? false),
                'instagram_url' => $data['instagram_url'] ?? null,
                'instagram_enabled' => (bool) ($data['instagram_enabled'] ?? false),
                'tiktok_url' => $data['tiktok_url'] ?? null,
                'tiktok_enabled' => (bool) ($data['tiktok_enabled'] ?? false),
                'branches' => $branches,
            ]);

            $company->update([
                'storefront_settings' => $nextSettings,
            ]);
        });
    }
}
