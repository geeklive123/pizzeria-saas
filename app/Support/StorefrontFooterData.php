<?php

namespace App\Support;

use App\Models\Branch;
use App\Models\Company;

class StorefrontFooterData
{
    /**
     * Resolve normalized form values for the admin online store settings screen.
     *
     * @return array{
     *     commercial_description: string,
     *     contact_phone: string,
     *     contact_email: string,
     *     whatsapp_number: string,
     *     whatsapp_enabled: bool,
     *     facebook_url: string,
     *     facebook_enabled: bool,
     *     instagram_url: string,
     *     instagram_enabled: bool,
     *     tiktok_url: string,
     *     tiktok_enabled: bool
     * }
     */
    public static function formValues(Company $company, Branch $branch): array
    {
        $settings = is_array($company->storefront_settings) ? $company->storefront_settings : [];
        $configured = (bool) ($settings['configured'] ?? false);
        $branchKey = (string) $branch->getKey();
        $branchSettings = is_array($settings['branches'][$branchKey] ?? null)
            ? $settings['branches'][$branchKey]
            : [];
        $branchConfigured = (bool) ($branchSettings['configured'] ?? false);

        $defaultPhone = $branchConfigured
            ? ($branchSettings['contact_phone'] ?? '')
            : ($branch->phone ?: ($configured ? ($settings['contact_phone'] ?? '') : ($settings['contact_phone'] ?? $company->phone ?? '')));

        $defaultEmail = $configured
            ? ($settings['contact_email'] ?? '')
            : ($settings['contact_email'] ?? $company->email ?? '');

        return [
            'commercial_description' => trim((string) ($settings['commercial_description'] ?? '')),
            'contact_phone' => trim((string) $defaultPhone),
            'contact_email' => trim((string) $defaultEmail),
            'whatsapp_number' => trim((string) ($settings['whatsapp_number'] ?? '')),
            'whatsapp_enabled' => (bool) ($settings['whatsapp_enabled'] ?? false),
            'facebook_url' => trim((string) ($settings['facebook_url'] ?? '')),
            'facebook_enabled' => (bool) ($settings['facebook_enabled'] ?? false),
            'instagram_url' => trim((string) ($settings['instagram_url'] ?? '')),
            'instagram_enabled' => (bool) ($settings['instagram_enabled'] ?? false),
            'tiktok_url' => trim((string) ($settings['tiktok_url'] ?? '')),
            'tiktok_enabled' => (bool) ($settings['tiktok_enabled'] ?? false),
        ];
    }

    /**
     * Resolve sanitized public footer presentation data scoped strictly to the tenant company and branch.
     *
     * @return array{
     *     company_name: string,
     *     commercial_description: ?string,
     *     branch_name: string,
     *     branch_address: ?string,
     *     hours: array<int, array{days: string, time: string, note?: ?string}>,
     *     map_url: ?string,
     *     contact_phone: ?string,
     *     tel_href: ?string,
     *     whatsapp_number: ?string,
     *     whatsapp_url: ?string,
     *     contact_email: ?string,
     *     mailto_href: ?string,
     *     has_contact: bool,
     *     social_links: array<int, array{key: string, label: string, url: string}>
     * }
     */
    public static function forStorefront(Company $company, Branch $branch, ?string $host = null): array
    {
        $values = self::formValues($company, $branch);

        $description = $values['commercial_description'] !== '' ? $values['commercial_description'] : null;
        $branchAddress = trim((string) ($branch->address ?? ''));
        $branchAddress = $branchAddress !== '' ? $branchAddress : null;

        $location = self::resolveTenantLocationConfig($company, $branch, $host);
        $hours = self::normalizeHours($location['hours'] ?? []);
        $mapUrl = self::resolveMapUrl($company, $branch, $branchAddress, $location['map_url'] ?? null);

        $contactPhone = $values['contact_phone'] !== '' ? $values['contact_phone'] : null;
        $telDigits = $contactPhone !== null ? preg_replace('/[^0-9+]/', '', $contactPhone) : '';
        $onlyDigits = preg_replace('/\D+/', '', (string) $telDigits);
        if ($contactPhone === null || $telDigits === '' || strlen((string) $onlyDigits) < 6) {
            $contactPhone = null;
            $telHref = null;
        } else {
            $telHref = 'tel:'.$telDigits;
        }

        $whatsappDisplay = null;
        $whatsappUrl = null;
        if ($values['whatsapp_enabled'] && $values['whatsapp_number'] !== '') {
            $waDigits = preg_replace('/\D+/', '', $values['whatsapp_number']);
            if (is_string($waDigits) && strlen($waDigits) >= 8 && strlen($waDigits) <= 15) {
                $whatsappDisplay = $values['whatsapp_number'];
                $whatsappUrl = 'https://wa.me/'.$waDigits;
            }
        }

        $contactEmail = $values['contact_email'] !== '' && filter_var($values['contact_email'], FILTER_VALIDATE_EMAIL)
            ? $values['contact_email']
            : null;
        $mailtoHref = $contactEmail !== null ? 'mailto:'.$contactEmail : null;

        $socialLinks = [];
        foreach ([
            ['key' => 'instagram', 'label' => 'Instagram', 'enabled' => $values['instagram_enabled'], 'url' => $values['instagram_url']],
            ['key' => 'facebook', 'label' => 'Facebook', 'enabled' => $values['facebook_enabled'], 'url' => $values['facebook_url']],
            ['key' => 'tiktok', 'label' => 'TikTok', 'enabled' => $values['tiktok_enabled'], 'url' => $values['tiktok_url']],
        ] as $network) {
            $safeUrl = $network['enabled'] ? self::sanitizeHttpUrl($network['url']) : null;
            if ($safeUrl !== null) {
                $socialLinks[] = [
                    'key' => $network['key'],
                    'label' => $network['label'],
                    'url' => $safeUrl,
                ];
            }
        }

        if ($whatsappUrl !== null) {
            $socialLinks[] = [
                'key' => 'whatsapp',
                'label' => 'WhatsApp',
                'url' => $whatsappUrl,
            ];
        }

        return [
            'company_name' => $company->name,
            'commercial_description' => $description,
            'branch_name' => $branch->name,
            'branch_address' => $branchAddress,
            'hours' => $hours,
            'map_url' => $mapUrl,
            'contact_phone' => $contactPhone,
            'tel_href' => $telHref,
            'whatsapp_number' => $whatsappDisplay,
            'whatsapp_url' => $whatsappUrl,
            'contact_email' => $contactEmail,
            'mailto_href' => $mailtoHref,
            'has_contact' => $telHref !== null || $whatsappUrl !== null || $mailtoHref !== null,
            'social_links' => $socialLinks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function resolveTenantLocationConfig(Company $company, Branch $branch, ?string $host): array
    {
        $domains = config('storefront.domains', []);
        $normalizedHost = $host !== null ? strtolower(trim($host)) : '';

        if ($normalizedHost !== '' && isset($domains[$normalizedHost]) && is_array($domains[$normalizedHost])) {
            $domainConfig = $domains[$normalizedHost];
            $matchesCompany = (int) ($domainConfig['company_id'] ?? 0) === (int) $company->getKey();
            $matchesBranch = ! isset($domainConfig['branch_id']) || (int) $domainConfig['branch_id'] === (int) $branch->getKey();

            if ($matchesCompany && $matchesBranch) {
                return is_array($domainConfig['location'] ?? null) ? $domainConfig['location'] : [];
            }
        }

        $isDefaultTenant = (int) config('storefront.default.company_id') === (int) $company->getKey()
            && (int) config('storefront.default.branch_id') === (int) $branch->getKey();

        if ($isDefaultTenant) {
            $location = config('storefront.location', []);

            return is_array($location) ? $location : [];
        }

        return [];
    }

    /**
     * @return array<int, array{days: string, time: string, note?: ?string}>
     */
    private static function normalizeHours(mixed $rawHours): array
    {
        if (! is_array($rawHours)) {
            return [];
        }

        $normalized = [];
        foreach ($rawHours as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $days = trim((string) ($entry['days'] ?? ''));
            $time = trim((string) ($entry['time'] ?? ''));
            $note = trim((string) ($entry['note'] ?? ''));

            if ($days === '' || $time === '') {
                continue;
            }

            $normalized[] = [
                'days' => $days,
                'time' => $time,
                'note' => $note !== '' ? $note : null,
            ];
        }

        return $normalized;
    }

    private static function resolveMapUrl(Company $company, Branch $branch, ?string $branchAddress, mixed $configuredMapUrl): ?string
    {
        if (is_string($configuredMapUrl)) {
            $safeConfigured = self::sanitizeHttpUrl($configuredMapUrl);
            if ($safeConfigured !== null) {
                return $safeConfigured;
            }
        }

        if ($branchAddress !== null) {
            $query = $branch->name !== '' ? $branch->name.', '.$branchAddress : $branchAddress;

            return 'https://www.google.com/maps/search/?api=1&query='.rawurlencode($query);
        }

        $branchCoords = config('storefront.delivery.branches.'.$company->getKey().':'.$branch->getKey());
        if (is_array($branchCoords) && isset($branchCoords['latitude'], $branchCoords['longitude'])
            && is_numeric($branchCoords['latitude']) && is_numeric($branchCoords['longitude'])) {
            return 'https://www.google.com/maps/search/?api=1&query='
                .rawurlencode($branchCoords['latitude'].','.$branchCoords['longitude']);
        }

        return null;
    }

    public static function sanitizeHttpUrl(?string $value): ?string
    {
        $trimmed = trim((string) $value);
        if ($trimmed === '' || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = trim((string) parse_url($trimmed, PHP_URL_HOST));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return $trimmed;
    }
}
