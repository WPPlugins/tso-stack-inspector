<?php
/**
 * Admin UI and AJAX handlers for TSO Stack Inspector.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Open inspector" link under the plugin name on Plugins screen.
 *
 * @param string[] $links Existing action links.
 * @return string[]
 */
function tsosi_plugin_action_links( $links ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return $links;
	}
	$open = '<a href="' . esc_url( tsosi_admin_page_url() ) . '">' . esc_html( tsosi_get_open_inspector_link_label() ) . '</a>';
	array_unshift( $links, $open );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( TSOSI_FILE ), 'tsosi_plugin_action_links' );

/**
 * Handle language switch POST.
 *
 * @return void
 */
function tsosi_admin_handle_language_switch() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! tsosi_admin_query_arg_is_set( TSOSI_ADMIN_QUERY_SET_LANG ) ) {
		return;
	}
	$page = tsosi_get_admin_query_arg( 'page' );
	if ( 'tso-stack-inspector' !== $page ) {
		return;
	}

	// Where to come back to: same tab and same context (selected plugin, Replace prefill).
	$redirect_args = array( 'page' => 'tso-stack-inspector' );
	$tab           = sanitize_key( tsosi_get_admin_query_arg( 'tab' ) ); // Only used to keep the admin on the same tab.
	if ( '' !== $tab && in_array( $tab, tsosi_admin_tab_slugs(), true ) ) {
		$redirect_args['tab'] = $tab;
	}
	$plugin_file = tsosi_sanitize_plugin_file( tsosi_get_admin_query_arg( 'plugin_file' ) );
	if ( '' !== $plugin_file ) {
		$redirect_args['plugin_file'] = $plugin_file;
	}
	$replace_kind = 'block' === tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_REPLACE_KIND ) ? 'block' : 'shortcode';
	$replace_from = 'block' === $replace_kind
		? tsosi_sanitize_block_name( tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_REPLACE_FROM ) )
		: tsosi_sanitize_shortcode_tag( tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_REPLACE_FROM ) );
	if ( '' !== $replace_from ) {
		$redirect_args[ TSOSI_ADMIN_QUERY_REPLACE_KIND ] = $replace_kind;
		$redirect_args[ TSOSI_ADMIN_QUERY_REPLACE_FROM ] = $replace_from;
	}
	$redirect_url = add_query_arg( $redirect_args, admin_url( 'admin.php' ) );

	// A page left open for many hours carries an expired nonce: reload it with a fresh one instead of
	// showing WordPress's "link has expired" screen. Nothing was changed; the user just picks the language again.
	if ( ! wp_verify_nonce( tsosi_get_admin_query_arg( '_wpnonce' ), TSOSI_NONCE_FORM ) ) {
		wp_safe_redirect( $redirect_url );
		exit;
	}

	$lang = tsosi_normalize_ui_locale( tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_SET_LANG ) ); // Nonce verified above.
	if ( '' === $lang && 'auto' === strtolower( trim( (string) tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_SET_LANG ) ) ) ) {
		$lang = 'auto';
	}
	if ( '' === $lang ) {
		return;
	}
	tsosi_set_ui_lang( $lang );

	wp_safe_redirect( $redirect_url );
	exit;
}
add_action( 'admin_init', 'tsosi_admin_handle_language_switch' );

/**
 * Save the interface language and return the screen in that language.
 *
 * The dropdown used to submit the page and reload all of wp-admin. This keeps
 * the admin shell in place and only replaces the plugin screen.
 *
 * @return void
 */
function tsosi_ajax_set_ui_lang() {
	tsosi_ajax_require_manage_options();

	$lang    = tsosi_get_ajax_post_text( 'lang' );
	$allowed = array_merge( array( 'auto' ), array_keys( tsosi_get_selectable_ui_locales() ) );
	$lang    = 'auto' === strtolower( trim( $lang ) ) ? 'auto' : tsosi_normalize_ui_locale( $lang );
	if ( ! in_array( $lang, $allowed, true ) ) {
		wp_send_json_error( array( 'message' => __( 'Unknown language.', 'tso-stack-inspector' ) ), 400 );
	}

	tsosi_set_ui_lang( $lang );
	// The catalog for this request was chosen on init, before the pin changed.
	tsosi_load_textdomain();

	$tab = sanitize_key( tsosi_get_ajax_post_text( 'tab', 'plugin' ) );
	if ( ! in_array( $tab, tsosi_admin_tab_slugs(), true ) ) {
		$tab = 'plugin';
	}

	ob_start();
	tsosi_admin_render_screen( $tab );
	$html   = (string) ob_get_clean();
	$config = tsosi_admin_get_js_config();

	wp_send_json_success(
		array(
			'html'               => $html,
			'lang'               => $config['lang'],
			'i18n'               => $config['i18n'],
			'themeI18n'          => $config['themeI18n'],
			'csvHeaders'         => $config['csvHeaders'],
			'csvHeadersOrphans'  => $config['csvHeadersOrphans'],
			'csvHeadersInactive' => $config['csvHeadersInactive'],
			'csvTypeLabels'      => $config['csvTypeLabels'],
		)
	);
}
add_action( 'wp_ajax_tsosi_set_ui_lang', 'tsosi_ajax_set_ui_lang' );

/**
 * Render admin page.
 *
 * @return void
 */
function tsosi_admin_render_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	nocache_headers();

	$tab = tsosi_get_admin_query_arg( 'tab', 'plugin' );
	tsosi_admin_render_screen( $tab );
}

/**
 * Plugin screen markup, shared by the admin page and the language switch.
 *
 * @param string $tab Active tab slug.
 * @return void
 */
function tsosi_admin_render_screen( $tab ) {
	// The shared hub used to replace this catalog with the site language on admin_menu.
	// Load the chosen language again at render time so the whole screen matches the selector.
	tsosi_load_textdomain();

	if ( ! in_array( $tab, tsosi_admin_tab_slugs(), true ) ) {
		$tab = 'plugin';
	}

	$preselect_plugin = tsosi_sanitize_plugin_file( tsosi_get_admin_query_arg( 'plugin_file' ) );

	$base_url    = admin_url( 'admin.php?page=tso-stack-inspector' );
	$plugins     = tsosi_get_installed_plugins();
	$cleaner_cta = tsosi_get_options_cleaner_cta();

	// Never analyse every installed plugin while rendering: on a cold cache that left the
	// screen blank for seconds. Render right away and let admin.js warm the profiles.
	$profiles      = tsosi_get_cached_plugin_profiles();
	$profiles_cold = ( null === $profiles );
	if ( $profiles_cold ) {
		$profiles = array();
	}

	$txt_title = __( 'TSO Stack Inspector', 'tso-stack-inspector' );
	$txt_intro = __( 'Find where plugin shortcodes, blocks, and metadata are used before you deactivate or uninstall.', 'tso-stack-inspector' );

	echo '<div class="wrap tsosi-wrap" data-theme="day" data-theme-pref="auto">';
	echo '<div class="tsosi-header">';
	echo '<div class="tsosi-header-title">';
	echo '<h1>' . esc_html( $txt_title );
	$tsosi_plugin_version = tsosi_admin_assets_version();
	if ( '' !== $tsosi_plugin_version ) {
		echo ' <span class="tsosi-plugin-version">v' . esc_html( $tsosi_plugin_version ) . '</span>';
	}
	echo '</h1>';
	echo '<p class="description">' . esc_html( $txt_intro ) . '</p>';
	echo '</div>';

	$txt_donate = __( '☕ Support this plugin', 'tso-stack-inspector' );
	echo '<div class="tsosi-header-actions">';
	tsosi_admin_render_language_switcher( $base_url, $tab );
	tsosi_admin_render_theme_toggle();
	echo '<a class="tsosi-donate-btn" href="' . esc_url( tsosi_get_kofi_donate_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $txt_donate ) . '</a>';
	echo '</div>';
	echo '</div>';

	tsosi_admin_render_cache_bar( $cleaner_cta );
	if ( $profiles_cold ) {
		tsosi_admin_render_profiles_notice( $tab );
	}
	tsosi_admin_render_tabs( $base_url, $tab );

	echo '<div id="tsosi-tab-body" class="tsosi-tab-body">';
	tsosi_admin_render_tab_body( $tab, $plugins, $profiles, $preselect_plugin );
	echo '</div>';

	echo '<div id="tsosi-scan-panel" class="tsosi-scan-panel" hidden>';
	echo '<h2>' . esc_html( __( 'Scan results', 'tso-stack-inspector' ) ) . '</h2>';
	echo '<div id="tsosi-risk-banner" class="tsosi-risk-banner" hidden></div>';
	echo '<div id="tsosi-scan-progress" class="tsosi-progress" aria-live="polite"></div>';
	echo '<div id="tsosi-scan-toolbar" class="tsosi-scan-toolbar" hidden>';
	echo '<label class="screen-reader-text" for="tsosi-filter-results">' . esc_html( __( 'Filter results', 'tso-stack-inspector' ) ) . '</label>';
	echo '<input type="search" id="tsosi-filter-results" class="tsosi-filter-input" placeholder="' . esc_attr( __( 'Filter results…', 'tso-stack-inspector' ) ) . '" />';
	echo '<select id="tsosi-filter-type"><option value="">' . esc_html( __( 'All types', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="shortcode">' . esc_html( _x( 'shortcode', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="block">' . esc_html( _x( 'block', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="meta">' . esc_html( _x( 'meta', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="widget">' . esc_html( _x( 'widget', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="option">' . esc_html( _x( 'option', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="menu">' . esc_html( _x( 'menu', 'content type filter', 'tso-stack-inspector' ) ) . '</option></select>';
	echo '<select id="tsosi-filter-bucket" aria-label="' . esc_attr( __( 'Content or data', 'tso-stack-inspector' ) ) . '">';
	echo '<option value="">' . esc_html( __( 'All matches', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="content">' . esc_html( __( 'Content only (shortcode/block/active widget)', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="data">' . esc_html( __( 'Data only (meta/options/…)', 'tso-stack-inspector' ) ) . '</option>';
	echo '</select>';
	echo '<label class="tsosi-check-row tsosi-group-toggle"><input type="checkbox" id="tsosi-group-results" checked /> ';
	echo esc_html( __( 'Group by location', 'tso-stack-inspector' ) );
	echo '</label>';
	echo '<span id="tsosi-filter-count" class="tsosi-filter-count"></span>';
	echo '<button type="button" class="button" id="tsosi-cancel-scan">' . esc_html( __( 'Cancel scan', 'tso-stack-inspector' ) ) . '</button>';
	echo '</div>';
	echo '<div id="tsosi-scan-actions" class="tsosi-scan-actions" hidden>';
	echo '<label class="tsosi-check-row tsosi-background-option"><input type="checkbox" id="tsosi-background-scan" /> ';
	echo esc_html( __( 'Run in background (close tab OK)', 'tso-stack-inspector' ) );
	echo '</label>';
	echo '<button type="button" class="button" id="tsosi-export-csv">' . esc_html( __( 'Export CSV', 'tso-stack-inspector' ) ) . '</button>';
	echo '<button type="button" class="button" id="tsosi-export-pdf">' . esc_html( __( 'Print / PDF', 'tso-stack-inspector' ) ) . '</button>';
	$cleaner_plugin_url = tsosi_get_options_cleaner_scan_url();
	echo '<a class="button button-secondary" id="tsosi-open-cleaner" href="' . esc_url( $cleaner_plugin_url ? $cleaner_plugin_url : '#' ) . '"' . ( $cleaner_plugin_url ? '' : ' hidden' ) . '>';
	echo esc_html( __( 'Clean leftovers in Options Cleaner', 'tso-stack-inspector' ) );
	echo '</a>';
	if ( ! tsosi_options_cleaner_is_available() ) {
		$missing_cta = tsosi_get_options_cleaner_cta();
		echo '<span id="tsosi-cleaner-missing" class="description">';
		if ( null !== $missing_cta ) {
			echo '<a href="' . esc_url( $missing_cta['url'] ) . '">' . esc_html( $missing_cta['label'] ) . '</a>';
		} else {
			echo esc_html(
				__( 'Install/activate TSO Options & Tables Cleaner to remove leftover options and tables after uninstall.', 'tso-stack-inspector' )
			);
		}
		echo '</span>';
	}
	echo '</div>';
	echo '<table class="widefat striped tsosi-results-table"><thead><tr>';
	echo '<th>' . esc_html( __( 'Location', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Type', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Match', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Context', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Action', 'tso-stack-inspector' ) ) . '</th>';
	echo '</tr></thead><tbody id="tsosi-results-body"></tbody></table>';
	echo '</div>';

	echo '</div>';
}

/**
 * Notice shown while the plugin signatures cache is being built in the background
 * (admin.js drives tsosi_profiles_warm_step() and then reloads or hides the notice).
 *
 * @param string $tab Active tab slug.
 * @return void
 */
function tsosi_admin_render_profiles_notice( $tab ) {
	$uses_profiles = in_array( $tab, array( 'plugin', 'shortcode', 'block', 'inventory' ), true );
	echo '<div id="tsosi-profiles-notice" class="notice notice-info inline tsosi-profiles-notice" data-reload="' . ( $uses_profiles ? '1' : '0' ) . '">';
	echo '<p id="tsosi-profiles-notice-text" aria-live="polite">';
	echo esc_html(
		__( 'Preparing plugin signatures…', 'tso-stack-inspector' )
	);
	echo '</p></div>';
}

/**
 * Admin render language switcher.
 *
 * @param string $base_url Base admin URL.
 * @param string $tab      Active tab, preserved through the redirect after switching.
 * @return void
 */
function tsosi_admin_render_language_switcher( $base_url, $tab = '' ) {
	// The dropdown reflects the user's raw pin (or its absence), not the resolved
	// language: an unpinned user on a Spanish WordPress profile must still see
	// "Automatic" selected, not "Español", so switching their WP language later keeps
	// following it without needing to revisit this screen.
	$pin = tsosi_get_ui_lang_pin();

	echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="tsosi-lang-form">';
	echo '<input type="hidden" name="page" value="tso-stack-inspector" />';
	if ( '' !== $tab ) {
		echo '<input type="hidden" name="tab" value="' . esc_attr( $tab ) . '" />';
	}
	wp_nonce_field( TSOSI_NONCE_FORM );
	echo '<label for="tsosi-set-lang">' . esc_html( __( 'Interface language', 'tso-stack-inspector' ) ) . '</label> ';
	echo '<select id="tsosi-set-lang" name="' . esc_attr( TSOSI_ADMIN_QUERY_SET_LANG ) . '">';
	// Language names are shown in their own language (native names), not translated.
	$options = array_merge(
		array( 'auto' => __( 'Automatic', 'tso-stack-inspector' ) ),
		tsosi_get_selectable_ui_locales()
	);
	foreach ( $options as $code => $label ) {
		$value = (string) $code;
		echo '<option value="' . esc_attr( $value ) . '"' . selected( '' === $pin ? 'auto' : $pin, $value, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
	echo '</form>';
}

/**
 * Day / night / auto appearance toggle (cycles on click; state kept in the browser by admin.js).
 *
 * @return void
 */
function tsosi_admin_render_theme_toggle() {
	// All three states are printed; CSS shows the one matching <html data-tsosi-theme-pref>,
	// which the boot script sets in <head>. The label is therefore right on first paint.
	$states = array(
		'auto'  => array( '🌓', __( 'Auto mode', 'tso-stack-inspector' ) ),
		'day'   => array( '☀️', __( 'Day mode', 'tso-stack-inspector' ) ),
		'night' => array( '🌙', __( 'Night mode', 'tso-stack-inspector' ) ),
	);
	echo '<button type="button" id="tsosi-theme-toggle" class="tsosi-theme-btn" aria-pressed="mixed" title="' . esc_attr( $states['auto'][1] ) . '">';
	foreach ( $states as $pref => $data ) {
		echo '<span class="tsosi-theme-state" data-pref="' . esc_attr( $pref ) . '">';
		echo '<span class="tsosi-theme-icon" aria-hidden="true">' . esc_html( $data[0] ) . '</span>';
		echo '<span class="tsosi-theme-label">' . esc_html( $data[1] ) . '</span>';
		echo '</span>';
	}
	echo '</button>';
}

/**
 * Admin render tabs.
 *
 * @param string $base_url Base URL.
 * @param string $tab      Active tab.
 * @return void
 */
function tsosi_admin_render_tabs( $base_url, $tab ) {
	$tabs = array(
		'plugin'    => __( 'By plugin', 'tso-stack-inspector' ),
		'shortcode' => __( 'Shortcode', 'tso-stack-inspector' ),
		'block'     => __( 'Block', 'tso-stack-inspector' ),
		'replace'   => _x( 'Replace', 'Tab name', 'tso-stack-inspector' ),
		'orphans'   => __( 'Orphans', 'tso-stack-inspector' ),
		'theme'     => __( 'Theme', 'tso-stack-inspector' ),
		'compare'   => __( 'Compare', 'tso-stack-inspector' ),
		'inactive'  => _x( 'Inactive', 'Tab name (inactive plugins)', 'tso-stack-inspector' ),
		'inventory' => __( 'Inventory', 'tso-stack-inspector' ),
		'history'   => __( 'History', 'tso-stack-inspector' ),
		'settings'  => __( 'Settings', 'tso-stack-inspector' ),
	);
	echo '<nav class="nav-tab-wrapper tsosi-tabs">';
	foreach ( $tabs as $slug => $label ) {
		$url   = add_query_arg( 'tab', $slug, $base_url );
		$class = ( $tab === $slug ) ? ' nav-tab nav-tab-active' : ' nav-tab';
		echo '<a class="' . esc_attr( trim( $class ) ) . '" data-tab="' . esc_attr( $slug ) . '" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}
	echo '</nav>';
}

/**
 * Admin render plugin tab.
 *
 * @param array<string,array<string,string>> $plugins  Plugins.
 * @param array<string,array<string,mixed>>  $profiles Profiles.
 * @param string                             $preselect Optional plugin file to preselect.
 * @return void
 */
function tsosi_admin_render_plugin_tab( $plugins, $profiles, $preselect = '' ) {
	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Before uninstall', 'tso-stack-inspector' ) ) . '</h2>';
	echo '<p>' . esc_html(
		__( 'Select a plugin to scan posts, reusable blocks, widgets, and menus for its shortcodes, blocks, and meta prefixes.', 'tso-stack-inspector' )
	) . '</p>';

	echo '<div class="tsosi-form-row">';
	echo '<label for="tsosi-plugin-file">' . esc_html( __( 'Plugin', 'tso-stack-inspector' ) ) . '</label>';
	echo '<select id="tsosi-plugin-file" name="plugin_file">';
	echo '<option value="">' . esc_html( __( '— Select —', 'tso-stack-inspector' ) ) . '</option>';
	foreach ( $plugins as $file => $header ) {
		$name   = isset( $header['Name'] ) ? (string) $header['Name'] : $file;
		$active = tsosi_is_plugin_active_file( $file );
		$label  = $name . ( $active ? '' : ' (' . __( 'inactive', 'tso-stack-inspector' ) . ')' );
		echo '<option value="' . esc_attr( $file ) . '"' . selected( $preselect, $file, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select>';
	echo '<button type="button" class="button button-primary tsosi-start-scan" data-mode="plugin">' . esc_html( __( 'Start scan', 'tso-stack-inspector' ) ) . '</button>';
	echo '<button type="button" class="button tsosi-refresh-profiles" id="tsosi-refresh-profiles">' . esc_html( __( 'Refresh signatures', 'tso-stack-inspector' ) ) . '</button>';
	echo '</div>';
	tsosi_admin_echo_help( tsosi_admin_signatures_help_text() );

	if ( ! empty( $profiles ) ) {
		echo '<details class="tsosi-profile-details"><summary>' . esc_html( __( 'Discovered signatures (cached 24h)', 'tso-stack-inspector' ) ) . '</summary>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th>' . esc_html( __( 'Plugin', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Shortcodes', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Blocks', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Meta prefixes', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Option prefixes', 'tso-stack-inspector' ) ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $profiles as $profile ) {
			if ( empty( $profile['shortcodes'] ) && empty( $profile['blocks'] ) && empty( $profile['meta_prefixes'] ) && empty( $profile['option_prefixes'] ) ) {
				continue;
			}
			echo '<tr>';
			echo '<td>' . esc_html( (string) $profile['name'] ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', (array) $profile['shortcodes'] ) ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', (array) $profile['blocks'] ) ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', (array) $profile['meta_prefixes'] ) ) . '</td>';
			echo '<td>' . esc_html( implode( ', ', (array) ( $profile['option_prefixes'] ?? array() ) ) ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table></details>';
	}
	echo '</div>';
}

/**
 * Admin render shortcode tab.
 *
 * @return void
 */
function tsosi_admin_render_shortcode_tab() {
	$cached_profiles     = tsosi_get_cached_plugin_profiles();
	$shortcode_inventory = tsosi_get_shortcode_inventory( null === $cached_profiles ? array() : $cached_profiles );
	$registered_tags     = isset( $shortcode_inventory['registered_tags'] ) ? (array) $shortcode_inventory['registered_tags'] : array();
	$plugin_code_tags    = isset( $shortcode_inventory['plugin_code_tags'] ) ? (array) $shortcode_inventory['plugin_code_tags'] : array();
	$all_tags            = isset( $shortcode_inventory['all_tags'] ) ? (array) $shortcode_inventory['all_tags'] : array();
	// Registered tags: owner of the callback's file; code-only tags: the plugin whose code declares them.
	$owners = array_merge( tsosi_get_profile_shortcode_owners( null === $cached_profiles ? array() : $cached_profiles ), tsosi_get_shortcode_owners() );

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Shortcode finder', 'tso-stack-inspector' ) ) . '</h2>';
	echo '<div class="tsosi-tab-help">';
	echo '<p class="description">' . esc_html(
		__( 'Use this when you want to know where a shortcode is still used before removing a plugin or editing content.', 'tso-stack-inspector' )
	) . '</p>';
	echo '<p class="description">' . esc_html(
		__( 'The dropdown lists real shortcodes registered on this site by active plugins, the theme, and WordPress core. A long list is normal: many plugins register internal or legacy shortcodes even if you never insert them manually.', 'tso-stack-inspector' )
	) . '</p>';
	echo '<p class="description">' . esc_html(
		__( 'Pick one from the dropdown or type the tag without brackets. The scan checks posts, templates, widgets, menus, and wp_options.', 'tso-stack-inspector' )
	) . '</p>';
	echo '</div>';
	echo '<div class="tsosi-form-row tsosi-form-row-block">';
	echo '<label for="tsosi-shortcode-select">' . esc_html( __( 'Shortcode tag', 'tso-stack-inspector' ) ) . '</label>';
	echo '<div class="tsosi-block-picker">';
	echo '<select id="tsosi-shortcode-select" aria-describedby="tsosi-shortcode-help">';
	echo '<option value="">' . esc_html( __( '— Select a shortcode —', 'tso-stack-inspector' ) ) . '</option>';
	if ( ! empty( $registered_tags ) ) {
		echo '<optgroup label="' . esc_attr( __( 'Registered on this site', 'tso-stack-inspector' ) ) . '">';
		foreach ( $registered_tags as $tag ) {
			echo '<option value="' . esc_attr( $tag ) . '">' . esc_html( isset( $owners[ $tag ] ) ? $tag . ' — ' . $owners[ $tag ] : $tag ) . '</option>';
		}
		echo '</optgroup>';
	}
	if ( ! empty( $plugin_code_tags ) ) {
		echo '<optgroup label="' . esc_attr( __( 'Found in plugin code only (may be inactive)', 'tso-stack-inspector' ) ) . '">';
		foreach ( $plugin_code_tags as $tag ) {
			echo '<option value="' . esc_attr( $tag ) . '">' . esc_html( isset( $owners[ $tag ] ) ? $tag . ' — ' . $owners[ $tag ] : $tag ) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select>';
	echo '<input type="text" id="tsosi-shortcode" list="tsosi-shortcode-list" placeholder="contact-form-7" aria-describedby="tsosi-shortcode-help" />';
	echo '<datalist id="tsosi-shortcode-list">';
	foreach ( $all_tags as $tag ) {
		echo '<option value="' . esc_attr( $tag ) . '"' . ( isset( $owners[ $tag ] ) ? ' label="' . esc_attr( $owners[ $tag ] ) . '"' : '' ) . '></option>';
	}
	echo '</datalist>';
	echo '<p id="tsosi-shortcode-help" class="description tsosi-field-help">' . esc_html(
		__( 'Registered shortcodes work right now. Code-only entries were detected in a plugin file but are not active until that plugin runs.', 'tso-stack-inspector' )
	) . '</p>';
	echo '</div>';
	echo '<button type="button" class="button button-primary tsosi-start-scan" data-mode="shortcode">' . esc_html( __( 'Start scan', 'tso-stack-inspector' ) ) . '</button>';
	echo '</div></div>';
}

/**
 * Admin render block tab.
 *
 * @return void
 */
function tsosi_admin_render_block_tab() {
	$cached_profiles = tsosi_get_cached_plugin_profiles();
	$block_inventory = tsosi_get_block_inventory( null === $cached_profiles ? array() : $cached_profiles );
	$plugin_blocks   = isset( $block_inventory['plugin_blocks'] ) ? (array) $block_inventory['plugin_blocks'] : array();
	$all_blocks      = isset( $block_inventory['registered_blocks'] ) ? (array) $block_inventory['registered_blocks'] : array();
	$other_blocks    = array_values( array_diff( $all_blocks, $plugin_blocks ) );

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Block finder', 'tso-stack-inspector' ) ) . '</h2>';
	echo '<div class="tsosi-tab-help">';
	echo '<p class="description">' . esc_html(
		__( 'Use this to find where a Gutenberg block is inserted before you deactivate a plugin or clean up the site.', 'tso-stack-inspector' )
	) . '</p>';
	echo '<p class="description">' . esc_html(
		__( 'The scan searches post content, FSE templates, reusable blocks, widget areas, menus, and serialized options.', 'tso-stack-inspector' )
	) . '</p>';
	echo '<p class="description">' . esc_html(
		__( 'Pick a block from the dropdown (plugin blocks first) or type a block name manually. Format: namespace/block.', 'tso-stack-inspector' )
	) . '</p>';
	echo '</div>';
	echo '<div class="tsosi-form-row tsosi-form-row-block">';
	echo '<label for="tsosi-block-select">' . esc_html( __( 'Block name', 'tso-stack-inspector' ) ) . '</label>';
	echo '<div class="tsosi-block-picker">';
	echo '<select id="tsosi-block-select" aria-describedby="tsosi-block-help">';
	echo '<option value="">' . esc_html( __( '— Select a block —', 'tso-stack-inspector' ) ) . '</option>';
	if ( ! empty( $plugin_blocks ) ) {
		echo '<optgroup label="' . esc_attr( __( 'Discovered from plugins', 'tso-stack-inspector' ) ) . '">';
		foreach ( $plugin_blocks as $block_name ) {
			echo '<option value="' . esc_attr( $block_name ) . '">' . esc_html( $block_name ) . '</option>';
		}
		echo '</optgroup>';
	}
	if ( ! empty( $other_blocks ) ) {
		echo '<optgroup label="' . esc_attr( __( 'All registered blocks', 'tso-stack-inspector' ) ) . '">';
		foreach ( $other_blocks as $block_name ) {
			echo '<option value="' . esc_attr( $block_name ) . '">' . esc_html( $block_name ) . '</option>';
		}
		echo '</optgroup>';
	}
	echo '</select>';
	echo '<input type="text" id="tsosi-block" list="tsosi-block-list" placeholder="contact-form-7/contact-form-selector" aria-describedby="tsosi-block-help" />';
	echo '<datalist id="tsosi-block-list">';
	foreach ( $all_blocks as $block_name ) {
		echo '<option value="' . esc_attr( $block_name ) . '"></option>';
	}
	echo '</datalist>';
	echo '<p id="tsosi-block-help" class="description tsosi-field-help">' . esc_html(
		__( 'You can also type any block name if it is not listed.', 'tso-stack-inspector' )
	) . '</p>';
	echo '</div>';
	echo '<button type="button" class="button button-primary tsosi-start-scan" data-mode="block">' . esc_html( __( 'Start scan', 'tso-stack-inspector' ) ) . '</button>';
	echo '</div></div>';
}

/**
 * Admin render inventory tab.
 *
 * @param array<string,array<string,mixed>> $profiles Profiles.
 * @return void
 */
function tsosi_admin_render_inventory_tab( $profiles ) {
	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Registered shortcodes', 'tso-stack-inspector' ) ) . '</h2>';
	$inventory = tsosi_get_registered_shortcode_inventory();
	echo '<p>' . esc_html(
		__( 'Shortcodes currently registered on this site (active plugins, theme, and WordPress core). Many are internal or legacy tags registered by plugins even if you never insert them in content. Use the Shortcode tab to find where each one is used.', 'tso-stack-inspector' )
	) . '</p>';
	echo '<ul class="tsosi-tag-list">';
	foreach ( $inventory as $row ) {
		echo '<li><code>' . esc_html( (string) $row['tag'] ) . '</code>' . ( ! empty( $row['owner'] ) ? ' <span class="description">— ' . esc_html( (string) $row['owner'] ) . '</span>' : '' ) . '</li>';
	}
	echo '</ul>';

	echo '<h2>' . esc_html( __( 'Plugin signatures', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help( tsosi_admin_signatures_help_text() );
	echo '<p><button type="button" class="button tsosi-refresh-profiles" id="tsosi-refresh-profiles-inventory">' . esc_html( __( 'Refresh signatures', 'tso-stack-inspector' ) ) . '</button></p>';
	if ( empty( $profiles ) ) {
		// Cache still warming (see tsosi_admin_render_profiles_notice()).
		echo '</div>';
		return;
	}
	echo '<table class="widefat striped"><thead><tr>';
	echo '<th>' . esc_html( __( 'Plugin', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Status', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Shortcodes', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Blocks', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Meta prefixes', 'tso-stack-inspector' ) ) . '</th>';
	echo '<th>' . esc_html( __( 'Option prefixes', 'tso-stack-inspector' ) ) . '</th>';
	echo '</tr></thead><tbody>';
	foreach ( $profiles as $profile ) {
		echo '<tr>';
		echo '<td>' . esc_html( (string) $profile['name'] ) . '</td>';
		echo '<td>' . esc_html( ! empty( $profile['active'] ) ? __( 'Active', 'tso-stack-inspector' ) : _x( 'Inactive', 'Status of a plugin', 'tso-stack-inspector' ) ) . '</td>';
		echo '<td>' . esc_html( implode( ', ', (array) $profile['shortcodes'] ) ) . '</td>';
		echo '<td>' . esc_html( implode( ', ', (array) $profile['blocks'] ) ) . '</td>';
		echo '<td>' . esc_html( implode( ', ', (array) $profile['meta_prefixes'] ) ) . '</td>';
		echo '<td>' . esc_html( implode( ', ', (array) ( $profile['option_prefixes'] ?? array() ) ) ) . '</td>';
		echo '</tr>';
	}
	echo '</tbody></table></div>';
}

/**
 * AJAX: start scan.
 *
 * @return void
 */
function tsosi_ajax_scan_start() {
	tsosi_ajax_require_manage_options();

	$mode  = tsosi_get_ajax_post_text( 'mode', 'plugin' );
	$query = array( 'mode' => sanitize_key( $mode ) );

	if ( 'plugin' === $mode ) {
		$query['plugin_file'] = tsosi_sanitize_plugin_file( tsosi_get_ajax_post_text( 'plugin_file' ) );
		if ( '' === $query['plugin_file'] ) {
			wp_send_json_error( array( 'message' => __( 'Select a plugin.', 'tso-stack-inspector' ) ) );
		}
	} elseif ( 'shortcode' === $mode ) {
		$query['shortcode'] = tsosi_shortcode_tag_from_input( tsosi_get_ajax_post_text( 'shortcode' ) );
		if ( '' === $query['shortcode'] ) {
			wp_send_json_error( array( 'message' => __( 'Enter a shortcode tag.', 'tso-stack-inspector' ) ) );
		}
	} elseif ( 'block' === $mode ) {
		$query['block'] = tsosi_block_name_from_input( tsosi_get_ajax_post_text( 'block' ) );
		if ( '' === $query['block'] ) {
			wp_send_json_error( array( 'message' => __( 'Enter a block name.', 'tso-stack-inspector' ) ) );
		}
	} elseif ( 'theme' === $mode ) {
		// Empty string in POST must not block the active-theme fallback: a present POST key
		// is true for theme=, so tsosi_get_ajax_post_text() would skip its default.
		$theme_raw      = tsosi_get_ajax_post_text( 'theme' );
		$query['theme'] = tsosi_sanitize_theme_stylesheet(
			'' !== $theme_raw ? $theme_raw : wp_get_theme()->get_stylesheet()
		);
		if ( '' === $query['theme'] ) {
			wp_send_json_error( array( 'message' => __( 'Select a valid theme.', 'tso-stack-inspector' ) ) );
		}
	} else {
		wp_send_json_error( array( 'message' => __( 'Invalid scan mode.', 'tso-stack-inspector' ) ) );
	}

	if ( '1' === tsosi_get_ajax_post_text( 'background' ) ) {
		$query['background'] = true;
	}

	$result = tsosi_scan_job_start( $query );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	if ( ! empty( $query['background'] ) && empty( $result['done'] ) ) {
		tsosi_background_register_job( get_current_user_id() );
		$result['background'] = true;
	}

	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_scan_start', 'tsosi_ajax_scan_start' );

/**
 * AJAX: scan batch step.
 *
 * @return void
 */
function tsosi_ajax_scan_step() {
	tsosi_ajax_require_manage_options();

	$result = tsosi_scan_job_step();
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}

	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_scan_step', 'tsosi_ajax_scan_step' );

/**
 * AJAX: drop the plugin profile cache. The screen reloads afterwards and rebuilds it
 * in the background (see tsosi_ajax_profiles_warm()) instead of blocking this request.
 *
 * @return void
 */
function tsosi_ajax_refresh_profiles() {
	tsosi_ajax_require_manage_options();
	tsosi_flush_plugin_profile_cache();
	// Start a time-boxed rebuild immediately so Refresh never reports a fake "0"
	// while the UI continues warming via tsosi_profiles_warm until done.
	$step = tsosi_profiles_warm_step( 3.0 );
	wp_send_json_success(
		array(
			'count'    => isset( $step['processed'] ) ? (int) $step['processed'] : 0,
			'done'     => ! empty( $step['done'] ),
			'progress' => isset( $step['progress'] ) ? (int) $step['progress'] : 0,
			'total'    => isset( $step['total'] ) ? (int) $step['total'] : 0,
			'message'  => __( 'Plugin signatures refreshed.', 'tso-stack-inspector' ),
		)
	);
}
add_action( 'wp_ajax_tsosi_refresh_profiles', 'tsosi_ajax_refresh_profiles' );

/**
 * AJAX: build part of the plugin profile cache (time-boxed; call until done).
 *
 * @return void
 */
function tsosi_ajax_profiles_warm() {
	tsosi_ajax_require_manage_options();
	wp_send_json_success( tsosi_profiles_warm_step() );
}
add_action( 'wp_ajax_tsosi_profiles_warm', 'tsosi_ajax_profiles_warm' );
