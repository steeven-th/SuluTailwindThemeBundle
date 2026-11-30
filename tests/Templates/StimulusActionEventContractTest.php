<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Templates;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Every Stimulus action that Stimulus cannot infer names its event.
 *
 * Stimulus guesses the event of `controller#method` on a link, a button, a form
 * or a field only. On any other element it binds nothing and logs an error the
 * visitor never sees. The backdrop of the filter drawer was written that way:
 * a click on it did nothing, and only the close button shut the drawer.
 */
final class StimulusActionEventContractTest extends TestCase
{
    /**
     * Elements Stimulus has a default event for.
     */
    private const INFERRED = ['a', 'button', 'details', 'form', 'input', 'select', 'textarea'];

    #[Test]
    public function everyActionOutsideAControlNamesItsEvent(): void
    {
        $root = \dirname(__DIR__, 2) . '/templates';
        $missing = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());

            preg_match_all('/data-action="([^"]*)"/', $source, $matches, \PREG_OFFSET_CAPTURE);
            foreach ($matches[1] as [$actions, $offset]) {
                // The element carrying the attribute is the last tag opened before it.
                preg_match_all('/<([a-zA-Z][\w-]*)/', substr($source, 0, $offset), $tags);
                $tag = strtolower((string) end($tags[1]));
                if (\in_array($tag, self::INFERRED, true)) {
                    continue;
                }

                foreach (preg_split('/\s+/', trim($actions)) ?: [] as $action) {
                    // A Twig expression decides its own value.
                    if ('' !== $action && !str_contains($action, '->') && !str_contains($action, '{')) {
                        $missing[] = \sprintf('%s: <%s> %s', substr($file->getPathname(), \strlen($root) + 1), $tag, $action);
                    }
                }
            }
        }

        self::assertSame([], $missing, 'Write the event, e.g. click->controller#method.');
    }

    /**
     * The backdrop of the filter drawer closes it.
     */
    #[Test]
    public function theDrawerBackdropClosesOnAClick(): void
    {
        self::assertStringContainsString(
            'data-action="click->article-filters#close"',
            (string) file_get_contents(\dirname(__DIR__, 2) . '/templates/pages/article_listing.html.twig'),
        );
    }
}
