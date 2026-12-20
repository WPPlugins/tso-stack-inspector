<?php
/**
 * Donate link and localized Plugins screen text (WP site locale).
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ko-fi donation URL.
 *
 * @return string
 */
function tsosi_get_kofi_donate_url() {
	return 'https://ko-fi.com/deadko_cat';
}

/**
 * English source description shown on the Plugins screen.
 *
 * The same English sentence is also used on the plugin screen, so the catalogs
 * already contain it. The Plugins list translates it for the site language.
 *
 * @return string
 */
function tsosi_plugin_list_description_source() {
	return 'Find where plugin shortcodes, blocks, and metadata are used before you deactivate or uninstall.';
}

/**
 * Whether this request is the Plugins list (site or network).
 *
 * @return bool
 */
function tsosi_is_plugins_list_screen() {
	if ( ! is_admin() ) {
		return false;
	}
	global $pagenow;
	return isset( $pagenow ) && 'plugins.php' === $pagenow;
}

/**
 * Candidate catalog locales for a site language value.
 *
 * @param string $locale Locale from WPLANG, such as ca or es_ES.
 * @return string[]
 */
function tsosi_plugin_list_catalog_candidates( $locale ) {
	$locale     = (string) $locale;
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
	return array_values( array_unique( array_filter( $candidates ) ) );
}

/**
 * Translate one Plugins-list string from the catalog for a site locale.
 *
 * Reads bundled files first, then the WordPress language pack. Does not change
 * the catalog used by the rest of the request.
 *
 * @param string $text   English source string.
 * @param string $locale Site locale from WPLANG.
 * @return string
 */
function tsosi_translate_plugin_list_string( $text, $locale ) {
	$text   = (string) $text;
	$locale = (string) $locale;
	if ( '' === $text || '' === $locale ) {
		return $text;
	}

	$domain = 'tso-stack-inspector';
	$bases  = array();
	if ( defined( 'TSOSI_PATH' ) ) {
		$bases[] = TSOSI_PATH . 'languages/' . $domain . '-';
	}
	if ( defined( 'WP_LANG_DIR' ) ) {
		$bases[] = WP_LANG_DIR . '/plugins/' . $domain . '-';
	}

	foreach ( tsosi_plugin_list_catalog_candidates( $locale ) as $candidate ) {
		foreach ( $bases as $base ) {
			$phpfile = $base . $candidate . '.l10n.php';
			if ( is_readable( $phpfile ) ) {
				$catalog = include $phpfile;
				if ( is_array( $catalog ) && isset( $catalog['messages'][ $text ] ) && is_string( $catalog['messages'][ $text ] ) && '' !== $catalog['messages'][ $text ] ) {
					return $catalog['messages'][ $text ];
				}
			}

			$mofile = $base . $candidate . '.mo';
			if ( ! is_readable( $mofile ) || ! class_exists( 'WP_Translation_File' ) ) {
				continue;
			}
			$catalog = WP_Translation_File::create( $mofile );
			if ( ! $catalog ) {
				continue;
			}
			$translated = $catalog->translate( $text );
			if ( is_string( $translated ) && '' !== $translated && $translated !== $text ) {
				return $translated;
			}
		}
	}

	return $text;
}

/**
 * Localized description for the Plugins list.
 *
 * Uses get_option( 'WPLANG' ) from Settings > General. An empty value means en_US.
 * English is the fallback when that language has no catalog. Catalog loading
 * runs only after init.
 *
 * @return string
 */
function tsosi_get_plugin_list_description() {
	static $cached        = null;
	static $cached_locale = null;

	$source = tsosi_plugin_list_description_source();
	if ( ! did_action( 'init' ) ) {
		return $source;
	}

	$site_locale = function_exists( 'tsosi_get_site_catalog_locale' ) ? tsosi_get_site_catalog_locale() : '';
	if ( null !== $cached && $cached_locale === $site_locale ) {
		return $cached;
	}
	if ( '' === $site_locale ) {
		$cached        = $source;
		$cached_locale = $site_locale;
		return $cached;
	}

	$translated    = tsosi_translate_plugin_list_string( $source, $site_locale );
	$cached        = ( is_string( $translated ) && '' !== $translated ) ? $translated : $source;
	$cached_locale = $site_locale;
	return $cached;
}

/**
 * Keep the Plugins screen description on the site language.
 *
 * WordPress translates plugin headers after the all_plugins filter, using the
 * current user locale. This filter replaces that result for this plugin only.
 *
 * @param string $translation Translated text.
 * @param string $text        Original text.
 * @param string $domain      Text domain.
 * @return string
 */
function tsosi_filter_plugins_screen_description( $translation, $text, $domain ) {
	if ( 'tso-stack-inspector' !== $domain ) {
		return $translation;
	}
	if ( tsosi_plugin_list_description_source() !== $text ) {
		return $translation;
	}
	if ( ! tsosi_is_plugins_list_screen() ) {
		return $translation;
	}
	return tsosi_get_plugin_list_description();
}
add_filter( 'gettext', 'tsosi_filter_plugins_screen_description', 10, 3 );

/**
 * Get open inspector link label.
 *
 * @return string
 */
function tsosi_get_open_inspector_link_label() {
	return did_action( 'init' ) ? __( 'Open inspector', 'tso-stack-inspector' ) : 'Open inspector';
}

/**
 * Get donate link label.
 *
 * @return string
 */
function tsosi_get_donate_link_label() {
	return did_action( 'init' ) ? __( 'Donate', 'tso-stack-inspector' ) : 'Donate';
}

/**
 * Replace plugin header description with the translated string.
 *
 * @param array<string, array<string, string>> $plugins Plugins list.
 * @return array<string, array<string, string>>
 */
function tsosi_filter_plugin_list_description( $plugins ) {
	if ( ! is_array( $plugins ) || ! defined( 'TSOSI_FILE' ) ) {
		return $plugins;
	}
	$basename = plugin_basename( TSOSI_FILE );
	if ( isset( $plugins[ $basename ] ) ) {
		$plugins[ $basename ]['Description'] = tsosi_get_plugin_list_description();
		$plugins[ $basename ]['Author']      = 'Tu Soporte Online';
		$plugins[ $basename ]['AuthorName']  = 'Tu Soporte Online';
		$plugins[ $basename ]['AuthorURI']   = 'https://www.tusoporteonline.es/blog';
	}
	return $plugins;
}
add_filter( 'all_plugins', 'tsosi_filter_plugin_list_description' );

/**
 * Donate link on the Plugins screen (under the description).
 *
 * @param string[] $links Plugin row meta links.
 * @param string   $file  Plugin basename.
 * @return string[]
 */
function tsosi_filter_plugin_row_meta( $links, $file ) {
	if ( ! defined( 'TSOSI_FILE' ) || plugin_basename( TSOSI_FILE ) !== $file ) {
		return $links;
	}

	$links[] = sprintf(
		'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
		esc_url( tsosi_get_kofi_donate_url() ),
		esc_html( tsosi_get_donate_link_label() )
	);

	return $links;
}
add_filter( 'plugin_row_meta', 'tsosi_filter_plugin_row_meta', 10, 2 );
