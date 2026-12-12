<?php

namespace App\Services\InfoDot;

use App\Models\Team;
use App\Models\User;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Support\Connect;

/**
 * The company card (actionable workflows W3): the few business details a new workbook may be filled with, read from
 * the business profile InfoDot keeps, so nobody types them again.
 *
 * Only the eight fields in FIELDS ever leave this class (owner decision). InfoDot's profile also carries the business
 * type, industry and the registration and billing countries; they are never read here. The company is the team the
 * workbook is made in, never the one the person happens to be working in, and the person must be a member of it both
 * here and in InfoDot. When InfoDot cannot be asked there is no card, and the workbook keeps its readable placeholders.
 */
class CompanyCard
{
    /** The card's fields, and the placeholder a workbook shows when one is unknown or not wanted. */
    public const FIELDS = [
        'company_name' => '[Company name]',
        'company_description' => '[What the business does]',
        'company_address' => '[Business address]',
        'company_phone' => '[Phone number]',
        'company_email' => '[Email address]',
        'company_website' => '[Website]',
        'company_registration' => '[Registration number]',
        'company_vat' => '[VAT number]',
    ];

    /** The card's labels on the new spreadsheet page. */
    public const LABELS = [
        'company_name' => 'Name',
        'company_description' => 'What it does',
        'company_address' => 'Address',
        'company_phone' => 'Phone',
        'company_email' => 'Email',
        'company_website' => 'Website',
        'company_registration' => 'Registration number',
        'company_vat' => 'VAT number',
    ];

    /** Where each field comes from in InfoDot's profile. The name falls back to the company's own name. */
    private const FROM_PROFILE = [
        'company_name' => 'trading_name',
        'company_description' => 'description',
        'company_address' => 'location',
        'company_phone' => 'contact_phone',
        'company_email' => 'contact_email',
        'company_website' => 'website',
        'company_registration' => 'registration_number',
        'company_vat' => 'vat_number',
    ];

    /** The longest value taken from the profile. */
    private const LONGEST = 500;

    public function __construct(private PersonContext $context) {}

    /**
     * The card for a business, as this person may see it, or null when there is nothing to fill in.
     *
     * @return array<string, string|null>|null every key in FIELDS, null where InfoDot holds nothing
     */
    public function for(User $user, Team $team): ?array
    {
        $person = (string) $user->infodot_user_uuid;
        $company = (string) $team->infodot_team_uuid;

        if (! Connect::enabled() || $person === '' || $company === '' || $team->personal_team || ! $user->belongsToTeam($team)) {
            return null;
        }

        try {
            $entry = $this->context->company($person, $company);
        } catch (ConnectUnavailable) {
            return null;
        }

        $profile = $entry['profile'] ?? null;

        if (! is_array($entry) || ($entry['uuid'] ?? null) !== $company || ! is_array($profile)) {
            return null;
        }

        $card = [];

        foreach (self::FROM_PROFILE as $field => $source) {
            $card[$field] = self::clean($profile[$source] ?? null);
        }

        $card['company_name'] ??= self::clean($entry['name'] ?? null);

        return array_filter($card) === [] ? null : $card;
    }

    /**
     * A fingerprint of the values shown on the page, so a workbook is filled only with what the person saw.
     *
     * @param  array<string, string|null>  $card
     */
    public static function fingerprint(array $card): string
    {
        return hash('sha256', (string) json_encode(array_intersect_key($card, self::FIELDS)));
    }

    /**
     * What goes in place of each placeholder: the card's value, or the readable placeholder when it is unknown.
     *
     * @param  array<string, string|null>|null  $card
     * @return array<string, string>
     */
    public static function fill(?array $card): array
    {
        $fill = [];

        foreach (self::FIELDS as $field => $placeholder) {
            $value = $card[$field] ?? null;
            $fill[$field] = is_string($value) && $value !== '' ? $value : $placeholder;
        }

        return $fill;
    }

    private static function clean(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }

        $value = trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', ' ', (string) $value) ?? '');

        return $value === '' ? null : mb_substr($value, 0, self::LONGEST);
    }
}
