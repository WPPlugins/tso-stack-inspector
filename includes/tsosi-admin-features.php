<?php
/**
 * Additional admin tabs and AJAX: settings, theme, compare, history, cache.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valid admin tab slugs.
 *
 * @return string[]
 */
function tsosi_admin_tab_slugs() {
	return array( 'plugin', 'shortcode', 'block', 'replace', 'orphans', 'theme', 'compare', 'inactive', 'inventory', 'history', 'settings' );
}

/**
 * Save scan settings from POST.
 *
 * @return void
 */
function tsosi_admin_handle_settings_save() {
	if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! tsosi_admin_post_is_set( 'tsosi_save_settings' ) ) {
		return;
	}
	$page = tsosi_get_admin_query_arg( 'page' );
	if ( 'tso-stack-inspector' !== $page ) {
		return;
	}

	tsosi_require_admin_form_nonce();

	$statuses = tsosi_get_admin_post_array( 'tsosi_post_statuses' );

	tsosi_update_scan_settings(
		array(
			'post_statuses'                => $statuses,
			'include_reusable_blocks'      => tsosi_get_admin_post_checkbox( 'tsosi_include_reusable_blocks' ),
			'include_widgets'              => tsosi_get_admin_post_checkbox( 'tsosi_include_widgets' ),
			'include_menus'                => tsosi_get_admin_post_checkbox( 'tsosi_include_menus' ),
			'include_non_autoload_options' => tsosi_get_admin_post_checkbox( 'tsosi_include_non_autoload_options' ),
			'include_user_meta'            => tsosi_get_admin_post_checkbox( 'tsosi_include_user_meta' ),
			'include_term_meta'            => tsosi_get_admin_post_checkbox( 'tsosi_include_term_meta' ),
			'include_comment_meta'         => tsosi_get_admin_post_checkbox( 'tsosi_include_comment_meta' ),
			'include_theme_mods'           => tsosi_get_admin_post_checkbox( 'tsosi_include_theme_mods' ),
			'history_max'                  => absint( tsosi_get_admin_post_text( 'tsosi_history_max', (string) TSOSI_SCAN_HISTORY_MAX_DEFAULT ) ),
			'ignore_tokens'                => tsosi_sanitize_ignore_tokens( tsosi_get_admin_post_textarea( 'tsosi_ignore_tokens' ) ),
		)
	);

	wp_safe_redirect(
		add_query_arg(
			array(
				'page'        => 'tso-stack-inspector',
				'tab'         => 'settings',
				'tsosi_saved' => '1',
			),
			admin_url( 'admin.php' )
		)
	);
	exit;
}
add_action( 'admin_init', 'tsosi_admin_handle_settings_save' );

/**
 * Shared help text: what plugin signatures are.
 *
 * @return string
 */
function tsosi_admin_signatures_help_text() {
	return __( 'Signatures are patterns read from each plugin\'s PHP files: shortcode tags, Gutenberg block names, and common meta/option prefixes. They are cached for 24 hours. Refresh after installing or updating plugins so scans use up-to-date needles.', 'tso-stack-inspector' );
}

/**
 * Admin echo help.
 *
 * @param string $text Help paragraph (already translated).
 * @return void
 */
function tsosi_admin_echo_help( $text ) {
	echo '<p class="description tsosi-field-help">' . esc_html( $text ) . '</p>';
}

/**
 * Cache status bar above tabs.
 *
 * @param array|null $cleaner_cta Optional Options Cleaner call-to-action (url, label).
 *
 * @return void
 */
function tsosi_admin_render_cache_bar( $cleaner_cta = null ) {
	$status = tsosi_scan_get_cache_status();
	$ready  = ! empty( $status['ready'] );
	echo '<div class="tsosi-cache-bar" id="tsosi-cache-bar" data-ready="' . ( $ready ? '1' : '0' ) . '">';
	echo '<div class="tsosi-cache-bar-main">';
	if ( $ready ) {
		echo '<span class="tsosi-cache-ready" id="tsosi-cache-status-text">';
		echo esc_html(
			__( 'Site index cached', 'tso-stack-inspector' )
		);
		if ( ! empty( $status['age_text'] ) ) {
			echo ' — ';
			echo esc_html(
				sprintf(
					/* translators: %s: human time diff */
					__( '%s ago', 'tso-stack-inspector' ),
					$status['age_text']
				)
			);
		}
		echo '</span> ';
	} else {
		echo '<span class="tsosi-cache-empty" id="tsosi-cache-status-text">';
		echo esc_html(
			__( 'Preparing site index in the background…', 'tso-stack-inspector' )
		);
		echo '</span> ';
	}
	echo '<button type="button" class="button button-small" id="tsosi-rebuild-cache">';
	echo esc_html( __( 'Rebuild index', 'tso-stack-inspector' ) );
	echo '</button>';
	echo '<details class="tsosi-cache-details"><summary>?</summary>';
	tsosi_admin_echo_help(
		__( 'The index is a local copy of posts, widgets, menus, and options. It is built in the background when you open this page (or when you scan), then reused until content changes. Rebuild forces a fresh read — useful after bulk imports or if results look outdated.', 'tso-stack-inspector' )
	);
	echo '</details>';
	echo '</div>';
	if ( null !== $cleaner_cta ) {
		echo '<div class="tsosi-cache-bar-cleaner">';
		echo '<a class="button button-small button-secondary" target="_blank" rel="noopener noreferrer" href="' . esc_url( $cleaner_cta['url'] ) . '">' . esc_html( $cleaner_cta['label'] ) . '</a>';
		echo '</div>';
	}
	echo '</div>';
}

/**
 * Render the body of one tab (shared by the full page and the AJAX tab loader).
 *
 * @param string                             $tab       Tab slug.
 * @param array<string,array<string,string>> $plugins   Installed plugins.
 * @param array<string,array<string,mixed>>  $profiles  Cached plugin profiles.
 * @param string                             $preselect Optional plugin file to preselect.
 * @return void
 */
function tsosi_admin_render_tab_body( $tab, $plugins, $profiles, $preselect = '' ) {
	if ( 'plugin' === $tab ) {
		tsosi_admin_render_plugin_tab( $plugins, $profiles, $preselect );
	} elseif ( 'shortcode' === $tab ) {
		tsosi_admin_render_shortcode_tab();
	} elseif ( 'block' === $tab ) {
		tsosi_admin_render_block_tab();
	} elseif ( 'replace' === $tab ) {
		tsosi_admin_render_replace_tab();
	} elseif ( 'orphans' === $tab ) {
		tsosi_admin_render_orphans_tab();
	} elseif ( 'theme' === $tab ) {
		tsosi_admin_render_theme_tab();
	} elseif ( 'compare' === $tab ) {
		tsosi_admin_render_compare_tab( $plugins );
	} elseif ( 'inactive' === $tab ) {
		tsosi_admin_render_inactive_tab( $plugins );
	} elseif ( 'history' === $tab ) {
		tsosi_admin_render_history_tab();
	} elseif ( 'settings' === $tab ) {
		tsosi_admin_render_settings_tab();
	} else {
		tsosi_admin_render_inventory_tab( $profiles );
	}
}

/**
 * AJAX: return one tab's HTML so the tabs switch without a full wp-admin reload.
 * Falls back (error) when the signature cache is cold; the browser then navigates normally.
 *
 * @return void
 */
function tsosi_ajax_load_tab() {
	tsosi_ajax_require_manage_options();

	$tab = sanitize_key( tsosi_get_ajax_post_text( 'tab' ) );
	if ( ! in_array( $tab, tsosi_admin_tab_slugs(), true ) ) {
		wp_send_json_error( array( 'message' => __( 'Unknown tab.', 'tso-stack-inspector' ) ) );
	}

	$profiles = tsosi_get_cached_plugin_profiles();
	if ( null === $profiles ) {
		wp_send_json_error(
			array(
				'code'    => 'cold',
				'message' => __( 'Plugin signatures are not ready.', 'tso-stack-inspector' ),
			)
		);
	}

	ob_start();
	tsosi_admin_render_tab_body( $tab, tsosi_get_installed_plugins(), $profiles, '' );
	$html = (string) ob_get_clean();

	wp_send_json_success(
		array(
			'tab'  => $tab,
			'html' => $html,
		)
	);
}
add_action( 'wp_ajax_tsosi_load_tab', 'tsosi_ajax_load_tab' );

/**
 * Human label for a post status slug.
 *
 * WordPress already translates the labels of its own statuses in every language;
 * "inherit" has no public label there, so it uses this plugin's text.
 *
 * @param string $status Post status slug.
 * @return string
 */
function tsosi_admin_post_status_label( $status ) {
	$status = (string) $status;
	// Plugin catalog first: WordPress core labels follow the site language, not the plugin's.
	switch ( $status ) {
		case 'publish':
			return _x( 'Published', 'Post status', 'tso-stack-inspector' );
		case 'draft':
			return _x( 'Draft', 'Post status', 'tso-stack-inspector' );
		case 'pending':
			return _x( 'Pending', 'Post status', 'tso-stack-inspector' );
		case 'future':
			return _x( 'Scheduled', 'Post status', 'tso-stack-inspector' );
		case 'private':
			return _x( 'Private', 'Post status', 'tso-stack-inspector' );
		case 'inherit':
			return _x( 'Inherit', 'Post status', 'tso-stack-inspector' );
	}
	$object = get_post_status_object( $status );
	if ( $object && ! empty( $object->label ) && '_builtin' !== $object->label ) {
		return (string) $object->label;
	}
	return $status;
}

/**
 * Admin render settings tab.
 *
 * @return void
 */
function tsosi_admin_render_settings_tab() {
	$settings = tsosi_get_scan_settings();
	$statuses = array( 'publish', 'draft', 'pending', 'future', 'private', 'inherit' );
	$saved    = '1' === tsosi_get_admin_query_arg( 'tsosi_saved' );

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Scan settings', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Choose what content Stack Inspector reads when you run a scan. Only checked items are searched for shortcodes, blocks, and matching meta/option prefixes.', 'tso-stack-inspector' )
	);
	if ( $saved ) {
		echo '<div class="notice notice-success inline"><p>';
		echo esc_html( __( 'Settings saved.', 'tso-stack-inspector' ) );
		echo '</p></div>';
	}
	echo '<form method="post" action="' . esc_url( admin_url( 'admin.php?page=tso-stack-inspector&tab=settings' ) ) . '">';
	wp_nonce_field( TSOSI_NONCE_FORM );
	echo '<input type="hidden" name="page" value="tso-stack-inspector" />';
	echo '<input type="hidden" name="tsosi_save_settings" value="1" />';

	echo '<fieldset class="tsosi-settings-group"><legend>' . esc_html( __( 'Post statuses', 'tso-stack-inspector' ) ) . '</legend>';
	tsosi_admin_echo_help(
		__( 'Which post statuses are included when scanning post content, templates, and post meta.', 'tso-stack-inspector' )
	);
	$status_help = array(
		'publish' => __( 'Published posts and pages visible on the site.', 'tso-stack-inspector' ),
		'draft'   => __( 'Drafts not yet published.', 'tso-stack-inspector' ),
		'pending' => __( 'Posts waiting for review.', 'tso-stack-inspector' ),
		'future'  => __( 'Scheduled posts with a future date.', 'tso-stack-inspector' ),
		'private' => __( 'Private posts (admin-only visibility).', 'tso-stack-inspector' ),
		'inherit' => __( "Content types that inherit their parent's status (e.g. attachments). Site Editor templates, template parts, navigation and reusable blocks are always scanned, whatever you check here.", 'tso-stack-inspector' ),
	);
	foreach ( $statuses as $st ) {
		$checked = in_array( $st, (array) $settings['post_statuses'], true );
		echo '<div class="tsosi-settings-field">';
		echo '<label class="tsosi-check-row"><input type="checkbox" name="tsosi_post_statuses[]" value="' . esc_attr( $st ) . '"' . checked( $checked, true, false ) . ' /> ';
		echo '<strong>' . esc_html( tsosi_admin_post_status_label( $st ) ) . '</strong> <code>' . esc_html( $st ) . '</code></label>';
		if ( isset( $status_help[ $st ] ) ) {
			echo '<span class="description tsosi-settings-field-help">' . esc_html( $status_help[ $st ] ) . '</span>';
		}
		echo '</div>';
	}
	echo '</fieldset>';

	$flags = array(
		'include_reusable_blocks'      => array(
			'label' => __( 'Reusable blocks (FSE)', 'tso-stack-inspector' ),
			'help'  => __( 'Search wp_block posts and editor patterns that may embed shortcodes or blocks site-wide.', 'tso-stack-inspector' ),
		),
		'include_widgets'              => array(
			'label' => __( 'Widgets and autoload options', 'tso-stack-inspector' ),
			'help'  => __( 'Search widget settings and small autoloaded wp_options rows (serialized text where shortcodes/blocks may hide).', 'tso-stack-inspector' ),
		),
		'include_menus'                => array(
			'label' => __( 'Navigation menus', 'tso-stack-inspector' ),
			'help'  => __( 'Search menu item titles and descriptions in every registered nav menu.', 'tso-stack-inspector' ),
		),
		'include_non_autoload_options' => array(
			'label' => __( 'Non-autoload wp_options (by prefix)', 'tso-stack-inspector' ),
			'help'  => __( 'When scanning by plugin, also match large option rows whose names start with the plugin prefix (not loaded on every page load).', 'tso-stack-inspector' ),
		),
		'include_user_meta'            => array(
			'label' => __( 'User meta (by prefix)', 'tso-stack-inspector' ),
			'help'  => __( 'Find usermeta keys starting with the plugin/theme prefix (membership, custom profile fields, etc.).', 'tso-stack-inspector' ),
		),
		'include_term_meta'            => array(
			'label' => __( 'Term meta (by prefix)', 'tso-stack-inspector' ),
			'help'  => __( 'Find termmeta keys on categories, tags, and other taxonomies matching the prefix.', 'tso-stack-inspector' ),
		),
		'include_comment_meta'         => array(
			'label' => __( 'Comment meta (by prefix)', 'tso-stack-inspector' ),
			'help'  => __( 'Find commentmeta keys left by plugins on comments/reviews.', 'tso-stack-inspector' ),
		),
		'include_theme_mods'           => array(
			'label' => __( 'Theme mods (Customizer)', 'tso-stack-inspector' ),
			'help'  => __( 'Search Customizer values saved as theme_mods (widgets in customizer, embeds in theme settings). A "Theme" scan always checks that theme\'s own theme_mods regardless of this setting.', 'tso-stack-inspector' ),
		),
	);
	echo '<fieldset class="tsosi-settings-group"><legend>' . esc_html( __( 'Include in scan', 'tso-stack-inspector' ) ) . '</legend>';
	foreach ( $flags as $key => $item ) {
		echo '<div class="tsosi-settings-field">';
		echo '<label class="tsosi-check-row"><input type="checkbox" name="tsosi_' . esc_attr( $key ) . '" value="1"' . checked( ! empty( $settings[ $key ] ), true, false ) . ' /> ';
		echo esc_html( $item['label'] ) . '</label>';
		echo '<span class="description tsosi-settings-field-help">' . esc_html( $item['help'] ) . '</span>';
		echo '</div>';
	}
	echo '</fieldset>';

	echo '<fieldset class="tsosi-settings-group"><legend>' . esc_html( __( 'Scan history', 'tso-stack-inspector' ) ) . '</legend>';
	echo '<div class="tsosi-settings-field">';
	echo '<label for="tsosi_history_max">' . esc_html( __( 'Maximum saved scans', 'tso-stack-inspector' ) ) . '</label> ';
	echo '<input type="number" class="small-text" id="tsosi_history_max" name="tsosi_history_max" min="1" max="' . esc_attr( (string) TSOSI_SCAN_HISTORY_MAX_HARD ) . '" value="' . esc_attr( (string) (int) ( $settings['history_max'] ?? TSOSI_SCAN_HISTORY_MAX_DEFAULT ) ) . '" />';
	echo '<span class="description tsosi-settings-field-help">' . esc_html(
		sprintf(
			/* translators: %d: hard maximum */
			__( 'When the limit is reached, the oldest entries (and their files) are deleted automatically. Range: 1–%d. Default: 20.', 'tso-stack-inspector' ),
			TSOSI_SCAN_HISTORY_MAX_HARD
		)
	) . '</span>';
	echo '</div></fieldset>';

	$ignore_text = implode( "\n", (array) ( $settings['ignore_tokens'] ?? array() ) );
	echo '<fieldset class="tsosi-settings-group"><legend>' . esc_html( __( 'Ignore list', 'tso-stack-inspector' ) ) . '</legend>';
	echo '<div class="tsosi-settings-field">';
	echo '<label for="tsosi_ignore_tokens">' . esc_html( __( 'Hide these matches', 'tso-stack-inspector' ) ) . '</label>';
	echo '<textarea class="large-text code" id="tsosi_ignore_tokens" name="tsosi_ignore_tokens" rows="6" cols="50">';
	echo esc_textarea( $ignore_text );
	echo '</textarea>';
	echo '<span class="description tsosi-settings-field-help">' . esc_html(
		__(
			'One shortcode tag, block name, or meta/option key per line. Matching scan rows, orphans, and inactive-plugin traces are hidden. Prefixes match from the start (e.g. _tsotab hides _tsotab_view_count). Everything after a # is a comment (a whole line or the end of a line).',
			'tso-stack-inspector'
		)
	) . '</span>';
	echo '</div></fieldset>';

	echo '<p><button type="submit" class="button button-primary">';
	echo esc_html( __( 'Save settings', 'tso-stack-inspector' ) );
	echo '</button></p></form></div>';
}

/**
 * Admin render theme tab.
 *
 * @return void
 */
function tsosi_admin_render_theme_tab() {
	$active      = wp_get_theme();
	$active_slug = (string) $active->get_stylesheet();
	$themes      = wp_get_themes();
	uksort(
		$themes,
		function ( $a, $b ) use ( $active_slug ) {
			if ( $a === $active_slug ) {
				return -1;
			}
			if ( $b === $active_slug ) {
				return 1;
			}
			return strcasecmp( $a, $b );
		}
	);

	$selected = $active_slug;
	$profile  = tsosi_build_theme_profile( $selected );

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Theme scan', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Search the whole site for shortcodes, blocks, and meta/option prefixes associated with a theme. The active theme is selected by default; you can also pick an inactive (installed) theme — for example before switching back to a child theme or removing an old one.', 'tso-stack-inspector' )
	);

	echo '<div class="tsosi-form-row tsosi-form-row-block">';
	echo '<label for="tsosi-theme-stylesheet">' . esc_html( __( 'Theme', 'tso-stack-inspector' ) ) . '</label>';
	echo '<select id="tsosi-theme-stylesheet" class="tsosi-theme-select">';
	foreach ( $themes as $stylesheet => $theme ) {
		if ( ! $theme instanceof WP_Theme ) {
			continue;
		}
		$name      = (string) $theme->get( 'Name' );
		$label     = $name;
		$is_active = ( $stylesheet === $active_slug );
		if ( $is_active ) {
			$label .= ' (' . __( 'active', 'tso-stack-inspector' ) . ')';
		} else {
			$label .= ' (' . __( 'inactive', 'tso-stack-inspector' ) . ')';
		}
		echo '<option value="' . esc_attr( $stylesheet ) . '"' . selected( $selected, $stylesheet, false ) . '>' . esc_html( $label ) . '</option>';
	}
	echo '</select></div>';

	echo '<div id="tsosi-theme-profile" class="tsosi-theme-profile" data-active-stylesheet="' . esc_attr( $active_slug ) . '">';
	echo '<p class="description" id="tsosi-theme-profile-intro">' . esc_html(
		__( 'Signatures detected in the selected theme\'s files (used as scan needles):', 'tso-stack-inspector' )
	) . '</p>';
	echo '<ul class="tsosi-tag-list" id="tsosi-theme-profile-list">';
	$theme_profile_join = static function ( $items ) {
		$joined = implode( ', ', (array) $items );
		return '' !== $joined ? $joined : '—';
	};
	echo '<li>' . esc_html( __( 'Shortcodes', 'tso-stack-inspector' ) ) . ': <code>' . esc_html( $theme_profile_join( $profile['shortcodes'] ) ) . '</code></li>';
	echo '<li>' . esc_html( __( 'Blocks', 'tso-stack-inspector' ) ) . ': <code>' . esc_html( $theme_profile_join( $profile['blocks'] ) ) . '</code></li>';
	echo '<li>' . esc_html( __( 'Meta prefixes', 'tso-stack-inspector' ) ) . ': <code>' . esc_html( $theme_profile_join( $profile['meta_prefixes'] ) ) . '</code></li>';
	// tsosi_build_theme_profile() always sets an option_prefixes entry for
	// "theme_mods_{stylesheet}", searched unconditionally regardless of the
	// "include_theme_mods" setting -- omitting it here would show an all-dash "nothing
	// to search for" preview for a theme with no shortcodes/blocks/meta, even though the
	// scan still checks (and can match) theme_mods.
	echo '<li>' . esc_html( __( 'Option prefixes', 'tso-stack-inspector' ) ) . ': <code>' . esc_html( $theme_profile_join( $profile['option_prefixes'] ) ) . '</code></li>';
	echo '</ul>';
	echo '<p class="description" id="tsosi-theme-profile-note">' . esc_html(
		__( 'The preview below updates when you pick another theme. The scan searches the whole site for the selected theme\'s signatures.', 'tso-stack-inspector' )
	) . '</p>';
	echo '</div>';

	echo '<button type="button" class="button button-primary tsosi-start-scan" data-mode="theme">';
	echo esc_html( __( 'Start scan', 'tso-stack-inspector' ) ) . '</button>';
	echo '</div>';
}

/**
 * Admin render compare tab.
 *
 * @param array<string,array<string,string>> $plugins Plugins list.
 * @return void
 */
function tsosi_admin_render_compare_tab( $plugins ) {
	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Compare plugins', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Compares the signatures of two plugins side by side and shows which shortcodes, blocks, and prefixes they share. Useful before migrations (e.g. Contact Form 7 → another form plugin), when two plugins overlap, or to see if uninstalling one would break content that still depends on shared tags.', 'tso-stack-inspector' )
	);
	echo '<div class="tsosi-form-row">';
	echo '<label for="tsosi-compare-a">' . esc_html( __( 'Plugin A', 'tso-stack-inspector' ) ) . '</label>';
	echo '<select id="tsosi-compare-a"><option value="">—</option>';
	foreach ( $plugins as $file => $header ) {
		echo '<option value="' . esc_attr( $file ) . '">' . esc_html( (string) ( $header['Name'] ?? $file ) ) . '</option>';
	}
	echo '</select>';
	echo '<label for="tsosi-compare-b">' . esc_html( __( 'Plugin B', 'tso-stack-inspector' ) ) . '</label>';
	echo '<select id="tsosi-compare-b"><option value="">—</option>';
	foreach ( $plugins as $file => $header ) {
		echo '<option value="' . esc_attr( $file ) . '">' . esc_html( (string) ( $header['Name'] ?? $file ) ) . '</option>';
	}
	echo '</select>';
	echo '<button type="button" class="button button-primary" id="tsosi-run-compare">';
	echo esc_html( __( 'Compare', 'tso-stack-inspector' ) );
	echo '</button></div>';
	echo '<div id="tsosi-compare-results" class="tsosi-compare-results" hidden></div></div>';
}

/**
 * Replace tab (dry-run + apply for shortcodes/blocks in post content).
 *
 * @return void
 */
function tsosi_admin_render_replace_tab() {
	$kind = tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_REPLACE_KIND, 'shortcode' );
	$kind = 'block' === $kind ? 'block' : 'shortcode';
	$from = tsosi_get_admin_query_arg( TSOSI_ADMIN_QUERY_REPLACE_FROM );
	$from = 'block' === $kind ? tsosi_sanitize_block_name( $from ) : tsosi_sanitize_shortcode_tag( $from );

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Replace in content', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Dry-run first: preview which posts/pages/templates would change. Then apply in small batches. Only edits post_content (not widgets or options). Always keep a backup.', 'tso-stack-inspector' )
	);

	echo '<div class="tsosi-form-row">';
	echo '<label for="tsosi-replace-kind">' . esc_html( __( 'Type', 'tso-stack-inspector' ) ) . '</label>';
	echo '<select id="tsosi-replace-kind">';
	echo '<option value="shortcode"' . selected( $kind, 'shortcode', false ) . '>' . esc_html( _x( 'shortcode', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '<option value="block"' . selected( $kind, 'block', false ) . '>' . esc_html( _x( 'block', 'content type filter', 'tso-stack-inspector' ) ) . '</option>';
	echo '</select></div>';

	echo '<div class="tsosi-form-row">';
	echo '<label for="tsosi-replace-from">' . esc_html( __( 'Find', 'tso-stack-inspector' ) ) . '</label>';
	echo '<input type="text" id="tsosi-replace-from" class="regular-text" placeholder="contact-form-7" value="' . esc_attr( $from ) . '" />';
	echo '</div>';

	echo '<div class="tsosi-form-row">';
	echo '<label for="tsosi-replace-to">' . esc_html( __( 'Replace with', 'tso-stack-inspector' ) ) . '</label>';
	echo '<input type="text" id="tsosi-replace-to" class="regular-text" placeholder="new-form" />';
	echo '</div>';

	echo '<div class="tsosi-form-row">';
	echo '<button type="button" class="button button-primary" id="tsosi-replace-preview">';
	echo esc_html( __( 'Preview (dry-run)', 'tso-stack-inspector' ) );
	echo '</button> ';
	echo '<button type="button" class="button" id="tsosi-replace-apply" disabled>';
	echo esc_html( __( 'Apply to listed posts', 'tso-stack-inspector' ) );
	echo '</button></div>';

	echo '<div id="tsosi-replace-status" class="description" aria-live="polite"></div>';
	echo '<div id="tsosi-replace-results" class="tsosi-replace-results" hidden></div>';

	$backups = array_reverse( tsosi_replace_backup_get_index() );
	echo '<h3>' . esc_html( __( 'Recent replace backups (undo)', 'tso-stack-inspector' ) ) . '</h3>';
	tsosi_admin_echo_help(
		__( 'Each apply stores the previous post_content for ~48 hours under uploads. You can restore those posts with Undo.', 'tso-stack-inspector' )
	);
	if ( empty( $backups ) ) {
		echo '<p class="description">' . esc_html( __( 'No replace backups yet.', 'tso-stack-inspector' ) ) . '</p>';
	} else {
		echo '<table class="widefat striped" id="tsosi-replace-backups"><thead><tr>';
		echo '<th>' . esc_html( __( 'When', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Change', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Posts', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th></th></tr></thead><tbody>';
		foreach ( $backups as $b ) {
			if ( ! is_array( $b ) ) {
				continue;
			}
			$when = ! empty( $b['saved_at'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $b['saved_at'] ) : '—';
			$chg  = (string) ( $b['from'] ?? '' ) . ' → ' . (string) ( $b['to'] ?? '' );
			echo '<tr data-backup-id="' . esc_attr( (string) ( $b['id'] ?? '' ) ) . '">';
			echo '<td>' . esc_html( $when ) . '</td>';
			echo '<td><code>' . esc_html( $chg ) . '</code></td>';
			echo '<td>' . esc_html( (string) (int) ( $b['count'] ?? 0 ) ) . '</td>';
			echo '<td><button type="button" class="button button-small tsosi-replace-undo" data-id="' . esc_attr( (string) ( $b['id'] ?? '' ) ) . '">';
			echo esc_html( __( 'Undo', 'tso-stack-inspector' ) );
			echo '</button></td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div>';
}

/**
 * Orphans tab UI.
 *
 * @return void
 */
function tsosi_admin_render_orphans_tab() {
	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Orphan shortcodes & blocks', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Looks for shortcodes and blocks still in editable content (posts, site templates, widgets, and navigation menus) that no currently active plugin registers. Useful after removing a plugin to see if any markup was left behind before you clean up or replace it. "Replace" is only offered when the tag also appears in a post/page/template -- Replace only edits post content, not widgets or menus.', 'tso-stack-inspector' )
	);
	echo '<p><button type="button" class="button button-primary" id="tsosi-run-orphans">';
	echo esc_html( __( 'Find orphans', 'tso-stack-inspector' ) );
	echo '</button> ';
	echo '<button type="button" class="button" id="tsosi-orphans-export" hidden>';
	echo esc_html( __( 'Export CSV', 'tso-stack-inspector' ) );
	echo '</button></p>';
	echo '<div id="tsosi-orphans-status" class="description" aria-live="polite"></div>';
	echo '<div id="tsosi-orphans-results" hidden></div>';
	echo '</div>';
}

/**
 * Inactive plugins audit tab.
 *
 * @param array<string,array<string,string>> $plugins Plugins.
 * @return void
 */
function tsosi_admin_render_inactive_tab( $plugins ) {
	$inactive = 0;
	foreach ( $plugins as $file => $header ) {
		if ( ! tsosi_is_plugin_active_file( $file ) ) {
			++$inactive;
		}
	}
	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Inactive plugins audit', 'tso-stack-inspector' ) ) . '</h2>';
	tsosi_admin_echo_help(
		__( 'Quickly check which deactivated plugins still leave shortcodes, blocks, or meta/option traces in the site. Uses the cached site index (fast). Sorted by risk.', 'tso-stack-inspector' )
	);

	echo '<p><strong>' . esc_html(
		sprintf(
			/* translators: %d: inactive plugin count */
			__( '%d inactive plugin(s) installed.', 'tso-stack-inspector' ),
			$inactive
		)
	) . '</strong></p>';

	echo '<p><button type="button" class="button button-primary" id="tsosi-run-inactive-audit">';
	echo esc_html( __( 'Audit inactive plugins', 'tso-stack-inspector' ) );
	echo '</button> ';
	echo '<button type="button" class="button" id="tsosi-inactive-export" hidden>';
	echo esc_html( __( 'Export CSV', 'tso-stack-inspector' ) );
	echo '</button></p>';
	echo '<div id="tsosi-inactive-audit-status" class="description" aria-live="polite"></div>';
	echo '<div id="tsosi-inactive-audit-results" class="tsosi-inactive-audit-results" hidden></div>';
	echo '</div>';
}

/**
 * Label for a history entry in select lists (date, target, match count).
 *
 * @param array<string,mixed> $entry History index row.
 * @return string
 */
function tsosi_admin_history_entry_option_label( $entry ) {
	if ( ! is_array( $entry ) ) {
		return '';
	}
	$when    = ! empty( $entry['saved_at'] )
		? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['saved_at'] )
		: '—';
	$label   = (string) ( $entry['label'] ?? '' );
	$count   = (int) ( $entry['result_count'] ?? 0 );
	$matches = sprintf(
		/* translators: %d: number of matches */
		__( '%d matches', 'tso-stack-inspector' ),
		$count
	);
	return trim( $when . ' — ' . $label . ' (' . $matches . ')' );
}

/**
 * Admin render history tab.
 *
 * @return void
 */
function tsosi_admin_render_history_tab() {
	$index = array_reverse( tsosi_scan_history_get_index() );
	$max   = tsosi_scan_history_get_max();

	echo '<div class="tsosi-panel">';
	echo '<h2>' . esc_html( __( 'Scan history', 'tso-stack-inspector' ) ) . '</h2>';
	echo '<p class="description">' . esc_html(
		sprintf(
			/* translators: %d: max history entries */
			__( 'Recent completed scans (stored under uploads). Up to %d entries are kept; older ones are removed automatically. You can also delete entries here.', 'tso-stack-inspector' ),
			$max
		)
	) . '</p>';

	if ( empty( $index ) ) {
		echo '<p>' . esc_html( __( 'No saved scans yet.', 'tso-stack-inspector' ) ) . '</p>';
	} else {
		echo '<p class="tsosi-history-toolbar">';
		echo '<button type="button" class="button" id="tsosi-clear-history">';
		echo esc_html( __( 'Clear all history', 'tso-stack-inspector' ) );
		echo '</button></p>';

		if ( count( $index ) >= 2 ) {
			echo '<div class="tsosi-history-diff-box">';
			echo '<h3>' . esc_html( __( 'Compare two scans', 'tso-stack-inspector' ) ) . '</h3>';
			echo '<p class="description">' . esc_html(
				__( 'Pick a newer scan (A) and an older one (B) to see what changed — matches added or removed between the two runs.', 'tso-stack-inspector' )
			) . '</p>';
			echo '<div class="tsosi-history-diff-form">';
			echo '<div class="tsosi-history-diff-field">';
			echo '<label for="tsosi-diff-a">' . esc_html( __( 'Newer scan (A)', 'tso-stack-inspector' ) ) . '</label>';
			echo '<select id="tsosi-diff-a" class="regular-text">';
			$i = 0;
			foreach ( $index as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
					continue;
				}
				echo '<option value="' . esc_attr( (string) $entry['id'] ) . '"' . selected( 0 === $i, true, false ) . '>';
				echo esc_html( tsosi_admin_history_entry_option_label( $entry ) );
				echo '</option>';
				++$i;
			}
			echo '</select></div>';
			echo '<div class="tsosi-history-diff-vs" aria-hidden="true">vs</div>';
			echo '<div class="tsosi-history-diff-field">';
			echo '<label for="tsosi-diff-b">' . esc_html( __( 'Older scan (B)', 'tso-stack-inspector' ) ) . '</label>';
			echo '<select id="tsosi-diff-b" class="regular-text">';
			$i = 0;
			foreach ( $index as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
					continue;
				}
				echo '<option value="' . esc_attr( (string) $entry['id'] ) . '"' . selected( 1 === $i, true, false ) . '>';
				echo esc_html( tsosi_admin_history_entry_option_label( $entry ) );
				echo '</option>';
				++$i;
			}
			echo '</select></div>';
			echo '<div class="tsosi-history-diff-actions">';
			echo '<button type="button" class="button button-primary" id="tsosi-run-history-diff">';
			echo esc_html( __( 'Compare', 'tso-stack-inspector' ) );
			echo '</button></div>';
			echo '</div>';
			echo '<div id="tsosi-history-diff-results" class="tsosi-history-diff-results" hidden></div>';
			echo '</div>';
		}

		echo '<table class="widefat striped" id="tsosi-history-table"><thead><tr>';
		echo '<th>' . esc_html( __( 'When', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Target', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th>' . esc_html( __( 'Matches', 'tso-stack-inspector' ) ) . '</th>';
		echo '<th></th>';
		echo '</tr></thead><tbody>';
		foreach ( $index as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$when = ! empty( $entry['saved_at'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $entry['saved_at'] ) : '—';
			$id   = (string) ( $entry['id'] ?? '' );
			echo '<tr data-history-id="' . esc_attr( $id ) . '">';
			echo '<td>' . esc_html( $when ) . '</td>';
			echo '<td>' . esc_html( (string) ( $entry['label'] ?? '' ) ) . '</td>';
			echo '<td>' . esc_html( (string) (int) ( $entry['result_count'] ?? 0 ) ) . '</td>';
			echo '<td class="tsosi-history-actions">';
			echo '<button type="button" class="button button-small tsosi-load-history" data-id="' . esc_attr( $id ) . '">';
			echo esc_html( __( 'View', 'tso-stack-inspector' ) );
			echo '</button> ';
			echo '<button type="button" class="button button-small button-link-delete tsosi-delete-history" data-id="' . esc_attr( $id ) . '">';
			echo esc_html( __( 'Delete', 'tso-stack-inspector' ) );
			echo '</button></td></tr>';
		}
		echo '</tbody></table>';
	}
	echo '</div>';
}

/**
 * AJAX: cancel scan.
 *
 * @return void
 */
function tsosi_ajax_scan_cancel() {
	tsosi_ajax_require_manage_options();
	tsosi_scan_job_cancel();
	wp_send_json_success(
		array(
			'message' => __( 'Scan cancelled.', 'tso-stack-inspector' ),
		)
	);
}
add_action( 'wp_ajax_tsosi_scan_cancel', 'tsosi_ajax_scan_cancel' );

/**
 * AJAX: flush content cache.
 *
 * @return void
 */
function tsosi_ajax_rebuild_cache() {
	tsosi_ajax_require_manage_options();
	tsosi_scan_job_cancel();
	tsosi_index_job_cancel();
	tsosi_scan_rebuild_content_cache();
	$start = tsosi_index_job_start( true );
	if ( is_wp_error( $start ) ) {
		wp_send_json_error(
			array(
				'code'    => $start->get_error_code(),
				'message' => $start->get_error_message(),
			),
			500
		);
	}
	wp_send_json_success( $start );
}
add_action( 'wp_ajax_tsosi_rebuild_cache', 'tsosi_ajax_rebuild_cache' );

/**
 * AJAX: start batched site-index build.
 *
 * @return void
 */
function tsosi_ajax_index_start() {
	tsosi_ajax_require_manage_options();
	$force = '1' === tsosi_get_ajax_post_text( 'force' );
	$start = tsosi_index_job_start( $force );
	if ( is_wp_error( $start ) ) {
		wp_send_json_error(
			array(
				'code'    => $start->get_error_code(),
				'message' => $start->get_error_message(),
			)
		);
	}
	wp_send_json_success( $start );
}
add_action( 'wp_ajax_tsosi_index_start', 'tsosi_ajax_index_start' );

/**
 * AJAX: one site-index batch.
 *
 * @return void
 */
function tsosi_ajax_index_step() {
	tsosi_ajax_require_manage_options();
	$step = tsosi_index_job_step();
	if ( is_wp_error( $step ) ) {
		wp_send_json_error(
			array(
				'code'    => $step->get_error_code(),
				'message' => $step->get_error_message(),
			)
		);
	}
	wp_send_json_success( $step );
}
add_action( 'wp_ajax_tsosi_index_step', 'tsosi_ajax_index_step' );

/**
 * AJAX: theme signature preview for admin tab.
 *
 * @return void
 */
function tsosi_ajax_theme_profile() {
	tsosi_ajax_require_manage_options();

	$theme_raw  = tsosi_get_ajax_post_text( 'theme' );
	$stylesheet = tsosi_sanitize_theme_stylesheet(
		'' !== $theme_raw ? $theme_raw : wp_get_theme()->get_stylesheet()
	);
	if ( '' === $stylesheet ) {
		wp_send_json_error( array( 'message' => __( 'Select a valid theme.', 'tso-stack-inspector' ) ) );
	}

	$profile = tsosi_build_theme_profile( $stylesheet );
	wp_send_json_success(
		array(
			'shortcodes'    => array_values( (array) ( $profile['shortcodes'] ?? array() ) ),
			'blocks'        => array_values( (array) ( $profile['blocks'] ?? array() ) ),
			'meta_prefixes' => array_values( (array) ( $profile['meta_prefixes'] ?? array() ) ),
		)
	);
}
add_action( 'wp_ajax_tsosi_theme_profile', 'tsosi_ajax_theme_profile' );

/**
 * AJAX: compare two plugins.
 *
 * @return void
 */
function tsosi_ajax_compare_plugins() {
	tsosi_ajax_require_manage_options();
	$a = tsosi_sanitize_plugin_file( tsosi_get_ajax_post_text( 'plugin_a' ) );
	$b = tsosi_sanitize_plugin_file( tsosi_get_ajax_post_text( 'plugin_b' ) );
	if ( '' === $a || '' === $b ) {
		wp_send_json_error( array( 'message' => __( 'Select two plugins.', 'tso-stack-inspector' ) ) );
	}
	wp_send_json_success( tsosi_compare_plugin_profiles( $a, $b ) );
}
add_action( 'wp_ajax_tsosi_compare_plugins', 'tsosi_ajax_compare_plugins' );

/**
 * AJAX: load history entry.
 *
 * @return void
 */
function tsosi_ajax_load_history() {
	tsosi_ajax_require_manage_options();
	$id   = tsosi_get_ajax_post_text( 'history_id' );
	$data = tsosi_scan_history_load( $id );
	if ( ! is_array( $data ) ) {
		wp_send_json_error( array( 'message' => __( 'History entry not found.', 'tso-stack-inspector' ) ) );
	}
	wp_send_json_success( $data );
}
add_action( 'wp_ajax_tsosi_load_history', 'tsosi_ajax_load_history' );

/**
 * AJAX: delete one history entry.
 *
 * @return void
 */
function tsosi_ajax_delete_history() {
	tsosi_ajax_require_manage_options();
	$id = tsosi_get_ajax_post_text( 'history_id' );
	if ( ! tsosi_scan_history_delete( $id ) ) {
		wp_send_json_error(
			array(
				'message' => __( 'History entry not found.', 'tso-stack-inspector' ),
			)
		);
	}
	wp_send_json_success(
		array(
			'message' => __( 'History entry deleted.', 'tso-stack-inspector' ),
		)
	);
}
add_action( 'wp_ajax_tsosi_delete_history', 'tsosi_ajax_delete_history' );

/**
 * AJAX: clear all history.
 *
 * @return void
 */
function tsosi_ajax_clear_history() {
	tsosi_ajax_require_manage_options();
	tsosi_scan_history_delete_all();
	wp_send_json_success(
		array(
			'message' => __( 'All scan history cleared.', 'tso-stack-inspector' ),
		)
	);
}
add_action( 'wp_ajax_tsosi_clear_history', 'tsosi_ajax_clear_history' );

/**
 * AJAX: audit inactive plugins against site index.
 *
 * @return void
 */
function tsosi_ajax_audit_inactive() {
	tsosi_ajax_require_manage_options();

	$result = tsosi_audit_inactive_plugins();
	if ( is_wp_error( $result ) ) {
		wp_send_json_error(
			array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			)
		);
	}

	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_audit_inactive', 'tsosi_ajax_audit_inactive' );

/**
 * AJAX: dry-run replace preview.
 *
 * @return void
 */
function tsosi_ajax_replace_preview() {
	tsosi_ajax_require_manage_options();
	$kind   = tsosi_get_ajax_post_text( 'kind', 'shortcode' );
	$from   = tsosi_get_ajax_post_text( 'from' );
	$to     = tsosi_get_ajax_post_text( 'to' );
	$result = tsosi_replace_preview( $kind, $from, $to );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_replace_preview', 'tsosi_ajax_replace_preview' );

/**
 * AJAX: apply replace batch.
 *
 * @return void
 */
function tsosi_ajax_replace_apply() {
	tsosi_ajax_require_manage_options();
	$kind      = tsosi_get_ajax_post_text( 'kind', 'shortcode' );
	$from      = tsosi_get_ajax_post_text( 'from' );
	$to        = tsosi_get_ajax_post_text( 'to' );
	$raw       = tsosi_get_ajax_post_text( 'post_ids' );
	$ids       = array_filter( array_map( 'absint', explode( ',', $raw ) ) );
	$backup_id = tsosi_get_ajax_post_text( 'backup_id' );
	$result    = tsosi_replace_apply( $kind, $from, $to, $ids, $backup_id );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_replace_apply', 'tsosi_ajax_replace_apply' );

/**
 * AJAX: undo a replace backup.
 *
 * @return void
 */
function tsosi_ajax_replace_undo() {
	tsosi_ajax_require_manage_options();
	$id     = tsosi_get_ajax_post_text( 'backup_id' );
	$result = tsosi_replace_backup_undo( $id );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_replace_undo', 'tsosi_ajax_replace_undo' );

/**
 * AJAX: find orphan shortcodes/blocks.
 *
 * @return void
 */
function tsosi_ajax_find_orphans() {
	tsosi_ajax_require_manage_options();
	$result = tsosi_orphans_find();
	if ( is_wp_error( $result ) ) {
		wp_send_json_error(
			array(
				'code'    => $result->get_error_code(),
				'message' => $result->get_error_message(),
			)
		);
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_find_orphans', 'tsosi_ajax_find_orphans' );

/**
 * AJAX: diff two history entries.
 *
 * @return void
 */
function tsosi_ajax_history_diff() {
	tsosi_ajax_require_manage_options();
	$a      = tsosi_get_ajax_post_text( 'id_a' );
	$b      = tsosi_get_ajax_post_text( 'id_b' );
	$result = tsosi_scan_history_diff( $a, $b );
	if ( is_wp_error( $result ) ) {
		wp_send_json_error( array( 'message' => $result->get_error_message() ) );
	}
	wp_send_json_success( $result );
}
add_action( 'wp_ajax_tsosi_history_diff', 'tsosi_ajax_history_diff' );

/**
 * AJAX: poll background scan.
 *
 * @return void
 */
function tsosi_ajax_scan_poll() {
	tsosi_ajax_require_manage_options();
	$done = tsosi_background_get_completed_result();
	if ( is_array( $done ) ) {
		wp_send_json_success( $done );
	}
	$progress = tsosi_background_get_progress();
	if ( is_array( $progress ) ) {
		wp_send_json_success( $progress );
	}
	wp_send_json_success(
		array(
			'done'       => false,
			'background' => false,
		)
	);
}
add_action( 'wp_ajax_tsosi_scan_poll', 'tsosi_ajax_scan_poll' );
