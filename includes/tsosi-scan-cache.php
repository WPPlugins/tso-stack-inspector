<?php
/**
 * Site content index cache for fast repeat scans (needle-agnostic layer).
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX' ) ) {
	define( 'TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX', 'tso_stack_inspector_content_cache_' );
}

if ( ! defined( 'TSOSI_CONTENT_CACHE_TTL' ) ) {
	define( 'TSOSI_CONTENT_CACHE_TTL', DAY_IN_SECONDS );
}

/**
 * Per-user transient key for the content index cache.
 *
 * @return string
 */
function tsosi_content_cache_transient_key() {
	$user_id = get_current_user_id();
	if ( $user_id <= 0 ) {
		return TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX . '0';
	}
	return TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX . $user_id;
}

/**
 * Delete cached site index for the current user (files + transient).
 *
 * @return void
 */
function tsosi_flush_content_cache() {
	delete_transient( tsosi_content_cache_transient_key() );
	tsosi_scan_delete_build_index();
	tsosi_scan_delete_user_cache_files();
}

/**
 * Delete content-index caches for every user (transients + uploads JSON).
 *
 * @return void
 */
function tsosi_flush_all_content_caches() {
	global $wpdb;

	$like         = '_transient_' . $wpdb->esc_like( TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX ) . '%';
	$like_timeout = '_transient_timeout_' . $wpdb->esc_like( TSOSI_TRANSIENT_CONTENT_CACHE_PREFIX ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- admin flush of all content-cache transients.
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$like,
			$like_timeout
		)
	);

	$dir = tsosi_scan_cache_storage_dir();
	if ( '' === $dir ) {
		return;
	}
	$files = glob( $dir . '/cache-*.json' );
	if ( ! is_array( $files ) ) {
		return;
	}
	foreach ( $files as $file ) {
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
}

/**
 * Uploads path for cache JSON files (empty when unavailable).
 *
 * @return string
 */
function tsosi_scan_cache_storage_dir() {
	$dir = tsosi_get_uploads_dir();
	if ( ! empty( $dir['error'] ) || '' === $dir['path'] ) {
		return '';
	}
	return untrailingslashit( $dir['path'] );
}

/**
 * Scan content cache storage ready.
 *
 * @return bool
 */
function tsosi_scan_content_cache_storage_ready() {
	return '' !== tsosi_scan_cache_storage_dir();
}

/**
 * Scan cache user suffix.
 *
 * @return string
 */
function tsosi_scan_cache_user_suffix() {
	return 'u' . max( 0, (int) get_current_user_id() );
}

/**
 * Scan cache index filename.
 *
 * @param string $fingerprint Content fingerprint.
 * @return string Basename only.
 */
function tsosi_scan_cache_index_filename( $fingerprint ) {
	$fp = preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $fingerprint ) );
	return 'cache-index-' . tsosi_scan_cache_user_suffix() . '-' . $fp . '.json';
}

/**
 * Scan cache build filename.
 *
 * @return string Basename only.
 */
function tsosi_scan_cache_build_filename() {
	return 'cache-build-' . tsosi_scan_cache_user_suffix() . '.json';
}

/**
 * Post-ID list for the current user's scan or index job.
 *
 * @return string Basename only.
 */
function tsosi_scan_cache_ids_filename() {
	return 'cache-ids-' . tsosi_scan_cache_user_suffix() . '.json';
}

/**
 * One appended batch of the in-progress site index.
 *
 * @param int $part 1-based part number.
 * @return string Basename only.
 */
function tsosi_scan_cache_part_filename( $part ) {
	return 'cache-part-' . tsosi_scan_cache_user_suffix() . '-' . absint( $part ) . '.json';
}

/**
 * Legacy scan results, kept out of the job transient.
 *
 * @return string Basename only.
 */
function tsosi_scan_cache_legacy_filename() {
	return 'cache-legacy-' . tsosi_scan_cache_user_suffix() . '.json';
}

/**
 * Scan cache file path.
 *
 * @param string $basename File basename inside plugin uploads dir.
 * @return string Absolute path or empty.
 */
function tsosi_scan_cache_file_path( $basename ) {
	$dir = tsosi_scan_cache_storage_dir();
	if ( '' === $dir ) {
		return '';
	}
	$safe = basename( (string) $basename );
	if ( '' === $safe || ! preg_match( '/^cache-(index|build|part|ids|legacy)-u\d+|^cache-profile-partial\.json$|^history-u\d+-|^replace-backup-u\d+-/', $safe ) ) {
		return '';
	}
	return $dir . '/' . $safe;
}

/**
 * JSON-encode a cache value.
 *
 * Invalid UTF-8 is substituted so one bad post does not make the whole file fail.
 * Returns '' when the value still cannot be encoded; the caller skips that post.
 *
 * @param mixed $data Value.
 * @return string
 */
function tsosi_scan_json_encode( $data ) {
	$flags = defined( 'JSON_INVALID_UTF8_SUBSTITUTE' ) ? JSON_INVALID_UTF8_SUBSTITUTE : 0;
	$json  = wp_json_encode( $data, $flags );
	return is_string( $json ) ? $json : '';
}

/**
 * Scan cache read json file.
 *
 * @param string $path Absolute JSON file path.
 * @return array<string,mixed>|null
 */
function tsosi_scan_cache_read_json_file( $path ) {
	if ( '' === $path || ! is_readable( $path ) ) {
		return null;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- non-executable JSON cache in plugin uploads.
	$raw = file_get_contents( $path );
	if ( false === $raw || '' === $raw ) {
		return null;
	}
	$data = json_decode( $raw, true );
	return is_array( $data ) ? $data : null;
}

/**
 * Scan cache write json file.
 *
 * @param string       $path Absolute JSON file path.
 * @param array<mixed> $data Data to encode.
 * @return bool
 */
function tsosi_scan_cache_write_json_file( $path, $data ) {
	if ( '' === $path || ! is_array( $data ) ) {
		return false;
	}
	$json = tsosi_scan_json_encode( $data );
	if ( '' === $json ) {
		return false;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- non-executable JSON cache in plugin uploads.
	return false !== file_put_contents( $path, $json, LOCK_EX );
}

/**
 * Acquire an exclusive, per-user lock guarding scan-job index reads/writes.
 *
 * Prevents a lost-update race when two concurrent requests for the same
 * user (e.g. two open tabs, or a retried request) both read the build
 * index, append to it, and write it back -- the last write would otherwise
 * silently discard the other request's appended posts.
 *
 * @return resource|false Lock handle for tsosi_scan_job_unlock(), or false if unavailable.
 */
function tsosi_scan_job_lock() {
	$dir = tsosi_scan_cache_storage_dir();
	if ( '' === $dir ) {
		return false;
	}
	$path = $dir . '/job-lock-' . tsosi_scan_cache_user_suffix() . '.lock';
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- short-lived lock file guarding per-user scan-job index writes.
	$handle = fopen( $path, 'c' );
	if ( false === $handle ) {
		return false;
	}
	if ( ! flock( $handle, LOCK_EX ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs with fopen() above.
		fclose( $handle );
		return false;
	}
	return $handle;
}

/**
 * Release a lock acquired with tsosi_scan_job_lock().
 *
 * @param resource|false $handle Lock handle.
 * @return void
 */
function tsosi_scan_job_unlock( $handle ) {
	if ( is_resource( $handle ) ) {
		flock( $handle, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs with fopen() in tsosi_scan_job_lock().
		fclose( $handle );
	}
}

/**
 * Remove finished index + in-progress build files for the current user.
 *
 * @return void
 */
function tsosi_scan_delete_user_cache_files() {
	$dir = tsosi_scan_cache_storage_dir();
	if ( '' === $dir ) {
		return;
	}
	$suffix = tsosi_scan_cache_user_suffix();
	$files  = glob( $dir . '/cache-index-' . $suffix . '-*.json' );
	if ( is_array( $files ) ) {
		foreach ( $files as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}
	tsosi_scan_delete_build_index();
	tsosi_scan_job_delete_post_ids();
	tsosi_scan_legacy_results_delete();
	$lock_file = $dir . '/job-lock-' . $suffix . '.lock';
	if ( is_file( $lock_file ) ) {
		wp_delete_file( $lock_file );
	}
}

/**
 * Empty part-based build manifest.
 *
 * @return array{format:string,covers_inline_fields:bool,extras:array<int,array<string,mixed>>,parts:string[]}
 */
function tsosi_scan_build_manifest_empty() {
	return array(
		'format'               => 'parts',
		'covers_inline_fields' => true,
		'extras'               => array(),
		'parts'                => array(),
	);
}

/**
 * Read the in-progress build manifest.
 *
 * A build file written before batches were appended is converted in memory.
 * The file itself is left unchanged until the next successful append.
 *
 * @return array{format:string,covers_inline_fields:bool,extras:array<int,array<string,mixed>>,parts:string[],legacy_posts:array<int,array<string,mixed>>}
 */
function tsosi_scan_read_build_manifest() {
	$manifest                 = tsosi_scan_build_manifest_empty();
	$manifest['legacy_posts'] = array();
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return $manifest;
	}
	$data = tsosi_scan_cache_read_json_file( tsosi_scan_cache_file_path( tsosi_scan_cache_build_filename() ) );
	if ( ! is_array( $data ) ) {
		return $manifest;
	}
	if ( isset( $data['format'] ) && 'parts' === $data['format'] ) {
		$parts = array();
		foreach ( isset( $data['parts'] ) && is_array( $data['parts'] ) ? $data['parts'] : array() as $part ) {
			$part = basename( (string) $part );
			if ( preg_match( '/^cache-part-u\d+-\d+\.json$/', $part ) ) {
				$parts[] = $part;
			}
		}
		$manifest['parts']                = $parts;
		$manifest['extras']               = isset( $data['extras'] ) && is_array( $data['extras'] ) ? $data['extras'] : array();
		$manifest['covers_inline_fields'] = ! empty( $data['covers_inline_fields'] );
		return $manifest;
	}

	// Older build files stored every post in one document. Missing the coverage
	// flag means those posts have no field digests, so the live query must stay.
	$manifest['legacy_posts']         = isset( $data['posts'] ) && is_array( $data['posts'] ) ? $data['posts'] : array();
	$manifest['extras']               = isset( $data['extras'] ) && is_array( $data['extras'] ) ? $data['extras'] : array();
	$manifest['covers_inline_fields'] = array_key_exists( 'covers_inline_fields', $data ) && ! empty( $data['covers_inline_fields'] );
	return $manifest;
}

/**
 * Write the small build manifest (part names, extras, coverage flag).
 *
 * @param array<string,mixed> $manifest Manifest.
 * @return bool
 */
function tsosi_scan_write_build_manifest( $manifest ) {
	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_build_filename() );
	if ( '' === $path ) {
		return false;
	}
	$parts = array();
	foreach ( isset( $manifest['parts'] ) && is_array( $manifest['parts'] ) ? $manifest['parts'] : array() as $part ) {
		$part = basename( (string) $part );
		if ( preg_match( '/^cache-part-u\d+-\d+\.json$/', $part ) ) {
			$parts[] = $part;
		}
	}
	return tsosi_scan_cache_write_json_file(
		$path,
		array(
			'format'               => 'parts',
			'covers_inline_fields' => ! empty( $manifest['covers_inline_fields'] ),
			'extras'               => isset( $manifest['extras'] ) && is_array( $manifest['extras'] ) ? array_values( $manifest['extras'] ) : array(),
			'parts'                => $parts,
		)
	);
}

/**
 * Keep only post sources that can be stored as JSON.
 *
 * A value that still fails after UTF-8 substitution is omitted. The rest of
 * the batch is saved, instead of abandoning the whole index.
 *
 * @param mixed $posts Post sources.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_json_safe_posts( $posts ) {
	$safe = array();
	foreach ( (array) $posts as $post ) {
		if ( ! is_array( $post ) || '' === tsosi_scan_json_encode( $post ) ) {
			continue;
		}
		$safe[] = $post;
	}
	return $safe;
}

/**
 * Spill posts left in an older single-file build into the first part file.
 *
 * @param array<string,mixed> $manifest Manifest with legacy_posts.
 * @return bool False when those posts could not be written.
 */
function tsosi_scan_spill_legacy_build_posts( &$manifest ) {
	$legacy = isset( $manifest['legacy_posts'] ) && is_array( $manifest['legacy_posts'] ) ? $manifest['legacy_posts'] : array();
	unset( $manifest['legacy_posts'] );
	if ( empty( $legacy ) ) {
		return true;
	}
	$kept = tsosi_scan_json_safe_posts( $legacy );
	if ( empty( $kept ) ) {
		return true;
	}
	$name = tsosi_scan_cache_part_filename( count( isset( $manifest['parts'] ) ? $manifest['parts'] : array() ) + 1 );
	$path = tsosi_scan_cache_file_path( $name );
	if ( '' === $path || ! tsosi_scan_cache_write_json_file( $path, $kept ) ) {
		return false;
	}
	$manifest['parts'][] = $name;
	return true;
}

/**
 * Append one batch of posts without rewriting the batches already on disk.
 *
 * @param array<int,array<string,mixed>> $posts  Post sources from this step.
 * @param bool                           $covers Whether this step's meta read covered custom fields.
 * @return bool
 */
function tsosi_scan_append_build_posts( $posts, $covers ) {
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return false;
	}
	$manifest = tsosi_scan_read_build_manifest();
	if ( ! tsosi_scan_spill_legacy_build_posts( $manifest ) ) {
		return false;
	}
	if ( empty( $covers ) ) {
		$manifest['covers_inline_fields'] = false;
	}
	$kept = tsosi_scan_json_safe_posts( $posts );
	if ( ! empty( $kept ) ) {
		$name = tsosi_scan_cache_part_filename( count( $manifest['parts'] ) + 1 );
		$path = tsosi_scan_cache_file_path( $name );
		if ( '' === $path || ! tsosi_scan_cache_write_json_file( $path, $kept ) ) {
			return false;
		}
		$manifest['parts'][] = $name;
	}
	return tsosi_scan_write_build_manifest( $manifest );
}

/**
 * Append needle-independent extra sources to the build manifest.
 *
 * @param array<int,array<string,mixed>> $extras Extra sources.
 * @return bool
 */
function tsosi_scan_append_build_extras( $extras ) {
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return false;
	}
	$manifest = tsosi_scan_read_build_manifest();
	if ( ! tsosi_scan_spill_legacy_build_posts( $manifest ) ) {
		return false;
	}
	foreach ( (array) $extras as $extra ) {
		if ( is_array( $extra ) ) {
			$manifest['extras'][] = $extra;
		}
	}
	return tsosi_scan_write_build_manifest( $manifest );
}

/**
 * Whether custom fields extracted so far are complete enough to skip the live query.
 *
 * @return bool
 */
function tsosi_scan_build_covers_flag() {
	$manifest = tsosi_scan_read_build_manifest();
	return ! empty( $manifest['covers_inline_fields'] );
}

/**
 * Scan load build index.
 *
 * Part files are joined once, when the finished index is saved or matched.
 * A step that only appends does not read them back.
 *
 * @return array{posts:array<int,array<string,mixed>>,extras:array<int,array<string,mixed>>,covers_inline_fields:bool}
 */
function tsosi_scan_load_build_index() {
	$manifest = tsosi_scan_read_build_manifest();
	$posts    = tsosi_scan_json_safe_posts( isset( $manifest['legacy_posts'] ) ? $manifest['legacy_posts'] : array() );
	$parts_ok = true;
	foreach ( $manifest['parts'] as $part ) {
		$rows = tsosi_scan_cache_read_json_file( tsosi_scan_cache_file_path( $part ) );
		if ( ! is_array( $rows ) ) {
			$parts_ok = false;
			continue;
		}
		foreach ( $rows as $row ) {
			if ( is_array( $row ) ) {
				$posts[] = $row;
			}
		}
	}
	return array(
		'posts'                => $posts,
		'extras'               => $manifest['extras'],
		'covers_inline_fields' => $parts_ok && ! empty( $manifest['covers_inline_fields'] ) && empty( $manifest['legacy_posts'] ),
	);
}

/**
 * Start a fresh part-based build file.
 *
 * @param array<string,mixed> $index Ignored except to detect a non-empty snapshot.
 * @return bool
 */
function tsosi_scan_save_build_index( $index ) {
	if ( ! tsosi_scan_content_cache_storage_ready() || ! is_array( $index ) ) {
		return false;
	}
	$posts  = isset( $index['posts'] ) && is_array( $index['posts'] ) ? $index['posts'] : array();
	$extras = isset( $index['extras'] ) && is_array( $index['extras'] ) ? $index['extras'] : array();
	if ( empty( $posts ) && empty( $extras ) ) {
		return tsosi_scan_reset_build_index();
	}
	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_build_filename() );
	return '' !== $path && tsosi_scan_cache_write_json_file( $path, $index );
}

/**
 * Replace the build file with an empty part manifest and drop leftover part files.
 *
 * @return bool
 */
function tsosi_scan_reset_build_index() {
	tsosi_scan_delete_build_index();
	return tsosi_scan_write_build_manifest( tsosi_scan_build_manifest_empty() );
}

/**
 * Scan delete build index.
 *
 * @return void
 */
function tsosi_scan_delete_build_index() {
	$manifest = tsosi_scan_read_build_manifest();
	foreach ( $manifest['parts'] as $part ) {
		$path = tsosi_scan_cache_file_path( $part );
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}
	$dir = tsosi_scan_cache_storage_dir();
	if ( '' !== $dir ) {
		$files = glob( $dir . '/cache-part-' . tsosi_scan_cache_user_suffix() . '-*.json' );
		if ( is_array( $files ) ) {
			foreach ( $files as $file ) {
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}
	}
	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_build_filename() );
	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Remember a job's post IDs in uploads and keep only the count in the transient.
 *
 * When uploads are not writable the IDs stay on the job, which is the previous behaviour.
 *
 * @param array<string,mixed> $job      Job state, updated by reference.
 * @param int[]               $post_ids Post IDs.
 * @return void
 */
function tsosi_scan_job_remember_post_ids( &$job, $post_ids ) {
	$post_ids          = array_values( array_map( 'absint', (array) $post_ids ) );
	$job['post_count'] = count( $post_ids );
	$path              = tsosi_scan_cache_file_path( tsosi_scan_cache_ids_filename() );
	if ( '' !== $path && tsosi_scan_cache_write_json_file( $path, $post_ids ) ) {
		$job['post_ids_file'] = tsosi_scan_cache_ids_filename();
		unset( $job['post_ids'] );
		return;
	}
	$job['post_ids'] = $post_ids;
}

/**
 * Post IDs for a scan or index job.
 *
 * An in-progress job from before this split still carries the list inline.
 *
 * @param array<string,mixed> $job Job state.
 * @return int[]
 */
function tsosi_scan_job_post_ids( $job ) {
	if ( isset( $job['post_ids'] ) && is_array( $job['post_ids'] ) ) {
		return array_values( array_map( 'absint', $job['post_ids'] ) );
	}
	if ( empty( $job['post_ids_file'] ) ) {
		return array();
	}
	$data = tsosi_scan_cache_read_json_file( tsosi_scan_cache_file_path( (string) $job['post_ids_file'] ) );
	if ( ! is_array( $data ) ) {
		return array();
	}
	return array_values( array_map( 'absint', $data ) );
}

/**
 * How many posts a job covers, without reading the ID file when the count is stored.
 *
 * @param array<string,mixed> $job Job state.
 * @return int
 */
function tsosi_scan_job_post_count( $job ) {
	if ( isset( $job['post_count'] ) ) {
		return max( 0, (int) $job['post_count'] );
	}
	if ( isset( $job['post_ids'] ) && is_array( $job['post_ids'] ) ) {
		return count( $job['post_ids'] );
	}
	return count( tsosi_scan_job_post_ids( $job ) );
}

/**
 * Delete the current user's job ID list.
 *
 * @return void
 */
function tsosi_scan_job_delete_post_ids() {
	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_ids_filename() );
	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Results accumulated by the legacy scanner.
 *
 * @param array<string,mixed> $job Job state.
 * @return array<mixed>
 */
function tsosi_scan_legacy_results_load( $job ) {
	if ( ! empty( $job['legacy_results_file'] ) ) {
		$data = tsosi_scan_cache_read_json_file( tsosi_scan_cache_file_path( (string) $job['legacy_results_file'] ) );
		if ( is_array( $data ) ) {
			return $data;
		}
	}
	return isset( $job['results'] ) && is_array( $job['results'] ) ? $job['results'] : array();
}

/**
 * Store legacy results in uploads. The job keeps them only when the file cannot be written.
 *
 * @param array<string,mixed>            $job     Job state, updated by reference.
 * @param array<int,array<string,mixed>> $results Results so far.
 * @return void
 */
function tsosi_scan_legacy_results_store( &$job, $results ) {
	$results = is_array( $results ) ? $results : array();
	$path    = tsosi_scan_cache_file_path( tsosi_scan_cache_legacy_filename() );
	if ( '' !== $path && tsosi_scan_cache_write_json_file( $path, $results ) ) {
		unset( $job['results'] );
		$job['legacy_results_file'] = tsosi_scan_cache_legacy_filename();
		$job['result_count']        = count( $results );
		return;
	}
	$job['results'] = $results;
}

/**
 * Delete the current user's legacy result file.
 *
 * @return void
 */
function tsosi_scan_legacy_results_delete() {
	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_legacy_filename() );
	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Content cache register hooks.
 *
 * @return void
 */
function tsosi_content_cache_register_hooks() {
	add_action( 'activated_plugin', 'tsosi_flush_content_cache' );
	add_action( 'deactivated_plugin', 'tsosi_flush_content_cache' );
}
add_action( 'init', 'tsosi_content_cache_register_hooks' );

/**
 * The site index also holds widget, menu and theme-mod blobs, which the content
 * fingerprint (post count + latest post modification) cannot see. Drop the cache when they
 * change so scans and the orphan finder never report shortcodes/blocks that were removed.
 *
 * @param string $option Option name.
 * @return void
 */
function tsosi_content_cache_maybe_flush_for_option( $option ) {
	$option = (string) $option;
	if ( 'sidebars_widgets' !== $option && 0 !== strpos( $option, 'widget_' ) && 0 !== strpos( $option, 'theme_mods_' ) ) {
		return;
	}
	tsosi_content_cache_flush_once();
}

/**
 * Flush all cached site indexes once per request.
 *
 * @return void
 */
function tsosi_content_cache_flush_once() {
	static $done = false;
	if ( $done ) {
		return;
	}
	$done = true;
	tsosi_flush_all_content_caches();
}
add_action( 'updated_option', 'tsosi_content_cache_maybe_flush_for_option' );
add_action( 'added_option', 'tsosi_content_cache_maybe_flush_for_option' );
add_action( 'deleted_option', 'tsosi_content_cache_maybe_flush_for_option' );
add_action( 'wp_update_nav_menu', 'tsosi_content_cache_flush_once' );
add_action( 'wp_update_nav_menu_item', 'tsosi_content_cache_flush_once' );
add_action( 'wp_delete_nav_menu', 'tsosi_content_cache_flush_once' );
add_action( 'switch_theme', 'tsosi_content_cache_flush_once' );

/**
 * Drop the site index when a scannable post, or its meta, changes.
 *
 * A post_modified change already moves the fingerprint. Meta-only writes do not, so the
 * index would keep stale custom-field digests. Editor lock keys are ignored:
 * they change on every edit screen and never affect a scan.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object when the hook provides it.
 * @return void
 */
function tsosi_content_cache_flush_for_post( $post_id, $post = null ) {
	$post_id = absint( $post_id );
	if ( $post instanceof WP_Post ) {
		$type = (string) $post->post_type;
	} else {
		$type = $post_id > 0 ? (string) get_post_type( $post_id ) : '';
	}
	if ( '' === $type || ! in_array( $type, tsosi_get_scannable_post_types(), true ) ) {
		return;
	}
	tsosi_content_cache_flush_once();
}

/**
 * Drop the site index and the cached post-ID list after a post is saved or deleted.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object when the hook provides it.
 * @return void
 */
function tsosi_content_cache_flush_post_and_list( $post_id, $post = null ) {
	if ( function_exists( 'tsosi_scan_forget_post_list_cache' ) ) {
		tsosi_scan_forget_post_list_cache();
	}
	tsosi_content_cache_flush_for_post( $post_id, $post );
}

/**
 * Flush the site index after a post meta change that can alter a scan.
 *
 * @param int    $meta_id    Meta row ID.
 * @param int    $object_id  Post ID.
 * @param string $meta_key   Meta key.
 * @param mixed  $meta_value Meta value.
 * @return void
 */
function tsosi_content_cache_flush_for_post_meta( $meta_id, $object_id, $meta_key, $meta_value = null ) {
	unset( $meta_id, $meta_value );
	$meta_key = (string) $meta_key;
	if ( '_edit_lock' === $meta_key || '_edit_last' === $meta_key ) {
		return;
	}
	tsosi_content_cache_flush_for_post( $object_id );
}
add_action( 'save_post', 'tsosi_content_cache_flush_post_and_list', 10, 2 );
add_action( 'deleted_post', 'tsosi_content_cache_flush_post_and_list', 10, 2 );
add_action( 'transition_post_status', 'tsosi_content_cache_flush_for_status', 10, 3 );
add_action( 'added_post_meta', 'tsosi_content_cache_flush_for_post_meta', 10, 3 );
add_action( 'updated_post_meta', 'tsosi_content_cache_flush_for_post_meta', 10, 4 );
add_action( 'deleted_post_meta', 'tsosi_content_cache_flush_for_post_meta', 10, 4 );

/**
 * Locate the cached site index for a fingerprint WITHOUT reading or decoding it.
 *
 * The index file can be several MB; the admin screen only needs to know whether a valid
 * one exists, so this only checks the file (tsosi_scan_get_content_cache() decodes it).
 *
 * @param string $fingerprint Expected fingerprint.
 * @return array{path:string,built_at:int}|null
 */
function tsosi_scan_locate_content_cache( $fingerprint ) {
	$fingerprint = (string) $fingerprint;
	$meta        = get_transient( tsosi_content_cache_transient_key() );

	if ( is_array( $meta ) && ! empty( $meta['fingerprint'] ) && (string) $meta['fingerprint'] === $fingerprint && ! empty( $meta['file'] ) ) {
		$path = tsosi_scan_cache_file_path( (string) $meta['file'] );
		if ( '' !== $path && is_readable( $path ) && filesize( $path ) > 0 ) {
			return array(
				'path'     => $path,
				'built_at' => isset( $meta['built_at'] ) ? absint( $meta['built_at'] ) : 0,
			);
		}
	}

	$path = tsosi_scan_cache_file_path( tsosi_scan_cache_index_filename( $fingerprint ) );
	if ( '' !== $path && is_readable( $path ) && filesize( $path ) > 0 ) {
		return array(
			'path'     => $path,
			'built_at' => (int) filemtime( $path ),
		);
	}

	return null;
}

/**
 * Elapsed time in words ("5 minutes"), in the language chosen in the plugin.
 *
 * WordPress' human_time_diff() always follows the site language, which mixed languages
 * inside the plugin screen when the plugin language differs from the site's.
 *
 * @param int $from Earlier timestamp.
 * @param int $to   Later timestamp.
 * @return string
 */
function tsosi_human_time_diff( $from, $to ) {
	$diff = abs( (int) $to - (int) $from );

	if ( $diff < HOUR_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / MINUTE_IN_SECONDS ) );
		/* translators: %d: number of minutes */
		return sprintf( _n( '%d minute', '%d minutes', $n, 'tso-stack-inspector' ), $n );
	}
	if ( $diff < DAY_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / HOUR_IN_SECONDS ) );
		/* translators: %d: number of hours */
		return sprintf( _n( '%d hour', '%d hours', $n, 'tso-stack-inspector' ), $n );
	}
	if ( $diff < WEEK_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / DAY_IN_SECONDS ) );
		/* translators: %d: number of days */
		return sprintf( _n( '%d day', '%d days', $n, 'tso-stack-inspector' ), $n );
	}
	if ( $diff < MONTH_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / WEEK_IN_SECONDS ) );
		/* translators: %d: number of weeks */
		return sprintf( _n( '%d week', '%d weeks', $n, 'tso-stack-inspector' ), $n );
	}
	if ( $diff < YEAR_IN_SECONDS ) {
		$n = max( 1, (int) round( $diff / MONTH_IN_SECONDS ) );
		/* translators: %d: number of months */
		return sprintf( _n( '%d month', '%d months', $n, 'tso-stack-inspector' ), $n );
	}
	$n = max( 1, (int) round( $diff / YEAR_IN_SECONDS ) );
	/* translators: %d: number of years */
	return sprintf( _n( '%d year', '%d years', $n, 'tso-stack-inspector' ), $n );
}

/**
 * Cache status for admin UI.
 *
 * @return array{ready:bool,built_at:int,age_text:string,fingerprint?:string}
 */
function tsosi_scan_get_cache_status() {
	$settings = tsosi_get_scan_settings();
	$post_ids = tsosi_scan_collect_post_ids( $settings );
	$extras   = tsosi_scan_collect_extra_targets( $settings );
	$fp       = tsosi_scan_content_fingerprint( $settings, $post_ids, $extras );
	$found    = tsosi_scan_locate_content_cache( $fp );

	if ( null === $found ) {
		return array(
			'ready'    => false,
			'built_at' => 0,
			'age_text' => '',
		);
	}

	$built_at = $found['built_at'];

	return array(
		'ready'       => true,
		'built_at'    => $built_at,
		'fingerprint' => $fp,
		'age_text'    => $built_at > 0 ? tsosi_human_time_diff( $built_at, time() ) : '',
	);
}

/**
 * Scan rebuild content cache.
 *
 * @return void
 */
function tsosi_scan_rebuild_content_cache() {
	tsosi_flush_all_content_caches();
}

/**
 * Flush the site index when a post moves between statuses.
 *
 * A normal edit is already covered by save_post. This also drops the cached ID list when the
 * status change itself is what adds or removes the post from the scan.
 *
 * @param string  $new_status New status.
 * @param string  $old_status Old status.
 * @param WP_Post $post       Post object.
 * @return void
 */
function tsosi_content_cache_flush_for_status( $new_status, $old_status, $post ) {
	if ( $new_status === $old_status || ! $post instanceof WP_Post ) {
		return;
	}
	tsosi_content_cache_flush_post_and_list( $post->ID, $post );
}

/**
 * Latest modified timestamp for scannable posts (cache invalidation signal).
 *
 * @return string
 */
function tsosi_scan_get_max_post_modified_gmt() {
	// Memoize per request: this is called once from tsosi_admin_get_js_config() and once
	// from tsosi_admin_render_cache_bar() on the same admin page load (and again from any
	// scan/cache-status check in between), and content can't change mid-request, so the
	// second+ call would otherwise repeat the same query for nothing. A short transient
	// covers the next page load; saving a post bumps the generation and misses it.
	static $cached     = null;
	static $cached_gen = '';

	$gen = function_exists( 'tsosi_scan_post_list_cache_generation' ) ? tsosi_scan_post_list_cache_generation() : '';
	if ( null !== $cached && $cached_gen === $gen ) {
		return $cached;
	}

	global $wpdb;

	$types = array();
	foreach ( tsosi_get_scannable_post_types() as $post_type ) {
		$post_type = sanitize_key( (string) $post_type );
		if ( '' !== $post_type ) {
			$types[] = $post_type;
		}
	}
	$types = array_values( array_unique( $types ) );
	sort( $types );

	$cache_key = 'tso_stack_inspector_maxmod_' . md5( $gen . '|' . get_current_blog_id() . '|' . implode( ',', $types ) );
	$stored    = wp_cache_get( $cache_key, defined( 'TSOSI_CACHE_GROUP' ) ? TSOSI_CACHE_GROUP : 'tsosi-stack-inspector' );
	if ( ! is_string( $stored ) ) {
		$stored = get_transient( $cache_key );
	}
	if ( is_string( $stored ) ) {
		$cached     = $stored;
		$cached_gen = $gen;
		return $cached;
	}

	if ( empty( $types ) ) {
		$cached     = '';
		$cached_gen = $gen;
		return $cached;
	}

	// One combined query instead of one MAX() query per post type -- same result
	// (still the overall max across all scannable types), far fewer round-trips.
	$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- cache-invalidation fingerprint, memoized above.
	$max = $wpdb->get_var(
		$wpdb->prepare(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is a fixed "%s, %s, ..." string sized from count( $types ) above, never from request input; the %s tokens it contains are filled by the $types argument below (verified: $types comes from tsosi_get_scannable_post_types() + sanitize_key(), not $_GET/$_POST). Known WPCS limitation with dynamic IN() placeholder counts -- see WordPress-Coding-Standards issues #1697/#1859.
			"SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type IN ({$placeholders})",
			$types
		)
	);

	$cached     = is_string( $max ) ? $max : '';
	$cached_gen = $gen;
	$group      = defined( 'TSOSI_CACHE_GROUP' ) ? TSOSI_CACHE_GROUP : 'tsosi-stack-inspector';
	$ttl        = defined( 'TSOSI_LIST_CACHE_TTL' ) ? (int) TSOSI_LIST_CACHE_TTL : 5 * MINUTE_IN_SECONDS;
	set_transient( $cache_key, $cached, $ttl );
	wp_cache_set( $cache_key, $cached, $group, $ttl );
	return $cached;
}

/**
 * Fingerprint for scan settings + site content scope.
 *
 * @param array<string,mixed>            $settings Scan settings.
 * @param int[]                          $post_ids Post IDs in scope.
 * @param array<int,array<string,mixed>> $extras Extra targets.
 * @return string
 */
function tsosi_scan_content_fingerprint( $settings, $post_ids, $extras ) {
	$payload = array(
		'v'            => 4, // 4: each post also stores custom-field and excerpt digests.
		'blog_id'      => get_current_blog_id(),
		'settings'     => tsosi_scan_content_settings( $settings ),
		'post_count'   => count( $post_ids ),
		'extra_count'  => count( $extras ),
		'max_modified' => tsosi_scan_get_max_post_modified_gmt(),
	);

	$json = wp_json_encode( $payload );
	return md5( is_string( $json ) ? $json : maybe_serialize( $payload ) );
}

/**
 * Scan get content cache.
 *
 * @param string $fingerprint Expected fingerprint.
 * @return array<string,mixed>|null
 */
function tsosi_scan_get_content_cache( $fingerprint ) {
	$fingerprint = (string) $fingerprint;
	$meta        = get_transient( tsosi_content_cache_transient_key() );

	if ( is_array( $meta ) && ! empty( $meta['fingerprint'] ) && (string) $meta['fingerprint'] === $fingerprint ) {
		if ( ! empty( $meta['index'] ) && empty( $meta['file'] ) ) {
			delete_transient( tsosi_content_cache_transient_key() );
		} elseif ( ! empty( $meta['file'] ) ) {
			$path  = tsosi_scan_cache_file_path( (string) $meta['file'] );
			$index = tsosi_scan_cache_read_json_file( $path );
			if ( is_array( $index ) ) {
				return array(
					'fingerprint' => $fingerprint,
					'index'       => $index,
				);
			}
		}
	}

	$filename = tsosi_scan_cache_index_filename( $fingerprint );
	$path     = tsosi_scan_cache_file_path( $filename );
	$index    = tsosi_scan_cache_read_json_file( $path );
	if ( ! is_array( $index ) ) {
		return null;
	}

	$built_at = is_readable( $path ) ? (int) filemtime( $path ) : time();
	set_transient(
		tsosi_content_cache_transient_key(),
		array(
			'fingerprint' => $fingerprint,
			'file'        => $filename,
			'built_at'    => $built_at > 0 ? $built_at : time(),
		),
		TSOSI_CONTENT_CACHE_TTL
	);

	return array(
		'fingerprint' => $fingerprint,
		'index'       => $index,
	);
}

/**
 * Return a valid site index when already cached. Does not block on a full rebuild.
 *
 * @param array<string,mixed>|null $settings Optional scan settings.
 * @return array{posts:array<int,array<string,mixed>>,extras:array<int,array<string,mixed>>}|null
 */
function tsosi_scan_ensure_content_index( $settings = null ) {
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return null;
	}

	if ( ! is_array( $settings ) ) {
		$settings = tsosi_get_scan_settings();
	}

	$post_ids    = tsosi_scan_collect_post_ids( $settings );
	$extras      = tsosi_scan_collect_extra_targets( $settings );
	$fingerprint = tsosi_scan_content_fingerprint( $settings, $post_ids, $extras );
	$cache       = tsosi_scan_get_content_cache( $fingerprint );

	if ( is_array( $cache ) && ! empty( $cache['index'] ) && is_array( $cache['index'] ) ) {
		return $cache['index'];
	}

	return null;
}

/**
 * Per-user transient key for batched index builds.
 *
 * @return string
 */
function tsosi_index_job_transient_key() {
	$user_id = get_current_user_id();
	if ( $user_id <= 0 ) {
		return TSOSI_TRANSIENT_INDEX_JOB_PREFIX . '0';
	}
	return TSOSI_TRANSIENT_INDEX_JOB_PREFIX . $user_id;
}

/**
 * Index job cancel.
 *
 * @return void
 */
function tsosi_index_job_cancel() {
	$job = get_transient( tsosi_index_job_transient_key() );
	delete_transient( tsosi_index_job_transient_key() );
	// The ID file is shared with a scan. Delete it only when this index job owned it.
	if ( is_array( $job ) ) {
		tsosi_scan_job_delete_post_ids();
	}
}

/**
 * WP_Error when the site index has not been built yet (AJAX should start a batched build).
 *
 * @return WP_Error
 */
function tsosi_scan_need_index_error() {
	return new WP_Error(
		'tsosi_need_index',
		__( 'Site index is not ready yet. Building it in the background…', 'tso-stack-inspector' )
	);
}

/**
 * WP_Error when uploads storage cannot hold the index.
 *
 * @return WP_Error
 */
function tsosi_scan_index_unavailable_error() {
	return new WP_Error(
		'tsosi_index_unavailable',
		__( 'Could not build the site index. Check that wp-content/uploads is writable for this plugin.', 'tso-stack-inspector' )
	);
}

/**
 * Start a batched site-index build (does not match needles).
 *
 * @param bool $force Rebuild even if a matching cache exists.
 * @return array<string,mixed>|WP_Error
 */
function tsosi_index_job_start( $force = false ) {
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return tsosi_scan_index_unavailable_error();
	}

	$scan_job = get_transient( tsosi_scan_job_transient_key() );
	if ( is_array( $scan_job ) ) {
		return new WP_Error(
			'tsosi_busy',
			__( 'A scan is already running. Wait for it to finish or cancel it first.', 'tso-stack-inspector' )
		);
	}

	$settings    = tsosi_get_scan_settings();
	$post_ids    = tsosi_scan_collect_post_ids( $settings );
	$extras      = tsosi_scan_collect_extra_targets( $settings );
	$fingerprint = tsosi_scan_content_fingerprint( $settings, $post_ids, $extras );

	if ( ! $force ) {
		$cache = tsosi_scan_get_content_cache( $fingerprint );
		if ( is_array( $cache ) && ! empty( $cache['index'] ) ) {
			return array(
				'done'        => true,
				'ready'       => true,
				'cached'      => true,
				'progress'    => 100,
				'total_steps' => count( $post_ids ) + count( $extras ),
				'total_posts' => count( $post_ids ),
			);
		}
	}

	tsosi_index_job_cancel();
	tsosi_scan_delete_build_index();
	tsosi_scan_save_build_index(
		array(
			'posts'  => array(),
			'extras' => array(),
		)
	);

	$job = array(
		'token'       => wp_generate_password( 12, false, false ),
		'post_offset' => 0,
		'extras'      => $extras,
		'extra_index' => 0,
		'fingerprint' => $fingerprint,
		'started_at'  => time(),
	);
	tsosi_scan_job_remember_post_ids( $job, $post_ids );
	set_transient( tsosi_index_job_transient_key(), $job, HOUR_IN_SECONDS );

	$total = count( $post_ids ) + count( $extras );
	if ( 0 === $total ) {
		tsosi_scan_save_content_cache(
			$fingerprint,
			array(
				'posts'  => array(),
				'extras' => array(),
			)
		);
		tsosi_scan_delete_build_index();
		tsosi_index_job_cancel();
		return array(
			'done'        => true,
			'ready'       => true,
			'cached'      => false,
			'progress'    => 100,
			'total_steps' => 0,
			'total_posts' => 0,
		);
	}

	return array(
		'done'        => false,
		'ready'       => false,
		'cached'      => false,
		'progress'    => 0,
		'total_steps' => $total,
		'total_posts' => count( $post_ids ),
	);
}

/**
 * Process one batch of the site-index job.
 *
 * @return array<string,mixed>|WP_Error
 */
function tsosi_index_job_step() {
	// Same per-user lock as a scan step: two tabs must not each read the build
	// and write a manifest that drops the other's batch.
	$lock = tsosi_scan_job_lock();
	try {
		return tsosi_index_job_step_run();
	} finally {
		tsosi_scan_job_unlock( $lock );
	}
}

/**
 * Process one batch of the site-index job while the job lock is held.
 *
 * @return array<string,mixed>|WP_Error
 */
function tsosi_index_job_step_run() {
	$job = get_transient( tsosi_index_job_transient_key() );
	if ( ! is_array( $job ) ) {
		$status = tsosi_scan_get_cache_status();
		if ( ! empty( $status['ready'] ) ) {
			return array(
				'done'     => true,
				'ready'    => true,
				'progress' => 100,
			);
		}
		return new WP_Error(
			'tsosi_no_index_job',
			__( 'No index build in progress.', 'tso-stack-inspector' )
		);
	}

	$post_ids    = tsosi_scan_job_post_ids( $job );
	$offset      = isset( $job['post_offset'] ) ? (int) $job['post_offset'] : 0;
	$extras      = isset( $job['extras'] ) && is_array( $job['extras'] ) ? $job['extras'] : array();
	$extra_index = isset( $job['extra_index'] ) ? (int) $job['extra_index'] : 0;
	$batch       = array(
		'posts'                => array(),
		'extras'               => array(),
		'covers_inline_fields' => tsosi_scan_build_covers_flag(),
	);

	$offset = tsosi_scan_extract_post_batch( $post_ids, $offset, $batch );

	if ( $offset !== (int) $job['post_offset'] && ! tsosi_scan_append_build_posts( $batch['posts'], ! empty( $batch['covers_inline_fields'] ) ) ) {
		tsosi_index_job_cancel();
		tsosi_scan_delete_build_index();
		return tsosi_scan_index_unavailable_error();
	}

	$fresh = get_transient( tsosi_index_job_transient_key() );
	if ( ! is_array( $fresh ) || (string) ( $fresh['token'] ?? '' ) !== (string) ( $job['token'] ?? '' ) ) {
		return array(
			'done'     => false,
			'aborted'  => true,
			'progress' => 0,
		);
	}

	$job['post_offset'] = $offset;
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
				tsosi_index_job_cancel();
				tsosi_scan_delete_build_index();
				return tsosi_scan_index_unavailable_error();
			}
			++$extra_index;
		}
		$job['extra_index'] = $extra_index;
	}

	$total_steps = count( $post_ids ) + count( $extras );
	$current     = min( $offset, count( $post_ids ) ) + min( $extra_index, count( $extras ) );
	$complete    = $done_posts && $extra_index >= count( $extras );

	$still = get_transient( tsosi_index_job_transient_key() );
	if ( ! is_array( $still ) || (string) ( $still['token'] ?? '' ) !== (string) ( $job['token'] ?? '' ) ) {
		return array(
			'done'     => false,
			'aborted'  => true,
			'progress' => 0,
		);
	}

	if ( $complete ) {
		$index       = tsosi_scan_load_build_index();
		$fingerprint = isset( $job['fingerprint'] ) ? (string) $job['fingerprint'] : '';
		if ( '' !== $fingerprint ) {
			tsosi_scan_save_content_cache( $fingerprint, $index );
		}
		tsosi_scan_delete_build_index();
		tsosi_index_job_cancel();
		return array(
			'done'            => true,
			'ready'           => true,
			'progress'        => 100,
			'processed_steps' => $total_steps,
			'total_steps'     => $total_steps,
			'total_posts'     => count( $post_ids ),
		);
	}

	set_transient( tsosi_index_job_transient_key(), $job, HOUR_IN_SECONDS );

	return array(
		'done'            => false,
		'ready'           => false,
		'progress'        => $total_steps > 0 ? min( 100, (int) round( ( $current / $total_steps ) * 100 ) ) : 100,
		'processed_steps' => $current,
		'total_steps'     => $total_steps,
		'total_posts'     => count( $post_ids ),
	);
}

/**
 * Scan save content cache.
 *
 * @param string              $fingerprint Fingerprint.
 * @param array<string,mixed> $index       Cached index payload.
 * @return void
 */
function tsosi_scan_save_content_cache( $fingerprint, $index ) {
	if ( ! is_array( $index ) || ! tsosi_scan_content_cache_storage_ready() ) {
		return;
	}

	$filename = tsosi_scan_cache_index_filename( $fingerprint );
	$path     = tsosi_scan_cache_file_path( $filename );
	if ( '' === $path || ! tsosi_scan_cache_write_json_file( $path, $index ) ) {
		return;
	}

	tsosi_scan_delete_build_index();

	// A new fingerprint means the previous index of this user is obsolete; without this every
	// content edit left another multi-MB cache-index file behind in uploads.
	$stale = glob( tsosi_scan_cache_storage_dir() . '/cache-index-' . tsosi_scan_cache_user_suffix() . '-*.json' );
	if ( is_array( $stale ) ) {
		foreach ( $stale as $old_file ) {
			if ( basename( $old_file ) !== $filename && is_file( $old_file ) ) {
				wp_delete_file( $old_file );
			}
		}
	}

	set_transient(
		tsosi_content_cache_transient_key(),
		array(
			'fingerprint' => (string) $fingerprint,
			'file'        => $filename,
			'built_at'    => time(),
		),
		TSOSI_CONTENT_CACHE_TTL
	);
}

/**
 * Warm post objects, then the meta this scan actually reads.
 *
 * Meta values are not bulk-loaded. tsosi_scan_prime_post_meta_light() reads keys
 * for the chunk and values only for builder keys and for custom fields that can
 * hold a shortcode or block.
 *
 * @param int[] $post_ids Post IDs.
 * @return bool False when meta could not be read and the index must not skip the live query.
 */
function tsosi_scan_prime_post_caches( $post_ids ) {
	$post_ids = array_values( array_filter( array_map( 'absint', (array) $post_ids ) ) );
	if ( empty( $post_ids ) ) {
		return true;
	}
	if ( function_exists( '_prime_post_caches' ) ) {
		_prime_post_caches( $post_ids, false, false );
	} else {
		get_posts(
			array(
				'post__in'               => $post_ids,
				'post_type'              => 'any',
				'post_status'            => 'any',
				'posts_per_page'         => count( $post_ids ),
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	}
	return tsosi_scan_prime_post_meta_light( $post_ids );
}

/**
 * Extract as many posts as fit in a time budget (bounded by TSOSI_SCAN_BATCH_MAX) from
 * $offset onwards and append them to $index.
 *
 * The caller writes only this batch to disk. The batches already stored are not
 * read or rewritten on this step.
 *
 * @param int[]               $post_ids Ordered post IDs of the job.
 * @param int                 $offset   First unprocessed position.
 * @param array<string,mixed> $index    Build index (posts are appended, by reference).
 * @return int New offset.
 */
function tsosi_scan_extract_post_batch( $post_ids, $offset, &$index ) {
	$offset = max( 0, (int) $offset );
	$slice  = array_slice( $post_ids, $offset, TSOSI_SCAN_BATCH_MAX );
	if ( empty( $slice ) ) {
		return $offset;
	}
	if ( ! isset( $index['covers_inline_fields'] ) ) {
		$index['covers_inline_fields'] = true;
	}

	$start = microtime( true );
	foreach ( array_chunk( $slice, max( 1, (int) TSOSI_SCAN_BATCH_SIZE ) ) as $chunk ) {
		if ( ! tsosi_scan_prime_post_caches( $chunk ) ) {
			$index['covers_inline_fields'] = false;
		}
		foreach ( $chunk as $post_id ) {
			$source = tsosi_scan_extract_post_source( (int) $post_id );
			if ( is_array( $source ) ) {
				$index['posts'][] = $source;
			}
			++$offset;
		}
		if ( ( microtime( true ) - $start ) >= TSOSI_SCAN_STEP_TIME_BUDGET ) {
			break;
		}
	}

	return $offset;
}

/**
 * Reduce a text to the fragments the matchers actually look at: every "[tag" (plus the one
 * character that follows it, which the orphan finder needs) and every "<!-- wp:name" block
 * comment, de-duplicated. Running the scan / orphan regexes over this digest gives the same
 * tags and blocks as running them over the original text, at a fraction of the size.
 *
 * @param mixed $text Post content or builder meta value.
 * @return string Newline-separated fragments ('' when there is nothing to match).
 */
function tsosi_scan_digest_text( $text ) {
	if ( ! is_string( $text ) || '' === $text ) {
		return '';
	}

	// Builder meta is JSON: "<!-- wp:acme\/hero" must be read as "wp:acme/hero".
	$text  = tsosi_scan_unescape_json_slashes( $text );
	$parts = array();
	if ( preg_match_all( '/\[[a-z0-9_-]+(?=([\s\S]?))/i', $text, $shortcodes ) ) {
		foreach ( $shortcodes[0] as $i => $open ) {
			// "." marks "end of text right after the tag" (not a valid tag/terminator character),
			// so the joining newline can never make a tag at the very end look terminated.
			$parts[ $open . ( '' === $shortcodes[1][ $i ] ? '.' : $shortcodes[1][ $i ] ) ] = true;
		}
	}
	if ( preg_match_all( '/<!--\s*wp:[a-z0-9_\/-]*/i', $text, $blocks ) ) {
		foreach ( $blocks[0] as $comment ) {
			$parts[ $comment ] = true;
		}
	}

	return implode( "\n", array_keys( $parts ) );
}

/**
 * Extract searchable data from one post (no needle matching).
 *
 * @param int $post_id Post ID.
 * @return array<string,mixed>|null
 */
function tsosi_scan_extract_post_source( $post_id ) {
	$post_id = absint( $post_id );
	$post    = get_post( $post_id );
	if ( ! $post instanceof WP_Post ) {
		return null;
	}

	// Only the shortcode/block markers are ever matched later (scan, audit, orphans), so store
	// those instead of the full text: page-builder meta alone can be hundreds of KB per post.
	$builder_blobs = array();
	foreach ( tsosi_scan_collect_builder_blobs( $post_id ) as $blob ) {
		$digest = tsosi_scan_digest_text( $blob );
		if ( '' !== $digest ) {
			$builder_blobs[] = $digest;
		}
	}

	$custom_keys = tsosi_scan_post_meta_is_primed( $post_id )
		? tsosi_scan_post_custom_keys( $post_id )
		: get_post_custom_keys( $post_id );
	$meta_keys   = array();
	if ( is_array( $custom_keys ) ) {
		foreach ( $custom_keys as $meta_key ) {
			$clean = sanitize_key( (string) $meta_key );
			if ( '' !== $clean ) {
				$meta_keys[] = $clean;
			}
		}
	}

	$field_blobs = array();
	if ( tsosi_scan_post_meta_is_primed( $post_id ) ) {
		$store       = &tsosi_scan_meta_prime_store();
		$field_blobs = isset( $store['fields'][ $post_id ] ) && is_array( $store['fields'][ $post_id ] )
			? $store['fields'][ $post_id ]
			: array();
	}

	return array(
		'kind'          => 'post',
		'post_id'       => $post_id,
		'content'       => tsosi_scan_digest_text( (string) $post->post_content ),
		'excerpt'       => tsosi_scan_digest_text( (string) $post->post_excerpt ),
		'meta_keys'     => array_values( array_unique( $meta_keys ) ),
		'builder_blobs' => $builder_blobs,
		'field_blobs'   => $field_blobs,
	);
}

/**
 * Match cached post source against needles.
 *
 * @param array<string,mixed> $source  Cached post source.
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_post_source( $source, $needles ) {
	if ( empty( $source['post_id'] ) ) {
		return array();
	}

	// Most posts do not match: run the (pure string) matching without a post object first
	// and only load the WP_Post -- used for title/edit link -- when something matched.
	// Loading it up front cost one get_post() per indexed post on every scan/audit run.
	if ( empty( tsosi_scan_match_post_source_with( $source, $needles, null ) ) ) {
		return array();
	}

	$post = get_post( (int) $source['post_id'] );
	if ( ! $post instanceof WP_Post ) {
		return array();
	}

	return tsosi_scan_match_post_source_with( $source, $needles, $post );
}

/**
 * Match one cached post source against needles.
 *
 * @param array<string,mixed> $source  Cached post source.
 * @param array<string,mixed> $needles Needles.
 * @param WP_Post|null        $post    Post used for result labels (null: matching only).
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_post_source_with( $source, $needles, $post ) {
	$tags   = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	$found  = array();

	$content = isset( $source['content'] ) ? (string) $source['content'] : '';
	$found   = array_merge( $found, tsosi_scan_content_for_shortcodes( $content, $tags, $post ) );
	$found   = array_merge( $found, tsosi_scan_content_for_blocks( $content, $blocks, $post ) );

	$meta_keys = isset( $source['meta_keys'] ) && is_array( $source['meta_keys'] ) ? $source['meta_keys'] : array();
	$found     = array_merge( $found, tsosi_scan_match_meta_keys_list( $meta_keys, $needles, $post ) );

	$builder_blobs = isset( $source['builder_blobs'] ) && is_array( $source['builder_blobs'] ) ? $source['builder_blobs'] : array();
	foreach ( $builder_blobs as $blob ) {
		if ( ! is_string( $blob ) || '' === $blob ) {
			continue;
		}
		$found = array_merge( $found, tsosi_scan_content_for_shortcodes( $blob, $tags, $post ) );
		$found = array_merge( $found, tsosi_scan_content_for_blocks( $blob, $blocks, $post ) );
	}

	$field_blobs = isset( $source['field_blobs'] ) && is_array( $source['field_blobs'] ) ? $source['field_blobs'] : array();
	foreach ( $field_blobs as $field ) {
		if ( ! is_array( $field ) ) {
			continue;
		}
		$digest   = isset( $field['digest'] ) ? (string) $field['digest'] : '';
		$meta_key = isset( $field['key'] ) ? sanitize_key( (string) $field['key'] ) : '';
		if ( '' === $digest || '' === $meta_key ) {
			continue;
		}
		if ( tsosi_is_builder_meta_key( $meta_key ) || in_array( $meta_key, array( '_edit_lock', '_edit_last' ), true ) ) {
			continue;
		}
		$ctx = __( 'Custom field', 'tso-stack-inspector' ) . ': ' . $meta_key;
		foreach ( tsosi_scan_blob_for_shortcodes( $digest, $tags ) as $tag ) {
			$found[] = tsosi_scan_make_result( $post, 'shortcode', $tag, $ctx );
		}
		foreach ( tsosi_scan_blob_for_blocks( $digest, $blocks ) as $block ) {
			$found[] = tsosi_scan_make_result( $post, 'block', $block, $ctx );
		}
	}

	$excerpt = isset( $source['excerpt'] ) ? (string) $source['excerpt'] : '';
	if ( '' !== $excerpt ) {
		$ctx = __( 'Post excerpt', 'tso-stack-inspector' );
		foreach ( tsosi_scan_blob_for_shortcodes( $excerpt, $tags ) as $tag ) {
			$found[] = tsosi_scan_make_result( $post, 'shortcode', $tag, $ctx );
		}
		foreach ( tsosi_scan_blob_for_blocks( $excerpt, $blocks ) as $block ) {
			$found[] = tsosi_scan_make_result( $post, 'block', $block, $ctx );
		}
	}

	return $found;
}

/**
 * Match a list of meta keys against meta needles.
 *
 * @param string[]            $meta_keys Meta keys on a post.
 * @param array<string,mixed> $needles   Needles.
 * @param WP_Post             $post      Post context.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_meta_keys_list( $meta_keys, $needles, $post ) {
	$keys     = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	$prefixes = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	if ( empty( $keys ) && empty( $prefixes ) ) {
		return array();
	}

	$found        = array();
	$matched_keys = array();

	foreach ( $keys as $meta_key ) {
		$meta_key = sanitize_key( (string) $meta_key );
		if ( '' === $meta_key || ! in_array( $meta_key, $meta_keys, true ) ) {
			continue;
		}
		$matched_keys[] = $meta_key;
		$found[]        = tsosi_scan_make_result(
			$post,
			'meta',
			$meta_key,
			__( 'Post meta', 'tso-stack-inspector' )
		);
	}

	foreach ( $meta_keys as $meta_key ) {
		$meta_key = sanitize_key( (string) $meta_key );
		if ( '' === $meta_key || in_array( $meta_key, $matched_keys, true ) ) {
			continue;
		}
		foreach ( $prefixes as $prefix ) {
			if ( tsosi_scan_meta_key_matches_prefix( $meta_key, (string) $prefix ) ) {
				$matched_keys[] = $meta_key;
				$found[]        = tsosi_scan_make_result(
					$post,
					'meta',
					$meta_key,
					__( 'Post meta', 'tso-stack-inspector' )
				);
				break;
			}
		}
	}

	return $found;
}

/**
 * Extract widget option blobs for caching.
 *
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_extract_widget_sources() {
	$rows    = array();
	$options = wp_load_alloptions();

	foreach ( $options as $option_name => $value ) {
		$name = (string) $option_name;
		if ( 0 !== strpos( $name, 'widget_' ) && 'sidebars_widgets' !== $name ) {
			continue;
		}
		$blob = tsosi_scan_value_to_blob( $value );
		if ( strlen( $blob ) > 500000 ) {
			continue;
		}
		$rows[] = array(
			'kind'     => 'widget',
			'label'    => sanitize_text_field( $name ),
			'blob'     => $blob,
			'edit_url' => admin_url( 'widgets.php' ),
		);
	}

	return $rows;
}

/**
 * Extract autoload wp_options blobs for caching (skips large/core keys).
 *
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_extract_autoload_option_sources() {
	$rows          = array();
	$options       = wp_load_alloptions();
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
		$rows[] = array(
			'kind'  => 'option',
			'label' => sanitize_text_field( $name ),
			'blob'  => $blob,
		);
	}

	return $rows;
}

/**
 * Scan extract menu source.
 *
 * @param array<string,mixed> $target Menu target descriptor.
 * @return array<string,mixed>|null
 */
function tsosi_scan_extract_menu_source( $target ) {
	$term_id = isset( $target['term_id'] ) ? absint( $target['term_id'] ) : 0;
	if ( $term_id <= 0 ) {
		return null;
	}

	$items = wp_get_nav_menu_items( $term_id );
	if ( ! is_array( $items ) ) {
		return null;
	}

	$rows = array();
	foreach ( $items as $item ) {
		if ( ! $item instanceof WP_Post ) {
			continue;
		}
		$rows[] = (string) $item->post_content . ' ' . (string) $item->post_title;
	}

	return array(
		'kind'    => 'menu',
		'term_id' => $term_id,
		'name'    => isset( $target['name'] ) ? (string) $target['name'] : (string) $term_id,
		'items'   => $rows,
	);
}

/**
 * Extract one extra target into cacheable sources.
 *
 * @param array<string,mixed> $target Extra target.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_extract_extra_sources( $target ) {
	$type = isset( $target['type'] ) ? sanitize_key( (string) $target['type'] ) : '';

	if ( 'widgets' === $type ) {
		return tsosi_scan_extract_widget_sources();
	}
	if ( 'options' === $type ) {
		return tsosi_scan_extract_autoload_option_sources();
	}
	if ( 'menu' === $type ) {
		$menu = tsosi_scan_extract_menu_source( $target );
		return $menu ? array( $menu ) : array();
	}
	if ( 'theme_mods' === $type || 'theme_templates' === $type ) {
		// Needle-dependent: scanned live via tsosi_scan_theme_mods() / tsosi_scan_theme_templates().
		return array();
	}

	return array();
}

/**
 * Match blob rows (widgets / autoload options).
 *
 * @param array<int,array<string,mixed>> $rows    Cached rows.
 * @param array<string,mixed>            $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_blob_sources( $rows, $needles ) {
	$found = array();
	if ( ! is_array( $rows ) ) {
		return $found;
	}

	foreach ( $rows as $row ) {
		if ( ! is_array( $row ) || empty( $row['blob'] ) || ! is_string( $row['blob'] ) ) {
			continue;
		}
		$kind = isset( $row['kind'] ) ? sanitize_key( (string) $row['kind'] ) : 'option';
		if ( 'widget' === $kind ) {
			$ctx   = __( 'Widget option', 'tso-stack-inspector' );
			$found = array_merge(
				$found,
				tsosi_scan_blob_rows(
					$row['blob'],
					$needles,
					isset( $row['label'] ) ? (string) $row['label'] : '',
					$ctx,
					isset( $row['edit_url'] ) ? (string) $row['edit_url'] : tsosi_scan_widgets_admin_url(),
					'widget'
				)
			);
			continue;
		}

		if ( 'theme_mod' === $kind ) {
			$ctx   = __( 'Theme mods', 'tso-stack-inspector' );
			$found = array_merge(
				$found,
				tsosi_scan_blob_rows(
					$row['blob'],
					$needles,
					isset( $row['label'] ) ? (string) $row['label'] : '',
					$ctx,
					isset( $row['edit_url'] ) ? (string) $row['edit_url'] : admin_url( 'customize.php' ),
					'theme_mod'
				)
			);
			continue;
		}

		$ctx   = __( 'wp_options', 'tso-stack-inspector' );
		$found = array_merge(
			$found,
			tsosi_scan_blob_rows(
				$row['blob'],
				$needles,
				isset( $row['label'] ) ? (string) $row['label'] : '',
				$ctx,
				'',
				'option'
			)
		);
	}

	return $found;
}

/**
 * Scan match menu source.
 *
 * @param array<string,mixed> $source  Cached menu source.
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_menu_source( $source, $needles ) {
	if ( empty( $source['term_id'] ) ) {
		return array();
	}

	$term_id = absint( $source['term_id'] );
	$name    = isset( $source['name'] ) ? (string) $source['name'] : (string) $term_id;
	$items   = isset( $source['items'] ) && is_array( $source['items'] ) ? $source['items'] : array();
	$tags    = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks  = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	$found   = array();
	$stub    = (object) array( 'ID' => 0 );

	foreach ( $items as $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			continue;
		}
		foreach ( tsosi_scan_content_for_shortcodes( $content, $tags, $stub ) as $row ) {
			$row['source_type']  = 'menu';
			$row['object_label'] = $name;
			$row['context']      = __( 'Navigation menu', 'tso-stack-inspector' );
			$row['edit_url']     = admin_url( 'nav-menus.php?action=edit&menu=' . $term_id );
			$found[]             = $row;
		}
		foreach ( tsosi_scan_content_for_blocks( $content, $blocks, $stub ) as $row ) {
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
 * Match a full cached index against needles.
 *
 * @param array<string,mixed> $index   Cached index (posts + extras).
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_match_cached_index( $index, $needles ) {
	$results = array();
	if ( ! is_array( $index ) ) {
		return $results;
	}

	$posts = isset( $index['posts'] ) && is_array( $index['posts'] ) ? $index['posts'] : array();
	foreach ( $posts as $source ) {
		if ( ! is_array( $source ) ) {
			continue;
		}
		foreach ( tsosi_scan_match_post_source( $source, $needles ) as $row ) {
			$results[] = $row;
		}
	}

	$extras = isset( $index['extras'] ) && is_array( $index['extras'] ) ? $index['extras'] : array();
	foreach ( $extras as $source ) {
		if ( ! is_array( $source ) ) {
			continue;
		}
		$kind = isset( $source['kind'] ) ? sanitize_key( (string) $source['kind'] ) : '';
		if ( 'menu' === $kind ) {
			$results = array_merge( $results, tsosi_scan_match_menu_source( $source, $needles ) );
			continue;
		}
		if ( 'widget' === $kind || 'option' === $kind ) {
			$results = array_merge( $results, tsosi_scan_match_blob_sources( array( $source ), $needles ) );
		}
		// theme_mod blobs are ignored from the index: scanned live via tsosi_scan_theme_mods().
	}

	$settings = tsosi_get_scan_settings();
	if ( ! empty( $settings['include_widgets'] ) && ! empty( $needles['option_prefixes'] ) ) {
		$results = array_merge(
			$results,
			tsosi_scan_active_widget_instances( $needles, tsosi_scan_widgets_admin_url() )
		);
	}
	if ( ! empty( $settings['include_non_autoload_options'] ) && ! empty( $needles['option_prefixes'] ) ) {
		$results = array_merge( $results, tsosi_scan_non_autoload_options( $needles ) );
	}
	if ( ! empty( $settings['include_theme_mods'] ) || tsosi_scan_needles_want_theme_mods( $needles ) ) {
		$results = array_merge( $results, tsosi_scan_theme_mods( $needles ) );
	}
	// Shortcodes/blocks hardcoded in the active theme (header.php / functions.php, etc.).
	$results = array_merge( $results, tsosi_scan_theme_templates( $needles ) );
	// Custom fields and excerpts are on the index only when every indexed post
	// was extracted with those digests. A partial build keeps the live query.
	$covered = ! empty( $index['covers_inline_fields'] );
	if ( $covered ) {
		foreach ( $posts as $source ) {
			if ( ! is_array( $source ) || ! array_key_exists( 'field_blobs', $source ) || ! array_key_exists( 'excerpt', $source ) ) {
				$covered = false;
				break;
			}
		}
	}
	$results = array_merge(
		$results,
		tsosi_scan_db_values(
			$needles,
			array(
				'skip_postmeta' => $covered,
				'skip_excerpt'  => $covered,
			)
		)
	);
	if ( ! empty( $settings['include_user_meta'] ) ) {
		$results = array_merge( $results, tsosi_scan_user_meta( $needles ) );
	}
	if ( ! empty( $settings['include_term_meta'] ) ) {
		$results = array_merge( $results, tsosi_scan_term_meta( $needles ) );
	}
	if ( ! empty( $settings['include_comment_meta'] ) ) {
		$results = array_merge( $results, tsosi_scan_comment_meta( $needles ) );
	}

	return tsosi_scan_dedupe_results( $results );
}

/**
 * Build a completed scan response (shared by cache hit and job finish).
 *
 * @param array<string,mixed>            $needles Needles.
 * @param array<int,array<string,mixed>> $results Results.
 * @param int                            $post_count Posts scanned/indexed.
 * @param int                            $extra_count Extras scanned/indexed.
 * @param bool                           $from_cache Whether index came from cache.
 * @param array<string,mixed>|null       $query      Original scan query (for history).
 * @return array<string,mixed>
 */
function tsosi_scan_build_complete_response( $needles, $results, $post_count, $extra_count, $from_cache = false, $query = array() ) {
	$results     = tsosi_scan_filter_ignored_results(
		tsosi_scan_filter_cross_plugin_false_positives( $results, is_array( $query ) ? $query : array() )
	);
	$total_steps = $post_count + $extra_count;
	$query_array = is_array( $query ) ? $query : array();
	$risk        = tsosi_scan_assess_query_aware_risk( $results, $query_array );
	$usage       = null;
	if ( isset( $query_array['mode'] ) && 'plugin' === sanitize_key( (string) $query_array['mode'] ) && ! empty( $query_array['plugin_file'] ) ) {
		// Content matches alone cannot prove a plugin is unused: add the "is it running /
		// does anything depend on it" signals and let them raise the verdict.
		$usage = tsosi_usage_collect(
			(string) $query_array['plugin_file'],
			array(
				'prefixes' => array_merge(
					isset( $needles['option_prefixes'] ) ? (array) $needles['option_prefixes'] : array(),
					isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array()
				),
			)
		);
		$risk  = tsosi_usage_apply_risk( $risk, $usage );
	} elseif ( isset( $query_array['mode'] ) && 'theme' === sanitize_key( (string) $query_array['mode'] ) ) {
		$theme_slug = isset( $query_array['theme'] ) && '' !== (string) $query_array['theme'] ? sanitize_text_field( (string) $query_array['theme'] ) : get_stylesheet();
		$usage      = tsosi_usage_collect_theme( $theme_slug );
		// The "this is your active theme" notice stays; every other theme gets the same
		// escalation as plugins when something still depends on it.
		if ( empty( $usage['active'] ) ) {
			$risk = tsosi_usage_apply_risk( $risk, $usage );
		}
	}
	$response = array(
		'done'              => true,
		'cached'            => $from_cache,
		'progress'          => 100,
		'processed'         => $post_count,
		'processed_steps'   => $total_steps,
		'total_steps'       => $total_steps,
		'total_posts'       => $post_count,
		'results'           => $results,
		'result_count'      => count( $results ),
		'needles'           => $needles,
		'needles_empty'     => tsosi_scan_needles_are_empty( $needles ),
		'risk'              => $risk,
		'usage'             => $usage,
		'cleaner_url'       => tsosi_get_options_cleaner_scan_url(),
		'cleaner_available' => tsosi_options_cleaner_is_available(),
		'plugin_file'       => isset( $query['plugin_file'] ) ? (string) $query['plugin_file'] : '',
		'plugin_active'     => isset( $query['plugin_file'] ) && '' !== (string) $query['plugin_file'] && tsosi_is_plugin_active_file( (string) $query['plugin_file'] ),
	);

	if ( is_array( $query ) && ! empty( $query ) ) {
		$history_id = tsosi_scan_history_save(
			$query,
			$results,
			array(
				'total_posts'   => $post_count,
				'result_count'  => count( $results ),
				'needles'       => $needles,
				'needles_empty' => $response['needles_empty'],
				'cached'        => $from_cache,
			)
		);
		if ( '' !== $history_id ) {
			$response['history_id'] = $history_id;
		}
	}

	return $response;
}

/**
 * Plugin uploads directory when it already exists. Does not create it.
 *
 * @return string Absolute path or empty.
 */
function tsosi_uploads_existing_dir() {
	if ( ! function_exists( 'wp_upload_dir' ) ) {
		return '';
	}
	$upload = wp_upload_dir( null, false );
	if ( ! empty( $upload['error'] ) || empty( $upload['basedir'] ) ) {
		return '';
	}
	$path = trailingslashit( $upload['basedir'] ) . 'tso-stack-inspector';
	if ( ! is_dir( $path ) ) {
		return '';
	}
	return untrailingslashit( $path );
}

/**
 * Delete the public-page snapshot once its reuse window has passed.
 *
 * @return void
 */
function tsosi_uploads_delete_expired_front_snapshot() {
	$dir = tsosi_uploads_existing_dir();
	if ( '' === $dir ) {
		return;
	}
	$path = $dir . '/front-snapshot.json.gz';
	if ( ! is_file( $path ) ) {
		return;
	}
	$ttl   = defined( 'TSOSI_USAGE_FRONTEND_CACHE_TTL' ) ? (int) TSOSI_USAGE_FRONTEND_CACHE_TTL : 120;
	$mtime = (int) filemtime( $path );
	if ( $mtime <= 0 || ( time() - $mtime ) > max( 1, $ttl ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Keep one site-index file per user and drop abandoned in-progress build files.
 *
 * @return void
 */
function tsosi_uploads_delete_stale_cache_files() {
	$dir = tsosi_uploads_existing_dir();
	if ( '' === $dir ) {
		return;
	}
	$indexes = glob( $dir . '/cache-index-*.json' );
	$by_user = array();
	if ( is_array( $indexes ) ) {
		foreach ( $indexes as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			$name = basename( $file );
			if ( ! preg_match( '/^cache-index-(u\d+)-[a-f0-9]+\.json$/', $name, $matches ) ) {
				continue;
			}
			if ( 0 === (int) filesize( $file ) ) {
				wp_delete_file( $file );
				continue;
			}
			$by_user[ $matches[1] ][] = $file;
		}
	}
	foreach ( $by_user as $group ) {
		usort(
			$group,
			static function ( $left, $right ) {
				return (int) filemtime( (string) $right ) <=> (int) filemtime( (string) $left );
			}
		);
		$keep_first = true;
		foreach ( $group as $file ) {
			if ( $keep_first ) {
				$keep_first = false;
				continue;
			}
			wp_delete_file( $file );
		}
	}

	$now   = time();
	$stale = array(
		'/cache-build-*.json'         => '/^cache-build-u\d+\.json$/',
		'/cache-part-*.json'          => '/^cache-part-u\d+-\d+\.json$/',
		'/cache-ids-*.json'           => '/^cache-ids-u\d+\.json$/',
		'/cache-legacy-*.json'        => '/^cache-legacy-u\d+\.json$/',
		'/cache-profile-partial.json' => '/^cache-profile-partial\.json$/',
	);
	foreach ( $stale as $pattern => $name_pattern ) {
		$files = glob( $dir . $pattern );
		if ( ! is_array( $files ) ) {
			continue;
		}
		foreach ( $files as $file ) {
			if ( ! is_file( $file ) ) {
				continue;
			}
			if ( ! preg_match( $name_pattern, basename( $file ) ) ) {
				continue;
			}
			$mtime = (int) filemtime( $file );
			if ( $mtime > 0 && ( $now - $mtime ) > ( 2 * HOUR_IN_SECONDS ) ) {
				wp_delete_file( $file );
			}
		}
	}
}

/**
 * Remove an idle lock file that nobody has held for a day.
 *
 * @param string $path Absolute lock path.
 * @return void
 */
function tsosi_uploads_delete_idle_lock( $path ) {
	if ( ! is_string( $path ) || ! is_file( $path ) ) {
		return;
	}
	$name = basename( $path );
	if ( ! preg_match( '/^(lock-[a-z0-9_\-]+|job-lock-u\d+)\.lock$/', $name ) ) {
		return;
	}
	$mtime = (int) filemtime( $path );
	if ( $mtime <= 0 || ( time() - $mtime ) < DAY_IN_SECONDS ) {
		return;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- probe whether an idle lock file is still held.
	$handle = fopen( $path, 'c' );
	if ( false === $handle ) {
		return;
	}
	if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs with fopen() above.
		fclose( $handle );
		return;
	}
	flock( $handle, LOCK_UN );
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- pairs with fopen() above.
	fclose( $handle );
	clearstatcache( true, $path );
	if ( ! is_file( $path ) ) {
		return;
	}
	$fresh = (int) filemtime( $path );
	if ( $fresh > 0 && ( time() - $fresh ) >= DAY_IN_SECONDS ) {
		wp_delete_file( $path );
	}
}

/**
 * Remove idle lock files left behind after read-modify-write sections.
 *
 * @return void
 */
function tsosi_uploads_delete_idle_locks() {
	$dir = tsosi_uploads_existing_dir();
	if ( '' === $dir ) {
		return;
	}
	$files = array_merge(
		(array) glob( $dir . '/lock-*.lock' ),
		(array) glob( $dir . '/job-lock-*.lock' )
	);
	foreach ( $files as $file ) {
		if ( is_string( $file ) ) {
			tsosi_uploads_delete_idle_lock( $file );
		}
	}
}

/**
 * Remove uploads files that are no longer useful.
 *
 * Keeps the current site index, history entries still in the index (up to the configured
 * limit, without duplicate snapshots), replace backups inside the undo window, and the
 * directory protection files (.htaccess, web.config, index.html).
 *
 * @return void
 */
function tsosi_uploads_garbage_collect() {
	tsosi_uploads_delete_expired_front_snapshot();
	if ( function_exists( 'tsosi_scan_history_enforce_max' ) ) {
		tsosi_scan_history_enforce_max();
	}
	if ( function_exists( 'tsosi_scan_history_delete_orphan_files' ) ) {
		tsosi_scan_history_delete_orphan_files();
	}
	if ( function_exists( 'tsosi_replace_backup_delete_stale_files' ) ) {
		tsosi_replace_backup_delete_stale_files();
	}
	tsosi_uploads_delete_stale_cache_files();
	tsosi_uploads_delete_idle_locks();
}

/**
 * Run uploads cleanup at most twice a day, and never while a scan or index build is in progress.
 *
 * @return void
 */
function tsosi_uploads_garbage_collect_maybe() {
	if ( ! is_admin() ) {
		return;
	}
	if ( get_transient( tsosi_scan_job_transient_key() ) || get_transient( tsosi_index_job_transient_key() ) ) {
		return;
	}
	if ( false !== get_transient( TSOSI_TRANSIENT_UPLOADS_GC ) ) {
		return;
	}
	set_transient( TSOSI_TRANSIENT_UPLOADS_GC, time(), 12 * HOUR_IN_SECONDS );
	tsosi_uploads_garbage_collect();
}
add_action( 'admin_init', 'tsosi_uploads_garbage_collect_maybe' );
