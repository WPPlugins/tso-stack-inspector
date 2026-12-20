<?php
/**
 * Content scanner: shortcodes, blocks, meta, widgets, menus.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Post types included in scans.
 *
 * @return string[]
 */
function tsosi_get_scannable_post_types() {
	$types = get_post_types( array( 'public' => true ), 'names' );

	// Non-public types that still have an admin UI (forms, popups, templates, ...) can hold
	// shortcodes and blocks too; skip internal/bulky types that never carry them.
	$skip    = array(
		'revision',
		'nav_menu_item',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_global_styles',
		'wp_font_family',
		'wp_font_face',
		'shop_order',
		'shop_order_refund',
		'shop_order_placehold',
		'shop_coupon',
		'shop_subscription',
		'scheduled-action',
	);
	$objects = get_post_types( array( 'show_ui' => true ), 'names' );
	if ( is_array( $objects ) ) {
		$types = array_merge( (array) $types, array_values( array_diff( $objects, $skip ) ) );
	}

	// Site Editor templates/parts are not public but often hold blocks and shortcodes.
	$editor_types = array(
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_navigation',
	);
	foreach ( $editor_types as $type ) {
		if ( post_type_exists( $type ) ) {
			$types[] = $type;
		}
	}

	$types = array_values( array_unique( array_map( 'sanitize_key', (array) $types ) ) );
	sort( $types );

	/**
	 * Filter the post types included in scans.
	 *
	 * @param string[] $types Post types.
	 */
	return array_values( (array) apply_filters( 'tsosi_scannable_post_types', $types ) );
}

/**
 * Create a scan job and store pending object IDs.
 *
 * @param array<string,mixed> $query Scan query (mode, plugin_file, needle, etc.).
 * @return array<string,mixed>
 */
function tsosi_scan_job_start( $query ) {
	$query = is_array( $query ) ? $query : array();
	if ( function_exists( 'tsosi_index_job_cancel' ) ) {
		tsosi_index_job_cancel();
	}
	$settings = tsosi_get_scan_settings();
	$needles  = tsosi_scan_resolve_needles( $query );

	$post_ids    = tsosi_scan_collect_post_ids( $settings );
	$extras      = tsosi_scan_collect_extra_targets( $settings );
	$fingerprint = tsosi_scan_content_fingerprint( $settings, $post_ids, $extras );

	// A "theme" scan always checks that theme's own theme_mods_{stylesheet}, even when the
	// global "Theme mods (Customizer)" setting is off: it's the theme being inspected, not
	// an unrelated blob. Added after the fingerprint so it stays aligned with the shared
	// site index cache (theme_mods content is never stored in that index anyway; see
	// tsosi_scan_extra_is_needle_dependent()).
	if ( empty( $settings['include_theme_mods'] ) && tsosi_scan_needles_want_theme_mods( $needles ) ) {
		$extras[] = array( 'type' => 'theme_mods' );
	}

	delete_transient( tsosi_scan_job_transient_key() );
	tsosi_scan_delete_build_index();

	$cache = tsosi_scan_get_content_cache( $fingerprint );

	if ( $cache ) {
		$index   = isset( $cache['index'] ) && is_array( $cache['index'] ) ? $cache['index'] : array();
		$results = tsosi_scan_match_cached_index( $index, $needles );
		return tsosi_scan_build_complete_response( $needles, $results, count( $post_ids ), count( $extras ), true, $query );
	}

	$job = array(
		'query'       => $query,
		'needles'     => $needles,
		'post_offset' => 0,
		'extras'      => $extras,
		'extra_index' => 0,
		'phase'       => 'build',
		'fingerprint' => $fingerprint,
		'use_index'   => tsosi_scan_content_cache_storage_ready(),
		'started_at'  => time(),
	);
	tsosi_scan_job_remember_post_ids( $job, $post_ids );

	if ( ! empty( $job['use_index'] ) ) {
		tsosi_scan_delete_build_index();
		tsosi_scan_save_build_index(
			array(
				'posts'  => array(),
				'extras' => array(),
			)
		);
	} else {
		$job['results'] = array();
	}

	set_transient( tsosi_scan_job_transient_key(), $job, HOUR_IN_SECONDS );

	return array(
		'total_steps'   => count( $post_ids ) + count( $extras ),
		'total_posts'   => count( $post_ids ),
		'job_id'        => tsosi_scan_job_transient_key(),
		'needles'       => $needles,
		'needles_empty' => tsosi_scan_needles_are_empty( $needles ),
		'cached'        => false,
	);
}

if ( ! defined( 'TSOSI_LIST_CACHE_TTL' ) ) {
	define( 'TSOSI_LIST_CACHE_TTL', 5 * MINUTE_IN_SECONDS );
}

if ( ! defined( 'TSOSI_CACHE_GROUP' ) ) {
	define( 'TSOSI_CACHE_GROUP', 'tsosi-stack-inspector' );
}

/**
 * Statuses always read for Site Editor templates, whatever the scan checkboxes say.
 *
 * @return string[]
 */
function tsosi_scan_editor_post_statuses() {
	return array( 'publish', 'draft', 'pending', 'future', 'private', 'inherit' );
}

/**
 * Post types and statuses a site index is built from.
 *
 * @param array<string,mixed> $settings Scan settings.
 * @return array{types:string[],editor_types:string[],statuses:string[]}
 */
function tsosi_scan_index_scope( $settings ) {
	$statuses = isset( $settings['post_statuses'] ) && is_array( $settings['post_statuses'] )
		? array_map( 'sanitize_key', $settings['post_statuses'] )
		: array( 'publish' );
	if ( empty( $statuses ) ) {
		$statuses = array( 'publish' );
	}

	$post_types = tsosi_get_scannable_post_types();
	if ( empty( $settings['include_reusable_blocks'] ) ) {
		$post_types = array_values( array_diff( $post_types, array( 'wp_block' ) ) );
	}

	$editor_types = array( 'wp_template', 'wp_template_part', 'wp_navigation' );
	if ( empty( $settings['include_reusable_blocks'] ) ) {
		$editor_types = array_diff( $editor_types, array( 'wp_block' ) );
	} else {
		$editor_types[] = 'wp_block';
	}
	$editor_types = array_values( array_intersect( $editor_types, $post_types ) );

	return array(
		'types'        => array_values( $post_types ),
		'editor_types' => $editor_types,
		'statuses'     => array_values( $statuses ),
	);
}

/**
 * Generation for the short-lived post-list cache. Saving or deleting a post bumps it.
 *
 * @return string
 */
function tsosi_scan_post_list_cache_generation() {
	$gen = wp_cache_get( 'list_gen', TSOSI_CACHE_GROUP );
	if ( is_string( $gen ) && '' !== $gen ) {
		return $gen;
	}
	$gen = get_transient( 'tso_stack_inspector_list_gen' );
	if ( ! is_string( $gen ) || '' === $gen ) {
		$gen = '1';
		set_transient( 'tso_stack_inspector_list_gen', $gen, DAY_IN_SECONDS );
	}
	wp_cache_set( 'list_gen', $gen, TSOSI_CACHE_GROUP );
	return $gen;
}

/**
 * Drop the cached post-ID list and the cached latest-modified time.
 *
 * @return void
 */
function tsosi_scan_forget_post_list_cache() {
	$gen = (string) microtime( true );
	set_transient( 'tso_stack_inspector_list_gen', $gen, DAY_IN_SECONDS );
	wp_cache_set( 'list_gen', $gen, TSOSI_CACHE_GROUP );
}

/**
 * Scan collect post ids.
 *
 * @param array<string,mixed> $settings Scan settings.
 * @return int[]
 */
function tsosi_scan_collect_post_ids( $settings ) {
	// Memoized per request: the admin screen asks for the same list several times
	// (cache bar, JS config, index status) and each call loads every post ID.
	static $memo     = array();
	static $gen_seen = '';

	$gen = tsosi_scan_post_list_cache_generation();
	if ( $gen !== $gen_seen ) {
		$memo     = array();
		$gen_seen = $gen;
	}

	$scope    = tsosi_scan_index_scope( $settings );
	$memo_key = md5( (string) wp_json_encode( $scope ) );
	if ( isset( $memo[ $memo_key ] ) ) {
		return $memo[ $memo_key ];
	}

	$cache_key = 'tso_stack_inspector_ids_' . md5( $gen . '|' . get_current_blog_id() . '|' . $memo_key );
	$cached    = wp_cache_get( $cache_key, TSOSI_CACHE_GROUP );
	if ( ! is_array( $cached ) ) {
		$cached = get_transient( $cache_key );
	}
	if ( is_array( $cached ) ) {
		$memo[ $memo_key ] = array_values( array_map( 'absint', $cached ) );
		wp_cache_set( $cache_key, $memo[ $memo_key ], TSOSI_CACHE_GROUP, TSOSI_LIST_CACHE_TTL );
		return $memo[ $memo_key ];
	}

	$post_types   = $scope['types'];
	$statuses     = $scope['statuses'];
	$editor_types = $scope['editor_types'];

	$ids = get_posts(
		array(
			'post_type'              => $post_types,
			'post_status'            => $statuses,
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		)
	);
	$ids = is_array( $ids ) ? $ids : array();

	// Site Editor templates may use custom statuses; fetch them explicitly.
	if ( ! empty( $editor_types ) ) {
		$editor_ids = get_posts(
			array(
				'post_type'              => $editor_types,
				'post_status'            => tsosi_scan_editor_post_statuses(),
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( is_array( $editor_ids ) && ! empty( $editor_ids ) ) {
			$ids = array_merge( $ids, $editor_ids );
		}
	}

	$memo[ $memo_key ] = array_values( array_unique( array_map( 'absint', $ids ) ) );
	set_transient( $cache_key, $memo[ $memo_key ], TSOSI_LIST_CACHE_TTL );
	wp_cache_set( $cache_key, $memo[ $memo_key ], TSOSI_CACHE_GROUP, TSOSI_LIST_CACHE_TTL );
	return $memo[ $memo_key ];
}

/**
 * Non-post scan targets (widgets, menus).
 *
 * @param array<string,mixed> $settings Scan settings.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_collect_extra_targets( $settings ) {
	$targets = array();
	if ( ! empty( $settings['include_widgets'] ) ) {
		$targets[] = array(
			'type' => 'widgets',
		);
		$targets[] = array(
			'type' => 'options',
		);
	}
	if ( ! empty( $settings['include_non_autoload_options'] ) ) {
		$targets[] = array(
			'type' => 'non_autoload_options',
		);
	}
	if ( ! empty( $settings['include_menus'] ) ) {
		$menus = wp_get_nav_menus();
		if ( is_array( $menus ) ) {
			foreach ( $menus as $menu ) {
				if ( ! $menu instanceof WP_Term ) {
					continue;
				}
				$targets[] = array(
					'type'    => 'menu',
					'term_id' => (int) $menu->term_id,
					'name'    => (string) $menu->name,
				);
			}
		}
	}
	if ( ! empty( $settings['include_theme_mods'] ) ) {
		$targets[] = array(
			'type' => 'theme_mods',
		);
	}
	// Always queue: tsosi_scan_theme_templates() no-ops when there are no shortcode/block needles.
	$targets[] = array(
		'type' => 'theme_templates',
	);
	// Shortcodes/blocks stored in custom fields, excerpts, term descriptions and non-autoload options.
	$targets[] = array(
		'type' => 'db_values',
	);
	if ( ! empty( $settings['include_user_meta'] ) ) {
		$targets[] = array(
			'type' => 'user_meta',
		);
	}
	if ( ! empty( $settings['include_term_meta'] ) ) {
		$targets[] = array(
			'type' => 'term_meta',
		);
	}
	if ( ! empty( $settings['include_comment_meta'] ) ) {
		$targets[] = array(
			'type' => 'comment_meta',
		);
	}
	return $targets;
}

/**
 * Extra targets resolved at match time (depend on needles, not cached in index).
 *
 * @param string $type Target type.
 * @return bool
 */
function tsosi_scan_extra_is_needle_dependent( $type ) {
	return in_array(
		sanitize_key( (string) $type ),
		array(
			'non_autoload_options',
			'theme_mods',
			'theme_templates',
			'db_values',
			'user_meta',
			'term_meta',
			'comment_meta',
		),
		true
	);
}

/**
 * Whether the resolved needles target a specific theme's theme_mods_{stylesheet} option
 * (i.e. this is a "theme" mode scan), regardless of the include_theme_mods setting.
 *
 * @param array<string,mixed> $needles Resolved needles.
 * @return bool
 */
function tsosi_scan_needles_want_theme_mods( $needles ) {
	$prefixes = isset( $needles['option_prefixes'] ) && is_array( $needles['option_prefixes'] )
		? $needles['option_prefixes']
		: array();
	foreach ( $prefixes as $prefix ) {
		if ( 0 === strpos( (string) $prefix, 'theme_mods_' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Cancel the current user's in-progress scan.
 *
 * @return void
 */
function tsosi_scan_job_cancel() {
	delete_transient( tsosi_scan_job_transient_key() );
	tsosi_scan_delete_build_index();
	tsosi_scan_job_delete_post_ids();
	tsosi_scan_legacy_results_delete();
	tsosi_background_unregister_job( get_current_user_id() );
}

/**
 * Process the next batch of a scan job.
 *
 * @return array<string,mixed>|WP_Error
 */
function tsosi_scan_job_step() {
	// Take the per-user lock BEFORE reading the job: two overlapping steps (open tab + WP-Cron
	// tick, or a retried request) would otherwise both read the same offset and process the
	// same posts twice.
	$lock = tsosi_scan_job_lock();
	$job  = get_transient( tsosi_scan_job_transient_key() );
	if ( ! is_array( $job ) ) {
		tsosi_scan_job_unlock( $lock );
		return new WP_Error( 'tsosi_no_job', __( 'No scan in progress.', 'tso-stack-inspector' ) );
	}

	// Drop stale jobs from the previous cache format (index stored in the DB transient).
	if ( isset( $job['index'] ) ) {
		delete_transient( tsosi_scan_job_transient_key() );
		tsosi_scan_delete_build_index();
		tsosi_scan_job_unlock( $lock );
		return new WP_Error( 'tsosi_stale_job', __( 'Scan session expired. Please start again.', 'tso-stack-inspector' ) );
	}

	if ( empty( $job['use_index'] ) ) {
		tsosi_scan_job_unlock( $lock );
		return tsosi_scan_job_step_legacy( $job );
	}

	$query       = isset( $job['query'] ) && is_array( $job['query'] ) ? $job['query'] : array();
	$needles     = isset( $job['needles'] ) && is_array( $job['needles'] ) ? $job['needles'] : tsosi_scan_resolve_needles( $query );
	$post_ids    = tsosi_scan_job_post_ids( $job );
	$offset      = isset( $job['post_offset'] ) ? (int) $job['post_offset'] : 0;
	$extras      = isset( $job['extras'] ) && is_array( $job['extras'] ) ? $job['extras'] : array();
	$extra_index = isset( $job['extra_index'] ) ? (int) $job['extra_index'] : 0;
	$batch       = array(
		'posts'                => array(),
		'extras'               => array(),
		'covers_inline_fields' => tsosi_scan_build_covers_flag(),
	);
	$previous    = $offset;

	$offset = tsosi_scan_extract_post_batch( $post_ids, $offset, $batch );

	if ( $offset !== $previous && ! tsosi_scan_append_build_posts( $batch['posts'], ! empty( $batch['covers_inline_fields'] ) ) ) {
		$index              = tsosi_scan_load_build_index();
		$index['posts']     = array_merge( $index['posts'], $batch['posts'] );
		$job['use_index']   = false;
		$job['post_offset'] = $offset;
		$partial            = tsosi_scan_match_cached_index( $index, $needles );
		tsosi_scan_legacy_results_store( $job, $partial );
		if ( ! empty( $job['post_ids_file'] ) ) {
			unset( $job['post_ids'] );
		}
		set_transient( tsosi_scan_job_transient_key(), $job, HOUR_IN_SECONDS );
		tsosi_scan_job_unlock( $lock );
		return tsosi_scan_job_step_legacy( $job );
	}

	$job['post_offset'] = $offset;
	$job['needles']     = $needles;
	if ( ! empty( $job['post_ids_file'] ) ) {
		unset( $job['post_ids'] );
	}

	$done_posts = $offset >= count( $post_ids );

	if ( $done_posts && $extra_index < count( $extras ) ) {
		$target = $extras[ $extra_index ];
		$type   = is_array( $target ) && isset( $target['type'] ) ? sanitize_key( (string) $target['type'] ) : '';
		if ( tsosi_scan_extra_is_needle_dependent( $type ) ) {
			++$extra_index;
		} else {
			if ( ! tsosi_scan_append_build_extras( tsosi_scan_extract_extra_sources( $target ) ) ) {
				$saved              = tsosi_scan_load_build_index();
				$partial            = tsosi_scan_match_cached_index( $saved, $needles );
				$job['use_index']   = false;
				$job['post_offset'] = $offset;
				tsosi_scan_legacy_results_store( $job, $partial );
				set_transient( tsosi_scan_job_transient_key(), $job, HOUR_IN_SECONDS );
				tsosi_scan_job_unlock( $lock );
				return tsosi_scan_job_step_legacy( $job );
			}
			++$extra_index;
		}
		$job['extra_index'] = $extra_index;
	}

	$extras_done = $done_posts && $extra_index >= count( $extras );
	$complete    = $extras_done;

	if ( $complete ) {
		$index       = tsosi_scan_load_build_index();
		$fingerprint = isset( $job['fingerprint'] ) ? (string) $job['fingerprint'] : '';
		if ( '' !== $fingerprint ) {
			tsosi_scan_save_content_cache( $fingerprint, $index );
		}
		$results = tsosi_scan_match_cached_index( $index, $needles );
		tsosi_scan_delete_build_index();
		tsosi_scan_job_delete_post_ids();
		delete_transient( tsosi_scan_job_transient_key() );
		tsosi_scan_job_unlock( $lock );

		return tsosi_scan_build_complete_response( $needles, $results, count( $post_ids ), count( $extras ), false, $query );
	}

	set_transient( tsosi_scan_job_transient_key(), $job, HOUR_IN_SECONDS );
	tsosi_scan_job_unlock( $lock );

	$total_steps = count( $post_ids ) + count( $extras );
	$current     = min( $offset, count( $post_ids ) ) + min( $extra_index, count( $extras ) );

	return array(
		'done'            => false,
		'cached'          => false,
		'progress'        => $total_steps > 0 ? min( 100, (int) round( ( $current / $total_steps ) * 100 ) ) : 100,
		'processed'       => $offset,
		'processed_steps' => $current,
		'total_steps'     => $total_steps,
		'total_posts'     => count( $post_ids ),
		'results'         => array(),
		'result_count'    => 0,
		'needles'         => $needles,
		'needles_empty'   => tsosi_scan_needles_are_empty( $needles ),
	);
}

/**
 * Legacy batched scan (needle matching per batch) when file cache is unavailable.
 *
 * @param array<string,mixed> $job Scan job state.
 * @return array<string,mixed>
 */
function tsosi_scan_job_step_legacy( $job ) {
	$query       = isset( $job['query'] ) && is_array( $job['query'] ) ? $job['query'] : array();
	$needles     = isset( $job['needles'] ) && is_array( $job['needles'] ) ? $job['needles'] : tsosi_scan_resolve_needles( $query );
	$post_ids    = tsosi_scan_job_post_ids( $job );
	$offset      = isset( $job['post_offset'] ) ? (int) $job['post_offset'] : 0;
	$results     = tsosi_scan_legacy_results_load( $job );
	$extras      = isset( $job['extras'] ) && is_array( $job['extras'] ) ? $job['extras'] : array();
	$extra_index = isset( $job['extra_index'] ) ? (int) $job['extra_index'] : 0;
	$batch       = array_slice( $post_ids, $offset, TSOSI_SCAN_BATCH_SIZE );

	tsosi_scan_prime_post_caches( $batch );
	foreach ( $batch as $post_id ) {
		$found   = tsosi_scan_post( (int) $post_id, $needles );
		$results = array_merge( $results, $found );
		++$offset;
	}

	$job['post_offset'] = $offset;
	$job['needles']     = $needles;
	$job['use_index']   = false;
	if ( ! empty( $job['post_ids_file'] ) ) {
		unset( $job['post_ids'] );
	}
	tsosi_scan_legacy_results_store( $job, $results );

	$done_posts = $offset >= count( $post_ids );

	if ( $done_posts && $extra_index < count( $extras ) ) {
		$results = array_merge( $results, tsosi_scan_extra_target( $extras[ $extra_index ], $needles ) );
		++$extra_index;
		$job['extra_index'] = $extra_index;
		tsosi_scan_legacy_results_store( $job, $results );
	}

	$extras_done = $done_posts && $extra_index >= count( $extras );
	$complete    = $extras_done;

	if ( $complete ) {
		$results = tsosi_scan_dedupe_results( $results );
		tsosi_scan_legacy_results_delete();
		tsosi_scan_job_delete_post_ids();
		delete_transient( tsosi_scan_job_transient_key() );

		return tsosi_scan_build_complete_response( $needles, $results, count( $post_ids ), count( $extras ), false, $query );
	}

	set_transient( tsosi_scan_job_transient_key(), $job, HOUR_IN_SECONDS );

	$total_steps = count( $post_ids ) + count( $extras );
	$current     = min( $offset, count( $post_ids ) ) + min( $extra_index, count( $extras ) );

	return array(
		'done'            => false,
		'cached'          => false,
		'progress'        => $total_steps > 0 ? min( 100, (int) round( ( $current / $total_steps ) * 100 ) ) : 100,
		'processed'       => $offset,
		'processed_steps' => $current,
		'total_steps'     => $total_steps,
		'total_posts'     => count( $post_ids ),
		'results'         => $results,
		'result_count'    => count( $results ),
		'needles'         => $needles,
		'needles_empty'   => tsosi_scan_needles_are_empty( $needles ),
	);
}

/**
 * Whether the plugin file is this inspector (Stack Inspector).
 *
 * @param string $plugin_file Plugin basename.
 * @return bool
 */
function tsosi_is_stack_inspector_plugin_file( $plugin_file ) {
	$plugin_file = tsosi_sanitize_plugin_file( $plugin_file );
	if ( '' === $plugin_file || ! defined( 'TSOSI_FILE' ) ) {
		return false;
	}
	return plugin_basename( TSOSI_FILE ) === $plugin_file;
}

/**
 * Storage keys owned by Stack Inspector itself (not the scanned target plugin).
 *
 * @param string $key Option or meta key.
 * @return bool
 */
function tsosi_scan_is_inspector_owned_storage_key( $key ) {
	$key = sanitize_key( (string) $key );
	if ( '' === $key ) {
		return false;
	}
	$owned = array(
		'tso_stack_inspector',
	);
	foreach ( $owned as $prefix ) {
		if ( $key === $prefix ) {
			return true;
		}
		if ( 0 === strpos( $key, $prefix . '_' ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether an option name looks like a log / diagnostics store (its value is raw text of
 * queries or errors, not editor content).
 *
 * @param string $name Option name.
 * @return bool
 */
function tsosi_scan_is_log_option_name( $name ) {
	$name = strtolower( sanitize_key( (string) $name ) );
	if ( '' === $name ) {
		return false;
	}
	if ( tsosi_scan_is_inspector_owned_storage_key( $name ) ) {
		return true;
	}
	return 1 === preg_match( '/(^|_)(log|logs|slow_query_log|debug|errors?)($|_)/', $name );
}

/**
 * Drop short prefixes subsumed by longer ones (e.g. tso when tso_swiss exists).
 *
 * @param string[] $prefixes Prefix list.
 * @return string[]
 */
function tsosi_refine_prefix_list( $prefixes ) {
	$prefixes = array_values(
		array_unique(
			array_filter(
				array_map( 'sanitize_key', (array) $prefixes )
			)
		)
	);
	if ( count( $prefixes ) <= 1 ) {
		return $prefixes;
	}

	usort(
		$prefixes,
		function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		}
	);

	$keep = array();
	foreach ( $prefixes as $prefix ) {
		if ( strlen( $prefix ) < 3 ) {
			continue;
		}
		$redundant = false;
		foreach ( $keep as $longer ) {
			if ( $prefix === $longer ) {
				$redundant = true;
				break;
			}
			if ( 0 !== strpos( $longer, $prefix ) || strlen( $longer ) <= strlen( $prefix ) ) {
				continue;
			}
			$sep = $longer[ strlen( $prefix ) ];
			if ( '_' === $sep || '-' === $sep ) {
				$redundant = true;
				break;
			}
			// Drop ambiguous short stems (e.g. tso) when tsosk / tso_swiss exist.
			if ( strlen( $prefix ) <= 3 ) {
				$redundant = true;
				break;
			}
		}
		if ( ! $redundant ) {
			$keep[] = $prefix;
		}
	}

	sort( $keep );
	return $keep;
}

/**
 * Storage prefixes owned by other installed plugins (exclude when scanning a target plugin).
 *
 * @param string $target_plugin_file Plugin being scanned.
 * @return string[]
 */
function tsosi_scan_get_peer_plugin_storage_prefixes( $target_plugin_file ) {
	static $cache = array();

	$target_plugin_file = tsosi_sanitize_plugin_file( $target_plugin_file );
	if ( '' === $target_plugin_file ) {
		return array();
	}
	if ( isset( $cache[ $target_plugin_file ] ) ) {
		return $cache[ $target_plugin_file ];
	}

	$prefixes      = array();
	$target_folder = sanitize_key( str_replace( '-', '_', tsosi_get_plugin_folder_raw( $target_plugin_file ) ) );
	$profiles      = tsosi_get_all_plugin_profiles();
	$plugins       = tsosi_get_installed_plugins();

	foreach ( $plugins as $file => $header ) {
		$file = tsosi_sanitize_plugin_file( (string) $file );
		if ( '' === $file || $file === $target_plugin_file ) {
			continue;
		}
		$folder = sanitize_key( str_replace( '-', '_', tsosi_get_plugin_folder_raw( $file ) ) );
		if ( '' !== $folder && $folder !== $target_folder ) {
			$prefixes[] = $folder;
		}
		$profile = isset( $profiles[ $file ] ) && is_array( $profiles[ $file ] )
			? $profiles[ $file ]
			: tsosi_build_plugin_profile( $file );
		foreach ( array( 'meta_prefixes', 'option_prefixes' ) as $field ) {
			if ( empty( $profile[ $field ] ) || ! is_array( $profile[ $field ] ) ) {
				continue;
			}
			foreach ( $profile[ $field ] as $prefix ) {
				$prefix = sanitize_key( (string) $prefix );
				if ( strlen( $prefix ) >= 5 ) {
					$prefixes[] = $prefix;
				}
			}
		}
	}

	if ( ! tsosi_is_stack_inspector_plugin_file( $target_plugin_file ) ) {
		$prefixes[] = 'tso_stack_inspector';
	}

	$cache[ $target_plugin_file ] = tsosi_refine_prefix_list( array_values( array_unique( array_filter( $prefixes ) ) ) );
	return $cache[ $target_plugin_file ];
}

/**
 * Whether a storage key belongs to another installed plugin, not the scan target.
 *
 * @param string $key                Option or meta key.
 * @param string $target_plugin_file Plugin being scanned.
 * @return bool
 */
function tsosi_scan_is_peer_plugin_storage_key( $key, $target_plugin_file ) {
	$key = sanitize_key( (string) $key );
	if ( '' === $key ) {
		return false;
	}
	foreach ( tsosi_scan_get_peer_plugin_storage_prefixes( $target_plugin_file ) as $prefix ) {
		if ( tsosi_scan_meta_key_matches_prefix( $key, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Remove false positives: keys owned by other plugins or Stack Inspector when scanning elsewhere.
 *
 * @param array<int,array<string,mixed>> $results Scan rows.
 * @param array<string,mixed>            $query   Scan query.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_filter_cross_plugin_false_positives( $results, $query ) {
	if ( ! is_array( $results ) || empty( $results ) ) {
		return is_array( $results ) ? $results : array();
	}

	$target_plugin_file = '';
	if ( is_array( $query ) && isset( $query['mode'] ) && 'plugin' === sanitize_key( (string) $query['mode'] ) ) {
		$target_plugin_file = isset( $query['plugin_file'] ) ? tsosi_sanitize_plugin_file( (string) $query['plugin_file'] ) : '';
	}

	return array_values(
		array_filter(
			$results,
			function ( $row ) use ( $target_plugin_file ) {
				if ( ! is_array( $row ) ) {
					return false;
				}
				$match_type = isset( $row['match_type'] ) ? sanitize_key( (string) $row['match_type'] ) : '';
				if ( 'meta' !== $match_type && 'option' !== $match_type ) {
					return true;
				}
				$key = isset( $row['match_value'] ) ? sanitize_key( (string) $row['match_value'] ) : '';
				if ( '' === $key ) {
					return true;
				}
				if ( tsosi_scan_is_inspector_owned_storage_key( $key ) ) {
					if ( '' !== $target_plugin_file && tsosi_is_stack_inspector_plugin_file( $target_plugin_file ) ) {
						return true;
					}
					return false;
				}
				if ( '' !== $target_plugin_file && tsosi_scan_is_peer_plugin_storage_key( $key, $target_plugin_file ) ) {
					return false;
				}
				return true;
			}
		)
	);
}

/**
 * Drop scan rows whose match value is on the Settings ignore list.
 *
 * @param array<int,array<string,mixed>> $results Scan rows.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_filter_ignored_results( $results ) {
	if ( ! is_array( $results ) || empty( $results ) ) {
		return is_array( $results ) ? $results : array();
	}

	return array_values(
		array_filter(
			$results,
			function ( $row ) {
				if ( ! is_array( $row ) ) {
					return false;
				}
				$value = isset( $row['match_value'] ) ? (string) $row['match_value'] : '';
				return ! tsosi_scan_value_is_ignored( $value );
			}
		)
	);
}

/**
 * Drop the shortcode tags that something else renders right now.
 *
 * Two plugins can register the same tag (Contact Form 7 and Jetpack both answer to
 * [contact-form]); the last one registered is the one that produces the output. A tag
 * whose current callback is not in this plugin's folder says nothing about this plugin.
 * Tags nobody registers (real orphans) are kept.
 *
 * @param string[] $shortcodes  Tags found for the plugin.
 * @param string   $plugin_file Plugin basename.
 * @return string[]
 */
function tsosi_scan_drop_shortcodes_owned_elsewhere( $shortcodes, $plugin_file ) {
	global $shortcode_tags;
	$dir = tsosi_get_plugin_dir( $plugin_file );
	if ( '' === tsosi_get_plugin_folder_raw( $plugin_file ) || '' === $dir || ! is_array( $shortcode_tags ) ) {
		return $shortcodes;
	}
	$kept = array();
	foreach ( $shortcodes as $tag ) {
		$tag = (string) $tag;
		// Dropped only when the callback's file is known and lies outside this plugin; a callback
		// whose file cannot be resolved says nothing, so the tag stays in the scan.
		if ( isset( $shortcode_tags[ $tag ] ) && '' !== tsosi_usage_callback_file( $shortcode_tags[ $tag ] ) && ! tsosi_profile_callback_in_dir( $shortcode_tags[ $tag ], $dir ) ) {
			continue;
		}
		$kept[] = $tag;
	}
	return $kept;
}

/**
 * Build match needles from scan query.
 *
 * @param array<string,mixed> $query Query.
 * @return array<string,mixed>
 */
function tsosi_scan_resolve_needles( $query ) {
	$mode = isset( $query['mode'] ) ? sanitize_key( (string) $query['mode'] ) : 'plugin';

	$shortcodes      = array();
	$blocks          = array();
	$meta_prefixes   = array();
	$option_prefixes = array();
	// Curated prefixes (tsosi_get_known_plugin_signatures()) must survive the "drop short
	// prefixes subsumed by longer ones" refinement applied to the discovered lists below.
	$known_meta   = array();
	$known_option = array();

	if ( 'shortcode' === $mode ) {
		$tag = isset( $query['shortcode'] ) ? tsosi_sanitize_shortcode_tag( (string) $query['shortcode'] ) : '';
		if ( '' !== $tag ) {
			$shortcodes[] = $tag;
		}
	} elseif ( 'block' === $mode ) {
		$name = isset( $query['block'] ) ? tsosi_sanitize_block_name( (string) $query['block'] ) : '';
		if ( '' !== $name ) {
			$blocks[] = $name;
		}
	} elseif ( 'plugin' === $mode ) {
		$plugin_file = isset( $query['plugin_file'] ) ? tsosi_sanitize_plugin_file( (string) $query['plugin_file'] ) : '';
		if ( '' !== $plugin_file ) {
			$profile         = tsosi_build_plugin_profile( $plugin_file );
			$shortcodes      = tsosi_scan_drop_shortcodes_owned_elsewhere( isset( $profile['shortcodes'] ) ? (array) $profile['shortcodes'] : array(), $plugin_file );
			$blocks          = isset( $profile['blocks'] ) ? (array) $profile['blocks'] : array();
			$meta_prefixes   = isset( $profile['meta_prefixes'] ) ? (array) $profile['meta_prefixes'] : array();
			$option_prefixes = isset( $profile['option_prefixes'] ) ? (array) $profile['option_prefixes'] : array();
			$known           = tsosi_get_known_plugin_signatures( $plugin_file );
			if ( ! empty( $known ) ) {
				$known_meta   = array_map( 'sanitize_key', (array) $known['meta_prefixes'] );
				$known_option = array_map( 'sanitize_key', (array) $known['option_prefixes'] );
			}
			if ( empty( $shortcodes ) && empty( $blocks ) && empty( $meta_prefixes ) && empty( $option_prefixes ) ) {
				$folder = tsosi_get_plugin_folder_raw( $plugin_file );
				if ( '' !== $folder && strlen( $folder ) >= 3 ) {
					$slug_prefix       = sanitize_key( str_replace( '-', '_', $folder ) );
					$meta_prefixes[]   = $slug_prefix;
					$option_prefixes[] = $slug_prefix;
				}
			}
		}
	} elseif ( 'theme' === $mode ) {
		$stylesheet      = isset( $query['theme'] ) ? sanitize_text_field( (string) $query['theme'] ) : '';
		$profile         = tsosi_build_theme_profile( $stylesheet );
		$shortcodes      = isset( $profile['shortcodes'] ) ? (array) $profile['shortcodes'] : array();
		$blocks          = isset( $profile['blocks'] ) ? (array) $profile['blocks'] : array();
		$meta_prefixes   = isset( $profile['meta_prefixes'] ) ? (array) $profile['meta_prefixes'] : array();
		$option_prefixes = isset( $profile['option_prefixes'] ) ? (array) $profile['option_prefixes'] : array();
	}

	return array(
		'shortcodes'      => array_values( array_unique( array_filter( $shortcodes ) ) ),
		'blocks'          => array_values( array_unique( array_filter( $blocks ) ) ),
		'meta_keys'       => array(),
		'meta_prefixes'   => array_values(
			array_unique(
				array_merge(
					tsosi_refine_prefix_list(
						array_values(
							array_filter(
								$meta_prefixes,
								function ( $prefix ) {
									return ! tsosi_is_runtime_analytics_storage_key( (string) $prefix );
								}
							)
						)
					),
					$known_meta
				)
			)
		),
		'option_prefixes' => array_values(
			array_unique(
				array_merge(
					tsosi_refine_prefix_list(
						array_values(
							array_filter(
								$option_prefixes,
								function ( $prefix ) {
									return ! in_array( sanitize_key( (string) $prefix ), tsosi_get_core_wp_option_key_blocklist(), true );
								}
							)
						)
					),
					$known_option
				)
			)
		),
	);
}

/**
 * Scan needles are empty.
 *
 * @param array<string,mixed> $needles Needle set.
 * @return bool
 */
function tsosi_scan_needles_are_empty( $needles ) {
	if ( ! is_array( $needles ) ) {
		return true;
	}
	foreach ( array( 'shortcodes', 'blocks', 'meta_keys', 'meta_prefixes', 'option_prefixes' ) as $key ) {
		if ( ! empty( $needles[ $key ] ) && is_array( $needles[ $key ] ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Remove duplicate scan rows (same location, type, and match).
 *
 * @param array<int,array<string,mixed>> $results Result rows.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_dedupe_results( $results ) {
	if ( ! is_array( $results ) || empty( $results ) ) {
		return array();
	}

	$seen = array();
	$out  = array();

	foreach ( $results as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$key = implode(
			'|',
			array(
				isset( $row['source_type'] ) ? (string) $row['source_type'] : '',
				// Two posts can share a title: tell them apart by ID and type so neither is dropped.
				isset( $row['object_id'] ) ? (string) $row['object_id'] : '',
				isset( $row['object_subtype'] ) ? (string) $row['object_subtype'] : '',
				isset( $row['object_label'] ) ? (string) $row['object_label'] : '',
				isset( $row['match_type'] ) ? (string) $row['match_type'] : '',
				isset( $row['match_value'] ) ? (string) $row['match_value'] : '',
				isset( $row['context'] ) ? (string) $row['context'] : '',
			)
		);
		if ( isset( $seen[ $key ] ) ) {
			continue;
		}
		$seen[ $key ] = true;
		$out[]        = $row;
	}

	return $out;
}

/**
 * Scan one post for matches.
 *
 * @param int                 $post_id Post ID.
 * @param array<string,mixed> $needles Resolved needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_post( $post_id, $needles ) {
	$post = get_post( $post_id );
	if ( ! $post instanceof WP_Post ) {
		return array();
	}

	if ( ! is_array( $needles ) ) {
		$needles = array(
			'shortcodes'      => array(),
			'blocks'          => array(),
			'meta_keys'       => array(),
			'meta_prefixes'   => array(),
			'option_prefixes' => array(),
		);
	}

	$found   = array();
	$content = (string) $post->post_content;
	$tags    = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks  = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();

	$found = array_merge( $found, tsosi_scan_content_for_shortcodes( $content, $tags, $post ) );
	$found = array_merge( $found, tsosi_scan_content_for_blocks( $content, $blocks, $post ) );

	if ( ! empty( $needles['meta_prefixes'] ) || ! empty( $needles['meta_keys'] ) ) {
		$found = array_merge( $found, tsosi_scan_post_meta( $post_id, $needles, $post ) );
	}

	$found = array_merge( $found, tsosi_scan_post_builder_meta( $post_id, $needles, $post ) );

	return $found;
}

/**
 * Undo JSON slash escaping ("\/" -> "/") so block comments stored inside JSON blobs
 * (page-builder meta, serialized widget/option values) still read "wp:namespace/block".
 *
 * @param string $text Raw text.
 * @return string
 */
function tsosi_scan_unescape_json_slashes( $text ) {
	$text = (string) $text;
	return false === strpos( $text, '\\/' ) ? $text : str_replace( '\\/', '/', $text );
}

/**
 * Core blocks are stored without a namespace ("<!-- wp:paragraph -->"), while their
 * registered name is "core/paragraph": add the "core/" form so a needle written either
 * way matches.
 *
 * @param string[] $present Block names found in content.
 * @return string[]
 */
function tsosi_scan_expand_core_block_aliases( $present ) {
	$out = array_values( (array) $present );
	foreach ( (array) $present as $name ) {
		if ( '' !== $name && false === strpos( (string) $name, '/' ) ) {
			$out[] = 'core/' . $name;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Scan content for shortcodes.
 *
 * @param string         $content    Content.
 * @param string[]       $shortcodes Tags to find.
 * @param WP_Post|object $post       Post context (a stub object is accepted for menus and widgets).
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_content_for_shortcodes( $content, $shortcodes, $post ) {
	if ( empty( $shortcodes ) || '' === $content ) {
		return array();
	}

	$found = array();
	if ( ! preg_match_all( '/\[([a-z0-9_-]+)/i', $content, $matches ) ) {
		return array();
	}

	$present = array_unique( array_map( 'tsosi_sanitize_shortcode_tag', $matches[1] ) );
	foreach ( $shortcodes as $tag ) {
		$tag = tsosi_sanitize_shortcode_tag( (string) $tag );
		if ( '' !== $tag && in_array( $tag, $present, true ) ) {
			$found[] = tsosi_scan_make_result(
				$post,
				'shortcode',
				$tag,
				__( 'Post content', 'tso-stack-inspector' )
			);
		}
	}
	return $found;
}

/**
 * Scan content for blocks.
 *
 * @param string         $content Content.
 * @param string[]       $blocks  Block names.
 * @param WP_Post|object $post    Post context (a stub object is accepted for menus and widgets).
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_content_for_blocks( $content, $blocks, $post ) {
	if ( empty( $blocks ) || '' === $content ) {
		return array();
	}

	$found = array();
	if ( ! preg_match_all( '/<!--\s*wp:([a-z0-9\/-]+)/i', tsosi_scan_unescape_json_slashes( $content ), $matches ) ) {
		return array();
	}

	$present = tsosi_scan_expand_core_block_aliases( array_unique( array_map( 'tsosi_sanitize_block_name', $matches[1] ) ) );
	foreach ( $blocks as $block_name ) {
		$block_name = tsosi_sanitize_block_name( (string) $block_name );
		// Only fall back to a namespace-root match ("acme/*") when the needle itself
		// has no slash -- otherwise a full "acme/hero-banner" needle would also match
		// an unrelated sibling block like "acme/footer" from the same namespace.
		$has_slash  = false !== strpos( $block_name, '/' );
		$block_root = $has_slash ? '' : $block_name;
		foreach ( $present as $candidate ) {
			if (
				$candidate === $block_name
				|| 0 === strpos( $candidate, $block_name . '/' )
				|| 0 === strpos( $candidate, $block_name . ' ' )
				|| ( '' !== $block_root && 0 === strpos( $candidate, $block_root . '/' ) )
			) {
				$found[] = tsosi_scan_make_result(
					$post,
					'block',
					$candidate,
					__( 'Block editor', 'tso-stack-inspector' )
				);
				break;
			}
		}
	}
	return $found;
}

/**
 * Scan post meta.
 *
 * @param int                 $post_id Post ID.
 * @param array<string,mixed> $needles Needles.
 * @param WP_Post             $post    Post.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_post_meta( $post_id, $needles, $post ) {
	$post_id = absint( $post_id );
	if ( $post_id <= 0 ) {
		return array();
	}

	$keys     = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	$prefixes = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	if ( empty( $keys ) && empty( $prefixes ) ) {
		return array();
	}

	$found        = array();
	$matched_keys = array();

	foreach ( $keys as $meta_key ) {
		$meta_key = sanitize_key( (string) $meta_key );
		if ( '' === $meta_key || in_array( $meta_key, $matched_keys, true ) ) {
			continue;
		}
		if ( tsosi_scan_post_has_meta_key( $post_id, $meta_key ) ) {
			$matched_keys[] = $meta_key;
			$found[]        = tsosi_scan_make_result(
				$post,
				'meta',
				$meta_key,
				__( 'Post meta', 'tso-stack-inspector' )
			);
		}
	}

	if ( empty( $prefixes ) ) {
		return $found;
	}

	$custom_keys = tsosi_scan_post_custom_keys( $post_id );
	if ( ! is_array( $custom_keys ) || empty( $custom_keys ) ) {
		return $found;
	}

	foreach ( $custom_keys as $meta_key ) {
		$meta_key = sanitize_key( (string) $meta_key );
		if ( '' === $meta_key || in_array( $meta_key, $matched_keys, true ) ) {
			continue;
		}
		$match = false;
		foreach ( $prefixes as $prefix ) {
			if ( tsosi_scan_meta_key_matches_prefix( $meta_key, (string) $prefix ) ) {
				$match = true;
				break;
			}
		}
		if ( $match ) {
			$matched_keys[] = $meta_key;
			if ( tsosi_is_runtime_analytics_storage_key( $meta_key ) ) {
				continue;
			}
			$found[] = tsosi_scan_make_result(
				$post,
				'meta',
				$meta_key,
				__( 'Post meta', 'tso-stack-inspector' )
			);
		}
	}

	return $found;
}

/**
 * Scan known page-builder meta blobs.
 *
 * @param int                 $post_id Post ID.
 * @param array<string,mixed> $needles Needles.
 * @param WP_Post             $post    Post.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_post_builder_meta( $post_id, $needles, $post ) {
	$found  = array();
	$tags   = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();

	foreach ( tsosi_scan_collect_builder_blobs( $post_id ) as $value ) {
		$found = array_merge(
			$found,
			tsosi_scan_content_for_shortcodes( $value, $tags, $post ),
			tsosi_scan_content_for_blocks( $value, $blocks, $post )
		);
	}

	return $found;
}

/**
 * Scan widgets, menus, or wp_options blobs.
 *
 * @param array<string,mixed> $target  Target descriptor.
 * @param array<string,mixed> $needles Resolved needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_extra_target( $target, $needles ) {
	$type = isset( $target['type'] ) ? sanitize_key( (string) $target['type'] ) : '';
	if ( 'widgets' === $type ) {
		return tsosi_scan_widgets( $needles );
	}
	if ( 'options' === $type ) {
		return tsosi_scan_options( $needles );
	}
	if ( 'non_autoload_options' === $type ) {
		return tsosi_scan_non_autoload_options( $needles );
	}
	if ( 'menu' === $type ) {
		return tsosi_scan_menu( $target, $needles );
	}
	if ( 'user_meta' === $type ) {
		return tsosi_scan_user_meta( $needles );
	}
	if ( 'term_meta' === $type ) {
		return tsosi_scan_term_meta( $needles );
	}
	if ( 'comment_meta' === $type ) {
		return tsosi_scan_comment_meta( $needles );
	}
	if ( 'theme_mods' === $type ) {
		return tsosi_scan_theme_mods( $needles );
	}
	if ( 'theme_templates' === $type ) {
		return tsosi_scan_theme_templates( $needles );
	}
	if ( 'db_values' === $type ) {
		return tsosi_scan_db_values( $needles );
	}
	return array();
}

/**
 * Convert an option value to searchable text.
 *
 * @param mixed $value Option value.
 * @return string
 */
function tsosi_scan_value_to_blob( $value ) {
	if ( is_string( $value ) ) {
		return $value;
	}
	if ( is_scalar( $value ) ) {
		return (string) $value;
	}
	$encoded = wp_json_encode( $value );
	return is_string( $encoded ) ? $encoded : maybe_serialize( $value );
}

/**
 * Scan blob rows.
 *
 * @param string              $blob        Content blob.
 * @param array<string,mixed> $needles     Needles.
 * @param string              $label       Object label.
 * @param string              $context     Context label.
 * @param string              $edit_url    Edit URL.
 * @param string              $source_type Source type slug.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_blob_rows( $blob, $needles, $label, $context, $edit_url, $source_type ) {
	$found = array();
	$label = (string) $label;

	$found = array_merge( $found, tsosi_scan_rows_for_option_name( $label, $needles, $context, $edit_url, $source_type ) );

	if ( ! is_string( $blob ) || '' === $blob ) {
		return $found;
	}

	// Logs and diagnostics (for example a slow-query log) store raw SQL text, including the
	// LIKE '%[tag%' queries of this very scan, so a "shortcode" found there is not content.
	if ( 'option' === $source_type && tsosi_scan_is_log_option_name( $label ) ) {
		return $found;
	}

	$shortcodes = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks     = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	$display    = tsosi_scan_format_widget_result_label( $label, $source_type );

	foreach ( tsosi_scan_blob_for_shortcodes( $blob, $shortcodes ) as $tag ) {
		$found[] = array(
			'source_type'  => $source_type,
			'object_id'    => 0,
			'object_label' => $display,
			'match_type'   => 'shortcode',
			'match_value'  => $tag,
			'context'      => $context,
			'edit_url'     => $edit_url,
		);
	}

	foreach ( tsosi_scan_blob_for_blocks( $blob, $blocks ) as $block ) {
		$found[] = array(
			'source_type'  => $source_type,
			'object_id'    => 0,
			'object_label' => $display,
			'match_type'   => 'block',
			'match_value'  => $block,
			'context'      => $context,
			'edit_url'     => $edit_url,
		);
	}

	return $found;
}

/**
 * Scan widgets.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_widgets( $needles ) {
	$found       = array();
	$options     = wp_load_alloptions();
	$ctx         = __( 'Widget option', 'tso-stack-inspector' );
	$widgets_url = tsosi_scan_widgets_admin_url();

	foreach ( $options as $option_name => $value ) {
		$name = (string) $option_name;
		if ( 0 !== strpos( $name, 'widget_' ) || 'sidebars_widgets' === $name ) {
			continue;
		}
		$blob  = tsosi_scan_value_to_blob( $value );
		$found = array_merge(
			$found,
			tsosi_scan_blob_rows(
				$blob,
				$needles,
				sanitize_text_field( $name ),
				$ctx,
				$widgets_url,
				'widget'
			)
		);
	}

	$found = array_merge( $found, tsosi_scan_active_widget_instances( $needles, $widgets_url ) );

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Scan autoloaded wp_options for shortcodes/blocks (plugin settings, theme mods, etc.).
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_options( $needles ) {
	if ( tsosi_scan_needles_are_empty( $needles ) ) {
		return array();
	}

	$found         = array();
	$options       = wp_load_alloptions();
	$ctx           = __( 'wp_options', 'tso-stack-inspector' );
	$skip_exact    = array(
		'cron',
		'siteurl',
		'home',
		'blog_charset',
		'db_version',
		'user_roles',
		'active_plugins',
		'recently_activated',
		'rewrite_rules',
	);
	$skip_prefixes = array(
		'_transient_',
		'_site_transient_',
		'widget_',
	);

	foreach ( $options as $option_name => $value ) {
		$name = (string) $option_name;
		if ( in_array( $name, $skip_exact, true ) ) {
			continue;
		}
		if ( tsosi_is_sensitive_storage_option_name( $name ) ) {
			continue;
		}
		foreach ( $skip_prefixes as $prefix ) {
			if ( 0 === strpos( $name, $prefix ) ) {
				continue 2;
			}
		}

		$blob = tsosi_scan_value_to_blob( $value );
		if ( strlen( $blob ) > 500000 ) {
			continue;
		}

		$found = array_merge(
			$found,
			tsosi_scan_rows_for_option_name( sanitize_text_field( $name ), $needles, $ctx, '', 'option' )
		);
		$found = array_merge(
			$found,
			tsosi_scan_blob_rows(
				$blob,
				$needles,
				sanitize_text_field( $name ),
				$ctx,
				'',
				'option'
			)
		);
	}

	return $found;
}

/**
 * Admin URL for editing widgets (classic or block editor screen).
 *
 * @return string
 */
function tsosi_scan_widgets_admin_url() {
	if ( function_exists( 'wp_use_widgets_block_editor' ) && wp_use_widgets_block_editor() ) {
		return admin_url( 'widgets.php' );
	}
	return admin_url( 'widgets.php' );
}

/**
 * Map widget instance IDs to sidebar IDs -- only for sidebars the active theme actually
 * registers and renders right now.
 *
 * Switching themes doesn't move a widget to "Inactive widgets": WordPress keeps it under
 * its original sidebar_id in the 'sidebars_widgets' option even when that sidebar no
 * longer exists in $wp_registered_sidebars, ready to reappear if the old theme comes
 * back. Without the $wp_registered_sidebars check, such a widget -- not rendered
 * anywhere on the current site -- would be reported as "active in a sidebar" just like a
 * genuinely displayed one, which is exactly the kind of "looks active but isn't" mismatch
 * this scanner exists to avoid.
 *
 * @return array<string,string>
 */
function tsosi_scan_get_widget_sidebar_map() {
	$sidebars = get_option( 'sidebars_widgets', array() );
	$map      = array();
	if ( ! is_array( $sidebars ) ) {
		return $map;
	}
	global $wp_registered_sidebars;
	$registered = is_array( $wp_registered_sidebars ) ? $wp_registered_sidebars : array();

	foreach ( $sidebars as $sidebar_id => $widget_ids ) {
		if ( ! is_array( $widget_ids ) || 'wp_inactive_widgets' === $sidebar_id ) {
			continue;
		}
		if ( ! isset( $registered[ $sidebar_id ] ) ) {
			continue;
		}
		foreach ( $widget_ids as $widget_id ) {
			if ( is_string( $widget_id ) && '' !== $widget_id ) {
				$map[ $widget_id ] = (string) $sidebar_id;
			}
		}
	}
	return $map;
}

/**
 * Widget instances that are NOT shown on the site: the "Inactive widgets" area, and any
 * sidebar the active theme no longer registers (e.g. after a theme switch).
 *
 * @return array<string,string> Instance id => sidebar id.
 */
function tsosi_scan_get_inactive_widget_map() {
	$sidebars = get_option( 'sidebars_widgets', array() );
	$map      = array();
	if ( ! is_array( $sidebars ) ) {
		return $map;
	}
	global $wp_registered_sidebars;
	$registered = is_array( $wp_registered_sidebars ) ? $wp_registered_sidebars : array();

	foreach ( $sidebars as $sidebar_id => $widget_ids ) {
		if ( ! is_array( $widget_ids ) ) {
			continue;
		}
		if ( 'wp_inactive_widgets' !== $sidebar_id && isset( $registered[ $sidebar_id ] ) ) {
			continue;
		}
		foreach ( $widget_ids as $widget_id ) {
			if ( is_string( $widget_id ) && '' !== $widget_id ) {
				$map[ $widget_id ] = (string) $sidebar_id;
			}
		}
	}
	return $map;
}

/**
 * Instances of the plugin's widgets that sit in an inactive area.
 *
 * @param string[] $prefixes Option / widget id_base prefixes of the plugin.
 * @return string[] Instance ids (e.g. "myplugin_widget-3").
 */
function tsosi_scan_inactive_widget_instances( $prefixes ) {
	// WordPress core widgets share generic names ("search", "text"...): never attribute them to a plugin.
	$core_bases = array( 'archives', 'audio', 'block', 'calendar', 'categories', 'custom_html', 'media_audio', 'media_gallery', 'media_image', 'media_video', 'meta', 'nav_menu', 'pages', 'recent-comments', 'recent-posts', 'rss', 'search', 'tag_cloud', 'text' );
	$found      = array();
	foreach ( tsosi_scan_get_inactive_widget_map() as $instance_id => $sidebar_id ) {
		if ( in_array( preg_replace( '/-\d+$/', '', (string) $instance_id ), $core_bases, true ) ) {
			continue;
		}
		foreach ( (array) $prefixes as $prefix ) {
			if ( tsosi_scan_option_name_matches_prefix( (string) $instance_id, (string) $prefix ) ) {
				$found[] = (string) $instance_id;
				break;
			}
		}
	}
	return $found;
}

/**
 * Human-readable sidebar name.
 *
 * @param string $sidebar_id Sidebar ID.
 * @return string
 */
function tsosi_scan_sidebar_label( $sidebar_id ) {
	$sidebar_id = (string) $sidebar_id;
	if ( '' === $sidebar_id ) {
		return '';
	}
	global $wp_registered_sidebars;
	if ( is_array( $wp_registered_sidebars ) && isset( $wp_registered_sidebars[ $sidebar_id ]['name'] ) ) {
		return (string) $wp_registered_sidebars[ $sidebar_id ]['name'];
	}
	return $sidebar_id;
}

/**
 * Sidebars where a widget option or instance is active.
 *
 * @param string $option_or_instance Widget option name or instance id.
 * @return string[]
 */
function tsosi_scan_widget_sidebar_names( $option_or_instance ) {
	$option_or_instance = (string) $option_or_instance;
	$map                = tsosi_scan_get_widget_sidebar_map();
	$base               = preg_replace( '/-\d+$/', '', $option_or_instance );
	$base               = preg_replace( '/^widget_/', '', $base );
	$names              = array();

	foreach ( $map as $instance_id => $sidebar_id ) {
		$instance_base = preg_replace( '/-\d+$/', '', (string) $instance_id );
		if ( $instance_id === $option_or_instance || $instance_base === $base ) {
			$label = tsosi_scan_sidebar_label( $sidebar_id );
			if ( '' !== $label ) {
				$names[ $label ] = true;
			}
		}
	}

	return array_keys( $names );
}

/**
 * Label for widget rows: option name + sidebar when known.
 *
 * @param string $option_name Option or instance name.
 * @param string $source_type Source type slug.
 * @return string
 */
function tsosi_scan_format_widget_result_label( $option_name, $source_type ) {
	$option_name = sanitize_text_field( (string) $option_name );
	if ( 'widget' !== $source_type || '' === $option_name ) {
		return $option_name;
	}
	$sidebars = tsosi_scan_widget_sidebar_names( $option_name );
	if ( empty( $sidebars ) ) {
		return $option_name;
	}
	return $option_name . ' → ' . implode( ', ', $sidebars );
}

/**
 * Whether an option/widget name matches a plugin option prefix needle.
 *
 * @param string $option_name Option name.
 * @param string $prefix      Prefix needle.
 * @return bool
 */
function tsosi_scan_option_name_matches_prefix( $option_name, $prefix ) {
	$option_name = tsosi_sanitize_option_prefix( $option_name );
	$prefix      = tsosi_sanitize_option_prefix( $prefix );
	if ( '' === $option_name || '' === $prefix || 'sidebars_widgets' === $option_name ) {
		return false;
	}
	if ( tsosi_scan_meta_key_matches_prefix( $option_name, $prefix ) ) {
		return true;
	}
	if ( 0 === strpos( $option_name, 'widget_' ) ) {
		$inner = substr( $option_name, 7 );
		if ( tsosi_scan_meta_key_matches_prefix( $inner, $prefix ) ) {
			return true;
		}
	}
	$instance_base = preg_replace( '/-\d+$/', '', $option_name );
	if ( $instance_base !== $option_name && tsosi_scan_meta_key_matches_prefix( $instance_base, $prefix ) ) {
		return true;
	}
	return false;
}

/**
 * Match rows when the wp_options row name itself belongs to the plugin.
 *
 * @param string              $option_name Option name.
 * @param array<string,mixed> $needles     Needles.
 * @param string              $context     Context label.
 * @param string              $edit_url    Edit URL.
 * @param string              $source_type Source type.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_rows_for_option_name( $option_name, $needles, $context, $edit_url, $source_type ) {
	$prefixes = isset( $needles['option_prefixes'] ) && is_array( $needles['option_prefixes'] )
		? $needles['option_prefixes']
		: array();
	if ( empty( $prefixes ) ) {
		return array();
	}

	$option_name = sanitize_text_field( (string) $option_name );
	foreach ( $prefixes as $prefix ) {
		if ( ! tsosi_scan_option_name_matches_prefix( $option_name, (string) $prefix ) ) {
			continue;
		}
		return array(
			array(
				'source_type'  => $source_type,
				'object_id'    => 0,
				'object_label' => tsosi_scan_format_widget_result_label( $option_name, $source_type ),
				'match_type'   => 'option',
				'match_value'  => $option_name,
				'context'      => $context,
				'edit_url'     => $edit_url,
			),
		);
	}

	return array();
}

/**
 * Active widget instances listed in sidebars_widgets. The context label is always
 * "Active widget in sidebar" (hardcoded below, not caller-configurable) because that's
 * what genuinely distinguishes this from a generic widget-option match.
 *
 * @param array<string,mixed> $needles  Needles.
 * @param string              $edit_url Edit URL.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_active_widget_instances( $needles, $edit_url ) {
	$prefixes = isset( $needles['option_prefixes'] ) && is_array( $needles['option_prefixes'] )
		? $needles['option_prefixes']
		: array();
	if ( empty( $prefixes ) ) {
		return array();
	}

	$found = array();
	$seen  = array();
	$map   = tsosi_scan_get_widget_sidebar_map();

	foreach ( $map as $instance_id => $sidebar_id ) {
		foreach ( $prefixes as $prefix ) {
			if ( ! tsosi_scan_option_name_matches_prefix( (string) $instance_id, (string) $prefix ) ) {
				continue;
			}
			$widget_option = 'widget_' . preg_replace( '/-\d+$/', '', (string) $instance_id );
			$key           = $widget_option . '|' . (string) $sidebar_id;
			if ( isset( $seen[ $key ] ) ) {
				break;
			}
			$seen[ $key ] = true;
			$sidebar_name = tsosi_scan_sidebar_label( $sidebar_id );
			$found[]      = array(
				'source_type'   => 'widget',
				'object_id'     => 0,
				'object_label'  => $widget_option . ( $sidebar_name ? ' → ' . $sidebar_name : '' ),
				'match_type'    => 'option',
				'match_value'   => $widget_option,
				'active_widget' => true,
				'context'       => __( 'Active widget in sidebar', 'tso-stack-inspector' ),
				'edit_url'      => $edit_url,
			);
			break;
		}
	}

	return $found;
}

/**
 * Sanitize a wp_options name/prefix while keeping hyphens
 * (e.g. theme_mods_my-child-theme).
 *
 * @param string $prefix Raw prefix.
 * @return string
 */
function tsosi_sanitize_option_prefix( $prefix ) {
	$prefix = strtolower( (string) $prefix );
	$prefix = preg_replace( '/[^a-z0-9_\-]/', '', $prefix );
	return is_string( $prefix ) ? $prefix : '';
}

/**
 * Scan non-autoload wp_options rows that match plugin option prefixes.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_non_autoload_options( $needles ) {
	$prefixes = isset( $needles['option_prefixes'] ) && is_array( $needles['option_prefixes'] )
		? array_values( array_filter( $needles['option_prefixes'] ) )
		: array();
	if ( empty( $prefixes ) ) {
		return array();
	}

	global $wpdb;

	$found = array();
	$ctx   = __( 'wp_options (no autoload)', 'tso-stack-inspector' );
	$seen  = array();

	foreach ( $prefixes as $prefix ) {
		$prefix = tsosi_sanitize_option_prefix( (string) $prefix );
		if ( strlen( $prefix ) < 3 ) {
			continue;
		}
		$like        = $wpdb->esc_like( $prefix ) . '%';
		$autoload_on = tsosi_autoload_on_values();
		$in          = implode( ',', array_fill( 0, count( $autoload_on ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only scan of option names.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders list built from a fixed array of autoload flags.
				"SELECT option_name FROM {$wpdb->options} WHERE autoload NOT IN ({$in}) AND option_name LIKE %s LIMIT 200",
				...array_merge( $autoload_on, array( $like ) )
			)
		);

		if ( ! is_array( $rows ) ) {
			continue;
		}
		foreach ( $rows as $option_name ) {
			$option_name = tsosi_sanitize_option_prefix( (string) $option_name );
			if ( '' === $option_name || isset( $seen[ $option_name ] ) ) {
				continue;
			}
			if ( tsosi_is_sensitive_storage_option_name( $option_name ) ) {
				continue;
			}
			$seen[ $option_name ] = true;
			$found[]              = array(
				'source_type'    => 'option',
				'object_id'      => 0,
				'object_label'   => $option_name,
				'object_subtype' => '',
				'match_type'     => 'option',
				'match_value'    => $option_name,
				'context'        => $ctx,
				'edit_url'       => '',
			);
			$value                = get_option( $option_name );
			$blob                 = tsosi_scan_value_to_blob( $value );
			if ( strlen( $blob ) > 500000 ) {
				continue;
			}
			$found = array_merge(
				$found,
				tsosi_scan_blob_rows(
					$blob,
					$needles,
					$option_name,
					$ctx,
					'',
					'option'
				)
			);
		}
	}

	return $found;
}

/**
 * Scan menu.
 *
 * @param array<string,mixed> $target Menu target.
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_menu( $target, $needles ) {
	$term_id = isset( $target['term_id'] ) ? absint( $target['term_id'] ) : 0;
	if ( $term_id <= 0 ) {
		return array();
	}

	$items = wp_get_nav_menu_items( $term_id );
	$found = array();
	$name  = isset( $target['name'] ) ? (string) $target['name'] : (string) $term_id;

	if ( ! is_array( $items ) ) {
		return array();
	}

	foreach ( $items as $item ) {
		if ( ! $item instanceof WP_Post ) {
			continue;
		}
		$content = (string) $item->post_content . ' ' . (string) $item->post_title;
		foreach ( tsosi_scan_content_for_shortcodes( $content, $needles['shortcodes'], $item ) as $row ) {
			$row['source_type']  = 'menu';
			$row['object_label'] = $name;
			$row['context']      = __( 'Navigation menu', 'tso-stack-inspector' );
			$row['edit_url']     = admin_url( 'nav-menus.php?action=edit&menu=' . $term_id );
			$found[]             = $row;
		}
		foreach ( tsosi_scan_content_for_blocks( $content, $needles['blocks'], $item ) as $row ) {
			$row['source_type']  = 'menu';
			$row['object_label'] = $name;
			$row['context']      = __( 'Navigation menu', 'tso-stack-inspector' );
			$row['edit_url']     = admin_url( 'nav-menus.php?action=edit&menu=' . $term_id );
			$found[]             = $row;
		}
	}

	return $found;
}

/**
 * Scan blob for shortcodes.
 *
 * @param string   $blob       Serialized content.
 * @param string[] $shortcodes Tags.
 * @return string[]
 */
function tsosi_scan_blob_for_shortcodes( $blob, $shortcodes ) {
	if ( empty( $shortcodes ) || '' === $blob ) {
		return array();
	}
	$hits = array();
	if ( ! preg_match_all( '/\[([a-z0-9_-]+)/i', $blob, $matches ) ) {
		return array();
	}
	$present = array_unique( array_map( 'tsosi_sanitize_shortcode_tag', $matches[1] ) );
	foreach ( $shortcodes as $tag ) {
		$tag = tsosi_sanitize_shortcode_tag( (string) $tag );
		if ( '' !== $tag && in_array( $tag, $present, true ) ) {
			$hits[] = $tag;
		}
	}
	return $hits;
}

/**
 * Scan blob for blocks.
 *
 * @param string   $blob   Content blob.
 * @param string[] $blocks Block names.
 * @return string[]
 */
function tsosi_scan_blob_for_blocks( $blob, $blocks ) {
	if ( empty( $blocks ) || '' === $blob ) {
		return array();
	}
	$hits = array();
	if ( ! preg_match_all( '/<!--\s*wp:([a-z0-9\/-]+)/i', tsosi_scan_unescape_json_slashes( $blob ), $matches ) ) {
		return array();
	}
	$present = tsosi_scan_expand_core_block_aliases( array_unique( array_map( 'tsosi_sanitize_block_name', $matches[1] ) ) );
	foreach ( $blocks as $block_name ) {
		$block_name = tsosi_sanitize_block_name( (string) $block_name );
		// Only fall back to a namespace-root match ("acme/*") when the needle itself
		// has no slash -- same reasoning as tsosi_scan_content_for_blocks(). Unlike
		// that version, this one used to always derive $block_root from the text
		// before the first "/" even when the needle already had a full
		// "namespace/block" name, so searching for the specific block
		// "acme/hero-banner" in a widget/wp_options blob also matched an unrelated
		// sibling block like "acme/footer" from the same namespace.
		$has_slash  = false !== strpos( $block_name, '/' );
		$block_root = $has_slash ? '' : $block_name;
		foreach ( $present as $candidate ) {
			if (
				$candidate === $block_name
				|| 0 === strpos( $candidate, $block_name . '/' )
				|| ( '' !== $block_root && 0 === strpos( $candidate, $block_root . '/' ) )
			) {
				$hits[] = $candidate;
				break;
			}
		}
	}
	return $hits;
}

/**
 * Whether a post meta key belongs to a plugin prefix.
 *
 * @param string $meta_key Meta key.
 * @param string $prefix   Prefix to match.
 * @return bool
 */
function tsosi_scan_meta_key_matches_prefix( $meta_key, $prefix ) {
	$meta_key = sanitize_key( (string) $meta_key );
	// The key is compared without its leading underscores, so the prefix must be too
	// (a curated prefix such as "_require_file_renaming" could never match otherwise).
	$prefix = ltrim( sanitize_key( (string) $prefix ), '_' );
	if ( '' === $meta_key || '' === $prefix ) {
		return false;
	}

	$normalized = ltrim( $meta_key, '_' );
	if ( 0 !== strpos( $normalized, $prefix ) ) {
		return false;
	}

	$next = strlen( $prefix );
	if ( strlen( $normalized ) === $next ) {
		return true;
	}

	$separator = $normalized[ $next ];
	return '_' === $separator || '-' === $separator;
}

/**
 * Resolve an admin edit URL for a scanned post-like object.
 *
 * @param WP_Post|object|null $post Post object.
 * @return string
 */
function tsosi_scan_get_edit_url( $post ) {
	if ( ! $post instanceof WP_Post ) {
		return '';
	}

	$link = get_edit_post_link( $post, 'raw' );
	if ( is_string( $link ) && '' !== $link ) {
		return $link;
	}

	if ( in_array( $post->post_type, array( 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_block' ), true ) ) {
		return admin_url( 'site-editor.php' );
	}

	return '';
}

/**
 * Normalize one scan hit row.
 *
 * @param WP_Post|null $post        Post object (null when there is none).
 * @param string       $match_type  shortcode|block|meta.
 * @param string       $match_value Value.
 * @param string       $context     Human context.
 * @return array<string,mixed>
 */
function tsosi_scan_make_result( $post, $match_type, $match_value, $context ) {
	$post_id   = $post instanceof WP_Post ? (int) $post->ID : 0;
	$title     = $post instanceof WP_Post ? get_the_title( $post ) : '';
	$type      = $post instanceof WP_Post ? (string) $post->post_type : '';
	$edit_link = tsosi_scan_get_edit_url( $post );

	return array(
		'source_type'    => 'post',
		'object_id'      => $post_id,
		'object_label'   => '' !== $title ? $title : '#' . $post_id,
		'object_subtype' => sanitize_key( $type ),
		'match_type'     => sanitize_key( $match_type ),
		'match_value'    => sanitize_text_field( (string) $match_value ),
		'context'        => sanitize_text_field( (string) $context ),
		'edit_url'       => $edit_link,
	);
}

/**
 * Source file of a shortcode callback ('' when it cannot be resolved).
 *
 * @param mixed $callback Shortcode callback (function name, array, Closure or invokable object).
 * @return string Normalized absolute path, or ''.
 */
function tsosi_callable_source_file( $callback ) {
	try {
		if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
			$callback = explode( '::', $callback, 2 );
		}
		if ( is_array( $callback ) && 2 === count( $callback ) ) {
			$reflection = new ReflectionMethod( $callback[0], (string) $callback[1] );
		} elseif ( is_object( $callback ) && ! ( $callback instanceof Closure ) && method_exists( $callback, '__invoke' ) ) {
			$reflection = new ReflectionMethod( $callback, '__invoke' );
		} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
			$reflection = new ReflectionFunction( $callback );
		} else {
			return '';
		}
		$file = $reflection->getFileName();
	} catch ( Throwable $e ) {
		return '';
	}
	return is_string( $file ) ? wp_normalize_path( $file ) : '';
}

/**
 * Human-readable owner (plugin, theme or WordPress) of a PHP source file.
 *
 * @param string $file Normalized absolute path.
 * @return string Owner label, or '' when unknown.
 */
function tsosi_source_file_owner( $file ) {
	static $ctx = null;
	if ( '' === $file ) {
		return '';
	}
	if ( null === $ctx ) {
		$by_folder = array();
		$by_file   = array();
		foreach ( tsosi_get_installed_plugins() as $plugin_file => $data ) {
			$name = isset( $data['Name'] ) ? (string) $data['Name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$folder = tsosi_get_plugin_folder_raw( $plugin_file );
			if ( '' === $folder ) {
				$by_file[ basename( (string) $plugin_file ) ] = $name;
			} else {
				$by_folder[ $folder ] = $name;
			}
		}
		$ctx = array(
			'plugins' => wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) ),
			'mu'      => wp_normalize_path( trailingslashit( WPMU_PLUGIN_DIR ) ),
			'themes'  => wp_normalize_path( trailingslashit( get_theme_root() ) ),
			'core'    => array(
				wp_normalize_path( ABSPATH . WPINC . '/' ),
				wp_normalize_path( ABSPATH . 'wp-admin/' ),
			),
			'folders' => $by_folder,
			'files'   => $by_file,
		);
	}

	if ( 0 === strpos( $file, $ctx['plugins'] ) ) {
		$rel   = substr( $file, strlen( $ctx['plugins'] ) );
		$slash = strpos( $rel, '/' );
		if ( false === $slash ) {
			return isset( $ctx['files'][ $rel ] ) ? $ctx['files'][ $rel ] : $rel;
		}
		$folder = substr( $rel, 0, $slash );
		return isset( $ctx['folders'][ $folder ] ) ? $ctx['folders'][ $folder ] : $folder;
	}
	if ( 0 === strpos( $file, $ctx['mu'] ) ) {
		$rel = substr( $file, strlen( $ctx['mu'] ) );
		$rel = false !== strpos( $rel, '/' ) ? substr( $rel, 0, (int) strpos( $rel, '/' ) ) : (string) preg_replace( '/\.php$/', '', $rel );
		/* translators: %s: must-use plugin name */
		return sprintf( __( '%s (must-use plugin)', 'tso-stack-inspector' ), $rel );
	}
	if ( 0 === strpos( $file, $ctx['themes'] ) ) {
		$rel   = substr( $file, strlen( $ctx['themes'] ) );
		$slash = strpos( $rel, '/' );
		$slug  = false === $slash ? $rel : substr( $rel, 0, $slash );
		$name  = (string) wp_get_theme( $slug )->get( 'Name' );
		/* translators: %s: theme name */
		return sprintf( __( '%s (theme)', 'tso-stack-inspector' ), '' !== $name ? $name : $slug );
	}
	foreach ( $ctx['core'] as $core_dir ) {
		if ( 0 === strpos( $file, $core_dir ) ) {
			return 'WordPress';
		}
	}
	return '';
}

/**
 * Owner of every shortcode registered right now (tag => plugin, theme or WordPress).
 *
 * Resolved from the file that defines each shortcode callback.
 *
 * @return array<string,string>
 */
function tsosi_get_shortcode_owners() {
	static $memo = null;
	if ( null !== $memo ) {
		return $memo;
	}
	$memo = array();
	global $shortcode_tags;
	if ( ! is_array( $shortcode_tags ) ) {
		return $memo;
	}
	foreach ( $shortcode_tags as $tag => $callback ) {
		$clean = tsosi_sanitize_shortcode_tag( (string) $tag );
		if ( '' === $clean ) {
			continue;
		}
		$owner = tsosi_source_file_owner( tsosi_callable_source_file( $callback ) );
		if ( '' !== $owner ) {
			$memo[ $clean ] = $owner;
		}
	}
	return $memo;
}

/**
 * Plugin name for each shortcode tag found in plugin code (tag => plugin name).
 *
 * @param array<string,array<string,mixed>> $profiles Plugin profiles.
 * @return array<string,string>
 */
function tsosi_get_profile_shortcode_owners( $profiles ) {
	$out = array();
	foreach ( (array) $profiles as $profile ) {
		if ( ! is_array( $profile ) || empty( $profile['shortcodes'] ) || empty( $profile['name'] ) ) {
			continue;
		}
		foreach ( (array) $profile['shortcodes'] as $tag ) {
			$clean = tsosi_sanitize_shortcode_tag( (string) $tag );
			if ( '' !== $clean && ! isset( $out[ $clean ] ) ) {
				$out[ $clean ] = (string) $profile['name'];
			}
		}
	}
	return $out;
}

/**
 * List registered shortcodes with zero scan (inventory only).
 *
 * @return array<int,array<string,mixed>>
 */
function tsosi_get_registered_shortcode_inventory() {
	// Only the registered tags are listed: no need to load/build any plugin profile.
	$inventory = tsosi_get_shortcode_inventory( array() );
	$owners    = tsosi_get_shortcode_owners();
	$rows      = array();

	foreach ( $inventory['registered_tags'] as $tag ) {
		$rows[] = array(
			'tag'        => $tag,
			'registered' => true,
			'owner'      => isset( $owners[ $tag ] ) ? $owners[ $tag ] : '',
		);
	}

	return $rows;
}

/**
 * Shortcode tags for the finder dropdown (registered vs code discovery).
 *
 * @param array<string,array<string,mixed>>|null $profiles Plugin profiles to use (e.g. the cached ones, or an
 *                                                         empty array while the cache is warming); null builds/loads them all.
 * @return array{registered_tags:string[],plugin_code_tags:string[],all_tags:string[]}
 */
function tsosi_get_shortcode_inventory( $profiles = null ) {
	$registered_map = array();
	$plugin_map     = array();

	global $shortcode_tags;
	if ( is_array( $shortcode_tags ) ) {
		foreach ( array_keys( $shortcode_tags ) as $tag ) {
			$clean = tsosi_sanitize_shortcode_tag( (string) $tag );
			if ( '' !== $clean ) {
				$registered_map[ $clean ] = true;
			}
		}
	}

	if ( ! is_array( $profiles ) ) {
		$profiles = tsosi_get_all_plugin_profiles();
	}
	foreach ( $profiles as $profile ) {
		if ( ! is_array( $profile ) || empty( $profile['shortcodes'] ) ) {
			continue;
		}
		foreach ( (array) $profile['shortcodes'] as $tag ) {
			$clean = tsosi_sanitize_shortcode_tag( (string) $tag );
			if ( '' !== $clean ) {
				$plugin_map[ $clean ] = true;
			}
		}
	}

	$registered_tags  = array_keys( $registered_map );
	$plugin_code_tags = array_values( array_diff( array_keys( $plugin_map ), $registered_tags ) );
	$all_tags         = array_values( array_unique( array_merge( $registered_tags, $plugin_code_tags ) ) );
	sort( $registered_tags );
	sort( $plugin_code_tags );
	sort( $all_tags );

	return array(
		'registered_tags'  => $registered_tags,
		'plugin_code_tags' => $plugin_code_tags,
		'all_tags'         => $all_tags,
	);
}

/**
 * Block names for the block finder dropdown (plugin signatures + registered blocks).
 *
 * @param array<string,array<string,mixed>>|null $profiles Plugin profiles to use (see tsosi_get_shortcode_inventory()).
 * @return array{plugin_blocks:string[],registered_blocks:string[]}
 */
function tsosi_get_block_inventory( $profiles = null ) {
	$registered_map = array();
	$plugin_map     = array();

	if ( class_exists( 'WP_Block_Type_Registry' ) ) {
		$registry = WP_Block_Type_Registry::get_instance();
		$blocks   = $registry->get_all_registered();
		if ( is_array( $blocks ) ) {
			foreach ( array_keys( $blocks ) as $block_name ) {
				$clean = tsosi_sanitize_block_name( (string) $block_name );
				if ( '' !== $clean ) {
					$registered_map[ $clean ] = true;
				}
			}
		}
	}

	if ( ! is_array( $profiles ) ) {
		$profiles = tsosi_get_all_plugin_profiles();
	}
	foreach ( $profiles as $profile ) {
		if ( ! is_array( $profile ) || empty( $profile['blocks'] ) ) {
			continue;
		}
		foreach ( (array) $profile['blocks'] as $block_name ) {
			$clean = tsosi_sanitize_block_name( (string) $block_name );
			if ( '' !== $clean ) {
				$plugin_map[ $clean ]     = true;
				$registered_map[ $clean ] = true;
			}
		}
	}

	$plugin_blocks = array_keys( $plugin_map );
	$all_blocks    = array_keys( $registered_map );
	sort( $plugin_blocks );
	sort( $all_blocks );

	return array(
		'plugin_blocks'     => $plugin_blocks,
		'registered_blocks' => $all_blocks,
	);
}
