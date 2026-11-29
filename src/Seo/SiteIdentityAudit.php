<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Seo;

use Doctrine\ORM\EntityManagerInterface;
use Sulu\Snippet\Domain\Repository\SnippetAreaRepositoryInterface;

/**
 * What the theme check says about the identity of each site.
 *
 * An incomplete identity breaks nothing on the page: Google reads the node,
 * finds no address or served area on a local business, and quietly treats it
 * as incomplete. Nobody looks at the JSON-LD of a home page, hence a check.
 *
 * Only the published content is read, the one search engines see.
 */
final class SiteIdentityAudit
{
    /**
     * @param EntityManagerInterface              $entityManager  To read the published snippet content
     * @param SiteIdentity                        $identity       The rules
     * @param SnippetAreaRepositoryInterface|null $areaRepository Null when SuluSnippetBundle is not registered
     */
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SiteIdentity $identity,
        private readonly ?SnippetAreaRepositoryInterface $areaRepository = null,
    ) {
    }

    /**
     * Whether the check can run at all.
     *
     * @return bool False without SuluSnippetBundle
     */
    public function isSupported(): bool
    {
        return null !== $this->areaRepository;
    }

    /**
     * The identity of each site, and what is wrong with it.
     *
     * @param list<string> $webspaceKeys The sites of the project
     *
     * @return array<string, array<string, list<string>>|null> Per webspace: null when no snippet is assigned,
     *                                                         otherwise the problems per published locale
     */
    public function audit(array $webspaceKeys): array
    {
        $report = [];
        foreach ($webspaceKeys as $webspaceKey) {
            $snippet = $this->areaRepository?->findOneBy([
                'webspaceKey' => $webspaceKey,
                'areaKey' => SiteIdentity::SNIPPET_AREA,
            ])?->getSnippet();

            if (null === $snippet) {
                $report[$webspaceKey] = null;

                continue;
            }

            $report[$webspaceKey] = [];
            foreach ($this->publishedContent($snippet->getUuid()) as $locale => $content) {
                $report[$webspaceKey][$locale] = $this->identity->problems($content);
            }
        }

        return $report;
    }

    /**
     * The published content of a snippet, per locale.
     *
     * @param string $snippetUuid The snippet uuid
     *
     * @return array<string, array<string, mixed>> The template data keyed by locale
     */
    private function publishedContent(string $snippetUuid): array
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->createSchemaManager()->tablesExist(['sn_snippet_dimension_contents'])) {
            return [];
        }

        // Aliases in lower case: PostgreSQL folds unquoted identifiers.
        $rows = $connection->fetchAllAssociative(
            'SELECT content.locale AS locale, content.templateData AS template_data'
            . ' FROM sn_snippet_dimension_contents content'
            . ' WHERE content.snippetUuid = :uuid AND content.stage = :stage'
            . ' AND content.locale IS NOT NULL AND content.templateData IS NOT NULL',
            ['uuid' => $snippetUuid, 'stage' => 'live'],
        );

        $contents = [];
        foreach ($rows as $row) {
            $data = \is_string($row['template_data']) ? json_decode($row['template_data'], true) : $row['template_data'];
            if (\is_array($data)) {
                $contents[(string) $row['locale']] = $data;
            }
        }

        ksort($contents);

        return $contents;
    }
}
