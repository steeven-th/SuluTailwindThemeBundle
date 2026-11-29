<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle;

use ItechWorld\SuluTailwindThemeBundle\Doctrine\JsonTextFunction;
use ItechWorld\SuluTailwindThemeBundle\Form\FormSubmissionHandler;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/**
 * Main bundle class for the SuluTailwindThemeBundle.
 *
 * Provides a complete theming system based on design tokens (JSON)
 * compiled to CSS custom properties for Sulu CMS 3.x.
 */
class ItechWorldSuluTailwindThemeBundle extends AbstractBundle
{
    /**
     * Available article template type keys.
     */
    private const ARTICLE_TYPES = ['news', 'event', 'blog_post'];

    /**
     * Settings a site may override, and the only ones.
     *
     * Keeps the `webspaces` node and the resolved settings in step: a section
     * offered there has to be readable through WebspaceSettings, and nothing
     * else should travel to it.
     */
    private const OVERRIDABLE_SECTIONS = ['title_editor', 'blocks', 'turnstile', 'consent', 'events'];

    /**
     * Extension alias of pixelopen/cloudflare-turnstile-bundle.
     */
    private const TURNSTILE_EXTENSION = 'pixel_open_cloudflare_turnstile';

    /**
     * How a site hands consent to its embeds, see consentNode().
     */
    public const CONSENT_MODES = ['placeholder', 'delegated', 'none'];

    /**
     * Cloudflare's "always passes" test keys.
     *
     * Used only as a boot-time placeholder while the feature is disabled: that
     * bundle marks `key` and `secret` as required and non-empty, so a project
     * that installs it without configuring it cannot start at all. They are
     * never a fallback for an enabled Turnstile — a challenge validating
     * everything is worse than no challenge, because it looks protected.
     */
    /**
     * Cloudflare's "always passes" test site key.
     *
     * Public so the theme can recognise it at runtime: used while the feature is
     * disabled it is a harmless placeholder, but reaching production with the
     * feature enabled means the challenge validates every visitor, robots
     * included - see ThemeExtension::getTurnstileStatus().
     */
    public const TURNSTILE_TEST_SITE_KEY = '1x00000000000000000000AA';
    private const TURNSTILE_TEST_SECRET_KEY = '1x0000000000000000000000000000000AA';

    /**
     * Define the bundle configuration schema.
     */
    public function configure(DefinitionConfigurator $definition): void
    {
        $definition->rootNode()
            ->children()
                ->scalarNode('google_fonts_api_key')
                    ->defaultNull()
                    ->info('Google Fonts API key (from env: %env(GOOGLE_FONTS_API_KEY)%)')
                ->end()
                ->arrayNode('article_templates')
                    ->addDefaultsIfNotSet()
                    ->info('Opt-in article templates (requires sulu/sulu article package)')
                    ->children()
                        ->booleanNode('enabled')
                            ->defaultFalse()
                            ->info('Enable article template registration')
                        ->end()
                        ->arrayNode('types')
                            ->defaultValue(self::ARTICLE_TYPES)
                            ->scalarPrototype()->end()
                            ->info('Whitelist of article types to register (news, event, blog_post)')
                            // A typo here used to register nothing and say
                            // nothing. Naming a type the bundle does not ship
                            // is a mistake worth stopping the build for.
                            ->validate()
                                ->ifTrue(static fn (array $types): bool => [] !== \array_diff($types, self::ARTICLE_TYPES))
                                ->thenInvalid(
                                    'Unknown article type in "itech_world_sulu_tailwind_theme.article_templates.types": %s. '
                                    . 'The bundle ships "' . \implode('", "', self::ARTICLE_TYPES) . '".',
                                )
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('required_button_styles')
                    ->scalarPrototype()->end()
                    ->defaultValue([])
                    ->info('Button style slugs the project CSS depends on. Reported by iw-sulu:theme:compile and iw:tailwind-theme:check when a theme lacks one')
                ->end()
                ->arrayNode('site_identity')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->arrayNode('extra_types')
                            ->scalarPrototype()->end()
                            ->defaultValue([])
                            ->info('LocalBusiness subtypes offered in the "Site identity" snippet on top of Organization, LocalBusiness, ProfessionalService and Person, e.g. [Restaurant, Dentist]. See https://schema.org/LocalBusiness')
                            // The value is written as is into the JSON-LD, where
                            // a misspelt type is silently ignored by Google.
                            ->validate()
                                ->ifTrue(static fn (array $types): bool => [] !== \array_filter(
                                    $types,
                                    static fn (mixed $type): bool => !\is_string($type) || 1 !== \preg_match('/^[A-Z][A-Za-z]+$/', $type),
                                ))
                                ->thenInvalid('Each "itech_world_sulu_tailwind_theme.site_identity.extra_types" entry must be a schema.org type name, e.g. "Restaurant": %s')
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('media')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('ai_label')
                            ->defaultTrue()
                            ->info('Show the EU "AI" icon and a translated label on every image whose origin, in the media library, is "Modified with AI" or "Generated by AI" (AI Act, article 50). Turn it off only when the site labels such images another way')
                        ->end()
                    ->end()
                ->end()
                ->arrayNode('fonts')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->booleanNode('self_host')
                            ->defaultTrue()
                            ->info('Serve the Google fonts of the theme from the site instead of fonts.googleapis.com, which receives the IP address of every visitor. Falls back to Google when the files cannot be fetched. Run iw-sulu:theme:fonts-download at deploy time to fetch them ahead of the first page')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->append($this->titleEditorNode(true))
            ->append($this->blocksNode(true))
            ->append($this->turnstileNode(true))
            ->append($this->consentNode(true))
            ->append($this->eventsNode(true))
            ->append($this->webspacesNode());
    }

    /**
     * Per-site overrides of the settings that may legitimately differ.
     *
     * One project serves several sites, and a setting written for the project
     * is not always right for each of them: the hosts one site embeds have
     * nothing to do with its neighbour's, and two sites with different style
     * guides do not open the same editorial freedoms.
     *
     * A site names only what it changes, everything else falling back to the
     * project-wide value above, so a single-site project never writes this key
     * and nothing changes for it.
     *
     * Not everything is overridable, deliberately. `blocks.code.allow_unsandboxed`
     * decides whether an editor may run pasted markup straight in the page, and
     * it stays a project-wide decision: opening it for one site would mean
     * shipping the checkbox to the whole admin, and a checkbox that does
     * nothing on the site you are editing is worse than no checkbox.
     *
     * @return ArrayNodeDefinition The `webspaces` node
     */
    private function webspacesNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('webspaces'))->getRootNode();

        $node
            ->info('Per-webspace overrides, keyed by webspace key. A site inherits every setting it does not name.')
            ->useAttributeAsKey('webspace')
            // Keys here are webspace keys, and Symfony would otherwise turn
            // "client-a" into "client_a" - a site that then matches nothing,
            // silently, since an unknown key simply falls back to the project.
            ->normalizeKeys(false)
            ->arrayPrototype()
                ->append($this->titleEditorNode(false))
                ->append($this->blocksNode(false))
                ->append($this->turnstileNode(false))
                ->append($this->consentNode(false))
                ->append($this->eventsNode(false))
            ->end();

        return $node;
    }

    /**
     * The `title_editor` node, as a project default or as a site override.
     *
     * The two differ on one point, and it matters: an override must carry no
     * defaults at all. A node filled with defaults cannot say "I did not touch
     * this", so merging it over the project config would silently reset every
     * setting the site did not name.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `title_editor` node
     */
    private function titleEditorNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('title_editor'))->getRootNode();

        $node->info('Which buttons the title editor field offers, per context. Defaults reproduce the shipped behavior, so leaving this out changes nothing.');

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $node->append($this->titleEditorContextNode(
            'blocks',
            $withDefaults,
            highlightDefault: true,
            colorDefault: false,
            info: 'Block headings. Their accent color comes from the block variant, so the palette button is off by default.',
        ));

        $node->append($this->titleEditorContextNode(
            'pages',
            $withDefaults,
            highlightDefault: false,
            colorDefault: true,
            info: 'Page hero titles and article subtitles. They sit outside any variant, so the palette button is on by default.',
        ));

        return $node;
    }

    /**
     * One context of the title editor: the buttons it offers there.
     *
     * @param string $name             Context name, `blocks` or `pages`
     * @param bool   $withDefaults     Whether the node carries the shipped defaults
     * @param bool   $highlightDefault Shipped value of the highlight button
     * @param bool   $colorDefault     Shipped value of the palette button
     * @param string $info             What this context covers
     *
     * @return ArrayNodeDefinition The context node
     */
    private function titleEditorContextNode(
        string $name,
        bool $withDefaults,
        bool $highlightDefault,
        bool $colorDefault,
        string $info,
    ): ArrayNodeDefinition {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder($name))->getRootNode();

        $node->info($info);

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $children = $node->children();

        $highlight = $children->booleanNode('highlight')
            ->info('Offer the highlight button, which colors the selection with the variant highlight color');

        $color = $children->booleanNode('color')
            ->info('Offer the palette button, letting an editor pick an explicit color per word');

        if ($withDefaults) {
            $highlight->defaultValue($highlightDefault);
            $color->defaultValue($colorDefault);
        }

        return $node;
    }

    /**
     * The `blocks` node, as a project default or as a site override.
     *
     * An override carries the iframe allowlist only: see webspacesNode() for
     * why the code block opt-in stays project-wide.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `blocks` node
     */
    private function blocksNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('blocks'))->getRootNode();

        $node->info('Per-block security settings');

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $node->append($this->iframeBlockNode($withDefaults));

        if ($withDefaults) {
            $node->append($this->codeBlockNode());
        }

        return $node;
    }

    /**
     * The iframe block settings: which hosts an embed may come from.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `iframe` node
     */
    private function iframeBlockNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('iframe'))->getRootNode();

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        /** @var ArrayNodeDefinition $allowedHosts */
        $allowedHosts = $node->children()
            ->arrayNode('allowed_hosts')
            ->info('Hosts the iframe block may embed (an entry also covers its subdomains). Empty allows any https host.');

        $allowedHosts->scalarPrototype();

        if ($withDefaults) {
            $allowedHosts->defaultValue([]);
        }

        return $node;
    }

    /**
     * The `consent` node, as a project default or as a site override.
     *
     * How an embed that waits for consent gets it is a fact about the site,
     * not about the block: either the bundle's placeholder asks the visitor,
     * or a cookie manager decides and the placeholder only opens its panel.
     * `delegated` works only once the project wired an adapter to
     * `window.iwConsent` (doc/consent.md), which is why it is chosen here, by
     * whoever wrote that adapter, rather than by an editor in a block.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `consent` node
     */
    private function consentNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('consent'))->getRootNode();

        $node->info('How third-party embeds that wait for consent get it (YouTube and Vimeo videos, iframe and code blocks set to wait)');

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $mode = $node->children()
            ->enumNode('mode')
            ->values(self::CONSENT_MODES)
            ->info('placeholder: the bundle asks the visitor. delegated: your cookie manager decides, through an adapter to window.iwConsent. none: everything loads straight away, for a site outside any consent requirement.');

        if ($withDefaults) {
            $mode->defaultValue('placeholder');

            // Project-wide only: the keys are the choices of a select in the
            // admin, which has no site to read an override from.
            $node->children()
                ->arrayNode('services')
                    ->info('Third-party services of the project, besides the ones the bundle sets (youtube, vimeo, openstreetmap, carto, maps). Each becomes a choice of the service fields of the admin. The label, company and privacy policy are what the placeholder shows until the "Third-party services" snippet says otherwise. Name the provider of a custom tile server under "maps".')
                    ->useAttributeAsKey('key')
                    // A service key is matched character for character by
                    // the cookie manager, "my-tool" must not become "my_tool".
                    ->normalizeKeys(false)
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('label')->defaultNull()->info('Name shown to the visitor and in the admin, the key when empty')->end()
                            ->scalarNode('company')->defaultNull()->info('Legal entity receiving the data')->end()
                            ->scalarNode('policy')->defaultNull()->info('URL of its privacy policy')->end()
                        ->end()
                    ->end()
                ->end();
        }

        return $node;
    }

    /**
     * The `events` node, as a project default or as a site override.
     *
     * An editor types an event time as a wall-clock time, with no timezone,
     * and Sulu stores it that way. This names the zone that time is meant in,
     * so the structured data can carry the right offset and the agenda can
     * tell when an event is over. It belongs to whoever deploys the site, not
     * to an editor: changing it shifts every published event at once.
     *
     * Left empty, PHP's own timezone applies (date.timezone), which keeps the
     * bundle neutral for a project that already sets it.
     *
     * The currency of event prices sits here for the same reason: it is a fact
     * about the site, and an editor typing a price only types the amount.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `events` node
     */
    private function eventsNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('events'))->getRootNode();

        $node->info('How event articles are dated');

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $timezone = $node->children()
            ->scalarNode('timezone')
            ->info('IANA timezone the event times are typed in, e.g. Europe/Paris. Empty means PHP\'s date.timezone.')
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => null !== $value && !\in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))
                ->thenInvalid('%s is not a known IANA timezone identifier.')
            ->end();

        if ($withDefaults) {
            $timezone->defaultNull();
        }

        $currency = $node->children()
            ->scalarNode('currency')
            ->info('ISO 4217 currency of event prices, e.g. EUR, CHF, CAD')
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !\is_string($value) || 1 !== \preg_match('/^[A-Z]{3}$/', $value))
                ->thenInvalid('%s is not an ISO 4217 currency code (three capital letters).')
            ->end();

        if ($withDefaults) {
            $currency->defaultValue('EUR');
        }

        return $node;
    }

    /**
     * The `turnstile` node, as a project default or as a site override.
     *
     * A site overrides its key pair and nothing else. Whether the field exists
     * at all stays project-wide: it decides whether the field type is
     * registered in the form builder, which happens once for the whole admin.
     *
     * Keys stay where they are, in environment variables. The site key is
     * public and already ships in the HTML, but the secret would otherwise end
     * up in the database, in backups, and in the exported JSON of a theme.
     *
     * @param bool $withDefaults True for the project-wide node, false for an override
     *
     * @return ArrayNodeDefinition The `turnstile` node
     */
    private function turnstileNode(bool $withDefaults): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('turnstile'))->getRootNode();

        $node->info('Cloudflare Turnstile field for SuluFormBundle');

        if ($withDefaults) {
            $node->addDefaultsIfNotSet();
        }

        $children = $node->children();

        if ($withDefaults) {
            $children->booleanNode('enabled')
                ->defaultFalse()
                ->info('Offer the Turnstile field in the form builder and verify submitted tokens. Project-wide: the field type is registered once for the whole admin.');
        }

        $siteKey = $children->scalarNode('site_key')
            ->info('Cloudflare site key (from env: %env(TURNSTILE_KEY)%)');

        $secretKey = $children->scalarNode('secret_key')
            ->info('Cloudflare secret key (from env: %env(TURNSTILE_SECRET)%)');

        if (!$withDefaults) {
            return $node;
        }

        $siteKey->defaultNull();
        $secretKey->defaultNull();

        // Enabled without keys renders no widget while still refusing every
        // submission, which reads as a broken form rather than a misconfigured
        // one. It used to be caught by pixelopen, whose keys were required, and
        // dropping that package would have dropped the guard with it.
        //
        // This sees the raw value, so `%env(TURNSTILE_KEY)%` always passes: the
        // guard is against forgetting to declare the keys, not against an empty
        // environment variable. That one surfaces at runtime as the
        // `missing_key` status.
        $node->validate()
            ->ifTrue(static fn (array $turnstile): bool => ($turnstile['enabled'] ?? false)
                && (null === ($turnstile['site_key'] ?? null) || null === ($turnstile['secret_key'] ?? null)))
            ->thenInvalid(
                'Cloudflare Turnstile is enabled but "site_key" and "secret_key" are not both configured '
                . 'under "itech_world_sulu_tailwind_theme.turnstile". A challenge without keys renders '
                . 'nothing and refuses every submission.',
            )
        ->end();

        return $node;
    }

    /**
     * The code block opt-in. Project-wide only, never per site.
     *
     * @return ArrayNodeDefinition The `code` node
     */
    private function codeBlockNode(): ArrayNodeDefinition
    {
        /** @var ArrayNodeDefinition $node */
        $node = (new TreeBuilder('code'))->getRootNode();

        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->booleanNode('allow_unsandboxed')
                    ->defaultFalse()
                    ->info('Expose a per-block checkbox letting editors run pasted markup directly in the page. Makes anyone able to edit a page able to execute JavaScript on the site, including in the admin preview. Leave false unless every editor is trusted at administrator level. Project-wide on purpose, it cannot be overridden per site.')
                ->end()
            ->end();

        return $node;
    }

    /**
     * Prepend configuration into other bundles (sulu_admin, sulu_media, doctrine).
     */
    public function prependExtension(
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        // Register the theme's image formats (iw_theme_*, iw_og_image). Without
        // them the templates fall back to the untouched original file, so images
        // are served full-size, uncropped and without their WebP/AVIF variants.
        if ($builder->hasExtension('sulu_media')) {
            $builder->prependExtensionConfig('sulu_media', [
                'image_format_files' => [
                    __DIR__ . '/../config/image-formats.xml',
                ],
            ]);
        }

        // A form handled by FormSubmissionHandler lives in a page served from a
        // long-lived proxy cache, where a session-bound CSRF token would be the
        // one of whoever warmed that cache - so every later submission would
        // fail, in production only. Declaring the id stateless makes Symfony
        // validate it on the origin of the request instead, and doing it here
        // means a project has nothing to configure. Prepended, so the value
        // adds itself to Symfony's own ids and to the project's.
        if ($builder->hasExtension('framework')) {
            $builder->prependExtensionConfig('framework', [
                'csrf_protection' => [
                    'stateless_token_ids' => [FormSubmissionHandler::CSRF_TOKEN_ID],
                ],
            ]);
        }

        // The bundle no longer uses pixelopen/cloudflare-turnstile-bundle, but a
        // project may still have it installed. Keep feeding it credentials so
        // its presence alone cannot stop the container from compiling.
        $this->prependTurnstileConfig($builder);

        // Register Doctrine ORM mapping for this bundle's entities, and the
        // one DQL function it needs: Sulu keeps the fields of a template in a
        // JSON column, so ordering an agenda on the date an editor typed means
        // reading inside that column, which DQL cannot do on its own.
        if ($builder->hasExtension('doctrine')) {
            $builder->prependExtensionConfig('doctrine', [
                'orm' => [
                    'dql' => [
                        'string_functions' => [
                            'IW_JSON_TEXT' => JsonTextFunction::class,
                        ],
                    ],
                    'mappings' => [
                        'ItechWorldSuluTailwindThemeBundle' => [
                            'type' => 'attribute',
                            'is_bundle' => false,
                            'dir' => __DIR__ . '/Entity',
                            'prefix' => 'ItechWorld\\SuluTailwindThemeBundle\\Entity',
                            'alias' => 'ItechWorldSuluTailwindThemeBundle',
                        ],
                    ],
                ],
            ]);
        }

        // Register Sulu admin resources: lists, forms, and API routes
        if ($builder->hasExtension('sulu_admin')) {
            $builder->prependExtensionConfig('sulu_admin', [
                'lists' => [
                    'directories' => [
                        __DIR__ . '/../config/lists',
                    ],
                ],
                'forms' => [
                    'directories' => [
                        __DIR__ . '/../config/forms',
                    ],
                ],
                'resources' => [
                    'iw_theme_configs' => [
                        'routes' => [
                            'list' => 'iw_sulu_tailwind_theme.get_theme_configs',
                            'detail' => 'iw_sulu_tailwind_theme.get_theme_config',
                        ],
                    ],
                    'iw_webspace_themes' => [
                        'routes' => [
                            'detail' => 'iw_sulu_tailwind_theme.get_webspace_theme',
                        ],
                    ],
                ],
            ]);

            // The icon library the theme offers wherever an editor picks a
            // pictogram. Sulu already carries the whole chain - the
            // `single_icon_selection` field, its searchable overlay, and an
            // `svg://` provider that reads a directory of files and caches it -
            // so the bundle only has to say where its icons live.
            //
            // Two sets rather than one: outline and solid are the same 324
            // icons in two weights, and an editor picks a weight, not a
            // library. Heroicons ships them under MIT, see
            // assets/icons/heroicons/LICENSE.
            $builder->prependExtensionConfig('sulu_admin', [
                'icon_sets' => [
                    'iw_theme_outline' => 'svg://' . __DIR__ . '/../assets/icons/heroicons/24/outline',
                    'iw_theme_solid' => 'svg://' . __DIR__ . '/../assets/icons/heroicons/24/solid',
                ],
            ]);

            // Register page template directories
            $builder->prependExtensionConfig('sulu_admin', [
                'templates' => [
                    'page' => [
                        'directories' => [
                            'iw_sulu_tailwind_theme' => __DIR__ . '/../config/templates/pages',
                        ],
                    ],
                ],
            ]);

            // Register global block type directories
            $builder->prependExtensionConfig('sulu_admin', [
                'templates' => [
                    'block' => [
                        'directories' => [
                            'iw_sulu_tailwind_theme' => __DIR__ . '/../config/templates/blocks',
                        ],
                    ],
                ],
            ]);

            // Register the form block variant based on SuluFormBundle availability.
            // When the bundle is installed, the form block includes a single_form_selection
            // field; otherwise it only offers a Twig template path input.
            $formBlockDir = class_exists(\Sulu\Bundle\FormBundle\SuluFormBundle::class)
                ? __DIR__ . '/../config/templates/blocks-form-bundle'
                : __DIR__ . '/../config/templates/blocks-form';

            $builder->prependExtensionConfig('sulu_admin', [
                'templates' => [
                    'block' => [
                        'directories' => [
                            'iw_sulu_tailwind_theme_form' => $formBlockDir,
                        ],
                    ],
                ],
            ]);

            // Register the code block variant. The escape-hatch checkbox that
            // disables the sandbox only exists in the admin form when the
            // project explicitly opted in, so an editor is never offered a
            // decision the project has not made. Same trick as the form block:
            // both files declare <key>code</key>, only one directory is loaded.
            $codeBlockDir = $this->isUnsandboxedCodeAllowed($builder)
                ? __DIR__ . '/../config/templates/blocks-code-open'
                : __DIR__ . '/../config/templates/blocks-code';

            $builder->prependExtensionConfig('sulu_admin', [
                'templates' => [
                    'block' => [
                        'directories' => [
                            'iw_sulu_tailwind_theme_code' => $codeBlockDir,
                        ],
                    ],
                ],
            ]);

            // Register article template directories (opt-in, requires SuluArticleBundle)
            $this->registerArticleTemplates($builder);

            // Register snippet template directories
            $builder->prependExtensionConfig('sulu_admin', [
                'templates' => [
                    'snippet' => [
                        'directories' => [
                            'iw_sulu_tailwind_theme' => __DIR__ . '/../config/templates/snippets',
                        ],
                    ],
                ],
            ]);
        }
    }

    /**
     * Load bundle services and set configuration parameters.
     */
    public function loadExtension(
        array $config,
        ContainerConfigurator $container,
        ContainerBuilder $builder,
    ): void {
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.css_output_dir',
            '%kernel.project_dir%/var/cache/iw_sulu_tailwind_theme',
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.google_fonts_api_key',
            $config['google_fonts_api_key'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.article_templates_enabled',
            $config['article_templates']['enabled'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.article_templates_types',
            $config['article_templates']['types'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.required_button_styles',
            $config['required_button_styles'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.fonts.self_host',
            $config['fonts']['self_host'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.site_identity.extra_types',
            $config['site_identity']['extra_types'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.media.ai_label',
            $config['media']['ai_label'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.title_editor',
            $config['title_editor'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.blocks.iframe.allowed_hosts',
            $config['blocks']['iframe']['allowed_hosts'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.blocks.code.allow_unsandboxed',
            $config['blocks']['code']['allow_unsandboxed'],
        );
        // What WebspaceSettings resolves per site: the project-wide values, and
        // the table of what each site changes. Passed as two plain arrays so
        // the service never has to know the configuration tree.
        $settings = [];
        foreach (self::OVERRIDABLE_SECTIONS as $section) {
            $settings[$section] = $config[$section];
        }

        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.settings',
            $settings,
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.settings_by_webspace',
            $config['webspaces'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.consent.services',
            $config['consent']['services'],
        );
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.turnstile.enabled',
            $config['turnstile']['enabled'],
        );
        // The site key is public by design (it ships in the HTML), and a form
        // written in Twig template mode has no other way to reach it: the
        // widget of the SuluFormBundle mode is a form field, out of reach
        // there. Exposing it here keeps the credentials declared in one place.
        $container->parameters()->set(
            'itech_world_sulu_tailwind_theme.turnstile.site_key',
            $config['turnstile']['site_key'],
        );

        $container->import('../config/services.yaml');

        // The Turnstile field rides on SuluFormBundle, which is optional: it is
        // only usable when that bundle is present and the project opted in.
        // Its absence must leave the app booting normally, simply without the
        // field.
        //
        // Registration is checked against kernel.bundles rather than
        // class_exists(): a package can sit in vendor/ (so its classes
        // autoload) while its bundle was never added to config/bundles.php.
        // Its form type would then not exist as a service and every form
        // holding the field would break at render time.
        if ($config['turnstile']['enabled'] && $this->hasTurnstileDependencies($builder)) {
            $container->import('../config/services_turnstile.yaml');
        }
    }

    /**
     * Whether the bundle backing the Turnstile field is registered.
     *
     * @param ContainerBuilder $builder The container builder
     *
     * @return bool True when the field can safely be offered
     */
    private function hasTurnstileDependencies(ContainerBuilder $builder): bool
    {
        $bundles = $builder->hasParameter('kernel.bundles') ? $builder->getParameter('kernel.bundles') : [];

        if (!\is_array($bundles)) {
            return false;
        }

        return \array_key_exists('SuluFormBundle', $bundles);
    }

    /**
     * Prepend the Turnstile credentials into pixelopen's extension, if present.
     *
     * Nothing in this bundle depends on that package any more: the widget, the
     * token check and the key pair are all resolved here, per site, which it
     * cannot express. It is only handled because a project that installed it
     * for the previous version - or for anything else - must keep booting: the
     * package requires `key` and `secret` to be set and non-empty, so having it
     * in vendor/ without configuring it prevents the container from compiling
     * at all.
     *
     * Prepending keeps a project's own
     * config/packages/pixel_open_cloudflare_turnstile.yaml authoritative: a
     * prepended value always loses against an explicitly configured one.
     *
     * Only the project-wide pair travels here. A per-site override cannot: the
     * package holds one pair for the whole application, which is the very
     * limitation that made the bundle take the feature over.
     *
     * @param ContainerBuilder $builder The container builder
     */
    private function prependTurnstileConfig(ContainerBuilder $builder): void
    {
        if (!$builder->hasExtension(self::TURNSTILE_EXTENSION)) {
            return;
        }

        $turnstile = $this->resolveTurnstileConfig($builder);

        // `enable: false` short-circuits both the widget and the token check in
        // pixelopen, which is what "disabled" has to mean end to end.
        $config = ['enable' => $turnstile['enabled']];

        if (null !== $turnstile['site_key']) {
            $config['key'] = $turnstile['site_key'];
        }
        if (null !== $turnstile['secret_key']) {
            $config['secret'] = $turnstile['secret_key'];
        }

        if (!$turnstile['enabled']) {
            // Nothing is verified while disabled, so placeholders are harmless
            // here — and they are what keeps an unconfigured install bootable.
            $config['key'] ??= self::TURNSTILE_TEST_SITE_KEY;
            $config['secret'] ??= self::TURNSTILE_TEST_SECRET_KEY;
        }

        $builder->prependExtensionConfig(self::TURNSTILE_EXTENSION, $config);
    }

    /**
     * Resolve the turnstile config from raw extension config arrays.
     *
     * prependExtension() runs before configuration processing, so the values
     * have to be merged by hand — same approach as the code block above.
     *
     * @param ContainerBuilder $builder The container builder
     *
     * @return array{enabled: bool, site_key: string|null, secret_key: string|null}
     */
    private function resolveTurnstileConfig(ContainerBuilder $builder): array
    {
        $resolved = [
            'enabled' => false,
            'site_key' => null,
            'secret_key' => null,
        ];

        foreach ($builder->getExtensionConfig('itech_world_sulu_tailwind_theme') as $config) {
            if (!isset($config['turnstile']) || !\is_array($config['turnstile'])) {
                continue;
            }

            $turnstile = $config['turnstile'];

            if (isset($turnstile['enabled'])) {
                $resolved['enabled'] = (bool) $turnstile['enabled'];
            }
            foreach (['site_key', 'secret_key'] as $key) {
                if (isset($turnstile[$key]) && \is_string($turnstile[$key]) && '' !== $turnstile[$key]) {
                    $resolved[$key] = $turnstile[$key];
                }
            }
        }

        return $resolved;
    }

    /**
     * Whether the project allows editors to disable the code block sandbox.
     *
     * Read from the raw extension config: prependExtension() runs before config
     * processing, so the processed values are not available yet.
     *
     * @param ContainerBuilder $builder The container builder
     *
     * @return bool True when the unsandboxed checkbox must be exposed
     */
    private function isUnsandboxedCodeAllowed(ContainerBuilder $builder): bool
    {
        $allowed = false;

        foreach ($builder->getExtensionConfig('itech_world_sulu_tailwind_theme') as $config) {
            if (isset($config['blocks']['code']['allow_unsandboxed'])) {
                $allowed = (bool) $config['blocks']['code']['allow_unsandboxed'];
            }
        }

        return $allowed;
    }

    /**
     * Register the article templates the project asked for.
     *
     * Checks both that the SuluArticleBundle is available and that the
     * developer has opted in via the article_templates config.
     *
     * Each type lives in its own directory under config/templates/articles/,
     * and only the listed ones are registered. That layout is what makes the
     * `types` whitelist mean anything: Sulu registers directories, so a single
     * directory holding the three types could only ever be taken whole - which
     * it was, silently, while the documentation promised otherwise.
     *
     * A type left out is not registered at all, so it brings no list tab and
     * no security context either. Restricting types per site is a different
     * question and has no answer here: an article is attached to a site in its
     * own settings, long after it was created from a type.
     *
     * @param ContainerBuilder $builder The container builder
     */
    private function registerArticleTemplates(ContainerBuilder $builder): void
    {
        if (!class_exists(\Sulu\Article\Infrastructure\Symfony\HttpKernel\SuluArticleBundle::class)) {
            return;
        }

        // Read raw config to check if article templates are enabled.
        // prependExtension() runs before loadExtension(), so processed
        // config is not available yet — we must inspect the raw arrays.
        $articleConfig = $this->resolveArticleConfig($builder);

        if (!$articleConfig['enabled']) {
            return;
        }

        $directories = [];
        foreach ($articleConfig['types'] as $type) {
            $directory = __DIR__ . '/../config/templates/articles/' . $type;

            if (!\is_dir($directory)) {
                continue;
            }

            $directories['iw_sulu_tailwind_theme_' . $type] = $directory;
        }

        if ([] === $directories) {
            return;
        }

        $builder->prependExtensionConfig('sulu_admin', [
            'templates' => [
                'article' => [
                    'directories' => $directories,
                ],
            ],
        ]);
    }

    /**
     * Resolve article_templates config from raw extension config arrays.
     *
     * Since prependExtension() runs before config processing, we must
     * manually merge the raw config arrays to find the effective values.
     *
     * @return array{enabled: bool, types: list<string>}
     */
    private function resolveArticleConfig(ContainerBuilder $builder): array
    {
        $defaults = [
            'enabled' => false,
            'types' => self::ARTICLE_TYPES,
        ];

        $configs = $builder->getExtensionConfig('itech_world_sulu_tailwind_theme');

        foreach ($configs as $config) {
            if (isset($config['article_templates']['enabled'])) {
                $defaults['enabled'] = (bool) $config['article_templates']['enabled'];
            }
            if (isset($config['article_templates']['types'])) {
                $defaults['types'] = (array) $config['article_templates']['types'];
            }
        }

        return $defaults;
    }
}
