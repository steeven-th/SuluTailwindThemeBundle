<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Templates;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Guards that one admin setting drives the hover of every card.
 *
 * Article cards had six hover settings. The Cards block, which most pages are
 * actually built from, had a `translateY(-2px)` written into the stylesheet
 * and no way to reach it: not an admin field, not even a variable.
 *
 * The two families are rendered differently and that is fine. An article card
 * carries a modifier class chosen per block by its template, the Cards block
 * reads a token. What has to hold is that both answer to the same field.
 */
final class CardHoverContractTest extends TestCase
{
    /**
     * The Cards block takes its hover from the shared tokens.
     */
    #[Test]
    public function theCardsBlockReadsTheHoverTokens(): void
    {
        $css = self::read('assets/styles/app.css');

        self::assertMatchesRegularExpression(
            '/\.iw-card--hover:hover \{\s*transform: var\(--iw-cards-hover-transform,/',
            $css,
            'The hover of the Cards block must come from the token, not from a literal here.',
        );
        self::assertStringContainsString(
            'var(--iw-cards-hover-duration',
            $css,
            'Its timing must follow the same setting as its movement.',
        );
    }

    /**
     * The compiler publishes that hover as tokens.
     */
    #[Test]
    public function theCompilerPublishesTheHoverTokens(): void
    {
        $compiler = self::read('src/Service/ThemeCompiler.php');

        foreach (['transform', 'duration', 'easing'] as $part) {
            self::assertStringContainsString(
                '--iw-cards-hover-' . $part,
                $compiler,
                \sprintf('The %s of a card hover must be published site-wide.', $part),
            );
        }
    }

    /**
     * The admin default and the compiler default say the same thing.
     *
     * They are written in two files and read in two languages, and a theme
     * that was never saved holds no key at all, so it lands on the compiler
     * one. Let them drift and a fresh install renders differently from the
     * same install after one visit to the Components tab, which is the kind of
     * difference nobody thinks to look for.
     */
    #[Test]
    public function theAdminDefaultAndTheCompilerDefaultAgree(): void
    {
        $form = self::read('config/forms/iw_theme_config_cards.xml');

        self::assertSame(
            1,
            preg_match(
                '/<property name="cardHoverTransform".*?default_value" value="([^"]+)"/s',
                $form,
                $matches,
            ),
            'cardHoverTransform must declare a default in the form.',
        );
        $formDefault = $matches[1];

        $compiler = self::read('src/Service/ThemeCompiler.php');

        self::assertSame(
            1,
            preg_match(
                "/\\\$tokens\\['cardHoverTransform'\\] \\?\\? '([^']+)'/",
                $compiler,
                $matches,
            ),
            'The compiler must fall back to an explicit transform for an unsaved theme.',
        );

        self::assertSame(
            $formDefault,
            $matches[1],
            \sprintf(
                'The form defaults to "%s" and the compiler to "%s", so a theme renders one way '
                . 'before its first save and another way after.',
                $formDefault,
                $matches[1],
            ),
        );
    }

    /**
     * The hover reaches every card, not only the links.
     *
     * It was written on `a.iw-card`, so a card the editor left unclickable
     * kept still whatever Blocks > Cards said. Which cards animate is decided
     * by the template now, through the `--hover` class.
     */
    #[Test]
    public function theHoverIsNotKeptForTheLinksByTheStylesheet(): void
    {
        $css = self::read('assets/styles/app.css');

        // The link colour rules of a clickable card stay on `a.iw-card`, the
        // movement must not.
        self::assertDoesNotMatchRegularExpression('/^\s*a\.iw-card:hover \{/m', $css);
        self::assertStringNotContainsString('.iw-card:hover {', $css, 'The hover shadow must follow --hover too.');
        self::assertStringNotContainsString('.iw-testimonial:hover {', $css);
        self::assertStringContainsString('.iw-block-testimonial--cards .iw-testimonial--hover:hover {', $css);
    }

    /**
     * Both templates ask the theme which cards animate.
     */
    #[Test]
    public function theTemplatesAskTheThemeWhichCardsAnimate(): void
    {
        self::assertStringContainsString(
            "iw_sulu_tailwind_theme_card_hover_classes('iw-card', wholeCardIsLink)",
            self::read('templates/blocks/cards/_card.html.twig'),
        );
        self::assertStringContainsString(
            "iw_sulu_tailwind_theme_card_hover_classes('iw-testimonial', false, image: false)",
            self::read('templates/blocks/testimonial/_style_cards.html.twig'),
        );
    }

    /**
     * The image effect of Blocks > Cards reaches the Cards block.
     */
    #[Test]
    public function theCompilerStylesTheImageOfTheCardsBlock(): void
    {
        self::assertStringContainsString(
            '.iw-card--image-{$key}:hover :is(.iw-card__image, .iw-card__banner) img',
            self::read('src/Service/ThemeCompiler.php'),
        );
    }

    /**
     * Both tabs offer the setting, off by default, and the copy carries it.
     */
    #[Test]
    public function bothTabsOfferTheLinksOnlySettingOffByDefault(): void
    {
        foreach ([
            'config/forms/iw_theme_config_block_cards.xml' => 'blockCardHoverLinksOnly',
            'config/forms/iw_theme_config_cards.xml' => 'cardHoverLinksOnly',
        ] as $form => $field) {
            self::assertMatchesRegularExpression(
                '/<property name="' . $field . '" type="checkbox".*?default_value" value="false"/s',
                self::read($form),
                \sprintf('%s must offer %s, off by default.', $form, $field),
            );
        }

        self::assertSame(
            'cardHoverLinksOnly',
            \ItechWorld\SuluTailwindThemeBundle\Service\ThemeCompiler::BLOCK_CARD_KEYS['blockCardHoverLinksOnly'] ?? null,
        );
    }

    /**
     * Contents of a file of the bundle.
     */
    private static function read(string $relative): string
    {
        $path = \dirname(__DIR__, 2) . '/' . $relative;
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
