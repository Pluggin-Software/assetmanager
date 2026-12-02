<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use estuaries\Core;
use estuaries\ModuleInstaller;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\FakeDB;
use Tests\Support\Paths;

/**
 * assetmanager_update_1_11_0's reindex_all() exception: core's
 * UpdateFunctionsAcceptTheInstallerTest proves every registered update
 * function accepts estuaries\ModuleInstaller (the object run_updates() hands
 * it outside a page view), and this module's 1.11.0 migration was one of the
 * functions that needed a named, round-2 exception. Moved here with the
 * module when it left the Estuaries release.
 */
final class UpdateExceptionTest extends TestCase
{
    private static function installer(): ModuleInstaller
    {
        $installer = (new ReflectionClass(ModuleInstaller::class))->newInstanceWithoutConstructor();
        $installer->core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $installer->core->db = new FakeDB();
        $installer->db = $installer->core->db;
        $installer->module_config = [];

        return $installer;
    }

    public function testAssetManagerException_reindexAllRunsWithTheInstaller(): void
    {
        require_once Paths::module('AssetManager') . '/updates.php';

        $installer = self::installer();
        $installer->module_config = ['db_tables' => []];

        self::assertIsString(assetmanager_update_1_11_0($installer));
    }
}
