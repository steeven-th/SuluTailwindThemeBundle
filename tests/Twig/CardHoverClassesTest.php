<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Twig;

use ItechWorld\SuluTailwindThemeBundle\Service\ThemeProvider;
use ItechWorld\SuluTailwindThemeBundle\Twig\ThemeExtension;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Which cards animate on hover, and how their image does.
 *
 * The hover of the Cards block was kept for the cards that are links, with no
 * admin field saying so, and its image effect was never wired at all. Every
 * card animates now, unless the theme keeps the hover for the links.
 */
final class CardHoverClassesTest extends TestCase
{
    #[Test]
    public function aThemeNeverSavedAnimatesEveryCardAndZoomsItsImage(): void
    {
        $extension = $this->extension([]);

        self::assertSame('iw-card--hover iw-card--image-zoom', $extension->getCardHoverClasses('iw-card', false));
        self::assertSame('iw-card--hover iw-card--image-zoom', $extension->getCardHoverClasses('iw-card', true));
    }

    /**
     * @return array<string, array{0: bool, 1: bool, 2: string}>
     */
    public static function linksOnlyCases(): array
    {
        return [
            'off, a card that is no link' => [false, false, 'iw-card--hover iw-card--image-grayscale'],
            'off, a card that is a link' => [false, true, 'iw-card--hover iw-card--image-grayscale'],
            'on, a card that is no link' => [true, false, ''],
            'on, a card that is a link' => [true, true, 'iw-card--hover iw-card--image-grayscale'],
        ];
    }

    #[Test]
    #[DataProvider('linksOnlyCases')]
    public function theLinksOnlySettingLeavesOutTheWholeHoverOfTheOtherCards(bool $linksOnly, bool $isLink, string $expected): void
    {
        $extension = $this->extension([
            'blockCardHoverLinksOnly' => $linksOnly,
            'blockCardHoverImage' => 'grayscale',
        ]);

        self::assertSame($expected, $extension->getCardHoverClasses('iw-card', $isLink));
    }

    #[Test]
    public function noImageEffectMeansNoImageClass(): void
    {
        $extension = $this->extension(['blockCardHoverImage' => 'none']);

        self::assertSame('iw-card--hover', $extension->getCardHoverClasses('iw-card', false));
    }

    #[Test]
    public function anUnknownImageEffectIsDropped(): void
    {
        $extension = $this->extension(['blockCardHoverImage' => 'wobble" onmouseover="x']);

        self::assertSame('iw-card--hover', $extension->getCardHoverClasses('iw-card', false));
    }

    #[Test]
    public function aCardWithoutImageGetsNoImageClass(): void
    {
        $extension = $this->extension([]);

        self::assertSame('iw-testimonial--hover', $extension->getCardHoverClasses('iw-testimonial', false, image: false));
    }

    /**
     * Outside blocks the Cards tab decides, never Blocks > Cards.
     */
    #[Test]
    public function aCardOutsideBlocksReadsTheCardsTab(): void
    {
        $extension = $this->extension([
            'blockCardHoverLinksOnly' => false,
            'blockCardHoverImage' => 'zoom',
            'cardHoverLinksOnly' => true,
            'cardHoverImage' => 'brightness',
        ]);

        self::assertSame('', $extension->getCardHoverClasses('iw-card', false, false));
        self::assertSame('iw-card--hover iw-card--image-brightness', $extension->getCardHoverClasses('iw-card', true, false));
        self::assertSame('iw-card--hover iw-card--image-zoom', $extension->getCardHoverClasses('iw-card', false));
    }

    /**
     * @param array<string, mixed> $tokens The theme tokens
     */
    private function extension(array $tokens): ThemeExtension
    {
        // A stub rather than a mock, see BlockPaddingDefaultTest.
        $provider = new class($tokens) extends ThemeProvider {
            /** @param array<string, mixed> $tokens */
            public function __construct(private readonly array $tokens)
            {
            }

            /** @return array<string, mixed> */
            public function getTokens(): array
            {
                return $this->tokens;
            }
        };

        $ref = new \ReflectionClass(ThemeExtension::class);
        $extension = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('themeProvider')->setValue($extension, $provider);

        return $extension;
    }
}
