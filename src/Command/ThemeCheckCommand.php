<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Command;

use ItechWorld\SuluTailwindThemeBundle\Color\ColorSet;
use ItechWorld\SuluTailwindThemeBundle\Consent\ConsentServiceAudit;
use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentity;
use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentityAudit;
use ItechWorld\SuluTailwindThemeBundle\Content\Migration\ButtonFieldAudit;
use ItechWorld\SuluTailwindThemeBundle\Media\ImageRatioCatalog;
use ItechWorld\SuluTailwindThemeBundle\Repository\ThemeConfigRepository;
use ItechWorld\SuluTailwindThemeBundle\Service\AppearanceOverrideAudit;
use ItechWorld\SuluTailwindThemeBundle\Service\ButtonResolver;
use ItechWorld\SuluTailwindThemeBundle\Service\ButtonStyleAudit;
use ItechWorld\SuluTailwindThemeBundle\Service\GradientReferenceAudit;
use ItechWorld\SuluTailwindThemeBundle\Service\RequiredButtonStyles;
use ItechWorld\SuluTailwindThemeBundle\Repository\WebspaceThemeRepository;
use ItechWorld\SuluTailwindThemeBundle\Service\ThemeCompiler;
use Sulu\Component\Webspace\Manager\WebspaceManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Diagnostic command that checks the integration health of the Tailwind Theme Bundle.
 *
 * Verifies: active theme exists per webspace, CSS is compiled,
 * bridge CSS is importable, and Stimulus assets are registered. Reports the
 * content the rendering cannot flag on its own: buttons in the old shape or
 * naming a style their theme lacks, and per-site choices pointing nowhere.
 */
#[AsCommand(
    name: 'iw:tailwind-theme:check',
    description: 'Run integration diagnostics for the Tailwind Theme Bundle',
)]
class ThemeCheckCommand extends Command
{
    /**
     * The palette names Tailwind ships with.
     *
     * A colour named after one of them takes its utilities over: the theme
     * stylesheet is plain CSS while Tailwind's utilities sit in a layer, and
     * unlayered rules win whatever the order. `text-rose-500` would then paint
     * the theme colour everywhere the project already used it, silently, which
     * is worth a word even though the name is the user's to choose.
     */
    private const TAILWIND_PALETTES = [
        'slate', 'gray', 'zinc', 'stone', 'red', 'orange', 'amber', 'yellow',
        'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo',
        'violet', 'purple', 'fuchsia', 'pink', 'rose',
    ];

    /**
     * What each problem of a site identity means for the site.
     */
    private const SITE_IDENTITY_PROBLEMS = [
        SiteIdentity::PROBLEM_WITHOUT_NAME => 'no name, nothing is emitted.',
        SiteIdentity::PROBLEM_LOCAL_WITHOUT_PLACE => 'a local business with neither an address nor a served area, which Google treats as incomplete.',
        SiteIdentity::PROBLEM_INVALID_SLOT => 'an opening slot without a day or an hour, or closing before it opens, left out of the JSON-LD.',
    ];

    public function __construct(
        private readonly ThemeConfigRepository $themeRepository,
        private readonly WebspaceThemeRepository $webspaceThemeRepository,
        private readonly WebspaceManagerInterface $webspaceManager,
        private readonly ThemeCompiler $compiler,
        private readonly AppearanceOverrideAudit $appearanceAudit,
        private readonly ButtonFieldAudit $buttonFieldAudit,
        private readonly ButtonStyleAudit $buttonStyleAudit,
        private readonly GradientReferenceAudit $gradientAudit,
        private readonly RequiredButtonStyles $requiredButtonStyles,
        private readonly KernelInterface $kernel,
        private readonly string $cssOutputDir,
        private readonly ?ConsentServiceAudit $consentServiceAudit = null,
        private readonly ?ImageRatioCatalog $imageRatios = null,
        private readonly ?SiteIdentityAudit $siteIdentityAudit = null,
    ) {
        parent::__construct();
    }

    /**
     * Execute the diagnostic checks.
     *
     * @param InputInterface  $input  The console input
     * @param OutputInterface $output The console output
     *
     * @return int The command exit code (SUCCESS if all critical checks pass)
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $io->title('Tailwind Theme Bundle — Diagnostic');

        $hasErrors = false;
        $checks = [];

        // ── Check 1: Themes in database ──
        $themes = $this->themeRepository->findAll();
        if (empty($themes)) {
            $checks[] = ['<fg=red>✗</>', 'Themes in database', 'No themes found. Run iw-sulu:theme:install to create one.'];
            $hasErrors = true;
        } else {
            $themeNames = array_map(fn ($t) => $t->getLabel() . ' (' . $t->getName() . ')', $themes);
            $checks[] = ['<fg=green>✓</>', 'Themes in database', implode(', ', $themeNames)];
        }

        // ── Check 2: Webspace theme assignments ──
        $webspaces = $this->webspaceManager->getWebspaceCollection()->getWebspaces();
        // Webspace key => the button styles of its theme, for the style check.
        $buttonSlugsBySite = [];
        // Webspace key => the gradients of its theme, for the gradient check.
        $gradientSlugsBySite = [];
        // Theme id => theme, for the themes a site shows.
        $assignedThemes = [];
        foreach ($webspaces as $webspace) {
            $wsKey = $webspace->getKey();
            $wsTheme = $this->webspaceThemeRepository->findThemeForWebspace($wsKey);

            if (null === $wsTheme) {
                $checks[] = ['<fg=yellow>!</>', 'Webspace "' . $wsKey . '"', 'No theme assigned. Assign one in Admin > Settings.'];
            } else {
                $checks[] = ['<fg=green>✓</>', 'Webspace "' . $wsKey . '"', 'Theme: ' . $wsTheme->getLabel()];
                $buttonSlugsBySite[$wsKey] = array_column(ButtonResolver::normalizeButtons($wsTheme->getTokens()['buttons'] ?? []), 'slug');
                $gradientSlugsBySite[$wsKey] = GradientReferenceAudit::slugs($wsTheme->getTokens());
                $assignedThemes[$wsTheme->getId()] = $wsTheme;
            }
        }

        // ── Check 3: CSS compiled ──
        $cssDir = str_replace('%kernel.project_dir%', $this->kernel->getProjectDir(), $this->cssOutputDir);
        if (is_dir($cssDir)) {
            $cssFiles = glob($cssDir . '/*.css');
            if (empty($cssFiles)) {
                $checks[] = ['<fg=red>✗</>', 'Compiled CSS', 'Output dir exists but no CSS files. Run iw-sulu:theme:compile.'];
                $hasErrors = true;
            } else {
                $checks[] = ['<fg=green>✓</>', 'Compiled CSS', count($cssFiles) . ' file(s) in ' . $cssDir];
            }
        } else {
            $checks[] = ['<fg=red>✗</>', 'Compiled CSS', 'Output dir not found: ' . $cssDir . '. Run iw-sulu:theme:compile.'];
            $hasErrors = true;
        }

        // ── Check 4: Bridge CSS file ──
        $bundleDir = dirname(__DIR__, 2);
        $bridgePath = $bundleDir . '/assets/styles/tailwind-theme-bridge.css';
        if (file_exists($bridgePath)) {
            $checks[] = ['<fg=green>✓</>', 'Bridge CSS', $bridgePath];
        } else {
            $checks[] = ['<fg=yellow>!</>', 'Bridge CSS', 'Not found at ' . $bridgePath . '. Optional but recommended for Tailwind 4 integration.'];
        }

        // ── Check 5: Stimulus controllers ──
        $controllersDir = $bundleDir . '/assets/controllers';
        if (is_dir($controllersDir)) {
            $jsFiles = glob($controllersDir . '/*_controller.js');
            if (empty($jsFiles)) {
                $checks[] = ['<fg=yellow>!</>', 'Stimulus controllers', 'No controllers found in ' . $controllersDir];
            } else {
                $controllerNames = array_map(
                    fn ($f) => basename($f, '_controller.js'),
                    $jsFiles,
                );
                $checks[] = ['<fg=green>✓</>', 'Stimulus controllers', implode(', ', $controllerNames)];
            }
        } else {
            $checks[] = ['<fg=yellow>!</>', 'Stimulus controllers', 'Directory not found: ' . $controllersDir];
        }

        // ── Check 6: controllers.json registration ──
        $projectDir = $this->kernel->getProjectDir();
        $controllersJson = $projectDir . '/assets/controllers.json';
        if (file_exists($controllersJson)) {
            $jsonContent = file_get_contents($controllersJson);
            if (false !== $jsonContent && str_contains($jsonContent, '@itech-world/sulu-tailwind-theme-bundle')) {
                $checks[] = ['<fg=green>✓</>', 'controllers.json', 'Bundle controllers registered'];
            } else {
                $checks[] = ['<fg=yellow>!</>', 'controllers.json', 'Bundle not found in ' . $controllersJson . '. Stimulus controllers may not load.'];
            }
        } else {
            $checks[] = ['<fg=yellow>!</>', 'controllers.json', 'File not found at ' . $controllersJson];
        }

        // ── Check 7: SuluArticleBundle availability ──
        // Articles ship with the Sulu 3 core, under the Sulu\Article namespace.
        // The Sulu 2 class (Sulu\Bundle\ArticleBundle\SuluArticleBundle) no
        // longer exists, so probing it reported "not installed" on every
        // Sulu 3 install. Same class the bundle itself gates on.
        if (class_exists(\Sulu\Article\Infrastructure\Symfony\HttpKernel\SuluArticleBundle::class)) {
            $checks[] = ['<fg=green>✓</>', 'SuluArticleBundle', 'Available — article templates and blocks will work'];
        } else {
            $checks[] = ['<fg=yellow>!</>', 'SuluArticleBundle', 'Not installed — article templates and blocks will be disabled'];
        }

        // ── Check: per-site appearance choices nobody can reach ──
        // Nothing breaks when one is left behind, which is why it takes a
        // check to find them: the page renders the value every site follows
        // and the admin never offers the site again.
        if ($this->appearanceAudit->isSupported()) {
            $orphans = $this->appearanceAudit->findOrphans();

            if ([] === $orphans) {
                $checks[] = ['<fg=green>✓</>', 'Per-site appearance', 'No override points at a site its article left'];
            } else {
                $checks[] = [
                    '<fg=yellow>!</>',
                    'Per-site appearance',
                    \count($orphans) . ' override(s) name a site the article is not published on',
                ];
            }
        }

        // ── Check: buttons and pictograms still in the flat shape ──
        // Sulu no longer resolves them, so the page silently drops them.
        $pendingButtons = array_filter($this->buttonFieldAudit->countPending());
        if ([] === $pendingButtons) {
            $checks[] = ['<fg=green>✓</>', 'Buttons and pictograms', 'All stored on their fields'];
        } else {
            $checks[] = [
                '<fg=red>✗</>',
                'Buttons and pictograms',
                array_sum($pendingButtons) . ' content row(s) in the old shape, not rendered. Run iw-sulu:theme:migrate-buttons.',
            ];
            $hasErrors = true;
        }

        // ── Check: service keys the admin no longer offers ──
        // A key typed while the field was free text keeps working on the
        // site, but the field shows empty in the admin until it is declared.
        $unknownServices = $this->consentServiceAudit?->findUnknownKeys() ?? [];
        if ([] === $unknownServices) {
            $checks[] = ['<fg=green>✓</>', 'Consent services', 'Every service key in use is offered by the admin'];
        } else {
            $checks[] = [
                '<fg=yellow>!</>',
                'Consent services',
                implode(', ', array_map(
                    static fn (string $key, int $rows): string => \sprintf('%s (%d)', $key, $rows),
                    array_keys($unknownServices),
                    $unknownServices,
                )) . ': typed into iframe or code blocks, not declared. Add them under itech_world_sulu_tailwind_theme.consent.services, or the admin shows the field empty.',
            ];
        }

        // ── Check: the identity each site speaks for ──
        // An incomplete one renders fine and is quietly discounted by Google,
        // so only a check tells. A site without one is not a problem: the
        // bundle then emits nothing.
        if ($this->siteIdentityAudit?->isSupported()) {
            $webspaceKeys = array_map(static fn ($webspace): string => $webspace->getKey(), $webspaces);
            foreach ($this->siteIdentityAudit->audit(array_values($webspaceKeys)) as $wsKey => $locales) {
                $label = 'Site identity "' . $wsKey . '"';
                if (null === $locales) {
                    $checks[] = ['<fg=green>✓</>', $label, 'No snippet assigned to the "' . SiteIdentity::SNIPPET_AREA . '" area: no identity JSON-LD'];

                    continue;
                }

                if ([] === $locales) {
                    $checks[] = ['<fg=yellow>!</>', $label, 'The assigned snippet is not published in any locale: no identity JSON-LD'];

                    continue;
                }

                $issues = [];
                foreach ($locales as $locale => $problems) {
                    foreach ($problems as $problem) {
                        $issues[] = $locale . ': ' . self::SITE_IDENTITY_PROBLEMS[$problem];
                    }
                }

                $checks[] = [] === $issues
                    ? ['<fg=green>✓</>', $label, 'Published in ' . implode(', ', array_keys($locales))]
                    : ['<fg=yellow>!</>', $label, implode(' ', $issues)];
            }
        }

        // ── Check: the project's image ratios ──
        // A malformed iw_ratio_* format is left out of every select, which the
        // admin cannot tell apart from a format nobody declared.
        foreach ($this->imageRatios?->rejected() ?? [] as $key => $reason) {
            $checks[] = ['<fg=yellow>!</>', 'Image ratio "' . $key . '"', 'Not offered: ' . $reason . '.'];
        }
        $projectRatios = $this->imageRatios?->projectRatios() ?? [];
        if ([] !== $projectRatios) {
            $checks[] = [
                '<fg=green>✓</>',
                'Project image ratios',
                implode(', ', array_keys($projectRatios)) . '. Recompile the themes (iw-sulu:theme:compile) after adding one, its box lives in the compiled CSS.',
            ];
        }

        // ── Check: button styles the theme of their site does not define ──
        // The button falls back to the generic look of app.css, so nothing
        // looks broken enough to be noticed: a warning, not a failure.
        $unknownStyles = $this->buttonStyleAudit->findUnknown($buttonSlugsBySite);
        if ([] === $unknownStyles) {
            $checks[] = ['<fg=green>✓</>', 'Button styles', 'Every button names a style of its site\'s theme'];
        } else {
            $checks[] = [
                '<fg=yellow>!</>',
                'Button styles',
                \count(array_unique(array_column($unknownStyles, 'id'))) . ' content(s) hold buttons naming a style their site\'s theme does not define',
            ];
        }

        // ── Check: references to gradients that do not exist ──
        // A background pointing at a deleted gradient renders transparent, a
        // word of a title its inherited color: nothing to notice, so a check.
        $gradientOrphans = [];
        foreach ($themes as $theme) {
            foreach ($this->gradientAudit->orphansInTheme($theme) as $orphan) {
                $gradientOrphans[] = [$theme->getLabel(), $orphan['path'], $orphan['slug']];
            }
        }
        $gradientWords = $this->gradientAudit->orphansInContent($gradientSlugsBySite);

        if ([] === $gradientOrphans && [] === $gradientWords) {
            $checks[] = ['<fg=green>✓</>', 'Gradients', 'Every reference names a gradient of its theme'];
        } else {
            $checks[] = [
                '<fg=yellow>!</>',
                'Gradients',
                \count($gradientOrphans) . ' theme setting(s) and '
                . \count(array_unique(array_column($gradientWords, 'id'))) . ' content(s) name a gradient their theme does not define',
            ];
        }

        // ── Check: button styles the project CSS depends on ──
        // Only the themes a site shows: a spare theme lacking them breaks
        // nothing until it is assigned, and would be flagged forever.
        if ([] !== $this->requiredButtonStyles->all()) {
            foreach ($assignedThemes as $theme) {
                $missing = $this->requiredButtonStyles->missingIn($theme);
                $checks[] = [] === $missing
                    ? ['<fg=green>✓</>', 'Required button styles', $theme->getLabel() . ': all defined']
                    : [
                        '<fg=yellow>!</>',
                        'Required button styles',
                        $theme->getLabel() . ': missing ' . implode(', ', $missing) . ' - the project CSS targeting them matches nothing',
                    ];
            }
        }

        // ── Check: footers still holding their block variant ──
        // They render, their colors read through the variant, but an empty
        // footer color keeps following it until the command writes them down.
        $variantFooters = [];
        foreach ($themes as $theme) {
            if (\array_key_exists('variant', $theme->getFooterConfig())) {
                $variantFooters[] = $theme->getLabel();
            }
        }

        if ([] === $variantFooters) {
            $checks[] = ['<fg=green>✓</>', 'Footer colors', 'Every footer holds colors of its own'];
        } else {
            $checks[] = [
                '<fg=yellow>!</>',
                'Footer colors',
                implode(', ', $variantFooters) . ': footer colors still read through a color variant. Run iw-sulu:theme:migrate-footer-colors.',
            ];
        }

        // ── Check: colour names shadowing a Tailwind palette ──
        // The compiler emits `bg-<slug>` for every colour named outside the
        // base roles, which is what makes an admin colour usable as a utility
        // class at all. When the name is one Tailwind already uses, the two
        // classes collide and the theme wins.
        $shadowing = [];
        foreach ($themes as $theme) {
            foreach (ColorSet::fromTokens($theme->getTokens())->getColors() as $color) {
                if (\in_array($color['slug'], self::TAILWIND_PALETTES, true)) {
                    $shadowing[] = $theme->getLabel() . ' → ' . $color['slug'];
                }
            }
        }

        if ([] === $shadowing) {
            $checks[] = ['<fg=green>✓</>', 'Color names', 'No colour takes a Tailwind palette name over'];
        } else {
            $checks[] = [
                '<fg=yellow>!</>',
                'Color names',
                implode(', ', $shadowing) . ' - these override Tailwind\'s palette of the same name site-wide',
            ];
        }

        // ── Output table ──
        $io->table(['', 'Check', 'Result'], $checks);

        if (isset($orphans) && [] !== $orphans) {
            $io->section('Per-site appearance overrides pointing nowhere');
            $io->text(
                'Each row is a colour choice recorded for a site the article is no longer published on. '
                . 'It changes nothing on the site, and the admin cannot offer to undo it. '
                . 'Edit the block on the site it belongs to, or publish the article there again.',
            );
            $io->table(
                ['Article', 'Locale', 'Stage', 'Site named', 'Property'],
                array_map(
                    static fn (array $orphan): array => [
                        $orphan['article'],
                        $orphan['locale'],
                        $orphan['stage'],
                        $orphan['webspace'],
                        $orphan['property'],
                    ],
                    $orphans,
                ),
            );
        }

        if ([] !== $unknownStyles) {
            $io->section('Buttons naming a style their theme does not define');
            $io->text(
                'Each row is a button whose class matches no style of the theme: it shows the generic look of app.css '
                . 'instead of the theme\'s colours. Open the content and pick one of the theme\'s styles. '
                . 'Site "' . ButtonStyleAudit::ANY_SITE . '" means a snippet no area assigns, which no theme defines the style for.',
            );
            $io->table(
                ['Content', 'Title', 'Id', 'Site', 'Style', 'Buttons', 'Found in'],
                array_map(
                    static fn (array $group): array => [
                        $group['kind'],
                        $group['title'],
                        $group['id'],
                        $group['site'],
                        $group['style'],
                        $group['buttons'],
                        implode(', ', $group['versions']),
                    ],
                    ButtonStyleAudit::byContent($unknownStyles),
                ),
            );
        }

        if ([] !== $gradientOrphans) {
            $io->section('Theme settings naming a gradient the theme does not define');
            $io->text(
                'Each row is a setting pointing at a gradient that was renamed or deleted. It renders transparent. '
                . 'Pick a gradient or a color for it in the theme, or create the gradient again under its name.',
            );
            $io->table(['Theme', 'Setting', 'Gradient'], $gradientOrphans);
        }

        if ([] !== $gradientWords) {
            $io->section('Title words naming a gradient their theme does not define');
            $io->text(
                'Each row is a content holding a word colored with a gradient its site\'s theme lacks. '
                . 'The word shows in the color around it. Open the content and pick another color for it. '
                . 'Site "' . ButtonStyleAudit::ANY_SITE . '" means a snippet no area assigns, which no theme defines the gradient for.',
            );
            $groups = [];
            foreach ($gradientWords as $word) {
                $key = implode("\0", [$word['kind'], $word['id'], $word['site'], $word['slug']]);
                $groups[$key] ??= [$word['kind'], $word['title'], $word['id'], $word['site'], $word['slug'], []];
                $groups[$key][5][$word['locale'] . ' ' . $word['stage']] = true;
            }
            $io->table(
                ['Content', 'Title', 'Id', 'Site', 'Gradient', 'Found in'],
                array_map(static fn (array $group): array => [...\array_slice($group, 0, 5), implode(', ', array_keys($group[5]))], array_values($groups)),
            );
        }

        if ($hasErrors) {
            $io->error('Some critical checks failed. See above for details.');

            return Command::FAILURE;
        }

        $io->success('All critical checks passed!');

        return Command::SUCCESS;
    }
}
