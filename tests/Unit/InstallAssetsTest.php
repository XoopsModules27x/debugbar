<?php

declare(strict_types=1);

namespace XoopsModules\Debugbar\Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class InstallAssetsTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function vendorLayouts(): iterable
    {
        yield '3.8.0' => [false];
        yield '3.8.1 (XOOPS 2.7.5 Beta 2)' => [true];
    }

    #[DataProvider('vendorLayouts')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPatchesVendorAssets(bool $hasUpstreamFix): void
    {
        $root = dirname(__DIR__, 2);
        $assets = sys_get_temp_dir() . '/debugbar-assets-' . bin2hex(random_bytes(8));
        if (! defined('XOOPS_ROOT_PATH')) {
            define('XOOPS_ROOT_PATH', $root);
        }
        require_once $root . '/include/install.php';

        self::assertTrue(mkdir($assets));

        try {
            $vendor = $root . '/vendor/php-debugbar/php-debugbar/resources';
            foreach (['openhandler.js', 'highlight.css', 'vardumper.css', 'widgets/mails/widget.js'] as $file) {
                $dir = dirname($assets . '/' . $file);
                if (! is_dir($dir)) {
                    self::assertTrue(mkdir($dir, 0755, true));
                }
                self::assertTrue(copy($vendor . '/' . $file, $assets . '/' . $file));
            }

            $preview = $hasUpstreamFix
                ? "                if (vd) return (typeof vd[2] === 'string' ? this.esc(vd[2]) : '') + ' {…}';"
                : "                if (v._vd) return (v._vd[2] || '') + ' {…}';";
            file_put_contents($assets . '/vardumper.js', $preview);
            $templateTitle = "                if (tpl.html) {\n                    name.innerHTML = tpl.html;\n"
                . "                } else {\n                    name.textContent = tpl.name;\n                }\n";
            foreach ([
                'http' => ['request.details[key]', 'request.details_html', ''],
                'templates' => ['tpl.params[key]', 'tpl.params_html', $templateTitle],
            ] as $widget => [$value, $htmlFlag, $source]) {
                self::assertTrue(mkdir($assets . '/widgets/' . $widget));
                $args = $hasUpstreamFix ? ", false, $htmlFlag" : '';
                file_put_contents(
                    $assets . '/widgets/' . $widget . '/widget.js',
                    $source . "                            PhpDebugBar.Widgets.renderValueInto(valueTd, $value$args);"
                );
            }

            self::assertTrue(_debugbar_patch_vendor_assets($assets));
            self::assertTrue(_debugbar_patch_vendor_assets($assets));
            self::assertStringEqualsFile(
                $assets . '/vardumper.js',
                $hasUpstreamFix ? $preview : "                if (v._vd) return this.esc(v._vd[2] || '') + ' {…}';"
            );
            self::assertStringEqualsFile(
                $assets . '/widgets/http/widget.js',
                '                            PhpDebugBar.Widgets.renderSafeValueInto(valueTd, request.details[key]);'
            );
            self::assertStringEqualsFile(
                $assets . '/widgets/templates/widget.js',
                "                name.textContent = String(tpl.name ?? tpl.html ?? '');\n"
                . '                            PhpDebugBar.Widgets.renderSafeValueInto(valueTd, tpl.params[key]);'
            );
        } finally {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($assets, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                if ($entry->isDir()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($assets);
        }
    }
}
