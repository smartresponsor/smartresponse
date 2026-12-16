<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class NotifyingPersistenceWiringTest extends TestCase
{
    public function testDevelopmentMappingUsesInstalledComposerPackage(): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/doctrine.yaml');
        $mapping = $config['when@dev']['doctrine']['orm']['entity_managers']['postgres']['mappings']['Notifying'];

        self::assertSame('%kernel.project_dir%/vendor/notifying/notification/src/Entity', $mapping['dir']);
        self::assertSame('App\\Notifying\\Entity', $mapping['prefix']);
        self::assertSame('attribute', $mapping['type']);
        self::assertFalse($mapping['is_bundle']);
    }
}
