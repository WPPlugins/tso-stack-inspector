<?php
/**
 * Blog, donate links, and localized Plugins screen text (WP site locale).
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * TSO blog URL.
 *
 * @return string
 */
function tsosi_get_blog_url() {
	$default = 'https://www.tusoporteonline.es/blog';

	/**
	 * Filter the TSO blog URL shown on the Plugins screen.
	 *
	 * @param string $url Blog URL.
	 */
	return (string) apply_filters( 'tsosi_blog_url', $default );
}

/**
 * Ko-fi donation URL.
 *
 * @return string
 */
function tsosi_get_kofi_donate_url() {
	$default = 'https://ko-fi.com/deadko_cat';

	/**
	 * Filter the Ko-fi donation URL for TSO Stack Inspector.
	 *
	 * @param string $url Donation page URL.
	 */
	return (string) apply_filters( 'tsosi_kofi_donate_url', $default );
}

/**
 * Localized description for the Plugins list.
 *
 * Gettext is only called after init: earlier calls trigger just-in-time loading
 * (WordPress 6.7+ logs a notice) and would load the catalog too early.
 *
 * @return string
 */
function tsosi_get_plugin_list_description() {
	if ( ! did_action( 'init' ) ) {
		return 'Find where plugin shortcodes, blocks, and metadata are used before you deactivate or uninstall.';
	}
	return __( 'Find where plugin shortcodes, blocks, and metadata are used before you deactivate or uninstall.', 'tso-stack-inspector' );
}

/**
 * Get open inspector link label.
 *
 * @return string
 */
function tsosi_get_open_inspector_link_label() {
	return did_action( 'init' ) ? __( 'Open inspector', 'tso-stack-inspector' ) : 'Open inspector';
}

/**
 * Get blog link label.
 *
 * @return string
 */
function tsosi_get_blog_link_label() {
	return did_action( 'init' ) ? __( 'Blog', 'tso-stack-inspector' ) : 'Blog';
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
	}
	return $plugins;
}
add_filter( 'all_plugins', 'tsosi_filter_plugin_list_description' );

/**
 * Blog and Donate links on the Plugins screen (under the description).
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
		esc_url( tsosi_get_blog_url() ),
		esc_html( tsosi_get_blog_link_label() )
	);
	$links[] = sprintf(
		'<a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a>',
		esc_url( tsosi_get_kofi_donate_url() ),
		esc_html( tsosi_get_donate_link_label() )
	);

	return $links;
}
add_filter( 'plugin_row_meta', 'tsosi_filter_plugin_row_meta', 10, 2 );
