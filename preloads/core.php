<?php
declare(strict_types=1);

/**
 * DebugBar Module - Preload Event Hooks
 *
 * Wires DebugbarLogger into the XOOPS 2.7.0 request lifecycle via
 * the XoopsPreload event system. Replaces 2.6's DebugbarPreload.
 *
 * Class name: DebugbarCorePreload (module=debugbar, file=core)
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @author              Richard Griffith <richard@geekwright.com>
 * @author              trabis <lusopoemas@gmail.com>
 * @package             debugbar
 */

use XoopsModules\Debugbar\Admin\AccessPolicy;
use XoopsModules\Debugbar\Collector\PreloadEventSpy;
use XoopsModules\Debugbar\Collector\TemplateResource;
use XoopsModules\Debugbar\DebugbarLogger;
use XoopsModules\Debugbar\RayLogger;
use XoopsModules\Debugbar\SessionTokens;

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

/**
 * Class DebugbarCorePreload
 *
 * Event hooks for the DebugBar module. Method names map to XOOPS 2.5 events:
 *   eventCoreIncludeCommonStart      -> core.include.common.start
 *   eventCoreIncludeCommonAuthSuccess -> core.include.common.auth.success
 *   eventCoreIncludeCommonEnd        -> core.include.common.end
 *   eventCoreHeaderStart             -> core.header.start
 *   eventCoreHeaderAddmeta           -> core.header.addmeta
 *   eventCoreHeaderEnd               -> core.header.end
 *   eventCoreFooterStart             -> core.footer.start
 *   eventCoreFooterEnd               -> core.footer.end
 */
class DebugbarCorePreload extends XoopsPreloadItem
{
    /** Watches the event table when collect_events is on; null when not installed. */
    private static ?PreloadEventSpy $eventSpy = null;

    /** Observes template resolution when collect_templates is on; null when not installed. */
    private static ?TemplateResource $templateResource = null;

    /**
     * core.include.common.start — earliest event in the bootstrap.
     *
     * Register the PSR-4 autoloader, create the logger singletons,
     * enable them, and start the initial timers.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreIncludeCommonStart(array $args): void
    {
        // Preload handlers run on every request and must never throw (R-014):
        // a fatal here would blank the whole site — front end and admin — before
        // an admin could disable the module.
        try {
            // Ensure XoopsLogger is loaded — this event fires before common.php loads it
            XoopsLoad::load('xoopslogger');

            // Register PSR-4 autoloader for XoopsModules\Debugbar namespace
            require_once __DIR__ . '/autoloader.php';

            // Enable DebugbarLogger
            $logger = DebugbarLogger::getInstance();
            $logger->enable();
            $logger->startTime('XOOPS');
            $logger->startTime('XOOPS Boot');

            // Watch the event table from here on. This is the earliest point at
            // which it is fully populated (XoopsPreload's constructor calls
            // setEvents() before dispatching this event), and events fired
            // during the rest of the bootstrap — common.language among them —
            // would otherwise be missed. Whether the admin actually wants them
            // is not knowable yet: the config handlers do not exist this early,
            // so the spy records unconditionally and common.end below either
            // keeps it or puts the plain array back.
            self::$eventSpy = PreloadEventSpy::install(self::preload());

            // Ray is intentionally NOT enabled here. Enabling it at common.start
            // (before authentication) let early bootstrap log/SQL entries reach
            // ray() on anonymous requests before the admin + ray_enable checks
            // ran. It is now enabled only in eventCoreIncludeCommonAuthSuccess,
            // after those checks pass.
        } catch (\Throwable $e) {
            \trigger_error('debugbar preload (common.start) failed: ' . $e->getMessage(), \E_USER_WARNING);
        }
    }

    /**
     * core.include.common.auth.success — user is authenticated.
     *
     * Check if the current user has permission to see the debugbar.
     * Only admin users see it by default. Also check module config.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreIncludeCommonAuthSuccess(array $args): void
    {
        $logger = DebugbarLogger::getInstance();

        if (session_status() === PHP_SESSION_ACTIVE && (bool) ($GLOBALS['xoopsUserIsAdmin'] ?? false)) {
            SessionTokens::trimPending();
        }

        // Admin + debug mode + the module's enable switch, as one decision.
        // This is the SAME call beacon.php, explain.php and xdebug-arm.php make,
        // which is the point: whatever renders the bar is exactly what accepts
        // its buttons' requests, so the bar can never offer a control whose
        // endpoint refuses it. AccessPolicy never throws — a preload must not.
        if (! AccessPolicy::isRuntimeAllowed()) {
            $logger->disable();
            self::disableRay();

            return;
        }

        // Read once for the tuning knobs below. The enable switch itself is
        // already decided above, inside AccessPolicy.
        $moduleConfig = self::getModuleConfig();

        // Apply slow query threshold from module config
        if (is_array($moduleConfig) && isset($moduleConfig['slow_query_threshold'])) {
            $threshold = (float) $moduleConfig['slow_query_threshold'];
            if ($threshold > 0) {
                $logger->setSlowQueryThreshold($threshold);
                RayLogger::getInstance()->setSlowQueryThreshold($threshold);
            }
        }

        // Apply query logging mode (0 = all, 1 = slow & errors only)
        if (is_array($moduleConfig) && isset($moduleConfig['query_log_mode'])) {
            $logger->setQueryLogMode((int) $moduleConfig['query_log_mode']);
        }

        if (is_array($moduleConfig) && isset($moduleConfig['slow_request_threshold'])) {
            $logger->setSlowRequestThreshold((float) $moduleConfig['slow_request_threshold']);
        }
        if (is_array($moduleConfig) && isset($moduleConfig['memory_threshold'])) {
            $logger->setMemoryThreshold((int) $moduleConfig['memory_threshold'] * 1024 * 1024);
        }
        if (is_array($moduleConfig) && isset($moduleConfig['trace_depth'])) {
            $logger->setTraceDepth((int) $moduleConfig['trace_depth']);
        }

        // Enable Ray only now (never at common.start): the request has reached
        // an authenticated admin with debug enabled. Honour the ray_enable
        // config; RayLogger::enable() itself no-ops unless spatie/ray exists.
        $rayEnabled = ! is_array($moduleConfig)
            || ! array_key_exists('ray_enable', $moduleConfig)
            || (bool) $moduleConfig['ray_enable'];
        if ($rayEnabled) {
            RayLogger::getInstance()->enable();
        } else {
            self::disableRay();
        }

        // Create the on-demand EXPLAIN token while the authenticated session
        // is still active; footer rendering may happen after session close.
        $logger->prepareExplainToken();

        // If debugbar is active, suppress the legacy XoopsLogger HTML output
        // so we don't get double debug output
        if ($logger->isEnabled()) {
            $xoopsLogger = self::xoopsLogger();
            $xoopsLogger->renderingEnabled = false;
            // Keep activated=true so data still flows to our composite loggers
        }
    }

    /**
     * core.include.common.end — bootstrap complete.
     *
     * Safety guard: if eventCoreIncludeCommonAuthSuccess never fired
     * (anonymous visitors), disable DebugBar and Ray to prevent
     * exposing debug info to non-admin users.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreIncludeCommonEnd(array $args): void
    {
        $logger = DebugbarLogger::getInstance();
        self::registerMonolog();

        // Same decision as auth.success above, re-asked here because that event
        // never fires on an anonymous request — this is the seam that catches
        // them. Asking the identical question at both seams is what makes "the
        // bar is enabled" and "the endpoints accept" one invariant rather than
        // two rules that can drift.
        if (! AccessPolicy::isRuntimeAllowed()) {
            $logger->disable();
            self::disableRay();
        }

        // Load language constants now that common.php (and xoops_loadLanguage)
        // is fully available. Only needed when the debugbar is actually active.
        if ($logger->isEnabled()) {
            xoops_loadLanguage('main', 'debugbar');
        }

        // The config handlers exist by now, so the spy installed at
        // common.start can finally be judged. Uninstalling puts the plain array
        // back, which is the state every request should end in unless an admin
        // asked for events.
        if (null !== self::$eventSpy && (! $logger->isEnabled() || ! self::configEnabled('collect_events'))) {
            self::$eventSpy->uninstall(self::preload());
            self::$eventSpy = null;
        }

        $logger->stopTime('XOOPS Boot');
        $logger->startTime('Module init');
    }

    /**
     * core.class.template.new — a XoopsTpl instance has just been constructed.
     *
     * Take over the `db:` resource so template resolution can be observed. This
     * must happen here rather than later: Smarty caches the handler for a
     * resource type the first time it loads one, and ignores a swap after that.
     *
     * @param array<int, mixed> $args event arguments; [0] is the XoopsTpl
     * @return void
     */
    public static function eventCoreClassTemplateNew(array $args): void
    {
        // Runs for every XoopsTpl on every page. A throw here would take the
        // site's rendering with it, so nothing in this method may escape.
        try {
            $tpl = $args[0] ?? null;
            if (! $tpl instanceof \Smarty) {
                return;
            }
            if (! DebugbarLogger::getInstance()->isEnabled() || ! self::configEnabled('collect_templates')) {
                return;
            }

            // One resource instance for the whole request, shared across the
            // several XoopsTpl instances a page builds (main, blocks, comments),
            // so their renders land in one list.
            if (null === self::$templateResource) {
                // Smarty only autoloads this when the `db:` resource is first
                // used, which is after the point we have to register — and our
                // resource extends it, so it has to exist first.
                if (! class_exists(\Smarty_Resource_Db::class, false)) {
                    $coreResource = XOOPS_ROOT_PATH . '/class/smarty3_plugins/resource.db.php';
                    if (! is_file($coreResource)) {
                        // A core layout we do not recognise. Skip the collector
                        // rather than fatal on a missing parent class.
                        return;
                    }
                    require_once $coreResource;
                }
                self::$templateResource = new TemplateResource((string) ($GLOBALS['xoopsConfig']['theme_set'] ?? 'default'));
            }
            $tpl->registerResource('db', self::$templateResource);
        } catch (\Throwable $e) {
            self::$templateResource = null;
            \trigger_error('debugbar preload (template.new) failed: ' . $e->getMessage(), \E_USER_WARNING);
        }
    }

    /**
     * Add redacted DebugBar context to xWhoops without replacing its handler.
     * @param array<int, mixed> $args
     */
    public static function eventXwhoopsHandlerConfigure(array $args): void
    {
        $handler = $args[0] ?? null;
        if (! is_object($handler) || ! method_exists($handler, 'addDataTableCallback')) {
            return;
        }
        $handler->addDataTableCallback('DebugBar', static fn (): array => DebugbarLogger::getInstance()->whoopsSnapshot());
    }

    /**
     * core.header.start — header.php begins.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreHeaderStart(array $args): void
    {
        $logger = DebugbarLogger::getInstance();
        $logger->stopTime('Module init');
        $logger->startTime('XOOPS output init');
    }

    /**
     * core.header.addmeta — theme is available.
     *
     * Assets are now rendered inline by renderDebugBar() at core.footer.end
     * for full theme-independence. This event is kept for future use.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreHeaderAddmeta(array $args): void
    {
        // Assets rendered inline in renderDebugBar() — no theme dependency
    }

    /**
     * core.header.end — header complete.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreHeaderEnd(array $args): void
    {
        $logger = DebugbarLogger::getInstance();
        $logger->stopTime('XOOPS output init');
        $logger->startTime('Module display');
    }

    /**
     * core.footer.start — footer begins.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreFooterStart(array $args): void
    {
        $logger = DebugbarLogger::getInstance();
        $logger->stopTime('Module display');

        $moduleConfig = self::getModuleConfig();

        // Add Smarty variables (controlled by module config, default: on)
        $showSmarty = true;
        if (is_array($moduleConfig) && isset($moduleConfig['debug_smarty_enable'])) {
            $showSmarty = (bool) $moduleConfig['debug_smarty_enable'];
        }
        if ($showSmarty) {
            $logger->addSmarty();
        }

        // Control included files tab (default: on)
        if (is_array($moduleConfig) && isset($moduleConfig['debug_files_enable'])) {
            $logger->setShowIncludedFiles((bool) $moduleConfig['debug_files_enable']);
        }

    }

    /**
     * core.footer.end — final event, render the debugbar.
     * This replaces XOOPS 2.6's core.session.shutdown.
     *
     * @param array<int, mixed> $args event arguments
     * @return void
     */
    public static function eventCoreFooterEnd(array $args): void
    {
        $logger = DebugbarLogger::getInstance();

        // Flush the collectors here, not at footer.start. core.footer.start
        // fires at footer.php:21, but the theme only renders at footer.php:51,
        // and the page's main content template is fetched inside that render
        // (class/theme.php:601). Flushing at footer.start therefore missed the
        // single most important template on the page, and every event dispatched
        // during rendering, including core.footer.end itself. Everything is
        // complete by the time this runs, and it still precedes renderDebugBar()
        // below, which is what serialises the collectors.
        if (null !== self::$eventSpy) {
            $logger->recordEvents(self::$eventSpy->records(), self::$eventSpy->dropped());
            self::$eventSpy->uninstall(self::preload());
            self::$eventSpy = null;
        }

        if (null !== self::$templateResource) {
            $logger->recordTemplates(self::$templateResource->records(), self::$templateResource->dropped());
            // Cleared so a persistent SAPI cannot carry one request's templates,
            // drop count and theme attribution into the next.
            self::$templateResource = null;
        }

        $logger->stopTime('XOOPS');
        $logger->renderDebugBar();
    }

    /**
     * Helper: disable RayLogger if active.
     *
     * @return void
     */
    private static function disableRay(): void
    {
        RayLogger::getInstance()->disable();
    }

    /** Register the core file adapter once, after module configuration is available. */
    private static function registerMonolog(): void
    {
        static $registered = false;
        if ($registered || ! class_exists('Monolog\\Logger')) {
            return;
        }
        $config = self::getModuleConfig();
        if (is_array($config) && isset($config['monolog_enable']) && ! (bool) $config['monolog_enable']) {
            return;
        }
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
        $level = is_array($config) ? strtolower((string) ($config['monolog_level'] ?? 'warning')) : 'warning';
        if (! in_array($level, $levels, true)) {
            $level = 'warning';
        }
        $adapterFile = XOOPS_ROOT_PATH . '/class/logger/monologlogger.php';
        if (! is_file($adapterFile)) {
            return;
        }
        require_once $adapterFile;
        $adapter = new \XoopsMonologLogger('xoops', [], [], $level);
        if ($adapter->isActive()) {
            self::xoopsLogger()->addLogger($adapter);
            $registered = true;
        }
    }

    /** Resolve the legacy singleton to its concrete type for adapter calls. */
    private static function xoopsLogger(): \XoopsLogger
    {
        $logger = \XoopsLogger::getInstance();
        if (! $logger instanceof \XoopsLogger) {
            throw new \RuntimeException('XOOPS logger is unavailable');
        }

        return $logger;
    }

    /** The live XoopsPreload singleton whose event table the spy stands in for. */
    private static function preload(): \XoopsPreload
    {
        return \XoopsPreload::getInstance();
    }

    /** True when a boolean module preference is present and switched on. */
    private static function configEnabled(string $key): bool
    {
        $config = self::getModuleConfig();

        return is_array($config) && isset($config[$key]) && (bool) $config[$key];
    }

    /**
     * @return array<string, mixed>|false
     */
    private static function getModuleConfig(): array|false
    {
        static $config = null;
        if (null !== $config) {
            return $config;
        }

        try {
            /** @var \XoopsConfigHandler $configHandler */
            $configHandler = xoops_getHandler('config');
            /** @var \XoopsModuleHandler $moduleHandler */
            $moduleHandler = xoops_getHandler('module');
            $debugbarModule = $moduleHandler->getByDirname('debugbar');
            if ($debugbarModule instanceof \XoopsModule) {
                $config = $configHandler->getConfigsByCat(0, $debugbarModule->getVar('mid'));

                return $config;
            }
        } catch (\Throwable $e) {
            // Module may not be fully installed yet
        }

        $config = false;

        return $config;
    }
}
