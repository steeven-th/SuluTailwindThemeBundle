<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Service;

use ItechWorld\SuluTailwindThemeBundle\Color\ColorSet;
use ItechWorld\SuluTailwindThemeBundle\Color\Gradient;
use ItechWorld\SuluTailwindThemeBundle\Color\GradientSet;
use ItechWorld\SuluTailwindThemeBundle\Color\CardShadow;
use ItechWorld\SuluTailwindThemeBundle\Color\FooterVariantColors;
use ItechWorld\SuluTailwindThemeBundle\Color\VariantZones;
use ItechWorld\SuluTailwindThemeBundle\Entity\ThemeConfig;

/**
 * Translates between the admin form and the theme entity.
 *
 * The forms work with flat properties (`menuConfig_colors_bg`,
 * `typography_h1_size`); the entity stores nested JSON columns. This service
 * owns that contract in both directions: serializeTheme() flattens it out,
 * mapDataToEntity() puts it back.
 *
 * It lives outside the controller because none of it is about HTTP — and
 * because the Live Theme Editor recompiles a theme from form data *without
 * persisting it*, which previously meant reaching into a controller from
 * another controller. The prefixes and key lists are public for the same
 * reason: they describe the exchange format, not an internal detail.
 */
class ThemeFormMapper
{
    public function __construct(
        private readonly SlugValidator $slugValidator,
        private readonly CustomFieldSanitizer $customFieldSanitizer,
    ) {
    }

    /**
     * Prefix used for colors form fields.
     */
    public const PREFIX_COLORS = 'colors_';

    /**
     * Prefix used for borders form fields.
     */
    public const PREFIX_BORDERS = 'borders_';

    /**
     * Prefix used for site-wide default form fields (Defaults tab).
     */
    public const PREFIX_DEFAULTS = 'defaults_';

    /**
     * Prefix used for buttons form fields.
     */
    public const PREFIX_BUTTONS = 'buttons_';

    /**
     * Prefix used for typography assignment form fields.
     */
    public const PREFIX_TYPO_ASSIGNMENTS = 'typography_assignments_';

    /**
     * Prefix used for menu config form fields.
     */
    public const PREFIX_MENU = 'menuConfig_';

    /**
     * Prefix used for menu color form fields.
     */
    public const PREFIX_MENU_COLORS = 'menuConfig_colors_';

    /**
     * Prefix used for footer config form fields.
     */
    public const PREFIX_FOOTER = 'footerConfig_';

    /**
     * Prefix used for footer color form fields.
     */
    public const PREFIX_FOOTER_COLORS = 'footerConfig_colors_';

    /**
     * Prefixes of the open `custom` namespaces, one per JSON column.
     *
     * Everything else in this class is a closed list: a key the bundle does not
     * know is dropped, which is what a project extending the admin forms runs
     * into. These three prefixes are the way in. A field declared as
     * `menuConfig_custom_navbarHeight` lands in `menuConfig['custom']
     * ['navbarHeight']` and comes back out to Twig as
     * `menuConfig.custom.navbarHeight`, without the core keys ever losing their
     * strict contract.
     *
     * PREFIX_CUSTOM must be tested last when matching, since the other two
     * start with their column prefix and would otherwise never be reached.
     */
    public const PREFIX_CUSTOM = 'custom_';

    /**
     * Prefix used for project-defined menu fields.
     */
    public const PREFIX_MENU_CUSTOM = 'menuConfig_custom_';

    /**
     * Prefix used for project-defined footer fields.
     */
    public const PREFIX_FOOTER_CUSTOM = 'footerConfig_custom_';

    /**
     * Key under which project-defined fields are nested in each JSON column.
     */
    public const CUSTOM_NAMESPACE = 'custom';

    /**
     * Button-level global properties (shared across all buttons).
     *
     * These are stored under tokens.buttonsGlobal.<prop> but exposed in the
     * form as flat keys without a group segment (e.g. buttons_paddingX).
     */
    public const BUTTON_GLOBAL_PROPS = ['paddingX', 'paddingY', 'iconSize', 'iconGap'];

    /**
     * Typography assignment elements expected in the form.
     */
    public const TYPO_ELEMENTS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'body', 'link'];

    /**
     * Font role names for the 3 fixed font family slots.
     */
    public const FONT_ROLES = ['heading', 'body', 'accent'];

    /**
     * Article config keys (Articles tab), stored flat in tokens.
     */
    public const ARTICLE_KEYS = [
        'articles_newsStyle', 'articles_eventStyle', 'articles_blogStyle',
        'articles_listingStyle',
        'articles_showDates', 'articles_showAuthors', 'articles_showCategories',
        'articles_showTags', 'articles_showExcerpts',
        'articles_authorNameFormat', 'articles_showAuthorAvatars',
        // Reading components (article pages): share buttons, reading
        // progress, table of contents.
        'articles_shareEnabled', 'articles_sharePosition',
        'articles_shareNative', 'articles_shareCopy', 'articles_shareEmail',
        'articles_shareButtonStyle',
        'articles_readingProgressEnabled', 'articles_readingProgressSize',
        'articles_readingProgressColor',
        'articles_tocEnabled', 'articles_tocPosition', 'articles_tocDepth',
    ];

    /**
     * Site-wide transverse component config keys (Components tab), stored flat in tokens.
     */
    public const COMPONENT_KEYS = [
        'breadcrumbs_enabled', 'breadcrumbs_separator', 'breadcrumbs_align',
        'breadcrumbs_homeLink', 'breadcrumbs_homeLabel',
        // Semantic surfaces shared by all transverse components (sidebar,
        // pagination, breadcrumb, badges). Empty = derived from the theme.
        'components_surfaceBg', 'components_surfaceText', 'components_surfaceMuted',
        'components_surfaceBorder', 'components_surfaceAccent', 'components_surfaceOnAccent',
        // Per-component surface overrides (empty = inherit the global surfaces).
        'components_sidebarBg', 'components_sidebarText', 'components_sidebarMuted',
        'components_sidebarBorder', 'components_sidebarAccent', 'components_sidebarButtonStyle',
        'components_filtersToggleStyle', 'components_filtersToggleFloating', 'components_filtersToggleFloatingPosition',
        'components_filtersAutoSubmit',
        'components_sidebarStyle', 'components_filtersShowSearch', 'components_filtersShowSort',
        'components_filtersShowCategories', 'components_filtersShowTags',
        'components_backToTopEnabled', 'components_backToTopThreshold',
        'components_backToTopShape', 'components_backToTopSize', 'components_backToTopBg', 'components_backToTopHoverBg',
        'components_backToTopIconColor', 'components_backToTopIcon', 'components_backToTopIconMedia',
        'components_paginationText', 'components_paginationAccent',
        'components_paginationBg', 'components_paginationBorder',
        'components_paginationOnAccent', 'components_paginationRadius',
        // Labels worn by an article: the pills of a tag list and the filled
        // badge of a category. A badge key left empty follows the tag one,
        // which the compiler resolves - see ThemeCompiler::SETTING_FALLBACKS.
        'components_tagBg', 'components_tagText', 'components_tagBorder',
        'components_tagHoverBg', 'components_tagHoverText', 'components_tagHoverBorder',
        'components_tagRadius',
        'components_badgeBg', 'components_badgeText', 'components_badgeRadius',
        'components_badgeFontSize', 'components_badgePadding', 'components_badgeGap',
        'components_sidebarRadius', 'components_sidebarShadow', 'components_backToTopShadow',
        'components_paginationShadow', 'components_tagShadow', 'components_controlsShadow',
        // Spacing and text size, per component.
        'components_sidebarPadding', 'components_sidebarGap', 'components_sidebarFontSize',
        'components_tagPadding', 'components_tagGap', 'components_tagFontSize',
        'components_paginationPadding', 'components_paginationGap',
        'components_breadcrumbGap', 'components_breadcrumbFontSize',
        // Navigation controls: the arrows, dots and chevrons of a block.
        'components_controlsOnContentColor', 'components_controlsOnMediaColor',
        'components_controlsOnMediaBg',
        'components_controlsChevronIcon', 'components_controlsChevronIconSize',
        'components_controlsChevronIconCustom', 'components_controlsChevronIconMedia',
        'components_backToTopIconCustom',
        'components_controlsArrowIcon', 'components_controlsArrowIconCustom',
        'components_controlsArrowIconMedia', 'components_controlsArrowIconSize',
        'components_controlsShape', 'components_controlsButtonSize',
        'components_controlsOnMediaBgHover',
        'components_breadcrumbText', 'components_breadcrumbCurrent', 'components_breadcrumbAccent',
        // Leaflet maps (location block, form widget).
        'components_mapsTileProvider', 'components_mapsCustomTileUrl', 'components_mapsCustomAttribution',
        'components_mapsScrollZoom', 'components_mapsMarkerColor', 'components_mapsMarkerIcon',
        'components_mapsMarkerMedia',
        // Picture of the consent placeholders (embeds, videos, maps).
        'components_consentImage',
        'components_mapsPopupBg', 'components_mapsPopupText',
        'components_mapsControlsBg', 'components_mapsControlsText',
        // Site-wide card appearance (moved from the Articles tab in 3.0).
        'cardImageRatio', 'cardGap', 'cardSurface', 'cardPadding', 'cardImagePadded',
        'cardBorder', 'cardBorderWidth', 'cardBorderStyle',
        'cardShadow', 'cardShadowColor', 'cardShadowHoverColor',
        'cardHoverTransform', 'cardHoverImage', 'cardHoverBorder',
        'cardHoverDuration', 'cardHoverEasing', 'cardHoverLinksOnly',
        'cardTitleColor', 'cardTitleHoverColor', 'cardTextColor', 'cardBadgeBg', 'cardBadgeText',
        'cardTitleSize', 'cardTextSize',
        // Cards drawn by blocks (Blocks > Cards), twins of the card* keys above.
        'blockCardTitleSize', 'blockCardTextSize', 'blockCardPadding',
        'blockCardImageRatio', 'blockCardImageInset', 'blockCardHoverImage',
        'blockCardHoverTransform', 'blockCardHoverDuration', 'blockCardHoverEasing',
        'blockCardHoverLinksOnly',
        'blockCardShadow',
        // Site-wide image delivery (picture avif/webp pipeline).
        'imageAvif',
        // Credit and AI label of the images: how the credit shows, and the
        // corner of the rendered box both sit in.
        'imageCredits', 'imageNoticePosition',
        // Social sharing fallback (Open Graph / Twitter Card thumbnail).
        'components_shareDefaultImage',
        // Site-wide page hero (banner) appearance. Per-page content lives in
        // the page's Hero section; these drive how it is displayed everywhere.
        'pageHero_height', 'pageHero_parallax', 'pageHero_titleDisplay',
        'pageHero_alignX', 'pageHero_alignY', 'pageHero_shade', 'pageHero_breadcrumb',
        'pageHero_breadcrumbPosition', 'pageHero_imageFormat', 'pageHero_alignXNoImage',
        'pageHero_alignYWithImage', 'pageHero_alignYNoImage',
    ];

    /**
     * Properties for each typography assignment element.
     */
    public const TYPO_ASSIGNMENT_PROPS = ['family', 'weight', 'size', 'style', 'lineHeight'];

    /**
     * Scalar menuConfig keys (non-color).
     */
    public const MENU_SCALAR_KEYS = [
        'type', 'animation', 'slideDirection', 'navPosition', 'collapseAt', 'clickParentPage', 'childLevels',
        'displayLogoDesktop', 'displayLogoMobile', 'displaySiteName', 'displaySocialMedia',
        'displayLanguageSwitcher', 'languageSwitcherLabel', 'languageSwitcherPosition', 'languageSwitcherBarOrder',
        'logoDesktop', 'logoMobile', 'logoHeightDesktop', 'logoHeightMobile',
        // Bar size, read by ThemeCompiler: the effective height also depends on the logo.
        'barHeightDesktop', 'barHeightMobile', 'logoSpacing',
        // Width of the bar and position of the burger bar actions, read by the
        // menu templates and ThemeCompiler.
        'barWidth', 'barActionsPosition',
        'logoTransparentDesktop', 'logoTransparentMobile',
        'panelLayout', 'panelWidth', 'panelSide',
        'panelImage', 'panelImageFrom', 'panelContentPosition', 'panelL1Size', 'transparentNavbar', 'scrollBg', 'scrollHide',
        // Bar chrome, read by ThemeCompiler::compileMenu().
        'borderWidth', 'shadow', 'bgOpacity', 'blur',
        // Dropdowns of the bar, read by ThemeCompiler.
        'dropdownRadius', 'dropdownRadiusTop',
        // Chevron of the menus, read by components/_nav_arrow.html.twig.
        'chevronOwn', 'chevronIconCustom', 'chevronIcon', 'chevronIconMedia', 'chevronIconSize', 'chevronIconDirection', 'chevronRotate',
        'clickParentPageNavbar',
        'megamenuSource',
        'subMenuPanels', 'clickParentPagePanels', 'panelsParentLinkPosition',
        // Bar actions, read by menu/_bar_actions.html.twig and ThemeCompiler.
        'displayBarActions', 'barActionsBreakpoint',
        // Size of the menu buttons, read by ThemeCompiler.
        'buttonPaddingY', 'buttonPaddingX', 'buttonFontSize',
    ];

    /**
     * Footer config keys, stored in the dedicated footerConfig JSON column.
     *
     * Scalars and media objects only. The colors live in a nested `colors`
     * sub-object, carried by PREFIX_FOOTER_COLORS like the menu ones. The
     * former `variant` key is gone on purpose: left in this list, a save would
     * write it back after `iw-sulu:theme:migrate-footer-colors` removed it.
     */
    public const FOOTER_SCALAR_KEYS = [
        'type', 'mutedText',
        'displayLogo', 'logo', 'logoHeight', 'displaySiteName', 'siteNamePosition', 'tagline',
        'displaySocialMedia', 'copyright', 'displayConsentLink',
    ];

    /**
     * Serialize a ThemeConfig entity to flat keys matching form field names.
     *
     * @param ThemeConfig $theme The theme to serialize
     *
     * @return array<string, mixed> Flat key-value pairs for admin forms
     */
    public function serializeTheme(ThemeConfig $theme): array
    {
        $tokens = $theme->getTokens();
        $menuConfig = $theme->getMenuConfig();
        $footerConfig = $theme->getFooterConfig();

        $data = [
            'id' => $theme->getId(),
            'name' => $theme->getName(),
            'label' => $theme->getLabel(),
            'blockStyles' => $theme->getBlockStyles(),
            'createdAt' => $theme->getCreatedAt()->format('c'),
            'updatedAt' => $theme->getUpdatedAt()->format('c'),
            'createdBy' => $theme->getCreatedBy(),
            'changedBy' => $theme->getChangedBy(),
        ];

        // Palette: ordered list [{role, slug, value}] for the PaletteEditor field.
        // ColorSet normalizes the stored shape (new list or legacy map) and
        // guarantees the 10 base roles in canonical order.
        $colorSet = ColorSet::fromTokens($tokens);
        $data['palette'] = $colorSet->getColors();
        // Text colors stay as flat colors_* fields, sourced from tokens.textColors.
        $this->flattenDepth1($data, self::PREFIX_COLORS, $colorSet->getTextColors());
        // Gradients: ordered list for the GradientEditor field, normalized.
        $data['gradients'] = array_map(
            static fn (Gradient $gradient): array => $gradient->toArray(),
            GradientSet::fromTokens($tokens)->all(),
        );

        // Flatten borders (depth 1): tokens.borders.cardRadius → borders_cardRadius.
        // The legacy `radius` key (pre-3.0.0) pre-fills the new cardRadius field
        // so existing themes keep their value; it is rewritten on next save.
        $borders = $tokens['borders'] ?? [];
        if (!isset($borders['cardRadius']) && isset($borders['radius'])) {
            $borders['cardRadius'] = $borders['radius'];
        }
        unset($borders['radius']);
        $this->flattenDepth1($data, self::PREFIX_BORDERS, $borders);

        // Flatten site-wide block defaults (depth 1): tokens.defaults.blockGap
        // → defaults_blockGap. Shares the Defaults tab with the border radii.
        $this->flattenDepth1($data, self::PREFIX_DEFAULTS, $tokens['defaults'] ?? []);

        // The max width scope is a list, which flattenDepth1 skips by design.
        // A theme that never opened the modal has no scope stored, and null is
        // what tells the field to show the suggested selection.
        $scope = $tokens['defaults']['blockMaxWidthScope'] ?? null;
        $data[self::PREFIX_DEFAULTS . 'blockMaxWidthScope'] = \is_array($scope) ? array_values($scope) : null;

        // Buttons: repeatable block (tokens.buttons list → data.buttons) + flat
        // global padding (tokens.buttonsGlobal.paddingX → buttons_paddingX).
        $legacyIconGap = $tokens['defaults']['buttonIconGap'] ?? null;
        $this->flattenButtons($data, $tokens['buttons'] ?? [], $tokens['buttonsGlobal'] ?? [], \is_string($legacyIconGap) ? $legacyIconGap : null);

        // Typography: 3 fixed font family slots
        $this->serializeFontFamilySlots($data, $tokens['typography']['families'] ?? []);

        // Typography assignments (depth 2): tokens.typography.assignments.h1.family → typography_assignments_h1_family
        $this->flattenDepth2($data, self::PREFIX_TYPO_ASSIGNMENTS, $tokens['typography']['assignments'] ?? []);

        // The card shadow reaches the form as sliders, whatever is stored. A
        // theme saved before the editor holds a named size, and showing the
        // defaults for it would put the admin and the site out of step - the
        // first save would then write what the form displayed rather than what
        // the theme meant.
        $data['cardShadow'] = CardShadow::fromTokens($tokens)->toArray();

        // BlockVariants as Sulu block array (indexed array with 'type' field)
        $data['blockVariants'] = $this->serializeBlockVariants($tokens['blockVariants'] ?? []);

        // Flatten menuConfig scalars and nested colors
        $this->flattenMenuConfig($data, $menuConfig);

        // Flatten footerConfig scalars and nested colors. A footer still on its
        // variant shows the colors it renders with, and saving writes them.
        $footerConfig['colors'] = FooterVariantColors::inherit($footerConfig, $tokens['blockVariants'] ?? []);
        $this->flattenFooterConfig($data, $footerConfig);

        // Article configuration: flat keys passed through directly
        foreach (self::ARTICLE_KEYS as $key) {
            if (isset($tokens[$key])) {
                $data[$key] = $tokens[$key];
            }
        }

        // Components configuration (site-wide transverse components): flat keys
        foreach (self::COMPONENT_KEYS as $key) {
            if (isset($tokens[$key])) {
                $data[$key] = $tokens[$key];
            }
        }

        // The tags "Accent" field (pre-3.0.0 release) drove the whole hover
        // state without its name saying so, and became "Hover text". Its value
        // pre-fills the new field so an existing theme keeps its look; the old
        // key is dropped on the next save.
        if (!isset($data['components_tagHoverText']) && isset($tokens['components_tagAccent'])) {
            $data['components_tagHoverText'] = $tokens['components_tagAccent'];
        }

        // Project-defined fields, one namespace per JSON column
        $this->flattenCustom($data, self::PREFIX_CUSTOM, $tokens);
        $this->flattenCustom($data, self::PREFIX_MENU_CUSTOM, $menuConfig);
        $this->flattenCustom($data, self::PREFIX_FOOTER_CUSTOM, $footerConfig);

        return $data;
    }

    /**
     * Flatten a depth-1 associative array into prefixed keys.
     *
     * @param array<string, mixed> $data   Target array (mutated)
     * @param string               $prefix Key prefix (e.g. "colors_")
     * @param array<string, mixed> $source Source associative array
     */
    private function flattenDepth1(array &$data, string $prefix, array $source): void
    {
        foreach ($source as $key => $value) {
            if (!is_array($value)) {
                $data[$prefix . $key] = $value;
            }
        }
    }

    /**
     * Expose a `custom` namespace back to the admin form.
     *
     * The counterpart of {@see unflattenCustom}. Values are re-emitted as they
     * were stored: they went through the sanitizer on the way in, and the
     * project's own form definition is what gives them meaning.
     *
     * @param array<string, mixed> $data   Target array (mutated)
     * @param string               $prefix Custom prefix (e.g. "menuConfig_custom_")
     * @param array<string, mixed> $source The JSON column holding the namespace
     */
    private function flattenCustom(array &$data, string $prefix, array $source): void
    {
        $custom = $source[self::CUSTOM_NAMESPACE] ?? null;

        if (!is_array($custom)) {
            return;
        }

        foreach ($custom as $key => $value) {
            $data[$prefix . $key] = $value;
        }
    }

    /**
     * Collect the project-defined fields of one namespace from the posted data.
     *
     * Unlike the core groups, there is no key list to iterate: any prefixed key
     * is a candidate, and the sanitizer decides what survives. The namespace is
     * rebuilt from scratch on every save rather than merged into the existing
     * one, so a field removed from the project's form definition disappears
     * from storage instead of lingering forever.
     *
     * An absent namespace is left untouched: a payload that carries no custom
     * key at all (a partial update, or a form rendered before the project added
     * its fields) must not wipe what is already stored.
     *
     * @param array<string, mixed> $data     Source flat data
     * @param string               $prefix   Custom prefix (e.g. "menuConfig_custom_")
     * @param array<string, mixed> $existing The JSON column as currently stored
     *
     * @return array<string, mixed> The column, with its `custom` namespace refreshed
     */
    private function unflattenCustom(array $data, string $prefix, array $existing): array
    {
        $posted = [];

        foreach ($data as $key => $value) {
            if (\is_string($key) && \str_starts_with($key, $prefix)) {
                $posted[\substr($key, \strlen($prefix))] = $value;
            }
        }

        if ([] === $posted) {
            return $existing;
        }

        $clean = $this->customFieldSanitizer->sanitize($posted);

        if ([] === $clean) {
            unset($existing[self::CUSTOM_NAMESPACE]);

            return $existing;
        }

        $existing[self::CUSTOM_NAMESPACE] = $clean;

        return $existing;
    }

    /**
     * Flatten a depth-2 associative array into prefixed keys.
     *
     * @param array<string, mixed>                     $data   Target array (mutated)
     * @param string                                   $prefix Key prefix (e.g. "buttons_")
     * @param array<string, array<string, mixed>> $source Source 2-level associative array
     */
    private function flattenDepth2(array &$data, string $prefix, array $source): void
    {
        foreach ($source as $group => $props) {
            if (!is_array($props)) {
                continue;
            }
            foreach ($props as $prop => $value) {
                if (!is_array($value)) {
                    $data[$prefix . $group . '_' . $prop] = $value;
                }
            }
        }
    }

    /**
     * Flatten menuConfig into prefixed keys.
     *
     * Scalar keys become menuConfig_{key}, nested colors become menuConfig_colors_{key}.
     *
     * @param array<string, mixed> $data       Target array (mutated)
     * @param array<string, mixed> $menuConfig Source menu config
     */
    private function flattenMenuConfig(array &$data, array $menuConfig): void
    {
        // A transparent bar left transparent while the page scrolls is only
        // readable over dark sections, so the background comes back by
        // default. Mirrors the `?? true` of the menu templates, so the admin
        // shows what the site does for a theme saved before the setting.
        if (null === ($menuConfig['scrollBg'] ?? null)) {
            $menuConfig = $this->withMenuScalar($menuConfig, 'scrollBg', true);
        }

        foreach ($menuConfig as $key => $value) {
            if ('colors' === $key && is_array($value)) {
                foreach ($value as $colorKey => $colorValue) {
                    if (!is_array($colorValue)) {
                        $data[self::PREFIX_MENU_COLORS . $colorKey] = $colorValue;
                    }
                }
            } elseif (in_array($key, self::MENU_SCALAR_KEYS, true)) {
                // Pass through known keys (scalars + media objects like {id: X})
                $data[self::PREFIX_MENU . $key] = $value;
            }
        }
    }

    /**
     * Set a scalar of the menu config at the place a mapped-back config gives
     * it (the order of MENU_SCALAR_KEYS), so serializing, mapping back and
     * serializing again yields the same keys in the same order.
     *
     * @param array<string, mixed> $menuConfig The menu config
     * @param string               $key        One of MENU_SCALAR_KEYS
     * @param mixed                $value      The value to set
     *
     * @return array<string, mixed> The menu config with the key set
     */
    private function withMenuScalar(array $menuConfig, string $key, mixed $value): array
    {
        unset($menuConfig[$key]);
        $rank = array_search($key, self::MENU_SCALAR_KEYS, true);

        $result = [];
        $inserted = false;
        foreach ($menuConfig as $existingKey => $existingValue) {
            $existingRank = array_search($existingKey, self::MENU_SCALAR_KEYS, true);
            if (!$inserted && (false === $existingRank || $existingRank > $rank)) {
                $result[$key] = $value;
                $inserted = true;
            }
            $result[$existingKey] = $existingValue;
        }
        if (!$inserted) {
            $result[$key] = $value;
        }

        return $result;
    }

    /**
     * Flatten footerConfig into prefixed keys.
     *
     * Scalar keys become footerConfig_{key}, nested colors become
     * footerConfig_colors_{key}.
     *
     * @param array<string, mixed> $data         Target array (mutated)
     * @param array<string, mixed> $footerConfig Source footer config
     */
    private function flattenFooterConfig(array &$data, array $footerConfig): void
    {
        // Walked in the order of FOOTER_SCALAR_KEYS rather than the stored one,
        // which is the order mapping back produces, so a round trip is a fixed
        // point whatever order the column was written in.
        foreach (self::FOOTER_SCALAR_KEYS as $key) {
            if ('mutedText' === $key) {
                // Muted unless switched off. Mirrors the `?? true` of
                // ThemeCompiler, so the admin shows what the site does for a
                // theme saved before the setting existed.
                $data[self::PREFIX_FOOTER . $key] = $footerConfig[$key] ?? true;
            } elseif (array_key_exists($key, $footerConfig)) {
                // Pass through known keys (scalars + media objects like {id: X})
                $data[self::PREFIX_FOOTER . $key] = $footerConfig[$key];
            }
        }

        $colors = $footerConfig['colors'] ?? [];
        if (is_array($colors)) {
            foreach ($colors as $colorKey => $colorValue) {
                if (!is_array($colorValue)) {
                    $data[self::PREFIX_FOOTER_COLORS . $colorKey] = $colorValue;
                }
            }
        }
    }

    /**
     * Serialize font families from DB format into 3 fixed flat slots.
     *
     * DB: [{name, role, source, fallback}, ...]
     * Form: typography_heading_font (JSON string), etc.
     *
     * Also keeps the old _family / _source keys for backwards compatibility.
     *
     * @param array<string, mixed>               $data     Target array (mutated)
     * @param array<int, array<string, mixed>> $families DB font families
     */
    private function serializeFontFamilySlots(array &$data, array $families): void
    {
        // Index families by role for quick lookup
        $byRole = [];
        foreach ($families as $family) {
            $role = $family['role'] ?? 'body';
            $byRole[$role] = $family;
        }

        foreach (self::FONT_ROLES as $role) {
            $family = $byRole[$role] ?? [];
            $name = $family['name'] ?? '';
            $source = $family['source'] ?? 'google';

            // New composite field: JSON string
            $data['typography_' . $role . '_font'] = '' !== $name
                ? json_encode(['name' => $name, 'source' => $source])
                : '';

            // Keep old fields for backwards compatibility
            $data['typography_' . $role . '_family'] = $name;
            $data['typography_' . $role . '_source'] = $source;
        }
    }

    /**
     * Convert block variants from DB format (indexed array) to Sulu block format.
     *
     * DB: [{label, title, ...}, {label, title, ...}]
     * Form: [{type: "variant", label: ..., title: ...}, ...]
     *
     * @param array<int, array<string, mixed>> $variants DB block variants
     *
     * @return array<int, array<string, mixed>> Sulu block formatted variants
     */
    private function serializeBlockVariants(array $variants): array
    {
        $result = [];
        // Normalize so every variant carries a stable, unique slug (derived from
        // the label for legacy variants) before the admin edits it.
        foreach (VariantResolver::normalizeVariants($variants) as $props) {
            // The colors travel as ONE value, which is what lets a single field
            // type paint a preview and edit them on it: a Sulu field type gets
            // one value and cannot write into sibling properties. The stored
            // shape is untouched, `unflattenBlockVariants()` spreads them back.
            [$flat, $grouped] = VariantZones::split($props);
            $flat[VariantZones::GROUPED_KEY] = $grouped;

            $result[] = array_merge(['type' => 'variant'], $flat);
        }

        return $result;
    }

    // ─── Deserialization (flat form keys → Entity) ───────────────────────

    public function mapDataToEntity(array $data, ThemeConfig $theme): void
    {
        if (isset($data['name'])) {
            $theme->setName($data['name']);
        }

        if (isset($data['label'])) {
            $theme->setLabel($data['label']);
        }

        if (isset($data['blockStyles'])) {
            $theme->setBlockStyles($data['blockStyles']);
        }

        // Reconstruct tokens from flat keys, falling back to current DB state
        $tokens = $theme->getTokens();
        // Palette: the PaletteEditor field sends an ordered list of
        // {role, slug, value}. ColorSet re-guarantees the base roles/order;
        // SlugValidator enforces unique, well-formed, non-reserved slugs.
        $paletteInput = is_array($data['palette'] ?? null) ? $data['palette'] : [];
        $normalizedColors = ColorSet::fromTokens(['colors' => $paletteInput])->getColors();
        $this->slugValidator->validate($normalizedColors);
        $tokens['colors'] = $normalizedColors;
        // Gradients: the GradientEditor field sends the whole list. Slugs are
        // validated as typed, before normalizing could quietly rename one. An
        // older export without the key keeps the gradients already stored.
        if (\array_key_exists('gradients', $data)) {
            $gradientInput = \is_array($data['gradients']) ? array_values($data['gradients']) : [];
            $this->slugValidator->validateSlugs(array_map(
                static fn (mixed $gradient): mixed => \is_array($gradient) ? ($gradient['slug'] ?? null) : null,
                $gradientInput,
            ));
            $tokens['gradients'] = array_map(
                static fn (Gradient $gradient): array => $gradient->toArray(),
                GradientSet::fromTokens(['gradients' => $gradientInput])->all(),
            );
        }
        // Text colors are stored separately from the palette (no shades).
        $tokens['textColors'] = $this->unflattenDepth1($data, self::PREFIX_COLORS, $tokens['textColors'] ?? []);
        $tokens['borders'] = $this->unflattenDepth1($data, self::PREFIX_BORDERS, $tokens['borders'] ?? []);
        // Data migration: once cardRadius is saved, drop the legacy pre-3.0.0 key
        if (isset($tokens['borders']['cardRadius'])) {
            unset($tokens['borders']['radius']);
        }
        // Site-wide block defaults (Defaults tab), stored next to the borders.
        $tokens['defaults'] = $this->unflattenDepth1($data, self::PREFIX_DEFAULTS, $tokens['defaults'] ?? []);
        $tokens['defaults']['blockMaxWidthScope'] = $this->sanitizeMaxWidthScope($data[self::PREFIX_DEFAULTS . 'blockMaxWidthScope'] ?? null);
        // Buttons: repeatable list of {slug, label, ...} + separate global padding.
        // Validate slug uniqueness at save (collision rejected, not deduplicated).
        $legacyGlobal = $tokens['buttonsGlobal'] ?? ButtonResolver::extractLegacyGlobal($tokens['buttons'] ?? []);
        $tokens['buttons'] = $this->unflattenButtons($data);
        $this->slugValidator->validateSlugs(array_column($tokens['buttons'], 'slug'));
        $tokens['buttonsGlobal'] = $this->unflattenButtonsGlobal($data, $legacyGlobal);
        // The pictogram gap used to live in the block defaults. Carried over
        // before the old key goes, so saving any tab of a theme that never
        // opened the Buttons tab keeps the gap it had.
        if (isset($tokens['defaults']['buttonIconGap'])) {
            $tokens['buttonsGlobal']['iconGap'] ??= $tokens['defaults']['buttonIconGap'];
            unset($tokens['defaults']['buttonIconGap']);
        }
        $tokens['typography'] = $this->unflattenTypography($data, $tokens['typography'] ?? []);
        $tokens['blockVariants'] = $this->unflattenBlockVariants($data, $tokens['blockVariants'] ?? []);
        $this->slugValidator->validateSlugs(array_column($tokens['blockVariants'], 'slug'));

        // Article configuration: flat keys stored directly in tokens
        foreach (self::ARTICLE_KEYS as $key) {
            if (\array_key_exists($key, $data)) {
                $tokens[$key] = $data[$key];
            }
        }

        // Components configuration (site-wide transverse components): flat keys
        foreach (self::COMPONENT_KEYS as $key) {
            if (\array_key_exists($key, $data)) {
                $tokens[$key] = $data[$key];
            }
        }
        // Data migration: the renamed tags accent is gone once its successor
        // is stored, so the compiler stops reading it as a fallback.
        if (\array_key_exists('components_tagHoverText', $tokens)) {
            unset($tokens['components_tagAccent']);
        }

        // Project-defined token fields (custom_*). Collected last so a project
        // cannot shadow a core key: the closed lists above have already written
        // theirs, and these land in a namespace of their own.
        $tokens = $this->unflattenCustom($data, self::PREFIX_CUSTOM, $tokens);

        $theme->setTokens($tokens);

        // Reconstruct menuConfig from flat keys
        $menuConfig = $this->unflattenMenuConfig($data, $theme->getMenuConfig());
        $menuConfig = $this->unflattenCustom($data, self::PREFIX_MENU_CUSTOM, $menuConfig);
        $theme->setMenuConfig($menuConfig);

        // Reconstruct footerConfig from flat keys
        $footerConfig = $this->unflattenFooterConfig($data, $theme->getFooterConfig());
        $footerConfig = $this->unflattenCustom($data, self::PREFIX_FOOTER_CUSTOM, $footerConfig);
        $theme->setFooterConfig($footerConfig);
    }

    /**
     * Unflatten depth-1 prefixed keys back into an associative array.
     *
     * @param array<string, mixed> $data     Source flat data
     * @param string               $prefix   Key prefix to match
     * @param array<string, mixed> $existing Existing values (fallback)
     *
     * @return array<string, mixed> Reconstructed associative array
     */
    private function unflattenDepth1(array $data, string $prefix, array $existing): array
    {
        $found = false;
        foreach ($data as $key => $value) {
            if (str_starts_with($key, $prefix) && !is_array($value)) {
                $subKey = substr($key, strlen($prefix));
                // Skip keys that contain another underscore indicating depth-2
                if (!str_contains($subKey, '_')) {
                    $existing[$subKey] = $value;
                    $found = true;
                }
            }
        }

        return $existing;
    }

    /**
     * Normalize the block max width scope coming back from the admin form.
     *
     * The value reaches us from the browser, and each entry ends up compared
     * against a block type and style at render time, so anything that is not
     * a plain `type` or `type:style` identifier is dropped. Null is kept as
     * null: it means the scope was never set, which the renderer reads as the
     * suggested selection rather than as an empty one.
     *
     * @param mixed $value The raw form value
     *
     * @return list<string>|null The cleaned entries, or null when unset
     */
    private function sanitizeMaxWidthScope(mixed $value): ?array
    {
        if (!\is_array($value)) {
            return null;
        }

        $entries = [];
        foreach ($value as $entry) {
            if (\is_string($entry) && 1 === preg_match('/^[a-z][a-z0-9_]*(:[a-z][a-z0-9_]*)?$/', $entry)) {
                $entries[] = $entry;
            }
        }

        return array_values(array_unique($entries));
    }

    /**
     * Flatten button tokens for the admin form.
     *
     * Buttons become a Sulu block array under `data.buttons` (repeatable), and
     * the shared padding is flattened depth 1 without a group segment
     * (buttons_paddingX), because it is exposed as a standalone field.
     *
     * @param array<string, mixed> $data          Target array (mutated)
     * @param array<string, mixed> $buttons        Source buttons tokens (list or legacy map)
     * @param array<string, mixed> $buttonsGlobal  Source global padding tokens
     * @param string|null          $legacyIconGap  Pictogram gap of a theme saved when it was a block default
     */
    private function flattenButtons(array &$data, array $buttons, array $buttonsGlobal, ?string $legacyIconGap = null): void
    {
        // Buttons as a repeatable Sulu block: [{type:'button', slug, label, ...}].
        // ButtonResolver normalizes the stored shape (new list or legacy map) and
        // guarantees a unique slug on each button.
        $data['buttons'] = [];
        foreach (ButtonResolver::normalizeButtons($buttons) as $props) {
            $data['buttons'][] = array_merge(['type' => 'button'], $props);
        }

        // Global padding — flat form keys (no group segment), sourced from
        // tokens.buttonsGlobal (or the legacy buttons.global for old themes).
        $global = [] !== $buttonsGlobal ? $buttonsGlobal : ButtonResolver::extractLegacyGlobal($buttons);
        $global['iconGap'] ??= $legacyIconGap;
        foreach (self::BUTTON_GLOBAL_PROPS as $prop) {
            if (isset($global[$prop]) && !is_array($global[$prop])) {
                $data[self::PREFIX_BUTTONS . $prop] = $global[$prop];
            }
        }
    }

    /**
     * Rebuild the buttons list from the Sulu block array.
     *
     * Strips block metadata and derives a slug from the label when the field is
     * empty (defensive; the form makes it mandatory). Does NOT deduplicate: a
     * slug collision is rejected at save by the SlugValidator.
     *
     * @param array<string, mixed> $data Source form data
     *
     * @return list<array<string, mixed>> Reconstructed buttons
     */
    private function unflattenButtons(array $data): array
    {
        if (!isset($data['buttons']) || !is_array($data['buttons'])) {
            return [];
        }

        $result = [];
        foreach ($data['buttons'] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $props = $item;
            // `preview` is the admin preview field of the item, which holds no
            // value. Dropped in case the form ever sends it.
            unset($props['type'], $props['preview']);
            $slug = (isset($props['slug']) && is_string($props['slug'])) ? trim($props['slug']) : '';
            if ('' === $slug) {
                $label = (isset($props['label']) && is_string($props['label'])) ? $props['label'] : '';
                $slug = ButtonResolver::slugify($label);
            }
            $props['slug'] = $slug;
            $result[] = $props;
        }

        return $result;
    }

    /**
     * Rebuild the global button settings (padding, pictogram) from the flat form keys.
     *
     * @param array<string, mixed> $data     Source form data
     * @param array<string, mixed> $existing Existing global values (fallback)
     *
     * @return array<string, mixed> Reconstructed global padding
     */
    private function unflattenButtonsGlobal(array $data, array $existing): array
    {
        foreach (self::BUTTON_GLOBAL_PROPS as $prop) {
            $formKey = self::PREFIX_BUTTONS . $prop;
            if (isset($data[$formKey]) && !is_array($data[$formKey])) {
                $existing[$prop] = $data[$formKey];
            }
        }

        return $existing;
    }

    /**
     * Unflatten typography form data back into nested structure.
     *
     * Handles the 3 fixed font family slots (new _font JSON or legacy _family/_source)
     * and assignment properties.
     *
     * @param array<string, mixed> $data     Source flat data
     * @param array<string, mixed> $existing Existing typography config
     *
     * @return array<string, mixed> Reconstructed typography
     */
    private function unflattenTypography(array $data, array $existing): array
    {
        // Check for new composite _font fields first, fallback to legacy _family/_source
        $hasNewFont = false;
        $hasLegacySlots = false;

        foreach (self::FONT_ROLES as $role) {
            $fontKey = 'typography_' . $role . '_font';
            if (isset($data[$fontKey]) && '' !== $data[$fontKey]) {
                $hasNewFont = true;
                break;
            }
        }

        if (!$hasNewFont) {
            foreach (self::FONT_ROLES as $role) {
                $familyKey = 'typography_' . $role . '_family';
                if (isset($data[$familyKey]) && '' !== $data[$familyKey]) {
                    $hasLegacySlots = true;
                    break;
                }
            }
        }

        if ($hasNewFont || $hasLegacySlots) {
            // Index existing families by role to preserve fallback values
            $existingByRole = [];
            foreach ($existing['families'] ?? [] as $family) {
                $existingByRole[$family['role'] ?? 'body'] = $family;
            }

            $families = [];
            foreach (self::FONT_ROLES as $role) {
                $existingFamily = $existingByRole[$role] ?? [];

                // Try new composite _font field first
                $fontKey = 'typography_' . $role . '_font';
                $raw = $data[$fontKey] ?? '';

                if ('' !== $raw && is_string($raw)) {
                    $fontData = json_decode($raw, true);

                    if (is_array($fontData)) {
                        $name = $fontData['name'] ?? '';
                        $source = $fontData['source'] ?? 'google';
                    } else {
                        // Plain string fallback (backwards compat with plain text)
                        $name = $raw;
                        $source = $existingFamily['source'] ?? 'google';
                    }
                } else {
                    // Fallback to legacy _family / _source fields
                    $familyKey = 'typography_' . $role . '_family';
                    $sourceKey = 'typography_' . $role . '_source';
                    $name = $data[$familyKey] ?? '';
                    $source = $data[$sourceKey] ?? $existingFamily['source'] ?? 'google';
                }

                if ('' === $name && 'accent' === $role) {
                    // Accent is optional — skip if empty
                    continue;
                }

                $families[] = [
                    'name' => $name,
                    'role' => $role,
                    'source' => $source,
                    'fallback' => $existingFamily['fallback'] ?? 'system-ui, sans-serif',
                ];
            }
            $existing['families'] = $families;
        } elseif (isset($data['typography_fontFamilies']) && is_array($data['typography_fontFamilies'])) {
            // Legacy fallback: old block format (backwards compatibility)
            $existing['families'] = array_map(static function (array $blockItem): array {
                $weights = $blockItem['weights'] ?? '';
                if (is_string($weights)) {
                    $weights = array_map('intval', array_filter(explode(',', $weights)));
                }

                return [
                    'name' => $blockItem['family'] ?? '',
                    'role' => $blockItem['type'] ?? 'body',
                    'source' => $blockItem['source'] ?? 'google',
                    'weights' => $weights,
                    'fallback' => 'system-ui, sans-serif',
                ];
            }, $data['typography_fontFamilies']);
        }

        // Assignments from flat keys (all 5 properties)
        $assignments = $existing['assignments'] ?? [];
        foreach (self::TYPO_ELEMENTS as $element) {
            foreach (self::TYPO_ASSIGNMENT_PROPS as $prop) {
                $formKey = self::PREFIX_TYPO_ASSIGNMENTS . $element . '_' . $prop;
                if (isset($data[$formKey])) {
                    $assignments[$element][$prop] = $data[$formKey];
                }
            }
        }
        if (!empty($assignments)) {
            $existing['assignments'] = $assignments;
        }

        // Derive baseFontSize / baseLineHeight from body assignment for backwards compat
        $bodyAssignment = $assignments['body'] ?? [];
        if (!empty($bodyAssignment['size'])) {
            $existing['baseFontSize'] = $bodyAssignment['size'];
        }
        if (!empty($bodyAssignment['lineHeight'])) {
            $existing['baseLineHeight'] = $bodyAssignment['lineHeight'];
        }

        return $existing;
    }

    /**
     * Unflatten block variant form data back into an indexed array.
     *
     * Form: [{type: "variant", label: ..., title: ...}, ...]
     * DB: [{label: ..., title: ...}, ...]
     *
     * The position in the array IS the variant identifier (index 0, 1, 2...).
     *
     * @param array<string, mixed>                $data     Source flat data
     * @param array<int, array<string, mixed>> $existing Existing variants
     *
     * @return array<int, array<string, mixed>> Reconstructed variants
     */
    private function unflattenBlockVariants(array $data, array $existing): array
    {
        if (!isset($data['blockVariants']) || !is_array($data['blockVariants'])) {
            return $existing;
        }

        $result = [];

        foreach ($data['blockVariants'] as $blockItem) {
            if (!is_array($blockItem)) {
                continue;
            }

            $props = $blockItem;
            // Remove Sulu block metadata
            unset($props['type']);

            // Spread the grouped colors back to the flat keys the entity, the
            // compiler and the resolver have always used. Nothing downstream
            // knows about the grouping, and no stored theme needs migrating.
            //
            // Unknown keys inside the group are dropped rather than stored: the
            // value comes from the browser, and letting it write arbitrary keys
            // into the variant would be a way to smuggle anything into the
            // token JSON.
            $grouped = $props[VariantZones::GROUPED_KEY] ?? null;
            unset($props[VariantZones::GROUPED_KEY]);
            if (\is_array($grouped)) {
                foreach (VariantZones::keys() as $key) {
                    if (\array_key_exists($key, $grouped)) {
                        $props[$key] = $grouped[$key];
                    }
                }
            }
            // Derive a slug from the label only when empty (defensive; the form
            // makes it mandatory). Do NOT deduplicate here: a slug collision must
            // be REJECTED at save by the SlugValidator, not silently renamed
            // (which would break the other variant that already owned the slug).
            $slug = (isset($props['slug']) && is_string($props['slug'])) ? trim($props['slug']) : '';
            if ('' === $slug) {
                $label = (isset($props['label']) && is_string($props['label'])) ? $props['label'] : '';
                $slug = VariantResolver::slugify($label);
            }
            $props['slug'] = $slug;
            $result[] = $props;
        }

        // Allow saving empty variants (don't fallback to existing).
        return $result;
    }

    /**
     * Unflatten menuConfig form keys back into nested structure.
     *
     * @param array<string, mixed> $data     Source flat data
     * @param array<string, mixed> $existing Existing menu config
     *
     * @return array<string, mixed> Reconstructed menu config
     */
    private function unflattenMenuConfig(array $data, array $existing): array
    {
        // Scalar menuConfig keys
        foreach (self::MENU_SCALAR_KEYS as $key) {
            $formKey = self::PREFIX_MENU . $key;
            if (array_key_exists($formKey, $data)) {
                $existing[$key] = $data[$formKey];
            }
        }

        // Menu colors
        $colors = $existing['colors'] ?? [];
        foreach ($data as $key => $value) {
            if (str_starts_with($key, self::PREFIX_MENU_COLORS) && !is_array($value)) {
                $colorKey = substr($key, strlen(self::PREFIX_MENU_COLORS));
                $colors[$colorKey] = $value;
            }
        }
        if (!empty($colors)) {
            $existing['colors'] = $colors;
        }

        return $existing;
    }

    /**
     * Unflatten footerConfig form keys back into scalars and a colors sub-object.
     *
     * @param array<string, mixed> $data     Source flat data
     * @param array<string, mixed> $existing Existing footer config
     *
     * @return array<string, mixed> Reconstructed footer config
     */
    private function unflattenFooterConfig(array $data, array $existing): array
    {
        foreach (self::FOOTER_SCALAR_KEYS as $key) {
            $formKey = self::PREFIX_FOOTER . $key;
            if (array_key_exists($formKey, $data)) {
                $existing[$key] = $data[$formKey];
            }
        }

        $colors = $existing['colors'] ?? [];
        foreach ($data as $key => $value) {
            if (str_starts_with($key, self::PREFIX_FOOTER_COLORS) && !is_array($value)) {
                $colors[substr($key, strlen(self::PREFIX_FOOTER_COLORS))] = $value;
            }
        }
        if (!empty($colors)) {
            $existing['colors'] = $colors;
        }

        return $existing;
    }
}
