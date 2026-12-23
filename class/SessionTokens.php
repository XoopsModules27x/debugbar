<?php

declare(strict_types=1);

namespace XoopsModules\Debugbar;

final class SessionTokens
{
    private const EXPLAIN = 'DEBUGBAR_EXPLAIN';
    private const MAX_PENDING = 16;

    public static function explain(\XoopsSecurity $security): string
    {
        $key = self::EXPLAIN . '_SESSION';
        $entries = $_SESSION[$key] ?? [];
        $lifetime = (int) ini_get('session.gc_maxlifetime');
        // Use one tenth of XOOPS's token lifetime, capped at one minute.
        $margin = max(1, min(60, intdiv($lifetime > 0 ? $lifetime : 900, 10)));
        $minimumExpiry = time() + $margin;
        if (is_array($entries)) {
            foreach (array_reverse($entries) as $entry) {
                if (! is_array($entry) || ! $security->filterToken($entry)) {
                    continue;
                }
                $expiry = $entry['expire'] ?? null;
                if (! is_int($expiry) || $expiry < $minimumExpiry) {
                    continue;
                }
                $token = $entry['token'] ?? $entry['debugbar_token'] ?? '';
                if (! is_string($token) || '' === $token) {
                    continue;
                }
                if (! isset($entry['token']) && ! $security->check(false, $token, self::EXPLAIN)) {
                    continue;
                }

                $_SESSION[$key] = [$entry];

                return $token;
            }
        }

        $_SESSION[$key] = [];
        $token = $security->createToken(0, self::EXPLAIN);
        // Older XOOPS stores only its internal token seed and expiry.
        if (! isset($_SESSION[$key][0]['token'])) {
            $_SESSION[$key][0]['debugbar_token'] = $token;
        }

        return $token;
    }

    public static function trimPending(): void
    {
        self::trim('DEBUGBAR_XDEBUG', self::MAX_PENDING);
        self::trim('DEBUGBAR_RUM', self::MAX_PENDING);
    }

    public static function singleUse(\XoopsSecurity $security, string $name): string
    {
        // Keep recent pages usable without letting unsubmitted forms fill the session.
        self::trim($name, self::MAX_PENDING - 1);

        return $security->createToken(0, $name);
    }

    private static function trim(string $name, int $limit): void
    {
        $key = $name . '_SESSION';
        $entries = $_SESSION[$key] ?? [];
        if (! is_array($entries)) {
            $_SESSION[$key] = [];
        } elseif (count($entries) > $limit) {
            $_SESSION[$key] = array_slice($entries, -$limit);
        }
    }
}
