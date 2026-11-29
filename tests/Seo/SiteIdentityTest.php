<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Seo;

use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The JSON-LD of the entity a site speaks for.
 *
 * The case the feature exists for comes first: a developer working from home
 * in Tarbes, published as a ProfessionalService without an address but with
 * the places they serve, which is what local searches need.
 */
final class SiteIdentityTest extends TestCase
{
    private const SITE = ['url' => 'https://example.com/fr'];

    private const LOCATION = [
        'title' => 'Office',
        'street' => 'rue Foch',
        'number' => '12',
        'code' => '65000',
        'town' => 'Tarbes',
        'country' => 'FR',
        'lat' => 43.2328,
        'long' => 0.0781,
    ];

    #[Test]
    public function aProfessionalServiceWithoutAddressPublishesItsServedArea(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'ProfessionalService',
            'name' => 'Ada Martin',
            'description' => 'Web developer in Tarbes',
            'addressDisplay' => 'none',
            'location' => self::LOCATION,
            'areaServed' => [
                ['type' => 'area', 'name' => 'Tarbes', 'level' => 'city'],
                ['type' => 'area', 'name' => 'Hautes-Pyrénées', 'level' => 'administrative_area'],
            ],
        ], self::SITE);

        self::assertSame([
            '@type' => 'ProfessionalService',
            '@id' => 'https://example.com/fr/#organization',
            'name' => 'Ada Martin',
            'description' => 'Web developer in Tarbes',
            'url' => 'https://example.com/fr',
            'areaServed' => [
                ['@type' => 'City', 'name' => 'Tarbes'],
                ['@type' => 'AdministrativeArea', 'name' => 'Hautes-Pyrénées'],
            ],
        ], $node);
    }

    #[Test]
    public function aSnippetWithoutNameEmitsNothing(): void
    {
        self::assertNull((new SiteIdentity())->node(['entityType' => 'Organization', 'name' => '  '], self::SITE));
        self::assertNull((new SiteIdentity())->reference([], self::SITE));
    }

    #[Test]
    public function theLocalityModePublishesTheTownWithoutTheStreetNorTheCoordinates(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'LocalBusiness',
            'name' => 'Shop',
            'addressDisplay' => 'locality',
            'location' => self::LOCATION,
        ], self::SITE);

        self::assertSame([
            '@type' => 'PostalAddress',
            'postalCode' => '65000',
            'addressLocality' => 'Tarbes',
            'addressCountry' => 'FR',
        ], $node['address']);
        self::assertArrayNotHasKey('geo', $node);
    }

    #[Test]
    public function theFullModePublishesTheStreetAndTheCoordinates(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'LocalBusiness',
            'name' => 'Shop',
            'addressDisplay' => 'full',
            'location' => self::LOCATION,
        ], self::SITE);

        self::assertSame('12 rue Foch', $node['address']['streetAddress']);
        self::assertSame(['@type' => 'GeoCoordinates', 'latitude' => 43.2328, 'longitude' => 0.0781], $node['geo']);
    }

    #[Test]
    public function anOrganizationGetsNoCoordinatesEvenWithItsFullAddress(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'Organization',
            'name' => 'Brand',
            'addressDisplay' => 'full',
            'location' => self::LOCATION,
            'priceRange' => '€€',
            'showOpeningHours' => true,
            'openingHours' => [['days' => ['monday'], 'opens' => '09:00:00', 'closes' => '18:00:00']],
        ], self::SITE);

        self::assertArrayHasKey('address', $node);
        self::assertArrayNotHasKey('geo', $node);
        self::assertArrayNotHasKey('priceRange', $node);
        self::assertArrayNotHasKey('openingHoursSpecification', $node);
    }

    #[Test]
    public function aPersonKeepsOnlyWhatSchemaOrgGivesAPerson(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'Person',
            'name' => 'Ada',
            'jobTitle' => 'Web developer',
            'founder' => 'Someone',
            'areaServed' => [['name' => 'Tarbes', 'level' => 'city']],
            'priceRange' => '€€',
        ], self::SITE + ['logo' => 'https://example.com/logo.png', 'image' => 'https://example.com/ada.jpg']);

        self::assertSame([
            '@type' => 'Person',
            '@id' => 'https://example.com/fr/#person',
            'name' => 'Ada',
            'url' => 'https://example.com/fr',
            'jobTitle' => 'Web developer',
            'image' => 'https://example.com/ada.jpg',
        ], $node);
    }

    #[Test]
    public function aJobTitleIsAPersonsOnlyAndAFounderAnOrganizations(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'Organization',
            'name' => 'Brand',
            'jobTitle' => 'Web developer',
            'founder' => 'Ada',
        ], self::SITE + ['logo' => 'https://example.com/logo.png']);

        self::assertArrayNotHasKey('jobTitle', $node);
        self::assertSame(['@type' => 'Person', 'name' => 'Ada'], $node['founder']);
        self::assertSame('https://example.com/logo.png', $node['logo']);
    }

    #[Test]
    public function aSingleServedAreaIsAnObject(): void
    {
        $node = (new SiteIdentity())->node([
            'name' => 'Brand',
            'areaServed' => [['name' => 'France', 'level' => 'country'], ['name' => '', 'level' => 'city']],
        ], self::SITE);

        self::assertSame(['@type' => 'Country', 'name' => 'France'], $node['areaServed']);
    }

    #[Test]
    public function openingSlotsBecomeSpecificationsWithoutSeconds(): void
    {
        $node = (new SiteIdentity())->node([
            'entityType' => 'LocalBusiness',
            'name' => 'Shop',
            'showOpeningHours' => true,
            'openingHours' => [
                ['days' => ['tuesday', 'monday'], 'opens' => '09:00:00', 'closes' => '12:00:00'],
                ['days' => ['monday', 'tuesday'], 'opens' => '14:00', 'closes' => '18:30:00'],
            ],
        ], self::SITE);

        self::assertSame([
            [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => ['https://schema.org/Monday', 'https://schema.org/Tuesday'],
                'opens' => '09:00',
                'closes' => '12:00',
            ],
            [
                '@type' => 'OpeningHoursSpecification',
                'dayOfWeek' => ['https://schema.org/Monday', 'https://schema.org/Tuesday'],
                'opens' => '14:00',
                'closes' => '18:30',
            ],
        ], $node['openingHoursSpecification']);
    }

    #[Test]
    public function aWrongSlotIsLeftOutAndHiddenHoursAreNotPublished(): void
    {
        $identity = new SiteIdentity();
        $slots = [
            ['days' => [], 'opens' => '09:00', 'closes' => '12:00'],
            ['days' => ['monday'], 'opens' => '18:00', 'closes' => '09:00'],
            ['days' => ['monday'], 'opens' => '25:00', 'closes' => '26:00'],
            ['days' => ['friday'], 'opens' => '10:00', 'closes' => '16:00'],
        ];

        $shown = $identity->node(['entityType' => 'LocalBusiness', 'name' => 'Shop', 'showOpeningHours' => true, 'openingHours' => $slots], self::SITE);
        self::assertCount(1, $shown['openingHoursSpecification']);
        self::assertSame(['https://schema.org/Friday'], $shown['openingHoursSpecification'][0]['dayOfWeek']);

        $hidden = $identity->node(['entityType' => 'LocalBusiness', 'name' => 'Shop', 'showOpeningHours' => false, 'openingHours' => $slots], self::SITE);
        self::assertArrayNotHasKey('openingHoursSpecification', $hidden);
    }

    #[Test]
    public function profilesAreTheTypedOnesThenTheSocialLinksWithoutDuplicatesNorNonWebAddresses(): void
    {
        $node = (new SiteIdentity())->node([
            'name' => 'Brand',
            'sameAs' => [
                ['url' => 'https://g.page/brand'],
                ['url' => 'mailto:hello@example.com'],
                ['url' => 'https://www.linkedin.com/in/brand'],
            ],
        ], self::SITE + ['links' => ['https://www.linkedin.com/in/brand', 'https://github.com/brand', 'javascript:alert(1)']]);

        self::assertSame([
            'https://g.page/brand',
            'https://www.linkedin.com/in/brand',
            'https://github.com/brand',
        ], $node['sameAs']);
    }

    #[Test]
    public function aTypedWebsiteReplacesTheSiteUrlButNotTheId(): void
    {
        $node = (new SiteIdentity())->node(['name' => 'Brand', 'url' => 'https://brand.example'], self::SITE);

        self::assertSame('https://brand.example', $node['url']);
        self::assertSame('https://example.com/fr/#organization', $node['@id']);
    }

    #[Test]
    public function aTypeTheProjectNoLongerOffersFallsBackToOrganization(): void
    {
        $identity = new SiteIdentity();

        self::assertSame('Organization', $identity->type(['entityType' => 'Restaurant']));
        self::assertSame('Restaurant', (new SiteIdentity(['Restaurant']))->type(['entityType' => 'Restaurant']));
    }

    #[Test]
    public function aProjectTypeIsALocalBusinessAndIsOfferedUnderItsSchemaName(): void
    {
        $identity = new SiteIdentity(['Restaurant', 'LocalBusiness']);

        self::assertSame(['Organization', 'LocalBusiness', 'ProfessionalService', 'Person', 'Restaurant'], $identity->types());
        self::assertSame(['name' => 'Restaurant', 'title' => 'Restaurant'], $identity->getTypeValues()[4]);

        $node = $identity->node([
            'entityType' => 'Restaurant',
            'name' => 'Chez Ada',
            'priceRange' => '€€',
        ], self::SITE);
        self::assertSame('€€', $node['priceRange']);
    }

    #[Test]
    public function aPublisherCarriesTheIdNameUrlAndLogoOnly(): void
    {
        $reference = (new SiteIdentity())->reference([
            'entityType' => 'ProfessionalService',
            'name' => 'Ada Martin',
            'description' => 'Web developer',
            'telephone' => '+33 6 00 00 00 00',
        ], self::SITE + ['logo' => 'https://example.com/logo.png']);

        self::assertSame([
            '@type' => 'ProfessionalService',
            '@id' => 'https://example.com/fr/#organization',
            'name' => 'Ada Martin',
            'url' => 'https://example.com/fr',
            'logo' => ['@type' => 'ImageObject', 'url' => 'https://example.com/logo.png'],
        ], $reference);
    }

    #[Test]
    public function theCheckFlagsALocalBusinessItCannotPlace(): void
    {
        $identity = new SiteIdentity();

        self::assertSame(
            [SiteIdentity::PROBLEM_LOCAL_WITHOUT_PLACE],
            $identity->problems(['entityType' => 'ProfessionalService', 'name' => 'Ada', 'location' => self::LOCATION]),
        );
        self::assertSame([], $identity->problems([
            'entityType' => 'ProfessionalService',
            'name' => 'Ada',
            'areaServed' => [['name' => 'Tarbes', 'level' => 'city']],
        ]));
        self::assertSame([], $identity->problems([
            'entityType' => 'LocalBusiness',
            'name' => 'Shop',
            'addressDisplay' => 'locality',
            'location' => self::LOCATION,
        ]));
        self::assertSame([], $identity->problems(['entityType' => 'Organization', 'name' => 'Brand']));
    }

    #[Test]
    public function theCheckFlagsAMissingNameAndAWrongSlot(): void
    {
        self::assertSame(
            [SiteIdentity::PROBLEM_WITHOUT_NAME, SiteIdentity::PROBLEM_INVALID_SLOT],
            (new SiteIdentity())->problems([
                'entityType' => 'LocalBusiness',
                'areaServed' => [['name' => 'Tarbes', 'level' => 'city']],
                'showOpeningHours' => true,
                'openingHours' => [['days' => ['monday'], 'opens' => '18:00', 'closes' => '09:00']],
            ]),
        );
    }
}
