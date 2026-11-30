<?php
/**
 * Scan history stored under plugin uploads (JSON files + index option).
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'TSOSI_OPTION_SCAN_HISTORY' ) ) {
	define( 'TSOSI_OPTION_SCAN_HISTORY', 'tso_stack_inspector_scan_history' );
}

if ( ! defined( 'TSOSI_SCAN_HISTORY_MAX_DEFAULT' ) ) {
	define( 'TSOSI_SCAN_HISTORY_MAX_DEFAULT', 20 );
}

if ( ! defined( 'TSOSI_SCAN_HISTORY_MAX_HARD' ) ) {
	define( 'TSOSI_SCAN_HISTORY_MAX_HARD', 100 );
}

/**
 * Max history entries kept (settings, clamped).
 *
 * @return int
 */
function tsosi_scan_history_get_max() {
	$settings = tsosi_get_scan_settings();
	$max      = isset( $settings['history_max'] ) ? (int) $settings['history_max'] : TSOSI_SCAN_HISTORY_MAX_DEFAULT;
	if ( $max < 1 ) {
		$max = 1;
	}
	if ( $max > TSOSI_SCAN_HISTORY_MAX_HARD ) {
		$max = TSOSI_SCAN_HISTORY_MAX_HARD;
	}
	return $max;
}

/**
 * Scan history get index.
 *
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_history_get_index() {
	$index = get_option( TSOSI_OPTION_SCAN_HISTORY, array() );
	return is_array( $index ) ? $index : array();
}

/**
 * Delete one history JSON file if present.
 *
 * @param string $filename Relative cache filename.
 * @return void
 */
function tsosi_scan_history_delete_file( $filename ) {
	$filename = sanitize_file_name( (string) $filename );
	if ( '' === $filename || 0 !== strpos( $filename, 'history-' ) ) {
		return;
	}
	$path = tsosi_scan_cache_file_path( $filename );
	if ( '' !== $path && is_file( $path ) ) {
		wp_delete_file( $path );
	}
}

/**
 * Keep only the newest $max entries; delete dropped JSON files.
 *
 * @param array<int,array<string,mixed>> $index History index (oldest first).
 * @param int                            $max   Max entries to keep.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_history_prune_index( $index, $max = 0 ) {
	if ( ! is_array( $index ) ) {
		$index = array();
	}
	$max = $max > 0 ? (int) $max : tsosi_scan_history_get_max();
	if ( $max < 1 ) {
		$max = 1;
	}

	$count = count( $index );
	if ( $count <= $max ) {
		return array_values( $index );
	}

	$drop = array_slice( $index, 0, $count - $max );
	foreach ( $drop as $entry ) {
		if ( is_array( $entry ) && ! empty( $entry['file'] ) ) {
			tsosi_scan_history_delete_file( (string) $entry['file'] );
		}
	}

	return array_values( array_slice( $index, $count - $max ) );
}

/**
 * Stable signature of what was scanned (mode + target).
 *
 * @param array<string,mixed> $query Scan query.
 * @return string
 */
function tsosi_scan_history_query_signature( $query ) {
	if ( ! is_array( $query ) ) {
		$query = array();
	}
	$mode  = isset( $query['mode'] ) ? sanitize_key( (string) $query['mode'] ) : '';
	$extra = '';
	if ( 'shortcode' === $mode ) {
		$extra = isset( $query['shortcode'] ) ? sanitize_text_field( (string) $query['shortcode'] ) : '';
	} elseif ( 'block' === $mode ) {
		$extra = isset( $query['block'] ) ? sanitize_text_field( (string) $query['block'] ) : '';
	} elseif ( 'theme' === $mode ) {
		$extra = isset( $query['theme'] ) ? sanitize_text_field( (string) $query['theme'] ) : '';
	} else {
		$extra = isset( $query['plugin_file'] ) ? sanitize_text_field( (string) $query['plugin_file'] ) : '';
	}
	return $mode . '|' . $extra;
}

/**
 * Signature stored on an index row when the original query is not available.
 *
 * @param array<string,mixed> $entry Index row.
 * @return string
 */
function tsosi_scan_history_entry_signature( $entry ) {
	if ( ! is_array( $entry ) ) {
		return '';
	}
	if ( ! empty( $entry['signature'] ) ) {
		return (string) $entry['signature'];
	}
	$mode  = isset( $entry['mode'] ) ? sanitize_key( (string) $entry['mode'] ) : '';
	$label = isset( $entry['label'] ) ? sanitize_text_field( (string) $entry['label'] ) : '';
	return $mode . '|' . $label;
}

/**
 * Fingerprint of the matches in a result list. Order does not matter.
 *
 * @param array<int,array<string,mixed>> $results Result rows.
 * @return string
 */
function tsosi_scan_history_results_fingerprint( $results ) {
	$keys = array();
	foreach ( (array) $results as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$key = tsosi_scan_history_result_key( $row );
		if ( '' !== $key ) {
			$keys[] = $key;
		}
	}
	sort( $keys, SORT_STRING );
	return md5( implode( "\n", $keys ) );
}

/**
 * Query signature and result fingerprint for an index row.
 *
 * Uses the stored values when present. Otherwise reads the JSON once.
 *
 * @param array<string,mixed> $entry Index row.
 * @return array{0:string,1:string} Signature and fingerprint. Fingerprint is empty when the file cannot be read.
 */
function tsosi_scan_history_entry_identity( $entry ) {
	if ( ! is_array( $entry ) ) {
		return array( '', '' );
	}
	$signature = tsosi_scan_history_entry_signature( $entry );
	$fp        = ! empty( $entry['result_fp'] ) ? (string) $entry['result_fp'] : '';
	if ( '' !== $signature && '' !== $fp && ! empty( $entry['signature'] ) ) {
		return array( $signature, $fp );
	}
	if ( empty( $entry['file'] ) || ! function_exists( 'tsosi_scan_cache_file_path' ) || ! function_exists( 'tsosi_scan_cache_read_json_file' ) ) {
		return array( $signature, $fp );
	}
	$path = tsosi_scan_cache_file_path( (string) $entry['file'] );
	$data = tsosi_scan_cache_read_json_file( $path );
	if ( ! is_array( $data ) ) {
		return array( $signature, '' );
	}
	$query      = isset( $data['query'] ) && is_array( $data['query'] ) ? $data['query'] : array();
	$results    = isset( $data['results'] ) && is_array( $data['results'] ) ? $data['results'] : array();
	$from_query = tsosi_scan_history_query_signature( $query );
	if ( '' !== $from_query && '|' !== $from_query ) {
		$signature = $from_query;
	}
	return array( $signature, tsosi_scan_history_results_fingerprint( $results ) );
}

/**
 * Drop older snapshots that repeat the same scan and the same matches. Keep the newest.
 *
 * Rows whose JSON file is missing are dropped too.
 *
 * @param array<int,array<string,mixed>> $index History index (oldest first).
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_history_dedupe_index( $index ) {
	if ( ! is_array( $index ) ) {
		return array();
	}
	$seen = array();
	$keep = array();
	for ( $i = count( $index ) - 1; $i >= 0; $i-- ) {
		$entry = $index[ $i ];
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || empty( $entry['file'] ) ) {
			continue;
		}
		$path = function_exists( 'tsosi_scan_cache_file_path' ) ? tsosi_scan_cache_file_path( (string) $entry['file'] ) : '';
		if ( '' === $path || ! is_file( $path ) ) {
			continue;
		}
		list( $signature, $fp ) = tsosi_scan_history_entry_identity( $entry );
		if ( '' === $fp ) {
			tsosi_scan_history_delete_file( (string) $entry['file'] );
			continue;
		}
		$dedupe_key = $signature . "\n" . $fp;
		if ( isset( $seen[ $dedupe_key ] ) ) {
			tsosi_scan_history_delete_file( (string) $entry['file'] );
			continue;
		}
		$seen[ $dedupe_key ] = true;
		$entry['signature']  = $signature;
		$entry['result_fp']  = $fp;
		$keep[]              = $entry;
	}
	return array_values( array_reverse( $keep ) );
}

/**
 * Delete history JSON files that are not in the index and are old enough not to be an in-progress save.
 *
 * @return void
 */
function tsosi_scan_history_delete_orphan_files() {
	if ( ! function_exists( 'tsosi_scan_cache_storage_dir' ) ) {
		return;
	}
	$dir = tsosi_scan_cache_storage_dir();
	if ( '' === $dir ) {
		return;
	}
	$files = glob( $dir . '/history-*.json' );
	if ( ! is_array( $files ) ) {
		return;
	}
	$keep = array();
	foreach ( tsosi_scan_history_get_index() as $entry ) {
		if ( is_array( $entry ) && ! empty( $entry['file'] ) ) {
			$keep[ basename( (string) $entry['file'] ) ] = true;
		}
	}
	$now = time();
	foreach ( $files as $file ) {
		if ( ! is_file( $file ) ) {
			continue;
		}
		$name = basename( $file );
		if ( isset( $keep[ $name ] ) || 0 !== strpos( $name, 'history-' ) ) {
			continue;
		}
		$mtime = (int) filemtime( $file );
		if ( $mtime > 0 && ( $now - $mtime ) > HOUR_IN_SECONDS ) {
			wp_delete_file( $file );
		}
	}
}

/**
 * Apply current max limit: drop duplicate snapshots, prune index + files and persist.
 *
 * @return void
 */
function tsosi_scan_history_enforce_max() {
	$lock  = tsosi_acquire_lock( 'scan_history_index' );
	$index = tsosi_scan_history_dedupe_index( tsosi_scan_history_get_index() );
	$index = tsosi_scan_history_prune_index( $index );
	update_option( TSOSI_OPTION_SCAN_HISTORY, $index, false );
	tsosi_release_lock( $lock );
}

/**
 * Scan history save.
 *
 * @param array<string,mixed>            $query   Scan query.
 * @param array<int,array<string,mixed>> $results Results.
 * @param array<string,mixed>            $meta    Summary meta.
 * @return string History entry id or empty on failure.
 */
function tsosi_scan_history_save( $query, $results, $meta ) {
	if ( ! tsosi_scan_content_cache_storage_ready() ) {
		return '';
	}

	$query_array = is_array( $query ) ? $query : array();
	$results     = is_array( $results ) ? $results : array();
	$signature   = tsosi_scan_history_query_signature( $query_array );
	$fp          = tsosi_scan_history_results_fingerprint( $results );

	// Guard the shared history index against a lost update if a background scan finishes
	// while another request deletes/prunes history at the same time.
	$lock  = tsosi_acquire_lock( 'scan_history_index' );
	$index = tsosi_scan_history_get_index();
	if ( ! empty( $index ) ) {
		$last_index = count( $index ) - 1;
		$last       = $index[ $last_index ];
		if ( is_array( $last ) && ! empty( $last['id'] ) ) {
			list( $last_signature, $last_fp ) = tsosi_scan_history_entry_identity( $last );
			if ( '' !== $fp && $last_signature === $signature && $last_fp === $fp ) {
				$index[ $last_index ]['signature']    = $signature;
				$index[ $last_index ]['result_fp']    = $fp;
				$index[ $last_index ]['saved_at']     = time();
				$index[ $last_index ]['result_count'] = count( $results );
				update_option( TSOSI_OPTION_SCAN_HISTORY, $index, false );
				tsosi_release_lock( $lock );
				return (string) $last['id'];
			}
		}
	}
	tsosi_release_lock( $lock );

	$id       = gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 16, false, false );
	$filename = 'history-' . tsosi_scan_cache_user_suffix() . '-' . sanitize_file_name( $id ) . '.json';
	$path     = tsosi_scan_cache_file_path( $filename );
	if ( '' === $path ) {
		return '';
	}

	$payload = array(
		'id'       => $id,
		'saved_at' => time(),
		'user_id'  => get_current_user_id(),
		'blog_id'  => get_current_blog_id(),
		'query'    => $query_array,
		'meta'     => is_array( $meta ) ? $meta : array(),
		'results'  => $results,
	);

	if ( ! tsosi_scan_cache_write_json_file( $path, $payload ) ) {
		return '';
	}

	$lock    = tsosi_acquire_lock( 'scan_history_index' );
	$index   = tsosi_scan_history_get_index();
	$index[] = array(
		'id'           => $id,
		'file'         => $filename,
		'saved_at'     => time(),
		'result_count' => count( $results ),
		'mode'         => isset( $query_array['mode'] ) ? sanitize_key( (string) $query_array['mode'] ) : '',
		'label'        => tsosi_scan_history_build_label( $query_array ),
		'signature'    => $signature,
		'result_fp'    => $fp,
	);
	$index   = tsosi_scan_history_prune_index( $index );
	update_option( TSOSI_OPTION_SCAN_HISTORY, $index, false );
	tsosi_release_lock( $lock );

	return $id;
}

/**
 * Scan history build label.
 *
 * @param array<string,mixed> $query Scan query.
 * @return string
 */
function tsosi_scan_history_build_label( $query ) {
	$mode = isset( $query['mode'] ) ? sanitize_key( (string) $query['mode'] ) : 'plugin';
	if ( 'shortcode' === $mode && ! empty( $query['shortcode'] ) ) {
		return '[ ' . sanitize_text_field( (string) $query['shortcode'] ) . ' ]';
	}
	if ( 'block' === $mode && ! empty( $query['block'] ) ) {
		return (string) $query['block'];
	}
	if ( 'theme' === $mode && ! empty( $query['theme'] ) ) {
		return sanitize_text_field( (string) $query['theme'] );
	}
	if ( 'plugin' === $mode && ! empty( $query['plugin_file'] ) ) {
		$plugins = tsosi_get_installed_plugins();
		$file    = (string) $query['plugin_file'];
		if ( isset( $plugins[ $file ]['Name'] ) ) {
			return (string) $plugins[ $file ]['Name'];
		}
		return $file;
	}
	return $mode;
}

/**
 * Scan history load.
 *
 * @param string $id History entry id.
 * @return array<string,mixed>|null
 */
function tsosi_scan_history_load( $id ) {
	$id = sanitize_text_field( (string) $id );
	if ( '' === $id ) {
		return null;
	}
	foreach ( tsosi_scan_history_get_index() as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) || (string) $entry['id'] !== $id ) {
			continue;
		}
		if ( empty( $entry['file'] ) ) {
			return null;
		}
		$path = tsosi_scan_cache_file_path( (string) $entry['file'] );
		$data = tsosi_scan_cache_read_json_file( $path );
		if ( ! is_array( $data ) ) {
			return null;
		}
		if ( isset( $data['results'] ) && is_array( $data['results'] ) ) {
			// Saved in the language of the moment; show it in the current one.
			$data['results'] = tsosi_i18n_relocalize_rows( $data['results'] );
		}
		return $data;
	}
	return null;
}

/**
 * Delete a single history entry (index + file).
 *
 * @param string $id History entry id.
 * @return bool True if removed from index.
 */
function tsosi_scan_history_delete( $id ) {
	$id = sanitize_text_field( (string) $id );
	if ( '' === $id ) {
		return false;
	}

	$lock    = tsosi_acquire_lock( 'scan_history_index' );
	$index   = tsosi_scan_history_get_index();
	$kept    = array();
	$deleted = false;
	foreach ( $index as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
			continue;
		}
		if ( (string) $entry['id'] === $id ) {
			if ( ! empty( $entry['file'] ) ) {
				tsosi_scan_history_delete_file( (string) $entry['file'] );
			}
			$deleted = true;
			continue;
		}
		$kept[] = $entry;
	}

	if ( $deleted ) {
		update_option( TSOSI_OPTION_SCAN_HISTORY, $kept, false );
	}
	tsosi_release_lock( $lock );

	return $deleted;
}

/**
 * Scan history delete all.
 *
 * @return void
 */
function tsosi_scan_history_delete_all() {
	$lock  = tsosi_acquire_lock( 'scan_history_index' );
	$index = tsosi_scan_history_get_index();
	foreach ( $index as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['file'] ) ) {
			continue;
		}
		tsosi_scan_history_delete_file( (string) $entry['file'] );
	}
	delete_option( TSOSI_OPTION_SCAN_HISTORY );
	tsosi_release_lock( $lock );
}

/**
 * Stable key for comparing history result rows.
 *
 * @param array<string,mixed> $row Result row.
 * @return string
 */
function tsosi_scan_history_result_key( $row ) {
	if ( ! is_array( $row ) ) {
		return '';
	}

	$parts = array(
		isset( $row['match_type'] ) ? sanitize_key( (string) $row['match_type'] ) : '',
		isset( $row['match_value'] ) ? (string) $row['match_value'] : '',
		isset( $row['source_type'] ) ? sanitize_key( (string) $row['source_type'] ) : '',
	);

	$object_id = isset( $row['object_id'] ) ? absint( $row['object_id'] ) : 0;
	if ( $object_id > 0 ) {
		// A real object (post/user/term/comment) has a stable numeric id -- use that, not
		// object_label. object_label is a mutable DISPLAY value (e.g. get_the_title(), a
		// comment excerpt) that can change between two scans without the underlying match
		// changing at all; keying on it here made an unrelated post/page rename (or a term
		// rename, etc.) between two scans look like the shortcode/block/meta match was
		// "removed" under the old title and "added" back under the new one.
		$parts[] = (string) $object_id;
	} else {
		// Widgets/options/menus/theme_mods are always recorded with object_id = 0 (see
		// tsosi_scan_blob_rows() / tsosi_scan_match_menu_source()) -- there, the option
		// name / menu name / widget label IS the only available stable identity, so it
		// must stay part of the key.
		$parts[] = isset( $row['object_label'] ) ? (string) $row['object_label'] : '';
	}

	return implode( '|', $parts );
}

/**
 * Diff two history entries (newer vs older).
 *
 * @param string $id_a Newer (or left) history id.
 * @param string $id_b Older (or right) history id.
 * @return array<string,mixed>|WP_Error
 */
function tsosi_scan_history_diff( $id_a, $id_b ) {
	$a = tsosi_scan_history_load( $id_a );
	$b = tsosi_scan_history_load( $id_b );
	if ( ! is_array( $a ) || ! is_array( $b ) ) {
		return new WP_Error(
			'tsosi_history_diff',
			__( 'Could not load one or both history entries.', 'tso-stack-inspector' )
		);
	}

	$map_a = array();
	$map_b = array();
	foreach ( (array) ( $a['results'] ?? array() ) as $row ) {
		$key = tsosi_scan_history_result_key( $row );
		if ( '' !== $key ) {
			$map_a[ $key ] = $row;
		}
	}
	foreach ( (array) ( $b['results'] ?? array() ) as $row ) {
		$key = tsosi_scan_history_result_key( $row );
		if ( '' !== $key ) {
			$map_b[ $key ] = $row;
		}
	}

	$added   = array();
	$removed = array();
	foreach ( $map_a as $key => $row ) {
		if ( ! isset( $map_b[ $key ] ) ) {
			$added[] = $row;
		}
	}
	foreach ( $map_b as $key => $row ) {
		if ( ! isset( $map_a[ $key ] ) ) {
			$removed[] = $row;
		}
	}

	$label_a = '';
	$label_b = '';
	foreach ( tsosi_scan_history_get_index() as $entry ) {
		if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
			continue;
		}
		if ( (string) $entry['id'] === (string) $id_a ) {
			$label_a = (string) ( $entry['label'] ?? $id_a );
		}
		if ( (string) $entry['id'] === (string) $id_b ) {
			$label_b = (string) ( $entry['label'] ?? $id_b );
		}
	}

	return array(
		'a'       => array(
			'id'    => (string) $id_a,
			'label' => $label_a,
			'count' => count( $map_a ),
		),
		'b'       => array(
			'id'    => (string) $id_b,
			'label' => $label_b,
			'count' => count( $map_b ),
		),
		'added'   => $added,
		'removed' => $removed,
		'summary' => array(
			'added'   => count( $added ),
			'removed' => count( $removed ),
			'same'    => count( $map_a ) - count( $added ),
		),
	);
}
