<?php declare(strict_types=1);

namespace XoopsModules\Debugbar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XoopsModules\Debugbar\Analysis\ErrorScreenToolStatus;

final class ErrorScreenToolStatusTest extends TestCase
{
    /** @param 'xtracy'|'xwhoops' $provider */
    #[DataProvider('situations')]
    public function testStatus(
        string $provider,
        bool $library,
        bool $module,
        bool $debug,
        string $owner,
        string $status,
        string $message,
        bool $switchedOff,
        string $label,
        string $color,
        string $hint,
    ): void {
        require_once dirname(__DIR__, 2) . '/language/english/admin.php';
        $row = ErrorScreenToolStatus::describe($provider, $library, $module, $debug, $owner, $status, $message, $switchedOff);
        self::assertSame($label, $row['label']);
        self::assertSame($color, $row['color']);
        if ($hint === '') {
            self::assertSame('', $row['hint']);
        } else {
            self::assertStringContainsString($hint, $row['hint']);
        }
    }

    public function testLegacyTracyUsesTheHostStatusWithoutModuleOrPackageMetadata(): void
    {
        require_once dirname(__DIR__, 2) . '/language/english/admin.php';
        $active = ErrorScreenToolStatus::describe('xtracy', false, false, false, '', 'active', '', legacyTracy: true);
        self::assertSame(['label' => 'Enabled', 'color' => 'green', 'hint' => ''], $active);
        $disabled = ErrorScreenToolStatus::describe('xtracy', false, false, false, '', 'disabled', 'Host disabled Tracy.', legacyTracy: true);
        self::assertSame(['label' => 'Disabled', 'color' => 'gray', 'hint' => 'Host disabled Tracy.'], $disabled);
    }

    public function testBrokenDebugConfigurationReportsTheCoreError(): void
    {
        require_once dirname(__DIR__, 2) . '/language/english/admin.php';
        foreach (['xtracy', 'xwhoops'] as $provider) {
            $row = ErrorScreenToolStatus::describe($provider, true, true, false, 'core', 'dormant', '', debugError: 'Test parse failure.');
            self::assertSame('Installed, not active', $row['label']);
            self::assertStringContainsString('repair xoops_data/data/debug.php', $row['hint']);
            self::assertStringContainsString('Test parse failure.', $row['hint']);
        }
    }

    public function testTracyFileSettingAndToolbarOverrideHaveDifferentGuidance(): void
    {
        require_once dirname(__DIR__, 2) . '/language/english/admin.php';
        $file = ErrorScreenToolStatus::describe('xtracy', true, true, true, 'xtracy', 'disabled', 'Switched off.', disabledInFile: true);
        self::assertSame('Installed, not active', $file['label']);
        self::assertStringContainsString('Set "enabled" to true', $file['hint']);
        $button = ErrorScreenToolStatus::describe('xtracy', true, true, true, 'xtracy', 'disabled', 'Switched off.', switchedOff: true);
        self::assertSame(['label' => 'Disabled', 'color' => 'gray', 'hint' => 'Switched off.'], $button);
    }

    /** @return iterable<string, array{'xtracy'|'xwhoops', bool, bool, bool, string, string, string, bool, string, string, string}> */
    public static function situations(): iterable
    {
        foreach ([
            ['xtracy', 'tracy', 'xwhoops', '"composer require tracy/tracy" in xoops_lib'],
            ['xwhoops', 'whoops', 'xtracy', 'xWhoops 2.0.0-Beta3 and later bundle it in release packages and support "composer require filp/whoops" in xoops_lib. For any version, run "composer install --no-dev" in modules/xwhoops.'],
        ] as [$provider, $legacy, $other, $install]) {
            $inactive = 'Installed, not active';
            yield "$provider library missing" => [$provider, false, true, true, $provider, 'missing', '', false, 'Not installed', 'gray', $install];
            yield "$provider module inactive" => [$provider, true, false, true, 'core', 'core', '', false, $inactive, 'orange', 'activate'];
            yield "$provider debug file missing or off" => [$provider, true, true, false, 'core', 'dormant', '', false, $inactive, 'orange', 'debug.php'];
            yield "$provider different owner" => [$provider, true, true, true, $other, 'active', '', false, $inactive, 'gray', 'belongs to "' . $other . '"'];
            yield "$provider core owns the screen" => [$provider, true, true, true, 'core', 'core', '', false, $inactive, 'gray', '"error_screen" to "' . $provider . '"'];
            yield "$provider switched off" => [$provider, true, true, true, $provider, 'disabled', 'Switched off.', true, 'Disabled', 'gray', 'Switched off.'];
            yield "$provider cannot start" => [$provider, true, true, true, $provider, 'error', 'Could not start.', false, $inactive, 'orange', 'Could not start.'];
            yield "$provider incompatible" => [$provider, true, true, true, $provider, 'incompatible', 'Incompatible build.', false, $inactive, 'orange', 'Incompatible build.'];
            yield "$provider no permission" => [$provider, true, true, true, $provider, 'disabled', 'Permission denied.', false, $inactive, 'orange', 'Permission denied.'];
            yield "$provider running" => [$provider, true, true, true, $provider, 'active', '', false, 'Enabled', 'green', ''];
            yield "$provider running with legacy owner" => [$provider, true, true, true, $legacy, 'active', '', false, 'Enabled', 'green', ''];
        }
    }
}
