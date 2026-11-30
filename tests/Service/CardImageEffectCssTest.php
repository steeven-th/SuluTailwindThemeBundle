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
 * The image effects of Blocks > Cards reach the cards of the Cards block.
 *
 * They were compiled for article and linked page cards only, so the field had
 * no effect on the block most pages are built from.
 */
final class CardImageEffectCssTest extends TestCase
{
    #[Test]
    public function everyEffectIsCompiledForTheCardsBlock(): void
    {
        $css = $this->compile([]);

        foreach (ThemeCompiler::CARD_IMAGE_EFFECTS as $key => $effect) {
            self::assertStringContainsString(
                ".iw-card--image-{$key}:hover :is(.iw-card__image, .iw-card__banner) img { {$effect['hover']} }",
                $css,
                \sprintf('The "%s" image effect must reach the Cards block.', $key),
            );
        }
    }

    /**
     * Grayscale draws the image grey at rest, which needs a base rule too.
     */
    #[Test]
    public function anEffectWithARestingStateGetsItsBaseRule(): void
    {
        self::assertStringContainsString(
            '.iw-card--image-grayscale :is(.iw-card__image, .iw-card__banner) img { filter: grayscale(1); }',
            $this->compile([]),
        );
    }

    /**
     * Compile theme tokens to CSS, see ThemeFixturesTest.
     *
     * @param array<string, mixed> $tokens
     */
    private function compile(array $tokens): string
    {
        $compiler = new ThemeCompiler(sys_get_temp_dir(), new GoogleFontsResolver(), new OklchPaletteGenerator());

        $ref = new \ReflectionClass(ThemeConfig::class);
        $theme = $ref->newInstanceWithoutConstructor();
        foreach (['tokens' => $tokens, 'menuConfig' => [], 'blockStyles' => [], 'label' => 'Test'] as $property => $value) {
            if ($ref->hasProperty($property)) {
                $ref->getProperty($property)->setValue($theme, $value);
            }
        }

        return (string) (new \ReflectionMethod(ThemeCompiler::class, 'generateCss'))->invoke($compiler, $theme);
    }
}
