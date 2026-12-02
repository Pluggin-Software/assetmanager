<?php
declare(strict_types=1);

namespace estuaries_modules\AssetManager\Tests;

use PHPUnit\Framework\TestCase;
use Tests\Support\Paths;
/**
 * The Asset Manager opens every modal through modal.js (es_ajax_modal), never
 * the legacy system in core_js.js/javascript.js: `_usemodal_` through
 * html_element_post, or `js_view_modal`. The legacy modal never closes on a
 * submit and allows one at a time, and a form inside it is not one modal.js
 * will submit. A source rule, so a copied-in legacy button fails the build.
 */
final class StandardModalTest extends TestCase
{

    public function testNoLegacyModalCallsRemain(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(Paths::module('AssetManager'), \FilesystemIterator::SKIP_DOTS));
        $found = [];
        foreach ($files as $file) {
            if (!preg_match('~\.(php|twig|js)$~', $file->getFilename()) || Paths::isModuleTest($file->getPathname())) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            foreach (['_usemodal_', 'js_view_modal', 'instantiate_modal('] as $legacy) {
                if (str_contains($src, $legacy)) {
                    $found[] = substr($file->getPathname(), strlen(Paths::module('AssetManager')) + 1) . ": {$legacy}";
                }
            }
        }

        $this->assertSame([], $found);
    }
}
