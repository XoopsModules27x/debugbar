<?php declare(strict_types=1);

namespace XoopsModules\Debugbar\Analysis;

final class TracyToolbarStatus
{
    /** @return array{label: string, color: 'gray'|'orange'|'green', hint: string} */
    public static function describe(
        bool $libraryInstalled,
        bool $moduleActive,
        bool $debugFileActive,
        string $owner,
        string $status,
        string $message,
        bool $switchedOff,
    ): array {
        if (! $libraryInstalled) {
            return self::row(_AM_DEBUGBAR_NOT_INSTALLED, 'gray', _AM_DEBUGBAR_TRACY_HINT_LIBRARY);
        }
        if (! $moduleActive) {
            return self::row(_AM_DEBUGBAR_INSTALLED_INACTIVE, 'orange', _AM_DEBUGBAR_TRACY_HINT_MODULE);
        }
        if (! $debugFileActive) {
            return self::row(_AM_DEBUGBAR_INSTALLED_INACTIVE, 'orange', _AM_DEBUGBAR_TRACY_HINT_DEBUG_FILE);
        }
        if (! in_array($owner, ['xtracy', 'tracy'], true)) {
            return self::row(
                _AM_DEBUGBAR_INSTALLED_INACTIVE,
                'orange',
                sprintf(_AM_DEBUGBAR_TRACY_HINT_OWNER, $owner === '' ? 'core' : $owner),
            );
        }
        if ($status === 'active') {
            return self::row(_AM_DEBUGBAR_ENABLED, 'green', '');
        }
        if ($status === 'disabled' && $switchedOff) {
            return self::row(_AM_DEBUGBAR_DISABLED, 'gray', $message);
        }

        return self::row(
            _AM_DEBUGBAR_INSTALLED_INACTIVE,
            'orange',
            $message !== '' ? $message : _AM_DEBUGBAR_TRACY_HINT_STARTUP,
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
