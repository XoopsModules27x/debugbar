<?php declare(strict_types=1);

namespace XoopsModules\Debugbar\Analysis;

final class ErrorScreenToolStatus
{
    /**
     * @param 'xtracy'|'xwhoops' $provider
     *
     * @return array{label: string, color: 'gray'|'orange'|'green', hint: string}
     */
    public static function describe(
        string $provider,
        bool $libraryInstalled,
        bool $moduleActive,
        bool $debugFileActive,
        string $owner,
        string $status,
        string $message,
        bool $switchedOff = false,
        string $debugError = '',
        bool $disabledInFile = false,
        bool $legacyTracy = false,
    ): array {
        if ($legacyTracy && $provider === 'xtracy') {
            // A legacy host can supply Tracy directly, outside Composer and xTracy.
            if ($status === 'active') {
                return self::row(_AM_DEBUGBAR_ENABLED, 'green', '');
            }
            if ($status === 'disabled') {
                return self::row(_AM_DEBUGBAR_DISABLED, 'gray', $message);
            }
        }

        $moduleName = $provider === 'xtracy' ? 'xTracy' : 'xWhoops';
        if (! $libraryInstalled) {
            $hint = $provider === 'xtracy' ? _AM_DEBUGBAR_TRACY_HINT_LIBRARY : _AM_DEBUGBAR_WHOOPS_HINT_LIBRARY;

            return self::row(_AM_DEBUGBAR_NOT_INSTALLED, 'gray', $hint);
        }
        if (! $moduleActive) {
            return self::row(_AM_DEBUGBAR_INSTALLED_INACTIVE, 'orange', sprintf(_AM_DEBUGBAR_ERROR_TOOL_HINT_MODULE, $moduleName));
        }
        if ($debugError !== '') {
            return self::row(
                _AM_DEBUGBAR_INSTALLED_INACTIVE,
                'orange',
                sprintf(_AM_DEBUGBAR_ERROR_TOOL_HINT_DEBUG_ERROR, $debugError),
            );
        }
        if (! $debugFileActive) {
            return self::row(_AM_DEBUGBAR_INSTALLED_INACTIVE, 'orange', _AM_DEBUGBAR_ERROR_TOOL_HINT_DEBUG_FILE);
        }
        $legacyOwner = $provider === 'xtracy' ? 'tracy' : 'whoops';
        if ($owner !== $provider && $owner !== $legacyOwner) {
            return self::row(
                _AM_DEBUGBAR_INSTALLED_INACTIVE,
                'gray',
                sprintf(_AM_DEBUGBAR_ERROR_TOOL_HINT_OWNER, $owner === '' ? 'core' : $owner, $moduleName, $provider),
            );
        }
        if ($status === 'active') {
            return self::row(_AM_DEBUGBAR_ENABLED, 'green', '');
        }
        if ($status === 'disabled' && $switchedOff) {
            return self::row(_AM_DEBUGBAR_DISABLED, 'gray', $message);
        }
        if ($disabledInFile) {
            return self::row(_AM_DEBUGBAR_INSTALLED_INACTIVE, 'orange', _AM_DEBUGBAR_TRACY_HINT_DISABLED_IN_FILE);
        }

        return self::row(
            _AM_DEBUGBAR_INSTALLED_INACTIVE,
            'orange',
            $message !== '' ? $message : sprintf(_AM_DEBUGBAR_ERROR_TOOL_HINT_STARTUP, $moduleName),
        );
    }

    /**
     * @param 'gray'|'orange'|'green' $color
     *
     * @return array{label: string, color: 'gray'|'orange'|'green', hint: string}
     */
    private static function row(string $label, string $color, string $hint): array
    {
        return ['label' => $label, 'color' => $color, 'hint' => $hint];
    }
}
