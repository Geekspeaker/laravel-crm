<?php

namespace App\Support;

/**
 * Which section (segment) a lead belongs to, from its source name, and which custom
 * lead fields to hide for it.
 *
 * Krayin attributes are global to all leads, so the lead page and the edit form hide
 * the fields that belong to the other sections (leads/view/attributes.blade.php and
 * leads/edit.blade.php). A field can belong to more than one section, so a lead hides
 * only the fields its own section doesn't use.
 */
class LeadSegment
{
    /** Section => the custom lead fields shown only to that section's leads. */
    public const CODES = [
        'vc' => ['fund_stage', 'check_size', 'warm_intro_path'],
        'partner' => ['affiliate_network', 'category', 'payout_model', 'audience_fit', 'compliance_flag'],
        'hr' => ['company_size', 'industry', 'region', 'seats_or_students', 'edu_semester', 'ferpa_flag'],
        'publisher' => ['domain', 'feed_type', 'monthly_traffic', 'outbound_clicks_sent'],
        'chatgpt' => ['industry', 'company_size', 'region', 'expected_seats', 'seats_bought', 'outreach_date'],
    ];

    /** The section for a lead source name, or null for a source outside every section. */
    public static function forSource(?string $sourceName): ?string
    {
        $name = strtolower(trim((string) $sourceName));

        if ($name === '') {
            return null;
        }

        // First: the checks below match fragments ('hr', 'edu', ...) anywhere in the name.
        if (str_contains($name, 'chatgpt')) {
            return 'chatgpt';
        }

        if (str_contains($name, 'vc') || str_contains($name, 'invest')) {
            return 'vc';
        }

        if (str_contains($name, 'partner') || str_contains($name, 'reward') || str_contains($name, 'affiliate')) {
            return 'partner';
        }

        if (str_contains($name, 'hr') || str_contains($name, 'work') || str_contains($name, 'edu') || str_contains($name, 'people')) {
            return 'hr';
        }

        if (str_contains($name, 'publish')) {
            return 'publisher';
        }

        return null;
    }

    /** The other sections' fields, minus every field the lead's own section also uses. */
    public static function hiddenCodes(?string $sourceName): array
    {
        $active = self::forSource($sourceName);
        $own = self::CODES[$active] ?? [];
        $hidden = [];

        foreach (self::CODES as $segment => $codes) {
            if ($segment !== $active) {
                $hidden = array_merge($hidden, $codes);
            }
        }

        return array_values(array_unique(array_diff($hidden, $own)));
    }
}
