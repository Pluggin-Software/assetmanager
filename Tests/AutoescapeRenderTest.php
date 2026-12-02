<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use Tests\Support\Paths;
use estuaries\Templater;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * AssetManager's templates are autoescaped (AssetManager 1.11.7, config.php).
 *
 * Each row renders a template for real: the markup PHP built for it (a Forms
 * input, a fragment, a button) must come out intact, printed |raw, and a
 * hostile string sent through a value the template does not mark |raw must
 * come out escaped. Several of those were printed raw before 1.11.7: a
 * checkout reason, an asset's title on the checkout lists, a logged answer.
 */
final class AutoescapeRenderTest extends TestCase
{
    private const MARK = '<em id="kept">kept</em>';
    private const HOSTILE = '<script>bad()</script>';

    public static function rows(): array
    {
        return [
            'the page' => ['page.twig', [
                'content' => self::MARK,
                'counts'  => ['all' => self::HOSTILE],
            ]],
            'the asset list' => ['content-asset-list.twig', [
                'rows'     => [['assets_id' => 1, 'title_html' => self::MARK, 'title' => 't', 'details' => [['label' => self::HOSTILE, 'value_html' => '<mark>v</mark>']]]],
                'controls' => ['count' => '<p id="count"></p>', 'pager' => '<nav id="pager"></nav>', 'th' => ['name' => '<th>N</th>', 'status' => '<th>S</th>']],
            ]],
            'one asset' => ['content-asset.twig', [
                'asset'    => ['assets_id' => 1, 'title' => self::HOSTILE, 'description' => self::MARK],
                'type'     => ['title' => 'Laptops'],
                'sections' => [['title' => 'Specs', 'entries' => [['form_label' => 'RAM', 'value' => '<span class="am-no">—</span>']]]],
                'qr'       => '<button id="qr">QR</button>',
                'may_edit' => true,
            ]],
            'the asset form' => ['form-asset.twig', [
                'asset'       => ['title' => self::MARK, 'description' => '<textarea name="d"></textarea>'],
                'headertitle' => '&mdash; copy of A',
                'action'      => self::HOSTILE,
            ]],
            // the reason a person typed was printed raw until 1.11.7
            'a checkout in the history' => ['content-checkout-row.twig', [
                'user'            => self::MARK,
                'checkout_reason' => self::HOSTILE,
                'date_range'      => '01-01-2026',
            ]],
            'what I have checked out' => ['content-items_i_currently_checked_out.twig', [
                'types' => ['Laptops' => [['title' => 'L1', 'checkin_message' => self::MARK, 'checkout_reason' => self::HOSTILE]]],
            ]],
            'what is available' => ['content-available-for-checkout.twig', [
                'assets' => ['Laptops' => [['assets_id' => 1, 'title' => self::HOSTILE, 'image' => '/i.png']]],
            ], null, 'Laptops'],
            // a cell is escaped or sanitized in log_entries() (LogListTest); the header is a field's label
            'a log' => ['content-log-table.twig', [
                'log'     => ['title' => 'Mileage'],
                'headers' => [5 => self::HOSTILE],
                'rows'    => [['cells' => [5 => self::MARK], 'logged_label' => 'Oct 2, 2026', 'user_html' => '<a href="/people/28">K</a>']],
                'list'    => ['count' => '<span id="count"></span>', 'pager' => '<nav id="pager"></nav>', 'th' => ['f5' => '<th>M</th>', 'logged' => '<th>L</th>', 'user' => '<th>U</th>']],
            ]],
            'a field type in the builder' => ['form-builder_wrap.twig', [
                'form_label'  => self::MARK,
                'description' => self::HOSTILE,
            ]],
            'a section in the builder' => ['form-form_builder.twig', [
                'title'     => self::MARK,
                'data_type' => '<input type="radio" name="data_type">',
            ], false],
        ];
    }

    #[DataProvider('rows')]
    public function testMarkupSurvivesAndTextIsEscaped(string $file, array $values, array|false|null $probe = null, string $kept = self::MARK): void
    {
        $this->assertSame('html', Templater::autoescape_for((Paths::module('AssetManager') . '/assets/templates/') . $file), "{$file} is not autoescaped");

        $html = $this->render($file, $values);
        $this->assertStringContainsString($kept, $html, "{$file} escaped a value it should print |raw");

        if ($probe === false) {
            return;
        }
        $probed = $probe === null ? $html : $this->render($file, $probe);
        $this->assertStringNotContainsString(self::HOSTILE, $probed);
        $this->assertStringContainsString('&lt;script&gt;', $probed);
    }

    private function render(string $file, array $values): string
    {
        return Templater::fill_template((Paths::module('AssetManager') . '/assets/templates/') . $file, null, $values + ['csrf_field' => '', 'csrf_token' => 't']);
    }

    public function testTheCheckoutHistoryRendersByPathSoItIsAutoescaped(): void
    {
        $src = (string) file_get_contents((Paths::module('AssetManager') . '/AssetManager.php'));

        $this->assertStringNotContainsString("file_get_contents(\$this->module_path . '/assets/templates/content-checkout-row.twig')", $src);
        $this->assertStringContainsString('$tmp[] = Templater::fill_template($template, null, $row);', $src);
    }

    /** What the templates print |raw is made safe where it is built. */
    public function testRawValuesAreMadeSafeInPhp(): void
    {
        $src = (string) file_get_contents((Paths::module('AssetManager') . '/AssetManager.php'));

        $this->assertStringContainsString("'asset'        => ['description' => SafeHtml::rich((string) (\$asset_arr['description'] ?? ''))] + \$asset_arr,", $src, 'the description');
        $this->assertStringContainsString("(\$col2use === 'long_text' ? SafeHtml::rich(\$v) : nl2br(htmlspecialchars(\$v, ENT_QUOTES)))", $src, 'a details answer');
        $this->assertStringContainsString("\$temp['headertitle'] = htmlspecialchars((string) \$asset['title']);", $src, 'the edit form heading');
    }
}
