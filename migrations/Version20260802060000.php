<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260802060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the entity-first Navigating navigation_item table.';
    }

    public function up(Schema $schema): void
    {
        // A component-owned menu/item baseline supersedes this legacy item-only bootstrap.
        $hasMenu = $schema->hasTable('navigation_menu');
        $canonicalItem = $schema->hasTable('navigation_item') && $schema->getTable('navigation_item')->hasColumn('menu_id');
        if ($hasMenu || $canonicalItem) {
            $this->abortIf(!$hasMenu || !$canonicalItem, 'Incomplete Navigating menu/item baseline.');
            $required = [
                'navigation_menu' => ['id', 'version', 'menu_key', 'slug', 'label', 'location', 'type', 'visible_for_roles', 'visible_for_scopes', 'visible_for_environments', 'priority', 'enabled', 'metadata', 'created_at', 'modified_at', 'created_by', 'modified_by'],
                'navigation_item' => ['id', 'version', 'navigation_key', 'label', 'slug', 'route_name', 'route_parameters', 'path_target', 'operation', 'type', 'icon', 'badge', 'visible_for_roles', 'visible_for_scopes', 'visible_for_environments', 'position', 'enabled', 'metadata', 'archived_at', 'created_at', 'modified_at', 'created_by', 'modified_by', 'menu_id', 'parent_id'],
            ];
            foreach ($required as $table => $columns) {
                foreach ($columns as $column) {
                    $this->abortIf(!$schema->getTable($table)->hasColumn($column), sprintf('Navigating adoption requires %s.%s.', $table, $column));
                }
            }
            $this->abortIf($schema->getTable('navigation_item')->hasColumn('parent_key'), 'Ambiguous Navigating parent identity.');
            return;
        }

        $this->addSql(<<<'SQL'
CREATE TABLE IF NOT EXISTS navigation_item (
    id SERIAL NOT NULL,
    navigation_key VARCHAR(160) NOT NULL,
    parent_key VARCHAR(160) DEFAULT NULL,
    label VARCHAR(140) NOT NULL,
    slug VARCHAR(180) DEFAULT NULL,
    route_name VARCHAR(180) NOT NULL,
    route_parameters JSON NOT NULL,
    location VARCHAR(120) NOT NULL,
    operation VARCHAR(60) NOT NULL,
    icon VARCHAR(80) DEFAULT NULL,
    required_role VARCHAR(80) DEFAULT NULL,
    position INT NOT NULL,
    enabled BOOLEAN NOT NULL,
    metadata JSON NOT NULL,
    created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
    updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
    archived_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
    PRIMARY KEY(id)
)
SQL);
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_navigation_item_navigation_key ON navigation_item (navigation_key)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS uniq_navigation_item_slug ON navigation_item (slug)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_navigation_item_route_name ON navigation_item (route_name)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_navigation_item_operation ON navigation_item (operation)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_navigation_item_parent_key ON navigation_item (parent_key)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_navigation_item_archived_at ON navigation_item (archived_at)');
        $this->addSql('CREATE INDEX IF NOT EXISTS idx_navigation_item_enabled_location_position ON navigation_item (enabled, location, position)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Navigation items may be adopted from the component baseline; automatic rollback cannot establish ownership.');
    }
}
