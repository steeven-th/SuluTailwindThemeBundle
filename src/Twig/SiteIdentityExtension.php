<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Twig;

use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentity;
use ItechWorld\SuluTailwindThemeBundle\Service\ThemeProvider;
use Sulu\Page\Domain\Model\PageInterface;
use Symfony\Contracts\Service\ResetInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig access to the identity of the site, as JSON-LD.
 *
 *     iw_sulu_tailwind_theme_site_identity_graph()     the entity and the WebSite node, for the home page
 *     iw_sulu_tailwind_theme_site_identity_publisher() the entity as the publisher of an article
 *     iw_sulu_tailwind_theme_is_homepage(resource)     whether the page rendered is the home page
 *
 * The snippet is read through Sulu's own `sulu_snippet_load_by_area`, in the
 * locale of the page and registered in the HTTP cache: editing it purges the
 * pages it shows on. Media go through `sulu_resolve_media` the same way.
 */
final class SiteIdentityExtension extends AbstractExtension implements ResetInterface
{
    /**
     * Areas of the social links snippet, menu first: their links are the
     * profiles of the entity too.
     */
    private const SOCIAL_AREAS = ['iw_theme_menu_social_media_links', 'iw_theme_footer_social_media_links'];

    /**
     * The identity snippet content of this request, false until it is read.
     *
     * @var array<string, mixed>|false|null
     */
    private array|false|null $content = false;

    /**
     * @param SiteIdentity       $identity      The JSON-LD rules
     * @param ThemeProvider|null $themeProvider The theme of the site, for its name and logo. Null in tests
     */
    public function __construct(
        private readonly SiteIdentity $identity,
        private readonly ?ThemeProvider $themeProvider = null,
    ) {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [
            new TwigFunction('iw_sulu_tailwind_theme_site_identity_graph', $this->graph(...), ['needs_environment' => true]),
            new TwigFunction('iw_sulu_tailwind_theme_site_identity_publisher', $this->publisher(...), ['needs_environment' => true]),
            new TwigFunction('iw_sulu_tailwind_theme_is_homepage', self::isHomepage(...)),
        ];
    }

    /**
     * The JSON-LD of the home page: the entity, and the site it publishes.
     *
     * @param Environment $environment The Twig environment
     * @param string      $locale      The locale of the page, e.g. "fr" or "fr_ch"
     *
     * @return array<string, mixed>|null A document with a @graph, or null without an identity
     */
    public function graph(Environment $environment, string $locale): ?array
    {
        $content = $this->content($environment);
        $siteUrl = $this->siteUrl($environment);
        if (null === $content || null === $siteUrl) {
            return null;
        }

        $entity = $this->identity->node($content, [
            'url' => $siteUrl,
            'logo' => $this->logo($environment, $content, $locale),
            'image' => $this->mediaUrl($environment, $content['image'] ?? null, $locale, 'iw_og_image'),
            'links' => $this->socialLinks($environment),
        ]);
        if (null === $entity) {
            return null;
        }

        $siteName = trim((string) ($this->themeProvider?->getMenuConfig()['siteName'] ?? ''));

        return [
            '@context' => 'https://schema.org',
            '@graph' => [
                $entity,
                [
                    '@type' => 'WebSite',
                    '@id' => rtrim($siteUrl, '/') . '/#website',
                    'name' => '' !== $siteName ? $siteName : $entity['name'],
                    'url' => $siteUrl,
                    'inLanguage' => str_replace('_', '-', $locale),
                    'publisher' => ['@id' => $entity['@id']],
                ],
            ],
        ];
    }

    /**
     * The entity as the publisher of an article.
     *
     * @param Environment $environment The Twig environment
     * @param string      $locale      The locale of the page
     *
     * @return array<string, mixed>|null The reference, or null without an identity
     */
    public function publisher(Environment $environment, string $locale): ?array
    {
        $content = $this->content($environment);
        $siteUrl = $this->siteUrl($environment);
        if (null === $content || null === $siteUrl) {
            return null;
        }

        return $this->identity->reference($content, [
            'url' => $siteUrl,
            'logo' => $this->logo($environment, $content, $locale),
        ]);
    }

    /**
     * Whether a page is the home page of its site, the root of its tree.
     *
     * @param mixed $resource The `resource` a page template receives
     *
     * @return bool True for the home page, false for any other page or an article
     */
    public static function isHomepage(mixed $resource): bool
    {
        return $resource instanceof PageInterface && null === $resource->getParent();
    }

    /**
     * Forget the snippet between requests of a long-lived worker.
     */
    public function reset(): void
    {
        $this->content = false;
    }

    /**
     * The identity snippet of the current site and locale, read once.
     *
     * @param Environment $environment The Twig environment
     *
     * @return array<string, mixed>|null Null without SuluSnippetBundle or without an assigned snippet
     */
    private function content(Environment $environment): ?array
    {
        if (false !== $this->content) {
            return $this->content;
        }

        $content = self::snippetContent($environment, SiteIdentity::SNIPPET_AREA);

        return $this->content = $content;
    }

    /**
     * The social links of the site, from its social links snippets.
     *
     * @param Environment $environment The Twig environment
     *
     * @return list<string> The URLs, as typed
     */
    private function socialLinks(Environment $environment): array
    {
        $links = [];
        foreach (self::SOCIAL_AREAS as $area) {
            $items = self::snippetContent($environment, $area)['blocks_social_medias'] ?? [];
            foreach (\is_array($items) ? $items : [] as $item) {
                if (\is_array($item) && \is_string($item['url'] ?? null)) {
                    $links[] = $item['url'];
                }
            }
        }

        return $links;
    }

    /**
     * The logo of the entity: its own, else the desktop logo of the theme.
     *
     * @param Environment          $environment The Twig environment
     * @param array<string, mixed> $content     The snippet content
     * @param string               $locale      The locale of the page
     *
     * @return string|null An absolute URL, or null without a logo
     */
    private function logo(Environment $environment, array $content, string $locale): ?string
    {
        return $this->mediaUrl($environment, $content['logo'] ?? null, $locale, 'iw_theme_logo_desktop')
            ?? $this->mediaUrl($environment, $this->themeProvider?->getMenuConfig()['logoDesktop'] ?? null, $locale, 'iw_theme_logo_desktop');
    }

    /**
     * The absolute URL of a media in a format.
     *
     * A media deleted from the library resolves to null, and the property is
     * then left out rather than taking the page down from inside the <head>.
     *
     * @param Environment $environment The Twig environment
     * @param mixed       $value       The stored media selection: an id, an array or an object with one
     * @param string      $locale      The locale of the page
     * @param string      $format      The image format to prefer over the original file
     *
     * @return string|null The URL, or null when there is no media
     */
    private function mediaUrl(Environment $environment, mixed $value, string $locale, string $format): ?string
    {
        $id = self::mediaId($value);
        $resolve = $environment->getFunction('sulu_resolve_media')?->getCallable();
        if (null === $id || !\is_callable($resolve)) {
            return null;
        }

        $media = $resolve($id, $locale);
        if (!\is_object($media)) {
            return null;
        }

        $thumbnails = method_exists($media, 'getThumbnails') ? $media->getThumbnails() : [];
        $url = \is_array($thumbnails) && \is_string($thumbnails[$format] ?? null)
            ? $thumbnails[$format]
            : (method_exists($media, 'getUrl') ? $media->getUrl() : null);

        return \is_string($url) && '' !== $url ? $this->absolute($environment, $url) : null;
    }

    /**
     * The absolute URL of the site root in the current locale.
     *
     * @param Environment $environment The Twig environment
     *
     * @return string|null The URL, or null outside a Sulu website request
     */
    private function siteUrl(Environment $environment): ?string
    {
        $path = $environment->getFunction('sulu_content_path')?->getCallable();
        if (!\is_callable($path)) {
            return null;
        }

        $url = $path('/');

        return \is_string($url) && '' !== $url ? $this->absolute($environment, $url) : null;
    }

    /**
     * An URL made absolute against the current request.
     *
     * @param Environment $environment The Twig environment
     * @param string      $url         A path or an URL
     *
     * @return string The absolute URL, or the input when Symfony cannot complete it
     */
    private function absolute(Environment $environment, string $url): string
    {
        $absolute = $environment->getFunction('absolute_url')?->getCallable();

        return \is_callable($absolute) ? (string) $absolute($url) : $url;
    }

    /**
     * The content of the snippet a site assigns to an area.
     *
     * @param Environment $environment The Twig environment
     * @param string      $area        The area key
     *
     * @return array<string, mixed>|null The content, or null when nothing is assigned
     */
    private static function snippetContent(Environment $environment, string $area): ?array
    {
        $loader = $environment->getFunction('sulu_snippet_load_by_area')?->getCallable();
        $snippet = \is_callable($loader) ? $loader($area) : null;
        $content = \is_array($snippet) ? ($snippet['content'] ?? null) : null;

        return \is_array($content) ? $content : null;
    }

    /**
     * The id of a stored media selection.
     *
     * @param mixed $value An id, an array with an `id`, or a media object
     *
     * @return int|null The id, or null when nothing is selected
     */
    private static function mediaId(mixed $value): ?int
    {
        $id = match (true) {
            \is_array($value) => $value['id'] ?? null,
            \is_object($value) && method_exists($value, 'getId') => $value->getId(),
            default => $value,
        };

        return is_numeric($id) && (int) $id > 0 ? (int) $id : null;
    }
}
