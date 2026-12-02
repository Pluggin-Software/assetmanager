<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Tests\Support\SourceOf;

/**
 * The grouped queries MySQL 8 refused (2026-10-27), AssetManager's rows of
 * it — moved here with the module when it left the Estuaries release. MySQL's
 * default ONLY_FULL_GROUP_BY refuses (1055) a query that selects a column
 * neither grouped nor dependent on what is. Each statement was confirmed with
 * EXPLAIN on MySQL 8.0.46 and rewritten so the choice is named (MIN, never
 * ANY_VALUE, which MariaDB lacks), the columns are grouped, or the duplicate
 * rows never arise (EXISTS). Core's OnlyFullGroupByTest held these before the
 * move.
 */
final class GroupByComplianceTest extends TestCase
{
    /** [method, a fragment the fix must hold, a fragment it must not] */
    public static function fixed(): array
    {
        return [
            'search_assets'                     => ['search_assets', 'SELECT MIN(assets.assets_id) AS assets_id', 'SELECT assets.*'],
            'get_existing_field_group_log_values' => ['get_existing_field_group_log_values', 'asset_log_id IN (SELECT MIN(asset_log_id)', null],
            'get_asset_list'                    => ['get_asset_list', 'assets_id IN (SELECT MIN(assets_id)', null],
            'items_i_currently_checked_out'     => ['items_i_currently_checked_out', 'IN (SELECT MIN(co2.asset_checkout_id)', null],
            'get_check_out_type'                => ['get_check_out_type', 'self::first_of_each(', 'title AND is_active'],
        ];
    }

    #[DataProvider('fixed')]
    public function testTheQueryNamesWhatItKeeps(string $method, string $must, ?string $mustNot): void
    {
        $src = SourceOf::method(AssetManager::class, $method);

        $this->assertStringContainsString($must, $src);
        if ($mustNot !== null) {
            $this->assertStringNotContainsString($mustNot, $src);
        }
    }

    private static function firstOfEach(array $rows, array $keys): array
    {
        return (new ReflectionMethod(AssetManager::class, 'first_of_each'))->invoke(null, $rows, $keys);
    }

    public function testFirstOfEachKeepsTheLowestIdInTheOrderGiven(): void
    {
        $out = self::firstOfEach([
            ['assets_id' => 9, 'asset_types_id' => 2, 'title' => 'Laptop'],
            ['assets_id' => 4, 'asset_types_id' => 1, 'title' => 'Camera'],
            ['assets_id' => 3, 'asset_types_id' => 2, 'title' => 'laptop '],
            ['assets_id' => 7, 'asset_types_id' => 2, 'title' => 'Projector'],
        ], ['asset_types_id', 'title']);

        $this->assertSame([4, 3, 7], array_column($out, 'assets_id'), 'case and trailing spaces compare as the column does');
    }

    public function testFirstOfEachKeepsNullApartFromEmpty(): void
    {
        $out = self::firstOfEach([
            ['assets_id' => 1, 'title' => null],
            ['assets_id' => 2, 'title' => ''],
            ['assets_id' => 3, 'title' => null],
        ], ['title']);

        $this->assertSame([1, 2], array_column($out, 'assets_id'));
    }
}
