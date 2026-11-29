<?php

declare(strict_types=1);

namespace ItechWorld\SuluTailwindThemeBundle\Tests\Seo;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentity;
use ItechWorld\SuluTailwindThemeBundle\Seo\SiteIdentityAudit;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Sulu\Snippet\Domain\Model\SnippetAreaInterface;
use Sulu\Snippet\Domain\Model\SnippetInterface;
use Sulu\Snippet\Domain\Repository\SnippetAreaRepositoryInterface;

/**
 * What the theme check reports on the identity of each site.
 */
final class SiteIdentityAuditTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required.');
        }

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE sn_snippet_dimension_contents (snippetUuid TEXT, locale TEXT NULL, stage TEXT, templateData TEXT NULL)',
        );
    }

    #[Test]
    public function eachSiteIsReadFromTheSnippetOfItsOwnArea(): void
    {
        $this->insert('brand', 'fr', 'live', ['entityType' => 'Organization', 'name' => 'Brand']);
        $this->insert('local', 'fr', 'live', ['entityType' => 'ProfessionalService', 'name' => 'Ada']);
        $this->insert('local', 'en', 'live', [
            'entityType' => 'ProfessionalService',
            'name' => 'Ada',
            'areaServed' => [['name' => 'Tarbes', 'level' => 'city']],
        ]);

        $report = $this->audit(['corporate' => 'brand', 'freelance' => 'local'])->audit(['corporate', 'freelance', 'blog']);

        self::assertSame([
            'corporate' => ['fr' => []],
            'freelance' => [
                'en' => [],
                'fr' => [SiteIdentity::PROBLEM_LOCAL_WITHOUT_PLACE],
            ],
            'blog' => null,
        ], $report);
    }

    #[Test]
    public function onlyThePublishedContentCounts(): void
    {
        $this->insert('local', 'fr', 'draft', ['entityType' => 'ProfessionalService', 'name' => 'Ada']);
        $this->insert('local', null, 'live', ['entityType' => 'ProfessionalService']);

        self::assertSame(['freelance' => []], $this->audit(['freelance' => 'local'])->audit(['freelance']));
    }

    #[Test]
    public function withoutSuluSnippetBundleTheCheckDoesNotRun(): void
    {
        $audit = new SiteIdentityAudit($this->createStub(EntityManagerInterface::class), new SiteIdentity());

        self::assertFalse($audit->isSupported());
    }

    /**
     * @param array<string, string> $assignments Snippet uuid keyed by the webspace assigning it
     */
    private function audit(array $assignments): SiteIdentityAudit
    {
        $repository = $this->createStub(SnippetAreaRepositoryInterface::class);
        $repository->method('findOneBy')->willReturnCallback(function (array $filters) use ($assignments): ?SnippetAreaInterface {
            $uuid = $assignments[$filters['webspaceKey']] ?? null;
            if (null === $uuid || SiteIdentity::SNIPPET_AREA !== $filters['areaKey']) {
                return null;
            }

            $snippet = $this->createStub(SnippetInterface::class);
            $snippet->method('getUuid')->willReturn($uuid);
            $area = $this->createStub(SnippetAreaInterface::class);
            $area->method('getSnippet')->willReturn($snippet);

            return $area;
        });

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return new SiteIdentityAudit($entityManager, new SiteIdentity(), $repository);
    }

    /**
     * @param array<string, mixed> $data The template data
     */
    private function insert(string $uuid, ?string $locale, string $stage, array $data): void
    {
        $this->connection->insert('sn_snippet_dimension_contents', [
            'snippetUuid' => $uuid,
            'locale' => $locale,
            'stage' => $stage,
            'templateData' => json_encode($data),
        ]);
    }
}
