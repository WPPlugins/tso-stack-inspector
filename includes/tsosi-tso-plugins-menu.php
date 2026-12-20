<?php
/**
 * Shared TSO Plugins parent menu + branded hub + Stack Inspector submenu.
 *
 * Idempotent parent slug `tso-plugins` at position 81.1. Full branded hub matches the
 * Link Inspector reference. WP keeps one callback for the parent slug — first
 * `add_menu_page` wins unless a later branded plugin re-binds with a hub
 * version >= `$GLOBALS['tsoplugins_hub_version']` (see claim @ admin_menu 999).
 *
 * Bump TSOSI_TSO_PLUGINS_HUB_VERSION whenever hub UX changes so this copy
 * can reclaim the page from older stubs/siblings.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Branded hub UI version for multi-plugin binding.
 *
 * Shared convention: `$GLOBALS['tsoplugins_hub_version']` (prefix ≥ 5 chars).
 * Highest version wins the late claim of `toplevel_page_tso-plugins`.
 */
if ( ! defined( 'TSOSI_TSO_PLUGINS_HUB_VERSION' ) ) {
	define( 'TSOSI_TSO_PLUGINS_HUB_VERSION', 4 );
}

/**
 * Canonical admin URL for this plugin’s screens (under TSO Plugins).
 *
 * @param array<string,scalar|array> $args Optional query args (page defaults to main list).
 * @return string
 */
function tsosi_admin_page_url( $args = array() ) {
	if ( ! is_array( $args ) ) {
		$args = array();
	}
	if ( ! isset( $args['page'] ) ) {
		$args['page'] = 'tso-stack-inspector';
	}

	// Keep paginate_links()'s %#% token literal (urlencode_deep would break it).
	$paged_placeholder = null;
	if ( isset( $args['paged'] ) && '%#%' === $args['paged'] ) {
		$paged_placeholder = '%#%';
		unset( $args['paged'] );
	}

	$url = add_query_arg( urlencode_deep( $args ), admin_url( 'admin.php' ) );
	if ( null !== $paged_placeholder ) {
		$url = add_query_arg( 'paged', $paged_placeholder, $url );
	}
	return $url;
}

/**
 * Shared parent menu icon: PC mouse matching Tu Soporte Online logo.
 *
 * Full 20×20 viewBox (dashicon weight). White fill so the first paint matches
 * the other WordPress top-level icons; svg-painter.js still recolors later.
 * Precomputed data-URI avoids runtime base64_encode() (PHPCS discourages it).
 *
 * @return string Data-URI for add_menu_page.
 */
function tsosi_tso_plugins_menu_icon() {
	return 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCAyMCAyMCI+PHBhdGggZmlsbD0id2hpdGUiIGZpbGwtcnVsZT0iZXZlbm9kZCIgZD0iTTEwIC41QzYuMi41IDMuMiAzLjMgMy4yIDYuOHY1LjRjMCAzLjUgMyA2LjMgNi44IDYuM3M2LjgtMi44IDYuOC02LjNWNi44QzE2LjggMy4zIDEzLjguNSAxMCAuNXpNOS4xIDIuMmgxLjh2NS4ySDkuMVYyLjJ6bS00LjYgNi4zaDExdjEuMTVoLTExVjguNXoiLz48cGF0aCBmaWxsPSJub25lIiBzdHJva2U9IndoaXRlIiBzdHJva2Utd2lkdGg9IjEuNCIgc3Ryb2tlLWxpbmVjYXA9InJvdW5kIiBkPSJNMTAgMTguNmMxLjM1LjQ1IDIuOS4xNSAzLjgtLjg1Ii8+PC9zdmc+';
}

/**
 * Idempotent shared parent: TSO Plugins @ position 81.1.
 *
 * If the parent already exists, still records intent to claim via the late
 * re-bind (versioned). Creating the parent sets the shared hub version.
 *
 * @return void
 */
function tsosi_ensure_tso_plugins_parent() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	if ( ! empty( $GLOBALS['admin_page_hooks']['tso-plugins'] ) ) {
		return;
	}

	add_menu_page(
		'TSO Plugins',
		'TSO Plugins',
		'manage_options',
		'tso-plugins',
		'tsosi_render_tso_plugins_hub',
		tsosi_tso_plugins_menu_icon(),
		81.1
	);

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared hub version. Same key in every TSO plugin.
	$GLOBALS['tsoplugins_hub_version'] = (int) TSOSI_TSO_PLUGINS_HUB_VERSION;
}

/**
 * Hub submenu title: neutral grey mouse icon + label (no CSS needed).
 *
 * @return string Trusted HTML for the menu title.
 */
function tsosi_hub_menu_title_with_icon() {
	$icon = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Cpath fill='%23a7aaad' fill-rule='evenodd' d='M10 .5C6.2.5 3.2 3.3 3.2 6.8v5.4c0 3.5 3 6.3 6.8 6.3s6.8-2.8 6.8-6.3V6.8C16.8 3.3 13.8.5 10 .5zM9.1 2.2h1.8v5.2H9.1V2.2zm-4.6 6.3h11v1.15h-11V8.5z'/%3E%3Cpath fill='none' stroke='%23a7aaad' stroke-width='1.4' stroke-linecap='round' d='M10 18.6c1.35.45 2.9.15 3.8-.85'/%3E%3C/svg%3E";

	return '<img src="' . esc_attr( $icon ) . '" alt="" width="16" height="16" style="vertical-align:text-bottom;margin-right:6px"> ' . esc_html__( 'More plugins', 'tso-stack-inspector' );
}

/**
 * Rename the auto first submenu row to the hub label (EN source / CA catalog).
 *
 * @return void
 */
function tsosi_rename_tso_plugins_hub_submenu() {
	global $submenu;

	if ( empty( $submenu['tso-plugins'] ) || ! is_array( $submenu['tso-plugins'] ) ) {
		return;
	}

	foreach ( $submenu['tso-plugins'] as $index => $item ) {
		if ( isset( $item[2] ) && 'tso-plugins' === $item[2] ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Intentional hub submenu label.
			$submenu['tso-plugins'][ $index ][0] = tsosi_hub_menu_title_with_icon();
			break;
		}
	}
}

/**
 * Force the shared mouse icon on the parent menu item.
 *
 * @return void
 */
function tsosi_sync_tso_plugins_menu_icon() {
	global $menu;

	$icon = tsosi_tso_plugins_menu_icon();
	if ( ! is_array( $menu ) ) {
		return;
	}

	foreach ( $menu as $index => $item ) {
		if ( isset( $item[2] ) && 'tso-plugins' === $item[2] ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Shared TSO mouse icon contract.
			$menu[ $index ][6] = $icon;
			break;
		}
	}
}

/**
 * Pins the TSO Plugins top-level row to menu key `'81.1'` (below Settings).
 *
 * PHP truncates float array keys, so a late string-key move is required even
 * when add_menu_page was called with position 81.1. Runs at admin_menu 9999
 * so an earlier registrant cannot leave the item last.
 *
 * @return void
 */
function tsosi_pin_tso_plugins_menu_position() {
	global $menu;

	if ( ! is_array( $menu ) ) {
		return;
	}

	$found_key = null;
	$row       = null;
	foreach ( $menu as $key => $item ) {
		if ( ! is_array( $item ) || ! isset( $item[2] ) || 'tso-plugins' !== $item[2] ) {
			continue;
		}
		$found_key = $key;
		$row       = $item;
		break;
	}

	if ( null === $found_key || null === $row ) {
		return;
	}

	if ( '81.1' === (string) $found_key ) {
		return;
	}

	unset( $menu[ $found_key ] );
	// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Locked TSO Plugins position below Settings.
	$menu['81.1'] = $row;
}

/**
 * Reload translations for the shared hub.
 *
 * The hub follows the WordPress locale. The Stack Inspector screen keeps the
 * language chosen there: reloading the site locale on every admin page used to
 * paint that screen in Spanish while a Catalan choice was saved.
 *
 * @return void
 */
function tsosi_ensure_hub_textdomain() {
	if ( ! function_exists( 'tsosi_load_textdomain' ) ) {
		return;
	}
	tsosi_load_textdomain();
}

/**
 * Late re-bind: claim the branded hub when this plugin’s hub version wins.
 *
 * WordPress keeps one callback for slug `tso-plugins`. Stubs or older hubs that
 * registered first are replaced when this version is >= the bound version.
 *
 * @return void
 */
function tsosi_claim_tso_plugins_hub() {
	$mine  = (int) TSOSI_TSO_PLUGINS_HUB_VERSION;
	$bound = isset( $GLOBALS['tsoplugins_hub_version'] ) ? (int) $GLOBALS['tsoplugins_hub_version'] : 0;

	if ( $mine < $bound ) {
		return;
	}

	if ( empty( $GLOBALS['admin_page_hooks']['tso-plugins'] ) ) {
		return;
	}

	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Shared hub version. Same key in every TSO plugin.
	$GLOBALS['tsoplugins_hub_version'] = $mine;

	remove_all_actions( 'toplevel_page_tso-plugins' );
	add_action( 'toplevel_page_tso-plugins', 'tsosi_render_tso_plugins_hub' );

	tsosi_ensure_hub_textdomain();
	tsosi_sync_tso_plugins_menu_icon();
	tsosi_rename_tso_plugins_hub_submenu();
}
add_action( 'admin_menu', 'tsosi_claim_tso_plugins_hub', 999 );
add_action( 'admin_menu', 'tsosi_pin_tso_plugins_menu_position', 9999 );

/**
 * Submenu title with a small icon in front of the plugin name (no CSS needed).
 *
 * @return string Trusted HTML for the menu title.
 */
function tsosi_menu_title_with_icon() {
	$icon = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 20 20'%3E%3Crect x='2.5' y='2' width='15' height='4' rx='1' fill='%230891b2'/%3E%3Crect x='2.5' y='8' width='15' height='4' rx='1' fill='%230e7490'/%3E%3Crect x='2.5' y='14' width='15' height='4' rx='1' fill='%23155e75'/%3E%3C/svg%3E";

	return '<img src="' . esc_attr( $icon ) . '" alt="" width="16" height="16" style="vertical-align:text-bottom;margin-right:6px"> ' . esc_html__( 'Stack Inspector', 'tso-stack-inspector' );
}

/**
 * Register Stack Inspector under TSO Plugins (no Tools dual link).
 *
 * @return void
 */
function tsosi_admin_register_menu() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	tsosi_ensure_tso_plugins_parent();
	tsosi_rename_tso_plugins_hub_submenu();

	add_submenu_page(
		'tso-plugins',
		__( 'TSO Stack Inspector', 'tso-stack-inspector' ),
		tsosi_menu_title_with_icon(),
		'manage_options',
		'tso-stack-inspector',
		'tsosi_admin_render_page',
		6
	);
}
add_action( 'admin_menu', 'tsosi_admin_register_menu' );


/**
 * Redirect legacy Tools URLs to admin.php under TSO Plugins.
 *
 * Runs on admin_menu (before WordPress' page access check). admin_init is too
 * late: tools.php?page=tso-stack-inspector already died with no permission.
 *
 * @return void
 */
function tsosi_redirect_legacy_admin_urls() {
	if ( ! is_admin() || wp_doing_ajax() ) {
		return;
	}

	global $pagenow;
	if ( 'tools.php' !== $pagenow ) {
		return;
	}

	$page = sanitize_key( tsosi_get_admin_query_arg( 'page' ) );
	if ( 'tso-stack-inspector' !== $page ) {
		return;
	}

	// Language switch handler also lives on admin_init and redirects to admin.php itself.
	if ( tsosi_admin_query_arg_is_set( TSOSI_ADMIN_QUERY_SET_LANG ) ) {
		return;
	}

	$args = array( 'page' => 'tso-stack-inspector' );
	$tab  = sanitize_key( tsosi_get_admin_query_arg( 'tab' ) );
	if ( '' !== $tab && function_exists( 'tsosi_admin_tab_slugs' ) && in_array( $tab, tsosi_admin_tab_slugs(), true ) ) {
		$args['tab'] = $tab;
	}
	$plugin_file = function_exists( 'tsosi_sanitize_plugin_file' )
		? tsosi_sanitize_plugin_file( tsosi_get_admin_query_arg( 'plugin_file' ) )
		: '';
	if ( '' !== $plugin_file ) {
		$args['plugin_file'] = $plugin_file;
	}

	wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
	exit;
}
add_action( 'admin_menu', 'tsosi_redirect_legacy_admin_urls', 0 );

/**
 * Enqueue the hub styles on the TSO Plugins hub screen only.
 *
 * @param string $hook_suffix Current admin page hook.
 * @return void
 */
function tsosi_enqueue_tso_plugins_menu_style( $hook_suffix ) {
	if ( 'toplevel_page_tso-plugins' !== $hook_suffix ) {
		return;
	}

	$css = TSOSI_PATH . 'assets/css/tsosi-tso-plugins-menu.css';
	$ver = is_readable( $css ) ? TSOSI_VERSION . '.' . (string) filemtime( $css ) : TSOSI_VERSION;
	wp_enqueue_style(
		'tsosi-tso-plugins-menu',
		trailingslashit( TSOSI_URL ) . 'assets/css/tsosi-tso-plugins-menu.css',
		array(),
		$ver
	);
}
add_action( 'admin_enqueue_scripts', 'tsosi_enqueue_tso_plugins_menu_style', 10, 1 );

/**
 * Shared Ko-fi donation URL (same as other TSO .org plugins).
 *
 * @return string
 */
function tsosi_tso_plugins_kofi_url() {
	return 'https://ko-fi.com/deadko_cat/goal?g=0';
}

/**
 * Donation page for non–WordPress.org TSO products.
 *
 * @return string
 */
function tsosi_tso_plugins_site_donate_url() {
	return 'https://www.tusoporteonline.es/blog/gracias-por-tu-donacion';
}

/**
 * Plugin installer search URL (wp-admin) for a .org slug.
 *
 * @param string $slug Plugin directory slug.
 * @return string
 */
function tsosi_tso_plugins_installer_url( $slug ) {
	return admin_url(
		'plugin-install.php?s=' . rawurlencode( $slug ) . '&tab=search&type=term'
	);
}

/**
 * Hub status for a plugin main file: active, inactive, or missing.
 *
 * @param string $plugin_file Relative plugin file (e.g. folder/plugin.php).
 * @return string active|inactive|missing
 */
function tsosi_tso_plugins_hub_status( $plugin_file ) {
	if ( '' === $plugin_file ) {
		return 'missing';
	}

	if ( ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	if ( is_plugin_active( $plugin_file ) ) {
		return 'active';
	}

	$installed = get_plugins();
	if ( isset( $installed[ $plugin_file ] ) ) {
		return 'inactive';
	}

	return 'missing';
}

/**
 * Nonced activate URL for an installed inactive plugin.
 *
 * @param string $plugin_file Relative plugin file.
 * @return string
 */
function tsosi_tso_plugins_activate_url( $plugin_file ) {
	return wp_nonce_url(
		self_admin_url( 'plugins.php?action=activate&plugin=' . rawurlencode( $plugin_file ) ),
		'activate-plugin_' . $plugin_file
	);
}

/**
 * Hub status for a theme slug: active, inactive, or missing.
 *
 * @param string $slug Theme directory slug.
 * @return string active|inactive|missing
 */
function tsosi_tso_plugins_hub_theme_status( $slug ) {
	$slug = sanitize_key( $slug );
	if ( '' === $slug ) {
		return 'missing';
	}

	if ( get_stylesheet() === $slug || get_template() === $slug ) {
		return 'active';
	}

	if ( wp_get_theme( $slug )->exists() ) {
		return 'inactive';
	}

	return 'missing';
}

/**
 * Open/preview URL for an installed theme (Customizer, or Themes screen without the capability).
 *
 * @param string $slug   Theme directory slug.
 * @param string $status Hub status: active or inactive.
 * @return string
 */
function tsosi_tso_plugins_theme_open_url( $slug, $status ) {
	if ( ! current_user_can( 'customize' ) ) {
		return admin_url( 'themes.php' );
	}

	if ( 'active' === $status ) {
		return admin_url( 'customize.php' );
	}

	return admin_url( 'customize.php?theme=' . rawurlencode( $slug ) );
}

/**
 * Promo hub: branded catalog (.org six + non-.org secondary).
 *
 * Reference .org implementation. Bound via add_menu_page and/or late claim
 * when TSOSI_TSO_PLUGINS_HUB_VERSION wins `$GLOBALS['tsoplugins_hub_version']`.
 *
 * @return void
 */
function tsosi_render_tso_plugins_hub() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	tsosi_ensure_hub_textdomain();

	if ( ! function_exists( 'is_plugin_active' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$org_plugins    = tsosi_tso_plugins_hub_org_catalog();
	$other_products = tsosi_tso_plugins_hub_other_catalog();
	$site_url       = 'https://www.tusoporteonline.es/blog/';
	$kofi_url       = tsosi_tso_plugins_kofi_url();
	$site_donate    = tsosi_tso_plugins_site_donate_url();
	?>
	<div class="wrap tsosi-hub-wrap">
		<hr class="wp-header-end">
		<header class="tsosi-hub-hero">
			<span class="tsosi-hub-hero-icon" aria-hidden="true"></span>
			<div class="tsosi-hub-hero-text">
				<p class="tsosi-hub-kicker">Tu Soporte Online</p>
				<h1><?php esc_html_e( 'More free plugins and themes', 'tso-stack-inspector' ); ?></h1>
				<p class="tsosi-hub-intro">
					<?php esc_html_e( 'Free tools from Tu Soporte Online. Install from WordPress.org when available, or open a product that is already active.', 'tso-stack-inspector' ); ?>
				</p>
				<p class="tsosi-hub-site">
					<a href="<?php echo esc_url( $site_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'Visit tusoporteonline.es/blog', 'tso-stack-inspector' ); ?>
					</a>
				</p>
				<p class="tsosi-hub-site">
					<a href="<?php echo esc_url( 'https://profiles.wordpress.org/deadko/' ); ?>" target="_blank" rel="noopener noreferrer">
						<?php esc_html_e( 'WordPress.org profile', 'tso-stack-inspector' ); ?>
					</a>
				</p>
			</div>
		</header>

		<section class="tsosi-hub-section" aria-labelledby="tsosi-hub-org-heading">
			<h2 id="tsosi-hub-org-heading"><?php esc_html_e( 'On WordPress.org', 'tso-stack-inspector' ); ?></h2>
			<ul class="tsosi-hub-list">
				<?php foreach ( $org_plugins as $plugin ) : ?>
					<?php
					$is_theme = isset( $plugin['type'] ) && 'theme' === $plugin['type'];
					$open_url = isset( $plugin['open_url'] ) ? $plugin['open_url'] : '';
					if ( $is_theme ) {
						$org_url       = 'https://wordpress.org/themes/' . $plugin['slug'] . '/';
						$installer_url = admin_url( 'theme-install.php?search=' . rawurlencode( $plugin['slug'] ) );
						$status        = tsosi_tso_plugins_hub_theme_status( $plugin['slug'] );
						if ( 'missing' !== $status ) {
							$open_url = tsosi_tso_plugins_theme_open_url( $plugin['slug'], $status );
						}
					} else {
						$org_url       = 'https://wordpress.org/plugins/' . $plugin['slug'] . '/';
						$installer_url = tsosi_tso_plugins_installer_url( $plugin['slug'] );
						$status        = tsosi_tso_plugins_hub_status( isset( $plugin['file'] ) ? $plugin['file'] : '' );
					}
					?>
					<li class="tsosi-hub-item">
						<div class="tsosi-hub-item-main">
							<span class="tsosi-hub-name"><?php echo esc_html( $plugin['title'] ); ?></span>
							<?php if ( 'missing' === $status ) : ?>
								<p class="tsosi-hub-summary"><?php echo esc_html( $plugin['summary'] ); ?></p>
							<?php endif; ?>
						</div>
						<span class="tsosi-hub-actions">
							<?php if ( 'active' === $status ) : ?>
								<span class="tsosi-hub-badge tsosi-hub-badge-active"><?php esc_html_e( 'Active', 'tso-stack-inspector' ); ?></span>
								<a class="button button-secondary" href="<?php echo esc_url( $open_url ); ?>"><?php esc_html_e( 'Open', 'tso-stack-inspector' ); ?></a>
							<?php elseif ( 'inactive' === $status ) : ?>
								<?php if ( $is_theme ) : ?>
									<span class="tsosi-hub-badge"><?php esc_html_e( 'Installed', 'tso-stack-inspector' ); ?></span>
									<a class="button button-primary" href="<?php echo esc_url( $open_url ); ?>"><?php esc_html_e( 'Preview', 'tso-stack-inspector' ); ?></a>
								<?php else : ?>
									<span class="tsosi-hub-badge"><?php esc_html_e( 'Inactive', 'tso-stack-inspector' ); ?></span>
									<a class="button button-primary" href="<?php echo esc_url( tsosi_tso_plugins_activate_url( $plugin['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'tso-stack-inspector' ); ?></a>
								<?php endif; ?>
							<?php else : ?>
								<a class="button button-primary" href="<?php echo esc_url( $installer_url ); ?>"><?php esc_html_e( 'Install from your site', 'tso-stack-inspector' ); ?></a>
								<a class="button button-secondary" href="<?php echo esc_url( $org_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on WordPress.org', 'tso-stack-inspector' ); ?></a>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="tsosi-hub-donate-row">
				<a class="tsosi-hub-donate" href="<?php echo esc_url( $kofi_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '☕ Support this plugin', 'tso-stack-inspector' ); ?></a>
			</p>
		</section>

		<section class="tsosi-hub-section tsosi-hub-section-other" aria-labelledby="tsosi-hub-other-heading">
			<h2 id="tsosi-hub-other-heading"><?php esc_html_e( 'Other TSO products (not on WordPress.org)', 'tso-stack-inspector' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'These are distributed outside the WordPress.org plugin directory.', 'tso-stack-inspector' ); ?>
			</p>
			<ul class="tsosi-hub-list">
				<?php foreach ( $other_products as $product ) : ?>
					<?php
					$status       = tsosi_tso_plugins_hub_status( isset( $product['file'] ) ? $product['file'] : '' );
					$widgets_only = ! empty( $product['widgets_only'] );
					$can_open     = ( 'active' === $status ) && ! empty( $product['open_url'] ) && false !== strpos( $product['open_url'], 'admin.php?page=' );
					?>
					<li class="tsosi-hub-item">
						<div class="tsosi-hub-item-main">
							<span class="tsosi-hub-name"><?php echo esc_html( $product['title'] ); ?></span>
							<?php if ( 'missing' === $status ) : ?>
								<p class="tsosi-hub-summary"><?php echo esc_html( $product['summary'] ); ?></p>
								<?php if ( ! empty( $product['note'] ) ) : ?>
									<p class="tsosi-hub-note"><?php echo esc_html( $product['note'] ); ?></p>
								<?php endif; ?>
							<?php endif; ?>
						</div>
						<span class="tsosi-hub-actions">
							<?php if ( $can_open ) : ?>
								<span class="tsosi-hub-badge tsosi-hub-badge-active"><?php esc_html_e( 'Active', 'tso-stack-inspector' ); ?></span>
								<a class="button button-secondary" href="<?php echo esc_url( $product['open_url'] ); ?>"><?php esc_html_e( 'Open', 'tso-stack-inspector' ); ?></a>
							<?php elseif ( 'active' === $status && $widgets_only ) : ?>
								<span class="tsosi-hub-badge tsosi-hub-badge-active"><?php esc_html_e( 'Active', 'tso-stack-inspector' ); ?></span>
								<a class="button button-primary" href="<?php echo esc_url( admin_url( 'widgets.php' ) ); ?>"><?php esc_html_e( 'Widgets', 'tso-stack-inspector' ); ?></a>
							<?php elseif ( 'inactive' === $status ) : ?>
								<span class="tsosi-hub-badge"><?php esc_html_e( 'Inactive', 'tso-stack-inspector' ); ?></span>
								<a class="button button-primary" href="<?php echo esc_url( tsosi_tso_plugins_activate_url( $product['file'] ) ); ?>"><?php esc_html_e( 'Activate', 'tso-stack-inspector' ); ?></a>
							<?php elseif ( 'missing' === $status ) : ?>
								<a class="button button-primary" href="<?php echo esc_url( $site_donate ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Download', 'tso-stack-inspector' ); ?></a>
								<?php if ( ! empty( $product['open_url'] ) && false === strpos( $product['open_url'], 'admin.php?page=' ) ) : ?>
									<a class="button button-secondary" href="<?php echo esc_url( $product['open_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Visit site', 'tso-stack-inspector' ); ?></a>
								<?php endif; ?>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
			<p class="tsosi-hub-donate-row">
				<a class="tsosi-hub-donate" href="<?php echo esc_url( $site_donate ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '☕ Support Tu Soporte Online', 'tso-stack-inspector' ); ?></a>
			</p>
		</section>
	</div>
	<?php
}

/**
 * Catalog rows for the WordPress.org block.
 *
 * @return array<int,array<string,string>>
 */
function tsosi_tso_plugins_hub_org_catalog() {
	return array(
		array(
			'title'    => __( 'Swiss Knife', 'tso-stack-inspector' ),
			'summary'  => __( 'All-in-one maintenance toolkit: clean options and tables, inspect the stack, manage cron, mail and developer tools from one dashboard.', 'tso-stack-inspector' ),
			'slug'     => 'tso-swiss-knife-advanced-maintenance-developer-toolkit',
			'file'     => 'tso-swiss-knife-advanced-maintenance-developer-toolkit/tso-swiss-knife.php',
			'open_url' => admin_url( 'admin.php?page=tso-swiss-knife' ),
		),
		array(
			'title'    => __( 'Options & Tables Cleaner', 'tso-stack-inspector' ),
			'summary'  => __( 'Keep your WordPress database lean and fast. Clean wp_options, orphan metadata, revisions and leftover tables — with SQL backups before you delete anything.', 'tso-stack-inspector' ),
			'slug'     => 'tso-options-tables-cleaner',
			'file'     => 'tso-options-tables-cleaner/tso-options-tables-cleaner.php',
			'open_url' => admin_url( 'admin.php?page=tso-options-tables-cleaner' ),
		),
		array(
			'title'    => __( 'Link Inspector', 'tso-stack-inspector' ),
			'summary'  => __( 'Find and fix broken links across your whole site without opening each post. Checks posts, pages, menus and more for SEO hygiene and peace of mind.', 'tso-stack-inspector' ),
			'slug'     => 'tso-link-inspector',
			'file'     => 'tso-link-inspector/tso-link-inspector.php',
			'open_url' => admin_url( 'admin.php?page=tso-link-inspector' ),
		),
		array(
			'title'    => __( 'Stack Inspector', 'tso-stack-inspector' ),
			'summary'  => __( 'Know where a plugin is still used before you remove it. Scans shortcodes, blocks and meta and gives a safe, review or risk verdict.', 'tso-stack-inspector' ),
			'slug'     => 'tso-stack-inspector',
			'file'     => 'tso-stack-inspector/tso-stack-inspector.php',
			'open_url' => tsosi_admin_page_url(),
		),
		array(
			'title'    => __( 'Login Organizer', 'tso-stack-inspector' ),
			'summary'  => __( 'Give your site its own login, registration and password-reset pages so visitors never see wp-login.php. Optional redirects, restrictions and two-factor auth.', 'tso-stack-inspector' ),
			'slug'     => 'tso-login-organizer',
			'file'     => 'tso-login-organizer/tso-login-organizer.php',
			'open_url' => admin_url( 'admin.php?page=tso-login-organizer' ),
		),
		array(
			'title'    => __( 'Image Master', 'tso-stack-inspector' ),
			'summary'  => __( 'Convert uploads to WebP or AVIF, compress PDFs and repair your media library. Finds orphan images, leftover sizes and broken image URLs.', 'tso-stack-inspector' ),
			'slug'     => 'tso-image-master',
			'file'     => 'tso-image-master/tso-image-master.php',
			'open_url' => admin_url( 'admin.php?page=tso-image-master' ),
		),
		array(
			'title'    => __( 'TSO Blog (theme)', 'tso-stack-inspector' ),
			'summary'  => __( 'A blog and small-business theme for freelancers and local businesses, with blog layouts, page templates, block patterns and color modes. No page builder needed.', 'tso-stack-inspector' ),
			'slug'     => 'tso-blog',
			'type'     => 'theme',
			'file'     => '',
			'open_url' => '',
		),
	);
}

/**
 * Catalog rows for the non–WordPress.org block.
 *
 * @return array<int,array<string,bool|string>>
 */
function tsosi_tso_plugins_hub_other_catalog() {
	return array(
		array(
			'title'    => __( 'Admin Notices', 'tso-stack-inspector' ),
			'summary'  => __( 'Hides annoying plugin notices (promos, backups, “please rate us”) in wp-admin while keeping WordPress core notices intact. Reveal them anytime from the admin bar.', 'tso-stack-inspector' ),
			'file'     => 'tso-admin-notices/tso-admin-notices.php',
			'open_url' => admin_url( 'admin.php?page=tso-admin-notices' ),
			'note'     => '',
		),
		array(
			'title'    => __( 'RSS Noticias', 'tso-stack-inspector' ),
			'summary'  => __( 'Shows news from an RSS feed in a widget or block — handy for Tu Soporte Online headlines on your own site.', 'tso-stack-inspector' ),
			'file'     => 'tso-widget-rss-noticias/tso-widget-rss-noticias.php',
			'open_url' => admin_url( 'admin.php?page=tso-widget-rss-noticias' ),
			'note'     => '',
		),
		array(
			'title'        => __( 'Tabs Widget', 'tso-stack-inspector' ),
			'summary'      => __( 'Tabbed content widget and block to group posts or custom panels without cluttering the sidebar.', 'tso-stack-inspector' ),
			'file'         => 'tso-tabs-widget/tso-tabs-widget.php',
			'open_url'     => '',
			'widgets_only' => true,
			'note'         => __( 'Widget / block — no admin settings page.', 'tso-stack-inspector' ),
		),
		array(
			'title'        => __( 'Tabla Liga', 'tso-stack-inspector' ),
			'summary'      => __( 'League standings table via widget or shortcode — scores and ranking for sports sites.', 'tso-stack-inspector' ),
			'file'         => 'tso-tabla-liga/tso-tabla-liga.php',
			'open_url'     => '',
			'widgets_only' => true,
			'note'         => __( 'Widget / shortcode — no admin settings page.', 'tso-stack-inspector' ),
		),
	);
}
