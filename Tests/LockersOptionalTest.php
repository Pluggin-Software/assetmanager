<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use estuaries\Core;
use estuaries\Templater;
use estuaries_modules\AssetManager\AssetManager;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\Paths;
use Tests\Support\SourceOf;
use Tests\Support\SwitchesModules;

/**
 * AssetManager 1.13.6: physical lockers are an add-on. AssetManager loads and
 * works with CheckoutLockers off or absent, which is every site today, and the
 * module itself is about to leave the release (CheckoutLockers is removed).
 *
 * "Absent" has no folder to remove yet — CheckoutLockers stays in the tree
 * until Task A16 deletes it — so it is proven the way Task A16 depends on:
 * lockers_available() asks class_exists() first, and && short-circuits on a
 * false left side without ever reaching is_enabled(). That is exactly what
 * happens once the class cannot be found at all, so the off/on tests below
 * (both against the class as it exists today) plus the ordering test cover
 * all three states: present+off, present+on, and absent.
 */
final class LockersOptionalTest extends TestCase
{
    use SwitchesModules;

    protected function tearDown(): void
    {
        $this->forgetModuleSwitches();
    }

    private static function core(): Core
    {
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        $core->app_root = Paths::web();

        return $core;
    }

    public function testLockersAreOffWhileCheckoutLockersIsOff(): void
    {
        $this->switchModules(['AssetManager' => true, 'CheckoutLockers' => false]);

        self::assertFalse(AssetManager::lockers_available(self::core()));
    }

    public function testLockersAreOnWhileCheckoutLockersIsPresentAndOn(): void
    {
        $this->switchModules(['AssetManager' => true, 'CheckoutLockers' => true]);

        self::assertTrue(AssetManager::lockers_available(self::core()));
    }

    public function testLockersAvailableChecksTheClassExistsBeforeAskingIfItIsEnabled(): void
    {
        $src = SourceOf::method(AssetManager::class, 'lockers_available');

        $classExistsAt = strpos($src, "class_exists('estuaries_modules\\\\CheckoutLockers\\\\CheckoutLockers')");
        $andAt         = strpos($src, '&&');
        $isEnabledAt   = strpos($src, "Modules::is_enabled(\$core, 'CheckoutLockers')");

        self::assertNotFalse($classExistsAt, 'class_exists() must appear in lockers_available()');
        self::assertNotFalse($andAt, '&& must appear in lockers_available()');
        self::assertNotFalse($isEnabledAt, 'Modules::is_enabled() must appear in lockers_available()');
        self::assertTrue(
            $classExistsAt < $andAt && $andAt < $isEnabledAt,
            'class_exists() must run, and short-circuit on &&, before is_enabled() is ever asked — ' .
            'so a missing CheckoutLockers class (absent) is false without reaching is_enabled() at all'
        );
    }

    public function testNothingButTheGuardNamesTheLockersClass(): void
    {
        $src = SourceOf::class_text(AssetManager::class);

        self::assertStringNotContainsString('use estuaries_modules\CheckoutLockers', $src);
        self::assertStringNotContainsString('CheckoutLockers $locker', $src);
        self::assertSame(1, substr_count($src, 'new $class('), 'the lockers object is built in one place, from the guarded class name');
        self::assertStringContainsString('$this->locker?->checkout(', $src);
        self::assertStringContainsString("\$temp['lockers'] = \$this->locker_integration;", $src);
    }

    public function testTheWidgetStylesheetFollowsTheModulesFolder(): void
    {
        self::assertStringContainsString(
            "\$this->modules_folder . '/' . \$this->module_name . '/assets/css/widget.css'",
            SourceOf::method(AssetManager::class, 'widget_get_my_assets')
        );
    }

    public function testBothEmailSendersPassTheModulesFolder(): void
    {
        foreach (['notify_manager_of_checkout', 'notify_manager_of_checkin'] as $method) {
            self::assertStringContainsString(
                "\$temp['module_folder'] = \$this->modules_folder . '/' . \$this->module_name;",
                SourceOf::method(AssetManager::class, $method),
                $method
            );
        }
    }

    public function testAReceiptLinksItsOwnStylesheetAndLoadsNoScriptOfBluesheets(): void
    {
        foreach (['receipt', 'receipt-manager', 'receipt-assigned', 'receipt-manager-assigned'] as $name) {
            $html = Templater::fill_template(Paths::module('AssetManager') . "/assets/templates/email-wrapper-{$name}.twig", null, [
                'core' => ['website_protocol' => 'https://', 'website_domain' => 'example.test', 'app_css_folder' => '/core/assets/css', 'app_js_folder' => '/core/assets/js'],
                'module_folder' => '/modules-added/AssetManager',
            ]);

            self::assertStringContainsString('https://example.test/modules-added/AssetManager/assets/css/styles.css', $html, $name);
            self::assertStringNotContainsString('/modules/Bluesheets/', $html, $name);
        }
    }

    public function testTheAssetTypeFormShowsNoLockerBlockWithoutLockers(): void
    {
        $html = Templater::fill_template(Paths::module('AssetManager') . '/assets/templates/form-asset-type.twig', null, [
            'action' => 'edit', 'lockers' => false,
            'asset_type' => ['asset_types_id' => 4, 'locker_integration' => 1],
            'fields' => [], 'field_groups' => [], 'assets' => [],
        ]);

        self::assertStringNotContainsString('CheckoutLockers', $html);
        self::assertStringNotContainsString('id="locker_form"', $html);
    }
}
