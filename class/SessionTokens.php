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
        if (is_array($entries)) {
            foreach (array_reverse($entries) as $entry) {
                if (! is_array($entry) || ! $security->filterToken($entry)) {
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

    public static function singleUse(\XoopsSecurity $security, string $name): string
    {
        $key = $name . '_SESSION';
        $entries = $_SESSION[$key] ?? [];
        // Keep recent pages usable without letting unsubmitted forms fill the session.
        $_SESSION[$key] = is_array($entries) ? array_slice($entries, 1 - self::MAX_PENDING) : [];

        return $security->createToken(0, $name);
    }
}
