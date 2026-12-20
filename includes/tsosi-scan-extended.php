<?php
/**
 * Extended scan targets: user/term/comment meta, theme profile, builder meta keys.
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Page-builder and layout meta keys / prefixes to inspect for embedded shortcodes and blocks.
 *
 * @return string[]
 */
function tsosi_get_builder_meta_keys() {
	return array(
		'_elementor_data',
		'_fl_builder_data',
		'_fl_builder_draft',
		'_et_pb_old_content',
		'_et_pb_use_builder',
		'_wpb_shortcodes_custom_css',
		'ct_builder_shortcodes',
		'_oxygen_css',
	);
}

/**
 * Meta key prefixes scanned as serialized builder blobs on posts.
 *
 * @return string[]
 */
function tsosi_get_builder_meta_prefixes() {
	return array(
		'_bricks_',
		'_oxygen_',
		'_et_pb_',
		'_fl_builder_',
	);
}

/**
 * Whether a post meta key is a known builder storage key.
 *
 * @param string $meta_key Meta key.
 * @return bool
 */
function tsosi_is_builder_meta_key( $meta_key ) {
	$meta_key = sanitize_key( (string) $meta_key );
	if ( '' === $meta_key ) {
		return false;
	}
	if ( in_array( $meta_key, tsosi_get_builder_meta_keys(), true ) ) {
		return true;
	}
	foreach ( tsosi_get_builder_meta_prefixes() as $prefix ) {
		if ( 0 === strpos( $meta_key, $prefix ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Collect extra builder blobs for a post beyond the fixed key list.
 *
 * @param int $post_id Post ID.
 * @return string[]
 */
function tsosi_scan_collect_builder_blobs( $post_id ) {
	$post_id = absint( $post_id );
	if ( tsosi_scan_post_meta_is_primed( $post_id ) ) {
		$store = &tsosi_scan_meta_prime_store();
		return isset( $store['builder'][ $post_id ] ) ? $store['builder'][ $post_id ] : array();
	}
	$blobs = array();

	foreach ( tsosi_get_builder_meta_keys() as $meta_key ) {
		$value = get_post_meta( $post_id, $meta_key, true );
		if ( is_string( $value ) && '' !== $value && strlen( $value ) <= 500000 ) {
			$blobs[] = $value;
		}
	}

	$custom_keys = get_post_custom_keys( $post_id );
	if ( ! is_array( $custom_keys ) ) {
		return $blobs;
	}

	foreach ( $custom_keys as $meta_key ) {
		$clean = sanitize_key( (string) $meta_key );
		if ( '' === $clean || in_array( $clean, tsosi_get_builder_meta_keys(), true ) ) {
			continue;
		}
		$matched = false;
		foreach ( tsosi_get_builder_meta_prefixes() as $prefix ) {
			if ( 0 === strpos( $clean, $prefix ) ) {
				$matched = true;
				break;
			}
		}
		if ( ! $matched ) {
			continue;
		}
		$value = get_post_meta( $post_id, $clean, true );
		if ( is_string( $value ) && '' !== $value && strlen( $value ) <= 500000 ) {
			$blobs[] = $value;
		}
	}

	return $blobs;
}

/**
 * Per-request store of post meta read for the current ID chunk.
 *
 * Keys only, plus builder values and custom-field digests. Reset on every prime
 * so a long index step does not keep every previous value in memory.
 *
 * @return array{ids:array<int,bool>,keys:array<int,string[]>,builder:array<int,string[]>,fields:array<int,array<int,array{key:string,digest:string}>>}
 */
function &tsosi_scan_meta_prime_store() {
	static $store = array(
		'ids'     => array(),
		'keys'    => array(),
		'builder' => array(),
		'fields'  => array(),
	);
	return $store;
}

/**
 * Whether this post's meta was read by tsosi_scan_prime_post_meta_light().
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function tsosi_scan_post_meta_is_primed( $post_id ) {
	$store = &tsosi_scan_meta_prime_store();
	return isset( $store['ids'][ absint( $post_id ) ] );
}

/**
 * Meta keys for a post. Uses the primed list when the current chunk loaded it.
 *
 * @param int $post_id Post ID.
 * @return string[]
 */
function tsosi_scan_post_custom_keys( $post_id ) {
	$post_id = absint( $post_id );
	if ( tsosi_scan_post_meta_is_primed( $post_id ) ) {
		$store = &tsosi_scan_meta_prime_store();
		return isset( $store['keys'][ $post_id ] ) ? $store['keys'][ $post_id ] : array();
	}
	$keys = get_post_custom_keys( $post_id );
	return is_array( $keys ) ? $keys : array();
}

/**
 * Whether a post has a meta key, without loading every meta value.
 *
 * @param int    $post_id  Post ID.
 * @param string $meta_key Sanitized or raw key.
 * @return bool
 */
function tsosi_scan_post_has_meta_key( $post_id, $meta_key ) {
	$meta_key = sanitize_key( (string) $meta_key );
	if ( '' === $meta_key ) {
		return false;
	}
	$post_id = absint( $post_id );
	if ( tsosi_scan_post_meta_is_primed( $post_id ) ) {
		foreach ( tsosi_scan_post_custom_keys( $post_id ) as $have ) {
			if ( sanitize_key( (string) $have ) === $meta_key ) {
				return true;
			}
		}
		return false;
	}
	return metadata_exists( 'post', $post_id, $meta_key );
}

/**
 * SQL that skips builder blobs and the editor lock keys.
 *
 * Those rows are indexed separately (builder) or ignored (lock). Excluding them
 * here does not change which custom-field hits are reported.
 *
 * @return array{sql:string,args:string[],exact:string[],likes:string[]}
 */
function tsosi_scan_builder_meta_sql_exclusion() {
	global $wpdb;

	$exact = array_values(
		array_unique(
			array_filter(
				array_map(
					'sanitize_key',
					array_merge( tsosi_get_builder_meta_keys(), array( '_edit_lock', '_edit_last' ) )
				)
			)
		)
	);
	$sql   = 'meta_key NOT IN (' . implode( ', ', array_fill( 0, count( $exact ), '%s' ) ) . ')';
	$args  = $exact;
	$likes = array();
	foreach ( tsosi_get_builder_meta_prefixes() as $prefix ) {
		$prefix = sanitize_key( (string) $prefix );
		if ( '' === $prefix ) {
			continue;
		}
		$sql    .= ' AND meta_key NOT LIKE %s';
		$like    = $wpdb->esc_like( $prefix ) . '%';
		$likes[] = $like;
		$args[]  = $like;
	}
	return array(
		'sql'   => $sql,
		'args'  => $args,
		'exact' => $exact,
		'likes' => $likes,
	);
}

/**
 * Indexed meta_key predicates equivalent to an exact key or a prefix match.
 *
 * Prefix rules follow tsosi_scan_meta_key_matches_prefix(): optional leading
 * underscores, then the prefix, then end-of-key or "_" / "-".
 *
 * @param string[] $clean_keys Sanitized exact keys.
 * @param string[] $prefixes   Sanitized prefixes.
 * @return array<int,array{sql:string,args:string[]}>
 */
function tsosi_scan_meta_key_clauses( $clean_keys, $prefixes ) {
	global $wpdb;

	$clauses = array();
	$exact   = array();
	foreach ( (array) $clean_keys as $key ) {
		$key = sanitize_key( (string) $key );
		if ( '' !== $key ) {
			$exact[ $key ] = true;
		}
	}
	if ( ! empty( $exact ) ) {
		$keys      = array_keys( $exact );
		$clauses[] = array(
			'sql'  => 'meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ')',
			'args' => $keys,
		);
	}

	foreach ( (array) $prefixes as $prefix ) {
		$prefix = sanitize_key( (string) $prefix );
		if ( '' === $prefix ) {
			continue;
		}
		for ( $lead = 0; $lead <= 12; $lead++ ) {
			$rooted    = str_repeat( '_', $lead ) . $prefix;
			$clauses[] = array(
				'sql'  => 'meta_key = %s',
				'args' => array( $rooted ),
			);
			$escaped   = $wpdb->esc_like( $rooted );
			$clauses[] = array(
				'sql'  => 'meta_key LIKE %s',
				'args' => array( $escaped . '\_%' ),
			);
			$clauses[] = array(
				'sql'  => 'meta_key LIKE %s',
				'args' => array( $escaped . '-%' ),
			);
		}
	}
	return $clauses;
}

/**
 * Whether a stored meta key matches the needles. Returns the sanitized key or ''.
 *
 * @param string   $meta_key   Raw meta key.
 * @param string[] $clean_keys Sanitized exact keys.
 * @param string[] $prefixes   Prefixes.
 * @return string
 */
function tsosi_scan_meta_key_hit( $meta_key, $clean_keys, $prefixes ) {
	$meta_key = sanitize_key( (string) $meta_key );
	if ( '' === $meta_key ) {
		return '';
	}
	if ( in_array( $meta_key, $clean_keys, true ) ) {
		return $meta_key;
	}
	foreach ( $prefixes as $prefix ) {
		if ( tsosi_scan_meta_key_matches_prefix( $meta_key, (string) $prefix ) ) {
			return $meta_key;
		}
	}
	return '';
}

/**
 * User, term, or comment meta rows whose key matches the needles.
 *
 * The WHERE uses the meta_key index. PHP applies the same matcher as before,
 * so a key that only looks similar is still dropped. At most 50000 hits are
 * returned (the previous query stopped after 50000 arbitrary rows).
 *
 * @param string              $kind    user|term|comment.
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array{object_id:int,meta_key:string}>
 */
function tsosi_scan_matching_meta_rows( $kind, $needles ) {
	global $wpdb;

	$keys       = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	$prefixes   = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	$clean_keys = array_values( array_filter( array_map( 'sanitize_key', $keys ) ) );
	$prefixes   = array_values( array_filter( array_map( 'sanitize_key', $prefixes ) ) );
	if ( empty( $clean_keys ) && empty( $prefixes ) ) {
		return array();
	}

	if ( 'user' === $kind ) {
		$table  = esc_sql( $wpdb->usermeta );
		$pk     = esc_sql( 'umeta_id' );
		$id_col = esc_sql( 'user_id' );
	} elseif ( 'term' === $kind ) {
		if ( empty( $wpdb->termmeta ) ) {
			return array();
		}
		$table  = esc_sql( $wpdb->termmeta );
		$pk     = esc_sql( 'meta_id' );
		$id_col = esc_sql( 'term_id' );
	} elseif ( 'comment' === $kind ) {
		if ( empty( $wpdb->commentmeta ) ) {
			return array();
		}
		$table  = esc_sql( $wpdb->commentmeta );
		$pk     = esc_sql( 'meta_id' );
		$id_col = esc_sql( 'comment_id' );
	} else {
		return array();
	}

	static $memo = array();
	$memo_key    = $kind . ':' . md5( (string) wp_json_encode( array( $clean_keys, $prefixes ) ) );
	if ( isset( $memo[ $memo_key ] ) ) {
		return $memo[ $memo_key ];
	}

	$clauses = tsosi_scan_meta_key_clauses( $clean_keys, $prefixes );
	$found   = array();
	$seen    = array();
	$cap     = 50000;

	foreach ( array_chunk( $clauses, 40 ) as $group ) {
		$last   = 0;
		$paging = true;
		do {
			$where_raw = '';
			$args      = array();
			foreach ( $group as $clause ) {
				if ( ! is_array( $clause ) || empty( $clause['sql'] ) || empty( $clause['args'] ) ) {
					continue;
				}
				$fragment = (string) $clause['sql'];
				$piece    = '';
				if ( 'meta_key = %s' === $fragment ) {
					$piece  = 'meta_key = %s';
					$args[] = (string) $clause['args'][0];
				} elseif ( 'meta_key LIKE %s' === $fragment ) {
					$piece  = 'meta_key LIKE %s';
					$args[] = (string) $clause['args'][0];
				} elseif ( 0 === strpos( $fragment, 'meta_key IN (' ) ) {
					$piece = 'meta_key IN (' . implode( ', ', array_fill( 0, count( (array) $clause['args'] ), '%s' ) ) . ')';
					foreach ( (array) $clause['args'] as $arg ) {
						$args[] = (string) $arg;
					}
				}
				if ( '' === $piece ) {
					continue;
				}
				if ( '' === $where_raw ) {
					$where_raw = $piece;
				} else {
					$where_raw .= ' OR ' . $piece;
				}
			}
			if ( '' === $where_raw ) {
				break;
			}
			$where  = $where_raw; // Built only from fixed 'meta_key = %s' / 'LIKE %s' / 'IN (%s…)' fragments; esc_sql() would escape the placeholders.
			$args[] = $last;
			$args[] = 2000;
			$sql    = "SELECT {$pk} AS row_id, {$id_col} AS object_id, meta_key FROM {$table} WHERE ({$where}) AND {$pk} > %d ORDER BY {$pk} ASC LIMIT %d";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table and column names are whitelisted ($wpdb properties or umeta_id/meta_id/user_id/term_id/comment_id); $where holds only fixed %s placeholders built from that clause list (esc_sql() cannot be used: it would escape them).
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );
			if ( ! is_array( $rows ) || empty( $rows ) ) {
				break;
			}
			$new_last = $last;
			foreach ( $rows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				$row_id   = isset( $row['row_id'] ) ? (int) $row['row_id'] : 0;
				$new_last = max( $new_last, $row_id );
				if ( $row_id <= 0 || isset( $seen[ $row_id ] ) ) {
					continue;
				}
				$seen[ $row_id ] = true;
				$object_id       = isset( $row['object_id'] ) ? absint( $row['object_id'] ) : 0;
				$hit             = tsosi_scan_meta_key_hit( isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '', $clean_keys, $prefixes );
				if ( $object_id <= 0 || '' === $hit ) {
					continue;
				}
				$found[] = array(
					'object_id' => $object_id,
					'meta_key'  => $hit, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- result field, not a query argument.
				);
				if ( count( $found ) >= $cap ) {
					$memo[ $memo_key ] = $found;
					return $found;
				}
			}
			if ( $new_last <= $last || count( $rows ) < 2000 ) {
				break;
			}
			$last   = $new_last;
			$paging = count( $found ) < $cap;
		} while ( $paging );
	}

	$memo[ $memo_key ] = $found;
	return $found;
}

/**
 * Load post objects and only the meta the index actually matches.
 *
 * One query reads keys. A second reads builder values that are present.
 * A third reads other values on these posts that can hold a shortcode or block.
 * Returns false when a query failed, so the caller keeps the live fallback.
 *
 * @param int[] $post_ids Post IDs.
 * @return bool
 */
function tsosi_scan_prime_post_meta_light( $post_ids ) {
	global $wpdb;

	$post_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $post_ids ) ) ) );
	$store    = &tsosi_scan_meta_prime_store();
	$store    = array(
		'ids'     => array(),
		'keys'    => array(),
		'builder' => array(),
		'fields'  => array(),
	);
	if ( empty( $post_ids ) ) {
		return true;
	}

	$in      = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
	$key_sql = "SELECT meta_id, post_id, meta_key FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) ORDER BY meta_id ASC";
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- placeholder list is one %d per primed post ID.
	$key_rows = $wpdb->get_results( $wpdb->prepare( $key_sql, ...$post_ids ), ARRAY_A );
	if ( ! is_array( $key_rows ) ) {
		return false;
	}

	$builder_keys = array();
	foreach ( $post_ids as $post_id ) {
		$store['ids'][ $post_id ]     = true;
		$store['keys'][ $post_id ]    = array();
		$store['builder'][ $post_id ] = array();
		$store['fields'][ $post_id ]  = array();
	}
	foreach ( $key_rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$post_id  = isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0;
		$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
		if ( $post_id <= 0 || '' === $meta_key || ! isset( $store['ids'][ $post_id ] ) ) {
			continue;
		}
		if ( ! in_array( $meta_key, $store['keys'][ $post_id ], true ) ) {
			$store['keys'][ $post_id ][] = $meta_key;
		}
		if ( tsosi_is_builder_meta_key( $meta_key ) ) {
			$builder_keys[ $meta_key ] = true;
		}
	}

	$builder_names = array_keys( $builder_keys );
	if ( ! empty( $builder_names ) ) {
		$key_in    = implode( ', ', array_fill( 0, count( $builder_names ), '%s' ) );
		$value_sql = "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$in}) AND meta_key IN ({$key_in}) ORDER BY meta_id ASC";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- IN lists are counted from the primed IDs and the builder keys found on those IDs.
		$value_rows = $wpdb->get_results( $wpdb->prepare( $value_sql, ...array_merge( $post_ids, $builder_names ) ), ARRAY_A );
		if ( ! is_array( $value_rows ) ) {
			$store = array(
				'ids'     => array(),
				'keys'    => array(),
				'builder' => array(),
				'fields'  => array(),
			);
			return false;
		}
		$took = array();
		foreach ( $value_rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$post_id  = isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0;
			$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
			if ( $post_id <= 0 || '' === $meta_key || isset( $took[ $post_id . ':' . $meta_key ] ) ) {
				continue;
			}
			$took[ $post_id . ':' . $meta_key ] = true;
			$value                              = isset( $row['meta_value'] ) ? $row['meta_value'] : '';
			if ( is_serialized( $value ) ) {
				// Only a serialized string is of use here; arrays and objects are skipped without being unserialized.
				$value = is_serialized_string( $value ) ? maybe_unserialize( $value ) : '';
			}
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 500000 ) {
				continue;
			}
			if ( isset( $store['builder'][ $post_id ] ) ) {
				$store['builder'][ $post_id ][] = $value;
			}
		}
	}

	$exclude      = tsosi_scan_builder_meta_sql_exclusion();
	$marker_short = '%' . $wpdb->esc_like( '[' ) . '%';
	$marker_block = '%' . $wpdb->esc_like( '<!--' ) . '%';
	$post_in      = implode( ', ', array_fill( 0, count( $post_ids ), '%d' ) );
	$not_in       = 'meta_key NOT IN (' . implode( ', ', array_fill( 0, count( $exclude['exact'] ), '%s' ) ) . ')'; // Fixed placeholders only; esc_sql() would escape them.
	$like_count   = count( $exclude['likes'] );
	if ( $like_count > 0 ) {
		$not_like  = implode( ' AND ', array_fill( 0, $like_count, 'meta_key NOT LIKE %s' ) );
		$field_sql = "SELECT post_id, meta_key, LEFT(meta_value, 200000) AS meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$post_in}) AND {$not_in} AND {$not_like} AND (meta_value LIKE %s OR meta_value LIKE %s)";
	} else {
		$field_sql = "SELECT post_id, meta_key, LEFT(meta_value, 200000) AS meta_value FROM {$wpdb->postmeta} WHERE post_id IN ({$post_in}) AND {$not_in} AND (meta_value LIKE %s OR meta_value LIKE %s)";
	}
	$field_args = array_merge( $post_ids, $exclude['exact'], $exclude['likes'], array( $marker_short, $marker_block ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value, PluginCheck.Security.DirectDB.UnescapedDBParameter -- IN list and builder exclusion are counted from fixed plugin lists plus the primed post IDs; the interpolated fragments hold only fixed %s/%d placeholders (esc_sql() cannot be used: it would escape them).
	$field_rows = $wpdb->get_results( $wpdb->prepare( $field_sql, ...$field_args ), ARRAY_A );
	if ( ! is_array( $field_rows ) ) {
		$store = array(
			'ids'     => array(),
			'keys'    => array(),
			'builder' => array(),
			'fields'  => array(),
		);
		return false;
	}
	foreach ( $field_rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$post_id  = isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0;
		$meta_key = isset( $row['meta_key'] ) ? (string) $row['meta_key'] : '';
		$value    = isset( $row['meta_value'] ) ? (string) $row['meta_value'] : '';
		if ( $post_id <= 0 || '' === $meta_key || '' === $value || ! isset( $store['fields'][ $post_id ] ) ) {
			continue;
		}
		if ( tsosi_is_builder_meta_key( $meta_key ) || in_array( $meta_key, array( '_edit_lock', '_edit_last' ), true ) ) {
			continue;
		}
		if ( ! function_exists( 'tsosi_scan_digest_text' ) ) {
			$store = array(
				'ids'     => array(),
				'keys'    => array(),
				'builder' => array(),
				'fields'  => array(),
			);
			return false;
		}
		$digest = tsosi_scan_digest_text( $value );
		if ( '' === $digest ) {
			continue;
		}
		$store['fields'][ $post_id ][] = array(
			'key'    => $meta_key,
			'digest' => $digest,
		);
	}

	return true;
}

/**
 * Scan user meta.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_user_meta( $needles ) {
	$prefixes = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	$keys     = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	if ( empty( $prefixes ) && empty( $keys ) ) {
		return array();
	}

	$found = array();
	$ctx   = __( 'User meta', 'tso-stack-inspector' );
	$rows  = tsosi_scan_matching_meta_rows( 'user', $needles );
	if ( empty( $rows ) ) {
		return array();
	}

	$user_ids = array();
	foreach ( $rows as $row ) {
		$user_ids[] = (int) $row['object_id'];
	}
	if ( function_exists( 'cache_users' ) ) {
		cache_users( array_values( array_unique( $user_ids ) ) );
	}

	foreach ( $rows as $row ) {
		$meta_key = (string) $row['meta_key'];
		$user_id  = (int) $row['object_id'];
		$user     = get_userdata( $user_id );
		$label    = $user instanceof WP_User ? $user->user_login : (string) $user_id;
		$found[]  = array(
			'source_type'    => 'user_meta',
			'object_id'      => $user_id,
			'object_label'   => $label,
			'object_subtype' => 'user',
			'match_type'     => 'meta',
			'match_value'    => $meta_key,
			'context'        => $ctx,
			'edit_url'       => admin_url( 'user-edit.php?user_id=' . $user_id ),
		);
	}

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Scan term meta.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_term_meta( $needles ) {
	$prefixes = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	$keys     = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	if ( empty( $prefixes ) && empty( $keys ) ) {
		return array();
	}

	$found = array();
	$ctx   = __( 'Term meta', 'tso-stack-inspector' );
	$rows  = tsosi_scan_matching_meta_rows( 'term', $needles );
	if ( empty( $rows ) ) {
		return array();
	}

	$term_ids = array();
	foreach ( $rows as $row ) {
		$term_ids[] = (int) $row['object_id'];
	}
	get_terms(
		array(
			'taxonomy'   => get_taxonomies(),
			'include'    => array_values( array_unique( $term_ids ) ),
			'hide_empty' => false,
		)
	);

	foreach ( $rows as $row ) {
		$meta_key = (string) $row['meta_key'];
		$term_id  = (int) $row['object_id'];
		$term     = get_term( $term_id );
		$label    = ( $term instanceof WP_Term ) ? $term->name : (string) $term_id;
		$edit     = ( $term instanceof WP_Term )
			? get_edit_term_link( $term, $term->taxonomy )
			: '';
		$found[]  = array(
			'source_type'    => 'term_meta',
			'object_id'      => $term_id,
			'object_label'   => $label,
			'object_subtype' => ( $term instanceof WP_Term ) ? sanitize_key( $term->taxonomy ) : '',
			'match_type'     => 'meta',
			'match_value'    => $meta_key,
			'context'        => $ctx,
			'edit_url'       => is_string( $edit ) ? $edit : '',
		);
	}

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Scan comment meta.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_comment_meta( $needles ) {
	$prefixes = isset( $needles['meta_prefixes'] ) ? (array) $needles['meta_prefixes'] : array();
	$keys     = isset( $needles['meta_keys'] ) ? (array) $needles['meta_keys'] : array();
	if ( empty( $prefixes ) && empty( $keys ) ) {
		return array();
	}

	$found = array();
	$ctx   = __( 'Comment meta', 'tso-stack-inspector' );
	$rows  = tsosi_scan_matching_meta_rows( 'comment', $needles );
	if ( empty( $rows ) ) {
		return array();
	}

	$comment_ids = array();
	foreach ( $rows as $row ) {
		$comment_ids[] = (int) $row['object_id'];
	}
	if ( function_exists( '_prime_comment_caches' ) ) {
		_prime_comment_caches( array_values( array_unique( $comment_ids ) ), false );
	}

	foreach ( $rows as $row ) {
		$meta_key   = (string) $row['meta_key'];
		$comment_id = (int) $row['object_id'];
		$comment    = get_comment( $comment_id );
		$label      = $comment instanceof WP_Comment ? wp_trim_words( (string) $comment->comment_content, 8, '…' ) : (string) $comment_id;
		$found[]    = array(
			'source_type'    => 'comment_meta',
			'object_id'      => $comment_id,
			'object_label'   => $label,
			'object_subtype' => 'comment',
			'match_type'     => 'meta',
			'match_value'    => $meta_key,
			'context'        => $ctx,
			'edit_url'       => admin_url( 'comment.php?action=editcomment&c=' . $comment_id ),
		);
	}

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Scan theme_mods / customizer options for shortcodes and blocks.
 * Scans installed themes (active and inactive), capped, so leftovers in old
 * Customizer data are found. Not stored in the content index (needle-dependent).
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_theme_mods( $needles ) {
	$stylesheets = array();
	$themes      = wp_get_themes();
	$count       = 0;
	foreach ( $themes as $stylesheet => $theme ) {
		if ( ! $theme instanceof WP_Theme ) {
			continue;
		}
		++$count;
		if ( $count > 30 ) {
			break;
		}
		$stylesheets[] = (string) $stylesheet;
	}

	// Always include any theme_mods_{stylesheet} from needles (e.g. beyond the cap).
	$prefixes = isset( $needles['option_prefixes'] ) && is_array( $needles['option_prefixes'] )
		? $needles['option_prefixes']
		: array();
	foreach ( $prefixes as $prefix ) {
		$prefix = (string) $prefix;
		if ( 0 !== strpos( $prefix, 'theme_mods_' ) ) {
			continue;
		}
		$stylesheet = tsosi_sanitize_theme_stylesheet( substr( $prefix, strlen( 'theme_mods_' ) ) );
		if ( '' !== $stylesheet ) {
			$stylesheets[] = $stylesheet;
		}
	}

	$stylesheets = array_values( array_unique( array_filter( $stylesheets ) ) );
	if ( empty( $stylesheets ) ) {
		return array();
	}

	$found = array();
	$ctx   = __( 'Theme mods', 'tso-stack-inspector' );

	foreach ( $stylesheets as $stylesheet ) {
		$mods = get_option( 'theme_mods_' . $stylesheet );
		if ( ! is_array( $mods ) || empty( $mods ) ) {
			continue;
		}
		$blob = tsosi_scan_value_to_blob( $mods );
		if ( '' === $blob || strlen( $blob ) > 500000 ) {
			continue;
		}
		$theme = wp_get_theme( $stylesheet );
		$name  = $theme->exists() ? (string) $theme->get( 'Name' ) : $stylesheet;
		$found = array_merge(
			$found,
			tsosi_scan_blob_rows(
				$blob,
				$needles,
				$name . ' (' . $stylesheet . ')',
				$ctx,
				admin_url( 'customize.php' ),
				'theme_mod'
			)
		);
	}

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Validate a theme stylesheet slug.
 *
 * @param string $stylesheet Theme stylesheet slug.
 * @return string Sanitized slug or empty if theme does not exist.
 */
function tsosi_sanitize_theme_stylesheet( $stylesheet ) {
	$stylesheet = sanitize_text_field( (string) $stylesheet );
	if ( '' === $stylesheet ) {
		return '';
	}
	$theme = wp_get_theme( $stylesheet );
	return $theme->exists() ? $stylesheet : '';
}

/**
 * Match shortcodes/blocks inside one theme (or parent) source file.
 *
 * Used when a plugin is rendered from the theme (e.g. do_shortcode( '[gtranslate]' )
 * in header.php) rather than from a sidebar widget or post content — those call sites
 * never appear in wp_options / posts and were previously invisible to the scanner.
 *
 * @param string              $source     File contents (comments already stripped for PHP).
 * @param string              $label      Relative path label (e.g. functions.php).
 * @param array<string,mixed> $needles    Needles.
 * @param string              $edit_url   Theme editor URL when available.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_theme_template_file_rows( $source, $label, $needles, $edit_url ) {
	$source = is_string( $source ) ? $source : '';
	$label  = sanitize_text_field( (string) $label );
	if ( '' === $source || '' === $label ) {
		return array();
	}

	$shortcodes = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks     = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	$ctx        = __( 'Active theme template', 'tso-stack-inspector' );
	$found      = array();

	foreach ( tsosi_scan_blob_for_shortcodes( $source, $shortcodes ) as $tag ) {
		$found[] = array(
			'source_type'        => 'theme_template',
			'object_id'          => 0,
			'object_label'       => $label,
			'match_type'         => 'shortcode',
			'match_value'        => $tag,
			'active_theme_usage' => true,
			'context'            => $ctx,
			'edit_url'           => $edit_url,
		);
	}

	foreach ( tsosi_scan_blob_for_blocks( $source, $blocks ) as $block ) {
		$found[] = array(
			'source_type'        => 'theme_template',
			'object_id'          => 0,
			'object_label'       => $label,
			'match_type'         => 'block',
			'match_value'        => $block,
			'active_theme_usage' => true,
			'context'            => $ctx,
			'edit_url'           => $edit_url,
		);
	}

	return $found;
}

/**
 * Collect PHP/HTML files under a theme directory (capped, skips node_modules/.git).
 *
 * @param string $dir Absolute theme directory.
 * @return string[] Absolute paths.
 */
function tsosi_scan_collect_theme_template_files( $dir ) {
	$dir = wp_normalize_path( (string) $dir );
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return array();
	}

	$candidates = array();
	$iterator   = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			static function ( $current, $key, $inner ) {
				if ( $inner->hasChildren() ) {
					return ! in_array( $current->getFilename(), array( 'node_modules', '.git', 'vendor' ), true );
				}
				return true;
			}
		),
		RecursiveIteratorIterator::LEAVES_ONLY,
		RecursiveIteratorIterator::CATCH_GET_CHILD
	);

	foreach ( $iterator as $file ) {
		if ( ! $file instanceof SplFileInfo || ! $file->isFile() ) {
			continue;
		}
		$path = $file->getPathname();
		if ( ! preg_match( '/\.(php|html)$/i', $path ) ) {
			continue;
		}
		if ( $file->getSize() > TSOSI_PROFILE_MAX_FILE_BYTES ) {
			continue;
		}
		$candidates[] = wp_normalize_path( $path );
	}

	return tsosi_profile_sort_and_cap_files( $candidates, $dir, TSOSI_PROFILE_MAX_FILES );
}

/**
 * Scan the active theme (and parent, if any) for plugin shortcodes/blocks in template PHP/HTML.
 *
 * Needle-dependent and not stored in the content index — same pattern as theme_mods.
 *
 * @param array<string,mixed> $needles Needles.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_theme_templates( $needles ) {
	$shortcodes = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks     = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	if ( empty( $shortcodes ) && empty( $blocks ) ) {
		return array();
	}

	$theme = wp_get_theme();
	if ( ! $theme->exists() ) {
		return array();
	}

	$roots = array();
	$child = $theme->get_stylesheet_directory();
	if ( is_string( $child ) && is_dir( $child ) ) {
		$roots[ wp_normalize_path( $child ) ] = (string) $theme->get_stylesheet();
	}
	$parent_dir = $theme->get_template_directory();
	if ( is_string( $parent_dir ) && is_dir( $parent_dir ) ) {
		$parent_key = wp_normalize_path( $parent_dir );
		if ( ! isset( $roots[ $parent_key ] ) ) {
			$roots[ $parent_key ] = (string) $theme->get_template();
		}
	}

	$found = array();
	foreach ( $roots as $dir => $stylesheet ) {
		foreach ( tsosi_scan_collect_theme_template_files( $dir ) as $path ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- theme template usage scan.
			$source = file_get_contents( $path );
			if ( ! is_string( $source ) || '' === $source ) {
				continue;
			}
			if ( preg_match( '/\.php$/i', $path ) ) {
				$source = tsosi_profile_strip_php_comments( $source );
			}
			$relative = ltrim( str_replace( $dir, '', wp_normalize_path( $path ) ), '/' );
			if ( '' === $relative ) {
				$relative = basename( $path );
			}
			$edit_url = admin_url(
				'theme-editor.php?file=' . rawurlencode( $relative ) . '&theme=' . rawurlencode( $stylesheet )
			);
			$found    = array_merge(
				$found,
				tsosi_scan_theme_template_file_rows( $source, $relative, $needles, $edit_url )
			);
		}
	}

	return tsosi_scan_dedupe_results( $found );
}

/**
 * Build a theme signature profile (code scan of active theme).
 *
 * @param string $stylesheet Theme stylesheet slug (empty = active).
 * @return array<string,mixed>
 */
function tsosi_build_theme_profile( $stylesheet = '' ) {
	$theme = '' === $stylesheet ? wp_get_theme() : wp_get_theme( $stylesheet );
	if ( ! $theme->exists() ) {
		return array(
			'name'            => '',
			'stylesheet'      => '',
			'shortcodes'      => array(),
			'blocks'          => array(),
			'meta_prefixes'   => array(),
			'option_prefixes' => array(),
		);
	}

	$dir = $theme->get_stylesheet_directory();
	if ( ! is_string( $dir ) || ! is_dir( $dir ) ) {
		return array(
			'name'            => (string) $theme->get( 'Name' ),
			'stylesheet'      => (string) $theme->get_stylesheet(),
			'shortcodes'      => array(),
			'blocks'          => array(),
			'meta_prefixes'   => array(),
			'option_prefixes' => array(),
		);
	}

	$shortcodes = array();
	$blocks     = array();

	// Gather every candidate path first (cheap -- no file reads yet), then sort
	// deterministically and cap, same as tsosi_profile_collect_php_files(). Capping
	// while iterating made the scan depend on filesystem order alone, so a theme
	// with more than TSOSI_PROFILE_MAX_FILES matching files could silently miss
	// add_shortcode()/register_block_type() calls depending only on directory order.
	$candidates = array();
	// Do not descend into node_modules/.git: a themed build tree can hold 100k+ files that
	// were listed (and then discarded by the file cap) on every render of the Theme tab.
	$iterator = new RecursiveIteratorIterator(
		new RecursiveCallbackFilterIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			static function ( $current, $key, $inner ) {
				if ( $inner->hasChildren() ) {
					return ! in_array( $current->getFilename(), array( 'node_modules', '.git' ), true );
				}
				return true;
			}
		),
		RecursiveIteratorIterator::LEAVES_ONLY,
		RecursiveIteratorIterator::CATCH_GET_CHILD
	);
	foreach ( $iterator as $file ) {
		if ( ! $file instanceof SplFileInfo || ! $file->isFile() ) {
			continue;
		}
		$path = $file->getPathname();
		if ( ! preg_match( '/\.(php|jsx?|tsx?)$/i', $path ) ) {
			continue;
		}
		if ( $file->getSize() > TSOSI_PROFILE_MAX_FILE_BYTES ) {
			continue;
		}
		$candidates[] = wp_normalize_path( $path );
	}
	$files = tsosi_profile_sort_and_cap_files( $candidates, $dir, TSOSI_PROFILE_MAX_FILES );

	// Blocks registered purely via a block.json manifest (no matching PHP
	// register_block_type() call -- the modern, recommended pattern) would
	// otherwise never surface. Mirrors tsosi_discover_plugin_blocks().
	foreach ( tsosi_profile_collect_block_json_files( $dir ) as $json_path ) {
		$name = tsosi_profile_block_name_from_json_path( $json_path );
		if ( '' !== $name ) {
			$blocks[] = tsosi_sanitize_block_name( $name );
		}
	}

	foreach ( $files as $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- theme code scan.
		$source = file_get_contents( $path );
		if ( ! is_string( $source ) || '' === $source ) {
			continue;
		}
		// Strip comments/docblocks before scanning -- see tsosi_profile_strip_php_comments()
		// in tsosi-plugin-profile.php. Without this, an *example* tag/block name written in
		// a theme file's own comment (e.g. documenting a filter, or a code sample in a
		// starter theme's readme-in-PHP header) is indistinguishable from a real
		// add_shortcode()/register_block_type() call and gets attributed to the theme. A
		// no-op on .js/.jsx/.tsx sources (no "<?php" tag, so PHP's tokenizer treats the
		// whole file as one inline-HTML token and returns it unchanged).
		$source = tsosi_profile_strip_php_comments( $source );
		if ( preg_match_all( '/add_shortcode\s*\(\s*[\'"]([^\'"]+)[\'"]/', $source, $m ) ) {
			foreach ( $m[1] as $tag ) {
				$tag = tsosi_sanitize_shortcode_tag( (string) $tag );
				if ( '' !== $tag ) {
					$shortcodes[] = $tag;
				}
			}
		}
		if ( preg_match_all( '/register_block_type\s*\(\s*[\'"]([a-z0-9\/_-]+)[\'"]/i', $source, $m2 ) ) {
			foreach ( $m2[1] as $block ) {
				$block = tsosi_sanitize_block_name( (string) $block );
				if ( '' !== $block ) {
					$blocks[] = $block;
				}
			}
		}
		// register_block_type() given a path (to a directory or its block.json) rather
		// than a literal block name -- resolve it to the real name instead of treating
		// the path string itself as a block name (the previous, broader regex did this).
		if ( preg_match_all( '/register_block_type\s*\(\s*[^;]*[\'"]([^\'"]*block\.json)[\'"]/i', $source, $json_refs ) ) {
			foreach ( $json_refs[1] as $json_hint ) {
				$json_path = tsosi_profile_resolve_block_json_path( $path, $json_hint );
				$name      = tsosi_profile_block_name_from_json_path( $json_path );
				if ( '' !== $name ) {
					$blocks[] = tsosi_sanitize_block_name( $name );
				}
			}
		}
	}

	$slug = sanitize_key( str_replace( '-', '_', (string) $theme->get_stylesheet() ) );

	return array(
		'name'            => (string) $theme->get( 'Name' ),
		'stylesheet'      => (string) $theme->get_stylesheet(),
		'shortcodes'      => array_values( array_unique( $shortcodes ) ),
		'blocks'          => array_values( array_unique( $blocks ) ),
		'meta_prefixes'   => '' !== $slug ? array( $slug ) : array(),
		'option_prefixes' => array( 'theme_mods_' . $theme->get_stylesheet() ),
	);
}

/**
 * Compare signatures of two plugins.
 *
 * @param string $plugin_file_a Plugin A basename.
 * @param string $plugin_file_b Plugin B basename.
 * @return array<string,mixed>
 */
function tsosi_compare_plugin_profiles( $plugin_file_a, $plugin_file_b ) {
	$a = tsosi_build_plugin_profile( $plugin_file_a );
	$b = tsosi_build_plugin_profile( $plugin_file_b );

	$fields = array( 'shortcodes', 'blocks', 'meta_prefixes', 'option_prefixes' );
	$out    = array(
		'plugin_a' => array(
			'file' => $plugin_file_a,
			'name' => isset( $a['name'] ) ? (string) $a['name'] : $plugin_file_a,
		),
		'plugin_b' => array(
			'file' => $plugin_file_b,
			'name' => isset( $b['name'] ) ? (string) $b['name'] : $plugin_file_b,
		),
		'shared'   => array(),
		'only_a'   => array(),
		'only_b'   => array(),
	);

	foreach ( $fields as $field ) {
		$set_a                   = isset( $a[ $field ] ) && is_array( $a[ $field ] ) ? $a[ $field ] : array();
		$set_b                   = isset( $b[ $field ] ) && is_array( $b[ $field ] ) ? $b[ $field ] : array();
		$out['shared'][ $field ] = array_values( array_intersect( $set_a, $set_b ) );
		$out['only_a'][ $field ] = array_values( array_diff( $set_a, $set_b ) );
		$out['only_b'][ $field ] = array_values( array_diff( $set_b, $set_a ) );
	}

	return $out;
}

/**
 * Lists wp_options autoload flags that mean "loaded on every request". WordPress 6.6+ also
 * stores on/auto/auto-on (and off/auto-off for the rest); older versions only yes/no.
 *
 * @return string[]
 */
function tsosi_autoload_on_values() {
	if ( function_exists( 'wp_autoload_values_to_autoload' ) ) {
		$values = array_values( array_filter( array_map( 'strval', (array) wp_autoload_values_to_autoload() ) ) );
		if ( ! empty( $values ) ) {
			return $values;
		}
	}
	return array( 'yes' );
}

/**
 * LIKE patterns for the shortcodes/blocks of a needle set.
 *
 * @param array<string,mixed> $needles Needles.
 * @return string[]
 */
function tsosi_scan_db_like_patterns( $needles ) {
	global $wpdb;
	$patterns = array();
	foreach ( array_slice( (array) ( $needles['shortcodes'] ?? array() ), 0, 40 ) as $tag ) {
		$tag = tsosi_sanitize_shortcode_tag( (string) $tag );
		if ( '' !== $tag ) {
			$patterns[] = '%' . $wpdb->esc_like( '[' . $tag ) . '%';
		}
	}
	foreach ( array_slice( (array) ( $needles['blocks'] ?? array() ), 0, 40 ) as $name ) {
		$name = tsosi_sanitize_block_name( (string) $name );
		if ( '' === $name ) {
			continue;
		}
		$patterns[] = '%' . $wpdb->esc_like( 'wp:' . $name ) . '%';
		if ( 0 === strpos( $name, 'core/' ) ) {
			// Core blocks are stored without their namespace ("wp:paragraph").
			$patterns[] = '%' . $wpdb->esc_like( 'wp:' . substr( $name, 5 ) ) . '%';
		}
		if ( false !== strpos( $name, '/' ) ) {
			// Page-builder / JSON storage escapes the slash.
			$patterns[] = '%' . $wpdb->esc_like( 'wp:' . str_replace( '/', '\\/', $name ) ) . '%';
		}
	}
	return array_values( array_unique( $patterns ) );
}

/**
 * Post statuses stored in the site index (same default as tsosi_scan_collect_post_ids()).
 *
 * @return string[]
 */
function tsosi_scan_db_values_indexed_statuses() {
	$settings = tsosi_get_scan_settings();
	$statuses = isset( $settings['post_statuses'] ) && is_array( $settings['post_statuses'] )
		? array_values( array_filter( array_map( 'sanitize_key', $settings['post_statuses'] ) ) )
		: array();
	if ( empty( $statuses ) ) {
		$statuses = array( 'publish' );
	}
	return $statuses;
}

/**
 * SQL that keeps custom-field LIKE off posts the index already digested.
 *
 * @return array{sql:string,args:string[]}
 */
function tsosi_scan_db_values_index_gap_sql() {
	$types    = tsosi_get_scannable_post_types();
	$statuses = tsosi_scan_db_values_indexed_statuses();
	if ( empty( $types ) || empty( $statuses ) ) {
		return array(
			'sql'  => '',
			'args' => array(),
		);
	}
	$type_in   = implode( ',', array_fill( 0, count( $types ), '%s' ) );
	$status_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
	return array(
		'sql'  => "NOT (p.post_type IN ({$type_in}) AND p.post_status IN ({$status_in}))",
		'args' => array_merge( $types, $statuses ),
	);
}

/**
 * Shortcodes/blocks stored outside post_content: custom fields (e.g. ACF WYSIWYG),
 * post excerpts, term descriptions and non-autoload options. These are invisible to the
 * content index, yet they are rendered on the site.
 *
 * When $coverage skips post meta or excerpts, those hits were stored while the index
 * was built (one post batch at a time). This function then only queries the posts
 * that batch did not include.
 *
 * @param array<string,mixed> $needles  Needles.
 * @param array<string,bool>  $coverage skip_postmeta / skip_excerpt when the site index already stored those digests.
 * @return array<int,array<string,mixed>>
 */
function tsosi_scan_db_values( $needles, $coverage = array() ) {
	global $wpdb;

	$coverage   = is_array( $coverage ) ? $coverage : array();
	$shortcodes = isset( $needles['shortcodes'] ) && is_array( $needles['shortcodes'] ) ? $needles['shortcodes'] : array();
	$blocks     = isset( $needles['blocks'] ) && is_array( $needles['blocks'] ) ? $needles['blocks'] : array();
	$patterns   = tsosi_scan_db_like_patterns( $needles );
	if ( empty( $patterns ) ) {
		return array();
	}

	// One LIKE clause per needle pattern; every value is bound through prepare().
	$like_count   = count( $patterns );
	$like_meta    = implode( ' OR ', array_fill( 0, $like_count, 'pm.meta_value LIKE %s' ) );
	$like_excerpt = implode( ' OR ', array_fill( 0, $like_count, 'post_excerpt LIKE %s' ) );
	$like_desc    = implode( ' OR ', array_fill( 0, $like_count, 'description LIKE %s' ) );
	$like_value   = implode( ' OR ', array_fill( 0, $like_count, 'option_value LIKE %s' ) );
	$found        = array();
	$exclude      = tsosi_scan_builder_meta_sql_exclusion();

	// 1. Custom fields. Builder rows are excluded in SQL; they used to be read and discarded.
	// Indexed posts are digested during the index build. The live query then only sees the rest.
	$not_in       = 'pm.meta_key NOT IN (' . implode( ', ', array_fill( 0, count( $exclude['exact'] ), '%s' ) ) . ')';
	$like_count   = count( $exclude['likes'] );
	$exclude_args = array_merge( $exclude['exact'], $exclude['likes'] );
	if ( $like_count > 0 ) {
		$not_like    = implode( ' AND ', array_fill( 0, $like_count, 'pm.meta_key NOT LIKE %s' ) );
		$exclude_sql = $not_in . ' AND ' . $not_like;
	} else {
		$exclude_sql = $not_in;
	}
	$gap_types    = tsosi_get_scannable_post_types();
	$gap_statuses = tsosi_scan_db_values_indexed_statuses();
	if ( ! empty( $coverage['skip_postmeta'] ) && ! empty( $gap_types ) && ! empty( $gap_statuses ) ) {
		$type_in   = implode( ',', array_fill( 0, count( $gap_types ), '%s' ) );
		$status_in = implode( ',', array_fill( 0, count( $gap_statuses ), '%s' ) );
		$meta_sql  = "SELECT pm.post_id, pm.meta_key, LEFT(pm.meta_value, 200000) AS meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type <> 'revision' AND {$exclude_sql} AND ({$like_meta}) AND NOT (p.post_type IN ({$type_in}) AND p.post_status IN ({$status_in})) LIMIT 400";
		$meta_args = array_merge( $exclude_args, $patterns, $gap_types, $gap_statuses );
	} elseif ( ! empty( $coverage['skip_postmeta'] ) ) {
		$meta_sql  = "SELECT pm.post_id, pm.meta_key, LEFT(pm.meta_value, 200000) AS meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE p.post_type <> 'revision' AND {$exclude_sql} AND ({$like_meta}) LIMIT 400";
		$meta_args = array_merge( $exclude_args, $patterns );
	} else {
		$meta_sql  = "SELECT pm.post_id, pm.meta_key, LEFT(pm.meta_value, 200000) AS meta_value FROM {$wpdb->postmeta} pm WHERE {$exclude_sql} AND ({$like_meta}) LIMIT 400";
		$meta_args = array_merge( $exclude_args, $patterns );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- bounded admin-only scan; placeholders generated from fixed plugin lists.
	$rows     = $wpdb->get_results( $wpdb->prepare( $meta_sql, ...$meta_args ), ARRAY_A );
	$meta_ids = array();
	foreach ( (array) $rows as $row ) {
		if ( is_array( $row ) && ! empty( $row['post_id'] ) ) {
			$meta_ids[] = (int) $row['post_id'];
		}
	}
	if ( ! empty( $meta_ids ) && function_exists( '_prime_post_caches' ) ) {
		_prime_post_caches( array_values( array_unique( $meta_ids ) ), false, false );
	}
	foreach ( (array) $rows as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$meta_key = (string) $row['meta_key'];
		if ( tsosi_is_builder_meta_key( $meta_key ) || in_array( $meta_key, array( '_edit_lock', '_edit_last' ), true ) ) {
			continue;
		}
		$post = get_post( (int) $row['post_id'] );
		if ( ! $post instanceof WP_Post || 'revision' === $post->post_type ) {
			continue;
		}
		$blob = tsosi_scan_unescape_json_slashes( (string) $row['meta_value'] );
		$ctx  = __( 'Custom field', 'tso-stack-inspector' ) . ': ' . sanitize_key( $meta_key );
		foreach ( tsosi_scan_blob_for_shortcodes( $blob, $shortcodes ) as $tag ) {
			$found[] = tsosi_scan_make_result( $post, 'shortcode', $tag, $ctx );
		}
		foreach ( tsosi_scan_blob_for_blocks( $blob, $blocks ) as $block ) {
			$found[] = tsosi_scan_make_result( $post, 'block', $block, $ctx );
		}
	}

	// 2. Post excerpts. Statuses already stored on the index are skipped.
	$post_types = tsosi_get_scannable_post_types();
	if ( ! empty( $post_types ) ) {
		$type_in      = implode( ',', array_fill( 0, count( $post_types ), '%s' ) );
		$excerpt_sql  = "SELECT ID, post_excerpt FROM {$wpdb->posts} WHERE post_type IN ({$type_in}) AND post_status NOT IN ('trash','auto-draft') AND ({$like_excerpt}) LIMIT 300";
		$excerpt_args = array_merge( $post_types, $patterns );
		if ( ! empty( $coverage['skip_excerpt'] ) ) {
			$indexed = tsosi_scan_db_values_indexed_statuses();
			if ( ! empty( $indexed ) ) {
				$status_in    = implode( ',', array_fill( 0, count( $indexed ), '%s' ) );
				$excerpt_sql  = "SELECT ID, post_excerpt FROM {$wpdb->posts} WHERE post_type IN ({$type_in}) AND post_status NOT IN ('trash','auto-draft') AND post_status NOT IN ({$status_in}) AND ({$like_excerpt}) LIMIT 300";
				$excerpt_args = array_merge( $post_types, $indexed, $patterns );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- bounded admin-only scan; placeholders generated from fixed lists.
		$rows = $wpdb->get_results( $wpdb->prepare( $excerpt_sql, ...$excerpt_args ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$post = get_post( (int) $row['ID'] );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$ctx = __( 'Post excerpt', 'tso-stack-inspector' );
			foreach ( tsosi_scan_blob_for_shortcodes( (string) $row['post_excerpt'], $shortcodes ) as $tag ) {
				$found[] = tsosi_scan_make_result( $post, 'shortcode', $tag, $ctx );
			}
			foreach ( tsosi_scan_blob_for_blocks( tsosi_scan_unescape_json_slashes( (string) $row['post_excerpt'] ), $blocks ) as $block ) {
				$found[] = tsosi_scan_make_result( $post, 'block', $block, $ctx );
			}
		}
	}

	// 3. Term descriptions (category/tag/custom taxonomy text can render shortcodes).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- bounded admin-only scan; placeholders generated from the fixed pattern list.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT term_id, taxonomy, description FROM {$wpdb->term_taxonomy} WHERE ({$like_desc}) LIMIT 200", ...$patterns ), ARRAY_A );
	foreach ( (array) $rows as $row ) {
		$term = get_term( (int) $row['term_id'], (string) $row['taxonomy'] );
		$link = ( $term instanceof WP_Term ) ? get_edit_term_link( $term->term_id, $term->taxonomy ) : '';
		$name = ( $term instanceof WP_Term ) ? $term->name : '#' . (int) $row['term_id'];
		$hits = array();
		foreach ( tsosi_scan_blob_for_shortcodes( (string) $row['description'], $shortcodes ) as $tag ) {
			$hits[] = array( 'shortcode', $tag );
		}
		foreach ( tsosi_scan_blob_for_blocks( tsosi_scan_unescape_json_slashes( (string) $row['description'] ), $blocks ) as $block ) {
			$hits[] = array( 'block', $block );
		}
		foreach ( $hits as $hit ) {
			$found[] = array(
				'source_type'    => 'term',
				'object_id'      => (int) $row['term_id'],
				'object_label'   => sanitize_text_field( $name ),
				'object_subtype' => sanitize_key( (string) $row['taxonomy'] ),
				'match_type'     => $hit[0],
				'match_value'    => $hit[1],
				'context'        => __( 'Term description', 'tso-stack-inspector' ),
				'edit_url'       => is_string( $link ) ? $link : '',
			);
		}
	}

	// 4. Non-autoloaded options (autoloaded ones are in the content index).
	$autoload_on = tsosi_autoload_on_values();
	$in          = implode( ',', array_fill( 0, count( $autoload_on ), '%s' ) );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- bounded admin-only scan; placeholders generated from fixed lists.
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, LEFT(option_value, 200000) AS option_value FROM {$wpdb->options} WHERE autoload NOT IN ({$in}) AND option_name NOT LIKE %s AND option_name NOT LIKE %s AND ({$like_value}) LIMIT 200", ...array_merge( $autoload_on, array( $wpdb->esc_like( '_transient_' ) . '%', $wpdb->esc_like( '_site_transient_' ) . '%' ), $patterns ) ), ARRAY_A );
	$ctx  = __( 'wp_options (no autoload)', 'tso-stack-inspector' );
	foreach ( (array) $rows as $row ) {
		$name = (string) $row['option_name'];
		if ( tsosi_is_sensitive_storage_option_name( $name ) ) {
			continue;
		}
		$found = array_merge(
			$found,
			tsosi_scan_blob_rows( tsosi_scan_unescape_json_slashes( (string) $row['option_value'] ), $needles, sanitize_text_field( $name ), $ctx, '', 'option' )
		);
	}

	return tsosi_scan_dedupe_results( $found );
}
