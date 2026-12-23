<?php

declare(strict_types=1);

namespace XoopsModules\Debugbar\Tests\Unit;

use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\TestCase;
use XoopsModules\Debugbar\SessionTokens;

class XoopsSecurityStub
{
    public function createToken(int $timeout, string $name): string
    {
        return '';
    }

    /** @param array<mixed> $entry */
    public function filterToken(array $entry): bool
    {
        return false;
    }

    public function check(bool $clear, string $token, string $name): bool
    {
        return false;
    }
}

#[BackupGlobals(true)]
final class SessionTokensTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(\XoopsSecurity::class, false)) {
            class_alias(XoopsSecurityStub::class, \XoopsSecurity::class);
        }
        $_SESSION = [];
    }

    public function testExplainKeepsOnlyTheNewestValidTokenWithoutExtendingItsExpiry(): void
    {
        $expiry = time() + 600;
        $keep = ['token' => 'newest-live', 'expire' => $expiry];
        $_SESSION['DEBUGBAR_EXPLAIN_SESSION'] = [
            ['token' => 'older-live', 'expire' => $expiry],
            $keep,
            ['token' => 'newest-but-expired', 'expire' => time() - 1],
        ];
        $_SESSION['XOOPS_TOKEN_SESSION'] = [$keep];

        $security = $this->createMock(\XoopsSecurity::class);
        $security->expects($this->never())->method('createToken');
        $security->method('filterToken')->willReturnCallback(static fn (array $entry): bool => $entry['expire'] >= time());
        self::assertSame(['newest-live', 'newest-live'], [SessionTokens::explain($security), SessionTokens::explain($security)]);
        self::assertSame([$keep], $_SESSION['DEBUGBAR_EXPLAIN_SESSION']);
        self::assertSame([$keep], $_SESSION['XOOPS_TOKEN_SESSION']);
    }

    public function testExplainRenewsExpiredAndMissingEntries(): void
    {
        $security = $this->createMock(\XoopsSecurity::class);
        $security->method('filterToken')->willReturn(false);
        $security->expects($this->exactly(2))->method('createToken')->with(0, 'DEBUGBAR_EXPLAIN')
            ->willReturnCallback(static function (int $timeout, string $name): string {
                self::assertSame([], $_SESSION[$name . '_SESSION']);
                $_SESSION[$name . '_SESSION'][] = ['token' => 'renewed', 'expire' => time() + 600];

                return 'renewed';
            });

        $_SESSION['DEBUGBAR_EXPLAIN_SESSION'] = [['token' => 'expired', 'expire' => time() - 1]];
        $afterExpiry = SessionTokens::explain($security);
        unset($_SESSION['DEBUGBAR_EXPLAIN_SESSION']);
        self::assertSame(['renewed', 'renewed'], [$afterExpiry, SessionTokens::explain($security)]);
    }

    public function testExplainRetainsCoreValidationForLegacyTokens(): void
    {
        $security = $this->createMock(\XoopsSecurity::class);
        $security->method('filterToken')->willReturn(true);
        $security->expects($this->once())->method('createToken')->willReturnCallback(static function (): string {
            $_SESSION['DEBUGBAR_EXPLAIN_SESSION'][] = ['id' => 'legacy-seed', 'expire' => time() + 600];

            return 'legacy-token';
        });
        $security->expects($this->once())->method('check')->with(false, 'legacy-token', 'DEBUGBAR_EXPLAIN')->willReturn(true);

        self::assertSame(['legacy-token', 'legacy-token'], [SessionTokens::explain($security), SessionTokens::explain($security)]);
        self::assertCount(1, $_SESSION['DEBUGBAR_EXPLAIN_SESSION']);
    }

    public function testExplainReplacesALegacyTokenRejectedByCore(): void
    {
        $_SESSION['DEBUGBAR_EXPLAIN_SESSION'] = [
            ['id' => 'legacy-seed', 'debugbar_token' => 'rejected', 'expire' => time() + 600],
        ];
        $replacement = ['token' => 'replacement', 'expire' => time() + 600];
        $security = $this->createMock(\XoopsSecurity::class);
        $security->method('filterToken')->willReturn(true);
        $security->expects($this->once())->method('check')->with(false, 'rejected', 'DEBUGBAR_EXPLAIN')->willReturn(false);
        $security->expects($this->once())->method('createToken')->willReturnCallback(static function () use ($replacement): string {
            $_SESSION['DEBUGBAR_EXPLAIN_SESSION'][] = $replacement;

            return $replacement['token'];
        });
        self::assertSame('replacement', SessionTokens::explain($security));
        self::assertSame([$replacement], $_SESSION['DEBUGBAR_EXPLAIN_SESSION']);
    }

    public function testExplainRenewsATokenWithNoTimeLeftForTheNextRequest(): void
    {
        $_SESSION['DEBUGBAR_EXPLAIN_SESSION'] = [['token' => 'last-second', 'expire' => time()]];
        $security = $this->createMock(\XoopsSecurity::class);
        $security->method('filterToken')->willReturn(true);
        $security->expects($this->once())->method('createToken')->willReturnCallback(static function (): string {
            $_SESSION['DEBUGBAR_EXPLAIN_SESSION'][] = ['token' => 'fresh', 'expire' => time() + 600];

            return 'fresh';
        });
        self::assertSame('fresh', SessionTokens::explain($security));
        self::assertCount(1, $_SESSION['DEBUGBAR_EXPLAIN_SESSION']);
    }

    public function testPreloadTrimRetainsRecentEntriesWithoutIssuingTokens(): void
    {
        $_SESSION['DEBUGBAR_XDEBUG_SESSION'] = range(1, 40);
        SessionTokens::trimPending();
        self::assertSame(['DEBUGBAR_XDEBUG_SESSION' => range(25, 40)], $_SESSION);
        $_SESSION['DEBUGBAR_RUM_SESSION'] = range(1, 32);
        SessionTokens::trimPending();
        self::assertSame(range(17, 32), $_SESSION['DEBUGBAR_RUM_SESSION']);
    }

    public function testSingleUsePoolsKeepOnlyRecentTokensAcrossPageLoads(): void
    {
        $next = 0;
        $security = $this->createMock(\XoopsSecurity::class);
        $security->method('createToken')->willReturnCallback(static function (int $timeout, string $name) use (&$next): string {
            $token = 'token-' . ++$next;
            $_SESSION[$name . '_SESSION'][] = ['token' => $token];

            return $token;
        });
        for ($page = 0; $page < 256; ++$page) {
            SessionTokens::singleUse($security, 'DEBUGBAR_XDEBUG');
            SessionTokens::singleUse($security, 'DEBUGBAR_RUM');
        }
        self::assertCount(16, $_SESSION['DEBUGBAR_XDEBUG_SESSION']);
        self::assertCount(16, $_SESSION['DEBUGBAR_RUM_SESSION']);
        self::assertSame('token-481', $_SESSION['DEBUGBAR_XDEBUG_SESSION'][0]['token']);
        self::assertSame('token-512', $_SESSION['DEBUGBAR_RUM_SESSION'][15]['token']);
    }
}
