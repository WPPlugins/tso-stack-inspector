<?php
/**
 * UI language helpers for TSO Stack Inspector.
 *
 * Every visible text goes through gettext with the text domain
 * `tso-stack-inspector`, so any language published on translate.wordpress.org
 * (language packs) works without changes. Catalan and Spanish are also bundled
 * as a convenience.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize a locale code (letters, digits, underscore, hyphen, @) or return ''.
 *
 * Legacy two-letter pins saved by earlier versions (en, es, ca) map to a full locale.
 *
 * @param mixed $value Raw locale.
 * @return string
 */
function tsosi_normalize_ui_locale( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '';
	}
	$legacy = array(
		'en' => 'en_US',
		'es' => 'es_ES',
		'ca' => 'ca',
	);
	$lower  = strtolower( $value );
	if ( isset( $legacy[ $lower ] ) ) {
		return $legacy[ $lower ];
	}
	$value = str_replace( '-', '_', $value );
	if ( ! preg_match( '/^[A-Za-z]{2,3}(_[A-Za-z0-9]{2,8}){0,2}(@[A-Za-z0-9]+)?$/', $value ) ) {
		return '';
	}
	return $value;
}

/**
 * Locales the user can pick in the interface language selector.
 *
 * English, the bundled languages and every language installed on this site
 * (WordPress downloads the language pack of this plugin for each of them).
 * Labels use the native name WordPress already knows, with no remote request.
 *
 * @return array<string,string> Locale => label.
 */
function tsosi_get_selectable_ui_locales() {
	$locales = array(
		'en_US' => 'English',
		'es_ES' => 'Español',
		'ca'    => 'Català',
	);

	$names = get_site_transient( 'available_translations' );
	$names = is_array( $names ) ? $names : array();

	$installed = function_exists( 'get_available_languages' ) ? get_available_languages() : array();
	foreach ( (array) $installed as $locale ) {
		$locale = tsosi_normalize_ui_locale( $locale );
		if ( '' === $locale || isset( $locales[ $locale ] ) ) {
			continue;
		}
		$label = $locale;
		if ( isset( $names[ $locale ]['native_name'] ) && is_string( $names[ $locale ]['native_name'] ) ) {
			$label = $names[ $locale ]['native_name'];
		}
		$locales[ $locale ] = $label;
	}

	$current = tsosi_get_ui_lang_pin();
	if ( '' !== $current && ! isset( $locales[ $current ] ) ) {
		$locales[ $current ] = $current;
	}

	return $locales;
}

/**
 * Whether a locale is English (the source language, no catalog needed).
 *
 * @param string $locale Locale such as en_US or ca.
 * @return bool
 */
function tsosi_is_english_locale( $locale ) {
	$locale = (string) $locale;
	return '' === $locale || 0 === strpos( strtolower( $locale ), 'en' );
}

/**
 * The language this user follows when they have not pinned one: their own
 * WordPress profile language (site language for CLI or logged-out contexts).
 *
 * @return string Locale such as ca, es_ES or fr_FR.
 */
function tsosi_resolve_auto_ui_lang() {
	$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : '';
	if ( '' === $locale ) {
		$locale = get_locale();
	}
	return '' === (string) $locale ? 'en_US' : (string) $locale;
}

/**
 * The user's explicitly pinned UI language, if any (ignores auto-detection).
 *
 * @return string Locale, or '' when the user has no pin (following "Automatic").
 */
function tsosi_get_ui_lang_pin() {
	$uid  = get_current_user_id();
	$lang = $uid ? get_user_meta( $uid, TSOSI_USER_META_UI_LANG, true ) : '';
	return tsosi_normalize_ui_locale( $lang );
}

/**
 * Current admin UI locale for the logged-in user: their explicit pin if they
 * set one, otherwise their WordPress language (see tsosi_resolve_auto_ui_lang()).
 *
 * @return string Locale such as ca, es_ES or fr_FR.
 */
function tsosi_get_ui_lang() {
	$pin = tsosi_get_ui_lang_pin();
	if ( '' !== $pin ) {
		return $pin;
	}
	return tsosi_resolve_auto_ui_lang();
}

/**
 * Persist UI language preference.
 *
 * @param string $lang A locale to pin it, or 'auto' to follow the user's WordPress language.
 * @return void
 */
function tsosi_set_ui_lang( $lang ) {
	$uid = get_current_user_id();
	if ( ! $uid ) {
		return;
	}
	if ( 'auto' === strtolower( (string) $lang ) ) {
		delete_user_meta( $uid, TSOSI_USER_META_UI_LANG );
		return;
	}
	$locale = tsosi_normalize_ui_locale( $lang );
	if ( '' === $locale || ! isset( tsosi_get_selectable_ui_locales()[ $locale ] ) ) {
		return;
	}
	update_user_meta( $uid, TSOSI_USER_META_UI_LANG, $locale );
}

/**
 * Stack Inspector screen or one of its AJAX actions.
 *
 * Only these requests use the language chosen in the plugin. Everywhere else
 * (menu, Plugins list, the shared TSO Plugins page) follows WordPress.
 *
 * @return bool
 */
function tsosi_is_own_ui_request() {
	if ( ! is_admin() ) {
		return false;
	}
	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		$action = function_exists( 'tsosi_get_request_action_key' ) ? tsosi_get_request_action_key() : '';
		return '' !== $action && 0 === strpos( $action, 'tsosi_' );
	}
	$page = function_exists( 'tsosi_get_admin_query_arg' ) ? sanitize_key( tsosi_get_admin_query_arg( 'page' ) ) : '';
	return 'tso-stack-inspector' === $page;
}

/**
 * Locale forced for the rest of this request (null = none).
 *
 * Used by WP-Cron work started from this plugin's screen (background scans): it
 * runs outside the admin request, so it would otherwise use the site language
 * and store text in a language other than the one the user sees.
 *
 * @param string|null|false $set Locale to force, null to clear, false to only read.
 * @return string|null
 */
function tsosi_forced_ui_locale( $set = false ) {
	static $forced = null;
	if ( false !== $set ) {
		$forced = null === $set ? null : tsosi_normalize_ui_locale( $set );
	}
	return $forced;
}

/**
 * Run the plugin in a given language (or back to the default) and reload its catalog.
 *
 * @param string|null $locale Locale to use, or null to restore the default.
 * @return void
 */
function tsosi_switch_ui_locale( $locale ) {
	tsosi_forced_ui_locale( null === $locale ? null : (string) $locale );
	tsosi_load_textdomain();
}

/**
 * Locale whose catalog to load for this request.
 *
 * Empty means English (source strings, no catalog). On the plugin screen with
 * no saved choice, and everywhere else, the WordPress language is used, so any
 * language pack of translate.wordpress.org applies.
 *
 * @return string Locale such as ca, es_ES or fr_FR, or '' for English.
 */
function tsosi_current_catalog_locale() {
	$forced = tsosi_forced_ui_locale();
	if ( null !== $forced ) {
		return tsosi_is_english_locale( $forced ) ? '' : $forced;
	}
	if ( tsosi_is_own_ui_request() ) {
		$locale = tsosi_get_ui_lang();
	} else {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	}
	$locale = tsosi_normalize_ui_locale( $locale );
	return tsosi_is_english_locale( $locale ) ? '' : $locale;
}

/**
 * Keep WordPress from loading a catalog on its own for this plugin.
 *
 * Before init, just-in-time loading would use the site language and, since
 * WordPress 6.7, also log a "called incorrectly" notice. After init this plugin
 * loads the catalog itself (see tsosi_load_textdomain()), so WordPress must not
 * replace it with another one; English stays on the source strings.
 *
 * @param bool   $override Whether to override the loading (false by default).
 * @param string $domain   Text domain.
 * @return bool
 */
function tsosi_block_textdomain_loading( $override, $domain ) {
	if ( 'tso-stack-inspector' !== $domain ) {
		return $override;
	}
	if ( ! did_action( 'init' ) ) {
		return true;
	}
	$locale = tsosi_current_catalog_locale();
	if ( '' === $locale ) {
		return true;
	}
	$site_locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
	return tsosi_normalize_ui_locale( $site_locale ) === $locale ? $override : true;
}

/**
 * Load one catalog: a bundled file first, then the WordPress.org language pack.
 *
 * @param string $locale Locale (ca, es_ES, fr_FR, ...).
 * @return bool
 */
function tsosi_load_mo_for_locale( $locale ) {
	$domain = 'tso-stack-inspector';
	$locale = (string) $locale;
	if ( tsosi_is_english_locale( $locale ) ) {
		return false;
	}

	$candidates = array( $locale );
	if ( false !== strpos( $locale, '_' ) ) {
		$candidates[] = substr( $locale, 0, strpos( $locale, '_' ) );
	}
	if ( 0 === strpos( $locale, 'es' ) ) {
		$candidates[] = 'es_ES';
	}
	if ( 0 === strpos( $locale, 'ca' ) ) {
		$candidates[] = 'ca';
	}

	$bases = array();
	if ( defined( 'TSOSI_PATH' ) ) {
		$bases[] = TSOSI_PATH . 'languages/' . $domain . '-';
	}
	if ( defined( 'WP_LANG_DIR' ) ) {
		$bases[] = WP_LANG_DIR . '/plugins/' . $domain . '-';
	}

	foreach ( array_unique( array_filter( $candidates ) ) as $candidate ) {
		foreach ( $bases as $base ) {
			$mofile = $base . $candidate . '.mo';
			if ( ! is_readable( $mofile ) ) {
				continue;
			}
			// WordPress 6.5+ keeps each catalog under the locale given here, and
			// __() reads the active WordPress locale. Passing "ca" while the
			// user is es_ES stores Catalan where nothing looks, so the screen
			// stays English. The file still chooses the language.
			$lookup = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
			if ( ! is_string( $lookup ) || '' === $lookup ) {
				$lookup = 'en_US';
			}
			if ( isset( $GLOBALS['wp_version'] ) && version_compare( (string) $GLOBALS['wp_version'], '6.5', '>=' ) ) {
				$loaded = load_textdomain( $domain, $mofile, $lookup );
			} else {
				$loaded = load_textdomain( $domain, $mofile );
			}
			if ( $loaded ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Site language from Settings > General (WPLANG), or '' when that language is English.
 *
 * An empty WPLANG value means en_US.
 *
 * @return string Locale such as ca, es_ES or fr_FR, or '' for English.
 */
function tsosi_get_site_catalog_locale() {
	$locale = get_option( 'WPLANG' );
	$locale = is_string( $locale ) ? $locale : '';
	if ( '' === $locale ) {
		$locale = 'en_US';
	}
	$locale = tsosi_normalize_ui_locale( $locale );
	return tsosi_is_english_locale( $locale ) ? '' : $locale;
}

/**
 * Load the catalog for this request.
 *
 * Unloads first so a catalog WordPress already loaded (the site language) cannot
 * stay merged on top of the language the user chose. Uses load_textdomain() only,
 * never load_plugin_textdomain(). English source strings need no file.
 *
 * @param bool $force Reload even when this locale was already loaded.
 * @return void
 */
function tsosi_load_textdomain( $force = false ) {
	static $loaded_locale = null;

	$locale = tsosi_current_catalog_locale();
	if ( ! $force && $loaded_locale === $locale ) {
		return;
	}

	remove_filter( 'override_load_textdomain', 'tsosi_block_textdomain_loading', 10 );
	unload_textdomain( 'tso-stack-inspector' );
	if ( '' !== $locale ) {
		tsosi_load_mo_for_locale( $locale );
	}
	$loaded_locale = $locale;
	add_filter( 'override_load_textdomain', 'tsosi_block_textdomain_loading', 10, 2 );
}
add_action( 'init', 'tsosi_load_textdomain', 0 );
add_filter( 'override_load_textdomain', 'tsosi_block_textdomain_loading', 10, 2 );

/**
 * Map every known translation of this plugin back to its source string.
 *
 * Scan results saved in the history keep the text in the language that was active
 * when they were made. This map lets them be shown in the current language.
 *
 * @return array<string,array{0:string,1:string}> Translated text => array( source, context ).
 */
function tsosi_i18n_reverse_map() {
	static $map = null;
	if ( null !== $map ) {
		return $map;
	}
	$map = array();
	if ( ! class_exists( 'WP_Translation_File' ) ) {
		return $map;
	}
	$files = array();
	if ( defined( 'TSOSI_PATH' ) ) {
		$files = array_merge( $files, (array) glob( TSOSI_PATH . 'languages/tso-stack-inspector-*.mo' ) );
	}
	if ( defined( 'WP_LANG_DIR' ) ) {
		$files = array_merge( $files, (array) glob( WP_LANG_DIR . '/plugins/tso-stack-inspector-*.mo' ) );
	}
	foreach ( $files as $file ) {
		$catalog = WP_Translation_File::create( (string) $file );
		if ( ! $catalog ) {
			continue;
		}
		foreach ( $catalog->entries() as $msgid => $translation ) {
			// entries() returns strings (plural forms joined by NUL) in WP 6.5+, arrays in older builds.
			$translation = is_array( $translation ) ? (string) reset( $translation ) : (string) strtok( (string) $translation, "\0" );
			$msgid       = (string) $msgid;
			if ( '' === $translation || false !== strpos( $msgid, "\0" ) ) {
				continue;
			}
			$sep     = strpos( $msgid, "\4" );
			$context = false === $sep ? '' : substr( $msgid, 0, $sep );
			$source  = false === $sep ? $msgid : substr( $msgid, $sep + 1 );
			if ( $translation !== $source && ! isset( $map[ $translation ] ) ) {
				$map[ $translation ] = array( $source, $context );
			}
		}
	}
	return $map;
}

/**
 * Show a stored text (saved in any language of this plugin) in the current language.
 *
 * @param string $text Stored text.
 * @return string
 */
function tsosi_i18n_relocalize_text( $text ) {
	$text = (string) $text;
	if ( '' === $text ) {
		return $text;
	}
	$translations = get_translations_for_domain( 'tso-stack-inspector' );
	$map          = tsosi_i18n_reverse_map();

	if ( isset( $map[ $text ] ) ) {
		return $translations->translate( $map[ $text ][0], $map[ $text ][1] );
	}
	// Text with a label and a detail after a colon, such as a custom field name.
	$sep = strpos( $text, ': ' );
	if ( false !== $sep ) {
		$head = substr( $text, 0, $sep );
		$new  = isset( $map[ $head ] ) ? $translations->translate( $map[ $head ][0], $map[ $head ][1] ) : $translations->translate( $head );
		if ( $new !== $head ) {
			return $new . substr( $text, $sep );
		}
	}
	// Texts built from a format with one placeholder, such as a theme name followed by a word.
	foreach ( $map as $translated => $info ) {
		if ( 1 !== substr_count( $translated, '%s' ) ) {
			continue;
		}
		$regex = '/^' . str_replace( '%s', '(.+)', preg_quote( $translated, '/' ) ) . '$/u';
		$regex = str_replace( preg_quote( '%s', '/' ), '(.+)', $regex );
		if ( preg_match( $regex, $text, $m ) ) {
			return str_replace( '%s', $m[1], $translations->translate( $info[0], $info[1] ) );
		}
	}
	// Source (English) text stored by an English session.
	return $translations->translate( $text );
}

/**
 * Re-localize the labels stored in scan result rows.
 *
 * @param array<int,mixed> $rows Result rows.
 * @return array<int,mixed>
 */
function tsosi_i18n_relocalize_rows( $rows ) {
	foreach ( $rows as $i => $row ) {
		if ( is_array( $row ) && isset( $row['context'] ) && is_string( $row['context'] ) ) {
			$rows[ $i ]['context'] = tsosi_i18n_relocalize_text( $row['context'] );
		}
	}
	return $rows;
}
