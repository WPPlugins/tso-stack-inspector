<?php
/**
 * Admin asset registration for TSO Stack Inspector.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin assets version.
 *
 * @return string
 */
function tsosi_admin_assets_version() {
	return defined( 'TSOSI_VERSION' ) ? TSOSI_VERSION : '';
}

/**
 * Admin asset file version.
 *
 * @param string $relative_path Path relative to plugin root.
 * @return string
 */
function tsosi_admin_asset_file_version( $relative_path ) {
	$relative_path = ltrim( (string) $relative_path, '/' );
	if ( '' === $relative_path || ! defined( 'TSOSI_PATH' ) ) {
		return tsosi_admin_assets_version();
	}
	$path = TSOSI_PATH . $relative_path;
	return is_readable( $path ) ? (string) filemtime( $path ) : tsosi_admin_assets_version();
}

/**
 * Enqueue admin assets on plugin screen.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function tsosi_admin_enqueue_assets( $hook_suffix ) {
	if ( 'tso-plugins_page_tso-stack-inspector' !== $hook_suffix ) {
		return;
	}

	$base = defined( 'TSOSI_URL' ) ? trailingslashit( TSOSI_URL ) : '';

	wp_enqueue_style(
		'tso-stack-inspector-admin',
		$base . 'assets/css/admin.css',
		array(),
		tsosi_admin_asset_file_version( 'assets/css/admin.css' )
	);

	wp_enqueue_style(
		'tso-stack-inspector-report',
		$base . 'assets/css/report.css',
		array(),
		tsosi_admin_asset_file_version( 'assets/css/report.css' )
	);

	// Applied in <head>, before first paint, so switching tabs never flashes the day theme.
	wp_register_script( 'tso-stack-inspector-theme-boot', false, array(), tsosi_admin_assets_version(), false );
	wp_enqueue_script( 'tso-stack-inspector-theme-boot' );
	wp_add_inline_script( 'tso-stack-inspector-theme-boot', tsosi_get_theme_boot_script() );

	wp_enqueue_script(
		'tso-stack-inspector-admin',
		$base . 'assets/js/admin.js',
		array(),
		tsosi_admin_asset_file_version( 'assets/js/admin.js' ),
		true
	);

	wp_localize_script(
		'tso-stack-inspector-admin',
		'tsosiAdminConfig',
		tsosi_admin_get_js_config()
	);
}
add_action( 'admin_enqueue_scripts', 'tsosi_admin_enqueue_assets' );

/**
 * Config passed to admin.js.
 *
 * @return array<string,mixed>
 */
function tsosi_admin_get_js_config() {
	$lang     = tsosi_get_ui_lang();
	$base     = defined( 'TSOSI_URL' ) ? trailingslashit( TSOSI_URL ) : '';
	$settings = tsosi_get_scan_settings();
	$cache    = tsosi_scan_get_cache_status();

	return array(
		'ajaxUrl'            => admin_url( 'admin-ajax.php' ),
		'themeI18n'          => tsosi_theme_i18n(),
		'nonce'              => wp_create_nonce( TSOSI_NONCE_AJAX ),
		'lang'               => $lang,
		'indexReady'         => ! empty( $cache['ready'] ),
		'indexStorageReady'  => tsosi_scan_content_cache_storage_ready(),
		'ignoreTokens'       => array_values( (array) ( $settings['ignore_tokens'] ?? array() ) ),
		'csvHeaders'         => tsosi_reports_csv_headers(),
		'csvHeadersOrphans'  => tsosi_reports_orphans_csv_headers(),
		'csvHeadersInactive' => tsosi_reports_inactive_csv_headers(),
		'csvTypeLabels'      => array(
			'shortcode' => __( 'Shortcode', 'tso-stack-inspector' ),
			'block'     => __( 'Block', 'tso-stack-inspector' ),
		),
		'reportCssUrl'       => $base . 'assets/css/report.css',
		'reportCssVer'       => tsosi_admin_asset_file_version( 'assets/css/report.css' ),
		'siteName'           => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
		'i18n'               => array(
			'scanning'               => __( 'Scanning…', 'tso-stack-inspector' ),
			'scanCached'             => __( 'Using cached site index (content unchanged).', 'tso-stack-inspector' ),
			'scanError'              => __( 'Scan failed.', 'tso-stack-inspector' ),
			'noResults'              => __( 'No usage found.', 'tso-stack-inspector' ),
			'startScan'              => __( 'Start scan', 'tso-stack-inspector' ),
			'progress'               => __( 'Progress', 'tso-stack-inspector' ),
			/* translators: 1: number of items scanned, 2: number of signatures searched, 3: number of matches. */
			'scanSummary'            => __( 'Scanned %1$s posts/widgets/options. Needles: %2$s. Matches: %3$s.', 'tso-stack-inspector' ),
			'needlesEmpty'           => __( 'No shortcodes, blocks, or meta/option prefixes were detected for this plugin. Try the Shortcode or Block tab.', 'tso-stack-inspector' ),
			/* translators: 1: number of additional signatures not listed. */
			'moreCount'              => __( '+%1$s more (see "Discovered signatures" above)', 'tso-stack-inspector' ),
			'exportCsv'              => __( 'Export CSV', 'tso-stack-inspector' ),
			'exportPdf'              => __( 'Print / PDF', 'tso-stack-inspector' ),
			'exportPdfBlocked'       => __( 'Allow pop-ups for this site to open the print report.', 'tso-stack-inspector' ),
			'refreshFail'            => __( 'Could not refresh signatures.', 'tso-stack-inspector' ),
			'reportTitle'            => __( 'Stack Inspector report', 'tso-stack-inspector' ),
			'editLabel'              => __( 'Edit', 'tso-stack-inspector' ),
			/* translators: 1: number of rows shown, 2: total number of rows. */
			'filterCount'            => __( 'Showing %1$s of %2$s', 'tso-stack-inspector' ),
			'scanCancelled'          => __( 'Scan cancelled.', 'tso-stack-inspector' ),
			'backgroundScan'         => __( 'Background scan', 'tso-stack-inspector' ),
			'themeShortcodes'        => __( 'Shortcodes', 'tso-stack-inspector' ),
			'themeBlocks'            => __( 'Blocks', 'tso-stack-inspector' ),
			'themeMeta'              => __( 'Meta prefixes', 'tso-stack-inspector' ),
			'themeOption'            => __( 'Option prefixes', 'tso-stack-inspector' ),
			'historyDeleteConfirm'   => __( 'Delete this scan from history?', 'tso-stack-inspector' ),
			'historyClearConfirm'    => __( 'Clear all scan history? This cannot be undone.', 'tso-stack-inspector' ),
			'langLeaveConfirm'       => __( 'A scan is running. Changing the language reloads the page and its progress on screen will be lost. Continue?', 'tso-stack-inspector' ),
			'compareShared'          => __( 'Shared', 'tso-stack-inspector' ),
			/* translators: %s: plugin name. */
			'compareOnlyA'           => __( 'Only in %s', 'tso-stack-inspector' ),
			/* translators: %s: plugin name. */
			'compareOnlyB'           => __( 'Only in %s', 'tso-stack-inspector' ),
			'compareColType'         => __( 'Type', 'tso-stack-inspector' ),
			'compareFieldShortcodes' => __( 'Shortcodes', 'tso-stack-inspector' ),
			'compareFieldBlocks'     => __( 'Blocks', 'tso-stack-inspector' ),
			'compareFieldMeta'       => __( 'Meta prefixes', 'tso-stack-inspector' ),
			'compareFieldOptions'    => __( 'Option prefixes', 'tso-stack-inspector' ),
			'riskSafe'               => __( 'Safe', 'tso-stack-inspector' ),
			'riskReview'             => __( 'Review', 'tso-stack-inspector' ),
			'riskDanger'             => __( 'Risk', 'tso-stack-inspector' ),
			'riskUnknown'            => __( 'Not checked', 'tso-stack-inspector' ),
			'confidenceLabel'        => __( 'Confidence', 'tso-stack-inspector' ),
			'confidenceHigh'         => __( 'High', 'tso-stack-inspector' ),
			'confidenceMedium'       => __( 'Medium', 'tso-stack-inspector' ),
			'confidenceLow'          => __( 'Low', 'tso-stack-inspector' ),
			'kindInferred'           => __( 'Indirect hint', 'tso-stack-inspector' ),
			'kindUnverified'         => __( 'Not verified', 'tso-stack-inspector' ),
			'auditRunning'           => __( 'Auditing inactive plugins…', 'tso-stack-inspector' ),
			'auditDone'              => __( 'Audit complete.', 'tso-stack-inspector' ),
			'auditEmpty'             => __( 'No inactive plugins found.', 'tso-stack-inspector' ),
			'auditCapped'            => __( '(Only the first 60 inactive plugins were audited; some were not checked.)', 'tso-stack-inspector' ),
			'auditColPlugin'         => __( 'Plugin', 'tso-stack-inspector' ),
			'auditColMatches'        => __( 'Matches', 'tso-stack-inspector' ),
			'auditColRisk'           => __( 'Risk', 'tso-stack-inspector' ),
			'auditColAction'         => __( 'Action', 'tso-stack-inspector' ),
			'auditOpenScan'          => __( 'Open scan', 'tso-stack-inspector' ),
			'cleanerCta'             => __( 'Clean leftovers in Options Cleaner', 'tso-stack-inspector' ),
			'usageDetails'           => __( 'Details', 'tso-stack-inspector' ),
			'cleanerAfter'           => __( 'Options Cleaner is for after uninstalling: deactivate and uninstall the plugin first, then clean its leftovers.', 'tso-stack-inspector' ),
			'cleanerMissing'         => __( 'Install/activate TSO Options & Tables Cleaner to remove leftover options and tables after uninstall.', 'tso-stack-inspector' ),
			'filterContentOnly'      => __( 'Show content matches only', 'tso-stack-inspector' ),
			'filterDataOnly'         => __( 'Show data matches only', 'tso-stack-inspector' ),
			'replacePreviewing'      => __( 'Previewing…', 'tso-stack-inspector' ),
			/* translators: %d: number of posts. */
			'replacePreviewCount'    => __( '%d post(s) would change.', 'tso-stack-inspector' ),
			'replaceCapped'          => __( '(List capped; refine your search if needed.)', 'tso-stack-inspector' ),
			'replaceNone'            => __( 'No matching content found.', 'tso-stack-inspector' ),
			'replaceConfirm'         => __( 'Apply replacement to the listed posts? Keep a backup. This edits post content permanently.', 'tso-stack-inspector' ),
			'replaceApplying'        => __( 'Applying…', 'tso-stack-inspector' ),
			'replaceDone'            => __( 'Replacement finished.', 'tso-stack-inspector' ),
			/* translators: 1: number of posts updated, 2: number skipped, 3: number of errors. */
			'replaceBatch'           => __( 'Updated %1$s (skipped %2$s, errors %3$s). Continuing…', 'tso-stack-inspector' ),
			'replaceColTitle'        => __( 'Title', 'tso-stack-inspector' ),
			'replaceColType'         => __( 'Type', 'tso-stack-inspector' ),
			'replaceBackupSaved'     => __( 'Backup saved for undo.', 'tso-stack-inspector' ),
			/* translators: %d: number of posts updated. */
			'replaceUpdatedTotal'    => __( 'Updated %d.', 'tso-stack-inspector' ),
			'replaceUndoConfirm'     => __( 'Restore previous content from this backup?', 'tso-stack-inspector' ),
			/* translators: %d: number of posts restored. */
			'replaceUndoDone'        => __( 'Restored %d post(s).', 'tso-stack-inspector' ),
			'orphansRunning'         => __( 'Searching for orphans…', 'tso-stack-inspector' ),
			/* translators: 1: number of orphan shortcodes, 2: number of orphan blocks. */
			'orphansDone'            => __( 'Found %1$s orphan shortcodes, %2$s orphan blocks.', 'tso-stack-inspector' ),
			'orphansShortcodes'      => __( 'Orphan shortcodes', 'tso-stack-inspector' ),
			'orphansBlocks'          => __( 'Orphan blocks', 'tso-stack-inspector' ),
			'orphansSamples'         => __( 'Samples', 'tso-stack-inspector' ),
			'diffPickTwo'            => __( 'Pick two different history entries.', 'tso-stack-inspector' ),
			'diffAdded'              => __( 'Added in A (not in B)', 'tso-stack-inspector' ),
			'diffRemoved'            => __( 'Removed (in B, not in A)', 'tso-stack-inspector' ),
			/* translators: 1: total number of rows. */
			'diffCapped'             => __( '(Showing the first 100 of %1$s.)', 'tso-stack-inspector' ),
			'diffAddedRows'          => __( 'New matches in scan A', 'tso-stack-inspector' ),
			'diffRemovedRows'        => __( 'Matches only in scan B', 'tso-stack-inspector' ),
			'diffColLocation'        => __( 'Location', 'tso-stack-inspector' ),
			'diffColType'            => __( 'Type', 'tso-stack-inspector' ),
			'diffColMatch'           => __( 'Match', 'tso-stack-inspector' ),
			'copyTag'                => __( 'Copy', 'tso-stack-inspector' ),
			'copied'                 => __( 'Copied', 'tso-stack-inspector' ),
			'replaceTag'             => _x( 'Replace', 'Button label on a shortcode or block entry', 'tso-stack-inspector' ),
			/* translators: %s: progress number; the final % is a literal percent sign. */
			'indexBuilding'          => __( 'Preparing site index… %s%', 'tso-stack-inspector' ),
			/* translators: %s: progress number; the final % is a literal percent sign. */
			'profilesBuilding'       => __( 'Preparing plugin signatures… %s%', 'tso-stack-inspector' ),
			'profilesReady'          => __( 'Plugin signatures are ready. Reload the page to see them in the lists.', 'tso-stack-inspector' ),
			'profilesFail'           => __( 'Could not prepare plugin signatures. Try "Refresh signatures".', 'tso-stack-inspector' ),
			'indexReadyLabel'        => __( 'Site index cached', 'tso-stack-inspector' ),
			'checklistTitle'         => __( 'Before you uninstall', 'tso-stack-inspector' ),
			'checklist1'             => __( 'Replace or remove remaining shortcodes and blocks in content.', 'tso-stack-inspector' ),
			'checklist2'             => __( 'Check widgets, menus, and reusable blocks.', 'tso-stack-inspector' ),
			'checklist3'             => __( 'Deactivate the plugin and smoke-test the front end.', 'tso-stack-inspector' ),
			'checklist4'             => __( 'Uninstall only after the site still looks correct.', 'tso-stack-inspector' ),
		),
		'cleanerAvailable'   => tsosi_options_cleaner_is_available(),
	);
}

/**
 * Approximate latitude/longitude for sunrise/sunset, from the site timezone.
 *
 * @return array{lat: float, lng: float}
 */
function tsosi_theme_coords() {
	$tz  = function_exists( 'wp_timezone_string' ) ? (string) wp_timezone_string() : (string) get_option( 'timezone_string', '' );
	$map = array(
		'Europe/Madrid'                  => array( 40.42, -3.70 ),
		'Europe/Andorra'                 => array( 42.51, 1.52 ),
		'Atlantic/Canary'                => array( 28.29, -16.63 ),
		'Europe/London'                  => array( 51.51, -0.13 ),
		'Europe/Paris'                   => array( 48.86, 2.35 ),
		'Europe/Berlin'                  => array( 52.52, 13.41 ),
		'Europe/Rome'                    => array( 41.90, 12.50 ),
		'Europe/Lisbon'                  => array( 38.72, -9.14 ),
		'America/Mexico_City'            => array( 19.43, -99.13 ),
		'America/New_York'               => array( 40.71, -74.01 ),
		'America/Los_Angeles'            => array( 34.05, -118.24 ),
		'America/Argentina/Buenos_Aires' => array( -34.60, -58.38 ),
		'America/Bogota'                 => array( 4.71, -74.07 ),
		'America/Santiago'               => array( -33.45, -70.67 ),
		'UTC'                            => array( 0.0, 0.0 ),
	);
	if ( isset( $map[ $tz ] ) ) {
		return array(
			'lat' => (float) $map[ $tz ][0],
			'lng' => (float) $map[ $tz ][1],
		);
	}
	return array(
		'lat' => 41.39,
		'lng' => 2.17,
	);
}

/**
 * Theme toggle labels for admin.js.
 *
 * @return array<string,string>
 */
function tsosi_theme_i18n() {
	return array(
		'themeDay'      => __( 'Day mode', 'tso-stack-inspector' ),
		'themeNight'    => __( 'Night mode', 'tso-stack-inspector' ),
		'themeAuto'     => __( 'Auto mode', 'tso-stack-inspector' ),
		'themeAutoHint' => __( 'Follows sunrise and sunset', 'tso-stack-inspector' ),
	);
}

/**
 * Boot script: resolves auto/day/night from localStorage + local sunrise/sunset and tags <html>
 * before the page paints. Also exposes window.tsosiThemeBoot for admin.js.
 *
 * @return string
 */
function tsosi_get_theme_boot_script() {
	$js = <<<'JS'
(function () {
	var KEY = 'tsosi_ui_theme';
	var C = __TSOSI_COORDS__;
	var RAD = Math.PI / 180, DAY_MS = 86400000, J1970 = 2440588, J2000 = 2451545, E = RAD * 23.4397;
	function readPref() {
		var v = '';
		try { v = window.localStorage.getItem(KEY) || ''; } catch (e) { v = ''; }
		return (v === 'day' || v === 'night' || v === 'auto') ? v : 'auto';
	}
	function sunTimes(date, lat, lng) {
		try {
			var lw = RAD * -lng, phi = RAD * lat;
			var d = date.valueOf() / DAY_MS - 0.5 + J1970 - J2000;
			var n = Math.round(d - 0.0009 - lw / (2 * Math.PI));
			var ds = 0.0009 + lw / (2 * Math.PI) + n;
			var M = RAD * (357.5291 + 0.98560028 * ds);
			var Cc = RAD * (1.9148 * Math.sin(M) + 0.02 * Math.sin(2 * M) + 0.0003 * Math.sin(3 * M));
			var L = M + Cc + RAD * 102.9372 + Math.PI;
			var dec = Math.asin(Math.sin(E) * Math.sin(L));
			var w = Math.acos((Math.sin(-0.833 * RAD) - Math.sin(phi) * Math.sin(dec)) / (Math.cos(phi) * Math.cos(dec)));
			var a = 0.0009 + (w + lw) / (2 * Math.PI) + n;
			var jset = J2000 + a + 0.0053 * Math.sin(M) - 0.0069 * Math.sin(2 * L);
			var jnoon = J2000 + ds + 0.0053 * Math.sin(M) - 0.0069 * Math.sin(2 * L);
			var f = function (j) { return new Date((j + 0.5 - J1970) * DAY_MS); };
			var rise = f(jnoon - (jset - jnoon)), set = f(jset);
			return (isNaN(rise.getTime()) || isNaN(set.getTime())) ? null : { rise: rise, set: set };
		} catch (e2) { return null; }
	}
	function solar() {
		var now = new Date();
		var t = sunTimes(now, parseFloat(C.lat), parseFloat(C.lng));
		if (!t) { var h = now.getHours(); return (h >= 7 && h < 20) ? 'day' : 'night'; }
		return (now >= t.rise && now < t.set) ? 'day' : 'night';
	}
	function resolve(pref) { return pref === 'auto' ? solar() : pref; }
	window.tsosiThemeBoot = { key: KEY, readPref: readPref, resolve: resolve, solar: solar };
	var pref = readPref();
	document.documentElement.setAttribute('data-tsosi-theme', resolve(pref));
	document.documentElement.setAttribute('data-tsosi-theme-pref', pref);
})();
JS;
	return str_replace( '__TSOSI_COORDS__', wp_json_encode( tsosi_theme_coords() ), $js );
}
