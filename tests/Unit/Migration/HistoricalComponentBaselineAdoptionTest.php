<?php

declare(strict_types=1);

namespace App\Tests\Unit\Migration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\Migrations\Exception\AbortMigration;
use Doctrine\Migrations\Exception\IrreversibleMigration;
use DoctrineMigrations\Version20260728180500;
use DoctrineMigrations\Version20260802060000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 3).'/migrations/Version20260728180500.php';
require_once dirname(__DIR__, 3).'/migrations/Version20260802060000.php';

final class HistoricalComponentBaselineAdoptionTest extends TestCase
{
    public function testCatalogingCanonicalAndTransitionalBaselinesAreAdoptedWithoutSql(): void
    {
        foreach (['slug', 'object_slug'] as $identityColumn) {
            $migration = $this->migration(Version20260728180500::class);
            $migration->up($this->catalogSchema($identityColumn));
            self::assertSame([], $migration->getSql());
        }
    }

    public function testCatalogingRejectsAmbiguousIdentity(): void
    {
        $schema = $this->catalogSchema('slug');
        $schema->getTable('category')->addColumn('object_slug', 'string');
        $this->expectException(AbortMigration::class);
        $this->migration(Version20260728180500::class)->up($schema);
    }

    public function testCatalogingRejectsIncompleteProjection(): void
    {
        $schema = $this->catalogSchema('slug');
        $schema->dropTable('category_projection');
        $this->expectException(AbortMigration::class);
        $this->migration(Version20260728180500::class)->up($schema);
    }

    public function testCatalogingRejectsAmbiguousCode(): void
    {
        $schema = $this->catalogSchema('slug');
        $schema->getTable('catalog')->addColumn('object_code', 'string');
        $this->expectException(AbortMigration::class);
        $this->migration(Version20260728180500::class)->up($schema);
    }

    public function testNavigatingCanonicalBaselineIsAdoptedWithoutSql(): void
    {
        $migration = $this->migration(Version20260802060000::class);
        $migration->up($this->navigationSchema());
        self::assertSame([], $migration->getSql());
    }

    public function testNavigatingRejectsPartialBaseline(): void
    {
        $schema = $this->navigationSchema();
        $schema->dropTable('navigation_menu');
        $this->expectException(AbortMigration::class);
        $this->migration(Version20260802060000::class)->up($schema);
    }

    public function testNavigatingRejectsAmbiguousParentIdentity(): void
    {
        $schema = $this->navigationSchema();
        $schema->getTable('navigation_item')->addColumn('parent_key', 'string');
        $this->expectException(AbortMigration::class);
        $this->migration(Version20260802060000::class)->up($schema);
    }

    public function testHistoricalEmptySchemaStillQueuesLegacyBootstrap(): void
    {
        foreach ([Version20260728180500::class, Version20260802060000::class] as $class) {
            $migration = $this->migration($class);
            $migration->up(new Schema());
            self::assertNotEmpty($migration->getSql());
        }
    }

    public function testCatalogingRollbackIsIrreversible(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $this->migration(Version20260728180500::class)->down($this->catalogSchema('slug'));
    }

    public function testNavigatingRollbackIsIrreversible(): void
    {
        $this->expectException(IrreversibleMigration::class);
        $this->migration(Version20260802060000::class)->down($this->navigationSchema());
    }

    /** @param class-string<AbstractMigration> $class */
    private function migration(string $class): AbstractMigration
    {
        return new $class(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new NullLogger());
    }

    private function catalogSchema(string $identityColumn): Schema
    {
        return $this->schema([
            'catalog' => ['id', 'code', 'uuid', 'slug', 'tenant', 'name', 'purpose'],
            'category' => ['id', 'category_slug', 'uuid', $identityColumn, 'catalog_id', 'parent_id', 'path', 'depth', 'tenant', 'workflow_state'],
            'category_projection' => ['id', 'slug', 'name_entity', 'parent_id', 'path', 'locale', 'tenant', 'workflow_state', 'published', 'published_at', 'updated_at'],
        ]);
    }

    private function navigationSchema(): Schema
    {
        return $this->schema([
            'navigation_menu' => ['id', 'version', 'menu_key', 'slug', 'label', 'location', 'type', 'visible_for_roles', 'visible_for_scopes', 'visible_for_environments', 'priority', 'enabled', 'metadata', 'created_at', 'modified_at', 'created_by', 'modified_by'],
            'navigation_item' => ['id', 'version', 'navigation_key', 'label', 'slug', 'route_name', 'route_parameters', 'path_target', 'operation', 'type', 'icon', 'badge', 'visible_for_roles', 'visible_for_scopes', 'visible_for_environments', 'position', 'enabled', 'metadata', 'archived_at', 'created_at', 'modified_at', 'created_by', 'modified_by', 'menu_id', 'parent_id'],
        ]);
    }

    /** @param array<string, list<string>> $tables */
    private function schema(array $tables): Schema
    {
        $schema = new Schema();
        foreach ($tables as $name => $columns) {
            $table = $schema->createTable($name);
            foreach ($columns as $column) {
                $table->addColumn($column, 'string');
            }
        }

        return $schema;
    }
}
