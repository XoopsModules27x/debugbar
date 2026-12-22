<?php declare(strict_types=1);

namespace XoopsModules\Debugbar\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use XoopsModules\Debugbar\Analysis\TracyToolbarStatus;

final class TracyToolbarStatusTest extends TestCase
{
    #[DataProvider('situations')]
    public function testStatus(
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
        $row = TracyToolbarStatus::describe($library, $module, $debug, $owner, $status, $message, $switchedOff);
        self::assertSame($label, $row['label']);
        self::assertSame($color, $row['color']);
        if ($hint === '') {
            self::assertSame('', $row['hint']);
        } else {
            self::assertStringContainsString($hint, $row['hint']);
        }
    }

    /** @return iterable<string, array{bool, bool, bool, string, string, string, bool, string, string, string}> */
    public static function situations(): iterable
    {
        yield 'library missing' => [false, true, true, 'xtracy', 'missing', '', false, 'Not installed', 'gray', 'composer require'];
        yield 'module inactive' => [true, false, true, 'core', 'core', '', false, 'Installed, not active', 'orange', 'activate'];
        yield 'debug file missing or off' => [true, true, false, 'core', 'dormant', '', false, 'Installed, not active', 'orange', 'debug.php'];
        yield 'different owner' => [true, true, true, 'xwhoops', 'active', '', false, 'Installed, not active', 'orange', '"xwhoops"'];
        yield 'switched off' => [true, true, true, 'xtracy', 'disabled', 'Switched off.', true, 'Disabled', 'gray', 'Switched off.'];
        yield 'cannot start' => [true, true, true, 'xtracy', 'error', 'Could not start.', false, 'Installed, not active', 'orange', 'Could not start.'];
        yield 'incompatible' => [true, true, true, 'xtracy', 'incompatible', 'Incompatible build.', false, 'Installed, not active', 'orange', 'Incompatible build.'];
        yield 'no permission' => [true, true, true, 'xtracy', 'disabled', 'Permission denied.', false, 'Installed, not active', 'orange', 'Permission denied.'];
        yield 'running' => [true, true, true, 'xtracy', 'active', '', false, 'Enabled', 'green', ''];
        yield 'running with legacy owner' => [true, true, true, 'tracy', 'active', '', false, 'Enabled', 'green', ''];
    }
}
