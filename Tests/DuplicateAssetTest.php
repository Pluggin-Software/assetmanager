<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Core;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\Support\FakeDB;

require_once Paths::web() . '/core/scripts/base_functions.php';

/**
 * Duplicating an asset as the starting point for a new one.
 *
 * A duplicate is the add form with the source's values in it — nothing is
 * written until it is saved — so what matters is which values come across and
 * that the form posts as a NEW asset.
 */
final class DuplicateAssetTest extends TestCase
{
    private function source(): array
    {
        return [
            'assets_id'         => 34,
            'asset_types_id'    => 2,
            'Bluesheets_id'     => 0,
            'user_id'           => 28,
            'title'             => 'MacBook Air (2015) ',
            'image'             => '/assets/uploads/files/1688579527.jpeg',
            'description'       => '<p>graphics card is dead.</p>',
            'can_checkout'      => 1,
            'asset_location'    => 'Terrapin Trader',
            'requires_auth'     => 1,
            'mdsg_accounts_id'  => 2,
            'date_ordered'      => '2017-06-08 03:00:00',
            'is_active'         => 0,
            'date_added'        => '2023-07-05 13:52:09',
            'date_updated'      => '2025-06-06 14:50:13',
            'deleted'           => 0,
            'alt_checkout_form' => null,
            'checkout_link'     => '/assets/m~/assetcheckout/34',
            'extra_fields'      => ['Computer Details' => []],
        ];
    }

    public function testTheCopyHasNoIdSoSavingInsertsANewAsset(): void
    {
        $values = AssetManager::duplicate_values($this->source());

        $this->assertArrayNotHasKey('assets_id', $values, 'an id would send save_asset() down its UPDATE branch, over the source');
    }

    public function testTheOwnerIsNotCarriedBecauseItWouldStartACheckout(): void
    {
        //save_asset() turns an owner into an indefinite checkout.
        $this->assertSame(0, AssetManager::duplicate_values($this->source())['user_id']);
    }

    public function testTheCopyIsActiveAndTitledAsACopy(): void
    {
        $values = AssetManager::duplicate_values($this->source());

        $this->assertSame(1, $values['is_active'], 'the source is retired; the copy is a new asset in use');
        $this->assertSame('MacBook Air (2015) (copy)', $values['title']);
    }

    public function testTheDescriptiveFieldsComeAcross(): void
    {
        $values = AssetManager::duplicate_values($this->source());

        foreach (['asset_types_id', 'description', 'image', 'asset_location', 'mdsg_accounts_id',
                  'date_ordered', 'can_checkout', 'requires_auth', 'Bluesheets_id'] as $key) {
            $this->assertSame($this->source()[$key], $values[$key], "$key should be carried");
        }
    }

    public function testNothingAboutTheSourcesHistoryComesAcross(): void
    {
        $values = AssetManager::duplicate_values($this->source());

        foreach (['date_added', 'date_updated', 'checkout_link', 'extra_fields'] as $key) {
            $this->assertArrayNotHasKey($key, $values);
        }
    }

    /* ------------------------------------------- featured values by field */

    public function testSavedValuesLandOnTheirOwnFieldWhateverOrderTheRowsComeIn(): void
    {
        //The group lists fields 12, 13, 58; the rows come back 58, 12, 13. They
        //used to be matched by position, which put 58's value on field 12.
        $db = new FakeDB();
        $db->answerByQuery([
            'FROM asset_log' => [
                ['asset_log_id' => 3, 'asset_field_id' => 58, 'text' => 'value-for-58'],
                ['asset_log_id' => 1, 'asset_field_id' => 12, 'text' => 'value-for-12'],
                ['asset_log_id' => 2, 'asset_field_id' => 13, 'text' => 'value-for-13'],
            ],
            'FROM asset_field' => fn(array $p) => [
                'asset_field_id' => $p['id'], 'form_type' => 'text', 'form_label' => "Field {$p['id']}",
                'form_required' => 0, 'form_options' => '',
            ],
        ]);

        $am = (new ReflectionClass(AssetManager::class))->newInstanceWithoutConstructor();
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->config = [];
        $am->core = $core;
        $am->db = $db;
        (new \ReflectionProperty($am, 'asset_type_array'))->setValue($am, ['fields' => [
            12 => ['form_type' => 'text'], 13 => ['form_type' => 'text'], 58 => ['form_type' => 'text'],
        ]]);

        $group = ['asset_field_groups_id' => 1, 'featured' => 1, 'asset_type_field_ids' => '12,13,58'];
        $fields = (new ReflectionMethod($am, 'dress_indi_group_form'))->invoke($am, null, $group, 34, $group, null);

        foreach ([12, 13, 58] as $id) {
            $this->assertStringContainsString("value-for-$id", $fields[$id], "field $id shows another field's value");
        }
    }
}
