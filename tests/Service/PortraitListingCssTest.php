<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Service;

use ItechWorld\SuluTailwindThemeBundle\Entity\ThemeConfig;
use ItechWorld\SuluTailwindThemeBundle\Service\GoogleFontsResolver;
use ItechWorld\SuluTailwindThemeBundle\Service\OklchPaletteGenerator;
use ItechWorld\SuluTailwindThemeBundle\Service\ThemeCompiler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A portrait listing on a phone.
 *
 * The grid style kept two columns down to the smallest screens, which broke
 * the titles mid-word. A card has a row to itself below 640px, with an image
 * narrowed so it does not get taller than the screen.
 */
final class PortraitListingCssTest extends TestCase
{
    #[Test]
    public function aPortraitGridHasOneCardPerRowOnAPhone(): void
    {
        $css = $this->compile();

        self::assertStringContainsString('.iw-article-listing--portrait.iw-article-listing--grid { grid-template-columns: 1fr; }', $css);
        self::assertStringNotContainsString(
            '.iw-article-listing--portrait.iw-article-listing--grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }',
            $css,
            'Two portrait columns must wait for 640px.',
        );
        self::assertMatchesRegularExpression(
            '/@media \(min-width: 640px\) \{\n  \.iw-article-listing--portrait:is\(\.iw-article-listing--cards, \.iw-article-listing--grid\) \{ grid-template-columns: repeat\(2, minmax\(0, 1fr\)\); \}/',
            $css,
        );
    }

    #[Test]
    public function theImageOfASingleColumnIsNarrowed(): void
    {
        self::assertMatchesRegularExpression(
            '/@media \(max-width: 639\.98px\) \{\n  \.iw-article-listing--portrait:is\(\.iw-article-listing--cards, \.iw-article-listing--grid\) \.iw-article-card__image > \* \{\n    max-width: var\(--iw-article-portrait-image-max-width, 15rem\);/',
            $this->compile(),
        );
    }

    /**
     * Compile an empty theme to CSS, see CardImageEffectCssTest.
     */
    private function compile(): string
    {
        $compiler = new ThemeCompiler(sys_get_temp_dir(), new GoogleFontsResolver(), new OklchPaletteGenerator());

        $ref = new \ReflectionClass(ThemeConfig::class);
        $theme = $ref->newInstanceWithoutConstructor();
        foreach (['tokens' => [], 'menuConfig' => [], 'blockStyles' => [], 'label' => 'Test'] as $property => $value) {
            if ($ref->hasProperty($property)) {
                $ref->getProperty($property)->setValue($theme, $value);
            }
        }

        return (string) (new \ReflectionMethod(ThemeCompiler::class, 'generateCss'))->invoke($compiler, $theme);
    }
}
