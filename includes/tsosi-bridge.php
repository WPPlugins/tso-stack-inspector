<?php
/**
 * Deep links and helpers for TSO Options & Tables Cleaner integration.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'TSOSI_OPTIONS_CLEANER_BASENAME' ) ) {
	define( 'TSOSI_OPTIONS_CLEANER_BASENAME', 'tso-options-tables-cleaner/tso-options-tables-cleaner.php' );
}
if ( ! defined( 'TSOSI_OPTIONS_CLEANER_SLUG' ) ) {
	define( 'TSOSI_OPTIONS_CLEANER_SLUG', 'tso-options-tables-cleaner' );
}

/**
 * Whether Options Cleaner is available.
 *
 * @return bool
 */
function tsosi_options_cleaner_is_available() {
	return '' !== tsosi_get_options_cleaner_url();
}

/**
 * Call-to-action for the Options Cleaner promo, covering all three states: active (deep
 * link into its own screen), installed but inactive (an activate link), or not installed
 * at all (a WordPress.org install-search link) -- gated by the current user's own
 * activate_plugins/install_plugins capability so the link is always usable, never a dead
 * end for someone who can't act on it.
 *
 * @return array{state:string,url:string,label:string}|null Null when there's nothing this
 *         user can do about it right now (not installed and can't install plugins).
 */
function tsosi_get_options_cleaner_cta() {
	if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( TSOSI_OPTIONS_CLEANER_BASENAME ) ) {
		return array(
			'state' => 'active',
			'url'   => admin_url( 'tools.php?page=tso-options-tables-cleaner' ),
			'label' => __( 'After uninstalling, clean leftover options and tables with TSO Options & Tables Cleaner.', 'tso-stack-inspector' ),
		);
	}

	$installed = get_plugins();
	if ( isset( $installed[ TSOSI_OPTIONS_CLEANER_BASENAME ] ) ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return null;
		}
		return array(
			'state' => 'inactive',
			'url'   => wp_nonce_url(
				admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( TSOSI_OPTIONS_CLEANER_BASENAME ) ),
				'activate-plugin_' . TSOSI_OPTIONS_CLEANER_BASENAME
			),
			'label' => __( 'Activate TSO Options & Tables Cleaner to clean leftover options and tables after uninstalling.', 'tso-stack-inspector' ),
		);
	}

	if ( ! current_user_can( 'install_plugins' ) ) {
		return null;
	}
	return array(
		'state' => 'not_installed',
		'url'   => admin_url( 'plugin-install.php?s=' . rawurlencode( TSOSI_OPTIONS_CLEANER_SLUG ) . '&tab=search&type=term' ),
		'label' => __( 'Install TSO Options & Tables Cleaner to clean leftover options and tables after uninstalling.', 'tso-stack-inspector' ),
	);
}

/**
 * Admin URL for Options Cleaner's WP-OPTIONS tab, where leftover options are listed per plugin.
 *
 * Short on purpose: Options Cleaner does not read plugin or prefix hints from the URL (checked on
 * v1.4.3: extra arguments are ignored and it opens its overview), so none are sent.
 *
 * @return string Empty when Options Cleaner is not active.
 */
function tsosi_get_options_cleaner_scan_url() {
	$base = tsosi_get_options_cleaner_url();
	if ( '' === $base ) {
		return '';
	}
	return add_query_arg( 'tab', 'options', $base );
}
