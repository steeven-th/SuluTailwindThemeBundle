<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Seo;

use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The entity a site speaks for, as schema.org describes it.
 *
 * Search engines learn that a site belongs to a company, a local business or
 * a person from a node on its home page. Without it, a local service provider
 * does not show up on "developer + town" searches however good its pages are.
 *
 * The data is typed by the editor in the "Site identity" snippet and reaches
 * a site through its `iw_theme_site_identity` area, so every site of a project
 * speaks for its own entity. This class only turns that content into JSON-LD:
 * loading the snippet and resolving its media is the Twig extension's job,
 * which keeps every rule here testable without a kernel.
 *
 * Properties are filtered by type, because schema.org does not let every type
 * carry every property: a Person has no logo, opening hours belong to a
 * LocalBusiness, and a validator flags anything else.
 */
final class SiteIdentity
{
    /**
     * The snippet area a site assigns its identity to.
     */
    public const SNIPPET_AREA = 'iw_theme_site_identity';

    public const TYPE_ORGANIZATION = 'Organization';
    public const TYPE_PERSON = 'Person';
    public const TYPE_LOCAL_BUSINESS = 'LocalBusiness';
    public const TYPE_PROFESSIONAL_SERVICE = 'ProfessionalService';

    /**
     * The types the bundle offers. A project adds LocalBusiness subtypes
     * through `site_identity.extra_types`.
     */
    public const BUNDLE_TYPES = [
        self::TYPE_ORGANIZATION,
        self::TYPE_LOCAL_BUSINESS,
        self::TYPE_PROFESSIONAL_SERVICE,
        self::TYPE_PERSON,
    ];

    /**
     * How much of the address is published.
     *
     * "locality" gives the town, postal code and country without the street:
     * enough for Google to place a business that works from home, without
     * publishing where its owner lives.
     */
    public const ADDRESS_NONE = 'none';
    public const ADDRESS_LOCALITY = 'locality';
    public const ADDRESS_FULL = 'full';

    /**
     * Levels of a served area, keyed by the value the form stores.
     */
    public const AREA_TYPES = [
        'city' => 'City',
        'administrative_area' => 'AdministrativeArea',
        'country' => 'Country',
    ];

    /**
     * Days of an opening slot, keyed by the value the form stores.
     */
    public const DAYS = [
        'monday' => 'Monday',
        'tuesday' => 'Tuesday',
        'wednesday' => 'Wednesday',
        'thursday' => 'Thursday',
        'friday' => 'Friday',
        'saturday' => 'Saturday',
        'sunday' => 'Sunday',
    ];

    /**
     * Problems {@see problems()} reports, for the theme check.
     */
    public const PROBLEM_LOCAL_WITHOUT_PLACE = 'local_without_place';
    public const PROBLEM_INVALID_SLOT = 'invalid_slot';
    public const PROBLEM_WITHOUT_NAME = 'without_name';

    /**
     * @param list<string>             $extraTypes LocalBusiness subtypes the project offers on top of the bundle's
     * @param TranslatorInterface|null $translator Null outside the container, where type names are shown as they are
     */
    public function __construct(
        private readonly array $extraTypes = [],
        private readonly ?TranslatorInterface $translator = null,
    ) {
    }

    /**
     * Every type an editor may pick.
     *
     * @return list<string> The bundle types first, then the project's, without duplicates
     */
    public function types(): array
    {
        return array_values(array_unique([...self::BUNDLE_TYPES, ...$this->extraTypes]));
    }

    /**
     * The choices of the type select, for the snippet form.
     *
     * The bundle types are translated. A project type is shown under its
     * schema.org name, which is what the integrator who declared it knows.
     *
     * @return list<array{name: string, title: string}> Select values
     */
    public function getTypeValues(): array
    {
        $values = [];
        foreach ($this->types() as $type) {
            $key = 'iw_sulu_tailwind_theme.site_identity_type_' . strtolower($type);
            $title = \in_array($type, self::BUNDLE_TYPES, true) && null !== $this->translator
                ? $this->translator->trans($key, [], 'admin')
                : $type;

            $values[] = ['name' => $type, 'title' => $title];
        }

        return $values;
    }

    /**
     * Whether a type describes a place customers deal with, the family that
     * carries an address, opening hours, coordinates and a price range.
     *
     * Every type that is neither Organization nor Person is one: the bundle's
     * LocalBusiness and ProfessionalService, and the subtypes a project adds.
     *
     * @param string $type A schema.org type
     *
     * @return bool True for LocalBusiness and its subtypes
     */
    public static function isLocal(string $type): bool
    {
        return !\in_array($type, [self::TYPE_ORGANIZATION, self::TYPE_PERSON], true);
    }

    /**
     * The type the snippet names, or Organization when it names none the
     * project offers, which happens after a type is removed from the config.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return string A schema.org type
     */
    public function type(array $content): string
    {
        $type = \is_string($content['entityType'] ?? null) ? trim($content['entityType']) : '';

        return \in_array($type, $this->types(), true) ? $type : self::TYPE_ORGANIZATION;
    }

    /**
     * The stable identifier of the entity, shared by every page that names it.
     *
     * @param string $type    A schema.org type
     * @param string $siteUrl The absolute URL of the site root
     *
     * @return string The node id, e.g. "https://example.com/#organization"
     */
    public static function id(string $type, string $siteUrl): string
    {
        return rtrim($siteUrl, '/') . '/#' . (self::TYPE_PERSON === $type ? 'person' : 'organization');
    }

    /**
     * The full entity node, for the home page.
     *
     * @param array<string, mixed> $content The snippet content
     * @param array{
     *     url: string,
     *     logo?: string|null,
     *     image?: string|null,
     *     links?: list<string>,
     * } $site The site root URL, the resolved media and the social links of the site
     *
     * @return array<string, mixed>|null The node, or null when the entity has no name
     */
    public function node(array $content, array $site): ?array
    {
        $name = self::text($content, 'name');
        if ('' === $name) {
            return null;
        }

        $type = $this->type($content);
        $isPerson = self::TYPE_PERSON === $type;
        $isLocal = self::isLocal($type);
        $url = self::webUrl(self::text($content, 'url')) ?? $site['url'];

        $node = [
            '@type' => $type,
            '@id' => self::id($type, $site['url']),
            'name' => $name,
            'description' => self::text($content, 'description'),
            'url' => $url,
            'jobTitle' => $isPerson ? self::text($content, 'jobTitle') : '',
            'logo' => $isPerson ? null : ($site['logo'] ?? null),
            'image' => $site['image'] ?? null,
            'telephone' => self::text($content, 'telephone'),
            'email' => self::text($content, 'email'),
            'founder' => !$isPerson && '' !== self::text($content, 'founder')
                ? ['@type' => self::TYPE_PERSON, 'name' => self::text($content, 'founder')]
                : null,
            'address' => $this->address($content),
            // Coordinates pinpoint a doorstep: only with the street published.
            'geo' => $isLocal && self::ADDRESS_FULL === self::addressMode($content) ? self::geo($content) : null,
            // Schema.org gives no served area to a person.
            'areaServed' => $isPerson ? [] : self::areaServed($content),
            'priceRange' => $isLocal ? self::text($content, 'priceRange') : '',
            'openingHoursSpecification' => $isLocal ? self::openingHours($content) : [],
            'sameAs' => self::sameAs($content, $site['links'] ?? []),
        ];

        // A single served area reads better as an object than as a list of one.
        if (1 === \count($node['areaServed'])) {
            $node['areaServed'] = $node['areaServed'][0];
        }

        return array_filter($node, static fn (mixed $value): bool => null !== $value && '' !== $value && [] !== $value);
    }

    /**
     * The entity as another node points at it: the publisher of an article.
     *
     * An article page does not carry the full entity, so a bare `@id` would
     * point at nothing a validator can see there. The name, the URL and the
     * logo travel with it, which is what Google reads on a publisher.
     *
     * @param array<string, mixed> $content The snippet content
     * @param array{url: string, logo?: string|null} $site The site root URL and the resolved logo
     *
     * @return array<string, mixed>|null The reference, or null when the entity has no name
     */
    public function reference(array $content, array $site): ?array
    {
        $node = $this->node($content, $site + ['image' => null, 'links' => []]);
        if (null === $node) {
            return null;
        }

        $reference = array_intersect_key($node, array_flip(['@type', '@id', 'name', 'url']));
        if (isset($node['logo'])) {
            $reference['logo'] = ['@type' => 'ImageObject', 'url' => $node['logo']];
        }

        return $reference;
    }

    /**
     * What the theme check reports on the snippet of a site.
     *
     * @param array<string, mixed> $content The snippet content, as stored
     *
     * @return list<string> PROBLEM_* codes, empty when the entity is complete enough
     */
    public function problems(array $content): array
    {
        $problems = [];

        if ('' === self::text($content, 'name')) {
            $problems[] = self::PROBLEM_WITHOUT_NAME;
        }

        $isLocal = self::isLocal($this->type($content));

        // Google treats a local business it cannot place as incomplete.
        if ($isLocal && null === $this->address($content) && [] === self::areaServed($content)) {
            $problems[] = self::PROBLEM_LOCAL_WITHOUT_PLACE;
        }

        if ($isLocal && self::openingHoursEnabled($content)) {
            foreach (self::slots($content) as $slot) {
                $opens = self::time($slot['opens'] ?? null);
                $closes = self::time($slot['closes'] ?? null);

                if (null === $opens || null === $closes || $opens >= $closes || [] === self::days($slot)) {
                    $problems[] = self::PROBLEM_INVALID_SLOT;

                    break;
                }
            }
        }

        return $problems;
    }

    /**
     * The published part of the address.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return array<string, string>|null A PostalAddress, or null when hidden or empty
     */
    private function address(array $content): ?array
    {
        $mode = self::addressMode($content);
        $place = \is_array($content['location'] ?? null) ? $content['location'] : [];

        if (self::ADDRESS_NONE === $mode || [] === $place) {
            return null;
        }

        $street = self::ADDRESS_FULL === $mode
            ? trim(implode(' ', array_filter([self::text($place, 'number'), self::text($place, 'street')])))
            : '';

        $address = array_filter([
            'streetAddress' => $street,
            'postalCode' => self::text($place, 'code'),
            'addressLocality' => self::text($place, 'town'),
            'addressCountry' => self::text($place, 'country'),
        ]);

        return [] === $address ? null : ['@type' => 'PostalAddress'] + $address;
    }

    /**
     * How much of the address the editor chose to publish.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return string One of the ADDRESS_* values, ADDRESS_NONE when unset
     */
    private static function addressMode(array $content): string
    {
        $mode = $content['addressDisplay'] ?? null;

        return \in_array($mode, [self::ADDRESS_LOCALITY, self::ADDRESS_FULL], true) ? $mode : self::ADDRESS_NONE;
    }

    /**
     * The coordinates of the location, when the map placed it.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return array<string, mixed>|null GeoCoordinates, or null without both coordinates
     */
    private static function geo(array $content): ?array
    {
        $place = \is_array($content['location'] ?? null) ? $content['location'] : [];
        $lat = $place['lat'] ?? null;
        $long = $place['long'] ?? null;

        if (!is_numeric($lat) || !is_numeric($long)) {
            return null;
        }

        return ['@type' => 'GeoCoordinates', 'latitude' => (float) $lat, 'longitude' => (float) $long];
    }

    /**
     * The places the entity works in.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return list<array{'@type': string, name: string}> City, AdministrativeArea or Country nodes
     */
    private static function areaServed(array $content): array
    {
        $areas = [];
        foreach (\is_array($content['areaServed'] ?? null) ? $content['areaServed'] : [] as $area) {
            if (!\is_array($area) || '' === self::text($area, 'name')) {
                continue;
            }

            $areas[] = [
                '@type' => self::AREA_TYPES[$area['level'] ?? ''] ?? self::AREA_TYPES['city'],
                'name' => self::text($area, 'name'),
            ];
        }

        return $areas;
    }

    /**
     * The opening slots, one specification each.
     *
     * A slot missing a day or an hour, or closing before it opens, is left
     * out rather than published wrong: the theme check names it.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return list<array<string, mixed>> OpeningHoursSpecification nodes
     */
    private static function openingHours(array $content): array
    {
        if (!self::openingHoursEnabled($content)) {
            return [];
        }

        $specifications = [];
        foreach (self::slots($content) as $slot) {
            $days = self::days($slot);
            $opens = self::time($slot['opens'] ?? null);
            $closes = self::time($slot['closes'] ?? null);

            if ([] === $days || null === $opens || null === $closes || $opens >= $closes) {
                continue;
            }

            $specifications[] = [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => array_map(static fn (string $day): string => 'https://schema.org/' . $day, $days),
                'opens' => $opens,
                'closes' => $closes,
            ];
        }

        return $specifications;
    }

    /**
     * Whether the editor publishes opening hours at all.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return bool True when the box is ticked
     */
    private static function openingHoursEnabled(array $content): bool
    {
        return true === ($content['showOpeningHours'] ?? false);
    }

    /**
     * The opening slots as stored.
     *
     * @param array<string, mixed> $content The snippet content
     *
     * @return list<array<string, mixed>> The slots
     */
    private static function slots(array $content): array
    {
        return array_values(array_filter(
            \is_array($content['openingHours'] ?? null) ? $content['openingHours'] : [],
            'is_array',
        ));
    }

    /**
     * The schema.org days of a slot, in week order.
     *
     * @param array<string, mixed> $slot An opening slot
     *
     * @return list<string> Day names, e.g. ["Monday", "Tuesday"]
     */
    private static function days(array $slot): array
    {
        $picked = \is_array($slot['days'] ?? null) ? $slot['days'] : [];

        return array_values(array_intersect_key(self::DAYS, array_flip(array_filter($picked, 'is_string'))));
    }

    /**
     * An hour as schema.org writes it.
     *
     * The time field stores seconds ("09:00:00"), which nobody types for an
     * opening hour. They are dropped.
     *
     * @param mixed $value The stored time
     *
     * @return string|null "HH:MM", or null when the value is not a time
     */
    private static function time(mixed $value): ?string
    {
        if (!\is_string($value) || 1 !== preg_match('/^(\d{1,2}):(\d{2})/', trim($value), $match)) {
            return null;
        }

        $hours = (int) $match[1];
        $minutes = (int) $match[2];

        return $hours > 23 || $minutes > 59 ? null : \sprintf('%02d:%02d', $hours, $minutes);
    }

    /**
     * The profiles of the entity elsewhere: those typed in the snippet, then
     * the social links of the site, without duplicates.
     *
     * @param array<string, mixed> $content The snippet content
     * @param list<string>         $links   The social links of the site
     *
     * @return list<string> Absolute URLs
     */
    private static function sameAs(array $content, array $links): array
    {
        $typed = [];
        foreach (\is_array($content['sameAs'] ?? null) ? $content['sameAs'] : [] as $profile) {
            $typed[] = \is_array($profile) ? self::text($profile, 'url') : '';
        }

        $urls = [];
        foreach ([...$typed, ...$links] as $candidate) {
            $url = self::webUrl(\is_string($candidate) ? $candidate : '');
            if (null !== $url && !\in_array($url, $urls, true)) {
                $urls[] = $url;
            }
        }

        return $urls;
    }

    /**
     * A web address, or nothing.
     *
     * @param string $url The typed URL
     *
     * @return string|null The URL when it is an http(s) address, null otherwise
     */
    private static function webUrl(string $url): ?string
    {
        $url = trim($url);

        return 1 === preg_match('#^https?://[^\s/]+#i', $url) ? $url : null;
    }

    /**
     * A trimmed text field.
     *
     * @param array<string, mixed> $data  The content holding it
     * @param string               $field The field name
     *
     * @return string The text, empty when absent or not a string
     */
    private static function text(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        return \is_string($value) || is_numeric($value) ? trim((string) $value) : '';
    }
}
