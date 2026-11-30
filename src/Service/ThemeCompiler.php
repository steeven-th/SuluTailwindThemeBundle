<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Service;

use ItechWorld\SuluTailwindThemeBundle\Color\ColorRoles;
use ItechWorld\SuluTailwindThemeBundle\Color\ColorSet;
use ItechWorld\SuluTailwindThemeBundle\Color\CardShadow;
use ItechWorld\SuluTailwindThemeBundle\Color\FooterVariantColors;
use ItechWorld\SuluTailwindThemeBundle\Color\GradientRenderer;
use ItechWorld\SuluTailwindThemeBundle\Color\GradientSet;
use ItechWorld\SuluTailwindThemeBundle\Color\VariantZones;
use ItechWorld\SuluTailwindThemeBundle\Color\ColorShades;
use ItechWorld\SuluTailwindThemeBundle\Entity\ThemeConfig;
use ItechWorld\SuluTailwindThemeBundle\Event\ThemeCompileEvent;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Compiles ThemeConfig design tokens into CSS custom properties.
 *
 * Generates a CSS file containing:
 * - Google Fonts import (if configured)
 * - CSS custom properties on :root from design tokens
 * - Block variant utility classes
 * - Button style classes
 * - Menu CSS variables
 */
class ThemeCompiler
{
    /**
     * Normalized color set currently being compiled, set at the start of
     * generateCss(). Used by resolveColorValue() to resolve ref: values
     * (by role or slug) without threading colors through every method signature.
     */
    private ?ColorSet $colorSet = null;

    /**
     * Cache of generated OKLCH palettes keyed by base hex value during a
     * compile() call. Avoids regenerating the same palette multiple times.
     *
     * @var array<string, array<int, string>>
     */
    private array $resolvedPalettes = [];

    /**
     * Gradients of the theme being compiled, null outside compile().
     */
    private ?GradientSet $gradientSet = null;

    /**
     * Gradient fallbacks already computed, cached per compile() call.
     *
     * @var array<string, string>
     */
    private array $gradientFallbacks = [];

    /**
     * Global button padding (paddingX/paddingY) for the current compile() call.
     * Buttons are now a slug-keyed list, so the shared padding lives here rather
     * than inside the buttons collection.
     *
     * @var array<string, mixed>
     */
    private array $buttonsGlobal = [];

    /**
     * Fingerprint of what listeners contributed during the current compile().
     *
     * The compiled filename is derived from the theme's updatedAt, which does
     * not move when a project edits its own listener: the file would be
     * rewritten under the very same URL, and browsers and CDNs would keep
     * serving the previous one. Folding the contributions into the hash gives
     * them their own cache-busting. Empty when nothing was contributed, which
     * leaves the filename of a listener-less theme exactly as it was.
     */
    private string $contributionFingerprint = '';

    /**
     * Mapping from Tailwind rounded-* class suffixes to CSS border-radius values.
     */
    /**
     * Thickest border a variant surface can draw, in pixels.
     *
     * The admin offers 1, 2 and 3. The bound is repeated here because the
     * compiler must not trust stored data: a theme edited before the field
     * existed, or by hand, would otherwise emit any width it likes.
     */
    public const MAX_BORDER_WIDTH = 3;

    /**
     * The properties a colour is asked for often enough to deserve a class.
     *
     * Keyed by the Tailwind prefix they mirror, so `bg-marine` means the same
     * thing whether the colour is a base role or one named in the admin. The
     * list stops there on purpose: every further property multiplies the
     * stylesheet by the number of colours and shades, and anything outside it
     * is written `fill-(--color-marine)`, which needs no class at all.
     */
    private const COLOR_UTILITY_PROPERTIES = [
        'bg' => 'background-color',
        'text' => 'color',
        'border' => 'border-color',
    ];

    private const RADIUS_MAP = [
        'rounded-none' => '0',
        'rounded-xs' => '0.125rem',
        'rounded-sm' => '0.25rem',
        'rounded-md' => '0.375rem',
        'rounded-lg' => '0.5rem',
        'rounded-xl' => '0.75rem',
        'rounded-2xl' => '1rem',
        'rounded-3xl' => '1.5rem',
        'rounded-4xl' => '2rem',
        'rounded-full' => 'calc(infinity * 1px)',
    ];

    /**
     * Mapping from block max-width steps to the Tailwind container scale.
     *
     * The steps are named after Tailwind's own container sizes, so a project
     * that redefines `--container-*` sees the block widths follow. The literal
     * is only a fallback: Tailwind emits a `--container-*` variable solely for
     * the sizes its utilities actually use, so the ones we never reference from
     * a utility class are simply absent from the compiled stylesheet.
     */
    private const MAX_WIDTH_MAP = [
        'lg' => 'var(--container-lg, 32rem)',
        'xl' => 'var(--container-xl, 36rem)',
        '2xl' => 'var(--container-2xl, 42rem)',
        '3xl' => 'var(--container-3xl, 48rem)',
        '4xl' => 'var(--container-4xl, 56rem)',
        '5xl' => 'var(--container-5xl, 64rem)',
        '6xl' => 'var(--container-6xl, 72rem)',
    ];

    public function __construct(
        private readonly string $cssOutputDir,
        private readonly GoogleFontsResolver $googleFontsResolver,
        private readonly OklchPaletteGenerator $paletteGenerator,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
        private readonly ?RequiredButtonStyles $requiredButtonStyles = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?SelfHostedFonts $selfHostedFonts = null,
    ) {
    }

    /**
     * Get the directory where compiled CSS files are stored.
     *
     * @return string The absolute path to the CSS output directory
     */
    public function getCssOutputDir(): string
    {
        return $this->cssOutputDir;
    }

    /**
     * Convert a Tailwind rounded-* class to a CSS border-radius value.
     *
     * Falls back to returning the raw value if it does not match a known class
     * (for backwards compatibility with older "8px" / "0.5rem" values).
     */
    private function resolveRadius(string $value): string
    {
        return self::RADIUS_MAP[$value] ?? $value;
    }

    /**
     * Compile a theme configuration into a CSS file.
     *
     * Generates CSS custom properties from design tokens, writes the output
     * to a versioned file, and returns the absolute file path.
     *
     * @param ThemeConfig $theme The theme configuration to compile
     *
     * @return string The absolute path to the generated CSS file
     *
     * @throws \RuntimeException If the output directory cannot be created
     */
    public function compile(ThemeConfig $theme): string
    {
        $this->ensureOutputDir();
        $this->invalidate($theme);

        $css = $this->generateCss($theme);
        $filePath = $this->buildFilePath($theme);

        file_put_contents($filePath, $css);

        // Saving the theme in the admin compiles it, and that save is where a
        // style the project depends on gets renamed. Logged, never thrown: the
        // theme stays usable, only the project ornaments are lost.
        $missing = $this->requiredButtonStyles?->missingIn($theme) ?? [];
        if ([] !== $missing) {
            $this->logger?->warning('Theme "{theme}" defines no button style for {slugs}, which the project CSS depends on (required_button_styles).', [
                'theme' => $theme->getName(),
                'slugs' => implode(', ', $missing),
            ]);
        }

        return $filePath;
    }

    /**
     * Generate the stylesheet of a theme without writing it anywhere.
     *
     * The admin previews render the real buttons of a theme whose changes are
     * not saved yet, so they need the CSS of an entity that never reaches the
     * database or the disk. Same output as compile(), file aside.
     *
     * @param ThemeConfig $theme The theme configuration, saved or not
     *
     * @return string The full stylesheet
     */
    public function compileToString(ThemeConfig $theme): string
    {
        return $this->generateCss($theme);
    }

    /**
     * Get the web-accessible CSS path for a theme.
     *
     * Looks for the actual compiled file on disk rather than computing
     * the filename from updatedAt, to avoid hash mismatches caused by
     * DateTime precision differences between compile-time and render-time.
     *
     * If no compiled file is found, triggers a compilation automatically.
     *
     * @param ThemeConfig $theme The theme configuration
     *
     * @return string The web-accessible path (e.g. "/iw-theme/css/theme-1-abc123.css"),
     *                or empty string if compilation fails
     */
    public function getCssPath(ThemeConfig $theme): string
    {
        if (null === $theme->getId()) {
            return '';
        }

        $pattern = $this->cssOutputDir . '/theme-' . $theme->getId() . '-*.css';
        $files = glob($pattern);

        // Auto-compile if no file found
        if (empty($files)) {
            $this->compile($theme);
            $files = glob($pattern);
        }

        if (empty($files) || false === $files) {
            return '';
        }

        return '/iw-theme/css/' . basename(end($files));
    }

    /**
     * Invalidate (delete) old compiled CSS files for a theme.
     *
     * Removes all previously compiled CSS files matching the theme ID pattern,
     * ensuring stale cached files are cleaned up.
     *
     * @param ThemeConfig $theme The theme whose CSS files should be removed
     */
    public function invalidate(ThemeConfig $theme): void
    {
        if (null === $theme->getId()) {
            return;
        }

        $pattern = $this->cssOutputDir . '/theme-' . $theme->getId() . '-*.css';
        $files = glob($pattern);

        if (false === $files) {
            return;
        }

        foreach ($files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * Generate the complete CSS content for a theme.
     *
     * @param ThemeConfig $theme The theme to generate CSS for
     *
     * @return string The complete CSS content
     */
    private function generateCss(ThemeConfig $theme): string
    {
        $tokens = $theme->getTokens();
        $menuConfig = $theme->getMenuConfig();
        $footerConfig = $theme->getFooterConfig();
        $footerConfig['colors'] = FooterVariantColors::inherit($footerConfig, $tokens['blockVariants'] ?? []);

        // Initialize class-level state for ref: resolution
        $this->colorSet = ColorSet::fromTokens($tokens);
        $this->resolvedPalettes = [];
        $this->gradientSet = GradientSet::fromTokens($tokens);
        $this->gradientFallbacks = [];
        // Buttons are a slug-keyed list; the shared padding is separate.
        $buttonList = ButtonResolver::normalizeButtons($tokens['buttons'] ?? []);
        $this->buttonsGlobal = $tokens['buttonsGlobal'] ?? ButtonResolver::extractLegacyGlobal($tokens['buttons'] ?? []);
        // A theme not saved since the pictogram gap left the block defaults
        // still holds it there.
        $this->buttonsGlobal['iconGap'] ??= $tokens['defaults']['buttonIconGap'] ?? null;
        $css = "/* Theme: {$theme->getLabel()} — Auto-generated, do not edit */\n\n";

        // Google Fonts import. It points at the same served copy as
        // iw_sulu_tailwind_theme_fonts_link(), otherwise the browser follows it
        // to fonts.googleapis.com and the visitor IP reaches Google anyway.
        $typography = $tokens['typography'] ?? [];
        $fontsUrl = $this->googleFontsResolver->resolve($typography);
        if (null !== $fontsUrl) {
            $fontsUrl = $this->selfHostedFonts?->stylesheetFor($fontsUrl) ?? $fontsUrl;
            $css .= "@import url('{$fontsUrl}');\n\n";
        }

        // :root CSS custom properties
        $css .= ":root {\n";
        $css .= $this->generateColorVariables();
        $css .= $this->generatePaletteVariables();
        $css .= $this->generateGradientVariables();
        $css .= $this->generateSurfaceVariables($tokens);
        $css .= $this->generateControlVariables($tokens);
        $css .= $this->generateTypographyVariables($typography);
        $css .= $this->generateBorderVariables($tokens['borders'] ?? []);
        $css .= $this->generateBlockDefaultVariables($tokens['defaults'] ?? []);
        $css .= $this->generateButtonVariables($buttonList);
        $css .= $this->generateMenuVariables($menuConfig);
        $css .= $this->generateFooterVariables($footerConfig);
        $css .= $this->generateArticleVariables($tokens);
        $css .= $this->generateArticleCardVariables($tokens);
        $css .= $this->generateBackToTopVariables($tokens);
        $css .= $this->generateReadingProgressVariables($tokens);
        $css .= $this->generateLocationMapVariables($tokens);

        // Project contributions. Dispatched once, here, while :root is still
        // open: variables land in the block being closed just below, rules are
        // held back and appended after every built-in class. A listener never
        // has to know where it sits in the generated file.
        $contributions = $this->dispatchCompileEvent($theme);
        $this->contributionFingerprint = $this->fingerprintContributions($contributions);
        $css .= $this->renderContributedVariables($contributions);

        $css .= "}\n\n";

        // Per-component surface overrides (scoped redefinitions of the surface tokens)
        $css .= $this->generateComponentSurfaceOverrides($tokens);

        // Button classes
        $css .= $this->generateButtonClasses($buttonList);

        // Menu utility classes (navbar, dropdowns, overlay, social icons)
        $css .= $this->generateMenuClasses($menuConfig);

        // Footer component classes (typography/spacing for the footer partials).
        // Emitted as plain (unlayered) CSS so footer sizing wins over the theme's
        // unlayered element rules — Tailwind utilities live in @layer utilities
        // and would otherwise lose the cascade against `h*`/base element styles.
        $css .= $this->generateFooterClasses($footerConfig);

        // Form field utility class
        $css .= $this->generateFormFieldClass();

        // Theme-default radius utility classes (blocks without a per-block
        // radius override fall back to these)
        $css .= $this->generateRichTextClasses();

        $css .= $this->generateRadiusUtilityClasses();

        // Same idea for the block paddings: a block that never chose one
        // renders the utility instead of a Tailwind class.
        $css .= $this->generatePaddingUtilityClasses($tokens['defaults'] ?? []);

        // Article card classes (base + BEM modifiers for hover effects)
        $css .= $this->generateArticleCardClasses();
        $css .= $this->generateArticleCardGradients($tokens);

        // Block variant classes
        $css .= $this->generateBlockVariantClasses(
            $tokens['blockVariants'] ?? [],
            $buttonList,
            CardShadow::fromTokens(self::blockCardTokens($tokens)),
        );

        // Cards drawn by blocks. After the variants, so the padding a variant
        // drops in the `variant` mode wins over the block-wide one.
        $css .= $this->generateBlockCardRules($tokens);

        // Text color utility classes. After the variant classes on purpose: a
        // color the editor picked explicitly must win over `.iw-highlight`,
        // and both sit at the same specificity.
        $css .= $this->generateTextColorClasses();

        // Gradient words of the title editor (`[[gradient-<slug>:word]]`),
        // after the colors so a palette slug that happens to read the same
        // never wins over the gradient the editor picked.
        $css .= $this->generateTextGradientClasses();

        // Utility classes for the colours Tailwind never saw. After the
        // variant classes for the same reason as the text colours: a class
        // written by hand in a template says more than the variant painting
        // the zone around it, and both sit at the same specificity.
        $css .= $this->generateCustomColorUtilities();

        // Project-contributed rules, last so they win over a built-in rule of
        // equal specificity — which is the whole point of contributing one.
        $css .= $this->renderContributedRules($contributions);

        // Reset class-level state after compilation. The fingerprint is the one
        // exception: buildFilename() reads it after generateCss() has returned.
        $this->colorSet = null;
        $this->resolvedPalettes = [];
        $this->gradientSet = null;
        $this->gradientFallbacks = [];
        $this->buttonHoverImages = [];
        $this->buttonsGlobal = [];

        return $css;
    }

    /**
     * Give listeners a chance to contribute to the theme being compiled.
     *
     * Returns an event with no contributions when no dispatcher is wired, so
     * the compiler stays usable standalone (tests, scripts) without a container.
     *
     * @param ThemeConfig $theme The theme being compiled
     *
     * @return ThemeCompileEvent The event, carrying whatever listeners added
     */
    private function dispatchCompileEvent(ThemeConfig $theme): ThemeCompileEvent
    {
        $event = new ThemeCompileEvent($theme);

        $this->eventDispatcher?->dispatch($event);

        return $event;
    }

    /**
     * Render contributed custom properties, for inclusion in the :root block.
     *
     * @param ThemeCompileEvent $event The dispatched event
     *
     * @return string CSS variable declarations, empty when nothing was contributed
     */
    private function renderContributedVariables(ThemeCompileEvent $event): string
    {
        $variables = $event->getVariables();

        if ([] === $variables) {
            return '';
        }

        $css = "\n  /* Project contributions */\n";

        foreach ($variables as $name => $value) {
            $css .= "  {$name}: {$value};\n";
        }

        return $css;
    }

    /**
     * Render contributed rules, for appending after the built-in classes.
     *
     * @param ThemeCompileEvent $event The dispatched event
     *
     * @return string CSS rules, empty when nothing was contributed
     */
    private function renderContributedRules(ThemeCompileEvent $event): string
    {
        $rules = $event->getRules();

        if ([] === $rules) {
            return '';
        }

        return "\n/* Project contributions */\n" . \implode("\n", $rules) . "\n";
    }

    /**
     * Reduce the contributions to a short, stable fingerprint.
     *
     * Deliberately empty when nothing was contributed: an untouched install
     * then keeps producing the exact same filenames as before this hook
     * existed, so no cache is needlessly busted on upgrade.
     *
     * @param ThemeCompileEvent $event The dispatched event
     *
     * @return string A short hash, or an empty string when there is nothing to fingerprint
     */
    private function fingerprintContributions(ThemeCompileEvent $event): string
    {
        $variables = $event->getVariables();
        $rules = $event->getRules();

        if ([] === $variables && [] === $rules) {
            return '';
        }

        return md5(serialize([$variables, $rules]));
    }

    /**
     * Generate CSS custom properties for article configuration tokens.
     *
     * Compiles article-related settings (styles, display preferences, listing config)
     * into CSS custom properties prefixed with --article-*.
     *
     * @param array<string, mixed> $tokens All theme tokens
     *
     * @return string CSS variable declarations
     */
    private function generateArticleVariables(array $tokens): string
    {
        // Map admin token keys (snake_case + camelCase suffix) to the kebab-case
        // suffix used in the emitted `--iw-article-<suffix>` variables.
        $articleVarSuffix = [
            'articles_newsStyle' => 'news-style',
            'articles_eventStyle' => 'event-style',
            'articles_blogStyle' => 'blog-style',
            'articles_listingStyle' => 'listing-style',
            'cardImageRatio' => 'card-image-ratio',
        ];

        $hasAny = false;
        foreach ($articleVarSuffix as $key => $_) {
            if (!empty($tokens[$key])) {
                $hasAny = true;
                break;
            }
        }

        if (!$hasAny) {
            return '';
        }

        $css = "  /* Article configuration */\n";

        foreach ($articleVarSuffix as $key => $suffix) {
            if (!empty($tokens[$key])) {
                $css .= "  --iw-article-{$suffix}: {$tokens[$key]};\n";
            }
        }

        return $css . "\n";
    }

    /**
     * Generate CSS custom properties for article card appearance.
     *
     * Emits the resolved surface, padding, border shorthand, and hover transition
     * tokens. Border is emitted as a full shorthand (width style color) so the
     * generated classes can drop it into a `border` declaration without producing
     * invalid CSS, mirroring the strategy used for buttons.
     *
     * @param array<string, mixed> $tokens All theme tokens
     *
     * @return string CSS variable declarations
     */
    /**
     * Button + icon sizes for the back-to-top component, keyed by the admin
     * size option: [button diameter, icon size].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const BACK_TO_TOP_SIZES = [
        'sm' => ['2.25rem', '1rem'],
        'md' => ['2.75rem', '1.25rem'],
        'lg' => ['3.25rem', '1.5rem'],
    ];

    /**
     * Generate CSS custom properties for the site-wide back-to-top button.
     *
     * Emits --iw-back-to-top-* from the admin config (shape, size, colors).
     * Empty colors fall back to the surface-accent tokens, which already adapt
     * to light/dark themes.
     *
     * @param array<string, mixed> $tokens Theme token values
     *
     * @return string CSS variable declarations
     */
    private function generateBackToTopVariables(array $tokens): string
    {
        $shape = (string) ($tokens['components_backToTopShape'] ?? 'rounded-full');
        $radius = str_starts_with($shape, 'rounded-') ? $this->resolveRadius($shape) : $shape;

        $size = (string) ($tokens['components_backToTopSize'] ?? 'md');
        [$button, $icon] = self::BACK_TO_TOP_SIZES[$size] ?? self::BACK_TO_TOP_SIZES['md'];

        $bg = $this->surfaceValue($tokens['components_backToTopBg'] ?? '', 'var(--color-surface-accent)');
        $bgImage = $this->paintImage($tokens['components_backToTopBg'] ?? '');
        if (null !== $bgImage) {
            $bg = $this->resolvePaint(trim((string) $tokens['components_backToTopBg']))['color'];
        }
        $color = $this->surfaceValue($tokens['components_backToTopIconColor'] ?? '', 'var(--color-surface-on-accent, #fff)');

        // The hover state has to follow the background it hovers. Its default
        // was mixed from the accent surface, so a button given a background of
        // its own jumped back to the theme accent under the pointer.
        $hoverBg = $this->surfaceValue(
            $tokens['components_backToTopHoverBg'] ?? '',
            "color-mix(in srgb, {$bg}, var(--color-text) 15%)",
        );

        $css = "  /* Back-to-top (site-wide) */\n";
        $css .= "  --iw-back-to-top-radius: {$radius};\n";
        $css .= "  --iw-back-to-top-size: {$button};\n";
        $css .= "  --iw-back-to-top-icon-size: {$icon};\n";
        $css .= "  --iw-back-to-top-bg: {$bg};\n";
        if (null !== $bgImage) {
            $css .= "  --iw-back-to-top-bg-image: {$bgImage};\n";
        }
        $css .= "  --iw-back-to-top-color: {$color};\n";
        $hoverImage = $this->paintImage($tokens['components_backToTopHoverBg'] ?? '');
        if (null !== $hoverImage) {
            $hoverBg = $this->resolvePaint(trim((string) $tokens['components_backToTopHoverBg']))['color'];
        }
        $css .= "  --iw-back-to-top-hover-bg: {$hoverBg};\n";
        if (null !== $hoverImage) {
            $css .= "  --iw-back-to-top-hover-bg-image: {$hoverImage};\n";
        }

        $shadow = trim((string) ($tokens['components_backToTopShadow'] ?? ''));
        if (isset(self::SHADOWS[$shadow])) {
            $css .= '  --iw-back-to-top-shadow: ' . self::SHADOWS[$shadow] . ";\n";
        }

        return $css . "\n";
    }

    /**
     * Generate CSS custom properties for the navigation controls.
     *
     * The arrows, dots and chevrons that move a visitor through a block. Six
     * templates carried them and agreed on nothing: white on a white veil for
     * a gallery, the variant rule colour for the dots of one carousel, plain
     * `currentColor` for the dots of another, and none of it settable.
     *
     * They split by what they sit on, which is the rule the surfaces already
     * follow - whoever guarantees the background guarantees what reads on it:
     *
     *   - on the content (accordion chevron, dots under a carousel): the
     *     variant paints the text around them, so following it is the right
     *     default and the setting is only a way to overrule it;
     *   - on a media (the arrows over a gallery photo): the variant can say
     *     nothing about a photograph the editor chose, so those carry their
     *     own colour and their own veil, white by default because contrast is
     *     what commands there.
     *
     * Each block keeps its own `--iw-block-*` hook above these, so a single
     * block can still be dressed on its own.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string CSS variable declarations
     */
    private function generateControlVariables(array $tokens): string
    {
        $css = '';

        // Unset: the controls follow the text around them, which the variant
        // paints - so a site that never opens this setting does not move.
        $onContent = (string) ($tokens['components_controlsOnContentColor'] ?? '');
        if ('' !== $onContent) {
            $css .= '  --iw-controls-on-content-color: ' . $this->resolveColorValue($onContent) . ";\n";
        }

        // Same for the media side: what is not set is left to the stylesheet,
        // whose defaults are the white and the white veil that have always
        // been there. Emitting them here would say the same thing twice.
        $onMedia = (string) ($tokens['components_controlsOnMediaColor'] ?? '');
        if ('' !== $onMedia) {
            $css .= '  --iw-gallery-nav-color: ' . $this->resolveColorValue($onMedia) . ";\n";
        }

        $onMediaBg = (string) ($tokens['components_controlsOnMediaBg'] ?? '');
        if ('' !== $onMediaBg) {
            // The arrows paint with the `background` shorthand: a gradient
            // goes in whole, and the hover mixes from its color.
            $resolved = $this->resolvePaint(trim($onMediaBg))['color'];
            $css .= '  --iw-gallery-nav-bg: ' . $this->paintShorthand($onMediaBg) . ";\n";

            // The hover state has to follow the background it hovers, or a veil
            // set to dark would brighten back to white under the pointer. It
            // moves towards the colour of the arrow itself, which is by
            // definition what reads on that veil - unless a colour was chosen
            // for it, which wins.
            $towards = '' !== $onMedia ? $this->resolveColorValue($onMedia) : '#fff';
            $hover = $this->surfaceValue(
                $tokens['components_controlsOnMediaBgHover'] ?? '',
                "color-mix(in srgb, {$resolved}, {$towards} 15%)",
            );
            if (null !== $this->paintImage($tokens['components_controlsOnMediaBgHover'] ?? '')) {
                $hover = $this->paintShorthand((string) $tokens['components_controlsOnMediaBgHover']);
            }
            $css .= "  --iw-gallery-nav-bg-hover: {$hover};\n";
        } elseif ('' !== (string) ($tokens['components_controlsOnMediaBgHover'] ?? '')) {
            // A hover colour with no background of its own still applies, over
            // the white veil the stylesheet draws at rest.
            $hover = $this->paintShorthand((string) $tokens['components_controlsOnMediaBgHover']);
            $css .= "  --iw-gallery-nav-bg-hover: {$hover};\n";
        }

        $controlsShadow = trim((string) ($tokens['components_controlsShadow'] ?? ''));
        if (isset(self::SHADOWS[$controlsShadow])) {
            $css .= '  --iw-gallery-nav-shadow: ' . self::SHADOWS[$controlsShadow] . ";\n";
        }

        // The size of the button, which drives the arrow inside it too.
        $sizes = ['sm' => ['2.25rem', '1rem'], 'md' => ['3rem', '1.5rem'], 'lg' => ['4rem', '2rem']];
        $buttonSize = (string) ($tokens['components_controlsButtonSize'] ?? '');
        if (isset($sizes[$buttonSize])) {
            [$button, $icon] = $sizes[$buttonSize];
            $css .= "  --iw-gallery-nav-size: {$button};\n";
            $css .= "  --iw-gallery-nav-icon-size: {$icon};\n";
        }

        $shape = (string) ($tokens['components_controlsShape'] ?? '');
        if ('' !== $shape) {
            $radius = str_starts_with($shape, 'rounded-') ? $this->resolveRadius($shape) : $shape;
            $css .= "  --iw-gallery-nav-radius: {$radius};\n";
        }

        // A heading with nothing under it is noise: a theme that sets none of
        // these writes nothing at all.
        if ('' === $css) {
            return '';
        }

        return "  /* Navigation controls (site-wide) */\n" . $css . "\n";
    }

    /**
     * Bar heights for the reading progress component, keyed by the admin
     * size option.
     *
     * @var array<string, string>
     */
    private const READING_PROGRESS_SIZES = [
        'sm' => '2px',
        'md' => '4px',
        'lg' => '6px',
    ];

    /**
     * Generate CSS custom properties for the article reading progress bar.
     *
     * Emits --iw-reading-progress-* from the admin config (thickness, color).
     * An empty color falls back to the surface-accent token, which already
     * adapts to light/dark themes.
     *
     * @param array<string, mixed> $tokens Theme token values
     *
     * @return string CSS variable declarations
     */
    private function generateReadingProgressVariables(array $tokens): string
    {
        $size = (string) ($tokens['articles_readingProgressSize'] ?? 'md');
        $height = self::READING_PROGRESS_SIZES[$size] ?? self::READING_PROGRESS_SIZES['md'];

        $color = $this->surfaceValue($tokens['articles_readingProgressColor'] ?? '', 'var(--color-surface-accent)');
        // Painted with the `background` shorthand, so a gradient goes in whole.
        if (null !== $this->paintImage($tokens['articles_readingProgressColor'] ?? '')) {
            $color = $this->paintShorthand((string) $tokens['articles_readingProgressColor']);
        }

        $css = "  /* Reading progress bar (article pages) */\n";
        $css .= "  --iw-reading-progress-height: {$height};\n";
        $css .= "  --iw-reading-progress-color: {$color};\n";

        return $css . "\n";
    }


    /**
     * Paint the gradients of the article cards (Components > Cards).
     *
     * The surface becomes an image layer over its fallback color, the border
     * a ring (see gradientRingRule()), and the hover border recolors the
     * ring. Nothing is written for cards painted with colors.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string CSS rules
     */
    private function generateArticleCardGradients(array $tokens): string
    {
        $css = '';

        $surfaceImage = $this->paintImage($tokens['cardSurface'] ?? null);
        if (null !== $surfaceImage) {
            $css .= ".iw-article-card { background-image: {$surfaceImage}; }\n";
        }

        $border = (string) ($tokens['cardBorder'] ?? 'none');
        $hoverBorder = (string) ($tokens['cardHoverBorder'] ?? 'none');
        if ('none' !== $border && '' !== trim($border)
            && (null !== $this->paintImage($border) || null !== $this->paintImage($hoverBorder))) {
            $width = (string) ($tokens['cardBorderWidth'] ?? '1px');
            $css .= ".iw-article-card { border: none; }\n";
            $css .= self::gradientRingRule('.iw-article-card', $this->ringPaint($border), $width);
            if ('none' !== $hoverBorder && '' !== trim($hoverBorder)) {
                $css .= '.iw-article-card--hover-border:hover::after { background: ' . $this->ringPaint($hoverBorder) . "; }\n";
            }
        }

        return '' === $css ? '' : "/* Article card - gradients */\n{$css}\n";
    }

    /**
     * Generate CSS custom properties for the Leaflet location maps.
     *
     * Emits --iw-location-map-* from the admin config (marker, popup and
     * controls colors). Empty colors fall back to the theme surface tokens,
     * which already adapt to light/dark themes; the marker defaults to the
     * primary color.
     *
     * @param array<string, mixed> $tokens Theme token values
     *
     * @return string CSS variable declarations
     */
    private function generateLocationMapVariables(array $tokens): string
    {
        $marker = $this->surfaceValue($tokens['components_mapsMarkerColor'] ?? '', 'var(--color-primary)');
        $popupBg = $this->surfaceValue($tokens['components_mapsPopupBg'] ?? '', 'var(--color-surface, #fff)');
        $popupText = $this->surfaceValue($tokens['components_mapsPopupText'] ?? '', 'var(--color-surface-foreground, var(--color-text))');
        $controlsBg = $this->surfaceValue($tokens['components_mapsControlsBg'] ?? '', 'var(--color-surface, #fff)');
        $controlsText = $this->surfaceValue($tokens['components_mapsControlsText'] ?? '', 'var(--color-surface-foreground, var(--color-text))');

        $css = "  /* Location maps (Leaflet) */\n";
        $css .= "  --iw-location-map-marker-color: {$marker};\n";
        $css .= "  --iw-location-map-popup-bg: {$popupBg};\n";
        $css .= "  --iw-location-map-popup-color: {$popupText};\n";
        $css .= "  --iw-location-map-controls-bg: {$controlsBg};\n";
        $css .= "  --iw-location-map-controls-color: {$controlsText};\n";

        return $css . "\n";
    }

    private function generateArticleCardVariables(array $tokens): string
    {
        $surface = (string) ($tokens['cardSurface'] ?? 'none');
        $padding = (string) ($tokens['cardPadding'] ?? '1rem');
        $gap = (string) ($tokens['cardGap'] ?? '1.5rem');
        $border = (string) ($tokens['cardBorder'] ?? 'none');
        $borderWidth = (string) ($tokens['cardBorderWidth'] ?? '1px');
        $borderStyle = (string) ($tokens['cardBorderStyle'] ?? 'solid');
        $hoverBorder = (string) ($tokens['cardHoverBorder'] ?? 'none');
        $hoverDuration = ButtonEffectCatalog::resolveDuration((string) ($tokens['cardHoverDuration'] ?? ButtonEffectCatalog::DEFAULT_DURATION));
        $hoverEasing = ButtonEffectCatalog::resolveEasing((string) ($tokens['cardHoverEasing'] ?? ButtonEffectCatalog::DEFAULT_EASING));

        $surfaceValue = ('none' === $surface) ? 'transparent' : $this->resolvePaint(trim($surface))['color'];
        $borderValue = ('none' === $border)
            ? 'none'
            : "{$borderWidth} {$borderStyle} " . $this->resolveColorValue($border);
        $hoverBorderValue = ('none' === $hoverBorder)
            ? 'transparent'
            : $this->resolveColorValue($hoverBorder);

        // Content colors (empty = page-level defaults, which already adapt to the theme).
        $titleColor = $this->surfaceValue($tokens['cardTitleColor'] ?? '', 'var(--color-text)');
        $textColor = $this->surfaceValue($tokens['cardTextColor'] ?? '', 'var(--color-secondary-600)');
        $titleHoverColor = $this->surfaceValue($tokens['cardTitleHoverColor'] ?? '', 'var(--color-primary)');
        // The badge of a card is the same badge the rest of the site wears, so
        // an unset card badge follows the site-wide one (itself following the
        // tags) instead of jumping back to a primary tint.
        $badgeBg = $this->surfaceValue(
            $tokens['cardBadgeBg'] ?? '',
            $this->surfaceValue($this->settingValue($tokens, 'components_badgeBg'), 'var(--color-primary-100)'),
        );
        $badgePaint = $this->resolvePaint(trim((string) ($tokens['cardBadgeBg'] ?? '')) ?: $this->settingValue($tokens, 'components_badgeBg'));
        if (null !== $badgePaint['image']) {
            $badgeBg = $badgePaint['color'];
        }
        $badgeText = $this->surfaceValue(
            $tokens['cardBadgeText'] ?? '',
            $this->surfaceValue($this->settingValue($tokens, 'components_badgeText'), 'var(--color-primary-700)'),
        );

        $css = "  /* Card (site-wide) */\n";

        // The two shadows, composed from one geometry. A named size could say
        // neither where a shadow falls nor how strong it is, so every theme
        // drew the same one - and the commonest case of all, nothing at rest
        // and a shadow on hover, could not be expressed at all.
        //
        // One setting, four variables per state. Each family of card reads its
        // own, so feeding only the first would leave the document cards, the
        // linked pages and the testimonials on their hard-coded value.
        // The colours a card outside any block casts its shadow in. An article
        // listing page carries no variant, so these are all it has.
        $geometry = CardShadow::fromTokens($tokens);
        $rest = trim((string) ($tokens['cardShadowColor'] ?? ''));
        $hover = trim((string) ($tokens['cardShadowHoverColor'] ?? ''));

        // A theme that chose a coloured glow keeps its halo, until a colour is
        // picked since.
        $glow = CardShadow::glowColour($tokens);
        if ('' === $hover && null !== $glow) {
            $hover = $glow;
        }

        $css .= $this->cardShadowDeclarations(
            $geometry,
            '' === $rest ? null : $this->resolveColorValue($rest),
            '' === $hover ? null : ($hover === $glow ? $hover : $this->resolveColorValue($hover)),
            '--iw-cards-shadow',
        );

        // Global card grid gap — every card grid/list/carousel falls back to this
        // token so a single admin setting harmonizes spacing across blocks.
        $css .= "  --iw-cards-gap: {$gap};\n";

        // Same idea for the type inside a card. Five families of card shipped
        // five different title sizes, and one of them was written in this file
        // rather than behind a variable, so nothing could line them up.
        //
        // Emitted only when the field holds something: left empty, the token
        // stays undefined and every family keeps the size it ships with, which
        // is what an existing site expects on upgrade. The fallback in the
        // stylesheet cannot do that work, since a token set to nothing is still
        // set and would win over it.
        foreach (['cardTitleSize' => 'title', 'cardTextSize' => 'text'] as $key => $part) {
            $size = trim((string) ($tokens[$key] ?? ''));
            if ('' === $size) {
                continue;
            }

            // Stored as a number of rem, like every size of the typography tab.
            if (preg_match('/^\d+(\.\d+)?$/', $size)) {
                $size .= 'rem';
            }

            $css .= "  --iw-cards-{$part}-size: {$size};\n";
        }
        $css .= "  --iw-article-card-surface: {$surfaceValue};\n";
        $css .= "  --iw-article-card-padding: {$padding};\n";
        $css .= "  --iw-article-card-border: {$borderValue};\n";
        $css .= "  --iw-article-card-hover-border-color: {$hoverBorderValue};\n";
        $css .= "  --iw-article-card-hover-duration: {$hoverDuration};\n";
        $css .= "  --iw-article-card-hover-easing: {$hoverEasing};\n";

        // The same hover, published as site-wide tokens. Article cards carry it
        // as a modifier class, chosen per block by the template, but the Cards
        // block has no such plumbing and had its lift written into the
        // stylesheet. Reading a token lets one admin setting reach both without
        // putting an `article-card` class on a card that is not one.
        //
        // A theme that was never saved holds no key at all, and it must land on
        // the same lift as the field default rather than on the catalogue one:
        // that catalogue answers to the buttons as well, where `none` is right.
        $hoverTransform = ButtonEffectCatalog::resolveTransform(
            (string) ($tokens['cardHoverTransform'] ?? 'lift')
        );
        $css .= "  --iw-cards-hover-transform: {$hoverTransform};\n";
        $css .= "  --iw-cards-hover-duration: {$hoverDuration};\n";
        $css .= "  --iw-cards-hover-easing: {$hoverEasing};\n";
        $css .= "  --iw-article-card-title-color: {$titleColor};\n";
        $css .= "  --iw-article-card-title-hover-color: {$titleHoverColor};\n";
        $css .= "  --iw-article-card-text-color: {$textColor};\n";
        $css .= "  --iw-article-card-badge-bg: {$badgeBg};\n";
        // The badge follows the site-wide one when left empty, image included.
        $badgeStored = trim((string) ($tokens['cardBadgeBg'] ?? ''));
        $badgeImage = $this->paintImage('' !== $badgeStored ? $badgeStored : $this->settingValue($tokens, 'components_badgeBg'));
        if (null !== $badgeImage) {
            $css .= "  --iw-article-card-badge-bg-image: {$badgeImage};\n";
        }
        $css .= "  --iw-article-card-badge-text: {$badgeText};\n";

        return $css . "\n";
    }

    /**
     * The card settings of the blocks, under the keys the Cards tab uses.
     *
     * Blocks > Cards stores its fields as `blockCard*`. Renamed to the `card*`
     * keys, they feed the same readers as the Cards tab (CardShadow, the hover
     * catalogue) without those readers knowing about blocks. A field never
     * saved stays absent, so each reader lands on its own default rather than
     * on the value of the Cards tab.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return array<string, mixed> The block card settings, keyed `card*`
     */
    public static function blockCardTokens(array $tokens): array
    {
        $mapped = [];
        foreach (self::BLOCK_CARD_KEYS as $blockKey => $cardKey) {
            if (\array_key_exists($blockKey, $tokens)) {
                $mapped[$cardKey] = $tokens[$blockKey];
            }
        }

        return $mapped;
    }

    /**
     * Fields of Blocks > Cards, mapped to their twin in the Cards tab.
     *
     * Also the list the copy buttons of the two tabs walk, see
     * `CopyCardSettings.js`.
     *
     * @var array<string, string>
     */
    public const BLOCK_CARD_KEYS = [
        'blockCardTitleSize' => 'cardTitleSize',
        'blockCardTextSize' => 'cardTextSize',
        'blockCardPadding' => 'cardPadding',
        'blockCardImageRatio' => 'cardImageRatio',
        'blockCardHoverImage' => 'cardHoverImage',
        'blockCardHoverTransform' => 'cardHoverTransform',
        'blockCardHoverDuration' => 'cardHoverDuration',
        'blockCardHoverEasing' => 'cardHoverEasing',
        'blockCardHoverLinksOnly' => 'cardHoverLinksOnly',
        'blockCardShadow' => 'cardShadow',
    ];

    /**
     * The card variables as a block sees them.
     *
     * The Cards tab publishes its settings on :root for the cards drawn
     * outside blocks. A block section carries `iw-block`, and this rule gives
     * every one of those variables the value of Blocks > Cards there, or
     * `initial` when that tab leaves it empty. `initial` makes the variable
     * guaranteed-invalid, so each card falls back to the value it ships with
     * instead of inheriting the one of the Cards tab. Colours are reset the
     * same way: inside a block they belong to the variant.
     *
     * The padding of the cards is shared through `--iw-block-card-padding`,
     * which every card family of a block reads before its own default. In the
     * `variant` mode it is dropped to 0 on the variants that paint neither a
     * background nor a border on their cards, where it would only push the
     * text away from nothing.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string CSS rules
     */
    private function generateBlockCardRules(array $tokens): string
    {
        $card = self::blockCardTokens($tokens);

        $css = "/* Cards drawn by blocks (Blocks > Cards). No block reads the Cards tab. */\n";
        $css .= ".iw-block {\n";

        // Sizes: empty keeps each card family on its own size.
        foreach (['cardTitleSize' => 'title', 'cardTextSize' => 'text'] as $key => $part) {
            $size = trim((string) ($card[$key] ?? ''));
            if ('' !== $size && preg_match('/^\d+(\.\d+)?$/', $size)) {
                $size .= 'rem';
            }
            $css .= "  --iw-cards-{$part}-size: " . ('' === $size ? 'initial' : $size) . ";\n";
        }

        // Padding: empty and `variant` keep each card family on its own.
        $padding = trim((string) ($card['cardPadding'] ?? ''));
        // `0` is no longer offered: on a painted card it glued the text to the
        // edge. A theme saved with it falls back to each block's own padding,
        // as the field now shows it.
        $fixedPadding = !\in_array($padding, ['', 'variant', '0'], true);
        $css .= '  --iw-block-card-padding: ' . ($fixedPadding ? $padding : 'initial') . ";\n";
        // Article cards keep 1rem when the blocks leave it to each family,
        // the value their listing twin ships with.
        $css .= "  --iw-article-card-padding: var(--iw-block-card-padding, 1rem);\n";
        // Margin round an image sitting inside the padding. Only a length
        // reaches the variable: `auto` and `padding` follow the padding, and
        // the templates lay a `0` image edge to edge, which also squares its
        // corners.
        $inset = trim((string) ($tokens['blockCardImageInset'] ?? ''));
        $isLength = 1 === preg_match('/^\d+(\.\d+)?rem$/', $inset);
        $css .= '  --iw-card-image-inset: ' . ($isLength ? $inset : 'initial') . ";\n";

        // Grids: the component gap of Blocks > Defaults, like every other grid
        // of a block.
        $css .= "  --iw-cards-gap: var(--iw-blocks-component-gap, 1.5rem);\n";

        // Hover. A theme never saved holds no key and lands on the field
        // defaults, as the Cards tab does.
        $duration = ButtonEffectCatalog::resolveDuration((string) ($card['cardHoverDuration'] ?? ButtonEffectCatalog::DEFAULT_DURATION));
        $easing = ButtonEffectCatalog::resolveEasing((string) ($card['cardHoverEasing'] ?? ButtonEffectCatalog::DEFAULT_EASING));
        $transform = ButtonEffectCatalog::resolveTransform((string) ($card['cardHoverTransform'] ?? 'lift'));
        $css .= "  --iw-cards-hover-transform: {$transform};\n";
        $css .= "  --iw-cards-hover-duration: {$duration};\n";
        $css .= "  --iw-cards-hover-easing: {$easing};\n";
        $css .= "  --iw-article-card-hover-duration: {$duration};\n";
        $css .= "  --iw-article-card-hover-easing: {$easing};\n";

        // A block section without a variant casts no shadow, as a variant
        // naming no shadow colour does.
        $css .= "  --iw-cards-shadow: none;\n";
        $css .= "  --iw-cards-shadow-hover: none;\n";

        // Colours and surface of the Cards tab: the variant decides here.
        foreach ([
            '--iw-article-card-surface',
            '--iw-article-card-border',
            '--iw-article-card-hover-border-color',
            '--iw-article-card-title-color',
            '--iw-article-card-title-hover-color',
            '--iw-article-card-text-color',
            '--iw-article-card-badge-bg',
            '--iw-article-card-badge-bg-image',
            '--iw-article-card-badge-text',
        ] as $variable) {
            $css .= "  {$variable}: initial;\n";
        }
        $css .= "}\n";

        // An image with a margin of its own, in an article card: pulled out of
        // the padding by the difference, so the text keeps its space.
        $pad = 'var(--iw-article-card-padding, 0px)';
        $pull = "calc(var(--iw-card-image-inset, {$pad}) - {$pad})";
        $css .= ".iw-block .iw-article-card:not(.iw-article-card--image-bleed):not(.iw-article-card--horizontal) .iw-article-card__image {\n";
        $css .= "  margin: {$pull} {$pull} 0;\n";
        $css .= "}\n";
        $css .= ".iw-block .iw-article-card--horizontal:not(.iw-article-card--image-bleed) .iw-article-card__image {\n";
        $css .= "  margin: {$pull} 0 {$pull} {$pull};\n";
        $css .= "}\n";

        // A bleeding image keeps rounded bottom corners, unless the variant
        // draws a border round the card: the image would then cut a curve
        // into a straight line.
        $css .= "/* Bottom corners of a card image touching the card edges */\n";
        $css .= ".iw-block .iw-article-card--image-bleed:not(.iw-article-card--horizontal) .iw-article-card__image,\n";
        $css .= ".iw-block .iw-block-linked-pages .iw-linked-page-card--image-bleed .iw-linked-page-card__image,\n";
        $css .= ".iw-block .iw-card__banner {\n";
        $css .= "  overflow: hidden;\n";
        $css .= "  border-end-start-radius: var(--iw-block-card-bleed-radius, var(--border-imageRadius, var(--border-radius)));\n";
        $css .= "  border-end-end-radius: var(--iw-block-card-bleed-radius, var(--border-imageRadius, var(--border-radius)));\n";
        $css .= "}\n";
        foreach (VariantResolver::normalizeVariants($tokens['blockVariants'] ?? []) as $props) {
            if (\is_array($props) && '' !== trim((string) ($props['cardBorder'] ?? ''))) {
                $css .= ".iw-block.iw-variant--{$props['slug']} { --iw-block-card-bleed-radius: 0; }\n";
            }
        }

        if ('variant' === $padding) {
            foreach (VariantResolver::normalizeVariants($tokens['blockVariants'] ?? []) as $props) {
                if (!\is_array($props)) {
                    continue;
                }
                // A transparent background paints nothing, as no colour at all.
                $painted = !\in_array(trim((string) ($props['cardBg'] ?? '')), ['', 'none', 'transparent'], true)
                    || '' !== trim((string) ($props['cardBorder'] ?? ''));
                if (!$painted) {
                    $css .= ".iw-block.iw-variant--{$props['slug']} { --iw-block-card-padding: 0; }\n";
                }
            }
        }

        return $css . "\n";
    }

    /**
     * Image hover effect presets for cards: article cards, linked page cards
     * and the cards of the Cards block.
     *
     * Each entry is a tuple [base, hover] of CSS declarations to apply on the
     * card image. Either side can be empty when the effect only needs a hover
     * transition. The base is applied to the image of a card carrying
     * `--image-<key>`, the hover is scoped under `--image-<key>:hover`.
     *
     * @var array<string, array{base: string, hover: string}>
     */
    public const CARD_IMAGE_EFFECTS = [
        'zoom' => ['base' => '', 'hover' => 'transform: scale(1.05);'],
        'zoom-strong' => ['base' => '', 'hover' => 'transform: scale(1.10);'],
        'grayscale' => ['base' => 'filter: grayscale(1);', 'hover' => 'filter: grayscale(0);'],
        'brightness' => ['base' => '', 'hover' => 'filter: brightness(1.10);'],
    ];

    /**
     * Generate CSS classes for article cards.
     *
     * Emits the base block (`.iw-article-card`), its child elements (image,
     * body, sub-elements), the horizontal layout modifier, and every hover
     * modifier (transform, image effect, shadow). Modifier classes are always
     * emitted so the Twig template can apply them conditionally based on the
     * admin configuration without requiring per-token recompilation.
     *
     * Hover shadows and transforms reuse ButtonEffectCatalog mappings to keep
     * the design tokens consistent across the bundle.
     *
     * @return string CSS class declarations
     */
    private function generateArticleCardClasses(): string
    {
        $css = "/* Article card component */\n";

        // Base block: surface, border, padding, transition wired to CSS variables.
        // The flex `gap` provides the same spacing as the configured padding
        // between the image and the body — same value horizontally and
        // vertically so the rhythm stays consistent with the inner padding.
        $css .= ".iw-article-card {\n";
        $css .= "  position: relative;\n"; // anchors the stretched title link
        $css .= "  display: flex;\n";
        $css .= "  flex-direction: column;\n";
        $css .= "  gap: var(--iw-article-card-padding, 1rem);\n";
        $css .= "  background-color: var(--iw-article-card-surface, transparent);\n";
        $css .= "  border: var(--iw-article-card-border, none);\n";
        $css .= "  border-radius: var(--border-radius);\n";
        $css .= "  padding: var(--iw-article-card-padding, 0);\n";
        // The same two shadows as every other card family. These used to come
        // from a modifier class picked per theme, which is why an article card
        // and a cards block on the same page could cast different shadows from
        // one setting.
        // The full chain every other card family reads: a listing page has no
        // variant, so the site-wide --iw-cards-shadow is the one that counts.
        // With the per-card variable alone, no shadow setting reached it.
        $css .= "  box-shadow: var(--iw-card-shadow, var(--iw-variant-card-shadow, var(--iw-cards-shadow, none)));\n";
        $css .= "  transition: background-color var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out),\n";
        $css .= "    border-color var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out),\n";
        $css .= "    box-shadow var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out),\n";
        $css .= "    transform var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out);\n";
        $css .= "}\n";

        // Horizontal layout (used by the list style)
        $css .= ".iw-article-card--horizontal {\n";
        $css .= "  flex-direction: row;\n";
        $css .= "  align-items: flex-start;\n";
        $css .= "}\n";

        // Image wrapper + image transitions (transition target for zoom/grayscale/brightness)
        $css .= ".iw-article-card__image {\n";
        $css .= "  display: block;\n";
        $css .= "  overflow: hidden;\n";
        $css .= "  border-radius: var(--border-imageRadius, var(--border-radius));\n";
        $css .= "}\n";
        $css .= ".iw-article-card__image img {\n";
        $css .= "  width: 100%;\n";
        $css .= "  height: auto;\n";
        $css .= "  object-fit: cover;\n";
        $css .= "  transition: transform var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out),\n";
        $css .= "    filter var(--iw-article-card-hover-duration, 300ms) var(--iw-article-card-hover-easing, ease-out);\n";
        $css .= "}\n";
        // In horizontal layout the image takes a third of the width, content fills the rest
        $css .= ".iw-article-card--horizontal .iw-article-card__image {\n";
        $css .= "  width: 33%;\n";
        $css .= "  flex-shrink: 0;\n";
        $css .= "}\n";

        // Body wrapper (text content)
        $css .= ".iw-article-card__body {\n";
        $css .= "  flex: 1;\n";
        $css .= "  min-width: 0;\n";
        $css .= "}\n";

        // Card category badge: visual provided by the generic .iw-category-badge
        // component (app.css); the card only adds spacing via .iw-article-card__category.
        $css .= ".iw-article-card__title {\n";
        // Rendered as an <h3>: read the h3 assignment family so that changing
        // the heading family of a level in the Typography tab reaches the card.
        $css .= "  font-family: var(--font-h3-family, var(--font-family-heading, sans-serif));\n";
        $css .= "  font-weight: 600;\n";
        $css .= "  font-size: var(--iw-article-card-title-size, var(--iw-cards-title-size, 1.125rem));\n";
        $css .= "  line-height: 1.375;\n";
        $css .= "  margin-bottom: 0.5rem;\n";
        $css .= "}\n";
        $css .= ".iw-article-card__title a {\n";
        $css .= "  color: var(--iw-article-card-title-color, var(--color-text));\n";
        $css .= "  text-decoration: none;\n";
        $css .= "  transition: color 0.2s ease;\n";
        $css .= "}\n";
        $css .= ".iw-article-card__title a:hover {\n";
        $css .= "  color: var(--iw-article-card-title-hover-color, var(--color-primary));\n";
        $css .= "}\n";
        // Stretched link: the title link covers the whole card so it is fully
        // clickable (listings, related articles) without wrapping the markup
        // in an anchor.
        $css .= ".iw-article-card__title a::after {\n";
        $css .= "  content: \"\";\n";
        $css .= "  position: absolute;\n";
        $css .= "  inset: 0;\n";
        $css .= "}\n";
        $css .= ".iw-article-card__date {\n";
        $css .= "  display: block;\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  color: var(--iw-article-card-text-color, var(--color-secondary-500));\n";
        $css .= "  margin-bottom: 0.5rem;\n";
        $css .= "}\n";
        $css .= ".iw-article-card__excerpt {\n";
        $css .= "  font-size: var(--iw-article-card-excerpt-size, var(--iw-cards-text-size, 0.875rem));\n";
        $css .= "  color: var(--iw-article-card-text-color, var(--color-secondary-600));\n";
        $css .= "  display: -webkit-box;\n";
        $css .= "  -webkit-line-clamp: 2;\n";
        $css .= "  -webkit-box-orient: vertical;\n";
        $css .= "  overflow: hidden;\n";
        $css .= "}\n\n";

        // Hover transform modifiers (card-level movement)
        $css .= "/* Article card — hover transform modifiers */\n";
        $cardTransforms = ['lift', 'lift-strong', 'scale-up', 'scale-down', 'tilt'];
        foreach ($cardTransforms as $key) {
            $value = ButtonEffectCatalog::resolveTransform($key);
            $css .= ".iw-article-card--hover-{$key}:hover { transform: {$value}; }\n";
        }
        $css .= "\n";

        // Hover image effect modifiers (image-level filter / scale)
        $css .= "/* Article card — hover image modifiers */\n";
        foreach (self::CARD_IMAGE_EFFECTS as $key => $effect) {
            if ('' !== $effect['base']) {
                $css .= ".iw-article-card--image-{$key} .iw-article-card__image img { {$effect['base']} }\n";
            }
            $css .= ".iw-article-card--image-{$key}:hover .iw-article-card__image img { {$effect['hover']} }\n";
            // Linked page cards take the same effects, picked in Blocks > Cards.
            if ('' !== $effect['base']) {
                $css .= ".iw-linked-page-card--image-{$key} .iw-linked-page-card__image img { {$effect['base']} }\n";
            }
            $css .= ".iw-linked-page-card--image-{$key}:hover .iw-linked-page-card__image img { {$effect['hover']} }\n";
            // The cards of the Cards block, whose image sits in the body or,
            // in the image-top layout, in a banner above it.
            if ('' !== $effect['base']) {
                $css .= ".iw-card--image-{$key} :is(.iw-card__image, .iw-card__banner) img { {$effect['base']} }\n";
            }
            $css .= ".iw-card--image-{$key}:hover :is(.iw-card__image, .iw-card__banner) img { {$effect['hover']} }\n";
        }
        $css .= "\n";

        // The hover shadow, from the same setting as every other card. It was a
        // modifier class per named size, chosen by the template from a second
        // setting, so article cards answered to one control and the rest of the
        // bundle to another - two shadows on one page from one intent.
        $css .= "/* Article card — hover shadow */\n";
        $css .= ".iw-article-card:hover { box-shadow: var(--iw-card-shadow-hover, var(--iw-variant-card-shadow-hover, var(--iw-cards-shadow-hover, none))); }\n\n";

        // Hover border color modifier (only meaningful when border is configured)
        $css .= "/* Article card — hover border color modifier */\n";
        $css .= ".iw-article-card--hover-border:hover { border-color: var(--iw-article-card-hover-border-color); }\n\n";

        // Image-bleed modifier: image touches card edges (no padding around it,
        // no own radius). Card needs overflow:hidden so the negative margins
        // are clipped by the card border-radius. Both the wrapper and the
        // inner <img> drop their radius — the global `img { border-radius:
        // var(--radius-img); }` rule of app.css would otherwise re-apply a
        // radius and the image corners would no longer follow the card edges.
        // The card flex `gap` provides the spacing between the image and the
        // body, so the bleed sides only emit negative margins.
        $css .= "/* Article card — image bleed modifier (image touches card edges) */\n";
        $css .= ".iw-article-card--image-bleed { overflow: hidden; }\n";
        $css .= ".iw-article-card--image-bleed .iw-article-card__image,\n";
        $css .= ".iw-article-card--image-bleed .iw-article-card__image img { border-radius: 0; }\n";
        // Vertical: image bleeds top + sides
        $css .= ".iw-article-card--image-bleed:not(.iw-article-card--horizontal) .iw-article-card__image {\n";
        $css .= "  margin-top: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "  margin-left: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "  margin-right: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "}\n";
        // Horizontal: image bleeds top + bottom + left. Force image to stretch
        // to card height (the inline aspect-ratio is dropped by the Twig
        // template in this mode so object-fit:cover wins).
        $css .= ".iw-article-card--image-bleed.iw-article-card--horizontal { align-items: stretch; }\n";
        $css .= ".iw-article-card--image-bleed.iw-article-card--horizontal .iw-article-card__image {\n";
        $css .= "  margin-top: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "  margin-bottom: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "  margin-left: calc(-1 * var(--iw-article-card-padding, 0));\n";
        $css .= "  display: flex;\n";
        $css .= "}\n";
        $css .= ".iw-article-card--image-bleed.iw-article-card--horizontal .iw-article-card__image img {\n";
        $css .= "  width: 100%;\n";
        $css .= "  height: 100%;\n";
        $css .= "  object-fit: cover;\n";
        $css .= "}\n\n";

        // Listing wrappers (grid layouts shared by every listing style)
        $css .= "/* Article listing layouts */\n";
        $css .= ".iw-article-listing { display: block; }\n";
        $css .= ".iw-article-listing--cards { display: grid; grid-template-columns: 1fr; gap: 2.5rem; }\n";
        $css .= ".iw-article-listing--grid { display: grid; grid-template-columns: 1fr; gap: 2rem; }\n";
        $css .= ".iw-article-listing--list { display: flex; flex-direction: column; gap: 1.5rem; }\n";
        $css .= "@media (min-width: 640px) {\n";
        $css .= "  .iw-article-listing--grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }\n";
        $css .= "}\n";
        $css .= "@media (min-width: 768px) {\n";
        $css .= "  .iw-article-listing--cards { grid-template-columns: repeat(2, minmax(0, 1fr)); }\n";
        $css .= "}\n";
        $css .= "@media (min-width: 1024px) {\n";
        $css .= "  .iw-article-listing--grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }\n";
        $css .= "}\n";

        // Portrait variant: keeps the same cards-vs-grid differential as
        // landscape (grid stays one column denser than cards) but bumps the
        // counts so portrait images don't blow the card height.
        //
        //                <640px   Tablet   Desktop
        //   cards land.  1        2        2
        //   grid  land.  1        2        3
        //   cards port.  1        2        3
        //   grid  port.  1        2 / 3    4   (3 from 768px)
        //
        // Below 640px a portrait card has a row to itself: two columns of
        // a phone break the titles mid-word. Its image is narrowed instead,
        // see below.
        //
        // The template adds the modifier class only when the configured
        // image ratio is portrait (width < height), so landscape behaviour
        // is unaffected.
        $css .= ".iw-article-listing--portrait.iw-article-listing--cards { grid-template-columns: 1fr; }\n";
        $css .= ".iw-article-listing--portrait.iw-article-listing--grid { grid-template-columns: 1fr; }\n";
        $css .= "@media (min-width: 640px) {\n";
        $css .= "  .iw-article-listing--portrait:is(.iw-article-listing--cards, .iw-article-listing--grid) { grid-template-columns: repeat(2, minmax(0, 1fr)); }\n";
        $css .= "}\n";
        $css .= "@media (min-width: 768px) {\n";
        $css .= "  .iw-article-listing--portrait.iw-article-listing--grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }\n";
        $css .= "}\n";
        $css .= "@media (min-width: 1024px) {\n";
        $css .= "  .iw-article-listing--portrait.iw-article-listing--cards { grid-template-columns: repeat(3, minmax(0, 1fr)); }\n";
        $css .= "  .iw-article-listing--portrait.iw-article-listing--grid { grid-template-columns: repeat(4, minmax(0, 1fr)); }\n";
        $css .= "}\n";
        // A portrait image as wide as a phone is taller than the screen: on
        // one column it keeps its ratio at a narrower width, centred. The
        // radius moves with it since the link around it stays full width.
        $css .= "@media (max-width: 639.98px) {\n";
        $css .= "  .iw-article-listing--portrait:is(.iw-article-listing--cards, .iw-article-listing--grid) .iw-article-card__image > * {\n";
        $css .= "    max-width: var(--iw-article-portrait-image-max-width, 15rem);\n";
        $css .= "    margin-inline: auto;\n";
        $css .= "    border-radius: inherit;\n";
        $css .= "  }\n";
        $css .= "}\n";
        // A list has one card per row: a portrait thumbnail at the usual third
        // of the row would make each row taller than a screen, so it narrows.
        $css .= ".iw-article-listing--portrait.iw-article-listing--list .iw-article-card--horizontal .iw-article-card__image {\n";
        $css .= "  width: var(--iw-article-list-portrait-image-width, clamp(6rem, 20%, 11rem));\n";
        $css .= "}\n";

        $css .= ".iw-article-listing__empty {\n";
        $css .= "  text-align: center;\n";
        $css .= "  padding: 3rem 0;\n";
        $css .= "  color: var(--color-surface-muted, var(--color-secondary-500));\n";
        $css .= "}\n\n";

        return $css;
    }

    /**
     * Resolve a color value that may be a ref: reference.
     *
     * If the value starts with "ref:", parses the color name (a role OR a slug)
     * and optional shade level, generates (or retrieves from cache) the OKLCH
     * palette for that color, and returns the corresponding hex value. A ref
     * without a shade (e.g. "ref:primary") resolves to the base color.
     *
     * Returns the value unchanged if it is not a ref.
     * Returns #000000 as a safe CSS fallback for invalid/unresolvable refs.
     *
     * A `gradient:` reference resolves to the gradient's solid fallback: a
     * slot that can only take a color still gets the one standing in for the
     * gradient. An unknown gradient resolves to transparent.
     *
     * @param string $value The color value (hex, transparent, rgba, ref:... or gradient:...)
     *
     * @return string The resolved hex color or the original value
     */
    private function resolveColorValue(string $value): string
    {
        $gradientSlug = GradientSet::parseRef($value);
        if (null !== $gradientSlug || str_starts_with($value, GradientSet::REF_PREFIX)) {
            return null !== $gradientSlug ? $this->gradientFallback($gradientSlug) : 'transparent';
        }

        $parsed = ColorSet::parseRef($value);
        if (null === $parsed) {
            return $value;
        }

        if (null === $this->colorSet) {
            return '#000000';
        }

        $baseHex = $this->colorSet->baseHexFor($parsed['name']);
        if (null === $baseHex || !$this->isHexColor($baseHex)) {
            return '#000000';
        }

        if (null === $parsed['shade']) {
            return $baseHex;
        }

        if (!ColorShades::isValid($parsed['shade'])) {
            return '#000000';
        }

        return $this->paletteFor($baseHex)[$parsed['shade']] ?? '#000000';
    }

    /**
     * Get the solid fallback of a gradient, cached per compile() call.
     *
     * @param string $slug The gradient slug
     *
     * @return string The fallback color, `transparent` when the theme has no such gradient
     */
    private function gradientFallback(string $slug): string
    {
        if (isset($this->gradientFallbacks[$slug])) {
            return $this->gradientFallbacks[$slug];
        }

        $gradient = $this->gradientSet?->get($slug);

        return $this->gradientFallbacks[$slug] = null !== $gradient
            ? $this->gradientRenderer()->fallback($gradient)
            : 'transparent';
    }

    /**
     * Resolve a value for a slot that can paint a gradient.
     *
     * A color comes back as the color and no image. A gradient comes back as
     * its variable for the image, and its fallback for the color painted
     * under it, but only when the gradient is opaque: under a translucent
     * one the fallback would show through, so the color is transparent. An
     * unknown gradient paints nothing.
     *
     * @param string $value The stored value (hex, ref:..., gradient:...)
     *
     * @return array{color: string, image: string|null} The CSS color, and the CSS image when there is one
     */
    private function resolvePaint(string $value): array
    {
        if (!str_starts_with($value, GradientSet::REF_PREFIX)) {
            return ['color' => $this->resolveColorValue($value), 'image' => null];
        }

        $slug = GradientSet::parseRef($value);
        $gradient = null !== $slug ? $this->gradientSet?->get($slug) : null;
        if (null === $gradient) {
            return ['color' => 'transparent', 'image' => null];
        }

        return [
            'color' => $this->gradientRenderer()->isOpaque($gradient) ? "var(--gradient-{$slug}-fallback)" : 'transparent',
            'image' => "var(--gradient-{$slug})",
        ];
    }

    /**
     * Draw a gradient border on an element, as a ring on its ::after.
     *
     * `border-image` drops the border-radius, and painting the gradient on the
     * border box under an opaque padding box needs an opaque inside, which an
     * outlined button does not have. The ring is a layer covering the
     * element, as thick as the border, whose middle a mask cuts out.
     *
     * It is drawn inside the box: the element gives up its real border and
     * the ring takes its place, so the size does not move and an element
     * clipping its overflow (a card rounding its picture, a button sliding
     * its background) does not clip the ring away.
     *
     * @param string $selector The element
     * @param string $paint    What the ring is painted with (a gradient, or a color for a hover state)
     * @param string $widths   The ring thickness, as a padding value (one to four lengths)
     *
     * @return string The ::after rule
     */
    private static function gradientRingRule(string $selector, string $paint, string $widths): string
    {
        return "{$selector}::after {\n"
            . "  content: \"\";\n"
            . "  position: absolute;\n"
            . "  inset: 0;\n"
            . "  z-index: 1;\n"
            . "  pointer-events: none;\n"
            . "  border-radius: inherit;\n"
            . "  padding: {$widths};\n"
            . "  background: {$paint};\n"
            . "  -webkit-mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);\n"
            . "  -webkit-mask-composite: xor;\n"
            . "  mask: linear-gradient(#000 0 0) content-box, linear-gradient(#000 0 0);\n"
            . "  mask-composite: exclude;\n"
            . "}\n";
    }

    /**
     * Paint the headings of a variant with its gradient title color.
     *
     * The clip is inherited by everything inside a heading, so what keeps a
     * color of its own there gets its fill back: the words highlighted or
     * colored in the title editor (unless they carry a gradient themselves),
     * the titles of the cards when the variant names a color for them, and
     * the titles on the accent surface, which owns its text.
     *
     * @param string $index             The variant slug
     * @param bool   $highlightGradient Whether the highlight is a gradient too
     * @param bool   $cardTitleSet      Whether the cards name their own title color
     *
     * @return string The rules
     */
    private function variantTitleGradient(string $index, bool $highlightGradient, bool $cardTitleSet): string
    {
        $scope = ".iw-variant--{$index}";
        $headings = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];
        $within = static fn (string $prefix, string $suffix = ''): string => implode(', ', array_map(
            static fn (string $heading): string => "{$prefix} {$heading}{$suffix}",
            $headings,
        ));

        $css = self::textGradientRule($within($scope), 'var(--iw-variant-title-color-image)');

        $ownColors = [$within($scope, ' [class*="iw-text--"]:not([class*="iw-text--gradient-"])')];
        if (!$highlightGradient) {
            $ownColors[] = $within($scope, ' .iw-highlight');
        }
        if ($cardTitleSet) {
            $ownColors[] = $within("{$scope} .iw-surface--card") . ", {$scope} .iw-surface--card .iw-card__title";
        }
        $ownColors[] = $within("{$scope} .iw-surface--accent") . ", {$scope} .iw-surface--accent .iw-card__title";
        $css .= implode(",\n", $ownColors) . " {\n  background-image: none;\n  -webkit-text-fill-color: currentColor;\n}\n";

        return $css;
    }

    /**
     * Paint the text of an element with a gradient.
     *
     * The gradient is clipped to the glyphs, which are made transparent to let
     * it through. `color` is left alone and keeps the fallback: screen readers,
     * copy and paste and browsers without background-clip read it, and the
     * underline is drawn with it rather than vanishing with the transparent
     * fill. In forced-colors mode and in print the clip is undone, or the
     * text would disappear.
     *
     * @param string $selector The text element
     * @param string $image    The CSS image
     *
     * @return string The rules
     */
    private static function textGradientRule(string $selector, string $image): string
    {
        return "{$selector} {\n"
            . "  background-image: {$image};\n"
            . "  -webkit-background-clip: text;\n"
            . "  background-clip: text;\n"
            . "  -webkit-text-fill-color: transparent;\n"
            . "  text-decoration-color: currentColor;\n"
            . "}\n"
            . "@media (forced-colors: active), print {\n"
            . "  {$selector} { background-image: none; -webkit-text-fill-color: currentColor; }\n"
            . "}\n";
    }

    /**
     * A stored value as the paint of a ring or a layer: the gradient, or the color.
     *
     * @param string $value The stored value
     *
     * @return string The CSS paint
     */
    private function ringPaint(string $value): string
    {
        $paint = $this->resolvePaint(trim($value));

        return $paint['image'] ?? $paint['color'];
    }

    /**
     * The image of a stored value, when it points at a known gradient.
     *
     * @param mixed $value The stored value
     *
     * @return string|null The CSS image, or null for a color or an empty value
     */
    private function paintImage(mixed $value): ?string
    {
        return \is_string($value) ? $this->resolvePaint(trim($value))['image'] : null;
    }

    /**
     * A stored value written for the `background` shorthand.
     *
     * A component painting itself with `background: var(--x)` takes a gradient
     * and its color in one value, the color as the last layer: no second
     * variable, no change to its stylesheet.
     *
     * @param string $value The stored value
     *
     * @return string The CSS value, `<image>, <color>` for a gradient
     */
    private function paintShorthand(string $value): string
    {
        $paint = $this->resolvePaint(trim($value));

        return null !== $paint['image'] ? "{$paint['image']}, {$paint['color']}" : $paint['color'];
    }

    /**
     * Build the renderer that writes gradients with this compile's palette.
     *
     * Stops resolve like any color field. A stop pointing at a gradient is
     * refused, a gradient cannot nest another one.
     *
     * @return GradientRenderer The renderer
     */
    private function gradientRenderer(): GradientRenderer
    {
        return new GradientRenderer(
            fn (string $value): ?string => str_starts_with($value, GradientSet::REF_PREFIX)
                ? null
                : $this->resolveColorValue($value),
        );
    }

    /**
     * Generate the custom properties of the theme's gradients.
     *
     * Two per gradient: `--gradient-<slug>` holds the image (overlay first),
     * `--gradient-<slug>-fallback` the solid color painted under it and used
     * wherever a gradient cannot be. A theme without gradients emits nothing,
     * so its stylesheet stays byte for byte what it was.
     *
     * @return string CSS variable declarations
     */
    private function generateGradientVariables(): string
    {
        if (null === $this->gradientSet || $this->gradientSet->isEmpty()) {
            return '';
        }

        $renderer = $this->gradientRenderer();
        $css = "  /* Gradients */\n";
        foreach ($this->gradientSet->all() as $gradient) {
            $slug = $gradient->getSlug();
            $css .= "  --gradient-{$slug}: {$renderer->image($gradient)};\n";
            $css .= "  --gradient-{$slug}-fallback: {$this->gradientFallback($slug)};\n";
        }

        return $css . "\n";
    }

    /**
     * Get the OKLCH palette for a base hex value, cached per compile() call.
     *
     * @param string $hex The base hex color
     *
     * @return array<int, string> Shade level => hex
     */
    private function paletteFor(string $hex): array
    {
        return $this->resolvedPalettes[$hex] ??= $this->paletteGenerator->generatePalette($hex);
    }

    /**
     * Check whether a value is a valid 3/6/8-digit hex color.
     *
     * @param string $value The value to test
     *
     * @return bool True if the value is a hex color
     */
    private function isHexColor(string $value): bool
    {
        return 1 === preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value);
    }

    /**
     * Generate the semantic "surface" tokens shared by every transverse
     * component (filter sidebar, pagination, breadcrumb, badges, generic cards).
     *
     * Each value comes from the Components > Surfaces admin config when set,
     * otherwise it is derived from the theme's background/text so neutral panels
     * stay readable on light AND dark themes out of the box — no per-theme
     * configuration required. Components reference these as the *default* behind
     * their own `--iw-*` override variables, so everything remains restylable.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string CSS variable declarations
     */
    private function generateSurfaceVariables(array $tokens): string
    {
        // Derived defaults: mix the page background toward the text colour. This
        // works in both directions — a light theme yields a slightly darker
        // panel, a dark theme a slightly lighter one — keeping contrast with the
        // text whatever the theme's overall lightness.
        $surface = $this->surfaceValue(
            $tokens['components_surfaceBg'] ?? '',
            'color-mix(in srgb, var(--color-background), var(--color-text) 6%)',
        );
        // A panel given a gradient keeps a color for everything mixed from
        // it, and publishes the image beside it for the panels to paint.
        $surfaceImage = $this->paintImage($tokens['components_surfaceBg'] ?? '');
        if (null !== $surfaceImage) {
            $surface = $this->resolvePaint(trim((string) $tokens['components_surfaceBg']))['color'];
        }
        $foreground = $this->surfaceValue(
            $tokens['components_surfaceText'] ?? '',
            'var(--color-text)',
        );
        $muted = $this->surfaceValue(
            $tokens['components_surfaceMuted'] ?? '',
            'color-mix(in srgb, var(--color-text) 60%, var(--color-background))',
        );
        $border = $this->surfaceValue(
            $tokens['components_surfaceBorder'] ?? '',
            'var(--color-border, color-mix(in srgb, var(--color-text) 18%, var(--color-background)))',
        );
        $accent = $this->surfaceValue(
            $tokens['components_surfaceAccent'] ?? '',
            'var(--color-primary)',
        );
        // Text drawn on top of the accent (e.g. the sidebar "Apply" button).
        // White suits most brand colours; overridable for light accents.
        $onAccent = $this->surfaceValue(
            $tokens['components_surfaceOnAccent'] ?? '',
            '#ffffff',
        );

        $css = "  /* Semantic surfaces (transverse components) */\n";
        $css .= "  --color-surface: {$surface};\n";
        if (null !== $surfaceImage) {
            $css .= "  --color-surface-image: {$surfaceImage};\n";
        }
        $css .= "  --color-surface-foreground: {$foreground};\n";
        $css .= "  --color-surface-muted: {$muted};\n";
        $css .= "  --color-surface-border: {$border};\n";
        // The border color always has a value, the auto one included, so it
        // cannot tell a panel whether to draw a border. This width can: it
        // only exists once a color is set, and panels default to none.
        if ('' !== trim((string) ($tokens['components_surfaceBorder'] ?? ''))) {
            $css .= "  --iw-surface-border-width: 1px;\n";
        }
        $css .= "  --color-surface-accent: {$accent};\n";
        $css .= "  --color-surface-on-accent: {$onAccent};\n";

        return $css . "\n";
    }

    /**
     * Per-component selector => [config key => surface token] map driving the
     * Components-tab per-component colour overrides.
     */
    private const COMPONENT_SURFACE_OVERRIDES = [
        // The sidebar colors are shared with the table of contents: both are
        // article side panels and wear the same skin (one admin section).
        //
        // The toggle opening the panel on a small screen is rendered by the
        // page, outside the panel it opens, so scoping to the panel alone left
        // it painted by the global surfaces while the panel followed the
        // setting - a difference nobody sees until they look at a phone.
        '.iw-article-filters, .iw-article-filters__toggle, .iw-toc' => [
            'components_sidebarBg' => '--color-surface',
            'components_sidebarText' => '--color-surface-foreground',
            'components_sidebarMuted' => '--color-surface-muted',
            'components_sidebarBorder' => '--color-surface-border',
            'components_sidebarAccent' => '--color-surface-accent',
        ],
        '.iw-pagination' => [
            'components_paginationBg' => '--iw-pagination-item-bg',
            'components_paginationText' => '--color-surface-muted',
            'components_paginationBorder' => '--iw-pagination-item-border',
            'components_paginationAccent' => '--color-surface-accent',
            'components_paginationOnAccent' => '--color-surface-on-accent',
        ],
        '.iw-breadcrumbs' => [
            'components_breadcrumbText' => '--color-surface-muted',
            'components_breadcrumbCurrent' => '--color-surface-foreground',
            'components_breadcrumbAccent' => '--color-surface-accent',
        ],
    ];

    /**
     * Surface tokens of COMPONENT_SURFACE_OVERRIDES that a gradient can paint.
     *
     * @var list<string>
     */
    private const GRADIENT_SURFACE_TOKENS = ['--color-surface', '--iw-pagination-item-bg'];

    /**
     * Settings of COMPONENT_OWN_COLOR_VARIABLES that a gradient can paint.
     *
     * @var list<string>
     */
    private const GRADIENT_OWN_COLOR_KEYS = ['components_tagBg', 'components_tagHoverBg', 'components_badgeBg'];

    /**
     * Components whose colours are written as their own variables rather than
     * as surface tokens: selector => [config key => variables].
     *
     * A surface token is the right tool for a component built of many parts
     * (a panel with headings, fields and buttons follows five tokens). A pill
     * has three colours of its own, and routing them through the surfaces cost
     * more than it saved: the component reads `var(--iw-tag-text, <surface>)`,
     * so anything setting `--iw-tag-text` - the light tones of a dark hero,
     * for one - silently outranked the setting, a fallback never being reached
     * once the variable it backs is defined.
     *
     * Written through `:where()`, which carries no specificity: the declaration
     * still lands on the element, so it beats a value inherited from a wrapper
     * (the dark hero again), while a class placed on the pill itself - a colour
     * variant, a card badge - keeps the upper hand.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const COMPONENT_OWN_COLOR_VARIABLES = [
        '.iw-tag' => [
            'components_tagBg' => ['--iw-tag-bg'],
            'components_tagText' => ['--iw-tag-text'],
            'components_tagBorder' => ['--iw-tag-border'],
            'components_tagHoverBg' => ['--iw-tag-hover-bg'],
            'components_tagHoverText' => ['--iw-tag-hover-text'],
            'components_tagHoverBorder' => ['--iw-tag-hover-border'],
        ],
        '.iw-category-badge' => [
            'components_badgeBg' => ['--iw-category-badge-bg'],
            'components_badgeText' => ['--iw-category-badge-text'],
        ],
    ];

    /**
     * Settings that fall back to another setting when left empty.
     *
     * The badge of a category and the pill of a tag are two shapes of the same
     * idea - a word a piece of content is filed under - so a theme that styles
     * its tags gets matching badges without setting them twice. Setting a badge
     * field parts the two.
     *
     * The tag hover text also lands here: it replaced an "Accent" field that
     * drove the whole hover state without its name saying so, and reading the
     * old key keeps a theme saved before the rename looking the same.
     *
     * @var array<string, string>
     */
    private const SETTING_FALLBACKS = [
        'components_badgeBg' => 'components_tagBg',
        'components_badgeText' => 'components_tagText',
        'components_badgeRadius' => 'components_tagRadius',
        'components_badgeFontSize' => 'components_tagFontSize',
        'components_badgePadding' => 'components_tagPadding',
        'components_badgeGap' => 'components_tagGap',
        'components_tagHoverText' => 'components_tagAccent',
    ];

    /**
     * Per-component spacing: selector => [config key => variables].
     *
     * The values come from the same picker the blocks use, so a theme saying
     * "gap-6" means the same distance in a block and in a component.
     *
     * A variable may carry a ratio: a tag is padded three times wider than it
     * is tall, a pagination item one and a half. One setting drives both axes
     * and keeps that proportion, because a pill padded evenly stops being a
     * pill - the shape is part of what the component is, not a detail the
     * setting should flatten.
     *
     * @var array<string, array<string, list<string|array{0: string, 1: float}>>>
     */
    private const COMPONENT_SPACING = [
        '.iw-article-filters, .iw-article-filters__toggle, .iw-toc' => [
            'components_sidebarPadding' => [
                '--iw-article-filters-padding',
                '--iw-article-filters-drawer-padding',
                '--iw-toc-padding',
            ],
            'components_sidebarGap' => [
                '--iw-article-filters-group-gap',
                '--iw-toc-gap',
            ],
        ],
        '.iw-tag, .iw-tags' => [
            'components_tagPadding' => [['--iw-tag-padding', 3.0]],
            'components_tagGap' => ['--iw-tags-gap'],
        ],
        '.iw-category-badge, .iw-categories' => [
            'components_badgePadding' => [['--iw-category-badge-padding', 3.0]],
            'components_badgeGap' => ['--iw-categories-gap'],
        ],
        '.iw-pagination' => [
            'components_paginationPadding' => [['--iw-pagination-item-padding', 1.5]],
            'components_paginationGap' => ['--iw-pagination-gap'],
        ],
        '.iw-breadcrumbs' => [
            'components_breadcrumbGap' => ['--iw-breadcrumbs-gap'],
        ],
    ];

    /**
     * Per-component text size: selector => [config key => variables].
     *
     * @var array<string, array<string, list<string>>>
     */
    private const COMPONENT_TEXT_SIZE = [
        '.iw-article-filters, .iw-article-filters__toggle, .iw-toc' => [
            'components_sidebarFontSize' => ['--iw-article-filters-font-size', '--iw-toc-font-size'],
        ],
        '.iw-tag' => ['components_tagFontSize' => ['--iw-tag-font-size']],
        '.iw-category-badge' => ['components_badgeFontSize' => ['--iw-category-badge-font-size']],
        '.iw-breadcrumbs' => ['components_breadcrumbFontSize' => ['--iw-breadcrumbs-font-size']],
    ];

    /**
     * The shadow scale, shared by everything that casts one.
     *
     * The steps are the ones the card hover already offered, so a theme saying
     * "md" means the same depth wherever it says it. The menu keeps a scale of
     * its own for now, named subtle and strong, which predates this one.
     *
     * @var array<string, string>
     */
    private const SHADOWS = [
        'none' => 'none',
        'sm' => '0 1px 3px 0 rgb(0 0 0 / 0.08)',
        'md' => '0 4px 12px -2px rgb(0 0 0 / 0.12)',
        'lg' => '0 12px 28px -6px rgb(0 0 0 / 0.18)',
        // `xl` was offered by the hover field and defined nowhere, so picking it
        // emitted no shadow at all.
        'xl' => '0 20px 40px -8px rgb(0 0 0 / 0.22)',
    ];

    /**
     * One of those shadows, drawn in the card shadow colour.
     *
     * The colour belongs to cards alone, so it is added here rather than in the
     * table: that table also answers to the back-to-top button, the gallery
     * navigation, the article filters, the table of contents, the pagination
     * and the tags. Colouring it at the source tinted all of them from a card
     * setting - and the pagination of an article list, or a tag inside an
     * article card, sits inside a block, so the variant value really did reach
     * them.
     *
     * The chain ends on the black that used to be written alone, so a theme
     * setting no colour keeps exactly the shadow it had.
     *
     * @param string $key A key of SHADOWS
     *
     * @return string The shadow, with its colour behind the card variables
     */
    private static function cardShadow(string $key): string
    {
        $shadow = self::SHADOWS[$key] ?? 'none';

        if ('none' === $shadow) {
            return $shadow;
        }

        return (string) preg_replace(
            '/rgb\(0 0 0 \/ ([\d.]+)\)/',
            'var(--iw-card-shadow-color, var(--iw-variant-card-shadow-color, rgb(0 0 0 / $1)))',
            $shadow,
        );
    }

    /**
     * Per-component shadow: selector => [config key => variables].
     *
     * Same shape as the radius map, and the same reason for being apart from
     * the surfaces: a shadow is not a colour a component falls back to, it is a
     * variable of its own. Panels list the shadow of their drawer and of the
     * button opening it, which are the two things that float.
     */
    private const COMPONENT_SHADOW = [
        '.iw-article-filters, .iw-article-filters__toggle, .iw-toc' => [
            // What floats casts a shadow: the two drawers, and the edge button
            // of the table of contents. The filters toggle sits in the flow of
            // the page and draws none, which is why it is absent here.
            'components_sidebarShadow' => [
                '--iw-article-filters-shadow',
                '--iw-article-filters-drawer-shadow',
                '--iw-toc-shadow',
                '--iw-toc-drawer-shadow',
                '--iw-toc-toggle-shadow',
            ],
        ],
        '.iw-pagination' => ['components_paginationShadow' => ['--iw-pagination-item-shadow']],
        '.iw-tag' => ['components_tagShadow' => ['--iw-tag-shadow']],
    ];

    /**
     * Per-component corner radius: selector => [config key => variables].
     *
     * A radius is not a surface, so it cannot ride the same map: the component
     * reads it from a variable of its own rather than from a token every one of
     * its rules falls back to. The shape of a thing is still part of how it
     * looks, and leaving it out would have made these components settable in
     * colour and fixed in form.
     *
     * A selector may drive more than one variable: the filters panel and the
     * table of contents share one setting, as they already share their colours.
     */
    private const COMPONENT_RADIUS = [
        '.iw-pagination' => ['components_paginationRadius' => ['--iw-pagination-item-radius']],
        '.iw-tag' => ['components_tagRadius' => ['--iw-tag-radius']],
        '.iw-category-badge' => ['components_badgeRadius' => ['--iw-category-badge-radius']],
        '.iw-article-filters, .iw-article-filters__toggle, .iw-toc' => [
            // The panels and the buttons opening them, which are containers.
            // Not the fields inside the filter form: a select is not a panel,
            // and a panel rounded to 16px does not make a select that should
            // be. Those keep the radius of the theme.
            'components_sidebarRadius' => [
                '--iw-article-filters-radius',
                '--iw-article-filters-toggle-radius',
                '--iw-toc-radius',
                '--iw-toc-toggle-radius',
            ],
        ],
    ];

    /**
     * The per-component surface overrides, for the test that checks the
     * stylesheet reads what these write.
     *
     * @return array<string, array<string, string>>
     */
    public static function componentSurfaceOverrides(): array
    {
        return self::COMPONENT_SURFACE_OVERRIDES;
    }

    /**
     * The per-component own colour variables, same purpose.
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function componentOwnColorVariables(): array
    {
        return self::COMPONENT_OWN_COLOR_VARIABLES;
    }

    /**
     * The settings falling back to another setting, for the tests reading the
     * chain rather than restating it.
     *
     * @return array<string, string>
     */
    public static function settingFallbacks(): array
    {
        return self::SETTING_FALLBACKS;
    }

    /**
     * The per-component shadow map, same purpose.
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function componentShadow(): array
    {
        return self::COMPONENT_SHADOW;
    }

    /**
     * The per-component radius map, same purpose.
     *
     * @return array<string, array<string, list<string>>>
     */
    public static function componentRadius(): array
    {
        return self::COMPONENT_RADIUS;
    }

    /**
     * Generate per-component surface overrides. Each configured override
     * redefines the relevant `--color-surface*` token *scoped to that
     * component's root selector*. Because every transverse component reads
     * `var(--iw-*, var(--color-surface-*))`, redefining the token locally
     * restyles the whole component without mapping each individual variable.
     * Unset overrides emit nothing — the component keeps inheriting the global
     * surface tokens.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentSurfaceOverrides(array $tokens): string
    {
        $css = $this->generateComponentRadii($tokens)
            . $this->generateComponentShadows($tokens)
            . $this->generateComponentSpacing($tokens)
            . $this->generateComponentTextSizes($tokens)
            . $this->generateComponentOwnColors($tokens)
            . $this->generateHoverFadeLayers($tokens);
        foreach (self::COMPONENT_SURFACE_OVERRIDES as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $token) {
                $value = $this->settingValue($tokens, $key);
                if ('' === $value || 'none' === $value) {
                    continue;
                }
                if (!\in_array($token, self::GRADIENT_SURFACE_TOKENS, true)) {
                    $declarations .= "  {$token}: " . $this->resolveColorValue($value) . ";\n";
                    continue;
                }
                // A panel set to a color under a site-wide gradient surface
                // has to say `none`, or the gradient reaches it through the
                // cascade and covers its color.
                $paint = $this->resolvePaint($value);
                $declarations .= "  {$token}: {$paint['color']};\n";
                if (null !== $paint['image'] || ('--color-surface' === $token && null !== $this->paintImage($tokens['components_surfaceBg'] ?? ''))) {
                    $declarations .= "  {$token}-image: " . ($paint['image'] ?? 'none') . ";\n";
                }
            }
            if ('.iw-pagination' === $selector && str_contains($declarations, '--iw-pagination-item-border:')) {
                $declarations .= "  --iw-pagination-item-border-width: 1px;\n";
            }
            // A border color set on a component draws its panel border, see
            // generateSurfaceVariables().
            if (str_contains($declarations, '--color-surface-border:')) {
                $declarations .= "  --iw-surface-border-width: 1px;\n";
            }

            if ('' !== $declarations) {
                $css .= "{$selector} {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Components whose hover background can be a gradient, and how they paint.
     *
     * selector => [rest setting, hover setting, rest background, hover
     * background, transition, whether the stylesheet already positions it].
     * The backgrounds are the shorthand values each component paints with,
     * fallbacks included, so the layer shows exactly what the hover showed.
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: string, 4: string, 5: bool}>
     */
    private const HOVER_FADE_LAYERS = [
        '.iw-tag' => [
            'components_tagBg',
            'components_tagHoverBg',
            'var(--iw-tag-bg-image, none), var(--iw-tag-bg, transparent)',
            'var(--iw-tag-hover-bg-image, none), var(--iw-tag-hover-bg, color-mix(in srgb, var(--iw-tag-hover-text, var(--color-surface-accent)) 12%, var(--iw-tag-bg, transparent)))',
            '0.2s ease',
            false,
        ],
        '.iw-back-to-top' => [
            'components_backToTopBg',
            'components_backToTopHoverBg',
            'var(--iw-back-to-top-bg-image, none), var(--iw-back-to-top-bg, var(--color-surface-accent))',
            'var(--iw-back-to-top-hover-bg-image, none), var(--iw-back-to-top-hover-bg, var(--color-surface-accent))',
            'var(--iw-back-to-top-transition, 0.25s ease)',
            true,
        ],
        '.iw-gallery-nav' => [
            'components_controlsOnMediaBg',
            'components_controlsOnMediaBgHover',
            'var(--_bg)',
            'var(--_bg-hover)',
            '0.2s ease',
            false,
        ],
    ];

    /**
     * Fade the hover background of a component in on a layer.
     *
     * A background-image cannot be transitioned, so a gradient at rest or on
     * hover would swap at once where a color fades. Where one is involved,
     * the hover background is painted on a ::before layer whose opacity
     * moves, and the component keeps its resting background under it.
     * Nothing is written for a component painted with colors.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateHoverFadeLayers(array $tokens): string
    {
        $css = '';
        foreach (self::HOVER_FADE_LAYERS as $selector => [$restKey, $hoverKey, $rest, $hover, $transition, $positioned]) {
            if (null === $this->paintImage($this->settingValue($tokens, $restKey))
                && null === $this->paintImage($this->settingValue($tokens, $hoverKey))) {
                continue;
            }

            $css .= "{$selector} {" . ($positioned ? '' : ' position: relative;') . " isolation: isolate; overflow: hidden; }\n";
            $css .= "{$selector}::before { content: \"\"; position: absolute; inset: 0; z-index: -1; pointer-events: none;\n";
            $css .= "  border-radius: inherit; background: {$hover}; opacity: 0; transition: opacity {$transition}; }\n";
            $css .= "{$selector}:hover { background: {$rest}; }\n";
            $css .= "{$selector}:hover::before { opacity: 1; }\n\n";
        }

        return $css;
    }

    /**
     * Read a component setting, following the fallback chain when it is empty.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     * @param string               $key    Config key
     *
     * @return string The configured value, or '' when nothing is set
     */
    private function settingValue(array $tokens, string $key): string
    {
        $seen = [];
        while (true) {
            $value = trim((string) ($tokens[$key] ?? ''));
            if ('' !== $value) {
                return $value;
            }

            $fallback = self::SETTING_FALLBACKS[$key] ?? null;
            // A cycle in the map would otherwise spin forever.
            if (null === $fallback || isset($seen[$fallback])) {
                return '';
            }

            $seen[$key] = true;
            $key = $fallback;
        }
    }

    /**
     * Generate the rules writing a component's own colour variables.
     *
     * Emitted through `:where()` so the declaration carries no specificity of
     * its own - see COMPONENT_OWN_COLOR_VARIABLES for why that matters.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentOwnColors(array $tokens): string
    {
        $css = '';
        foreach (self::COMPONENT_OWN_COLOR_VARIABLES as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $variables) {
                $value = $this->settingValue($tokens, $key);
                if ('' === $value || 'none' === $value) {
                    continue;
                }

                $paint = \in_array($key, self::GRADIENT_OWN_COLOR_KEYS, true)
                    ? $this->resolvePaint($value)
                    : ['color' => $this->resolveColorValue($value), 'image' => null];
                foreach ($variables as $variable) {
                    $declarations .= "  {$variable}: {$paint['color']};\n";
                    if (null !== $paint['image']) {
                        $declarations .= "  {$variable}-image: {$paint['image']};\n";
                    }
                }
            }
            if ('' !== $declarations) {
                $css .= ":where({$selector}) {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Generate the per-component corner radius rules.
     *
     * Same shape as the surface overrides and the same rule: an unset value
     * emits nothing, so a component keeps the radius its stylesheet draws.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentRadii(array $tokens): string
    {
        $css = '';
        foreach (self::COMPONENT_RADIUS as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $variables) {
                $value = $this->settingValue($tokens, $key);
                if ('' === $value) {
                    continue;
                }

                $radius = str_starts_with($value, 'rounded-') ? $this->resolveRadius($value) : $value;
                foreach ($variables as $variable) {
                    $declarations .= "  {$variable}: {$radius};\n";
                }
            }
            if ('' !== $declarations) {
                $css .= "{$selector} {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Generate the per-component shadow rules.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentShadows(array $tokens): string
    {
        $css = '';
        foreach (self::COMPONENT_SHADOW as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $variables) {
                $step = $this->settingValue($tokens, $key);
                if ('' === $step || !isset(self::SHADOWS[$step])) {
                    continue;
                }

                foreach ($variables as $variable) {
                    $declarations .= "  {$variable}: " . self::SHADOWS[$step] . ";\n";
                }
            }
            if ('' !== $declarations) {
                $css .= "{$selector} {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Generate the per-component spacing rules.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentSpacing(array $tokens): string
    {
        $css = '';
        foreach (self::COMPONENT_SPACING as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $variables) {
                $stored = $this->settingValue($tokens, $key);
                if ('' === $stored) {
                    continue;
                }

                $length = self::spacingToLength($stored);
                foreach ($variables as $variable) {
                    if (\is_array($variable)) {
                        [$name, $ratio] = $variable;
                        $declarations .= "  {$name}: {$length} calc({$length} * {$ratio});\n";

                        continue;
                    }

                    $declarations .= "  {$variable}: {$length};\n";
                }
            }
            if ('' !== $declarations) {
                $css .= "{$selector} {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Generate the per-component text size rules.
     *
     * @param array<string, mixed> $tokens Flat theme token map
     *
     * @return string Scoped CSS rules (outside :root)
     */
    private function generateComponentTextSizes(array $tokens): string
    {
        $css = '';
        foreach (self::COMPONENT_TEXT_SIZE as $selector => $map) {
            $declarations = '';
            foreach ($map as $key => $variables) {
                $size = $this->settingValue($tokens, $key);
                if ('' === $size) {
                    continue;
                }

                foreach ($variables as $variable) {
                    $declarations .= "  {$variable}: {$size};\n";
                }
            }
            if ('' !== $declarations) {
                $css .= "{$selector} {\n{$declarations}}\n\n";
            }
        }

        return $css;
    }

    /**
     * Resolve a surface colour config value, falling back to a derived default
     * when empty or "none".
     *
     * @param mixed  $value   Raw config value (may be a ref:, a colour, or empty)
     * @param string $default CSS expression used when no value is configured
     */
    private function surfaceValue(mixed $value, string $default): string
    {
        $value = trim((string) $value);
        if ('' === $value || 'none' === $value) {
            return $default;
        }

        return $this->resolveColorValue($value);
    }

    /**
     * Generate CSS custom properties for the base color tokens.
     *
     * For each palette color, emits the stable `--color-<role>` alias (when the
     * color is a base role) AND the human-facing `--color-<slug>`. Brand colors
     * (no role) emit their slug only. Palette values are the source of truth and
     * are emitted verbatim; the semantic text assignments (text/link/linkHover)
     * may be ref: values and are resolved.
     *
     * @return string CSS variable declarations
     */
    private function generateColorVariables(): string
    {
        if (null === $this->colorSet) {
            return '';
        }

        $css = "  /* Colors */\n";

        foreach ($this->colorSet->getColors() as $color) {
            $value = $color['value'];
            $role = $color['role'];
            $slug = $color['slug'];

            if (null !== $role) {
                $css .= "  --color-{$role}: {$value};\n";
            }
            if ($slug !== $role) {
                $css .= "  --color-{$slug}: {$value};\n";
            }
        }

        $semantic = $this->colorSet->getTextColors();
        foreach ($semantic as $key => $value) {
            $css .= "  --color-{$key}: " . $this->resolveColorValue($value) . ";\n";
        }

        // The border colour is read in about two dozen places - the rules of an
        // accordion, the separators of a list, the outline of a form field - and
        // each of them used to fall back to a grey written into the stylesheet,
        // which no theme could change and which stayed light on a dark theme.
        // It is emitted whether or not it was set, the unset value being mixed
        // from the text and the background the way the surfaces already are, so
        // it follows the theme in both directions.
        if (!isset($semantic['border'])) {
            $css .= '  --color-border: color-mix(in srgb, var(--color-text) 18%, var(--color-background));' . "\n";
        }

        return $css . "\n";
    }

    /**
     * Generate text color utility classes from the theme palette.
     *
     * One class per palette color and per shade, emitted under both the role
     * alias and the slug, mirroring generatePaletteVariables(). Editors pick a
     * color by NAME in the title editor, so what ends up stored in the content
     * is the role (`primary`), never a hex value: recoloring the theme
     * recolors every title that already uses it, with no content migration.
     *
     * The rules reference the palette variables rather than repeating the hex,
     * so there is a single source of truth for a given shade.
     *
     * @return string CSS class declarations (e.g. `.iw-text--primary-500 { ... }`)
     */
    /**
     * Generate one text class per gradient, for the title editor.
     *
     * The editor stores the gradient by name, `[[gradient-<slug>:word]]`, which
     * the renderer turns into `.iw-text--gradient-<slug>`: renaming nothing in
     * the content, a gradient changed in the admin changes every title using it.
     *
     * @return string CSS rules, empty without gradients
     */
    private function generateTextGradientClasses(): string
    {
        if (null === $this->gradientSet || $this->gradientSet->isEmpty()) {
            return '';
        }

        $css = "/* Gradient text classes (title editor) */\n";
        foreach ($this->gradientSet->all() as $gradient) {
            $slug = $gradient->getSlug();
            $css .= ".iw-text--gradient-{$slug} {\n  color: var(--gradient-{$slug}-fallback);\n}\n";
            $css .= self::textGradientRule(".iw-text--gradient-{$slug}", "var(--gradient-{$slug})");
        }

        return $css . "\n";
    }

    /**
     * Generate the utility classes the rich-text editor applies.
     *
     * The editor offers a size and a capitals toggle. Both travel as classes
     * rather than as inline styles, for the same reason the colours do: a size
     * written into the content freezes a number there, and stops following the
     * theme the day the typography changes.
     *
     * Sizes point at the scale variables the typography section emits, so the
     * three the editor offers are the three the theme already defines.
     *
     * @return string CSS class declarations
     */
    private function generateRichTextClasses(): string
    {
        $css = "/* Rich-text editor utility classes */\n";

        foreach (['sm', 'lg', 'xl'] as $size) {
            $css .= ".iw-size--{$size} {\n";
            $css .= "  font-size: var(--font-size-{$size});\n";
            $css .= "}\n";
        }

        // Capitals as a transform, never as changed characters: the wording is
        // kept, the editor can take it off, and a screen reader still reads a
        // word rather than spelling out an acronym.
        $css .= ".iw-uppercase {\n";
        $css .= "  text-transform: uppercase;\n";
        $css .= "}\n";

        return $css . "\n";
    }

    private function generateTextColorClasses(): string
    {
        if (null === $this->colorSet) {
            return '';
        }

        $css = "/* Text color utility classes */\n";

        // A base color and its role can carry the same name; emit each name
        // once so the same rule is not repeated.
        $emitted = [];

        foreach ($this->colorSet->getColors() as $color) {
            $value = $color['value'];
            if (!$this->isHexColor($value)) {
                continue;
            }

            $shades = array_keys($this->paletteFor($value));

            foreach ([$color['role'], $color['slug']] as $name) {
                if (null === $name || isset($emitted[$name])) {
                    continue;
                }
                $emitted[$name] = true;

                $css .= ".iw-text--{$name} {\n";
                $css .= "  color: var(--color-{$name});\n";
                $css .= "}\n";

                foreach ($shades as $shade) {
                    $css .= ".iw-text--{$name}-{$shade} {\n";
                    $css .= "  color: var(--color-{$name}-{$shade});\n";
                    $css .= "}\n";
                }
            }
        }

        return [] === $emitted ? '' : $css . "\n";
    }

    /**
     * Generate utility classes for the colours Tailwind cannot know about.
     *
     * Tailwind reads its palette when the assets are built, from the `@theme`
     * block of `tailwind-theme-bridge.css`, which names the ten base roles and
     * nothing else. A colour added in the admin only exists in the stylesheet
     * compiled here, served long after the utilities were generated, so
     * `bg-<slug>` was never produced - and failed silently, since an unknown
     * utility class is not an error anywhere.
     *
     * The classes are emitted here instead, for the colours the bridge cannot
     * cover: the brand colours, and the roles renamed in the admin, whose slug
     * is just as unknown to Tailwind as a brand colour's. A role still wearing
     * its own name is skipped, the bridge already declares it.
     *
     * They read the variable rather than the hex, so what they paint follows
     * the theme through the same cascade as everything else. What they cannot
     * offer is what Tailwind builds around a utility: `hover:`, breakpoints,
     * the `/50` opacity modifier. Those are written `hover:bg-(--color-marine)`
     * instead, which needs no class and no build.
     *
     * @return string CSS class declarations (e.g. `.bg-marine { ... }`)
     */
    private function generateCustomColorUtilities(): string
    {
        if (null === $this->colorSet) {
            return '';
        }

        $css = "/* Utility classes for colors named outside the base roles */\n";
        $emitted = [];

        foreach ($this->colorSet->getColors() as $color) {
            $slug = $color['slug'];

            if (ColorRoles::isRole($slug) || isset($emitted[$slug])) {
                continue;
            }
            $emitted[$slug] = true;

            $names = [$slug];

            // A `ref:` colour borrows another one's value and carries no shades
            // of its own, so it gets the plain class and nothing more.
            if ($this->isHexColor($color['value'])) {
                foreach (array_keys($this->paletteFor($color['value'])) as $shade) {
                    $names[] = $slug . '-' . $shade;
                }
            }

            foreach ($names as $name) {
                foreach (self::COLOR_UTILITY_PROPERTIES as $prefix => $property) {
                    $css .= ".{$prefix}-{$name} {\n";
                    $css .= "  {$property}: var(--color-{$name});\n";
                    $css .= "}\n";
                }
            }
        }

        return [] === $emitted ? '' : $css . "\n";
    }

    /**
     * Generate CSS custom properties for OKLCH color palettes.
     *
     * For every palette color, generates 11 shades (50→950) using the OKLCH
     * color space and emits them under BOTH the role alias (when present) and
     * the slug, e.g. `--color-primary-500` and `--color-marine-500`.
     *
     * @return string CSS variable declarations (e.g. --color-primary-50: #eff6ff;)
     */
    private function generatePaletteVariables(): string
    {
        if (null === $this->colorSet) {
            return '';
        }

        $css = "  /* Color palettes (OKLCH) */\n";
        $hasAny = false;

        foreach ($this->colorSet->getColors() as $color) {
            $value = $color['value'];
            if (!$this->isHexColor($value)) {
                continue;
            }

            $role = $color['role'];
            $slug = $color['slug'];

            foreach ($this->paletteFor($value) as $shade => $shadeHex) {
                if (null !== $role) {
                    $css .= "  --color-{$role}-{$shade}: {$shadeHex};\n";
                }
                if ($slug !== $role) {
                    $css .= "  --color-{$slug}-{$shade}: {$shadeHex};\n";
                }
            }
            $hasAny = true;
        }

        if (!$hasAny) {
            return '';
        }

        return $css . "\n";
    }

    /**
     * Default values for each typography assignment element.
     *
     * Used as fallback when assignment data is missing for an element.
     */
    private const TYPO_DEFAULTS = [
        'h1' => ['family' => 'heading', 'weight' => '700', 'size' => 2.5, 'style' => 'normal', 'lineHeight' => '1.2'],
        'h2' => ['family' => 'heading', 'weight' => '600', 'size' => 2, 'style' => 'normal', 'lineHeight' => '1.25'],
        'h3' => ['family' => 'heading', 'weight' => '600', 'size' => 1.5, 'style' => 'normal', 'lineHeight' => '1.3'],
        'h4' => ['family' => 'heading', 'weight' => '600', 'size' => 1.25, 'style' => 'normal', 'lineHeight' => '1.35'],
        'h5' => ['family' => 'heading', 'weight' => '500', 'size' => 1.125, 'style' => 'normal', 'lineHeight' => '1.4'],
        'h6' => ['family' => 'heading', 'weight' => '500', 'size' => 1, 'style' => 'normal', 'lineHeight' => '1.4'],
        'body' => ['family' => 'body', 'weight' => '400', 'size' => 1, 'style' => 'normal', 'lineHeight' => '1.5'],
        'link' => ['family' => 'body', 'weight' => '500', 'size' => 1, 'style' => 'normal', 'lineHeight' => '1.5'],
    ];

    /**
     * Elements whose font size is emitted as a fluid `clamp()`.
     *
     * Only headings: they are the ones editors push to display sizes, and the
     * only ones that overflow a phone viewport. Body and link sizes stay
     * literal — `--font-size-base` is the reference every rem is measured
     * against, so making it viewport-dependent would move the whole page.
     */
    private const FLUID_ELEMENTS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'];

    /**
     * Largest heading size (rem) considered safe on a small screen.
     *
     * At or below this, the configured size is emitted as-is: themes with a
     * sober typographic scale keep byte-for-byte the CSS they had before.
     */
    private const FLUID_COMFORT_REM = 2.0;

    /**
     * Share of the excess above FLUID_COMFORT_REM kept on the smallest screen.
     *
     * A 6rem heading therefore lands at 2 + (6 - 2) * 0.35 = 3.4rem on a phone:
     * still a display size, but one that fits.
     */
    private const FLUID_COMPRESSION = 0.35;

    /**
     * Viewport (rem) at which the minimum size is reached — 320px.
     */
    private const FLUID_MIN_VIEWPORT_REM = 20.0;

    /**
     * Viewport (rem) at which the configured size is reached — 1280px.
     */
    private const FLUID_MAX_VIEWPORT_REM = 80.0;

    /**
     * Generate CSS custom properties for typography tokens.
     *
     * Generates:
     * - Font family variables (--font-family-heading, --font-family-body, --font-family-accent)
     * - Per-element assignment variables (--font-h1-family, --font-h1-weight, --font-size-h1, etc.)
     * - Base values derived from body assignment (--font-size-base, --line-height-base)
     * - Scale variables (--font-size-xs, --font-size-sm, etc.)
     *
     * @param array<string, mixed> $typography Typography token values
     *
     * @return string CSS variable declarations
     */
    private function generateTypographyVariables(array $typography): string
    {
        $css = "  /* Typography — Font families */\n";

        // Font family variables
        $families = $typography['families'] ?? [];
        foreach ($families as $family) {
            $role = $family['role'] ?? 'body';
            $name = $family['name'] ?? 'sans-serif';
            $fallback = $family['fallback'] ?? 'sans-serif';
            $css .= "  --font-family-{$role}: '{$name}', {$fallback};\n";
        }

        // Assignment variables per element
        $assignments = $typography['assignments'] ?? [];
        $css .= "\n  /* Typography — Assignments */\n";

        foreach (self::TYPO_DEFAULTS as $element => $defaults) {
            $props = array_merge($defaults, $assignments[$element] ?? []);
            $familyRole = $props['family'];
            $weight = $props['weight'];
            $size = $this->normalizeFontSize($props['size']);
            if (\in_array($element, self::FLUID_ELEMENTS, true)) {
                $size = $this->fluidFontSize($size);
            }
            $style = $props['style'];
            $lineHeight = $props['lineHeight'];

            $css .= "  --font-{$element}-family: var(--font-family-{$familyRole});\n";
            $css .= "  --font-{$element}-weight: {$weight};\n";
            $css .= "  --font-size-{$element}: {$size};\n";
            $css .= "  --font-{$element}-style: {$style};\n";
            $css .= "  --line-height-{$element}: {$lineHeight};\n";
        }

        // Base values derived from body assignment (backwards compatible)
        $bodyProps = array_merge(self::TYPO_DEFAULTS['body'], $assignments['body'] ?? []);
        $baseFontSize = $this->normalizeFontSize($bodyProps['size'] ?? $typography['baseFontSize'] ?? '16px');
        $baseLineHeight = $bodyProps['lineHeight'] ?? $typography['baseLineHeight'] ?? '1.5';
        $css .= "\n  /* Typography — Base values */\n";
        $css .= "  --font-size-base: {$baseFontSize};\n";
        $css .= "  --line-height-base: {$baseLineHeight};\n";

        // Scale
        $scale = $typography['scale'] ?? [];
        if (!empty($scale)) {
            $css .= "\n  /* Typography — Scale */\n";
            foreach ($scale as $key => $value) {
                // Skip 'base' — already generated in "Base values" section above
                if ('base' === $key) {
                    continue;
                }
                $css .= "  --font-size-{$key}: {$value};\n";
            }
        }

        return $css . "\n";
    }

    /**
     * Normalize a font size value to include the "rem" unit.
     *
     * Handles both legacy string values (e.g. "2.5rem") and numeric values
     * from the number form field (e.g. 2.5 or "2.5").
     *
     * @param string|int|float $value Raw font size value
     *
     * @return string Normalized value with CSS unit (e.g. "2.5rem")
     */
    private function normalizeFontSize(string|int|float $value): string
    {
        $stringValue = (string) $value;

        // Already has a CSS unit (rem, px, em, etc.) — return as-is
        if (preg_match('/[a-z%]+$/i', $stringValue)) {
            return $stringValue;
        }

        // Pure numeric value — append "rem"
        return $stringValue . 'rem';
    }

    /**
     * Turn a heading size into a viewport-aware `clamp()`.
     *
     * The admin exposes a single size per heading level, which used to be
     * emitted verbatim: an `h1` set to 6rem stayed 96px on a phone, overflowed
     * the viewport and dragged the whole page into horizontal scrolling.
     *
     * The value the editor typed is kept as the *maximum*, reached at
     * FLUID_MAX_VIEWPORT_REM and above — large screens render exactly what was
     * configured. Below that the size scales down linearly to a floor that only
     * compresses what exceeds FLUID_COMFORT_REM, so a restrained scale is left
     * untouched while a display size is brought back into a phone.
     *
     * The middle term is `intercept + slope * 100vw`. The intercept is
     * mathematically always positive here (it would take max > 4 * min, which
     * the floor formula cannot produce), so the expression never needs a
     * leading negative operand.
     *
     * @param string $size Normalized size, e.g. "6rem" or "96px"
     *
     * @return string A `clamp()` expression, or the input unchanged when it is
     *                already small enough or expressed in a unit that cannot be
     *                converted to rem (em, %, ch, …)
     */
    private function fluidFontSize(string $size): string
    {
        $max = $this->toRem($size);

        if (null === $max || $max <= self::FLUID_COMFORT_REM) {
            return $size;
        }

        $min = self::FLUID_COMFORT_REM + ($max - self::FLUID_COMFORT_REM) * self::FLUID_COMPRESSION;
        $slope = ($max - $min) / (self::FLUID_MAX_VIEWPORT_REM - self::FLUID_MIN_VIEWPORT_REM);
        $intercept = $min - $slope * self::FLUID_MIN_VIEWPORT_REM;

        return \sprintf(
            'clamp(%srem, %srem + %svw, %srem)',
            $this->formatCssNumber($min),
            $this->formatCssNumber($intercept),
            $this->formatCssNumber($slope * 100),
            $this->formatCssNumber($max)
        );
    }

    /**
     * Convert a CSS length to rem, assuming the standard 16px root size.
     *
     * @param string $value Normalized length, e.g. "2.5rem" or "40px"
     *
     * @return float|null The value in rem, or null when the unit is relative to
     *                    something the compiler cannot know (em, %, ch, vw, …)
     */
    private function toRem(string $value): ?float
    {
        if (!preg_match('/^\s*(-?\d*\.?\d+)\s*(rem|px)\s*$/i', $value, $matches)) {
            return null;
        }

        $number = (float) $matches[1];

        return 'px' === strtolower($matches[2]) ? $number / 16 : $number;
    }

    /**
     * Format a float for CSS output — three decimals, no trailing zeros.
     *
     * @param float $value The number to format
     *
     * @return string CSS-ready number, e.g. "3.4" or "4.333"
     */
    private function formatCssNumber(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 3, '.', ''), '0'), '.');

        return '' === $formatted || '-' === $formatted ? '0' : $formatted;
    }

    /**
     * Generate CSS custom properties for border tokens.
     *
     * Emits the three radius variables introduced in 3.0.0:
     *   - --border-paragraphRadius (prose / text wrappers)
     *   - --border-cardRadius (cards / visual items — formerly --border-radius)
     *   - --border-imageRadius (images, falls back to cardRadius)
     * plus --border-radius kept as a deprecated alias of --border-cardRadius
     * (still consumed by buttons, forms, menus, etc.).
     *
     * The legacy `radius` token key is read as a fallback for `cardRadius`
     * so themes saved before the 3.0.0 split keep compiling correctly.
     *
     * @param array<string, mixed> $borders Border token values
     *
     * @return string CSS variable declarations
     */
    private function generateBorderVariables(array $borders): string
    {
        $css = "  /* Borders */\n";

        // Radius family — handled explicitly (legacy fallback + deprecated alias)
        $cardRadius = $borders['cardRadius'] ?? $borders['radius'] ?? null;
        $radiusVars = [
            'paragraphRadius' => $borders['paragraphRadius'] ?? null,
            'cardRadius' => $cardRadius,
            'imageRadius' => $borders['imageRadius'] ?? null,
        ];

        foreach ($radiusVars as $key => $value) {
            if (null !== $value && '' !== $value) {
                $resolved = $this->resolveRadiusToken($value);
                $css .= "  --border-{$key}: {$resolved};\n";
            }
        }

        // Deprecated alias kept for buttons/forms/menus — mirrors cardRadius
        if (null !== $cardRadius && '' !== $cardRadius) {
            $css .= "  --border-radius: {$this->resolveRadiusToken($cardRadius)}; /* deprecated alias of --border-cardRadius */\n";
        }

        // Any other border tokens are emitted generically
        foreach ($borders as $key => $value) {
            if (in_array($key, ['radius', 'cardRadius', 'paragraphRadius', 'imageRadius'], true)) {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $subKey => $subValue) {
                    $css .= "  --border-{$key}-{$subKey}: {$this->resolveRadiusToken($subValue)};\n";
                }
            } else {
                $css .= "  --border-{$key}: {$this->resolveRadiusToken($value)};\n";
            }
        }

        // Alias for app.css compatibility (img global rule uses --radius-img)
        $css .= "  --radius-img: var(--border-imageRadius, var(--border-cardRadius));\n";

        return $css . "\n";
    }

    /**
     * Generate CSS custom properties for the site-wide block defaults.
     *
     * These are the theme-level defaults shared by every block that are not
     * tied to a single component (components own their tab). Currently:
     *   - --iw-blocks-gap: gap between the two content zones of split blocks
     *     (text + images, form + widget, map + info, text + key figures).
     *     Halved
     *     below the `md` breakpoint by the rules in `assets/styles/app.css`.
     *   - --iw-blocks-title-gap: space between a block's titles group and its
     *     content, consumed by `.iw-block__titles`.
     *   - --iw-blocks-image-gap: spacing between the images of an image grid
     *     (mosaic, gallery grid / masonry / slider), overridable per block.
     *   - --iw-blocks-component-gap: spacing inside the component grids that
     *     are not article cards (accordion, documents, linked pages,
     *     testimonials, key figures).
     *   - --iw-blocks-max-width: maximum width of a block's content, so a
     *     short paragraph does not stretch across the whole container.
     *     `none` (the default) keeps the previous full-width behavior.
     *
     * @param array<string, mixed> $defaults Site-wide default token values
     *
     * @return string CSS variable declarations
     */
    private function generateBlockDefaultVariables(array $defaults): string
    {
        // Stored as spacing steps since the gaps moved to the spacing picker.
        // A theme saved before that still holds a length, which spacingToLength
        // passes through untouched.
        $gap = self::spacingToLength((string) ($defaults['blockGap'] ?? 'gap-6'));
        $titleGap = self::spacingToLength((string) ($defaults['titleGap'] ?? 'gap-6'));
        $imageGap = self::spacingToLength((string) ($defaults['imageGap'] ?? 'gap-6'));
        $componentGap = self::spacingToLength((string) ($defaults['componentGap'] ?? 'gap-6'));
        $maxWidth = self::MAX_WIDTH_MAP[(string) ($defaults['blockMaxWidth'] ?? 'none')] ?? 'none';

        // Space between a surface and what sits on it. The paragraph defaults
        // are what this compiler used to write in by hand, so a theme that
        // never opens the new fields renders exactly as before.
        $contentPadX = self::spacingToLength((string) ($defaults['contentPaddingX'] ?? 'px-6'));
        $contentPadY = self::spacingToLength((string) ($defaults['contentPaddingY'] ?? 'py-6'));
        $paragraphPadX = self::spacingToLength((string) ($defaults['paragraphPaddingX'] ?? 'px-6'));
        $paragraphPadY = self::spacingToLength((string) ($defaults['paragraphPaddingY'] ?? 'py-4'));

        $css = "  /* Block defaults (site-wide) */\n";
        $css .= "  --iw-blocks-gap: {$gap};\n";
        $css .= "  --iw-blocks-title-gap: {$titleGap};\n";
        $css .= "  --iw-blocks-image-gap: {$imageGap};\n";
        $css .= "  --iw-blocks-component-gap: {$componentGap};\n";
        $css .= "  --iw-blocks-max-width: {$maxWidth};\n";
        $css .= "  --iw-surface-content-padding-x: {$contentPadX};\n";
        $css .= "  --iw-surface-content-padding-y: {$contentPadY};\n";
        $css .= "  --iw-surface-paragraph-padding-x: {$paragraphPadX};\n";
        $css .= "  --iw-surface-paragraph-padding-y: {$paragraphPadY};\n";

        return $css . "\n";
    }

    /**
     * Generate the theme-default radius utility classes.
     *
     * Twig block templates emit these classes when the editor leaves a radius
     * field empty ("theme default"): the element then follows the theme
     * borders config and updates automatically when the theme changes.
     *
     * @return string CSS class declarations
     */
    /**
     * Emit the rules of one button under the given selector.
     *
     * The selector is a parameter because the same button is emitted under
     * several: its own slug, `.iw-button--variant` for the first button of the
     * theme, and `.iw-variant--<name> .iw-button--variant` for every block
     * variant pointing at it. The variant name stays the slug either way, since
     * it keys the @keyframes emitted earlier.
     *
     * @param string               $selector The CSS selector to emit under
     * @param string               $variant  The button slug, keying its keyframes
     * @param array<string, mixed> $props    The button definition
     * @param string               $paddingX Global horizontal padding fallback
     * @param string               $paddingY Global vertical padding fallback
     *
     * @return string The CSS rules
     */
    private function generateOneButtonClass(
        string $selector,
        string $variant,
        array $props,
        string $paddingX,
        string $paddingY,
    ): string {
        $border = $this->resolveButtonBorder($props);

        $duration = ButtonEffectCatalog::resolveDuration((string) ($props['hoverDuration'] ?? ButtonEffectCatalog::DEFAULT_DURATION));
        $easing = ButtonEffectCatalog::resolveEasing((string) ($props['hoverEasing'] ?? ButtonEffectCatalog::DEFAULT_EASING));
        $bgEffectKey = $this->buttonBgEffect($props);
        $hasBgEffect = ButtonEffectCatalog::isActiveBgEffect($bgEffectKey) || \in_array($bgEffectKey, self::BG_LAYER_EFFECTS, true);

        $css = "{$selector} {\n";
        if (isset($props['bg'])) {
            $bgPaint = $this->resolvePaint(trim((string) $props['bg']));
            $css .= "  background-color: {$bgPaint['color']};\n";
            if (null !== $bgPaint['image']) {
                $css .= "  background-image: {$bgPaint['image']};\n";
            }
        }
        if (isset($props['text'])) {
            $css .= "  color: {$this->resolveColorValue((string) $props['text'])};\n";
        }
        if (isset($props['radius'])) {
            $css .= "  border-radius: {$this->resolveRadius((string) $props['radius'])};\n";
        }
        $css .= $border['css'];
        $labelGradient = $this->buttonLabelGradient($selector, $props);
        $css .= '  padding: ' . self::buttonPadding($border['widths'], $paddingX, $paddingY) . ";\n";
        $css .= $this->generateButtonStyleExtras($props);
        $css .= "  cursor: pointer;\n";
        $css .= "  display: inline-block;\n";
        $css .= "  text-decoration: none;\n";
        if ($hasBgEffect && 'pulse-bg' !== $bgEffectKey) {
            // Required for the ::before overlay (slide / gradient) to be
            // confined to the button and stack below the text.
            $css .= "  position: relative;\n";
            $css .= "  overflow: hidden;\n";
            $css .= "  isolation: isolate;\n";
        } elseif (null !== $border['ring']) {
            // Anchors the ring of a gradient border.
            $css .= "  position: relative;\n";
        }
        $css .= '  transition: ' . ButtonEffectCatalog::buildTransition($duration, $easing) . ";\n";
        $css .= "}\n";

        // Overlay pseudo-element for slide-* / gradient-shift effects, and for
        // the fade a gradient background needs (see buttonBgEffect()).
        $css .= $this->generateButtonBgEffectBefore($selector, $variant, $bgEffectKey, $duration, $easing);

        $css .= $labelGradient;

        // Gradient border, drawn as a ring
        if (null !== $border['ring']) {
            $ringWidths = implode(' ', $border['widths']);
            $css .= self::gradientRingRule($selector, $border['ring']['rest'], $ringWidths);
            if (null !== $border['ring']['hover']) {
                $css .= "{$selector}:hover::after {\n  background: {$border['ring']['hover']};\n}\n";
            }
        }

        // Hover state
        $css .= $this->generateButtonHoverRules($selector, $variant, $props, $bgEffectKey);

        return $css . $this->generateBareIconColors($selector, $props);
    }

    /**
     * Label weights a button style may set, stored value => CSS value.
     */
    private const BUTTON_FONT_WEIGHTS = ['normal' => '400', 'medium' => '500', 'semibold' => '600', 'bold' => '700'];

    /**
     * Label cases a button style may set.
     */
    private const BUTTON_TEXT_TRANSFORMS = ['none', 'uppercase'];

    /**
     * The optional settings of a button style: accent, resting shadow, label
     * weight and case.
     *
     * Each is written only when set, so a style that never opens them compiles
     * as before and keeps inheriting its weight and case from the context.
     *
     * The accent is a hook for projects rather than something the bundle
     * paints: set on the class, `var(--iw-button-accent)` in one project rule
     * takes the right colour on every style that defines one.
     *
     * @param array<string, mixed> $props The button definition
     *
     * @return string CSS declarations
     */
    private function generateButtonStyleExtras(array $props): string
    {
        $css = '';

        $accent = isset($props['accent']) ? (string) $props['accent'] : '';
        if ('' !== $accent && 'none' !== $accent) {
            $css .= "  --iw-button-accent: {$this->resolveColorValue($accent)};\n";
        }

        $shadow = ButtonEffectCatalog::resolveRestShadow((string) ($props['shadow'] ?? ''));
        if (null !== $shadow) {
            $css .= "  box-shadow: {$shadow};\n";
        }

        $weight = self::BUTTON_FONT_WEIGHTS[(string) ($props['fontWeight'] ?? '')] ?? null;
        if (null !== $weight) {
            $css .= "  font-weight: {$weight};\n";
        }

        $transform = (string) ($props['textTransform'] ?? '');
        if (\in_array($transform, self::BUTTON_TEXT_TRANSFORMS, true)) {
            $css .= "  text-transform: {$transform};\n";
        }

        return $css;
    }

    /**
     * The sides a button border can be drawn on, per `borderSides` value.
     *
     * A bottom rule is the common case (tabs, underlined links, profile
     * entries), the others come for free with it.
     */
    private const BUTTON_BORDER_SIDES = [
        'all' => ['top', 'right', 'bottom', 'left'],
        'top' => ['top'],
        'right' => ['right'],
        'bottom' => ['bottom'],
        'left' => ['left'],
        'x' => ['right', 'left'],
        'y' => ['top', 'bottom'],
    ];

    /**
     * The border of a button, and how wide it is on each side.
     *
     * The widths are returned apart from the declaration because the padding
     * gives them back (see buttonPadding): a border drawn inside the padding
     * keeps every style the same size, outlined or not.
     *
     * A border on some sides only is written as longhands with a zero width
     * elsewhere, never as `border: none` plus one side: the hover rule only
     * changes `border-color`, which then recolours the drawn sides alone.
     *
     * A gradient border, at rest or on hover, is drawn as a ring instead (see
     * gradientRingRule()): the declaration drops the real border, the widths
     * still come back for the padding, and `ring` carries what to paint.
     * Where no pseudo-element can be drawn (the native file button), pass
     * `$ring = false` and the gradient falls back to its color.
     *
     * @param array<string, mixed> $props The button definition
     * @param bool                 $ring  Whether a gradient border may become a ring
     *
     * @return array{css: string, widths: array{top: string, right: string, bottom: string, left: string}, ring: array{rest: string, hover: string|null}|null}
     */
    private function resolveButtonBorder(array $props, bool $ring = true): array
    {
        $none = ['top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0'];

        $color = isset($props['border']) ? (string) $props['border'] : '';
        if ('' === $color || 'none' === $color) {
            return ['css' => "  border: none;\n", 'widths' => $none, 'ring' => null];
        }

        $width = self::buttonBorderWidth($props['borderWidth'] ?? null);
        $style = isset($props['borderStyle']) ? (string) $props['borderStyle'] : 'solid';
        $sides = self::BUTTON_BORDER_SIDES[(string) ($props['borderSides'] ?? 'all')] ?? self::BUTTON_BORDER_SIDES['all'];

        $hoverBorder = isset($props['hoverBorder']) && 'none' !== $props['hoverBorder'] ? (string) $props['hoverBorder'] : '';
        if ($ring && (null !== $this->paintImage($color) || null !== $this->paintImage($hoverBorder))) {
            $widths = $none;
            foreach ($sides as $side) {
                $widths[$side] = $width;
            }

            // The line style has no ring to apply to: a gradient border is solid.
            return [
                'css' => "  border: none;\n",
                'widths' => $widths,
                'ring' => [
                    'rest' => $this->ringPaint($color),
                    'hover' => '' !== $hoverBorder ? $this->ringPaint($hoverBorder) : null,
                ],
            ];
        }

        $color = $this->resolveColorValue($color);

        if (4 === \count($sides)) {
            return [
                'css' => "  border: {$width} {$style} {$color};\n",
                'widths' => ['top' => $width, 'right' => $width, 'bottom' => $width, 'left' => $width],
                'ring' => null,
            ];
        }

        $widths = $none;
        foreach ($sides as $side) {
            $widths[$side] = $width;
        }

        return [
            'css' => "  border-style: {$style};\n"
                . "  border-color: {$color};\n"
                . '  border-width: ' . implode(' ', $widths) . ";\n",
            'widths' => $widths,
            'ring' => null,
        ];
    }

    /**
     * A stored border width as a CSS length.
     *
     * The form stores `2px`, but a bare number is read as pixels rather than
     * dropped: the padding subtracts this value, and a unitless length would
     * turn the whole `calc()` invalid.
     *
     * @param mixed $stored The stored width, `1px` when missing
     *
     * @return string The CSS length
     */
    private static function buttonBorderWidth(mixed $stored): string
    {
        $width = null === $stored || '' === $stored ? '1px' : trim((string) $stored);

        return 1 === preg_match('/^\d+(\.\d+)?$/', $width) ? $width . 'px' : $width;
    }

    /**
     * The padding of a button, less its border on each side.
     *
     * A border adds to the size of the box. Two styles side by side, one
     * filled and one outlined, would otherwise differ by twice the border
     * width. Taking it off the padding makes the padding setting the actual
     * size of every button, and leaves the label where a borderless button
     * has it. `max()` stops a thick border from turning a small padding
     * negative, which the browser would drop.
     *
     * @param array{top: string, right: string, bottom: string, left: string} $widths   Border width per side
     * @param string                                                            $paddingX Global horizontal padding fallback
     * @param string                                                            $paddingY Global vertical padding fallback
     *
     * @return string The padding value
     */
    private static function buttonPadding(array $widths, string $paddingX, string $paddingY): string
    {
        $side = static function (string $axis, string $fallback, string $width): string {
            $base = "var(--iw-button-padding-{$axis}, {$fallback})";

            return 0.0 === (float) $width ? $base : "max(0px, calc({$base} - {$width}))";
        };

        $top = $side('y', $paddingY, $widths['top']);
        $right = $side('x', $paddingX, $widths['right']);
        $bottom = $side('y', $paddingY, $widths['bottom']);
        $left = $side('x', $paddingX, $widths['left']);

        return $top === $bottom && $right === $left ? "{$top} {$right}" : "{$top} {$right} {$bottom} {$left}";
    }

    /**
     * The colour of a button shown as its pictogram alone.
     *
     * Bare, the pictogram is the button: no background, no border (see
     * `.iw-button--icon-only` in the stylesheet). It takes the colour that
     * makes the button recognisable, the background of a filled button or the
     * border of an outlined one, the text colour otherwise.
     *
     * On hover it follows the hover background, then the hover border. A hover
     * background equal to the resting text colour is an inverted button (a
     * pink button turning white with pink text): that colour is what surrounds
     * the button, and a pictogram painted with it would vanish. It is skipped,
     * and a style with nothing else to show keeps its resting colour. A style
     * that only has a text colour follows its hover text.
     *
     * @param string               $selector The selector of the button
     * @param array<string, mixed> $props    The button definition
     *
     * @return string The CSS rules
     */
    private function generateBareIconColors(string $selector, array $props): string
    {
        $color = function (string $key) use ($props): ?string {
            $value = isset($props[$key]) ? (string) $props[$key] : '';

            return '' === $value || 'none' === $value || 'transparent' === $value ? null : $this->resolveColorValue($value);
        };

        $text = $color('text');
        $rest = $color('bg') ?? $color('border');
        if (null === $rest) {
            $rest = $text;
            $hover = $color('hoverText');
        } else {
            $hover = null;
            foreach (['hoverBg', 'hoverBorder'] as $key) {
                $candidate = $color($key);
                if (null !== $candidate && 0 !== strcasecmp($candidate, (string) $text)) {
                    $hover = $candidate;
                    break;
                }
            }
        }
        if (null === $rest) {
            return '';
        }
        $hover ??= $rest;

        return "{$selector}.iw-button--icon-only { color: {$rest}; }\n"
            . "{$selector}.iw-button--icon-only:hover { color: {$hover}; }\n";
    }

    /**
     * Generate the theme-default padding utility classes.
     *
     * The counterpart of the radius utilities: a block that never chose a
     * padding renders `iw-padding--top` instead of a Tailwind class, and the
     * value comes from the theme. Changing the theme then moves every such
     * block at once, with no content to migrate.
     *
     * Tailwind spacing is a quarter of a rem per step, which is what turns the
     * stored class back into a length.
     *
     * @param array<string, mixed> $defaults Site-wide default token values
     *
     * @return string CSS class declarations
     */
    private function generatePaddingUtilityClasses(array $defaults): string
    {
        $edges = [
            'top' => ['padding-top', (string) ($defaults['blockPaddingTop'] ?? 'pt-5')],
            'bottom' => ['padding-bottom', (string) ($defaults['blockPaddingBottom'] ?? 'pb-5')],
            'lateral' => ['padding-inline', (string) ($defaults['blockPaddingLateral'] ?? 'px-5')],
        ];

        $css = "/* Theme-default padding utilities */\n";
        foreach ($edges as $name => [$property, $stored]) {
            $css .= ".iw-padding--{$name} { {$property}: " . self::spacingToLength($stored) . "; }\n";
        }

        return $css . "\n";
    }

    /**
     * Turn a stored Tailwind spacing class into a CSS length.
     *
     * `pt-5` is five quarters of a rem. A class with no numeric tail, or one
     * this method cannot read, falls back to the shipped default rather than to
     * zero: a padding that silently collapses is worse than one that is merely
     * not the one asked for.
     *
     * @param string $stored A Tailwind spacing class, e.g. "pt-5"
     *
     * @return string The CSS length, e.g. "1.25rem"
     */
    public static function spacingToLength(string $stored): string
    {
        // Already a length: a value typed by hand, or one stored before the
        // spacing picker replaced the dropdown here.
        if (1 === preg_match('/^-?[\d.]+(rem|px|em|%)$/', $stored)) {
            return $stored;
        }

        if (1 !== preg_match('/-(\d+)$/', $stored, $matches)) {
            return '1.25rem';
        }

        $steps = (int) $matches[1];

        return 0 === $steps ? '0' : rtrim(rtrim(number_format($steps * 0.25, 2, '.', ''), '0'), '.') . 'rem';
    }

    private function generateRadiusUtilityClasses(): string
    {
        $variants = [
            'paragraph' => 'var(--border-paragraphRadius, 0)',
            'card' => 'var(--border-cardRadius, 0)',
            'image' => 'var(--border-imageRadius, var(--border-cardRadius, 0))',
        ];

        $css = "/* Theme-default radius utilities */\n";
        foreach ($variants as $name => $value) {
            $css .= ".iw-radius--{$name} { border-radius: {$value}; }\n";
        }

        // Responsive sm: variants — templates prefix the radius class with
        // `sm:` when the block edges touch the viewport on mobile (same
        // convention as the Tailwind rounded-* classes they replace)
        $css .= "@media (min-width: 640px) {\n";
        foreach ($variants as $name => $value) {
            $css .= "  .sm\\:iw-radius--{$name} { border-radius: {$value}; }\n";
        }
        $css .= "}\n\n";

        return $css;
    }

    /**
     * Resolve a border token value to a CSS value.
     *
     * Tailwind rounded-* classes are converted to their CSS radius value,
     * any other value is passed through as-is.
     *
     * @param mixed $value The raw token value
     *
     * @return string The resolved CSS value
     */
    private function resolveRadiusToken(mixed $value): string
    {
        $stringValue = (string) $value;

        return str_starts_with($stringValue, 'rounded-') ? $this->resolveRadius($stringValue) : $stringValue;
    }

    /**
     * Mapping from internal camelCase prop names to the kebab-case suffix used
     * in the public `--iw-button-<variant>-<prop>` variables. Keeps emitted
     * variables aligned with the 3.0.0 kebab-case convention while preserving
     * the existing camelCase admin tokens.
     */
    private const BUTTON_PROP_VAR_SUFFIX = [
        'bg' => 'bg',
        'text' => 'text',
        'border' => 'border',
        'radius' => 'radius',
        'hoverBg' => 'hover-bg',
        'hoverText' => 'hover-text',
        'hoverBorder' => 'hover-border',
        'accent' => 'accent',
    ];

    /**
     * Generate CSS custom properties for button tokens.
     *
     * Emits one --iw-button-<variant>-<prop> entry per token plus the global
     * vars driven by tokens.buttonsGlobal: --iw-button-padding-x / -y,
     * --iw-button-icon-gap, and --iw-button-icon-default-size when a size is
     * picked. Border and hoverBorder are emitted as full
     * shorthands (width style color) so consumers can drop them straight into
     * a border declaration without producing invalid CSS.
     *
     * @param array<string, mixed> $buttons Button token values
     *
     * @return string CSS variable declarations
     */
    private function generateButtonVariables(array $buttons): string
    {
        $css = "  /* Buttons */\n";

        // Global button padding (shared across every button)
        $global = $this->buttonsGlobal;
        $paddingX = isset($global['paddingX']) ? (string) $global['paddingX'] : '1.5rem';
        $paddingY = isset($global['paddingY']) ? (string) $global['paddingY'] : '0.75rem';
        $css .= "  --iw-button-padding-x: {$paddingX};\n";
        $css .= "  --iw-button-padding-y: {$paddingY};\n";

        // Space between a button's pictogram and its label. A button can still
        // override it through its own Icon / text spacing field, whose classes
        // set the same variable closer to the element.
        $iconGap = self::spacingToLength((string) ($global['iconGap'] ?? 'gap-2'));
        $css .= "  --iw-button-icon-gap: {$iconGap};\n";

        // Pictogram size when a button keeps its own on "default". Left on
        // "auto", nothing is written and the size follows the label.
        $iconSize = (string) ($global['iconSize'] ?? '');
        if (ctype_digit($iconSize)) {
            $css .= "  --iw-button-icon-default-size: {$iconSize}px;\n";
        }

        foreach ($buttons as $props) {
            if (!is_array($props) || !isset($props['slug'])) {
                continue;
            }
            $variant = $props['slug'];

            // Border shorthand uses the button's own width/style settings
            $borderWidth = isset($props['borderWidth']) ? (string) $props['borderWidth'] : '1px';
            $borderStyle = isset($props['borderStyle']) ? (string) $props['borderStyle'] : 'solid';

            foreach ($props as $prop => $value) {
                // borderWidth and borderStyle are folded into the border shorthand below
                if ('borderWidth' === $prop || 'borderStyle' === $prop) {
                    continue;
                }
                // Hover effect axes are consumed by generateButtonClasses(), not exposed as vars
                if (in_array($prop, ['hoverShadow', 'hoverTransform', 'hoverOpacity', 'hoverDuration', 'hoverEasing'], true)) {
                    continue;
                }

                $suffix = self::BUTTON_PROP_VAR_SUFFIX[$prop] ?? null;
                if (null === $suffix) {
                    continue;
                }
                $image = null;
                // The accent is optional: a cleared field publishes nothing,
                // so a project rule can fall back with var(..., fallback).
                if ('accent' === $prop && \in_array($value, [null, '', 'none'], true)) {
                    continue;
                }

                if ('radius' === $prop) {
                    $value = $this->resolveRadius((string) $value);
                } elseif ('bg' === $prop || 'hoverBg' === $prop) {
                    $paint = $this->resolvePaint(trim((string) $value));
                    $value = $paint['color'];
                    $image = $paint['image'];
                } elseif ('border' === $prop || 'hoverBorder' === $prop) {
                    // Border vars must hold a full shorthand (width style color),
                    // otherwise consumers using `border: var(--iw-button-X-border, ...)`
                    // resolve to an invalid `border: <color>` declaration.
                    $value = ('none' === $value)
                        ? 'none'
                        : "{$borderWidth} {$borderStyle} " . $this->resolveColorValue((string) $value);
                } else {
                    $value = $this->resolveColorValue((string) $value);
                }
                $css .= "  --iw-button-{$variant}-{$suffix}: {$value};\n";
                if (null !== $image) {
                    $css .= "  --iw-button-{$variant}-{$suffix}-image: {$image};\n";
                }
            }
        }

        return $css . "\n";
    }

    /**
     * Mapping from internal camelCase menu color keys to the kebab-case
     * suffix used in the public `--iw-menu-<suffix>` variables. Keeps the
     * admin tokens stable (camelCase) while emitting variables that follow
     * the 3.0.0 kebab-case convention.
     */
    /**
     * The page starts with a hero that may sit under the bar (it carries
     * `data-iw-menu-overlay`) and the theme asks for a transparent bar. Read
     * with :has(), so the bar knows it before the first paint: a class set by
     * a script would arrive after it and make the page jump. A browser without
     * :has() keeps the bar opaque, which is always readable.
     */
    private const MENU_OVER_HERO_PAGE = ':root:has(.iw-menu--transparent):has(main [data-iw-menu-overlay])';

    /**
     * The bar is actually drawn transparent: over a hero, not scrolled past
     * it, and no panel open (a panel paints its own background under the bar,
     * the regular colors are the ones chosen against it).
     */
    private const MENU_OVER_HERO = self::MENU_OVER_HERO_PAGE . ':not(.iw-scroll-locked) .iw-menu--transparent:not(.iw-menu--scrolled)';

    /**
     * The page starts with a hero that may sit under the bar, whatever the
     * transparent mode: read when the theme makes the bar translucent.
     */
    private const MENU_TRANSLUCENT_OVER_HERO_PAGE = ':root:has(main [data-iw-menu-overlay])';

    /**
     * Footer color settings, keyed by their footerConfig.colors key, and the
     * suffix of the `--iw-footer-*` custom property each one publishes.
     */
    public const FOOTER_COLOR_VAR_SUFFIX = [
        'bg' => 'bg',
        'text' => 'text',
        'title' => 'title',
        'link' => 'link',
        'linkHover' => 'link-hover',
        'accent' => 'accent',
        'divider' => 'divider',
        'socialMedia' => 'social',
        'socialMediaHover' => 'social-hover',
    ];

    private const MENU_COLOR_VAR_SUFFIX = [
        'bg' => 'bg',
        'text' => 'text',
        'textHover' => 'text-hover',
        'textActive' => 'text-active',
        'chevron' => 'chevron-color',
        'secondChevron' => 'second-chevron-color',
        'thirdChevron' => 'third-chevron-color',
        'fourthChevron' => 'fourth-chevron-color',
        'secondBg' => 'second-bg',
        'secondText' => 'second-text',
        'secondTextHover' => 'second-text-hover',
        'thirdBg' => 'third-bg',
        'thirdText' => 'third-text',
        'thirdTextHover' => 'third-text-hover',
        'fourthBg' => 'fourth-bg',
        'fourthText' => 'fourth-text',
        'fourthTextHover' => 'fourth-text-hover',
        'divider' => 'divider',
        'burgerOpen' => 'burger-open',
        'burgerClose' => 'burger-close',
        'socialMedia' => 'social-media',
        'socialMediaHover' => 'social-media-hover',
        // Bottom rule of the bar itself — distinct from `divider`, which colors
        // the separators between menu levels inside the dropdowns and panels.
        'border' => 'border-color',
    ];

    /**
     * Bottom rule widths, keyed by the `borderWidth` menu setting.
     */
    private const MENU_BORDER_WIDTHS = [
        'none' => '0px',
        '1' => '1px',
        '2' => '2px',
        '3' => '3px',
    ];

    /**
     * Drop shadows, keyed by the `shadow` menu setting. Presets rather than free
     * values: the editor picks an intensity, the theme owns the rendering.
     */
    private const MENU_SHADOWS = [
        'none' => 'none',
        'subtle' => '0 1px 3px 0 rgb(0 0 0 / 0.08)',
        'strong' => '0 4px 16px -2px rgb(0 0 0 / 0.18)',
    ];

    /**
     * Backdrop filters, keyed by the `blur` menu setting. `none` is emitted as
     * such (not `blur(0)`) so the bar never creates a compositing layer when the
     * effect is off.
     */
    private const MENU_BACKDROPS = [
        'none' => 'none',
        'light' => 'blur(4px)',
        'medium' => 'blur(8px)',
        'strong' => 'blur(16px)',
    ];

    /**
     * Default menu logo heights, in pixels, used when the theme does not
     * configure them. These are the sizes the bar shipped with before
     * `logoHeightDesktop` / `logoHeightMobile` became configurable, so an
     * untouched theme keeps rendering exactly as it did.
     */
    /**
     * Bounds of the panel width of the burger, in pixels: the side panel, or
     * the links zone beside the picture of a full-screen panel.
     */
    private const PANEL_WIDTH_MIN = 200;
    private const PANEL_WIDTH_MAX = 960;

    /**
     * Container of the menu bar per breakpoint (min width in px => [max
     * width, inline padding]): Tailwind's `container` with the px-4 /
     * sm:px-6 / lg:px-8 of the bar. A full-screen burger panel repeats it to
     * line its content up with the logo.
     */
    private const MENU_PANEL_CONTAINER = [
        640 => ['40rem', '1.5rem'],
        768 => ['48rem', '1.5rem'],
        1024 => ['64rem', '2rem'],
        1280 => ['80rem', '2rem'],
        1536 => ['96rem', '2rem'],
    ];

    private const MENU_LOGO_HEIGHT_DESKTOP = 40;
    private const MENU_LOGO_HEIGHT_MOBILE = 32;

    /**
     * Default bar heights and logo spacing, in pixels: the h-16 / md:h-20 the
     * bar shipped with, so an untouched theme keeps its bar.
     */
    private const MENU_BAR_HEIGHT_DESKTOP = 80;

    /**
     * Widths under which navbar and mega menu switch to the burger, keyed by
     * the `collapseAt` menu setting. `auto` measures the bar instead.
     */
    private const MENU_COLLAPSE_WIDTHS = ['md' => 768, 'lg' => 1024, 'xl' => 1280];

    /**
     * Turn bringing a menu pictogram back to facing right, keyed by the way
     * it is drawn (`chevronIconDirection`).
     */
    private const MENU_CHEVRON_OFFSETS = ['right' => '0deg', 'down' => '-90deg', 'left' => '180deg', 'up' => '90deg'];
    private const MENU_BAR_HEIGHT_MOBILE = 64;
    private const MENU_LOGO_SPACING = 12;

    /**
     * Generate CSS custom properties for menu colors and bar chrome.
     *
     * Two families are emitted:
     * - the "colors" sub-object of menuConfig, mapped through
     *   {@see MENU_COLOR_VAR_SUFFIX};
     * - the bar chrome (background opacity, bottom rule width, drop shadow and
     *   backdrop blur), resolved from presets.
     *
     * The remaining keys (type, animation, childLevels, display options) are
     * configuration values consumed by Twig, not CSS.
     *
     * @param array<string, mixed> $menuConfig Menu configuration values
     *
     * @return string CSS variable declarations
     */
    private function generateMenuVariables(array $menuConfig): string
    {
        $css = "  /* Menu colors */\n";

        $colors = $menuConfig['colors'] ?? [];
        $resolvedBg = null;
        // Once one level paints a gradient, every level set publishes an
        // image, `none` for a color: the levels fall back on one another, and
        // a level set to a color must stop the image of the level above from
        // reaching it.
        $hasGradient = self::menuHasGradient($menuConfig);
        foreach ($colors as $key => $value) {
            if (is_array($value)) {
                continue;
            }
            $suffix = self::MENU_COLOR_VAR_SUFFIX[$key] ?? null;
            // An empty color is left out: `--x: ;` is a valid, empty value
            // that beats every var() fallback, and painted nothing, a social
            // icon with no color set vanished.
            if (null === $suffix || null === $value || '' === trim((string) $value)) {
                continue;
            }
            $paint = \in_array($key, self::MENU_GRADIENT_KEYS, true)
                ? $this->resolvePaint(trim((string) $value))
                : ['color' => $this->resolveColorValue((string) $value), 'image' => null];
            $resolved = $paint['color'];
            if ('bg' === $key) {
                $resolvedBg = $resolved;
            }
            $css .= "  --iw-menu-{$suffix}: {$resolved};\n";
            if ($hasGradient && \in_array($key, self::MENU_GRADIENT_KEYS, true)) {
                $css .= "  --iw-menu-{$suffix}-image: " . ($paint['image'] ?? 'none') . ";\n";
            }
        }

        // Colors of the bar while it sits transparent over a hero. Always
        // emitted, falling back to the regular ones, so the rule applying them
        // needs no knowledge of the config.
        $transparentText = $this->menuColorOrNull($colors['transparentText'] ?? null);
        $transparentBurger = $this->menuColorOrNull($colors['transparentBurger'] ?? null);
        $css .= '  --iw-menu-transparent-text: ' . ($transparentText ?? 'var(--iw-menu-text)') . ";\n";
        $css .= '  --iw-menu-transparent-social: ' . ($transparentText ?? 'var(--iw-menu-social-media)') . ";\n";
        $css .= '  --iw-menu-transparent-burger: ' . ($transparentBurger ?? $transparentText ?? 'var(--iw-menu-burger-open, var(--iw-menu-text))') . ";\n";

        $css .= "\n  /* Menu bar chrome */\n";

        // Painted surface of the bar: the configured background, thinned by the
        // opacity setting. Kept as its own variable so the bar can be translucent
        // while dropdowns, overlays and side panels stay on the opaque
        // --iw-menu-bg (a see-through dropdown is unreadable).
        $opacity = $this->normalizeMenuOpacity($menuConfig['bgOpacity'] ?? null);
        $bgExpression = $resolvedBg ?? 'var(--iw-menu-bg)';
        // Under a thinned gradient the thinned fallback would show through.
        if (100 !== $opacity && $hasGradient && 'none' !== $this->menuSurfaceImage((string) ($colors['bg'] ?? ''), 100)) {
            $bgExpression = 'transparent';
        }
        $css .= 100 === $opacity || 'transparent' === $bgExpression
            ? "  --iw-menu-surface: {$bgExpression};\n"
            : "  --iw-menu-surface: color-mix(in srgb, {$bgExpression} {$opacity}%, transparent);\n";
        // A gradient bar is thinned the same way, stop by stop: an image has
        // no opacity a color-mix() could reach.
        if ($hasGradient) {
            $css .= '  --iw-menu-surface-image: ' . $this->menuSurfaceImage((string) ($colors['bg'] ?? ''), $opacity) . ";\n";
        }

        $borderWidth = self::MENU_BORDER_WIDTHS[(string) ($menuConfig['borderWidth'] ?? 'none')]
            ?? self::MENU_BORDER_WIDTHS['none'];
        $css .= "  --iw-menu-border-width: {$borderWidth};\n";

        $shadow = self::MENU_SHADOWS[(string) ($menuConfig['shadow'] ?? 'none')]
            ?? self::MENU_SHADOWS['none'];
        $css .= "  --iw-menu-shadow: {$shadow};\n";

        $backdrop = self::MENU_BACKDROPS[(string) ($menuConfig['blur'] ?? 'none')]
            ?? self::MENU_BACKDROPS['none'];
        $css .= "  --iw-menu-backdrop: {$backdrop};\n";

        // Dropdowns of the bar: their radius, the theme one when unset, and
        // whether the top corners against the bar take it too.
        $dropdownRadius = trim((string) ($menuConfig['dropdownRadius'] ?? ''));
        if ('' !== $dropdownRadius) {
            $css .= '  --iw-menu-dropdown-radius: ' . $this->resolveRadius($dropdownRadius) . ";\n";
        }
        // A menu pictogram drawn facing another way than right is turned back.
        $chevronOffset = self::MENU_CHEVRON_OFFSETS[(string) ($menuConfig['chevronIconDirection'] ?? 'right')] ?? null;
        if (!empty($menuConfig['chevronOwn']) && null !== $chevronOffset && '0deg' !== $chevronOffset) {
            $css .= "  --iw-menu-chevron-offset: {$chevronOffset};\n";
        }
        // The language switcher of the bar after the social icons.
        if ('after' === ($menuConfig['languageSwitcherBarOrder'] ?? 'before')) {
            $css .= "  --iw-menu-social-order: -1;\n";
        }
        // A pictogram with no direction of its own stays still on opening.
        if (false === ($menuConfig['chevronRotate'] ?? true)) {
            $css .= "  --iw-menu-chevron-open-rotate: 0deg;\n";
        }
        if (!empty($menuConfig['dropdownRadiusTop'])) {
            $css .= "  --iw-menu-dropdown-top-radius: var(--iw-menu-dropdown-radius, var(--border-radius));\n";
        }

        // Logo heights are emitted as variables rather than baked into the
        // logo classes: generateMenuClasses() has no access to the config, and
        // a variable stays overridable from the project's own stylesheet.
        $logoHeightDesktop = $this->normalizeLogoHeight($menuConfig['logoHeightDesktop'] ?? null, self::MENU_LOGO_HEIGHT_DESKTOP);
        $logoHeightMobile = $this->normalizeLogoHeight($menuConfig['logoHeightMobile'] ?? null, self::MENU_LOGO_HEIGHT_MOBILE);
        // Left out when unset: each form of the panel has its own default
        // (18rem on a side, 30rem for the links beside a picture).
        $panelWidth = $this->normalizePanelWidth($menuConfig['panelWidth'] ?? null);
        if (null !== $panelWidth) {
            $css .= "  --iw-menu-panel-width: {$panelWidth}px;\n";
        }
        $css .= "  --iw-menu-logo-height-desktop: {$logoHeightDesktop}px;\n";
        $css .= "  --iw-menu-logo-height-mobile: {$logoHeightMobile}px;\n";

        // Bar height: the configured value is a minimum. A displayed logo
        // plus the space kept around it may need more, and the bar grows
        // rather than let the logo overflow. Resolved here, where both the
        // heights and the display toggles are known.
        $logoSpacing = $this->normalizeBarLength($menuConfig['logoSpacing'] ?? null, self::MENU_LOGO_SPACING, 0, 48);
        $barDesktop = $this->normalizeBarLength($menuConfig['barHeightDesktop'] ?? null, self::MENU_BAR_HEIGHT_DESKTOP, 40, 240);
        $barMobile = $this->normalizeBarLength($menuConfig['barHeightMobile'] ?? null, self::MENU_BAR_HEIGHT_MOBILE, 40, 240);
        if (!empty($menuConfig['displayLogoDesktop'])) {
            $barDesktop = max($barDesktop, $logoHeightDesktop + 2 * $logoSpacing);
        }
        if (!empty($menuConfig['displayLogoMobile'])) {
            $barMobile = max($barMobile, $logoHeightMobile + 2 * $logoSpacing);
        }
        $css .= "  --iw-menu-logo-spacing: {$logoSpacing}px;\n";
        $css .= "  --iw-menu-bar-height-desktop: {$barDesktop}px;\n";
        $css .= "  --iw-menu-bar-height-mobile: {$barMobile}px;\n";

        // How far a wide bar may stretch (see generateMenuClasses(), "Bar
        // width"). Left out for the default, where the content width holds it.
        $barWidth = (string) ($menuConfig['barWidth'] ?? '');
        if (\in_array($barWidth, ['1920', '2560', '3840'], true)) {
            $css .= "  --iw-menu-frame-max: {$barWidth}px;\n";
        } elseif ('none' === $barWidth) {
            $css .= "  --iw-menu-frame-max: none;\n";
        }

        // The size of the menu buttons, only when set: the defaults live in
        // the rule that reads them (see compileMenu(), "Menu buttons").
        foreach (['buttonPaddingY' => ['padding-y', 0, 40], 'buttonPaddingX' => ['padding-x', 0, 64], 'buttonFontSize' => ['font-size', 10, 24]] as $key => [$name, $min, $max]) {
            if (is_numeric($menuConfig[$key] ?? null)) {
                $length = max($min, min($max, (int) $menuConfig[$key]));
                $css .= "  --iw-menu-button-{$name}: {$length}px;\n";
            }
        }

        return $css . "\n";
    }

    /**
     * The menu backgrounds that accept a gradient: the bar and its panel, and
     * the three levels below it.
     *
     * @var list<string>
     */
    private const MENU_GRADIENT_KEYS = ['bg', 'secondBg', 'thirdBg', 'fourthBg'];

    /**
     * Tell whether one of the menu backgrounds points at a gradient.
     *
     * The image layers of the menu are written only then, so a menu painted
     * with colors compiles to exactly the stylesheet it always had.
     *
     * @param array<string, mixed> $menuConfig The menu configuration
     *
     * @return bool True when a menu background is a gradient
     */
    private static function menuHasGradient(array $menuConfig): bool
    {
        $colors = \is_array($menuConfig['colors'] ?? null) ? $menuConfig['colors'] : [];
        foreach (self::MENU_GRADIENT_KEYS as $key) {
            if (\is_string($colors[$key] ?? null) && str_starts_with(trim($colors[$key]), GradientSet::REF_PREFIX)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The image painted on the bar, thinned by the bar opacity.
     *
     * At full opacity it is the gradient's variable. Below, the gradient is
     * written out with every stop thinned, which is what the color-mix() of
     * the surface does to a color.
     *
     * @param string $value   The stored bar background
     * @param int    $opacity The bar opacity, 0-100
     *
     * @return string The CSS image, `none` when the bar is not a gradient
     */
    private function menuSurfaceImage(string $value, int $opacity): string
    {
        $slug = GradientSet::parseRef(trim($value));
        $gradient = null !== $slug ? $this->gradientSet?->get($slug) : null;
        if (null === $gradient) {
            return 'none';
        }

        return 100 === $opacity
            ? "var(--gradient-{$slug})"
            : $this->gradientRenderer()->image($gradient->withOpacity($opacity));
    }

    /**
     * Resolve a menu color setting, or null when it is left empty.
     *
     * @param mixed $value The stored color (hex, ref:..., or empty)
     *
     * @return string|null The CSS color, or null to let the caller fall back
     */
    private function menuColorOrNull(mixed $value): ?string
    {
        if (!\is_string($value) || '' === trim($value)) {
            return null;
        }

        return $this->resolveColorValue($value);
    }

    /**
     * Read a bar length setting (height or spacing) in pixels.
     *
     * Mirrors the bounds of the admin number field. Anything outside them, or
     * not a number, falls back to the default, which is what the bar looked
     * like before the setting existed.
     *
     * @param mixed $value    The stored setting
     * @param int   $fallback The default, in pixels
     * @param int   $min      The lowest accepted value
     * @param int   $max      The highest accepted value
     *
     * @return int The length in pixels
     */
    private function normalizeBarLength(mixed $value, int $fallback, int $min, int $max): int
    {
        if (!is_numeric($value)) {
            return $fallback;
        }

        $length = (int) $value;

        return $length < $min || $length > $max ? $fallback : $length;
    }

    /**
     * Read the configured panel width as a usable pixel value.
     *
     * Mirrors the bounds of the admin number field. Anything outside them
     * counts as unset, and the stylesheet default of the panel form applies:
     * the 288px the former sidebar shipped with, so a theme saved before the
     * setting existed renders exactly as it did.
     *
     * @param mixed $value Raw width value from the configuration
     *
     * @return int|null Width in pixels, or null for the default
     */
    private function normalizePanelWidth(mixed $value): ?int
    {
        if (!is_numeric($value)) {
            return null;
        }

        $width = (int) $value;

        return $width < self::PANEL_WIDTH_MIN || $width > self::PANEL_WIDTH_MAX ? null : $width;
    }

    /**
     * Clamp a configured logo height to a usable pixel value.
     *
     * Mirrors the bounds of the admin number fields (12-200). Anything outside
     * that range, or unusable (null, empty, non-numeric), falls back to the
     * default height, which is what themes saved before the setting existed do.
     *
     * @param mixed $value    Raw height value from the configuration
     * @param int   $fallback Default height in pixels
     *
     * @return int Height in pixels, between 12 and 200
     */
    private function normalizeLogoHeight(mixed $value, int $fallback): int
    {
        if (!is_numeric($value)) {
            return $fallback;
        }

        $height = (int) $value;

        if ($height < 12 || $height > 200) {
            return $fallback;
        }

        return $height;
    }

    /**
     * Clamp the menu background opacity to an integer percentage.
     *
     * Anything unusable (null, empty, non-numeric) falls back to a fully opaque
     * bar, which is the behavior of themes saved before the setting existed.
     *
     * @param mixed $value Raw `bgOpacity` value from the menu configuration
     *
     * @return int Percentage between 0 and 100
     */
    private function normalizeMenuOpacity(mixed $value): int
    {
        if (null === $value || '' === $value || !is_numeric($value)) {
            return 100;
        }

        return max(0, min(100, (int) round((float) $value)));
    }

    /**
     * Generate CSS utility classes for the menu component.
     *
     * Covers: navbar base, text colors per level, dropdown backgrounds,
     * dividers, burger icons, logo sizing, the burger panel, and
     * social media icons (mask-image technique for SVG coloring).
     *
     * The mega menu lives under the `iw-mega-menu` sub-namespace so the
     * megamenu classes are not confused with the regular menu primitives.
     *
     * @param array<string, mixed> $menuConfig Menu configuration values, for
     *                                         the rules that depend on a setting
     *
     * @return string CSS class declarations
     */
    private function generateMenuClasses(array $menuConfig = []): string
    {
        // Image layer of each menu background, written only when one of them
        // is a gradient (see generateMenuVariables()). The chains mirror the
        // color ones: a level left unset takes the level above.
        $hasGradient = self::menuHasGradient($menuConfig);
        $image = static fn (string $chain): string => $hasGradient ? " background-image: {$chain};" : '';
        $bgImage = 'var(--iw-menu-bg-image, none)';
        $secondImage = 'var(--iw-menu-second-bg-image, var(--iw-menu-bg-image, none))';
        $thirdImage = 'var(--iw-menu-third-bg-image, var(--iw-menu-second-bg-image, var(--iw-menu-bg-image, none)))';
        $fourthImage = 'var(--iw-menu-fourth-bg-image, var(--iw-menu-third-bg-image, var(--iw-menu-second-bg-image, var(--iw-menu-bg-image, none))))';

        $css = "/* Menu component */\n";

        // Base: navbar header + overlay background/text.
        // Transition background + transform so the scroll-bg fade and the
        // smart-hide slide animate smoothly (L16).
        // NOTE: no `will-change: transform` here. It would make .iw-menu a
        // containing block for its `position: fixed` descendants (the burger
        // panel and the mobile panels), pinning them to the ~80px
        // header instead of the viewport. The transform of .iw-menu--hidden only
        // applies transiently while smart-hiding, and the controller drops that
        // class whenever a panel is open.
        // The bar chrome (background, bottom rule, shadow, backdrop blur) is
        // painted by a layer of its own, between the panels (z-30) and the
        // content of the bar (z-50): a panel sliding in from the top passes
        // behind the bar, not behind its logo only. The header keeps the room
        // of the rule, which the layer paints. Grouped so the transparent
        // modifier below can drop all of it at once: a rule or a shadow
        // floating over a hero looks like a glitch.
        $css .= ".iw-menu { color: var(--iw-menu-text);\n";
        $css .= "  border-bottom: var(--iw-menu-border-width, 0px) solid transparent;\n";
        $css .= "  transition: transform var(--iw-menu-scroll-duration, 300ms) ease; }\n";
        $css .= ".iw-menu::before { content: \"\"; position: absolute; z-index: 40; pointer-events: none;\n";
        $css .= "  inset: 0 0 calc(-1 * var(--iw-menu-border-width, 0px)) 0;\n";
        $css .= "  background-color: var(--iw-menu-surface, var(--iw-menu-bg));\n";
        if ($hasGradient) {
            $css .= "  background-image: var(--iw-menu-surface-image, none);\n";
        }
        $css .= "  border-bottom: var(--iw-menu-border-width, 0px) solid var(--iw-menu-border-color, transparent);\n";
        $css .= "  box-shadow: var(--iw-menu-shadow, none);\n";
        $css .= "  -webkit-backdrop-filter: var(--iw-menu-backdrop, none);\n";
        $css .= "  backdrop-filter: var(--iw-menu-backdrop, none);\n";
        $css .= "  transition: background-color var(--iw-menu-scroll-duration, 300ms) ease,\n";
        $css .= "    border-color var(--iw-menu-scroll-duration, 300ms) ease,\n";
        $css .= "    box-shadow 0.2s ease; }\n";
        // The frame around the bar deliberately paints nothing: the layer
        // above already spans the full width, and a second background would
        // double a translucent bar's opacity.
        $css .= ".iw-menu > .iw-menu__frame { background-color: transparent; }\n";

        // Transparent bar. Only over a hero that says it can sit under the bar
        // (see MENU_OVER_HERO_PAGE): on any other page the bar stays opaque,
        // never white text on a white page. The header is pulled up by the
        // bar height, sticky still, so the hero starts at the top of the
        // window, and --iw-menu-overlap tells the hero how much of it the bar
        // covers.
        $overHeroPage = self::MENU_OVER_HERO_PAGE;
        $overHero = self::MENU_OVER_HERO;
        $css .= "{$overHeroPage} { --iw-menu-overlap: var(--iw-menu-bar-height); }\n";
        $css .= "{$overHeroPage} .iw-menu--transparent { margin-bottom: calc(-1 * var(--iw-menu-overlap)); }\n";
        // No background and no chrome either, so the bar truly disappears over
        // the hero. The blur goes too: it would smear the top of the picture.
        // Scrolled past the threshold (.iw-menu--scrolled) the selector stops
        // matching and the regular bar fades back in. With a panel open it
        // comes back at once: the panel slides behind it.
        $css .= "{$overHero}::before {\n";
        $css .= "  background-color: transparent; border-bottom-color: transparent; box-shadow: none;" . $image('none') . "\n";
        $css .= "  -webkit-backdrop-filter: none; backdrop-filter: none; }\n";
        // Colors chosen for the picture under the bar, the regular ones when
        // unset (see generateMenuVariables()). Scoped to the frame: the panel
        // the burger opens lies outside it and keeps its own colors.
        $css .= "{$overHero} .iw-menu__frame {\n";
        $css .= "  --iw-menu-text: var(--iw-menu-transparent-text);\n";
        $css .= "  --iw-menu-social-media: var(--iw-menu-transparent-social);\n";
        $css .= "  --iw-menu-burger-open: var(--iw-menu-transparent-burger); }\n";
        // A list hanging from a bar that paints nothing hangs from nothing: it
        // takes its top corners round, whatever the setting, which comes back
        // with the background of the bar once scrolled.
        $css .= "{$overHero} { --iw-menu-dropdown-top-radius: var(--iw-menu-dropdown-radius, var(--border-radius)); }\n";
        // A translucent bar (background opacity under 100%) sits over the hero
        // the same way: seen through, the white of the page under a bar that
        // kept its room looked like a bug. It keeps its background, its chrome
        // and its regular colors: only the transparent mode drops them.
        if ($this->normalizeMenuOpacity($menuConfig['bgOpacity'] ?? null) < 100) {
            $translucentPage = self::MENU_TRANSLUCENT_OVER_HERO_PAGE;
            $css .= "{$translucentPage} { --iw-menu-overlap: var(--iw-menu-bar-height); }\n";
            $css .= "{$translucentPage} .iw-menu { margin-bottom: calc(-1 * var(--iw-menu-overlap)); }\n";
        }
        // No background at all, on every page and scrolled or not: the lists
        // hanging from the bar hang from nothing, as over a hero.
        if (0 === $this->normalizeMenuOpacity($menuConfig['bgOpacity'] ?? null)) {
            $css .= ".iw-menu { --iw-menu-dropdown-top-radius: var(--iw-menu-dropdown-radius, var(--border-radius)); }\n";
        }
        $css .= ".iw-menu.iw-menu--hidden { transform: translateY(-100%); }\n";
        // Respect reduced-motion: no slide/fade animation, instant state change
        $css .= "html.iw-scroll-locked .iw-menu::before { transition: none; }\n";
        $css .= "@media (prefers-reduced-motion: reduce) { .iw-menu, .iw-menu::before { transition: none; } }\n";

        // Text colors per navigation level (with hover transition)
        $css .= ".iw-menu__text { color: var(--iw-menu-text); transition: color 0.2s ease; }\n";
        $css .= ".iw-menu__text:hover { color: var(--iw-menu-text-hover, var(--iw-menu-text)); }\n";
        $css .= ".iw-menu__text--level-2 { color: var(--iw-menu-second-text, var(--iw-menu-text)); transition: color 0.2s ease; }\n";
        // A level without a hover color of its own takes the one of the level
        // above: without it, hovering an entry changed nothing at all.
        $css .= ".iw-menu__text--level-2:hover { color: var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-second-text, var(--iw-menu-text)))); }\n";
        $css .= ".iw-menu__text--level-3 { color: var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text))); transition: color 0.2s ease; }\n";
        $css .= ".iw-menu__text--level-3:hover { color: var(--iw-menu-third-text-hover, var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text)))))); }\n";
        $css .= ".iw-menu__text--level-4 { color: var(--iw-menu-fourth-text, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text)))); transition: color 0.2s ease; }\n";
        $css .= ".iw-menu__text--level-4:hover { color: var(--iw-menu-fourth-text-hover, var(--iw-menu-third-text-hover, var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-fourth-text, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text)))))))); }\n";

        // The page being displayed and the entries leading to it (see
        // menu/_nav_macros.html.twig). Each level falls back to its own hover
        // color, which is known to read on that level's background. The
        // underline on the page itself is the cue that does not rely on color
        // alone. Two classes beat a level color and its :hover.
        // In the base layer, like Tailwind's preflight: an unlayered reset
        // would beat the spacing utilities the templates put on the lists.
        $css .= "@layer base { .iw-menu__list { list-style: none; margin: 0; padding: 0; } }\n";
        $css .= ".iw-menu__text.iw-menu__item--current, .iw-menu__text.iw-menu__item--ancestor { color: var(--iw-menu-text-active, var(--iw-menu-text-hover, var(--iw-menu-text))); opacity: 1; }\n";
        $css .= ".iw-menu__text--level-2.iw-menu__item--current, .iw-menu__text--level-2.iw-menu__item--ancestor { color: var(--iw-menu-text-active, var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-second-text, var(--iw-menu-text))))); opacity: 1; }\n";
        $css .= ".iw-menu__text--level-3.iw-menu__item--current, .iw-menu__text--level-3.iw-menu__item--ancestor { color: var(--iw-menu-text-active, var(--iw-menu-third-text-hover, var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text))))))); opacity: 1; }\n";
        $css .= ".iw-menu__text--level-4.iw-menu__item--current, .iw-menu__text--level-4.iw-menu__item--ancestor { color: var(--iw-menu-text-active, var(--iw-menu-fourth-text-hover, var(--iw-menu-third-text-hover, var(--iw-menu-second-text-hover, var(--iw-menu-text-hover, var(--iw-menu-fourth-text, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text))))))))); opacity: 1; }\n";
        $css .= ".iw-menu__item--current { text-decoration-line: underline; text-decoration-thickness: 2px; text-underline-offset: 0.35em; }\n";

        // Dropdown backgrounds per level
        $css .= ".iw-menu__dropdown--level-2 { background-color: var(--iw-menu-second-bg, var(--iw-menu-bg));" . $image($secondImage) . " border-radius: var(--iw-menu-dropdown-radius, var(--border-radius)); }\n";
        $css .= ".iw-menu__dropdown--level-3 { background-color: var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg)));" . $image($thirdImage) . " border-radius: var(--iw-menu-dropdown-radius, var(--border-radius)); }\n";
        $css .= ".iw-menu__dropdown--level-4 { background-color: var(--iw-menu-fourth-bg, var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg))));" . $image($fourthImage) . " border-radius: var(--iw-menu-dropdown-radius, var(--border-radius)); }\n";
        // The sub-lists of the panels are part of the panel, not dropdowns:
        // no radius.
        $css .= ".iw-menu [role=\"dialog\"] :is(.iw-menu__dropdown--level-2, .iw-menu__dropdown--level-3, .iw-menu__dropdown--level-4) { border-radius: 0; }\n";
        // Hanging from the bar, a dropdown is square against it, unless the
        // theme asks for round top corners (--iw-menu-dropdown-top-radius).
        // The corners ease into shape when the bar takes its background back
        // under an open list (see the transparent bar above).
        $css .= ".iw-menu__dropdown--level-2.iw-menu__bar-dropdown { border-top-left-radius: var(--iw-menu-dropdown-top-radius, 0); border-top-right-radius: var(--iw-menu-dropdown-top-radius, 0); transition: border-radius 0.2s ease; }\n";
        $css .= "@media (prefers-reduced-motion: reduce) { .iw-menu__dropdown--level-2.iw-menu__bar-dropdown { transition: none; } }\n";

        // Dividers
        $css .= ".iw-menu__divider { border-color: var(--iw-menu-divider, rgba(255,255,255,0.1)); }\n";

        // Language switcher.
        $css .= ".iw-menu__lang-item--current { font-weight: 600; opacity: 1; }\n";
        // Inline variant: it sits directly in the bar or in an overlay, both of
        // which already paint the right text color, so it inherits. The
        // dropdown must NOT: its panel is its own surface, colored by
        // .iw-menu__text--level-2 like every other dropdown entry. Scoping this
        // to the inline variant is what keeps the two apart — an unscoped
        // `color: inherit` has the same specificity as that rule and, coming
        // later in the file, silently won, leaving dropdown entries painted in
        // the bar's text color over the panel's background.
        $css .= ".iw-menu__lang--inline .iw-menu__lang-item {\n";
        $css .= "  color: inherit;\n";
        $css .= "  border-radius: var(--border-radius, 0.375rem);\n";
        $css .= "  opacity: 0.7;\n";
        $css .= "}\n";
        $css .= ".iw-menu__lang--inline .iw-menu__lang-item:hover { opacity: 1; }\n";
        $css .= ".iw-menu__lang--inline .iw-menu__lang-item--current {\n";
        $css .= "  opacity: 1;\n";
        // Painted with the second-level background, so written with the
        // second-level text: the text of the panel could be the same color.
        $css .= "  background-color: var(--iw-menu-second-bg, transparent);\n";
        if ($hasGradient) {
            $css .= "  background-image: var(--iw-menu-second-bg-image, none);\n";
        }
        $css .= "  color: var(--iw-menu-second-text, inherit);\n";
        $css .= "}\n";
        // A language the current page has no translation for still links out,
        // to that language's home page. Dimming it sets the expectation.
        $css .= ".iw-menu__lang-item[title] { opacity: 0.6; }\n";
        $css .= ".iw-menu__lang-item[title]:hover { opacity: 0.85; }\n";
        // The items keep their padding for the pill of the current language:
        // the list gives it back, so the first code lines up with the links
        // above it (and the last one on a right-aligned panel).
        $css .= ".iw-menu__lang--inline { margin-inline: -0.5rem; }\n";

        // Focus ring inside the panels. Drawn outside, it ran into the
        // divider of the entry above and was clipped by the scroll box. It is
        // drawn inside the entry instead, and the accordion entries, whose
        // text touches their edge, get some inner room given back by a
        // negative margin: the text does not move, the ring clears it.
        $css .= ".iw-menu [role=\"dialog\"] :is(a, button):focus-visible { outline-offset: -2px; }\n";
        $css .= ".iw-menu__overlay-nav .iw-menu__list:not(.iw-menu__lang) > li > :is(a, button), .iw-menu .iw-menu__panel-item { padding-inline: 0.5rem; margin-inline: -0.5rem; }\n";
        $css .= ".iw-menu__overlay-nav .iw-menu__list:not(.iw-menu__lang) > li > button, .iw-menu .iw-menu__panel-item { width: calc(100% + 1rem); }\n";

        // Animated burger button (3 lines → X). State is controlled by
        // toggling .iw-menu__burger--open via the menu_controller Stimulus.
        $css .= ".iw-menu__burger { color: var(--iw-menu-burger-open, var(--iw-menu-text)); }\n";
        $css .= ".iw-menu__burger-line {\n";
        $css .= "  display: block;\n";
        $css .= "  width: 22px;\n";
        $css .= "  height: 2px;\n";
        $css .= "  background-color: currentColor;\n";
        $css .= "  transition: transform 0.3s ease, opacity 0.3s ease;\n";
        $css .= "}\n";
        $css .= ".iw-menu__burger--open { color: var(--iw-menu-burger-close, var(--iw-menu-text)); }\n";
        $css .= ".iw-menu__burger--open .iw-menu__burger-line:nth-child(1) { transform: translateY(8px) rotate(45deg); }\n";
        $css .= ".iw-menu__burger--open .iw-menu__burger-line:nth-child(2) { opacity: 0; }\n";
        $css .= ".iw-menu__burger--open .iw-menu__burger-line:nth-child(3) { transform: translateY(-8px) rotate(-45deg); }\n";

        // Logo sizing. Raster logos keep a `max-height` so a small file is never
        // upscaled into a blurry one; they simply cap out at the configured
        // height. Vector logos get that same height as a firm `height`, because
        // an SVG whose markup carries only a viewBox has no intrinsic size: with
        // `width: auto` and nothing but a max-height to go on, the flex bar
        // resolves it to 0x0 and the logo disappears. `object-fit: contain`
        // keeps the aspect ratio honest for the rare SVG that does declare its
        // own dimensions. The --vector modifier is applied by the Twig partials,
        // which know the media's mime type.
        $css .= ".iw-menu__logo--desktop { max-height: var(--iw-menu-logo-height-desktop, 40px); }\n";
        $css .= ".iw-menu__logo--mobile { max-height: var(--iw-menu-logo-height-mobile, 32px); }\n";
        $css .= ".iw-menu__logo--desktop.iw-menu__logo--vector {\n";
        $css .= "  height: var(--iw-menu-logo-height-desktop, 40px);\n";
        $css .= "  width: auto;\n";
        $css .= "  object-fit: contain;\n";
        $css .= "}\n";
        $css .= ".iw-menu__logo--mobile.iw-menu__logo--vector {\n";
        $css .= "  height: var(--iw-menu-logo-height-mobile, 32px);\n";
        $css .= "  width: auto;\n";
        $css .= "  object-fit: contain;\n";
        $css .= "}\n";

        // Transparent-mode logo swap. Both variants are stacked in the same grid
        // cell and cross-faded, rather than toggled with `display`: the images
        // keep their responsive `hidden md:block` utilities, the swap is timed on
        // the same state (and duration) as the background, and neither variant is
        // fetched mid-scroll — no flash on the first swap.
        // The wrapper's own `display` stays on the responsive utilities
        // (hidden md:grid / grid md:hidden), so it is never forced here.
        $css .= ".iw-menu__logo-swap > * { grid-area: 1 / 1; }\n";
        // Both variants take exactly the configured height, like a vector
        // logo: two raster files of different sizes would otherwise make the
        // logo jump during the cross-fade.
        $css .= ".iw-menu__logo-swap .iw-menu__logo--desktop { height: var(--iw-menu-logo-height-desktop, 40px); width: auto; object-fit: contain; }\n";
        $css .= ".iw-menu__logo-swap .iw-menu__logo--mobile { height: var(--iw-menu-logo-height-mobile, 32px); width: auto; object-fit: contain; }\n";
        $css .= ".iw-menu__logo-state {\n";
        $css .= "  transition: opacity var(--iw-menu-scroll-duration, 300ms) ease;\n";
        $css .= "}\n";
        // Default state: the regular logo is shown, the transparent one waits.
        $css .= ".iw-menu__logo-state--transparent { opacity: 0; pointer-events: none; }\n";
        // Over the hero (transparent, not yet scrolled) the variants swap.
        $overHero = self::MENU_OVER_HERO;
        $css .= "{$overHero} .iw-menu__logo-state--transparent { opacity: 1; pointer-events: auto; }\n";
        $css .= "{$overHero} .iw-menu__logo-state--default { opacity: 0; pointer-events: none; }\n";
        $css .= "@media (prefers-reduced-motion: reduce) { .iw-menu__logo-state { transition: none; } }\n";

        // Background of the panel the burger opens (burger, navbar and mega menu
        // on mobile). Its motion is below.
        $css .= ".iw-menu__overlay {\n";
        $css .= "  background-color: var(--iw-menu-bg);\n";
        if ($hasGradient) {
            $css .= "  background-image: {$bgImage};\n";
        }
        $css .= "  color: var(--iw-menu-text);\n";
        $css .= "}\n";
        $css .= ".iw-menu__overlay-nav { height: 100%; padding-inline: var(--iw-menu-panel-pad-start) var(--iw-menu-panel-pad-end); }\n";
        // Inline room of the panel content, read by the accordion and by the
        // drill-down panels alike: the same gutter on both sides, unless the
        // full-screen panel places its links (below).
        $css .= ".iw-menu__overlay { --iw-menu-panel-gutter: 1.5rem; --iw-menu-panel-pad-start: var(--iw-menu-panel-gutter); --iw-menu-panel-pad-end: var(--iw-menu-panel-gutter); }\n";
        $css .= "@media (min-width: 640px) { .iw-menu__overlay { --iw-menu-panel-gutter: 2rem; } }\n";

        // Burger panel, full screen or on a side. Full screen, the links stop
        // at a readable width (--iw-menu-panel-content-width) and hug one
        // side of their zone, or sit in its middle (content-start / -end /
        // -center). Each side of the zone keeps a minimum room:
        // - against the window, the edge repeating the container of the bar
        //   (Tailwind `container` plus px-4 / sm:px-6 / lg:px-8), less the
        //   scrollbar the locked page gave back, so the links line up with
        //   the logo or the burger;
        // - against the picture, a plain gap.
        // The edge is measured on the window (vw), the rest on the zone of
        // the links (%), which is only a part of the window beside a picture.
        $css .= ".iw-menu__overlay--full { inset: 0; --iw-menu-panel-edge: 1rem; --iw-menu-panel-side-start: var(--iw-menu-panel-edge); --iw-menu-panel-side-end: var(--iw-menu-panel-edge); }\n";
        foreach (self::MENU_PANEL_CONTAINER as $breakpoint => [$container, $padding]) {
            $css .= "@media (min-width: {$breakpoint}px) { .iw-menu__overlay--full { --iw-menu-panel-edge: max({$padding}, calc((100vw - var(--iw-scrollbar-compensation, 0px) - {$container}) / 2 + {$padding})); } }\n";
        }
        $width = 'var(--iw-menu-panel-content-width, 40rem)';
        $css .= ".iw-menu__overlay--content-start { --iw-menu-panel-pad-start: var(--iw-menu-panel-side-start); --iw-menu-panel-pad-end: max(var(--iw-menu-panel-side-end), calc(100% - {$width} - var(--iw-menu-panel-side-start))); }\n";
        $css .= ".iw-menu__overlay--content-end { --iw-menu-panel-pad-start: max(var(--iw-menu-panel-side-start), calc(100% - {$width} - var(--iw-menu-panel-side-end))); --iw-menu-panel-pad-end: var(--iw-menu-panel-side-end); }\n";
        $css .= ".iw-menu__overlay--content-center { --iw-menu-panel-pad-start: max(var(--iw-menu-panel-side-start), calc((100% - {$width}) / 2)); --iw-menu-panel-pad-end: max(var(--iw-menu-panel-side-end), calc((100% - {$width}) / 2)); }\n";
        $css .= ".iw-menu__overlay--full :is(.iw-menu__overlay-nav, .iw-menu__panel-body) > * { max-width: {$width}; }\n";
        $css .= ".iw-menu__overlay--full .iw-menu__panel-header { margin-inline: var(--iw-menu-panel-pad-start) var(--iw-menu-panel-pad-end); padding-inline: 0; max-width: {$width}; }\n";

        // Full screen with a picture: two zones, the picture on the side
        // opposite the burger, the links on the side of the burger. Below the
        // chosen width the picture zone is not displayed, so the controller
        // never unpacks its image, and the links take the whole panel.
        // The links zone is exactly the panel width, the picture takes the
        // rest. Below the width the picture shows from, the zone is a plain
        // block over the whole panel.
        $css .= ".iw-menu__panel-main { position: relative; height: 100%; flex: 0 0 var(--iw-menu-panel-width, 30rem); max-width: 100%; min-width: 0; }\n";
        $css .= ".iw-menu__panel-media { display: none; position: relative; flex: 1 1 0; min-width: 0; overflow: hidden; }\n";
        $css .= ".iw-menu__overlay--image-right > .iw-menu__panel-media { order: 2; }\n";
        $css .= ".iw-menu__panel-media :is(picture, img) { display: block; width: 100%; height: 100%; object-fit: cover; }\n";
        // Once the picture shows, the links zone is a panel of its own, with
        // the plain gutter of a panel on each side: the edge of the bar
        // container, measured on the window, would make its content change
        // with the window whatever the width set.
        foreach (self::MENU_COLLAPSE_WIDTHS as $name => $breakpoint) {
            $from = ".iw-menu__overlay--image-from-{$name}";
            $css .= "@media (min-width: {$breakpoint}px) { {$from} { display: flex; } {$from} > .iw-menu__panel-media { display: block; }";
            $css .= " {$from}.iw-menu__overlay--image-left { --iw-menu-panel-side-start: var(--iw-menu-panel-image-gap, var(--iw-menu-panel-gutter)); --iw-menu-panel-side-end: var(--iw-menu-panel-gutter); }";
            $css .= " {$from}.iw-menu__overlay--image-right { --iw-menu-panel-side-start: var(--iw-menu-panel-gutter); --iw-menu-panel-side-end: var(--iw-menu-panel-image-gap, var(--iw-menu-panel-gutter)); } }\n";
        }
        // The picture comes in once the panel is there: an animation, not a
        // transition, since the controller inserts it on opening.
        $css .= "@keyframes iw-menu-media-in { from { opacity: 0; transform: scale(1.04); } to { opacity: 1; transform: none; } }\n";
        $css .= ".iw-menu__dialog--open .iw-menu__panel-media > * { animation: iw-menu-media-in var(--iw-menu-media-duration, 700ms) ease var(--iw-menu-media-delay, 150ms) both; }\n";
        $css .= "@media (prefers-reduced-motion: reduce) { .iw-menu__dialog--open .iw-menu__panel-media > * { animation: none; } }\n";

        // First level large: an editorial look for a short menu. The rows of
        // the accordion and the drill-down panels carry their size on a child
        // (`text-lg`), which takes the size of its row here.
        $l1 = '.iw-menu__overlay--l1-large :is(.iw-menu__overlay-nav, .iw-menu__panel-body--root) > .iw-menu__list > li > :is(a, button, div)';
        $css .= ".iw-menu__overlay--l1-large { --iw-menu-panel-l1-size: clamp(1.5rem, 2.5vw, 2.25rem); }\n";
        $css .= "{$l1} { font-size: var(--iw-menu-panel-l1-size); line-height: 1.2; }\n";
        $css .= "{$l1} .text-lg { font-size: inherit; line-height: inherit; }\n";
        // On a side, the panel starts under the bar, which stays drawn in
        // full: the panels inside have no bar to clear. Full width on small
        // screens, where it covers the page anyway, --iw-menu-panel-width
        // from 1024px.
        $css .= ".iw-menu__overlay--side { top: var(--iw-menu-bar-height); bottom: 0; width: 100%; --iw-menu-panels-offset: 0px; }\n";
        $css .= ".iw-menu__overlay--left { left: 0; }\n";
        $css .= ".iw-menu__overlay--right { right: 0; }\n";
        $css .= "@media (min-width: 1024px) { .iw-menu__overlay--side { width: var(--iw-menu-panel-width, 18rem); } }\n";

        // Backdrop behind a side panel: hidden by default, faded in via --visible.
        // It starts under the bar, which stays usable and undimmed.
        $css .= ".iw-menu__backdrop { top: var(--iw-menu-bar-height); background-color: rgba(0, 0, 0, 0.5); opacity: 0; pointer-events: none; transition: opacity 0.3s ease; }\n";
        $css .= ".iw-menu__backdrop--visible { opacity: 1; pointer-events: auto; }\n";

        // ─── Dialog states (burger, mobile panels) ────────────────────────────
        // The menu controller only switches classes: every motion lives here, so
        // a project can restyle it and reduced motion can switch it off. A closed
        // panel is `visibility: hidden`, which also takes it out of the focus
        // order. On close, visibility waits for the end of the motion (delayed
        // transition), so no script has to listen for `transitionend`.
        $css .= ".iw-menu__dialog { visibility: hidden; }\n";
        $css .= ".iw-menu__dialog--open { visibility: visible; }\n";
        $css .= ".iw-menu__dialog--fade { opacity: 0; transition: opacity 0.3s ease, visibility 0s linear 0.3s; }\n";
        $css .= ".iw-menu__dialog--fade.iw-menu__dialog--open { opacity: 1; transition: opacity 0.3s ease, visibility 0s; }\n";
        $css .= ".iw-menu__dialog--slide { transition: transform 0.3s ease, visibility 0s linear 0.3s; }\n";
        $css .= ".iw-menu__dialog--slide.iw-menu__dialog--from-top { transform: translateY(-100%); }\n";
        $css .= ".iw-menu__dialog--slide.iw-menu__dialog--from-bottom { transform: translateY(100%); }\n";
        $css .= ".iw-menu__dialog--slide.iw-menu__dialog--from-left { transform: translateX(-100%); }\n";
        $css .= ".iw-menu__dialog--slide.iw-menu__dialog--from-right { transform: translateX(100%); }\n";
        $css .= ".iw-menu__dialog--slide.iw-menu__dialog--open { transform: none; transition: transform 0.3s ease, visibility 0s; }\n";
        // The page under an open panel does not scroll. The room its scrollbar
        // took is given back as padding (width measured by the controller), so
        // the bar does not shift sideways. A reserved gutter would do the same
        // but leave a strip of page background beside a full-screen panel.
        // On <body> rather than <html>: the stylesheet clips body horizontally,
        // and the bar below must be able to reach into that padding.
        $css .= "html.iw-scroll-locked { overflow: hidden; }\n";
        $css .= "html.iw-scroll-locked body { padding-right: var(--iw-scrollbar-compensation, 0px); }\n";
        // The bar keeps the full width, with the same room given back inside
        // it: its content does not move and no strip of page shows beside it.
        $css .= "html.iw-scroll-locked .iw-menu {\n";
        $css .= "  width: calc(100% + var(--iw-scrollbar-compensation, 0px)); padding-right: var(--iw-scrollbar-compensation, 0px); }\n";
        // A chevron that shows an expandable part turns once it is expanded.
        // `rotate` stacks on the `transform` that points the arrow down.
        // The arrows are drawn facing right and turned to their direction. A
        // menu pictogram drawn facing another way is turned back first
        // (--iw-menu-chevron-offset), with the `rotate` property, which adds
        // up with the turn of the direction and with the one on opening.
        $css .= ".iw-menu .iw-nav-arrow { rotate: var(--iw-menu-chevron-offset, 0deg); }\n";
        $css .= ".iw-menu .iw-nav-arrow--down { transition: rotate 0.2s ease; }\n";
        $css .= ".iw-menu [aria-expanded=\"true\"] .iw-nav-arrow--down { rotate: calc(var(--iw-menu-chevron-offset, 0deg) + var(--iw-menu-chevron-open-rotate, 180deg)); }\n";
        // One chevron color per level, the text color of the level when unset.
        $css .= ".iw-menu .iw-menu__text .iw-nav-arrow { color: var(--iw-menu-chevron-color, currentColor); }\n";
        $css .= ".iw-menu .iw-menu__text--level-2 .iw-nav-arrow { color: var(--iw-menu-second-chevron-color, currentColor); }\n";
        $css .= ".iw-menu .iw-menu__text--level-3 .iw-nav-arrow { color: var(--iw-menu-third-chevron-color, currentColor); }\n";
        $css .= ".iw-menu .iw-menu__text--level-4 .iw-nav-arrow { color: var(--iw-menu-fourth-chevron-color, currentColor); }\n";
        $css .= "@media (prefers-reduced-motion: reduce) {\n";
        $css .= "  .iw-menu__dialog, .iw-menu__backdrop, .iw-menu__subpanel,\n";
        $css .= "  .iw-menu__burger-line, .iw-menu .iw-nav-arrow--down { transition-duration: 0s !important; transition-delay: 0s !important; }\n";
        $css .= "}\n";

        // ─── Drill-down panels (burger "panels" mode) ────────────────────────
        // The root panel scrolls in place; each sub-panel is an absolute overlay
        // that slides in from the menu's own direction over the current one.
        // The stack is clipped under the bar: a sub-panel waiting off screen
        // above (slide from the top) sat on the band of the bar, and its
        // level background showed behind the text of the bar.
        $css .= ".iw-menu__panels { position: relative; height: 100%; overflow: hidden; clip-path: inset(var(--iw-menu-panels-offset, var(--iw-menu-bar-height, 4rem)) 0 0 0); }\n";
        $css .= ".iw-menu__panel { height: 100%; overflow-y: auto; }\n";
        $css .= ".iw-menu__panel-body { display: flex; flex-direction: column; }\n";
        // Root panel body clears the navbar with the same offset the sub-panels use.
        $css .= ".iw-menu__panel-body--root { padding-top: var(--iw-menu-panels-offset, var(--iw-menu-bar-height, 4rem)); padding-inline: var(--iw-menu-panel-pad-start) var(--iw-menu-panel-pad-end); }\n";
        // Sub-panel: it starts under the bar rather than sliding beneath it.
        // The burger bar paints no background of its own, so a sub-panel
        // under it showed its level background there, behind the text of the
        // bar. Header stays put, body scrolls.
        $css .= ".iw-menu__subpanel {\n";
        $css .= "  position: absolute; inset: var(--iw-menu-panels-offset, var(--iw-menu-bar-height, 4rem)) 0 0 0;\n";
        $css .= "  display: flex; flex-direction: column;\n";
        $css .= "  background-color: var(--iw-menu-second-bg, var(--iw-menu-bg));\n";
        if ($hasGradient) {
            $css .= "  background-image: {$secondImage};\n";
        }
        $css .= "  transition: transform 0.3s ease, opacity 0.3s ease;\n";
        $css .= "}\n";
        // Each sub-panel paints its level and writes in its text color, the
        // non-linked title included (links carry their level class).
        $css .= ".iw-menu__subpanel--level-2 { color: var(--iw-menu-second-text, var(--iw-menu-text)); }\n";
        $css .= ".iw-menu__subpanel--level-3 { background-color: var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg)));" . $image($thirdImage) . " color: var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text))); }\n";
        $css .= ".iw-menu__subpanel--level-4 { background-color: var(--iw-menu-fourth-bg, var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg))));" . $image($fourthImage) . " color: var(--iw-menu-fourth-text, var(--iw-menu-third-text, var(--iw-menu-second-text, var(--iw-menu-text)))); }\n";
        $css .= ".iw-menu__subpanel .iw-menu__panel-body { flex: 1 1 auto; min-height: 0; overflow-y: auto; padding: 0 var(--iw-menu-panel-pad-end) 1rem var(--iw-menu-panel-pad-start); }\n";
        // Motion — enter side matches the menu slide direction; --active rests at 0.
        $css .= ".iw-menu__panels--from-right .iw-menu__subpanel { transform: translateX(100%); }\n";
        $css .= ".iw-menu__panels--from-left .iw-menu__subpanel { transform: translateX(-100%); }\n";
        $css .= ".iw-menu__panels--from-top .iw-menu__subpanel { transform: translateY(-100%); }\n";
        $css .= ".iw-menu__panels--from-bottom .iw-menu__subpanel { transform: translateY(100%); }\n";
        $css .= ".iw-menu__panels--from-right .iw-menu__subpanel--active,\n";
        $css .= ".iw-menu__panels--from-left .iw-menu__subpanel--active,\n";
        $css .= ".iw-menu__panels--from-top .iw-menu__subpanel--active,\n";
        $css .= ".iw-menu__panels--from-bottom .iw-menu__subpanel--active { transform: translate(0, 0); }\n";
        // Fade variant.
        $css .= ".iw-menu__panels--fade .iw-menu__subpanel { opacity: 0; visibility: hidden; }\n";
        $css .= ".iw-menu__panels--fade .iw-menu__subpanel--active { opacity: 1; visibility: visible; }\n";
        // No animation.
        $css .= ".iw-menu__panels--none .iw-menu__subpanel { transition: none; transform: translateX(100%); }\n";
        $css .= ".iw-menu__panels--none .iw-menu__subpanel--active { transform: translate(0, 0); }\n";
        // Header: back button + (optionally linked) section title, one size up.
        // The header has no vertical padding: the back button carries it, so
        // its tap target spans the full height of the header.
        $css .= ".iw-menu__panel-header { display: flex; align-items: center; gap: 0.5rem; flex-shrink: 0; padding: 0 var(--iw-menu-panel-pad-end) 0 var(--iw-menu-panel-pad-start); border-bottom: 1px solid var(--iw-menu-divider, rgba(255,255,255,0.1)); }\n";
        // Its inline padding is given back, so the arrow lines up with the rows.
        $css .= ".iw-menu__panel-back { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; padding: 1rem 0.5rem; margin-inline-start: -0.5rem; cursor: pointer; }\n";
        // With the parent link in the list, it spans the full row like the
        // entries below, an easy target for a thumb.
        $css .= ".iw-menu__panel-back--full { flex: 1 1 auto; justify-content: flex-start; margin-inline-end: -0.5rem; }\n";
        // The color of its sub-panel level, without hover. A linkable title
        // also carries the level text class, whose :hover signals the link.
        $css .= ".iw-menu__panel-title { color: inherit; font-size: 1.25rem; font-weight: 700; line-height: 1.2; }\n";
        // Parent link in the list: the back button gets a visible label, and
        // the parent page row keeps the weight of the header title it replaces.
        $css .= ".iw-menu__panel-back-label { margin-inline-start: 0.25rem; font-size: 1rem; line-height: 1.2; }\n";
        $css .= ".iw-menu__panel-parent { font-size: 1.25rem; font-weight: 700; line-height: 1.2; }\n";
        // Rows: title on the left, chevron pushed to the right.
        $css .= ".iw-menu__panel-item { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; width: 100%; padding: 0.75rem 0; text-align: left; cursor: pointer; }\n";

        // Skip link (components/_skip_link.html.twig): off screen until it
        // takes the focus, then drawn over the bar in the menu colors swapped,
        // so it stands out from the bar it covers. The shadow comes with the
        // focus: hidden above the window, it still bled into the top of a page
        // under a transparent bar.
        $css .= ".iw-skip-link { position: fixed; top: 0.5rem; left: 1rem; z-index: 100; padding: 0.75rem 1.25rem;\n";
        $css .= "  background-color: var(--iw-menu-text, var(--color-text, #000)); color: var(--iw-menu-bg, var(--color-background, #fff));\n";
        $css .= "  border-radius: var(--border-radius, 0.375rem); font-weight: 600; text-decoration: none;\n";
        $css .= "  transform: translateY(calc(-100% - 1rem)); transition: transform 0.15s ease; }\n";
        $css .= ".iw-skip-link:focus { transform: none; box-shadow: 0 4px 16px -2px rgb(0 0 0 / 0.18); }\n";
        $css .= "@media (prefers-reduced-motion: reduce) { .iw-skip-link { transition: none; } }\n";
        // The target only takes the focus to move the reading position: a ring
        // around the whole page would say nothing more.
        $css .= "#main-content:focus { outline: none; }\n";
        // Social media links: a list whose items stay flex boxes, so the
        // anchors sit exactly where they did before the markup became a list.
        // The reset sits in the base layer so the spacing utilities still apply.
        $css .= "@layer base { .iw-social-links { list-style: none; margin: 0; padding: 0; } }\n";
        $css .= ".iw-social-links > li { display: flex; }\n";
        // Social icons of the bar before or after the language switcher.
        $css .= ".iw-menu__frame .iw-social-links { order: var(--iw-menu-social-order, 0); }\n";
        // The link carries the target size (WCAG 2.5.8), not the icon.
        $css .= ".iw-social-links a { min-width: 1.5rem; min-height: 1.5rem; justify-content: center; }\n";
        // Social media icons - mask-image technique for SVG coloring. One
        // height for all, the width follows the ratio of each file (set by
        // components/_social_links.html.twig), so a tall and a wide logo line
        // up. Without an icon color set, the text color: an unset variable
        // left the mask with no paint at all, and the icon vanished.
        $css .= ".iw-social-icon {\n";
        $css .= "  display: inline-block;\n";
        $css .= "  height: var(--iw-social-icon-size, 1.25rem);\n";
        $css .= "  width: calc(var(--iw-social-icon-size, 1.25rem) * var(--iw-social-icon-ratio, 1));\n";
        $css .= "  background-color: var(--iw-menu-social-media, currentColor);\n";
        $css .= "  -webkit-mask-size: contain;\n";
        $css .= "  mask-size: contain;\n";
        $css .= "  -webkit-mask-repeat: no-repeat;\n";
        $css .= "  mask-repeat: no-repeat;\n";
        $css .= "  -webkit-mask-position: center;\n";
        $css .= "  mask-position: center;\n";
        $css .= "  transition: background-color 0.2s ease;\n";
        $css .= "}\n";
        $css .= ".iw-social-icon--md { --iw-social-icon-size: 1.5rem; }\n";
        $css .= "a:hover > .iw-social-icon { background-color: var(--iw-menu-social-media-hover, var(--iw-menu-social-media, currentColor)); }\n";
        $css .= ".iw-social-text { color: var(--iw-menu-social-media, currentColor); transition: color 0.2s ease; }\n";
        $css .= "a:hover > .iw-social-text { color: var(--iw-menu-social-media-hover, var(--iw-menu-social-media, currentColor)); }\n\n";

        // ─── Links or burger ─────────────────────────────────────────────────
        // Navbar and mega menu switch from their links to the burger under the
        // width set by `collapseAt` (.iw-menu--collapse-*). Written here rather
        // than as Tailwind breakpoints in the templates: a class built from a
        // setting would never reach the Tailwind build.
        // Above its width, a bar that overflows is collapsed all the same by
        // the controller (.iw-menu--collapsed), a full bar being worse than a
        // burger.
        foreach (self::MENU_COLLAPSE_WIDTHS as $name => $width) {
            $below = $width - 0.02;
            $css .= "@media (max-width: {$below}px) { .iw-menu--collapse-{$name} .iw-menu__desktop-only { display: none; } }\n";
            $css .= "@media (min-width: {$width}px) { .iw-menu--collapse-{$name}:not(.iw-menu--collapsed) .iw-menu__mobile-only { display: none; }";
            $css .= " .iw-menu--collapse-{$name}.iw-menu--collapsed .iw-menu__desktop-only { display: none; } }\n";
        }
        // Automatic: the controller measures the bar and sets --collapsed when
        // the links do not fit. Below 768px the burger always wins. Until the
        // controller has measured (--measured), or without JavaScript, the
        // bar behaves as with 1024px.
        $css .= "@media (max-width: 767.98px) { .iw-menu--collapse-auto .iw-menu__desktop-only { display: none; } }\n";
        $css .= "@media (min-width: 768px) and (max-width: 1023.98px) { .iw-menu--collapse-auto:not(.iw-menu--measured) .iw-menu__desktop-only { display: none; } }\n";
        $css .= "@media (min-width: 1024px) { .iw-menu--collapse-auto:not(.iw-menu--measured) .iw-menu__mobile-only { display: none; } }\n";
        $css .= "@media (min-width: 768px) {\n";
        $css .= "  .iw-menu--collapse-auto.iw-menu--measured:not(.iw-menu--collapsed) .iw-menu__mobile-only { display: none; }\n";
        $css .= "  .iw-menu--collapse-auto.iw-menu--collapsed .iw-menu__desktop-only { display: none; }\n";
        $css .= "}\n";
        // A first-level entry stays on one line: a label wrapped on three
        // lines squashed its chevron and hid the overflow instead of showing it.
        $css .= ".iw-menu__desktop-nav > ul > li > .iw-menu__text { white-space: nowrap; }\n";
        // A long dropdown scrolls instead of running off a short screen. Not a
        // level 2 opening a level 3 beside it: the scroll box would clip it.
        $css .= ".iw-menu__dropdown--scroll, .iw-mega-menu__dropdown {\n";
        $css .= "  max-height: calc(100dvh - var(--iw-menu-bar-height, 4rem) - 1rem);\n";
        $css .= "  overflow-y: auto; overscroll-behavior: contain; }\n\n";

        // ─── Bar height ───────────────────────────────────────────────────────
        // One height for the whole menu, resolved from the theme (see
        // generateMenuVariables()). Everything that sits against the bar reads
        // it: the bar itself, the panels opened below it, the dropdowns
        // hanging from it and the page anchors.
        $css .= ":root { --iw-menu-bar-height: var(--iw-menu-bar-height-mobile, 64px); }\n";
        $css .= "@media (min-width: 768px) { :root { --iw-menu-bar-height: var(--iw-menu-bar-height-desktop, 80px); } }\n";
        // A sticky bar would cover the target of an in-page link.
        $css .= "html { scroll-padding-top: var(--iw-menu-bar-height); }\n";
        // The groups of the bar (logo, links, right side) keep a gap between
        // them once the bar is full: bar actions can fill it up.
        $css .= ".iw-menu__bar { height: var(--iw-menu-bar-height); column-gap: var(--iw-menu-bar-gap, 1.5rem); }\n";
        $css .= ".iw-menu__below-bar { top: var(--iw-menu-bar-height); }\n";
        $css .= ".iw-menu__overlay-nav--below-bar { padding-top: var(--iw-menu-bar-height); }\n";
        // A dropdown hangs from the bottom of the bar, not from its button:
        // the button is centred in the bar, so the bottom edge is half the
        // bar below the middle of the button's wrapper.
        $css .= ".iw-menu__bar-dropdown { top: calc(50% + var(--iw-menu-bar-height) / 2); }\n\n";

        // ─── Bar width and links position ─────────────────────────────────────
        // A wide bar leaves the width of the content: it stretches up to the
        // theme value (see generateMenuVariables()), and the logo and the
        // burger move out to the edges. Unlayered, so it beats the Tailwind
        // `container` the frame carries for the default width. The side
        // padding grows on a large screen, where 32px against the edge of the
        // window reads as cramped.
        $css .= ".iw-menu--wide .iw-menu__container { max-width: var(--iw-menu-frame-max, none); }\n";
        $css .= "@media (min-width: 1280px) { .iw-menu--wide .iw-menu__container { padding-inline: var(--iw-menu-frame-padding-wide, 3rem); } }\n";
        // Centred links sit in the middle of the page, not in the space left
        // between the logo and the right-hand group: three columns whose sides
        // share what remains equally. A side wider than its share keeps its
        // content (max-content) and pushes the links off centre rather than
        // overlapping them, and the bar then overflows, which is what the
        // automatic switch to the burger measures. Named areas, so a hidden
        // group (the links of a collapsed bar) leaves the others in place.
        $css .= "@media (min-width: 768px) {\n";
        $css .= "  .iw-menu--links-center .iw-menu__bar { display: grid; grid-template-columns: minmax(max-content, 1fr) auto minmax(max-content, 1fr); grid-template-areas: \"start links end\"; }\n";
        $css .= "  .iw-menu--links-center .iw-menu__bar-start { grid-area: start; justify-self: start; }\n";
        $css .= "  .iw-menu--links-center .iw-menu__bar-links { grid-area: links; margin-inline: 0; }\n";
        $css .= "  .iw-menu--links-center .iw-menu__bar-end { grid-area: end; justify-self: end; }\n";
        $css .= "}\n";
        // Below md the burger actions moved out of the right-hand group still
        // sit against it, at the spacing of that group (gap-3) rather than at
        // the wider gap between groups. The links of a navbar are hidden there.
        $css .= "@media (max-width: 767.98px) { .iw-menu__bar-links:not(.iw-menu__desktop-only) + .iw-menu__bar-end { margin-left: calc(0.75rem - var(--iw-menu-bar-gap, 1.5rem)); } }\n\n";

        // ─── Menu buttons ─────────────────────────────────────────────────────
        // A page button is sized for a page: at the theme padding it can be
        // taller than the bar itself. Inside the menu, the button keeps its
        // style (colors, border, radius) but takes the menu's own size, by
        // redefining the variables the button rule reads. Utilities cannot do
        // it: the button rules are unlayered and beat any Tailwind class.
        $css .= ".iw-menu .iw-menu__button { ";
        $css .= "--iw-button-padding-y: var(--iw-menu-button-padding-y, 0.625rem); ";
        $css .= "--iw-button-padding-x: var(--iw-menu-button-padding-x, 1.25rem); ";
        $css .= "font-size: var(--iw-menu-button-font-size, 0.875rem); line-height: 1.25rem; white-space: nowrap; }\n";
        // Full-width variant, for the mobile panel
        $css .= ".iw-menu .iw-menu__button--block { display: block; text-align: center; white-space: normal; }\n\n";
        // ─── Bar actions ──────────────────────────────────────────────────────
        // The links of the iw_theme_menu_actions snippet (menu/_bar_actions).
        // In the bar, a row that never stretches the bar: the buttons take
        // the menu size above. An action shown in the bar above a width and
        // in the panel below it carries `--wide-only` or `--narrow-only`. On
        // the burger, the width is the theme setting (.iw-menu--actions-at-*),
        // navbar and mega menu use their own collapse classes instead.
        $css .= ".iw-menu__actions { display: flex; align-items: center; gap: var(--iw-menu-actions-gap, 0.75rem); margin: 0; padding: 0; list-style: none; }\n";
        // An action keeps its label on one line and its width: a full bar
        // squeezed a trigger onto two lines.
        $css .= ".iw-menu__actions > li { display: flex; align-items: center; flex-shrink: 0; }\n";
        $css .= ".iw-menu__action-trigger { white-space: nowrap; }\n";
        foreach (self::MENU_COLLAPSE_WIDTHS as $name => $width) {
            $below = $width - 0.02;
            $css .= "@media (max-width: {$below}px) { .iw-menu--actions-at-{$name} .iw-menu__wide-only { display: none; } }\n";
            $css .= "@media (min-width: {$width}px) { .iw-menu--actions-at-{$name} .iw-menu__narrow-only { display: none; } }\n";
        }
        // In the open panel, a column of full-width buttons under the links.
        $css .= ".iw-menu__actions--panel { flex-direction: column; align-items: stretch; gap: var(--iw-menu-actions-panel-gap, 0.75rem); padding-top: 1.5rem; padding-bottom: 1.5rem; }\n";
        $css .= ".iw-menu__actions--panel > li { display: block; }\n";
        // A dropdown of the bar hangs from its trigger, like the language list.
        $css .= ".iw-menu__action-dropdown { position: relative; }\n";
        $css .= ".iw-menu__action-dropdown-list { right: 0; margin: 0; list-style: none; }\n";
        // A list hanging from a button of the bar (language, action) is as wide
        // as its content and never narrower than its button. A fixed minimum
        // left two language codes in a box twice as wide as the button, and
        // without `max-content` the positioned list would take the width of
        // its button and wrap a longer label.
        $css .= ".iw-menu__lang-panel, .iw-menu__action-dropdown-list { width: max-content; min-width: 100%; max-width: calc(100vw - 2rem); }\n";
        $css .= ".iw-menu__lang-panel a, .iw-menu__action-dropdown-item { white-space: nowrap; }\n";
        // The bar has no room for a language name on a phone: the switcher
        // shows the code there (menu/_language_switcher.html.twig).
        $css .= ".iw-menu__lang-current--code { display: none; }\n";
        $css .= "@media (max-width: 767.98px) { .iw-menu__lang-current--full { display: none; } .iw-menu__lang-current--code { display: inline; } }\n";
        // Opened from a pictogram alone, the list is far wider than its
        // trigger: hung from its right edge it ran under the next button.
        // Centred under the pictogram, it reads as its own.
        $css .= ".iw-menu__action-dropdown--compact > .iw-menu__action-dropdown-list { right: auto; left: 50%; transform: translateX(-50%); }\n";
        // On a phone the pictogram sits against the right edge of the bar,
        // where a centred list would run off the screen: hung from the edge.
        $css .= "@media (max-width: 767.98px) { .iw-menu__action-dropdown--compact > .iw-menu__action-dropdown-list { right: 0; left: auto; transform: none; } }\n";
        $css .= ".iw-menu__action-dropdown-item { display: flex; align-items: center; gap: 0.5rem; }\n";
        // Opened in the panel, the list reads as a group: a title, its links.
        $css .= ".iw-menu__action-group-title { display: block; font-weight: 600; margin-bottom: 0.25rem; }\n";
        $css .= ".iw-menu__action-group-list { margin: 0; padding: 0; list-style: none; }\n\n";

        // ─── Mega menu (sub-namespace iw-mega-menu) ──────────────────────────
        // Dropdown panel
        $css .= ".iw-mega-menu__dropdown { background-color: var(--iw-menu-second-bg, var(--iw-menu-bg));" . $image($secondImage) . ' ';
        $css .= "border-top: 1px solid var(--iw-menu-divider, rgba(0,0,0,0.1)); }\n";
        // Featured column
        // Fourth level under its link in a column: the rule ties it to its
        // parent, in the text color of the panel at 25%.
        $css .= ".iw-mega-menu__sublist { border-left: 1px solid var(--iw-mega-menu-rule, color-mix(in srgb, var(--iw-menu-second-text, var(--iw-menu-text)) 25%, transparent)); }\n";
        $css .= ".iw-mega-menu__featured { background-color: var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg)));" . $image($thirdImage) . ' ';
        $css .= "border-radius: var(--border-radius); padding: 1.5rem; }\n";
        // Image card (radius by default for consistent hover shadow)
        $css .= ".iw-mega-menu__card { border-radius: var(--border-radius); overflow: hidden; ";
        $css .= "transition: transform 0.2s ease, box-shadow 0.2s ease; }\n";
        $css .= ".iw-mega-menu__card:hover { transform: translateY(-2px); ";
        $css .= "box-shadow: 0 4px 12px rgba(0,0,0,0.1); }\n";
        $css .= ".iw-mega-menu__card img { width: 100%; height: auto; object-fit: cover; ";
        $css .= "border-radius: var(--border-imageRadius, var(--border-radius)); }\n";
        // Card with background modifier: radius on card, overflow clips image, no image radius
        $css .= ".iw-mega-menu__card--bg { background-color: var(--iw-menu-third-bg, var(--iw-menu-second-bg, var(--iw-menu-bg)));" . $image($thirdImage) . ' ';
        $css .= "border-radius: var(--border-radius); overflow: hidden; }\n";
        $css .= ".iw-mega-menu__card--bg img { border-radius: 0; }\n";
        // Featured image (uses theme image radius)
        $css .= ".iw-mega-menu__featured img { width: 100%; height: auto; object-fit: cover; ";
        $css .= "border-radius: var(--border-imageRadius, var(--border-radius)); }\n";
        // Column grid (1 to 5 columns) with responsive breakpoints
        for ($i = 1; $i <= 5; $i++) {
            $css .= ".iw-mega-menu__grid--cols-{$i} { display: grid; gap: 2rem; ";
            $css .= "grid-template-columns: repeat({$i}, 1fr); }\n";
        }
        // Responsive: 3 columns → 2 under 900px
        $css .= "@media (max-width: 900px) {\n";
        $css .= "  .iw-mega-menu__grid--cols-3 { grid-template-columns: repeat(2, 1fr); }\n";
        $css .= "}\n";
        // Responsive: 4-5 columns → 3 under 1024px, then 1 under 768px. Two
        // columns made each image card half the panel wide, and a portrait
        // card then ran taller than the screen.
        $css .= "@media (max-width: 1024px) {\n";
        $css .= "  .iw-mega-menu__grid--cols-4 { grid-template-columns: repeat(3, 1fr); }\n";
        $css .= "  .iw-mega-menu__grid--cols-5 { grid-template-columns: repeat(3, 1fr); }\n";
        $css .= "}\n";
        $css .= "@media (max-width: 768px) {\n";
        $css .= "  .iw-mega-menu__grid--cols-3,\n";
        $css .= "  .iw-mega-menu__grid--cols-4,\n";
        $css .= "  .iw-mega-menu__grid--cols-5 { grid-template-columns: 1fr; }\n";
        $css .= "}\n";

        // Horizontal card layout (image + text side by side)
        $css .= ".iw-mega-menu__card--horizontal { display: flex; align-items: center; }\n";
        $css .= ".iw-mega-menu__card--horizontal img { width: 40%; flex-shrink: 0; }\n";
        // An image carrying a credit or an AI label is wrapped (`.iw-media`,
        // see _image.html.twig): the wrapper takes the column, the image fills it.
        $css .= ".iw-mega-menu__card--horizontal > .iw-media { width: 40%; flex-shrink: 0; }\n";
        $css .= ".iw-mega-menu__card--horizontal > .iw-media img { width: 100%; }\n";
        $css .= ".iw-mega-menu__card--horizontal .iw-mega-menu__card-body { flex: 1; }\n";
        $css .= ".iw-mega-menu__card--img-right { flex-direction: row-reverse; }\n";
        // Horizontal featured layout (image + content side by side)
        $css .= ".iw-mega-menu__featured--horizontal { display: flex; align-items: flex-start; gap: 1.5rem; }\n";
        $css .= ".iw-mega-menu__featured--horizontal img { width: 45%; flex-shrink: 0; }\n";
        $css .= ".iw-mega-menu__featured--horizontal > .iw-media { width: 45%; flex-shrink: 0; }\n";
        $css .= ".iw-mega-menu__featured--horizontal > .iw-media img { width: 100%; }\n";
        // Space under a stacked featured image, on the image or on its wrapper:
        // on the image inside a wrapper, the notices would sit in the margin.
        $css .= ".iw-mega-menu__featured:not(.iw-mega-menu__featured--horizontal) > picture > img, ";
        $css .= ".iw-mega-menu__featured:not(.iw-mega-menu__featured--horizontal) > .iw-media { margin-bottom: 1rem; }\n";
        $css .= ".iw-mega-menu__featured--horizontal .iw-mega-menu__featured-body { flex: 1; }\n";
        $css .= ".iw-mega-menu__featured--img-right { flex-direction: row-reverse; }\n";
        $css .= "\n";

        return $css;
    }

    /**
     * Generate CSS classes for button variants.
     *
     * Each variant produces a base .iw-button--<variant> rule plus a :hover rule.
     * Hover effects (shadow, transform, opacity, duration, easing, background)
     * are resolved via ButtonEffectCatalog so the mapping table can evolve
     * independently of this compiler. Animated effects (glow-pulse-* and the
     * pulse-bg background effect) emit @keyframes globally and reference them
     * with an animation rule on :hover.
     *
     * @param array<string, mixed> $buttons Button token values
     *
     * @return string CSS class declarations
     */
    private function generateButtonClasses(array $buttons): string
    {
        $css = "/* Button classes */\n";

        // Shared @keyframes emitted once for any variant that uses an animated
        // glow shadow (small footprint, harmless when unused).
        $css .= ButtonEffectCatalog::buildSharedKeyframes();

        // Per-button @keyframes emitted only when bg-pulse is configured.
        $layerPulse = false;
        foreach ($buttons as $props) {
            if (!is_array($props) || !isset($props['slug'])) {
                continue;
            }
            $variant = $props['slug'];
            $bgEffectKey = $this->buttonBgEffect($props);
            if (ButtonEffectCatalog::bgEffectNeedsKeyframes($bgEffectKey)) {
                $css .= ButtonEffectCatalog::buildBgPulseKeyframes($variant);
            }
            $layerPulse = $layerPulse || self::BG_EFFECT_LAYER_PULSE === $bgEffectKey;
        }
        if ($layerPulse) {
            $css .= "@keyframes iw-button-layer-pulse {\n  0%, 100% { opacity: 0; }\n  50% { opacity: 1; }\n}\n";
        }
        $css .= "\n";

        // Global padding fallback (used when the button compiles before vars apply)
        $global = $this->buttonsGlobal;
        $paddingX = isset($global['paddingX']) ? (string) $global['paddingX'] : '1.5rem';
        $paddingY = isset($global['paddingY']) ? (string) $global['paddingY'] : '0.75rem';

        $first = null;
        foreach ($buttons as $props) {
            if (!is_array($props) || !isset($props['slug'])) {
                continue;
            }

            $first ??= $props;
            $css .= $this->generateOneButtonClass(
                ".iw-button--{$props['slug']}",
                (string) $props['slug'],
                $props,
                $paddingX,
                $paddingY,
            );
        }

        // A button with no style of its own renders `iw-button--variant`, which
        // the variant rules paint. Outside a variant - a block that has none, a
        // menu, a component - nothing would paint it, so it falls back here to
        // the theme's first button. One class against the two of the variant
        // rule, so the variant still wins wherever there is one.
        //
        // The alias is not a slug: every theme names its own buttons, and a
        // hard-coded "primary" is exactly the bug this replaces.
        if (null !== $first) {
            $css .= $this->generateOneButtonClass(
                '.iw-button--variant',
                (string) $first['slug'],
                $first,
                $paddingX,
                $paddingY,
            );
        }

        return $css;
    }

    /**
     * Generate the ::before overlay rule for slide-* and gradient-shift bg effects.
     *
     * Returns an empty string for "none" and "pulse-bg" (which use a keyframes
     * animation directly on :hover instead of an overlay). The pseudo-element
     * sits at z-index -1 so the button content remains visible on top.
     *
     * @param string $baseSelector The selector that targets the button (e.g. ".iw-button--primary")
     * @param string $variant      The variant key (primary/secondary/accent), used in CSS var refs
     * @param string $bgEffectKey  The configured bg effect key
     * @param string $duration     Resolved CSS duration
     * @param string $easing       Resolved CSS easing function
     *
     * @return string CSS rules for ::before and :hover::before, or empty string
     */
    private function generateButtonBgEffectBefore(string $baseSelector, string $variant, string $bgEffectKey, string $duration, string $easing): string
    {
        $layer = \in_array($bgEffectKey, self::BG_LAYER_EFFECTS, true);
        if (!$layer && (!ButtonEffectCatalog::isActiveBgEffect($bgEffectKey) || 'pulse-bg' === $bgEffectKey)) {
            return '';
        }

        $css = "{$baseSelector}::before {\n";
        $css .= "  content: \"\";\n";
        $css .= "  position: absolute;\n";
        $css .= "  inset: 0;\n";
        $css .= "  z-index: -1;\n";

        if ($layer) {
            // The hover background, gradient or color, painted on a layer
            // whose opacity moves: a background-image cannot be transitioned,
            // its layer can. Same duration and easing as every other button,
            // so a gradient button fades like a plain one.
            $css .= "  background-color: var(--iw-button-{$variant}-hover-bg);\n";
            $css .= "  background-image: var(--iw-button-{$variant}-hover-bg-image, none);\n";
            $css .= "  opacity: 0;\n";
            if (self::BG_EFFECT_FADE === $bgEffectKey) {
                $css .= "  transition: opacity {$duration} {$easing};\n";
                $css .= "}\n";
                $css .= "{$baseSelector}:hover::before {\n";
                $css .= "  opacity: 1;\n";
            } else {
                $css .= "}\n";
                $css .= "{$baseSelector}:hover::before {\n";
                $css .= "  animation: iw-button-layer-pulse 2s ease-in-out infinite;\n";
            }
            $css .= "}\n";

            return $css;
        }

        if ('gradient-shift' === $bgEffectKey) {
            // Gradient overlay that fades in on hover for a smooth color transition.
            // Opacity is clamped to [0, 1] so even a "bounce" easing stays well-behaved.
            $css .= "  background-image: linear-gradient(135deg, var(--iw-button-{$variant}-hover-bg, var(--color-primary)), var(--color-accent));\n";
            $css .= "  opacity: 0;\n";
            $css .= "  transition: opacity {$duration} {$easing};\n";
            $css .= "}\n";
            $css .= "{$baseSelector}:hover::before {\n";
            $css .= "  opacity: 1;\n";
            $css .= "}\n";

            return $css;
        }

        // slide-right / slide-left / slide-up: solid hoverBg overlay that translates in.
        // The slide always uses ease-out: a "bounce" easing here would make the
        // overlay overshoot the button boundaries (curve goes outside [0, 1]),
        // breaking the illusion of a clean fill. The bounce easing remains in
        // effect for the button's own transform (.iw-button-- transition).
        $css .= "  background-color: var(--iw-button-{$variant}-hover-bg);\n";
        if (null !== $this->buttonHoverImage($variant)) {
            $css .= "  background-image: var(--iw-button-{$variant}-hover-bg-image, none);\n";
        }
        $initial = match ($bgEffectKey) {
            'slide-right' => 'translateX(-100%)',
            'slide-left' => 'translateX(100%)',
            'slide-up' => 'translateY(100%)',
            default => 'translateX(-100%)',
        };
        $css .= "  transform: {$initial};\n";
        $css .= "  transition: transform {$duration} ease-out;\n";
        $css .= "}\n";
        $css .= "{$baseSelector}:hover::before {\n";
        $css .= "  transform: translate(0, 0);\n";
        $css .= "}\n";

        return $css;
    }

    /**
     * Paint the label of a button with a gradient text color.
     *
     * Clipped to the label rather than the button, whose own background the
     * clip would take away. The button keeps the fallback as its color, which
     * its pictogram follows. The hover text color takes over on hover, as a
     * gradient or with the fill given back.
     *
     * @param string               $selector The button selector
     * @param array<string, mixed> $props    The button definition
     *
     * @return string The rules, empty when neither text color is a gradient
     */
    private function buttonLabelGradient(string $selector, array $props): string
    {
        $text = $this->paintImage($props['text'] ?? null);
        $hover = $this->paintImage($props['hoverText'] ?? null);
        if (null === $text && null === $hover) {
            return '';
        }

        $css = null !== $text ? self::textGradientRule("{$selector} .iw-button__label", $text) : '';
        if (null !== $hover) {
            $css .= self::textGradientRule("{$selector}:hover .iw-button__label", $hover);
        } elseif (isset($props['hoverText'])) {
            $css .= "{$selector}:hover .iw-button__label {\n  background-image: none;\n  -webkit-text-fill-color: currentColor;\n}\n";
        }

        return $css;
    }

    /**
     * Background effect a gradient button falls back on when it has none.
     */
    private const BG_EFFECT_FADE = 'fade';

    /**
     * The pulse effect, moved onto a layer when a gradient is involved.
     */
    private const BG_EFFECT_LAYER_PULSE = 'pulse-layer';

    /**
     * Effects painting the hover background on the ::before layer.
     *
     * @var list<string>
     */
    private const BG_LAYER_EFFECTS = [self::BG_EFFECT_FADE, self::BG_EFFECT_LAYER_PULSE];

    /**
     * Button slugs whose hover background is a gradient, for this compile.
     *
     * @var array<string, string>
     */
    private array $buttonHoverImages = [];

    /**
     * The background effect a button actually renders with.
     *
     * The configured one, except where a gradient is involved: a
     * background-image cannot be transitioned or animated, so a gradient
     * button with no effect would change at once on hover while a plain one
     * fades. It gets a fade instead, on a layer, with no setting to turn on.
     * The pulse moves onto the same layer for the same reason. The slides
     * already paint a layer and keep their effect.
     *
     * @param array<string, mixed> $props The button definition
     *
     * @return string The effect key
     */
    private function buttonBgEffect(array $props): string
    {
        $configured = (string) ($props['hoverBgEffect'] ?? ButtonEffectCatalog::DEFAULT_BG_EFFECT);
        $bgImage = isset($props['bg']) ? $this->paintImage($props['bg']) : null;
        $hoverImage = isset($props['hoverBg']) ? $this->paintImage($props['hoverBg']) : null;
        if (null !== $hoverImage && isset($props['slug'])) {
            $this->buttonHoverImages[(string) $props['slug']] = $hoverImage;
        }
        if (null === $bgImage && null === $hoverImage) {
            return $configured;
        }

        if (!isset($props['hoverBg'])) {
            return $configured;
        }
        if ('pulse-bg' === $configured) {
            return self::BG_EFFECT_LAYER_PULSE;
        }

        return ButtonEffectCatalog::isActiveBgEffect($configured) ? $configured : self::BG_EFFECT_FADE;
    }

    /**
     * The hover gradient of a button, when it has one.
     *
     * @param string $slug The button slug
     *
     * @return string|null The CSS image, or null for a color
     */
    private function buttonHoverImage(string $slug): ?string
    {
        return $this->buttonHoverImages[$slug] ?? null;
    }

    /**
     * Generate the :hover rule for a button variant.
     *
     * Composes hover declarations from props (colors, border) and from the
     * resolved hover-effect axes (shadow, transform, opacity, bg effect).
     * Animated effects (pulse-bg, glow-pulse-*) emit a single composite
     * `animation` declaration so multiple keyframes can run together.
     *
     * @param string               $baseSelector  Selector for the button (e.g. ".iw-button--primary")
     * @param string               $variant       Variant key used in animation names
     * @param array<string, mixed> $props         Variant token values
     * @param string               $bgEffectKey   The configured background effect key
     *
     * @return string CSS rule for the :hover state
     */
    private function generateButtonHoverRules(string $baseSelector, string $variant, array $props, string $bgEffectKey): string
    {
        $shadowKey = (string) ($props['hoverShadow'] ?? ButtonEffectCatalog::DEFAULT_SHADOW);
        $shadowAnimated = ButtonEffectCatalog::isShadowAnimated($shadowKey);

        // Collect any animations driven by this variant's hover effects.
        $animations = [];
        if ('pulse-bg' === $bgEffectKey) {
            $animations[] = "iw-button-{$variant}-bg-pulse 2s ease-in-out infinite";
        }
        if (ButtonEffectCatalog::isActiveShadow($shadowKey) && $shadowAnimated) {
            $shadowAnim = ButtonEffectCatalog::resolveShadowAnimation($shadowKey);
            if (null !== $shadowAnim) {
                $animations[] = "{$shadowAnim} 2s ease-in-out infinite";
            }
        }

        $css = "{$baseSelector}:hover {\n";

        // hoverBg is owned by the bg-effect rendering when configured:
        //   - slide-* / gradient-shift: the ::before overlay carries the hoverBg color
        //   - pulse-bg: the @keyframes animation swaps bg <-> hoverBg
        // Emitting `background-color: hoverBg` in parallel would tint the
        // underlying button while the overlay is mid-slide, masking the effect
        // (the overlay and the now-tinted bg merge into a single flat color
        // before the slide finishes). Only emit it when no bg-effect is active.
        if (!ButtonEffectCatalog::isActiveBgEffect($bgEffectKey) && !\in_array($bgEffectKey, self::BG_LAYER_EFFECTS, true) && isset($props['hoverBg'])) {
            $css .= "  background-color: {$this->resolveColorValue((string) $props['hoverBg'])};\n";
        }
        if (isset($props['hoverText'])) {
            $css .= "  color: {$this->resolveColorValue((string) $props['hoverText'])};\n";
        }
        if (isset($props['hoverBorder']) && 'none' !== $props['hoverBorder']) {
            $css .= "  border-color: {$this->resolveColorValue((string) $props['hoverBorder'])};\n";
        }
        // Static box-shadow only when the configured shadow is non-animated.
        if (ButtonEffectCatalog::isActiveShadow($shadowKey) && !$shadowAnimated) {
            $css .= '  box-shadow: ' . ButtonEffectCatalog::resolveShadow($shadowKey) . ";\n";
        }
        $transformKey = (string) ($props['hoverTransform'] ?? ButtonEffectCatalog::DEFAULT_TRANSFORM);
        if (ButtonEffectCatalog::isActiveTransform($transformKey)) {
            $css .= '  transform: ' . ButtonEffectCatalog::resolveTransform($transformKey) . ";\n";
        }
        $opacityKey = (string) ($props['hoverOpacity'] ?? ButtonEffectCatalog::DEFAULT_OPACITY);
        if (ButtonEffectCatalog::isActiveOpacity($opacityKey)) {
            $css .= '  opacity: ' . ButtonEffectCatalog::resolveOpacity($opacityKey) . ";\n";
        }
        if (!empty($animations)) {
            $css .= '  animation: ' . implode(', ', $animations) . ";\n";
        }
        $css .= "}\n\n";

        return $css;
    }

    /**
     * Publish the footer colors as `--iw-footer-*` custom properties.
     *
     * Written on :root rather than on `.iw-footer`, so that a project zone
     * redefining one of them (on its own wrapper, or on the footer itself)
     * wins by proximity, without having to beat the specificity of a rule.
     * An empty color is left out: `--x: ;` is a valid, empty value that would
     * make the fallback of every `var()` reading it unreachable.
     *
     * @param array<string, mixed> $footerConfig The theme's footer configuration
     *
     * @return string CSS declarations, inside :root
     */
    private function generateFooterVariables(array $footerConfig): string
    {
        $colors = \is_array($footerConfig['colors'] ?? null) ? $footerConfig['colors'] : [];

        $declarations = '';
        foreach (self::FOOTER_COLOR_VAR_SUFFIX as $key => $suffix) {
            $resolved = $this->menuColorOrNull($colors[$key] ?? null);
            if (null === $resolved) {
                continue;
            }
            $image = 'bg' === $key ? $this->paintImage($colors[$key]) : null;
            if (null !== $image) {
                $resolved = $this->resolvePaint(trim((string) $colors[$key]))['color'];
            }
            $declarations .= "  --iw-footer-{$suffix}: {$resolved};\n";
            if (null !== $image) {
                $declarations .= "  --iw-footer-{$suffix}-image: {$image};\n";
            }
        }

        return '' === $declarations ? '' : "  /* Footer colors */\n" . $declarations;
    }

    /**
     * Generate the .iw-footer* component classes.
     *
     * Emitted as plain (unlayered) CSS. Only properties that would otherwise
     * lose the cascade against the theme's unlayered element rules live here:
     * colors, font-size (headings/base), the muted opacity treatment, link
     * hover, the auto-fit column grid and the divider. Layout
     * (flex/gap/padding/container) stays on Tailwind utilities in the footer
     * partials.
     *
     * Colors read the `--iw-footer-*` properties of generateFooterVariables(),
     * each falling back to what the footer inherits when left empty.
     *
     * Muting (the `mutedText` setting, on unless switched off) dims the
     * secondary text, the links at rest and the divider with an opacity, each
     * one overridable through its `--iw-footer-*-opacity` property. Switched
     * off, every color shows as picked. The divider stays dimmed while it has
     * no color of its own, since a full-strength currentColor rule is not a
     * separator anymore.
     *
     * @param array<string, mixed> $footerConfig The theme's footer configuration
     *
     * @return string CSS declarations
     */
    private function generateFooterClasses(array $footerConfig = []): string
    {
        $css = "\n/* Footer component classes */\n";

        $muted = false !== ($footerConfig['mutedText'] ?? true);
        $colors = \is_array($footerConfig['colors'] ?? null) ? $footerConfig['colors'] : [];
        $hasDivider = null !== $this->menuColorOrNull($colors['divider'] ?? null);
        $opacity = static fn (string $name, string $value): string => $muted
            ? " opacity: var(--iw-footer-{$name}-opacity, {$value});"
            : '';

        // Surface and running text. Paragraphs and list items inherit it.
        $css .= ".iw-footer { background-color: var(--iw-footer-bg, transparent); color: var(--iw-footer-text, inherit); }\n";
        if (null !== $this->paintImage($colors['bg'] ?? null)) {
            $css .= ".iw-footer { background-image: var(--iw-footer-bg-image); }\n";
        }

        // Brand — logo capped by a configurable max-height (keeps aspect ratio,
        // never upscales a small logo). Width auto + max-width guard for narrow columns.
        $logoHeight = (int) ($footerConfig['logoHeight'] ?? 40);
        if ($logoHeight < 8) {
            $logoHeight = 40;
        }
        $css .= ".iw-footer__logo { max-height: {$logoHeight}px; width: auto; max-width: 100%; }\n";
        // Vector logos need a firm height: an SVG carrying only a viewBox has no
        // intrinsic size and collapses to 0x0 under a bare max-height. The
        // --vector modifier is applied by the footer Twig partials, which know
        // the media's mime type.
        $css .= ".iw-footer__logo--vector { height: {$logoHeight}px; object-fit: contain; }\n";
        // The site name sits inside the brand link, so it takes the link colors.
        $css .= ".iw-footer__site-name { font-size: 1.0625rem; font-weight: 600; letter-spacing: -0.01em; line-height: 1.2; }\n";
        $css .= '.iw-footer__tagline { font-size: 0.875rem; line-height: 1.6;' . $opacity('tagline', '0.7') . " }\n";

        // Column titles (plain labels) + page links
        $css .= '.iw-footer__col-title { font-size: 0.6875rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.08em; margin-bottom: 0.85rem; color: var(--iw-footer-title, inherit);' . $opacity('title', '0.55') . " }\n";
        $css .= ".iw-footer__links { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 0.6rem; }\n";
        $css .= '.iw-footer__links a { font-size: 0.875rem; line-height: 1.4; text-decoration: none;' . $opacity('link', '0.75') . " transition: opacity 0.2s ease, color 0.2s ease; }\n";

        // Every link of the footer, buttons aside. (0,1,1) on purpose: enough
        // to beat the site-wide `a` rule, and no more, so a project rule such
        // as `.my-zone a` still wins.
        $css .= ".iw-footer a:where(:not([class*=\"iw-button--\"])) { color: var(--iw-footer-link, inherit); }\n";
        $css .= ".iw-footer a:where(:not([class*=\"iw-button--\"])):is(:hover, :focus-visible) { color: var(--iw-footer-link-hover, var(--iw-footer-link, inherit)); }\n";
        $css .= ".iw-footer a:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }\n";

        // Auto-fit column grid — adapts to any number of editor-defined columns
        $css .= ".iw-footer__nav { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 2rem; }\n";

        // Inline nav row (centered / minimal layouts)
        $css .= ".iw-footer__nav-inline { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 1.5rem; list-style: none; margin: 0; padding: 0; }\n";
        $css .= '.iw-footer__nav-inline a { font-size: 0.875rem; text-decoration: none;' . $opacity('link', '0.75') . " transition: opacity 0.2s ease, color 0.2s ease; }\n";
        if ($muted) {
            $css .= ".iw-footer__links a:is(:hover, :focus-visible),\n";
            $css .= ".iw-footer__nav-inline a:is(:hover, :focus-visible) { opacity: 1; }\n";
        }

        // Copyright + divider
        $css .= '.iw-footer__copyright { font-size: 0.8125rem;' . $opacity('copyright', '0.55') . " }\n";
        // "Manage cookies": a button reading as a link of the footer, and the
        // message shown below it when the cookie manager does not answer.
        $css .= ".iw-footer__consent { margin-inline-start: 0.75rem; }\n";
        $css .= ".iw-footer__consent-link { appearance: none; background: none; border: 0; padding: 0; font: inherit; color: var(--iw-footer-link, inherit); text-decoration: underline; text-underline-offset: 0.2em; cursor: pointer; }\n";
        $css .= ".iw-footer__consent-link:is(:hover, :focus-visible) { color: var(--iw-footer-link-hover, var(--iw-footer-link, inherit)); }\n";
        $css .= ".iw-footer__consent-link:focus-visible { outline: 2px solid currentColor; outline-offset: 2px; }\n";
        $css .= ".iw-footer__consent-notice:not(:empty) { display: block; margin-top: 0.5rem; }\n";
        $dividerOpacity = $muted || !$hasDivider ? ' opacity: var(--iw-footer-divider-opacity, 0.12);' : '';
        $css .= ".iw-footer__divider { border: 0; height: 1px; background-color: var(--iw-footer-divider, currentColor);{$dividerOpacity} }\n";

        // Social list. Each <li> is a flex box so the icon is vertically
        // centered on the row (a list-item <li> keeps a baseline offset that
        // pushes the icon off-center relative to the text links).
        $css .= ".iw-footer__social { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem; list-style: none; margin: 0; padding: 0; }\n";
        $css .= ".iw-footer__social li { display: flex; }\n";

        // Social icons follow the footer rather than the menu social colors.
        // Each selector outranks its site-wide counterpart from
        // generateMenuClasses() by one class.
        $social = 'var(--iw-footer-social, var(--iw-footer-link, currentColor))';
        $socialHover = 'var(--iw-footer-social-hover, var(--iw-footer-link-hover, ' . $social . '))';
        $css .= ".iw-footer .iw-social-icon { background-color: {$social}; }\n";
        $css .= ".iw-footer a:is(:hover, :focus-visible) > .iw-social-icon { background-color: {$socialHover}; }\n";
        $css .= ".iw-footer .iw-social-text { color: {$social}; }\n";
        $css .= ".iw-footer a:is(:hover, :focus-visible) > .iw-social-text { color: {$socialHover}; }\n";

        return $css . "\n";
    }

    /**
     * Generate the .iw-form__field utility class for form inputs.
     *
     * Provides base layout styling (width, padding, radius, border) and
     * uses --iw-form-* CSS custom properties for colors so that form fields
     * automatically adapt to the active block variant.
     *
     * @return string CSS declarations
     */
    private function generateFormFieldClass(): string
    {
        $css = "/* ── Forms — SuluFormBundle integration (BEM strict) ── */\n";
        $css .= "/* .iw-form, .iw-form__submit, .iw-form__actions and .iw-form__label--required\n";
        $css .= "   are pure override hooks (present in the DOM, no default styling). */\n";

        $css .= "/* Layout grid — targets both the form and the Symfony-generated wrapper div */\n";
        $css .= ".iw-form__grid,\n";
        $css .= ".iw-form__grid > div {\n";
        $css .= "  display: flex;\n";
        $css .= "  flex-wrap: wrap;\n";
        $css .= "  gap: 1rem 1.25rem;\n";
        $css .= "}\n";

        // Column base + width modifiers using flex-basis (gap-aware).
        // Base is full width on mobile; width modifiers only kick in at md.
        $css .= ".iw-form__col { flex: 0 0 100%; min-width: 0; }\n";

        // Responsive: column widths activate at md breakpoint.
        // Each basis subtracts the share of the 1.25rem column gap that this
        // fraction has to give up, so a full row adds up to exactly 100%:
        // reduction = gap * (1 - fraction).
        $css .= "@media (min-width: 768px) {\n";
        $css .= "  .iw-form__col--half { flex: 0 0 calc(50% - 0.625rem); }\n";
        $css .= "  .iw-form__col--third { flex: 0 0 calc(33.333% - 0.834rem); }\n";
        $css .= "  .iw-form__col--two-third { flex: 0 0 calc(66.666% - 0.417rem); }\n";
        $css .= "  .iw-form__col--quarter { flex: 0 0 calc(25% - 0.938rem); }\n";
        $css .= "  .iw-form__col--three-quarter { flex: 0 0 calc(75% - 0.313rem); }\n";
        $css .= "  .iw-form__col--sixth { flex: 0 0 calc(16.666% - 1.042rem); }\n";
        $css .= "  .iw-form__col--five-sixth { flex: 0 0 calc(83.333% - 0.208rem); }\n";
        $css .= "}\n\n";

        $css .= "/* Form field */\n";
        $css .= ".iw-form__field {\n";
        $css .= "  display: block;\n";
        $css .= "  width: 100%;\n";
        $css .= "  padding: 0.625rem 1rem;\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  line-height: 1.25rem;\n";
        $css .= "  border-width: 1px;\n";
        $css .= "  border-style: solid;\n";
        $css .= "  border-radius: var(--border-radius, 0.5rem);\n";
        $css .= "  background-color: var(--iw-form-bg, transparent);\n";
        $css .= "  color: var(--iw-form-text, inherit);\n";
        $css .= "  border-color: var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "  transition: border-color 0.2s ease, box-shadow 0.2s ease;\n";
        $css .= "}\n";

        $css .= ".iw-form__field::placeholder {\n";
        $css .= "  color: var(--iw-form-placeholder, var(--iw-form-text, inherit));\n";
        $css .= "  opacity: 0.5;\n";
        $css .= "}\n";

        // Focus state — :focus plus a --focused hook so the state can be forced
        $css .= ".iw-form__field:focus,\n";
        $css .= ".iw-form__field--focused {\n";
        $css .= "  outline: none;\n";
        $css .= "  border-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  box-shadow: 0 0 0 2px color-mix(in srgb, var(--iw-form-border-focus, var(--color-primary, #3b82f6)) 25%, transparent);\n";
        $css .= "}\n";

        // Error state hook (apply iw-form__field--error to mark a field invalid)
        $css .= ".iw-form__field--error {\n";
        $css .= "  border-color: var(--iw-form-border-error, #ef4444);\n";
        $css .= "}\n";
        $css .= ".iw-form__field--error:focus {\n";
        $css .= "  box-shadow: 0 0 0 2px color-mix(in srgb, var(--iw-form-border-error, #ef4444) 25%, transparent);\n";
        $css .= "}\n\n";

        // Label hook — centralises label color on the BEM class
        $css .= ".iw-form__label {\n";
        $css .= "  color: var(--iw-form-label, inherit);\n";
        $css .= "}\n";

        // Headline field bottom border (replaces former inline style)
        $css .= ".iw-form__headline {\n";
        $css .= "  border-color: var(--iw-form-border, var(--color-border, #e5e7eb));\n";
        $css .= "}\n\n";

        // Select dropdown arrow
        $css .= ".iw-form__select {\n";
        $css .= "  appearance: none;\n";
        $css .= "  background-image: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 20 20'%3E%3Cpath stroke='%236b7280' stroke-linecap='round' stroke-linejoin='round' stroke-width='1.5' d='M6 8l4 4 4-4'/%3E%3C/svg%3E\");\n";
        $css .= "  background-position: right 0.75rem center;\n";
        $css .= "  background-repeat: no-repeat;\n";
        $css .= "  background-size: 1.25rem;\n";
        $css .= "  padding-right: 2.5rem;\n";
        $css .= "}\n\n";

        // Multiple select — list style, no arrow, constrained height with scroll.
        // Resets the single-select arrow/padding since both classes are applied together.
        $css .= ".iw-form__select--multiple {\n";
        $css .= "  background-image: none;\n";
        $css .= "  padding: 0.5rem;\n";
        $css .= "  max-height: 10rem;\n";
        $css .= "  overflow-y: auto;\n";
        $css .= "}\n";
        $css .= ".iw-form__select--multiple option {\n";
        $css .= "  padding: 0.375rem 0.625rem;\n";
        $css .= "  border-radius: calc(var(--border-radius, 0.5rem) / 2);\n";
        $css .= "  cursor: pointer;\n";
        $css .= "}\n";
        $css .= ".iw-form__select--multiple option:checked {\n";
        $css .= "  background-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  color: #fff;\n";
        $css .= "}\n\n";

        // Checkbox and radio
        $css .= ".iw-form__check {\n";
        $css .= "  width: 1.125rem;\n";
        $css .= "  height: 1.125rem;\n";
        // The box sits in a flex row next to a label that can wrap over several
        // lines; without this it gets squeezed into an ellipse.
        $css .= "  flex-shrink: 0;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  accent-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "}\n\n";

        // Native file input (simple styled <input type=file>)
        $css .= ".iw-form__file {\n";
        $css .= "  display: block;\n";
        $css .= "  width: 100%;\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  color: var(--iw-form-text, inherit);\n";
        $css .= "  border: 1px dashed var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "  border-radius: var(--border-radius, 0.5rem);\n";
        $css .= "  padding: 0.625rem 1rem;\n";
        $css .= "  background-color: var(--iw-form-bg, transparent);\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  transition: border-color 0.2s ease;\n";
        $css .= "}\n";
        $css .= ".iw-form__file:hover {\n";
        $css .= "  border-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "}\n";
        // file-selector-button base layout (colors are set per variant)
        $css .= ".iw-form__file::file-selector-button {\n";
        $css .= "  font-size: 0.8125rem;\n";
        $css .= "  font-weight: 500;\n";
        $css .= "  padding: 0.375rem 0.75rem;\n";
        $css .= "  margin-right: 0.75rem;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  transition: background-color 0.2s ease, color 0.2s ease;\n";
        $css .= "}\n\n";

        // Error messages
        $css .= ".iw-form__errors {\n";
        $css .= "  color: var(--iw-form-border-error, #ef4444);\n";
        $css .= "  list-style: none;\n";
        $css .= "  padding: 0;\n";
        $css .= "}\n\n";

        // Combobox component (custom select dropdown)
        $css .= "/* Combobox component */\n";
        $css .= ".iw-combobox { position: relative; }\n";

        $css .= ".iw-combobox__trigger {\n";
        $css .= "  display: flex;\n";
        $css .= "  align-items: center;\n";
        $css .= "  justify-content: space-between;\n";
        $css .= "  gap: 0.5rem;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  text-align: left;\n";
        $css .= "  min-height: 2.75rem;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__display {\n";
        $css .= "  flex: 1;\n";
        $css .= "  display: flex;\n";
        $css .= "  flex-wrap: wrap;\n";
        $css .= "  gap: 0.25rem;\n";
        $css .= "  overflow: hidden;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__placeholder { opacity: 0.5; }\n";

        $css .= ".iw-combobox__chevron {\n";
        $css .= "  width: 1.25rem;\n";
        $css .= "  height: 1.25rem;\n";
        $css .= "  flex-shrink: 0;\n";
        $css .= "  opacity: 0.5;\n";
        $css .= "  transition: transform 0.2s ease;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__dropdown {\n";
        $css .= "  position: absolute;\n";
        $css .= "  z-index: 50;\n";
        $css .= "  top: 100%;\n";
        $css .= "  left: 0;\n";
        $css .= "  right: 0;\n";
        $css .= "  margin-top: 0.25rem;\n";
        $css .= "  border: 1px solid var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "  border-radius: var(--border-radius, 0.5rem);\n";
        $css .= "  background-color: var(--iw-form-bg, #fff);\n";
        $css .= "  box-shadow: 0 4px 6px -1px rgba(0,0,0,0.1), 0 2px 4px -2px rgba(0,0,0,0.1);\n";
        $css .= "  overflow: hidden;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__search-wrap {\n";
        $css .= "  padding: 0.5rem;\n";
        $css .= "  border-bottom: 1px solid var(--iw-form-border, var(--color-border, #e5e7eb));\n";
        $css .= "}\n";
        $css .= ".iw-combobox__search {\n";
        $css .= "  border-radius: calc(var(--border-radius, 0.5rem) / 2) !important;\n";
        $css .= "  padding: 0.375rem 0.625rem !important;\n";
        $css .= "  font-size: 0.8125rem !important;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__list {\n";
        $css .= "  max-height: 15rem;\n";
        $css .= "  overflow-y: auto;\n";
        $css .= "  padding: 0.25rem;\n";
        $css .= "  display: flex;\n";
        $css .= "  flex-direction: column;\n";
        $css .= "  gap: 0.125rem;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__item {\n";
        $css .= "  padding: 0.5rem 0.75rem;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  border-radius: calc(var(--border-radius, 0.5rem) / 2);\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  transition: background-color 0.15s ease, color 0.15s ease;\n";
        $css .= "}\n";
        $css .= ".iw-combobox__item:hover {\n";
        $css .= "  background-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  color: #fff;\n";
        $css .= "}\n";
        $css .= ".iw-combobox__item--active {\n";
        $css .= "  background-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  color: #fff;\n";
        $css .= "}\n";
        // Inherit white text on all children (span, label) without re-applying background
        $css .= ".iw-combobox__item:hover *,\n";
        $css .= ".iw-combobox__item--active * {\n";
        $css .= "  color: inherit;\n";
        $css .= "}\n";

        $css .= ".iw-combobox__label {\n";
        $css .= "  display: flex;\n";
        $css .= "  align-items: center;\n";
        $css .= "  gap: 0.5rem;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  pointer-events: none;\n";
        $css .= "}\n";
        $css .= ".iw-combobox__label input { pointer-events: auto; }\n";

        $css .= ".iw-combobox__tag {\n";
        $css .= "  display: inline-flex;\n";
        $css .= "  align-items: center;\n";
        $css .= "  gap: 0.25rem;\n";
        $css .= "  padding: 0.125rem 0.5rem;\n";
        $css .= "  font-size: 0.75rem;\n";
        $css .= "  border-radius: calc(var(--border-radius, 0.5rem) / 2);\n";
        $css .= "  background-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  color: #fff;\n";
        $css .= "}\n";
        $css .= ".iw-combobox__tag-remove {\n";
        $css .= "  background: none;\n";
        $css .= "  border: none;\n";
        $css .= "  color: inherit;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  font-size: 1rem;\n";
        $css .= "  line-height: 1;\n";
        $css .= "  opacity: 0.7;\n";
        $css .= "  padding: 0;\n";
        $css .= "}\n";
        $css .= ".iw-combobox__tag-remove:hover { opacity: 1; }\n\n";

        // File input component
        $css .= "/* File input component */\n";
        $css .= ".iw-fileinput__dropzone {\n";
        $css .= "  display: flex;\n";
        $css .= "  flex-direction: column;\n";
        $css .= "  align-items: center;\n";
        $css .= "  justify-content: center;\n";
        $css .= "  gap: 0.5rem;\n";
        $css .= "  padding: 2rem 1.5rem;\n";
        $css .= "  border: 2px dashed var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "  border-radius: var(--border-radius, 0.5rem);\n";
        $css .= "  background-color: var(--iw-form-bg, transparent);\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  transition: border-color 0.2s ease, background-color 0.2s ease;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__dropzone:hover {\n";
        $css .= "  border-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__dropzone--dragover {\n";
        $css .= "  border-color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  background-color: color-mix(in srgb, var(--iw-form-border-focus, var(--color-primary, #3b82f6)) 8%, transparent);\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__icon {\n";
        $css .= "  width: 2rem;\n";
        $css .= "  height: 2rem;\n";
        $css .= "  opacity: 0.4;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__text {\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  opacity: 0.6;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__link {\n";
        $css .= "  font-size: 0.875rem;\n";
        $css .= "  font-weight: 500;\n";
        $css .= "  color: var(--iw-form-border-focus, var(--color-primary, #3b82f6));\n";
        $css .= "  text-decoration: underline;\n";
        $css .= "  text-underline-offset: 2px;\n";
        $css .= "}\n\n";

        $css .= ".iw-fileinput__list {\n";
        $css .= "  display: flex;\n";
        $css .= "  flex-wrap: wrap;\n";
        $css .= "  gap: 0.5rem;\n";
        $css .= "  margin-top: 0.75rem;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge {\n";
        $css .= "  display: inline-flex;\n";
        $css .= "  align-items: center;\n";
        $css .= "  gap: 0.375rem;\n";
        $css .= "  padding: 0.375rem 0.625rem;\n";
        $css .= "  font-size: 0.8125rem;\n";
        $css .= "  border-radius: var(--border-radius, 0.5rem);\n";
        $css .= "  border: 1px solid var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "  background-color: var(--iw-form-bg, transparent);\n";
        $css .= "  color: var(--iw-form-text, inherit);\n";
        $css .= "  max-width: 100%;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-icon {\n";
        $css .= "  flex-shrink: 0;\n";
        $css .= "  display: flex;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-svg {\n";
        $css .= "  width: 1rem;\n";
        $css .= "  height: 1rem;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-name {\n";
        $css .= "  overflow: hidden;\n";
        $css .= "  text-overflow: ellipsis;\n";
        $css .= "  white-space: nowrap;\n";
        $css .= "  max-width: 12rem;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-size {\n";
        $css .= "  flex-shrink: 0;\n";
        $css .= "  opacity: 0.6;\n";
        $css .= "  font-size: 0.75rem;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-remove {\n";
        $css .= "  background: none;\n";
        $css .= "  border: none;\n";
        $css .= "  color: inherit;\n";
        $css .= "  cursor: pointer;\n";
        $css .= "  font-size: 1.125rem;\n";
        $css .= "  line-height: 1;\n";
        $css .= "  opacity: 0.5;\n";
        $css .= "  padding: 0;\n";
        $css .= "  flex-shrink: 0;\n";
        $css .= "  transition: opacity 0.15s ease;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__badge-remove:hover { opacity: 1; }\n";
        $css .= ".iw-fileinput__info {\n";
        $css .= "  font-size: 0.75rem;\n";
        $css .= "  opacity: 0.5;\n";
        $css .= "  margin-top: 0.375rem;\n";
        $css .= "}\n";
        $css .= ".iw-fileinput__error {\n";
        $css .= "  font-size: 0.8125rem;\n";
        $css .= "  color: var(--iw-form-border-error, #ef4444);\n";
        $css .= "  margin-top: 0.375rem;\n";
        $css .= "}\n\n";

        return $css;
    }


    /**
     * The two shadow variables, in one colour.
     *
     * Every family of card reads the same pair through one cascade in the
     * stylesheet - its own override, then the variant, then the site - so one
     * declaration here reaches them all.
     *
     * @param CardShadow  $geometry The shape, shared by the whole site
     * @param string|null $rest     Resting colour, null for no shadow
     * @param string|null $hover    Hover colour, null for no shadow
     * @param string      $prefix   `--iw-cards-shadow` or `--iw-variant-card-shadow`
     *
     * @return string The declarations, indented for a rule body
     */
    private function cardShadowDeclarations(CardShadow $geometry, ?string $rest, ?string $hover, string $prefix): string
    {
        return '  ' . $prefix . ': ' . $geometry->rest($rest) . ";\n"
            . '  ' . $prefix . '-hover: ' . $geometry->hover($hover) . ";\n";
    }

    /**
     * Generate CSS classes for block variants.
     *
     * Each variant generates a `.iw-variant--{index}` class exposing CSS custom
     * properties (`--iw-variant-title-color`, `--iw-variant-paragraph-color`,
     * `--iw-variant-link-color`, `--iw-variant-hr-color`, `--iw-variant-paragraph-bg`,
     * `--iw-variant-subtle-bg`, plus form-related vars). Templates and the bundle
     * CSS consume these variables for consistent styling.
     *
     * Variants are stored as an indexed array; the array position (0, 1, 2...)
     * is the identifier, making variants interchangeable between themes.
     *
     * @param array<int, array<string, mixed>> $blockVariants Block variant definitions (indexed)
     * @param array<string, mixed>             $buttons       Button variant definitions (for .iw-button--variant mapping)
     * @param CardShadow|null                  $cardShadow    The site-wide shadow shape, recoloured per variant
     *
     * @return string CSS class declarations
     */
    private function generateBlockVariantClasses(
        array $blockVariants,
        array $buttons = [],
        ?CardShadow $cardShadow = null,
    ): string
    {
        $css = "/* Block variant classes */\n";

        // Highlighted words inside a title or subtitle. Emitted once, not per
        // variant: `--iw-variant-highlight` is already scoped by the
        // `.iw-variant--<slug>` rule below, so the span inherits the right value
        // wherever it sits. Outside any variant (a page hero, for instance) the
        // fallback keeps the word visible instead of silently unstyled.
        $css .= ".iw-highlight {\n";
        $css .= "  color: var(--iw-variant-highlight, var(--color-accent));\n";
        $css .= "}\n";

        // Map from token keys to CSS custom property names
        $propertyMap = [
            'blockBg' => 'background-color',
            'title' => '--iw-variant-title-color',
            'subtitle' => '--iw-variant-subtitle-color',
            'highlight' => '--iw-variant-highlight',
            'paragraph' => '--iw-variant-paragraph-color',
            'link' => '--iw-variant-link-color',
            'linkHover' => '--iw-variant-link-hover',
            'list' => '--iw-variant-list-color',
            'hr' => '--iw-variant-hr-color',
            'paragraphBg' => '--iw-variant-paragraph-bg',

            // Surfaces. A variant used to describe colors in isolation, which
            // left no way to put an element forward: a highlight color is a
            // TEXT color, so using it as a background guarantees nothing about
            // the text sitting on top. A surface bundles the three things that
            // have to agree - a background, the color of the text on it, and
            // its border - so a highlighted card is legible by construction.
            //
            // These are published as custom properties and consumed by the
            // blocks, same contract as `--iw-variant-paragraph-bg`. The accent
            // surface has no rule of its own here on purpose: it belongs to
            // whatever puts an element forward, not to every block.
            //
            // Cards have a surface of their own since 3.0.0. They used to take
            // the paragraph one, which made a single value paint two unrelated
            // things - the running text of a block and the cards of ten others -
            // so an editor could not fill a card without also filling every
            // paragraph. A card put forward still takes the accent surface, and
            // that is why this one does not need a highlighted twin.
            'contentBg' => '--iw-variant-content-bg',
            'contentBorder' => '--iw-variant-content-border',
            'blockBorder' => '--iw-variant-block-border',
            'paragraphBorder' => '--iw-variant-paragraph-border',
            'cardBg' => '--iw-variant-card-bg',
            'cardTitle' => '--iw-variant-card-title-color',
            'cardParagraph' => '--iw-variant-card-paragraph-color',
            'cardBorder' => '--iw-variant-card-border',
            // Colours the shadow of every card of this variant. The shape of
            // the shadow stays site-wide; only what it is drawn against is
            // local, which is what a dark surface needs to be able to change.
            'cardShadowColor' => '--iw-variant-card-shadow-color',
            'cardShadowHoverColor' => '--iw-variant-card-shadow-hover-color',
            'accentBg' => '--iw-variant-accent-bg',
            'accentTitle' => '--iw-variant-accent-title-color',
            'accentText' => '--iw-variant-accent-text',
            'accentBorder' => '--iw-variant-accent-border',
            // Tables. Every one of these is empty by default and falls back, in
            // the rules further down, to what the table used to take from
            // elsewhere: the header from the title colour over the computed
            // subtle background, the cells from the paragraph colour, the rules
            // from the separator colour. Nothing moves until one is set.
            'tableHeadBg' => '--iw-variant-table-head-bg',
            'tableHeadText' => '--iw-variant-table-head-text',
            'tableCellBg' => '--iw-variant-table-cell-bg',
            'tableCellText' => '--iw-variant-table-cell-text',
            'tableStripeBg' => '--iw-variant-table-stripe-bg',
            'tableHoverBg' => '--iw-variant-table-hover-bg',
            'tableBorder' => '--iw-variant-table-border',
        ];

        // Border widths travel with the border colors but are not colors, so
        // they skip `resolveColorValue()` and are emitted separately.
        $widthMap = [
            'blockBorderWidth' => '--iw-variant-block-border-width',
            'contentBorderWidth' => '--iw-variant-content-border-width',
            'paragraphBorderWidth' => '--iw-variant-paragraph-border-width',
            'cardBorderWidth' => '--iw-variant-card-border-width',
            'accentBorderWidth' => '--iw-variant-accent-border-width',
            'tableBorderWidth' => '--iw-variant-table-border-width',
        ];

        // Variants are keyed by a stable slug (not the positional index).
        // Normalize so every variant has a unique slug, then use it as the
        // `.iw-variant--<slug>` class id throughout.
        foreach (VariantResolver::normalizeVariants($blockVariants) as $props) {
            if (!is_array($props)) {
                continue;
            }
            $index = $props['slug'];
            $css .= ".iw-variant--{$index} {\n";

            foreach ($propertyMap as $tokenKey => $cssProperty) {
                // blockBg is handled separately with the [data-has-bg] selector
                if ($tokenKey === 'blockBg') {
                    continue;
                }
                if (!isset($props[$tokenKey])) {
                    continue;
                }
                // An empty value would emit `--iw-variant-x: ;`, which drops the
                // whole declaration and, worse, makes the fallback in
                // `var(--iw-variant-x, …)` unreachable: the property IS set, to
                // nothing. Leaving it out keeps the fallback working.
                //
                // A surface painted with a gradient publishes the image beside
                // the color, as `<property>-image`, for the blocks to lay on top.
                // A text color keeps its fallback as the color, even for a
                // translucent gradient: it is what reads where the gradient
                // cannot be clipped to the glyphs.
                $paint = match (true) {
                    \in_array($tokenKey, VariantZones::GRADIENT_KEYS, true) => $this->resolvePaint(trim((string) $props[$tokenKey])),
                    \in_array($tokenKey, VariantZones::GRADIENT_TEXT_KEYS, true) => [
                        'color' => $this->resolveColorValue((string) $props[$tokenKey]),
                        'image' => $this->paintImage($props[$tokenKey]),
                    ],
                    default => ['color' => $this->resolveColorValue((string) $props[$tokenKey]), 'image' => null],
                };
                $resolved = trim($paint['color']);
                if ('' === $resolved) {
                    continue;
                }
                $css .= "  {$cssProperty}: {$resolved};\n";
                if (null !== $paint['image']) {
                    $css .= "  {$cssProperty}-image: {$paint['image']};\n";
                }
            }

            foreach ($widthMap as $tokenKey => $cssProperty) {
                $stored = (string) ($props[$tokenKey] ?? '');
                if ('' === $stored) {
                    continue;
                }

                $width = (int) $stored;
                // Zero is meaningful for table rules alone. Everywhere else the
                // border is off until asked for, so its absence already says
                // zero and emitting one would only be a longer way to say
                // nothing. Table rules are drawn by default, so removing them
                // takes an explicit zero.
                $floor = 'tableBorderWidth' === $tokenKey ? 0 : 1;
                if ($width < $floor || $width > self::MAX_BORDER_WIDTH) {
                    continue;
                }
                $css .= "  {$cssProperty}: {$width}px;\n";
            }

            // The line style is neither a colour nor a length, so it goes
            // through neither map. Whitelisted rather than passed through: this
            // value lands inside a `border` shorthand, where an unexpected
            // string would take the whole declaration down with it.
            $lineStyle = (string) ($props['tableBorderStyle'] ?? '');
            if (\in_array($lineStyle, VariantZones::LINE_STYLES, true)) {
                $css .= "  --iw-variant-table-border-style: {$lineStyle};\n";
            }

            // Apply title color as default text color for the block
            if (isset($props['title'])) {
                $css .= "  color: {$this->resolveColorValue((string) $props['title'])};\n";
            }

            // A variant that names no colour draws no shadow: inside a block
            // the variant decides, saying nothing included. The value carries
            // the colour already resolved, because the `var()` inside a custom
            // property is substituted where the property is declared - a chain
            // written here reaching for a variant variable would resolve
            // against this same rule and never see anything else.
            $shadowGeometry = $cardShadow ?? CardShadow::fromTokens([]);
            $shadowRest = trim((string) ($props['cardShadowColor'] ?? ''));
            $shadowHover = trim((string) ($props['cardShadowHoverColor'] ?? ''));

            $css .= $this->cardShadowDeclarations(
                $shadowGeometry,
                '' === $shadowRest ? null : $this->resolveColorValue($shadowRest),
                '' === $shadowHover ? null : $this->resolveColorValue($shadowHover),
                '--iw-variant-card-shadow',
            );

            // Subtle background for code, table headers, blockquotes
            // Resolve ref BEFORE passing to isLightBackground()
            $blockBgHex = $this->resolveColorValue(trim((string) ($props['blockBg'] ?? '#ffffff')));
            $subtleBg = $this->isLightBackground($blockBgHex)
                ? 'rgba(0,0,0,0.04)'
                : 'rgba(255,255,255,0.07)';
            $css .= "  --iw-variant-subtle-bg: {$subtleBg};\n";

            $css .= "}\n";

            // Block background only visible when showBackground is checked (data-has-bg).
            // The resolved color is ALSO published as `--iw-variant-block-bg` so that nested
            // components (e.g. fullbleed banners, hero sections) can mirror the variant
            // background without re-implementing the resolution logic.
            if (!empty($props['blockBg'])) {
                $blockPaint = $this->resolvePaint((string) $props['blockBg']);
                $css .= ".iw-variant--{$index}[data-has-bg=\"true\"] {\n";
                $css .= "  background-color: {$blockPaint['color']};\n";
                $css .= "  --iw-variant-block-bg: {$blockPaint['color']};\n";
                if (null !== $blockPaint['image']) {
                    $css .= "  background-image: {$blockPaint['image']};\n";
                    $css .= "  --iw-variant-block-bg-image: {$blockPaint['image']};\n";
                }
                $css .= "}\n";
            }

            // Block surface border. It hangs off an attribute of its own, not
            // off `[data-has-bg]`: an outlined block with no fill is a common
            // ask, and so is a filled block with no outline, so tying the two
            // would make one of them unreachable.
            $blockBorder = trim($this->resolveColorValue((string) ($props['blockBorder'] ?? '')));
            if ('' !== $blockBorder) {
                $css .= ".iw-variant--{$index}[data-has-border=\"true\"] {\n";
                $css .= "  border: var(--iw-variant-block-border-width, 1px) solid {$blockBorder};\n";
                $css .= "}\n";
            }

            // Content surface: the background behind the whole content, title
            // included, which is what `.iw-block__content` wraps. It only shows
            // where the block has padding, exactly as specified.
            //
            // It carries no text color of its own, unlike the accent surface.
            // The content holds everything, so the title, subtitle, paragraph
            // and list colors of the variant already cover its text, and they
            // are more specific: a color here would have painted almost
            // nothing while looking like it should paint everything.
            //
            // Background and border are emitted as two rules rather than one,
            // each behind the attribute the block sets for it, so that either
            // half can be switched off from the block settings without taking
            // the other with it.
            //
            // The padding is repeated in both, which is deliberate. It belongs
            // to whichever half is still painting: a border with the text
            // against it is as bad as a background, and the two rules carry the
            // same declaration, so an overlap costs nothing. Written once in a
            // rule of its own it would either survive both halves being off, or
            // need a third selector to say what these two already say.
            $contentPaint = $this->resolvePaint(trim((string) ($props['contentBg'] ?? '')));
            $contentBg = trim($contentPaint['color']);
            $contentBorder = trim($this->resolveColorValue((string) ($props['contentBorder'] ?? '')));
            // Inside these rules, so padding only applies where the surface
            // paints something. Unconditional, it would move every block of
            // every existing site, including those with no content surface.
            $contentPadding = "  padding: var(--iw-surface-content-padding-y, 1.5rem) var(--iw-surface-content-padding-x, 1.5rem);\n";
            if ('' !== $contentBg) {
                $css .= ".iw-variant--{$index} .iw-block__content[data-content-bg=\"true\"] {\n";
                $css .= "  background-color: {$contentBg};\n";
                if (null !== $contentPaint['image']) {
                    $css .= "  background-image: {$contentPaint['image']};\n";
                }
                $css .= $contentPadding;
                $css .= "}\n";
            }
            // A gradient highlight paints the highlighted words with it. The
            // pictograms taking the highlight color read the image published
            // with it (`--iw-variant-highlight-image`) through `--iw-icon-image`.
            $highlightImage = $this->paintImage($props['highlight'] ?? null);
            if (null !== $highlightImage) {
                $css .= self::textGradientRule(".iw-variant--{$index} .iw-highlight", 'var(--iw-variant-highlight-image)');
            }

            // A gradient title color paints the headings of the variant.
            if (null !== $this->paintImage($props['title'] ?? null)) {
                $css .= $this->variantTitleGradient((string) $index, null !== $highlightImage, '' !== trim((string) ($props['cardTitle'] ?? '')));
            }

            // A gradient card border, drawn as a ring on every card of the
            // variant. They all carry the card marker, so one rule reaches
            // the ten blocks drawing cards. The class is doubled to outrank
            // the block rules drawing the real border, which the ring
            // replaces at the same thickness.
            $cardBorderImage = $this->paintImage($props['cardBorder'] ?? null);
            if (null !== $cardBorderImage) {
                $card = ".iw-variant--{$index} .iw-surface--card.iw-surface--card";
                $css .= "{$card} {\n  position: relative;\n  border-width: 0;\n}\n";
                $css .= self::gradientRingRule($card, $cardBorderImage, 'var(--iw-variant-card-border-width, 1px)');
            }

            if ('' !== $contentBorder) {
                $css .= ".iw-variant--{$index} .iw-block__content[data-content-border=\"true\"] {\n";
                $css .= "  border: var(--iw-variant-content-border-width, 1px) solid {$contentBorder};\n";
                $css .= $contentPadding;
                $css .= "}\n";
            }

            // Child element selectors using custom properties
            $css .= ".iw-variant--{$index} h1,\n";
            $css .= ".iw-variant--{$index} h2,\n";
            $css .= ".iw-variant--{$index} h3,\n";
            $css .= ".iw-variant--{$index} h4,\n";
            $css .= ".iw-variant--{$index} h5,\n";
            $css .= ".iw-variant--{$index} h6 {\n";
            $css .= "  color: var(--iw-variant-title-color, inherit);\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} .iw-block__subtitle {\n";
            $css .= "  color: var(--iw-variant-subtitle-color, inherit);\n";
            $css .= "}\n";

            // Every text-bearing element of rich content, not just <p>. The block
            // itself falls back to the TITLE color (see above), so anything left
            // out here silently renders in the heading color - white body text on
            // a light background, in the worst case. List items were the first
            // casualty; definition lists and captions were next in line.
            $css .= ".iw-variant--{$index} p,\n";
            $css .= ".iw-variant--{$index} li,\n";
            $css .= ".iw-variant--{$index} dt,\n";
            $css .= ".iw-variant--{$index} dd,\n";
            $css .= ".iw-variant--{$index} figcaption,\n";
            // A table caption is running text like any other, and it was the
            // one element of a table nothing coloured: it fell through to the
            // block colour, which is the TITLE colour.
            $css .= ".iw-variant--{$index} caption {\n";
            $css .= "  color: var(--iw-variant-paragraph-color, inherit);\n";
            $css .= "}\n";

            // Text sitting ON the card surface. A card that fills itself owns
            // the text on it, the same contract the accent surface carries, and
            // it needs a rule of its own for the same reason: the variant names
            // headings and running text with one class and a type, which plain
            // inheritance cannot beat. Without this, a card filled dark on a
            // light variant kept the colours picked against the block and read
            // as a mistake.
            //
            // Both fall back to the colours the variant already chose, so a
            // variant that fills a card without saying anything about its text
            // renders exactly as it did before the surface existed.
            //
            // Written BEFORE the accent rules on purpose. A card put forward
            // carries both classes, both rules weigh the same, and the later
            // one wins - which has to be the accent, since that surface is the
            // one guaranteeing its own text.
            $css .= ".iw-variant--{$index} .iw-surface--card,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h1,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h2,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h3,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h4,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h5,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card h6,\n";
            // A card title is not always a heading: some blocks draw one in a
            // span or a div, and those would keep the block colour.
            $css .= ".iw-variant--{$index} .iw-surface--card .iw-card__title {\n";
            $css .= "  color: var(--iw-variant-card-title-color, var(--iw-variant-title-color, inherit));\n";
            $css .= "}\n";

            // Same list as the variant colours with the paragraph colour, for
            // the same reason: anything left out here falls through to the rule
            // above, which is the TITLE colour.
            $css .= ".iw-variant--{$index} .iw-surface--card p,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card li,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card dt,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card dd,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card figcaption,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card caption,\n";
            // A rich-text table inside a card, whose cells would otherwise keep
            // the colours the variant picked against the block background.
            $css .= ".iw-variant--{$index} .iw-surface--card th,\n";
            $css .= ".iw-variant--{$index} .iw-surface--card td {\n";
            $css .= "  color: var(--iw-variant-card-paragraph-color, var(--iw-variant-paragraph-color, inherit));\n";
            $css .= "}\n";

            // Headings on the accent surface. They have a colour of their own
            // since 3.0.0: an ordinary card lets an editor set its titles apart
            // from its text, so a card put forward offering a single colour for
            // both read as a missing field rather than as a guarantee.
            //
            // Empty falls back to the surface text colour, which is what the
            // whole surface used to do, so nothing moves in a theme that says
            // nothing - and the readable-by-construction promise holds either
            // way.
            //
            // `.iw-card__title` is listed because a card title is not always a
            // heading, and the block's own rule forces it to `inherit`.
            $css .= ".iw-variant--{$index} .iw-surface--accent h1,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent h2,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent h3,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent h4,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent h5,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent h6,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent .iw-block__subtitle,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent .iw-card__title {\n";
            $css .= "  color: var(--iw-variant-accent-title-color, var(--iw-variant-accent-text, var(--color-surface-on-accent, #fff)));\n";
            $css .= "}\n";

            // Text sitting ON the accent surface takes the colour that surface
            // guarantees readable on itself, which is the whole reason the
            // surface owns a text colour at all. The rule above is one class
            // and a type, so plain inheritance loses to it: a highlighted card
            // kept the paragraph colour, chosen against a different background,
            // and only its title followed the accent.
            //
            // Hung off the surface class rather than off `.iw-card--highlighted`
            // so anything that paints the accent surface later - a badge, a
            // callout - is covered without a rule of its own.
            $css .= ".iw-variant--{$index} .iw-surface--accent,\n";
            // Headings and the subtitle, which the list below used to leave out.
            // Both are coloured by a rule of their own further up - the heading
            // one is a class and a type, the subtitle two classes - and plain
            // inheritance carries no specificity at all, so a title on the
            // accent surface kept the colour picked against the ordinary
            // background while the paragraph beside it followed the surface.
            // That is what an accordion question is: a heading, so a coloured
            // FAQ bar showed its question in the title colour of the variant.
            $css .= ".iw-variant--{$index} .iw-surface--accent p,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent li,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent dt,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent dd,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent figcaption,\n";
            // Table cells too. A header normally takes the title colour and a
            // cell the paragraph one, but on the accent surface both become the
            // colour that surface guarantees readable on itself - the same
            // reason the card title follows it rather than keeping its own.
            $css .= ".iw-variant--{$index} .iw-surface--accent caption,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent th,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent td {\n";
            $css .= "  color: var(--iw-variant-accent-text, var(--color-surface-on-accent, #fff));\n";
            $css .= "}\n";

            // Links too, and in every state. The variant's own link rule carries
            // a :not() that counts towards specificity, so it beats a plain
            // two-class rule: without this one, a link on the accent surface
            // keeps the link colour picked against the normal background, which
            // is the colour least likely to be readable there. Buttons stay
            // excluded - a button on the surface keeps being a button.
            $css .= ".iw-variant--{$index} .iw-surface--accent a:not([class*=\"iw-button--\"]),\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent a:not([class*=\"iw-button--\"]):hover,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent a:not([class*=\"iw-button--\"]):focus,\n";
            $css .= ".iw-variant--{$index} .iw-surface--accent a:not([class*=\"iw-button--\"]):visited {\n";
            $css .= "  color: var(--iw-variant-accent-text, var(--color-surface-on-accent, #fff));\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} a:not([class*=\"iw-button--\"]) {\n";
            $css .= "  color: var(--iw-variant-link-color, inherit);\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} a:not([class*=\"iw-button--\"]):hover {\n";
            $css .= "  color: var(--iw-variant-link-hover, var(--iw-variant-link-color, inherit));\n";
            $css .= "}\n";

            // The list color drives the MARKER only - the item text follows the
            // paragraph color, like every other line of the content (rule above).
            // Colouring the whole <ul>/<ol> with it would make the common design
            // ask impossible: accent bullets with body-coloured text.
            $css .= ".iw-variant--{$index} ul li::marker,\n";
            $css .= ".iw-variant--{$index} ol li::marker {\n";
            $css .= "  color: var(--iw-variant-list-color, inherit);\n";
            $css .= "}\n";

            // List spacing is no longer emitted per variant: the bundle CSS sets
            // it once on `.prose ul/ol`, alongside the markers it restores. Two
            // sources for the same margin only invite drift.

            // Table styling (CKEditor wraps in <figure class="table">)
            $css .= ".iw-variant--{$index} figure.table {\n";
            $css .= "  margin: 1rem 0;\n";
            $css .= "  overflow-x: auto;\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} table {\n";
            $css .= "  width: 100%;\n";
            $css .= "  border-collapse: collapse;\n";
            $css .= "  color: var(--iw-variant-table-cell-text, var(--iw-variant-paragraph-color, inherit));\n";
            $css .= "}\n";

            // The rules are the one border in the bundle that is there by
            // default: a table without them is unreadable, where a card without
            // one is merely plain. So the width falls back to 1px rather than to
            // zero, and the colour to the separator - which is what a table took
            // before any of this was settable.
            $css .= ".iw-variant--{$index} table th,\n";
            $css .= ".iw-variant--{$index} table td {\n";
            $css .= "  padding: 0.75rem 1rem;\n";
            $css .= "  border: var(--iw-variant-table-border-width, 1px)\n";
            $css .= "    var(--iw-variant-table-border-style, solid)\n";
            $css .= "    var(--iw-variant-table-border, var(--iw-variant-hr-color, #e5e7eb));\n";
            $css .= "  text-align: left;\n";
            $css .= "}\n";

            // Cell background: transparent unless asked, so a table stays on
            // whatever surface it sits on.
            $css .= ".iw-variant--{$index} table td {\n";
            $css .= "  background-color: var(--iw-variant-table-cell-bg, transparent);\n";
            $css .= "}\n";

            // Zebra striping, off unless a colour is given. `tbody` keeps the
            // header out of the count, and `:nth-child(even)` tints the second
            // row first, which is what reads as an alternation rather than as a
            // first row that looks selected.
            $css .= ".iw-variant--{$index} table tbody tr:nth-child(even) td {\n";
            $css .= "  background-color: var(--iw-variant-table-stripe-bg, var(--iw-variant-table-cell-bg, transparent));\n";
            $css .= "}\n";

            // Row hover, likewise off unless asked. It wins over the stripe so
            // the pointer stays followable across both kinds of row.
            $css .= ".iw-variant--{$index} table tbody tr:hover td,\n";
            $css .= ".iw-variant--{$index} table tbody tr:nth-child(even):hover td {\n";
            $css .= "  background-color: var(--iw-variant-table-hover-bg, var(--iw-variant-table-stripe-bg, var(--iw-variant-table-cell-bg, transparent)));\n";
            $css .= "}\n";

            // The header keeps the title colour over the computed subtle
            // background when nothing is set. That computation is worth keeping
            // as the default: it picks a translucent black or white from the
            // lightness of the block, so a header stays legible with nobody
            // having chosen anything.
            $css .= ".iw-variant--{$index} table th {\n";
            $css .= "  font-weight: 600;\n";
            $css .= "  color: var(--iw-variant-table-head-text, var(--iw-variant-title-color, inherit));\n";
            $css .= "  background-color: var(--iw-variant-table-head-bg, var(--iw-variant-subtle-bg));\n";
            if (str_starts_with(trim((string) ($props['tableHeadBg'] ?? '')), GradientSet::REF_PREFIX)) {
                $css .= "  background-image: var(--iw-variant-table-head-bg-image, none);\n";
            }
            $css .= "}\n";

            // Inline code (<code> not inside <pre>)
            $css .= ".iw-variant--{$index} :not(pre) > code {\n";
            $css .= "  background-color: var(--iw-variant-subtle-bg);\n";
            $css .= "  padding: 0.15em 0.4em;\n";
            $css .= "  border-radius: 4px;\n";
            $css .= "  font-size: 0.875em;\n";
            $css .= "  border: 1px solid var(--iw-variant-hr-color, #e5e7eb);\n";
            $css .= "}\n";

            // Code blocks (<pre><code>)
            $css .= ".iw-variant--{$index} pre {\n";
            $css .= "  background-color: var(--iw-variant-subtle-bg);\n";
            $css .= "  padding: 1rem 1.25rem;\n";
            $css .= "  border-radius: var(--border-radius, 8px);\n";
            $css .= "  overflow-x: auto;\n";
            $css .= "  margin: 1rem 0;\n";
            $css .= "  border: 1px solid var(--iw-variant-hr-color, #e5e7eb);\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} pre code {\n";
            $css .= "  background: none;\n";
            $css .= "  padding: 0;\n";
            $css .= "  border-radius: 0;\n";
            $css .= "  border: none;\n";
            $css .= "  font-size: 0.875em;\n";
            $css .= "  color: var(--iw-variant-paragraph-color, inherit);\n";
            $css .= "}\n";

            // Blockquote
            $css .= ".iw-variant--{$index} blockquote {\n";
            $css .= "  border-left: 4px solid var(--iw-variant-hr-color, #e5e7eb);\n";
            $css .= "  padding: 0.5rem 0 0.5rem 1rem;\n";
            $css .= "  margin: 1rem 0;\n";
            $css .= "  color: var(--iw-variant-subtitle-color, inherit);\n";
            $css .= "  font-style: italic;\n";
            $css .= "}\n";

            // To-do list (CKEditor <ul class="todo-list">)
            $css .= ".iw-variant--{$index} .todo-list {\n";
            $css .= "  list-style: none;\n";
            $css .= "  padding-left: 0;\n";
            $css .= "}\n";

            $css .= ".iw-variant--{$index} .todo-list .todo-list__label {\n";
            $css .= "  display: flex;\n";
            $css .= "  align-items: flex-start;\n";
            $css .= "  gap: 0.5rem;\n";
            $css .= "}\n";

            // A to-do list has no marker to colour - its checkbox plays that
            // role, so the bullet color drives it through accent-color, falling
            // back to the link color then the primary token. Emitted once: a
            // second rule further down used to override this one with the link
            // color, leaving the list color with nothing to act on.
            $css .= ".iw-variant--{$index} .todo-list input[type=\"checkbox\"] {\n";
            $css .= "  margin-top: 0.25em;\n";
            $css .= "  accent-color: var(--iw-variant-list-color, var(--iw-variant-link-color, var(--color-primary, currentColor)));\n";
            $css .= "}\n";

            $css .= $this->generateVariantFormCss((string) $index, $props);
            $css .= $this->generateSeparatorCss((string) $index, $props);
            $css .= $this->generateVariantButtonCss((string) $index, $props, $buttons);

            // Apply paragraph background + padding only when paragraphBg is a real
            // visible color (not empty, not "transparent").
            // Vertical margin only (margin-block): lateral margin is handled by the
            // template (mx-4) when the block has no lateral padding — adding it here
            // would stack with the block's own paddingLateral.
            // No visible paragraphBg → no background, no padding, no margin.
            // A border belongs to the same surface as the background, and needs
            // the same padding: drawn on its own, it would sit against the text.
            // So either one opens the rule, and the padding comes with both.
            $pgPaint = $this->resolvePaint(trim($props['paragraphBg'] ?? ''));
            $pgBg = $pgPaint['color'];
            $pgBorder = trim($this->resolveColorValue((string) ($props['paragraphBorder'] ?? '')));
            $hasPgBg = null !== $pgPaint['image'] || ($pgBg !== '' && strtolower($pgBg) !== 'transparent');
            if ($hasPgBg || '' !== $pgBorder) {
                $css .= ".iw-variant--{$index} .iw-block__text {\n";
                if ($hasPgBg) {
                    $css .= "  background-color: var(--iw-variant-paragraph-bg);\n";
                    if (null !== $pgPaint['image']) {
                        $css .= "  background-image: var(--iw-variant-paragraph-bg-image);\n";
                    }
                }
                if ('' !== $pgBorder) {
                    $css .= "  border: var(--iw-variant-paragraph-border-width, 1px) solid {$pgBorder};\n";
                }
                $css .= "  padding: var(--iw-surface-paragraph-padding-y, 1rem) var(--iw-surface-paragraph-padding-x, 1.5rem);\n";
                $css .= "  margin-block: 1rem;\n";
                $css .= "  overflow: hidden;\n";
                $css .= "}\n";
                // Remove bottom margin when iw-block__text is the last child
                // to prevent it from stacking with the section's padding-bottom
                // or overflowing when pb is 0.
                $css .= ".iw-variant--{$index} .iw-block__text:last-child {\n";
                $css .= "  margin-bottom: 0;\n";
                $css .= "}\n";
            }
            // Note: the dark overlay on background images is now kept visible
            // for every variant (including those with their own paragraphBg) so
            // that text legibility on the underlying image stays consistent
            // across variants. The variant's paragraphBg layers on top of the
            // overlay where it applies.

            $css .= "\n";
        }

        return $css;
    }

    /**
     * Generate CSS custom properties and selectors for form elements within a variant.
     *
     * Sets --iw-form-* custom properties on the variant class and generates
     * targeted selectors for inputs, textareas, selects, and labels.
     *
     * @param string               $variantName The variant index
     * @param array<string, mixed> $props       The variant properties
     *
     * @return string CSS declarations
     */
    private function generateVariantFormCss(string $variantName, array $props): string
    {
        $formProps = [
            'formBg' => '--iw-form-bg',
            'formText' => '--iw-form-text',
            'formLabel' => '--iw-form-label',
            'formPlaceholder' => '--iw-form-placeholder',
            'formBorder' => '--iw-form-border',
            'formBorderFocus' => '--iw-form-border-focus',
            'formBorderError' => '--iw-form-border-error',
        ];

        $hasAny = false;
        foreach ($formProps as $tokenKey => $cssVar) {
            if (!empty($props[$tokenKey])) {
                $hasAny = true;
                break;
            }
        }

        if (!$hasAny) {
            return '';
        }

        $css = '';

        // Set CSS custom properties on the variant root
        $css .= ".iw-variant--{$variantName} {\n";
        foreach ($formProps as $tokenKey => $cssVar) {
            if (!empty($props[$tokenKey])) {
                $css .= "  {$cssVar}: {$this->resolveColorValue((string) $props[$tokenKey])};\n";
            }
        }
        $css .= "}\n";

        // Input, textarea, select styling
        $v = ".iw-variant--{$variantName}";
        $inputSelector = "{$v} input:not([type=\"checkbox\"]):not([type=\"radio\"]):not([type=\"submit\"]):not([type=\"button\"]),\n"
            . "{$v} textarea,\n"
            . "{$v} select";

        $css .= "{$inputSelector} {\n";
        $css .= "  background-color: var(--iw-form-bg, transparent);\n";
        $css .= "  color: var(--iw-form-text, inherit);\n";
        $css .= "  border-color: var(--iw-form-border, var(--color-border, #d1d5db));\n";
        $css .= "}\n";

        // Focus state — each selector must have :focus individually
        $focusSelector = "{$v} input:not([type=\"checkbox\"]):not([type=\"radio\"]):not([type=\"submit\"]):not([type=\"button\"]):focus,\n"
            . "{$v} textarea:focus,\n"
            . "{$v} select:focus";
        $css .= "{$focusSelector} {\n";
        $css .= "  border-color: var(--iw-form-border-focus, var(--color-primary));\n";
        $css .= "  outline-color: var(--iw-form-border-focus, var(--color-primary));\n";
        $css .= "}\n";

        // Placeholder
        $placeholderSelector = "{$v} input::placeholder,\n"
            . "{$v} textarea::placeholder";
        $css .= "{$placeholderSelector} {\n";
        $css .= "  color: var(--iw-form-placeholder, var(--iw-form-text, inherit));\n";
        $css .= "  opacity: 0.6;\n";
        $css .= "}\n";

        // Labels
        $css .= ".iw-variant--{$variantName} label {\n";
        $css .= "  color: var(--iw-form-label, inherit);\n";
        $css .= "}\n";

        // Error state (SuluFormBundle uses .has-error or invalid pseudo-class)
        $css .= ".iw-variant--{$variantName} .has-error input,\n";
        $css .= ".iw-variant--{$variantName} .has-error textarea,\n";
        $css .= ".iw-variant--{$variantName} .has-error select,\n";
        $css .= ".iw-variant--{$variantName} input:invalid,\n";
        $css .= ".iw-variant--{$variantName} textarea:invalid,\n";
        $css .= ".iw-variant--{$variantName} select:invalid {\n";
        $css .= "  border-color: var(--iw-form-border-error, #ef4444);\n";
        $css .= "}\n";

        return $css;
    }

    /**
     * Generate CSS for variant-specific button styling.
     *
     * Reads the variant's buttonStyle choice (a button slug) and emits that
     * button under `.iw-variant--<name> .iw-button--variant`, through the same
     * method as the standalone `.iw-button--<slug>` classes: a setting added to
     * the buttons reaches the variants without being written twice.
     *
     * The native file-selector-button shares the colours, border and padding
     * of the button but skips transform, shadow and background effects, which
     * would feel out of place on a native input control.
     *
     * @param string               $variantName The variant key
     * @param array<string, mixed> $props       The variant properties
     * @param array<string, mixed> $buttons     All button variant definitions
     *
     * @return string CSS declarations
     */
    private function generateVariantButtonCss(string $variantName, array $props, array $buttons): string
    {
        // Resolve the variant's buttonStyle reference to an actual button slug,
        // then look that button up in the (slug-keyed) list.
        $buttonStyle = ButtonResolver::resolveSlug($props['buttonStyle'] ?? null, $buttons);
        if ('' === $buttonStyle) {
            return '';
        }

        $btnData = [];
        foreach ($buttons as $candidate) {
            if (is_array($candidate) && ($candidate['slug'] ?? null) === $buttonStyle) {
                $btnData = $candidate;
                break;
            }
        }
        if (empty($btnData)) {
            return '';
        }

        $global = $this->buttonsGlobal;
        $paddingX = isset($global['paddingX']) ? (string) $global['paddingX'] : '1.5rem';
        $paddingY = isset($global['paddingY']) ? (string) $global['paddingY'] : '0.75rem';

        $css = $this->generateOneButtonClass(
            ".iw-variant--{$variantName} .iw-button--variant",
            $buttonStyle,
            $btnData,
            $paddingX,
            $paddingY,
        );

        $duration = ButtonEffectCatalog::resolveDuration((string) ($btnData['hoverDuration'] ?? ButtonEffectCatalog::DEFAULT_DURATION));
        $easing = ButtonEffectCatalog::resolveEasing((string) ($btnData['hoverEasing'] ?? ButtonEffectCatalog::DEFAULT_EASING));
        $opacityKey = (string) ($btnData['hoverOpacity'] ?? ButtonEffectCatalog::DEFAULT_OPACITY);
        // No pseudo-element on the native file button: a gradient border falls
        // back to its color there.
        $border = $this->resolveButtonBorder($btnData, false);

        $css .= ".iw-variant--{$variantName} .iw-form__file::file-selector-button {\n";
        if (isset($btnData['bg'])) {
            $css .= "  background-color: {$this->resolveColorValue((string) $btnData['bg'])};\n";
        }
        if (isset($btnData['text'])) {
            $css .= "  color: {$this->resolveColorValue((string) $btnData['text'])};\n";
        }
        if (isset($btnData['radius'])) {
            $css .= "  border-radius: {$this->resolveRadius((string) $btnData['radius'])};\n";
        }
        $css .= $border['css'];
        $css .= '  padding: ' . self::buttonPadding($border['widths'], $paddingX, $paddingY) . ";\n";
        $css .= "  transition: background-color {$duration} {$easing}, color {$duration} {$easing}, opacity {$duration} {$easing};\n";
        $css .= "}\n";

        $css .= ".iw-variant--{$variantName} .iw-form__file::file-selector-button:hover {\n";
        if (isset($btnData['hoverBg'])) {
            $css .= "  background-color: {$this->resolveColorValue((string) $btnData['hoverBg'])};\n";
        }
        if (isset($btnData['hoverText'])) {
            $css .= "  color: {$this->resolveColorValue((string) $btnData['hoverText'])};\n";
        }
        if (ButtonEffectCatalog::isActiveOpacity($opacityKey)) {
            $css .= '  opacity: ' . ButtonEffectCatalog::resolveOpacity($opacityKey) . ";\n";
        }
        $css .= "}\n";

        return $css;
    }

    /**
     * Generate CSS for block variant separator (hr) styles.
     *
     * Supports three modes:
     * - "style" (default): Predefined CSS styles (solid, dashed, dotted, double, gradient, wave, zigzag, dots, diamond)
     * - "image": The separator image is rendered via Twig, CSS just hides the default hr
     * - "none": Hides the hr completely
     *
     * @param string               $variantName The variant key
     * @param array<string, mixed> $props       The variant properties
     *
     * @return string CSS rules for the separator
     */
    private function generateSeparatorCss(string $variantName, array $props): string
    {
        $css = '';
        $prefix = ".iw-variant--{$variantName}";
        $hrColor = 'var(--iw-variant-hr-color, var(--color-border, #e5e7eb))';
        $mode = $props['separatorMode'] ?? 'style';
        $style = $props['separatorStyle'] ?? 'solid';

        // Hide hr when mode is "none" or "image" (image mode renders via Twig)
        if ('none' === $mode) {
            $css .= "{$prefix} hr,\n{$prefix} .block-separator {\n";
            $css .= "  display: none;\n";
            $css .= "}\n";

            return $css;
        }

        if ('image' === $mode) {
            $css .= "{$prefix} hr {\n";
            $css .= "  display: none;\n";
            $css .= "}\n";

            return $css;
        }

        // Style mode — generate CSS based on selected style
        switch ($style) {
            case 'dashed':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  border-top: 2px dashed {$hrColor};\n";
                $css .= "  background: none;\n";
                $css .= "  height: auto;\n";
                $css .= "}\n";
                break;

            case 'dotted':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  border-top: 2px dotted {$hrColor};\n";
                $css .= "  background: none;\n";
                $css .= "  height: auto;\n";
                $css .= "}\n";
                break;

            case 'double':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  border-top: 3px double {$hrColor};\n";
                $css .= "  background: none;\n";
                $css .= "  height: auto;\n";
                $css .= "}\n";
                break;

            case 'gradient':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  height: 2px;\n";
                $css .= "  background: linear-gradient(to right, transparent, {$hrColor}, transparent);\n";
                $css .= "}\n";
                break;

            case 'wave':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  height: 12px;\n";
                $css .= "  background: none;\n";
                $css .= "  background-image: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 12'%3E%3Cpath d='M0 6 Q12.5 0 25 6 T50 6 T75 6 T100 6' fill='none' stroke='currentColor' stroke-width='2'/%3E%3C/svg%3E\");\n";
                $css .= "  background-size: 100px 12px;\n";
                $css .= "  background-repeat: repeat-x;\n";
                $css .= "  color: {$hrColor};\n";
                $css .= "}\n";
                break;

            case 'zigzag':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  height: 10px;\n";
                $css .= "  background: none;\n";
                $css .= "  background-image: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 40 10'%3E%3Cpath d='M0 5 L10 0 L20 5 L30 0 L40 5 L30 10 L20 5 L10 10 Z' fill='none' stroke='currentColor' stroke-width='1.5'/%3E%3C/svg%3E\");\n";
                $css .= "  background-size: 40px 10px;\n";
                $css .= "  background-repeat: repeat-x;\n";
                $css .= "  color: {$hrColor};\n";
                $css .= "}\n";
                break;

            case 'dots':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  height: 6px;\n";
                $css .= "  background: none;\n";
                $css .= "  background-image: radial-gradient(circle, {$hrColor} 1.5px, transparent 1.5px);\n";
                $css .= "  background-size: 16px 6px;\n";
                $css .= "  background-repeat: repeat-x;\n";
                $css .= "  background-position: center;\n";
                $css .= "}\n";
                break;

            case 'diamond':
                $css .= "{$prefix} hr {\n";
                $css .= "  border: none;\n";
                $css .= "  height: 10px;\n";
                $css .= "  background: none;\n";
                $css .= "  background-image: url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 10'%3E%3Cpath d='M10 0 L15 5 L10 10 L5 5 Z' fill='currentColor'/%3E%3C/svg%3E\");\n";
                $css .= "  background-size: 20px 10px;\n";
                $css .= "  background-repeat: repeat-x;\n";
                $css .= "  color: {$hrColor};\n";
                $css .= "}\n";
                break;

            case 'solid':
            default:
                $css .= "{$prefix} hr {\n";
                $css .= "  background-color: {$hrColor};\n";
                $css .= "}\n";
                break;
        }

        return $css;
    }

    /**
     * Build the absolute file path for a compiled CSS file.
     *
     * @param ThemeConfig $theme The theme configuration
     *
     * @return string The absolute file path
     */
    private function buildFilePath(ThemeConfig $theme): string
    {
        return $this->cssOutputDir . '/' . $this->buildFilename($theme);
    }

    /**
     * Build the filename for a compiled CSS file.
     *
     * Uses the theme ID and a hash of the updatedAt timestamp to enable
     * cache busting when the theme is modified.
     *
     * @param ThemeConfig $theme The theme configuration
     *
     * @return string The filename (e.g. "theme-1-abc123.css")
     */
    private function buildFilename(ThemeConfig $theme): string
    {
        // Concatenating an empty fingerprint is a no-op, so a theme without
        // project contributions keeps the filename it has always had.
        $hash = md5($theme->getUpdatedAt()->format('U.u') . $this->contributionFingerprint);

        return sprintf('theme-%d-%s.css', $theme->getId() ?? 0, substr($hash, 0, 8));
    }

    /**
     * Determine if a background color is perceptually "light".
     *
     * Uses the ITU-R BT.601 luma formula (0.299R + 0.587G + 0.114B).
     * Non-hex values (rgba, named colors) default to light.
     *
     * @param string $color A CSS color value (ideally hex)
     *
     * @return bool True if the color is light (luminance > 0.5)
     */
    private function isLightBackground(string $color): bool
    {
        if (!str_starts_with($color, '#')) {
            return true;
        }

        $hex = ltrim($color, '#');

        if (3 === \strlen($hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        if (6 !== \strlen($hex)) {
            return true;
        }

        $r = hexdec(substr($hex, 0, 2));
        $g = hexdec(substr($hex, 2, 2));
        $b = hexdec(substr($hex, 4, 2));

        $luminance = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;

        return $luminance > 0.5;
    }

    /**
     * Ensure the CSS output directory exists.
     *
     * @throws \RuntimeException If the directory cannot be created
     */
    private function ensureOutputDir(): void
    {
        if (!is_dir($this->cssOutputDir)) {
            if (!mkdir($this->cssOutputDir, 0775, true) && !is_dir($this->cssOutputDir)) {
                throw new \RuntimeException(sprintf(
                    'Unable to create CSS output directory: %s',
                    $this->cssOutputDir,
                ));
            }
        }
    }
}
