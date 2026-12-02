<?php declare(strict_types=1);
/**
 * DebugBar Module - Install/Update callbacks
 *
 * Copies DebugBar vendor assets to web-accessible module directory.
 *
 * @copyright       (c) 2000-2026 XOOPS Project (https://xoops.org)
 * @license             GNU GPL 2 (https://www.gnu.org/licenses/gpl-2.0.html)
 * @package             debugbar
 */

defined('XOOPS_ROOT_PATH') || exit('Restricted access');

/**
 * Copy DebugBar vendor assets to modules/debugbar/assets/ for web access.
 *
 * @param XoopsModule $module
 * @return bool
 */
function xoops_module_install_debugbar($module)
{
    $assetsReady = _debugbar_copy_assets();
    $tableReady = _debugbar_create_profiles_table();

    return $assetsReady && $tableReady;
}

/**
 * Copy assets on module update too.
 *
 * @param XoopsModule $module
 * @param int $previousVersion
 * @return bool
 */
function xoops_module_update_debugbar($module, $previousVersion)
{
    $assetsReady = _debugbar_copy_assets();
    $tableReady = _debugbar_create_profiles_table();
    $vitalsReady = _debugbar_add_vitals_columns();
    $blocksReady = _debugbar_add_block_columns();
    $indexReady = _debugbar_add_request_index();
    $renameReady = _debugbar_rename_button_config();
    $scrubReady = _debugbar_scrub_leaky_fingerprints();

    return $assetsReady && $tableReady && $vitalsReady && $blocksReady && $indexReady && $renameReady && $scrubReady;
}

/**
 * Clear stored query fingerprints that may embed literal values.
 *
 * QueryFingerprinter used to scan single- and double-quoted literals in two
 * separate passes, which let an apostrophe inside a double-quoted value swallow
 * the opening quote of a later single-quoted literal — leaving that literal's
 * value in the fingerprint. That fingerprint is persisted as
 * debugbar_profiles.slowest_fp and surfaced in the Analytics N+1 leaderboard, so
 * fixing the scanner does not clean rows already written; they survive for the
 * whole retention window. This clears them.
 *
 * Every stored fingerprint is cleared, not just the ones that look wrong.
 *
 * A narrower predicate was tried first — "a fully normalised fingerprint
 * contains no quote character, so clear only rows that still have one" — and it
 * is wrong in both directions. It MISSES a leaky row whose surviving literal
 * carried no quote at all (a hex value such as 0x534543524554 normalised to
 * `?x534543524554`), and it DESTROYS a correctly normalised row whose only
 * quote sits inside a `backtick` identifier or an SQL comment. Since the point
 * of this migration is that no stale value survives, completeness beats
 * preserving history: the cost is at most `profiles_retention_days` of
 * fingerprints, which regenerate on the next request to each URL.
 *
 * Idempotent: after one run every row is already empty and nothing matches.
 */
function _debugbar_scrub_leaky_fingerprints(): bool
{
    $db = $GLOBALS['xoopsDB'];
    $table = $db->prefix('debugbar_profiles');

    try {
        // exec() returns bool. Ignoring it let a failed UPDATE report success,
        // so the upgrade claimed the rows were clean while they were untouched.
        $ok = $db->exec(sprintf(
            'UPDATE %s SET slowest_fp = %s WHERE slowest_fp <> %s',
            $table,
            $db->quote(''),
            $db->quote('')
        ));

        if (false === $ok) {
            trigger_error('DebugBar fingerprint scrub did not complete', E_USER_WARNING);

            return false;
        }

        return true;
    } catch (\Throwable $e) {
        trigger_error('DebugBar fingerprint scrub failed: ' . $e->getMessage(), E_USER_WARNING);

        return false;
    }
}

/**
 * Idempotently add the Core Web Vitals columns (lcp_ms/inp_ms/cls) to an
 * existing debugbar_profiles table. CREATE TABLE IF NOT EXISTS never alters an
 * existing table, so upgrades from a pre-RUM version need this ALTER. Each
 * column is added only when information_schema shows it absent.
 */
function _debugbar_add_vitals_columns(): bool
{
    return _debugbar_add_missing_columns([
        'lcp_ms' => 'DECIMAL(10,1) NULL DEFAULT NULL',
        'inp_ms' => 'DECIMAL(10,1) NULL DEFAULT NULL',
        'cls' => 'DECIMAL(6,4) NULL DEFAULT NULL',
    ], 'vitals');
}

/**
 * Idempotently add the block cache-hit counters to an existing table.
 *
 * Block caching is the single largest win available on most XOOPS sites — a
 * page rendering nineteen uncached blocks pays nineteen block renders, each
 * with its own queries, on every view. Storing the split per request is what
 * lets Analytics rank pages by it instead of leaving the administrator to read
 * the Blocks panel one request at a time.
 */
function _debugbar_add_block_columns(): bool
{
    return _debugbar_add_missing_columns([
        'blocks_cached' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
        'blocks_uncached' => 'SMALLINT UNSIGNED NOT NULL DEFAULT 0',
    ], 'block counter');
}

/**
 * Add columns to debugbar_profiles that information_schema shows absent.
 *
 * `CREATE TABLE IF NOT EXISTS` never alters an existing table, so every schema
 * addition needs an ALTER for installations upgrading from an earlier version.
 * Existence is checked per column, which is what makes running this repeatedly
 * safe.
 *
 * @param array<string, string> $columns column name => column definition
 * @param string                $label   used only in the failure warning
 */
function _debugbar_add_missing_columns(array $columns, string $label): bool
{
    $db = $GLOBALS['xoopsDB'];
    $table = $db->prefix('debugbar_profiles');

    try {
        foreach ($columns as $name => $definition) {
            $result = $db->query(sprintf(
                'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
                $db->quote($table),
                $db->quote($name)
            ));
            if (! $db->isResultSet($result) || ! $result instanceof \mysqli_result) {
                return false;
            }
            $present = false !== $db->fetchRow($result);
            if (! $present) {
                $db->exec(sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $name, $definition));
            }
        }

        return true;
    } catch (\Throwable $e) {
        trigger_error('DebugBar ' . $label . ' column migration failed: ' . $e->getMessage(), E_USER_WARNING);

        return false;
    }
}

/**
 * Idempotently add the request_id index to an existing debugbar_profiles table.
 * updateVitals() looks a profile up by request_id on every RUM beacon, which is
 * once per page view; without this index that is a scan of the whole retained
 * table. CREATE TABLE IF NOT EXISTS never alters an existing table, so upgrades
 * need this ALTER. Added only when information_schema shows the index absent.
 */
function _debugbar_add_request_index(): bool
{
    $db = $GLOBALS['xoopsDB'];
    $table = $db->prefix('debugbar_profiles');

    try {
        $result = $db->query(sprintf(
            'SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s',
            $db->quote($table),
            $db->quote('idx_request')
        ));
        if (! $db->isResultSet($result) || ! $result instanceof \mysqli_result) {
            return false;
        }
        if (false === $db->fetchRow($result)) {
            $db->exec(sprintf('ALTER TABLE %s ADD INDEX idx_request (request_id)', $table));
        }

        return true;
    } catch (\Throwable $e) {
        trigger_error('DebugBar request index migration failed: ' . $e->getMessage(), E_USER_WARNING);

        return false;
    }
}

/**
 * Rename the legacy profile_button_enable preference to xdebug_button_enable
 * in place, preserving the stored value, so the button toggle keeps working
 * across the config-key rename (matches the main tree's vocabulary). Idempotent:
 * only acts when the old key still exists and the new one does not.
 */
function _debugbar_rename_button_config(): bool
{
    $db = $GLOBALS['xoopsDB'];
    // Narrowed for static analysis: xoops_getHandler() is documented as
    // returning XoopsObjectHandler, which does not declare getByDirname().
    /** @var \XoopsModuleHandler $moduleHandler */
    $moduleHandler = xoops_getHandler('module');
    $module = $moduleHandler->getByDirname('debugbar');
    if (! $module instanceof \XoopsModule) {
        return false;
    }
    $mid = (int) $module->getVar('mid');
    $table = $db->prefix('config');

    try {
        $result = $db->query(sprintf(
            "SELECT conf_name FROM %s WHERE conf_modid = %u AND conf_name IN ('profile_button_enable', 'xdebug_button_enable')",
            $table,
            $mid
        ));
        if (! $db->isResultSet($result) || ! $result instanceof \mysqli_result) {
            return false;
        }
        $present = [];
        while (false !== ($row = $db->fetchArray($result))) {
            $present[(string) $row['conf_name']] = true;
        }
        if (isset($present['profile_button_enable']) && ! isset($present['xdebug_button_enable'])) {
            $db->exec(sprintf(
                "UPDATE %s SET conf_name = 'xdebug_button_enable' WHERE conf_modid = %u AND conf_name = 'profile_button_enable'",
                $table,
                $mid
            ));
        }

        return true;
    } catch (\Throwable $e) {
        trigger_error('DebugBar button-config rename failed: ' . $e->getMessage(), E_USER_WARNING);

        return false;
    }
}

function _debugbar_create_profiles_table(): bool
{
    $db = $GLOBALS['xoopsDB'];
    $sql = 'CREATE TABLE IF NOT EXISTS ' . $db->prefix('debugbar_profiles') . ' (
        profile_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
        request_id CHAR(16) NOT NULL DEFAULT \'\', created INT UNSIGNED NOT NULL DEFAULT 0,
        url VARCHAR(500) NOT NULL DEFAULT \'\', url_hash CHAR(32) NOT NULL DEFAULT \'\',
        dirname VARCHAR(64) NOT NULL DEFAULT \'\', is_fragment TINYINT(1) NOT NULL DEFAULT 0,
        is_admin_side TINYINT(1) NOT NULL DEFAULT 0, total_ms DECIMAL(10,1) NOT NULL DEFAULT 0,
        boot_ms DECIMAL(10,1) NOT NULL DEFAULT 0, query_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        query_ms DECIMAL(10,1) NOT NULL DEFAULT 0, slowest_ms DECIMAL(10,1) NOT NULL DEFAULT 0,
        slowest_fp VARCHAR(255) NOT NULL DEFAULT \'\', n_plus_one SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        peak_mem_kb INT UNSIGNED NOT NULL DEFAULT 0, payload_bytes INT UNSIGNED NOT NULL DEFAULT 0,
        blocks_cached SMALLINT UNSIGNED NOT NULL DEFAULT 0, blocks_uncached SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        flags SMALLINT UNSIGNED NOT NULL DEFAULT 0,
        lcp_ms DECIMAL(10,1) NULL DEFAULT NULL, inp_ms DECIMAL(10,1) NULL DEFAULT NULL, cls DECIMAL(6,4) NULL DEFAULT NULL,
        PRIMARY KEY (profile_id), KEY idx_created (created),
        KEY idx_url_created (url_hash, created), KEY idx_dirname_created (dirname, created),
        KEY idx_request (request_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    try {
        return false !== $db->exec($sql);
    } catch (\Throwable $e) {
        trigger_error('DebugBar profiles table creation failed: ' . $e->getMessage(), E_USER_WARNING);

        return false;
    }
}

/**
 * Internal: copy vendor debugbar Resources to module assets directory.
 *
 * @return bool
 */
function _debugbar_copy_assets()
{
    // Source: vendor debugbar resources — check all possible vendor locations
    $vendorBases = [];
    if (defined('XOOPS_LIB_PATH')) {
        $vendorBases[] = XOOPS_LIB_PATH . '/vendor';
    }
    if (defined('XOOPS_PATH')) {
        $vendorBases[] = XOOPS_PATH . '/vendor';
    }
    $vendorBases[] = XOOPS_ROOT_PATH . '/xoops_lib/vendor';
    $vendorBases[] = XOOPS_ROOT_PATH . '/class/libraries/vendor';
    $vendorBases = array_unique($vendorBases);

    // Check multiple possible resource layouts (newest first, then legacy paths)
    $resourceSuffixes = [
        '/php-debugbar/php-debugbar/resources',
        '/php-debugbar/php-debugbar/src/DebugBar/Resources',
        '/maximebf/debugbar/src/DebugBar/Resources',
    ];
    $vendorPaths = [];
    foreach ($vendorBases as $vendorBase) {
        foreach ($resourceSuffixes as $suffix) {
            $vendorPaths[] = $vendorBase . $suffix;
        }
    }

    $srcDir = false;
    foreach ($vendorPaths as $path) {
        if (is_dir($path)) {
            $srcDir = $path;

            break;
        }
    }

    if ($srcDir === false) {
        $checkedDirs = [];
        foreach ($vendorPaths as $path) {
            $checkedDirs[] = basename(dirname($path, 4)) . '/…/' . basename($path);
        }
        trigger_error(
            'DebugBar installation: assets not found in vendor directories ('
            . implode(', ', $checkedDirs) . '); module JavaScript/CSS assets were not installed.',
            E_USER_WARNING
        );

        return false;
    }

    // Destination: modules/debugbar/assets/
    $destDir = XOOPS_ROOT_PATH . '/modules/debugbar/assets';
    if (! is_dir($destDir)) {
        if (! mkdir($destDir, 0755, true) && ! is_dir($destDir)) {
            throw new \RuntimeException(sprintf(_MD_DEBUGBAR_ERR_DIR_CREATE, basename($destDir)));
        }
    }

    // Copy the vendor baseline first. Composer may replace these files during
    // a dependency update, so the module-owned overlay is applied afterward.
    $vendorCopied = _debugbar_recursive_copy($srcDir, $destDir);

    $customDir = XOOPS_ROOT_PATH . '/modules/debugbar/assets-custom';
    $customCopied = true;
    if (is_dir($customDir)) {
        $customCopied = _debugbar_recursive_copy($customDir, $destDir);
    }

    $vendorPatched = _debugbar_patch_vendor_assets($destDir);

    return $vendorCopied && $customCopied && $vendorPatched;
}

/**
 * Apply small compatibility and security fixes to vendor files after each copy.
 *
 * These files are owned by php-debugbar and therefore are not duplicated in
 * assets-custom. Keeping the transformations here prevents a module update
 * from restoring known-bad vendor code over the corrected web assets.
 */
function _debugbar_patch_vendor_assets(string $destDir): bool
{
    $patches = [
        'openhandler.js' => [
            [
                "(function () {\n    const csscls = function (cls) {",
                "(function () {\n    if (typeof PhpDebugBar === 'undefined') {\n        return;\n    }\n\n    const csscls = function (cls) {",
            ],
            [
                "        handleFind(data) {\n            const self = this;",
                "        handleFind(data) {\n            if (!Array.isArray(data)) {\n                return;\n            }\n            const self = this;",
            ],
            [
                "                .catch((err) => {\n                    callback(null, err);\n                });",
                "                .catch((err) => {\n                    console.error('phpdebugbar openhandler', err);\n                    callback([], err);\n                });",
            ],
        ],
        'highlight.css' => [
            [
                "[data-theme='dark'] .phpdebugbar-hljs-meta [data-theme='dark'] .phpdebugbar-hljs-keyword,",
                "[data-theme='dark'] .phpdebugbar-hljs-meta .phpdebugbar-hljs-keyword,",
            ],
            [
                "[data-theme='dark'] .phpdebugbar-hljs-meta [data-theme='dark'] .phpdebugbar-hljs-string {",
                "[data-theme='dark'] .phpdebugbar-hljs-meta .phpdebugbar-hljs-string {",
            ],
        ],
        'vardumper.css' => [
            [
                ".phpdebugbar[data-theme='dark'] pre.sf-dump, pre.sf-dump .sf-dump-default {",
                ".phpdebugbar[data-theme='dark'] pre.sf-dump,\n.phpdebugbar[data-theme='dark'] pre.sf-dump .sf-dump-default {",
            ],
            [
                "    line-height: 1.2em;\n    font: 12px Menlo, Monaco, Consolas, monospace;",
                '    font: 12px/1.2 Menlo, Monaco, Consolas, monospace;',
            ],
        ],
        'vardumper.js' => [
            [
                "                if (v._vd) return (v._vd[2] || '') + ' {…}';",
                "                if (v._vd) return this.esc(v._vd[2] || '') + ' {…}';",
                "                if (vd) return (typeof vd[2] === 'string' ? this.esc(vd[2]) : '') + ' {…}';",
            ],
        ],
        'widgets/mails/widget.js' => [
            [
                "                        const popup = window.open('about:blank', 'Mail Preview', 'width=650,height=440,scrollbars=yes');\n                        const documentToWriteTo = popup.document;",
                "                        const popup = window.open('about:blank', 'Mail Preview', 'width=650,height=440,scrollbars=yes');\n                        if (!popup || !popup.document) {\n                            return;\n                        }\n                        const documentToWriteTo = popup.document;",
            ],
            [
                '                        documentToWriteTo.write(headersHTML + bodyHTML + htmlIframeHTML);',
                "                        documentToWriteTo.write(\n                            '<meta http-equiv=\"Content-Security-Policy\" content=\"default-src \\'none\\'; img-src data:; style-src \\'unsafe-inline\\';\">'\n                            + headersHTML + bodyHTML + htmlIframeHTML\n                        );",
            ],
        ],
        'widgets/http/widget.js' => [
            [
                [
                    '                            PhpDebugBar.Widgets.renderValueInto(valueTd, request.details[key]);',
                    '                            PhpDebugBar.Widgets.renderValueInto(valueTd, request.details[key], false, request.details_html);',
                ],
                '                            PhpDebugBar.Widgets.renderSafeValueInto(valueTd, request.details[key]);',
            ],
        ],
        'widgets/templates/widget.js' => [
            [
                "                if (tpl.html) {\n                    name.innerHTML = tpl.html;\n                } else {\n                    name.textContent = tpl.name;\n                }",
                "                name.textContent = String(tpl.name ?? tpl.html ?? '');",
            ],
            [
                [
                    '                            PhpDebugBar.Widgets.renderValueInto(valueTd, tpl.params[key]);',
                    '                            PhpDebugBar.Widgets.renderValueInto(valueTd, tpl.params[key], false, tpl.params_html);',
                ],
                '                            PhpDebugBar.Widgets.renderSafeValueInto(valueTd, tpl.params[key]);',
            ],
        ],
    ];

    $success = true;
    foreach ($patches as $relativePath => $replacements) {
        $path = $destDir . '/' . $relativePath;
        if (! is_file($path) || ! is_readable($path)) {
            trigger_error('DebugBar asset patch skipped unreadable file: ' . $relativePath, E_USER_WARNING);
            $success = false;

            continue;
        }

        $contents = file_get_contents($path);
        if (! is_string($contents)) {
            trigger_error('DebugBar asset patch could not read file: ' . $relativePath, E_USER_WARNING);
            $success = false;

            continue;
        }

        $patched = $contents;
        foreach ($replacements as $patch) {
            [$search, $replacement] = $patch;
            $patched = str_replace($search, $replacement, $patched, $matches);

            // Recognize our replacement and the upstream VarDumper fix in 3.8.1.
            $upstreamReplacement = $patch[2] ?? null;
            if ($matches > 0 || str_contains($patched, $replacement)
                || ($upstreamReplacement !== null && str_contains($patched, $upstreamReplacement))
            ) {
                continue;
            }

            trigger_error('DebugBar asset patch target not found in ' . $relativePath, E_USER_WARNING);
            $success = false;
        }

        if ($patched !== $contents && false === file_put_contents($path, $patched)) {
            trigger_error('DebugBar asset patch could not write file: ' . $relativePath, E_USER_WARNING);
            $success = false;
        }
    }

    return $success;
}

/**
 * Recursively copy a directory.
 *
 * @param string $src  source directory
 * @param string $dest destination directory
 * @return bool
 */
function _debugbar_recursive_copy($src, $dest)
{
    if (! is_dir($src)) {
        return false;
    }
    if (! is_dir($dest)) {
        if (! mkdir($dest, 0755, true) && ! is_dir($dest)) {
            throw new \RuntimeException(sprintf(_MD_DEBUGBAR_ERR_DIR_COPY, basename($dest)));
        }
    }

    $dir = opendir($src);
    if ($dir === false) {
        return false;
    }

    $success = true;
    while (false !== ($file = readdir($dir))) {
        if ($file === '.' || $file === '..') {
            continue;
        }
        $srcPath = $src . '/' . $file;
        $destPath = $dest . '/' . $file;
        if (is_dir($srcPath)) {
            if (! _debugbar_recursive_copy($srcPath, $destPath)) {
                $success = false;
            }
        } else {
            if (! copy($srcPath, $destPath)) {
                $success = false;
            }
        }
    }
    closedir($dir);

    return $success;
}
