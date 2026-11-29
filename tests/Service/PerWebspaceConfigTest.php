<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Service;

use ItechWorld\SuluTailwindThemeBundle\ItechWorldSuluTailwindThemeBundle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\ConfigurationExtensionInterface;

/**
 * What a site may override, and what it may not.
 *
 * A site names only what it changes, and the configuration has to say so: a
 * node filled with defaults cannot tell "I did not touch this" from "give me
 * the shipped value", and merging one over the project settings would reset
 * everything the site did not name.
 */
#[CoversClass(ItechWorldSuluTailwindThemeBundle::class)]
final class PerWebspaceConfigTest extends TestCase
{
    #[Test]
    public function aSiteOverridesOnlyWhatItNames(): void
    {
        $config = $this->processConfig([[
            'title_editor' => ['blocks' => ['color' => true]],
            'blocks' => ['iframe' => ['allowed_hosts' => ['youtube.com']]],
            'webspaces' => [
                'client-a' => ['title_editor' => ['blocks' => ['highlight' => false]]],
            ],
        ]]);

        $this->assertSame(
            ['title_editor' => ['blocks' => ['highlight' => false]]],
            $config['webspaces']['client-a'],
        );
    }

    /**
     * Symfony normalises configuration keys, turning "client-a" into
     * "client_a". Here a key is a webspace key, so a normalised one matches no
     * site at all and quietly falls back to the project settings.
     */
    #[Test]
    public function itKeepsAWebspaceKeyAsItIsWritten(): void
    {
        $config = $this->processConfig([[
            'webspaces' => [
                'client-a' => ['title_editor' => ['blocks' => ['color' => false]]],
            ],
        ]]);

        $this->assertArrayHasKey('client-a', $config['webspaces']);
    }

    #[Test]
    public function aSiteCannotOpenUnsandboxedCodeForItself(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([[
            'webspaces' => [
                'client-a' => ['blocks' => ['code' => ['allow_unsandboxed' => true]]],
            ],
        ]]);
    }

    #[Test]
    public function itRefusesTurnstileEnabledWithoutKeys(): void
    {
        // A challenge without keys renders nothing and refuses every
        // submission, so it has to be caught before the site is deployed.
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([[
            'turnstile' => ['enabled' => true],
        ]]);
    }

    #[Test]
    public function aSiteOverridesItsTurnstileKeysAndNothingElse(): void
    {
        $config = $this->processConfig([[
            'turnstile' => [
                'enabled' => true,
                'site_key' => 'project-key',
                'secret_key' => 'project-secret',
            ],
            'webspaces' => [
                'client-a' => ['turnstile' => ['site_key' => 'a-key', 'secret_key' => 'a-secret']],
            ],
        ]]);

        $this->assertSame(
            ['turnstile' => ['site_key' => 'a-key', 'secret_key' => 'a-secret']],
            $config['webspaces']['client-a'],
        );

        // Whether the field exists at all is registered once for the whole
        // admin, so a site cannot turn it on for itself.
        $this->assertArrayNotHasKey('enabled', $config['webspaces']['client-a']['turnstile']);
    }

    /**
     * Without configuration the bundle asks the visitor itself: it keeps
     * third parties out and works with no cookie manager at all.
     */
    #[Test]
    public function consentDefaultsToTheBundlePlaceholder(): void
    {
        $this->assertSame(['mode' => 'placeholder', 'services' => []], $this->processConfig([[]])['consent']);
    }

    /**
     * A cookie manager matches the key character for character: "my-tool"
     * must not reach it as "my_tool".
     */
    #[Test]
    public function projectServicesKeepTheirKeyAsWritten(): void
    {
        $config = $this->processConfig([['consent' => ['services' => [
            'my-tool' => ['label' => 'My Tool', 'company' => 'My Tool SAS', 'policy' => 'https://my-tool.example/privacy'],
        ]]]]);

        $this->assertSame(
            ['my-tool' => ['label' => 'My Tool', 'company' => 'My Tool SAS', 'policy' => 'https://my-tool.example/privacy']],
            $config['consent']['services'],
        );
    }

    /**
     * The keys are the choices of a select in the admin, which has no site.
     */
    #[Test]
    public function aSiteCannotDeclareItsOwnServices(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([['webspaces' => ['client-a' => ['consent' => ['services' => ['calendly' => []]]]]]]);
    }

    /**
     * One site of a project may have its cookie manager wired while another
     * does not.
     */
    #[Test]
    public function aSiteOverridesItsConsentMode(): void
    {
        $config = $this->processConfig([[
            'webspaces' => ['client-a' => ['consent' => ['mode' => 'delegated']]],
        ]]);

        $this->assertSame('placeholder', $config['consent']['mode']);
        $this->assertSame(['consent' => ['mode' => 'delegated']], $config['webspaces']['client-a']);
    }

    #[Test]
    public function itRefusesAnUnknownConsentMode(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([['consent' => ['mode' => 'click']]]);
    }

    #[Test]
    public function eventTimezoneDefaultsToPhpsOwn(): void
    {
        // Null, resolved at runtime by EventClock: a default frozen at compile
        // time would be the zone of whatever machine built the cache.
        $this->assertNull($this->processConfig([[]])['events']['timezone']);
    }

    #[Test]
    public function aSiteOverridesItsEventTimezone(): void
    {
        $config = $this->processConfig([[
            'events' => ['timezone' => 'Europe/Paris'],
            'webspaces' => ['client-a' => ['events' => ['timezone' => 'America/Montreal']]],
        ]]);

        $this->assertSame('Europe/Paris', $config['events']['timezone']);
        $this->assertSame(['events' => ['timezone' => 'America/Montreal']], $config['webspaces']['client-a']);
    }

    #[Test]
    public function eventPricesAreInEurosUnlessTheSiteSaysOtherwise(): void
    {
        $config = $this->processConfig([[
            'webspaces' => ['geneve' => ['events' => ['currency' => 'CHF']]],
        ]]);

        $this->assertSame('EUR', $config['events']['currency']);
        $this->assertSame(['events' => ['currency' => 'CHF']], $config['webspaces']['geneve']);
    }

    #[Test]
    public function itRefusesACurrencyThatIsNotAnIsoCode(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([['events' => ['currency' => '€']]]);
    }

    #[Test]
    public function itRefusesAnUnknownEventTimezone(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([['events' => ['timezone' => 'Europe/Tarbes']]]);
    }

    #[Test]
    public function identityTypesAreTheBundlesUnlessTheProjectAddsSome(): void
    {
        self::assertSame([], $this->processConfig([])['site_identity']['extra_types']);
        self::assertSame(
            ['Restaurant', 'Dentist'],
            $this->processConfig([['site_identity' => ['extra_types' => ['Restaurant', 'Dentist']]]])['site_identity']['extra_types'],
        );
    }

    #[Test]
    public function itRefusesAnIdentityTypeThatIsNotASchemaName(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processConfig([['site_identity' => ['extra_types' => ['restaurant']]]]);
    }

    /**
     * Run raw config through the bundle's own definition.
     *
     * @param array<int, array<string, mixed>> $configs Raw config arrays, as a project writes them
     *
     * @return array<string, mixed> The processed configuration
     */
    private function processConfig(array $configs): array
    {
        $bundle = new ItechWorldSuluTailwindThemeBundle();
        $extension = $bundle->getContainerExtension();

        $this->assertInstanceOf(ConfigurationExtensionInterface::class, $extension);

        $configuration = $extension->getConfiguration([], new ContainerBuilder());
        $this->assertNotNull($configuration);

        return (new Processor())->processConfiguration($configuration, $configs);
    }
}
