<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Templates;

use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentity;
use ItechWorld\SuluTailwindThemeBundle\Service\ThemeProvider;
use ItechWorld\SuluTailwindThemeBundle\Twig\MediaExtension;
use ItechWorld\SuluTailwindThemeBundle\Twig\SiteIdentityExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sulu\Page\Domain\Model\PageInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * The identity of the site, as the home page and the articles publish it.
 *
 * Sulu's own functions are stubbed: the snippet loader stands for the area
 * assignment of the site being served, which is where one site's identity is
 * kept apart from another's.
 */
final class SiteIdentityJsonLdRenderTest extends TestCase
{
    private const IDENTITY = [
        'entityType' => 'ProfessionalService',
        'name' => 'Ada Martin',
        'logo' => ['id' => 7],
        'areaServed' => [['name' => 'Tarbes', 'level' => 'city']],
    ];

    private const MEDIA = [
        7 => ['iw_theme_logo_desktop' => '/uploads/media/iw_theme_logo_desktop/7/logo.png'],
        9 => ['iw_theme_logo_desktop' => '/uploads/media/iw_theme_logo_desktop/9/theme-logo.png'],
    ];

    #[Test]
    public function theHomePageCarriesTheEntityAndTheWebsiteInOneGraph(): void
    {
        $graph = $this->homeJsonLd([
            'iw_theme_site_identity' => self::IDENTITY,
            'iw_theme_footer_social_media_links' => ['blocks_social_medias' => [['url' => 'https://github.com/ada-martin']]],
        ]);

        self::assertSame('https://schema.org', $graph['@context']);
        [$entity, $website] = $graph['@graph'];

        self::assertSame('ProfessionalService', $entity['@type']);
        self::assertSame('https://example.com/fr/#organization', $entity['@id']);
        self::assertSame('https://example.com/uploads/media/iw_theme_logo_desktop/7/logo.png', $entity['logo']);
        self::assertSame(['https://github.com/ada-martin'], $entity['sameAs']);
        self::assertSame([
            '@type' => 'WebSite',
            '@id' => 'https://example.com/fr/#website',
            'name' => 'My site',
            'url' => 'https://example.com/fr',
            'inLanguage' => 'fr',
            'publisher' => ['@id' => 'https://example.com/fr/#organization'],
        ], $website);
    }

    #[Test]
    public function theThemeLogoStandsInForAnEntityWithoutOne(): void
    {
        $identity = self::IDENTITY;
        unset($identity['logo']);

        $entity = $this->homeJsonLd(['iw_theme_site_identity' => $identity])['@graph'][0];

        self::assertSame('https://example.com/uploads/media/iw_theme_logo_desktop/9/theme-logo.png', $entity['logo']);
    }

    #[Test]
    public function aSiteWithoutIdentityEmitsNothing(): void
    {
        self::assertStringNotContainsString('ld+json', $this->renderHome([]));
        self::assertStringNotContainsString('ld+json', $this->renderHome(['iw_theme_site_identity' => ['name' => '']]));
    }

    #[Test]
    public function eachSiteSpeaksForItsOwnEntity(): void
    {
        $brand = $this->homeJsonLd(['iw_theme_site_identity' => ['entityType' => 'Organization', 'name' => 'Brand']]);
        $person = $this->homeJsonLd(['iw_theme_site_identity' => ['entityType' => 'Person', 'name' => 'Ada']]);

        self::assertSame('Brand', $brand['@graph'][0]['name']);
        self::assertSame(['Person', 'Ada'], [$person['@graph'][0]['@type'], $person['@graph'][0]['name']]);
    }

    #[Test]
    public function aWorkerForgetsTheSnippetOfThePreviousRequest(): void
    {
        $snippets = ['iw_theme_site_identity' => ['name' => 'Brand']];
        $extension = new SiteIdentityExtension(new SiteIdentity(), $this->themeProvider());
        $twig = $this->twig($extension, static function (string $area) use (&$snippets): ?array {
            return isset($snippets[$area]) ? ['content' => $snippets[$area]] : null;
        });

        self::assertSame('Brand', $extension->graph($twig, 'fr')['@graph'][0]['name']);

        $snippets = ['iw_theme_site_identity' => ['name' => 'Other']];
        self::assertSame('Brand', $extension->graph($twig, 'fr')['@graph'][0]['name']);

        $extension->reset();
        self::assertSame('Other', $extension->graph($twig, 'fr')['@graph'][0]['name']);
    }

    #[Test]
    public function anArticleIsPublishedByTheEntityUnderTheSameId(): void
    {
        $publisher = $this->articleJsonLd(['iw_theme_site_identity' => self::IDENTITY])['publisher'];

        self::assertSame([
            '@type' => 'ProfessionalService',
            '@id' => 'https://example.com/fr/#organization',
            'name' => 'Ada Martin',
            'url' => 'https://example.com/fr',
            'logo' => ['@type' => 'ImageObject', 'url' => 'https://example.com/uploads/media/iw_theme_logo_desktop/7/logo.png'],
        ], $publisher);
    }

    #[Test]
    public function withoutIdentityAnArticleIsStillPublishedByTheSiteOfTheTheme(): void
    {
        $publisher = $this->articleJsonLd([])['publisher'];

        self::assertSame('Organization', $publisher['@type']);
        self::assertSame('My site', $publisher['name']);
        self::assertArrayNotHasKey('@id', $publisher);
    }

    #[Test]
    public function onlyTheRootOfTheTreeIsTheHomePage(): void
    {
        $home = $this->createStub(PageInterface::class);
        $home->method('getParent')->willReturn(null);
        $child = $this->createStub(PageInterface::class);
        $child->method('getParent')->willReturn($home);

        self::assertTrue(SiteIdentityExtension::isHomepage($home));
        self::assertFalse(SiteIdentityExtension::isHomepage($child));
        self::assertFalse(SiteIdentityExtension::isHomepage(null));
        self::assertFalse(SiteIdentityExtension::isHomepage(['uuid' => 'article']));
    }

    /**
     * @param array<string, array<string, mixed>> $snippets Snippet content keyed by area
     *
     * @return array<string, mixed> The decoded document
     */
    private function homeJsonLd(array $snippets): array
    {
        $html = $this->renderHome($snippets);
        self::assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $match), $html);

        return json_decode($match[1], true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, array<string, mixed>> $snippets Snippet content keyed by area
     */
    private function renderHome(array $snippets): string
    {
        return $this->twigFor($snippets)->render('@ItechWorldSuluTailwindTheme/seo/_jsonld_site_identity.html.twig', [
            'app' => ['request' => ['locale' => 'fr']],
        ]);
    }

    /**
     * @param array<string, array<string, mixed>> $snippets Snippet content keyed by area
     *
     * @return array<string, mixed> The decoded NewsArticle
     */
    private function articleJsonLd(array $snippets): array
    {
        $html = $this->twigFor($snippets)->render('@ItechWorldSuluTailwindTheme/seo/_jsonld_article.html.twig', [
            'content' => ['title' => 'News'],
            'extension' => [],
            'app' => ['request' => ['locale' => 'fr', 'uri' => 'https://example.com/fr/news']],
        ]);
        self::assertSame(1, preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $match), $html);

        return json_decode($match[1], true, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, array<string, mixed>> $snippets Snippet content keyed by area
     */
    private function twigFor(array $snippets): Environment
    {
        return $this->twig(
            new SiteIdentityExtension(new SiteIdentity(), $this->themeProvider()),
            static fn (string $area): ?array => isset($snippets[$area]) ? ['content' => $snippets[$area]] : null,
        );
    }

    /**
     * @param SiteIdentityExtension $extension     The extension under test
     * @param callable              $snippetLoader Stands for sulu_snippet_load_by_area
     */
    private function twig(SiteIdentityExtension $extension, callable $snippetLoader): Environment
    {
        $loader = new FilesystemLoader();
        $loader->addPath(\dirname(__DIR__, 2) . '/templates', 'ItechWorldSuluTailwindTheme');

        $twig = new Environment($loader, ['strict_variables' => false, 'autoescape' => 'html']);
        $twig->addExtension($extension);
        $twig->addFunction(new TwigFunction('sulu_snippet_load_by_area', $snippetLoader));
        $twig->addFunction(new TwigFunction('sulu_resolve_media', static fn (int $id): ?object => isset(self::MEDIA[$id])
            ? new class(self::MEDIA[$id]) {
                /**
                 * @param array<string, string> $thumbnails
                 */
                public function __construct(private readonly array $thumbnails)
                {
                }

                /**
                 * @return array<string, string>
                 */
                public function getThumbnails(): array
                {
                    return $this->thumbnails;
                }
            }
            : null));
        $twig->addFunction(new TwigFunction('sulu_content_path', static fn (string $path): string => '/fr'));
        $twig->addFunction(new TwigFunction('absolute_url', static fn (string $path): string => 'https://example.com' . $path));
        $twig->addFunction(new TwigFunction('iw_sulu_tailwind_theme_menu_config', static fn (): array => ['siteName' => 'My site']));
        $twig->addFunction(new TwigFunction('iw_sulu_tailwind_theme_jsonld_image', MediaExtension::jsonLdImage(...)));
        $twig->addFunction(new TwigFunction('iw_sulu_tailwind_theme_schema_party', static fn (): ?array => null));
        $twig->addFunction(new TwigFunction('iw_sulu_tailwind_theme_title_text', static fn (mixed $value): string => (string) $value));
        $twig->addFilter(new TwigFilter('trans', static fn (string $key): string => $key));

        return $twig;
    }

    private function themeProvider(): ThemeProvider
    {
        $provider = $this->createStub(ThemeProvider::class);
        $provider->method('getMenuConfig')->willReturn(['siteName' => 'My site', 'logoDesktop' => ['id' => 9]]);

        return $provider;
    }
}
