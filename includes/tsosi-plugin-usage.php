<?php
/**
 * "Is this plugin still in use?" signals.
 *
 * The content scan (shortcodes, blocks, meta and option prefixes) only proves that
 * *content* still references a plugin. A plugin can be in full use without a single
 * shortcode in any post: it is simply active, it hooks into the front end, it owns a
 * custom post type with published entries, it created its own tables, the theme or
 * another plugin calls its functions, it is a dependency of another plugin, and so on.
 * This file collects those additional traces so the "safe to uninstall" verdict is never
 * given to a plugin that is running.
 *
 * Every collector returns plain signals (see tsosi_usage_signal()) that are merged into
 * the scan risk by tsosi_usage_apply_risk().
 *
 * @package TSO_Stack_Inspector
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Weights and confidence of the verdict. Loaded here so this file never runs without them.
require_once TSOSI_PATH . 'includes/tsosi-usage-verdict.php';

if ( ! defined( 'TSOSI_USAGE_CROSS_TIME_BUDGET' ) ) {
	define( 'TSOSI_USAGE_CROSS_TIME_BUDGET', 6.0 );
}

if ( ! defined( 'TSOSI_USAGE_CROSS_MAX_FILE_BYTES' ) ) {
	define( 'TSOSI_USAGE_CROSS_MAX_FILE_BYTES', 300000 );
}

// Public pages read to look for a plugin's footprint, and the total time allowed for it.
if ( ! defined( 'TSOSI_USAGE_FRONTEND_MAX_URLS' ) ) {
	define( 'TSOSI_USAGE_FRONTEND_MAX_URLS', 12 );
}

if ( ! defined( 'TSOSI_USAGE_FRONTEND_TIME_BUDGET' ) ) {
	define( 'TSOSI_USAGE_FRONTEND_TIME_BUDGET', 15.0 );
}

// Seconds the read of the public pages is reused (same site state, same pages) by the next scan.
if ( ! defined( 'TSOSI_USAGE_FRONTEND_CACHE_TTL' ) ) {
	define( 'TSOSI_USAGE_FRONTEND_CACHE_TTL', 120 );
}

// A non-public content type untouched for this many days is "dormant" (stored data, not live content).
if ( ! defined( 'TSOSI_USAGE_STALE_DAYS' ) ) {
	define( 'TSOSI_USAGE_STALE_DAYS', 730 );
}

/**
 * Build one usage signal.
 *
 * @param string   $id       Stable signal id.
 * @param string   $severity danger|review|info.
 * @param string   $label    Human label (already translated).
 * @param string[] $items    Evidence lines.
 * @param string   $summary  Short reason used in the banner (defaults to the label).
 * @return array<string,mixed>
 */
function tsosi_usage_signal( $id, $severity, $label, $items = array(), $summary = '' ) {
	$items    = array_values( array_unique( array_filter( array_map( 'strval', (array) $items ) ) ) );
	$severity = in_array( $severity, array( 'danger', 'review', 'info' ), true ) ? $severity : 'info';
	$profile  = tsosi_usage_signal_profile( $id, $severity );
	return array(
		'id'       => sanitize_key( $id ),
		'severity' => $severity,
		'weight'   => $profile['weight'],
		'kind'     => $profile['kind'],
		'label'    => $label,
		'summary'  => '' !== $summary ? $summary : $label,
		'items'    => array_slice( $items, 0, 12 ),
		'more'     => max( 0, count( $items ) - 12 ),
	);
}

/**
 * Folder slug (or bare file name for single-file plugins).
 *
 * @param string $plugin_file Plugin basename.
 * @return string
 */
function tsosi_usage_plugin_slug( $plugin_file ) {
	$folder = tsosi_get_plugin_folder_raw( $plugin_file );
	if ( '' !== $folder ) {
		return $folder;
	}
	return basename( (string) $plugin_file, '.php' );
}

/**
 * Resolve the file that defines a callback (closures, "Class::method" strings,
 * [object|class, method] arrays and invokable objects included).
 *
 * @param mixed $callback Callback.
 * @return string Normalized path, or '' when it cannot be resolved.
 */
function tsosi_usage_callback_file( $callback ) {
	try {
		if ( $callback instanceof Closure ) {
			$ref = new ReflectionFunction( $callback );
			return wp_normalize_path( (string) $ref->getFileName() );
		}
		if ( is_string( $callback ) ) {
			if ( false !== strpos( $callback, '::' ) ) {
				$parts = explode( '::', $callback, 2 );
				if ( class_exists( $parts[0], false ) ) {
					$ref = new ReflectionClass( $parts[0] );
					return wp_normalize_path( (string) $ref->getFileName() );
				}
				return '';
			}
			if ( function_exists( $callback ) ) {
				$ref = new ReflectionFunction( $callback );
				return wp_normalize_path( (string) $ref->getFileName() );
			}
			return '';
		}
		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			if ( is_object( $callback[0] ) ) {
				$ref = new ReflectionClass( $callback[0] );
				return wp_normalize_path( (string) $ref->getFileName() );
			}
			if ( is_string( $callback[0] ) && class_exists( $callback[0], false ) ) {
				$ref = new ReflectionClass( $callback[0] );
				return wp_normalize_path( (string) $ref->getFileName() );
			}
			return '';
		}
		if ( is_object( $callback ) ) {
			$ref = new ReflectionClass( $callback );
			return wp_normalize_path( (string) $ref->getFileName() );
		}
	} catch ( Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- an unloadable callback simply cannot be attributed.
		unset( $e );
	}
	return '';
}

/**
 * Whether a path belongs to a bundled third-party library (composer vendor, prefixed
 * vendor copies, node_modules). Those libraries are not the plugin's own API and are
 * often shipped by several plugins at once.
 *
 * @param string $path File path.
 * @return bool
 */
function tsosi_usage_is_vendor_path( $path ) {
	return 1 === preg_match( '~/(?:[a-z0-9_-]*vendors?[a-z0-9_-]*|third[-_]?party|node_modules)/~i', wp_normalize_path( (string) $path ) );
}

/**
 * Namespaces that are shared libraries, not the API of a single plugin.
 * Several plugins bundle the same Composer packages, so a match says nothing about a dependency.
 *
 * @param string $space Namespace such as "Automattic\\Jetpack\\".
 * @return bool
 */
function tsosi_usage_is_shared_namespace( $space ) {
	$space = trim( (string) $space, '\\' );
	if ( '' === $space ) {
		return true;
	}
	if ( 0 === stripos( $space, 'Automattic\\Jetpack' ) ) {
		return true;
	}
	$root    = strtolower( (string) strtok( $space, '\\' ) );
	$generic = array( 'composer', 'symfony', 'psr', 'monolog', 'guzzlehttp', 'illuminate', 'league', 'carbon', 'twig', 'phpmailer', 'firebase', 'doctrine', 'laravel', 'mockery', 'phpunit', 'ramsey', 'react', 'http', 'wpackagist', 'phpseclib', 'defuse', 'paragonie', 'brick', 'egulias', 'masterminds', 'sabberworm', 'pimple', 'stripe', 'google', 'aws', 'guzzle', 'cakephp', 'nesbot', 'intervention', 'mpdf', 'dompdf', 'tecnickcom', 'setasign', 'wp_async_request', 'action_scheduler', 'actionscheduler' );
	return in_array( $root, $generic, true );
}

/**
 * Product family of a plugin: "fileorganizer" for both fileorganizer and fileorganizer-pro.
 * Free/Pro editions ship the same functions, so one is not a dependency of the other.
 *
 * @param string $plugin_file Plugin basename.
 * @return string
 */
function tsosi_usage_plugin_family( $plugin_file ) {
	$slug = strtolower( tsosi_usage_plugin_slug( $plugin_file ) );
	$slug = preg_replace( '/[-_](?:pro|premium|lite|free|plus|business|enterprise|core)$/', '', $slug );
	return (string) preg_replace( '/^(?:pro|premium)[-_]/', '', (string) $slug );
}

/**
 * Static facts read from a plugin's own PHP sources (memoized per request).
 *
 * @param string $plugin_file Plugin basename.
 * @return array<string,mixed>
 */
function tsosi_usage_static_facts( $plugin_file ) {
	static $memo = array();
	if ( isset( $memo[ $plugin_file ] ) ) {
		return $memo[ $plugin_file ];
	}

	$facts = array(
		'post_types'      => array(),
		'taxonomies'      => array(),
		'roles'           => array(),
		'tables'          => array(),
		'cron_hooks'      => array(),
		'tokens'          => array(),
		'namespaces'      => array(),
		'builder_widgets' => array(),
	);

	$files = tsosi_profile_plugin_php_files( $plugin_file );
	$bytes = 0;
	$funcs = array();
	$cls   = array();
	$const = array();
	$poly  = array();

	foreach ( $files as $path ) {
		if ( tsosi_usage_is_vendor_path( $path ) ) {
			continue;
		}
		$content = tsosi_profile_read_file( $path );
		if ( '' === $content ) {
			continue;
		}
		$bytes += strlen( $content );
		if ( $bytes > 16000000 ) {
			break;
		}

		$consts = tsosi_usage_file_consts( $content );

		$facts['post_types'] = array_merge( $facts['post_types'], tsosi_usage_first_arg( $content, 'register_post_type', $consts ) );
		$facts['taxonomies'] = array_merge( $facts['taxonomies'], tsosi_usage_first_arg( $content, 'register_taxonomy', $consts ) );
		$facts['roles']      = array_merge( $facts['roles'], tsosi_usage_first_arg( $content, 'add_role', $consts ) );

		if ( preg_match_all( '/\bwp_(?:next_scheduled|clear_scheduled_hook)\s*\(\s*([\'"])([A-Za-z0-9_\-]+)\1/', $content, $m ) ) {
			$facts['cron_hooks'] = array_merge( $facts['cron_hooks'], $m[2] );
		}
		if ( preg_match_all( '/\bwp_schedule_(?:single_)?event\s*\([^;]{0,160}?([\'"])([A-Za-z0-9_\-]{6,})\1\s*[,)]/', $content, $m ) ) {
			$facts['cron_hooks'] = array_merge( $facts['cron_hooks'], $m[2] );
		}

		$facts['tables'] = array_merge( $facts['tables'], tsosi_usage_tables_from_source( $content ) );

		// Elementor widgets: the widget name is what _elementor_data stores as widgetType.
		if ( false !== strpos( $content, 'Widget_Base' ) && preg_match_all( '/function\s+get_name\s*\(\s*\)\s*(?::\s*\??string\s*)?\{\s*return\s*([\'"])([a-z0-9_-]+)\1/i', $content, $m ) ) {
			$facts['builder_widgets'] = array_merge( $facts['builder_widgets'], $m[2] );
		}

		// Compatibility shims (if ( ! function_exists( 'x' ) ) { function x() {} }) are not this plugin's API.
		if ( preg_match_all( '/!\s*(?:function|class|interface)_exists\s*\(\s*([\'"])([A-Za-z0-9_]+)\1/', $content, $m ) ) {
			$poly = array_merge( $poly, $m[2] );
		}
		// Same for constants that are only defined as a fallback (guarded by defined()).
		if ( preg_match_all( '/!\s*defined\s*\(\s*([\'"])([A-Za-z0-9_]+)\1/', $content, $m ) ) {
			$poly = array_merge( $poly, $m[2] );
		}
		if ( preg_match_all( '/defined\s*\(\s*([\'"])([A-Za-z0-9_]+)\1\s*\)\s*\|\|/', $content, $m ) ) {
			$poly = array_merge( $poly, $m[2] );
		}
		// Public symbols other code could call. Only unambiguous declarations are kept:
		// guarded function_exists()/class_exists() literals, column-0 declarations,
		// namespaces and define()d constants. Methods are deliberately ignored.
		if ( preg_match_all( '/function_exists\s*\(\s*([\'"])([A-Za-z0-9_]{8,})\1/', $content, $m ) ) {
			foreach ( $m[2] as $maybe ) {
				// Only a guarded declaration counts; a bare function_exists() check is a dependency on someone else's code.
				if ( preg_match( '/\bfunction\s+&?\s*' . preg_quote( $maybe, '/' ) . '\s*\(/', $content ) ) {
					$funcs[] = $maybe;
				}
			}
		}
		if ( preg_match_all( '/^function\s+&?\s*([A-Za-z_][A-Za-z0-9_]{7,})\s*\(/m', $content, $m ) ) {
			$funcs = array_merge( $funcs, $m[1] );
		}
		$namespace = '';
		if ( preg_match( '/^\s*namespace\s+([A-Za-z0-9_\\\\]+)\s*;/m', $content, $m ) ) {
			$namespace = $m[1];
			if ( ! tsosi_usage_is_shared_namespace( $namespace ) && ( false !== strpos( $namespace, '\\' ) || strlen( $namespace ) >= 8 ) ) {
				$facts['namespaces'][] = rtrim( $namespace, '\\' ) . '\\';
			}
		}
		if ( '' === $namespace ) {
			if ( preg_match_all( '/^(?:abstract\s+|final\s+)?(?:class|interface|trait)\s+([A-Za-z_][A-Za-z0-9_]*)/m', $content, $m ) ) {
				foreach ( $m[1] as $name ) {
					if ( strlen( $name ) >= 8 || false !== strpos( $name, '_' ) ) {
						$cls[] = $name;
					}
				}
			}
			if ( preg_match_all( '/class_exists\s*\(\s*([\'"])([A-Za-z_][A-Za-z0-9_]{5,})\1/', $content, $m ) ) {
				foreach ( $m[2] as $maybe ) {
					if ( preg_match( '/\b(?:class|interface|trait)\s+' . preg_quote( $maybe, '/' ) . '\b/', $content ) ) {
						$cls[] = $maybe;
					}
				}
			}
		}
		if ( preg_match_all( '/\bdefine\s*\(\s*([\'"])([A-Z][A-Z0-9_]{7,})\1/', $content, $m ) ) {
			$const = array_merge( $const, $m[2] );
		}
	}

	tsosi_profile_memo_flush_sources();

	foreach ( array( 'post_types', 'taxonomies', 'roles', 'cron_hooks', 'builder_widgets' ) as $key ) {
		$facts[ $key ] = array_values( array_unique( $facts[ $key ] ) );
	}
	$facts['namespaces'] = array_values( array_unique( $facts['namespaces'] ) );

	// Polyfills of WordPress/PHP symbols (guarded by function_exists()/class_exists()) are not this plugin's API.
	$funcs = array_diff( $funcs, $poly );
	$cls   = array_diff( $cls, $poly );
	$funcs = array_filter( $funcs, 'tsosi_usage_is_not_core_symbol' );
	$cls   = array_filter( $cls, 'tsosi_usage_is_not_core_symbol' );

	// WordPress/PHP constants (SAVEQUERIES, MB_CASE_UPPER...) are not this plugin's API even when it defines them as a fallback.
	$const = array_diff( $const, $poly );
	$const = array_filter(
		$const,
		static function ( $name ) {
			return 1 !== preg_match( '/^(?:SAVEQUERIES|WPINC|ABSPATH|MB_[A-Z0-9_]+|PHP_[A-Z0-9_]+|JSON_[A-Z0-9_]+|ENT_[A-Z0-9_]+|E_[A-Z0-9_]+|DOING_[A-Z0-9_]+)$/', (string) $name );
		}
	);

	// A token that is just the plugin's own name is not an API (it shows up in name lists and slugs).
	$own_name = preg_replace( '/[^a-z0-9]/', '', strtolower( tsosi_usage_plugin_slug( $plugin_file ) ) );
	$not_own  = static function ( $name ) use ( $own_name ) {
		return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $name ) ) !== $own_name;
	};
	$funcs    = array_filter( $funcs, $not_own );
	$cls      = array_filter( $cls, $not_own );

	$tokens = array_merge( $funcs, $cls, $const );
	$tokens = array_values( array_unique( array_filter( $tokens ) ) );
	// The shortest generic names are the most likely to collide with unrelated code.
	usort(
		$tokens,
		static function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		}
	);
	$facts['tokens'] = array_slice( $tokens, 0, 80 );

	$facts['tables'] = array_values( array_unique( array_filter( $facts['tables'] ) ) );

	$memo[ $plugin_file ] = $facts;
	return $facts;
}

/**
 * Whether a function/class name is NOT defined by WordPress core or PHP itself.
 *
 * @param string $name Function or class name.
 * @return bool
 */
function tsosi_usage_is_not_core_symbol( $name ) {
	$name = (string) $name;
	// Object-cache API: drop-ins (object-cache.php) redefine these core functions, so they are never one plugin's API.
	if ( 1 === preg_match( '/^wp_(?:cache_|using_ext_object_cache$)/', $name ) ) {
		return false;
	}
	try {
		if ( function_exists( $name ) ) {
			$file = ( new ReflectionFunction( $name ) )->getFileName();
		} elseif ( class_exists( $name, false ) || interface_exists( $name, false ) || trait_exists( $name, false ) ) {
			$file = ( new ReflectionClass( $name ) )->getFileName();
		} else {
			return true;
		}
	} catch ( Throwable $e ) {
		return true;
	}
	if ( false === $file ) {
		return false;
	}
	$file = wp_normalize_path( $file );
	// A drop-in in the wp-content root (object-cache.php, advanced-cache.php, db.php) replaces core functions.
	if ( dirname( $file ) === wp_normalize_path( WP_CONTENT_DIR ) ) {
		return false;
	}
	return 0 !== strpos( $file, wp_normalize_path( ABSPATH . 'wp-includes/' ) ) && 0 !== strpos( $file, wp_normalize_path( ABSPATH . 'wp-admin/' ) );
}

/**
 * Constants with a plain string value declared in a source file (class const / define()).
 *
 * @param string $content Source.
 * @return array<string,string>
 */
function tsosi_usage_file_consts( $content ) {
	$consts = array();
	if ( preg_match_all( '/\bconst\s+([A-Z][A-Z0-9_]*)\s*=\s*([\'"])([^\'"\\\\]+)\2\s*;/', $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$consts[ $row[1] ] = $row[3];
		}
	}
	if ( preg_match_all( '/\bdefine\s*\(\s*([\'"])([A-Za-z0-9_]+)\1\s*,\s*([\'"])([^\'"\\\\]*)\3\s*\)/', $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$consts[ $row[2] ] = $row[4];
		}
	}
	return $consts;
}

/**
 * First argument (literal or class constant) of every call to $func_name.
 *
 * @param string               $content  Source.
 * @param string               $func_name Function name.
 * @param array<string,string> $consts   Known constants.
 * @return string[]
 */
function tsosi_usage_first_arg( $content, $func_name, $consts ) {
	$out     = array();
	$pattern = '/\b' . preg_quote( $func_name, '/' ) . '\s*\(\s*(?:([\'"])([A-Za-z0-9_-]+)\1|(?:[A-Za-z_\\\\]+::)?([A-Z][A-Z0-9_]{2,}))/';
	if ( preg_match_all( $pattern, $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			if ( ! empty( $row[2] ) ) {
				$out[] = $row[2];
			} elseif ( ! empty( $row[3] ) && isset( $consts[ $row[3] ] ) ) {
				$out[] = $consts[ $row[3] ];
			}
		}
	}
	return array_values( array_unique( array_map( 'sanitize_key', $out ) ) );
}

/**
 * Table names (without prefix) created or dropped by a source file.
 *
 * @param string $content Source.
 * @return string[]
 */
function tsosi_usage_tables_from_source( $content ) {
	if ( false === stripos( $content, 'CREATE TABLE' ) && false === stripos( $content, 'DROP TABLE' ) ) {
		return array();
	}

	$vars = array();
	if ( preg_match_all( '/\$([A-Za-z_][A-Za-z0-9_]*)\s*=\s*\$(?:this->)?wpdb->(?:base_)?prefix\s*\.\s*([\'"])([a-z0-9_]+)\2/i', $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$vars[ $row[1] ] = strtolower( $row[3] );
		}
	}
	if ( preg_match_all( '/\$(?:this->)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*"?\{\$(?:this->)?wpdb->(?:base_)?prefix\}([a-z0-9_]+)/i', $content, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$vars[ $row[1] ] = strtolower( $row[2] );
		}
	}

	$names = array();
	if ( preg_match_all( '/(?:CREATE\s+TABLE|DROP\s+TABLE)\s+(?:IF\s+(?:NOT\s+)?EXISTS\s+)?(?=(.{0,160}))/is', $content, $m ) ) {
		foreach ( $m[1] as $chunk ) {
			// Anchored at the start of the chunk: the next statement may follow within the window.
			if ( preg_match( '/^\s*`?\{?\$(?:this->)?wpdb->(?:base_)?prefix\}?\s*\.?\s*[\'"]?([a-z0-9_]+)/i', $chunk, $t ) ) {
				$names[] = strtolower( $t[1] );
				continue;
			}
			if ( preg_match( '/^\s*`?\{?\$(?:this->)?([A-Za-z_][A-Za-z0-9_]*)\}?/', $chunk, $t ) && isset( $vars[ $t[1] ] ) ) {
				$names[] = $vars[ $t[1] ];
			}
		}
	}

	$clean = array();
	foreach ( $names as $name ) {
		$name = preg_replace( '/[^a-z0-9_]/', '', (string) $name );
		if ( is_string( $name ) && strlen( $name ) >= 3 ) {
			$clean[] = $name;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * Activation / execution state: active on this site, network-active, active on other
 * sites of the network, paused, or loaded by other code (mu-plugin loader, include).
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_activation( $plugin_file ) {
	$signals = array();

	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$active  = tsosi_is_plugin_active_file( $plugin_file );
	$network = is_multisite() && is_plugin_active_for_network( $plugin_file );

	if ( $network ) {
		$signals[] = tsosi_usage_signal(
			'active',
			'info',
			__( 'Network-active (it is only activated: it must be deactivated before uninstalling)', 'tso-stack-inspector' ),
			array(),
			__( 'network-active', 'tso-stack-inspector' )
		);
	} elseif ( $active ) {
		$signals[] = tsosi_usage_signal(
			'active',
			'info',
			__( 'The plugin is activated (this alone does not mean the site uses it; deactivate it before uninstalling)', 'tso-stack-inspector' ),
			array(),
			__( 'the plugin is active', 'tso-stack-inspector' )
		);
	}

	if ( is_multisite() && ! $network && function_exists( 'get_sites' ) ) {
		$others = array();
		$sites  = get_sites(
			array(
				'fields' => 'ids',
				'number' => 200,
			)
		);
		foreach ( (array) $sites as $site_id ) {
			$site_id = (int) $site_id;
			if ( get_current_blog_id() === $site_id ) {
				continue;
			}
			$list = get_blog_option( $site_id, 'active_plugins', array() );
			if ( is_array( $list ) && in_array( $plugin_file, $list, true ) ) {
				$name     = (string) get_blog_option( $site_id, 'blogname', '' );
				$others[] = ( '' !== $name ? $name : 'site' ) . ' (#' . $site_id . ')';
			}
		}
		if ( ! empty( $others ) ) {
			$signals[] = tsosi_usage_signal(
				'active_other_sites',
				'danger',
				__( 'Active on other sites of this network', 'tso-stack-inspector' ),
				$others,
				__( 'active on other network sites', 'tso-stack-inspector' )
			);
		}
	}

	if ( ! $active && ! $network ) {
		$loaded = tsosi_usage_loaded_files( $plugin_file );
		if ( ! empty( $loaded ) ) {
			$signals[] = tsosi_usage_signal(
				'loaded_by_code',
				'danger',
				__( 'Not activated, but its PHP files are being loaded by other code (mu-plugin, include, loader)', 'tso-stack-inspector' ),
				$loaded,
				__( 'its files are loaded by other code', 'tso-stack-inspector' )
			);
		}
	}

	if ( function_exists( 'wp_paused_plugins' ) ) {
		$paused = wp_paused_plugins()->get_all();
		$slug   = tsosi_usage_plugin_slug( $plugin_file );
		if ( isset( $paused[ $slug ] ) || isset( $paused[ $plugin_file ] ) ) {
			$signals[] = tsosi_usage_signal(
				'paused',
				'review',
				__( 'WordPress paused this plugin after a fatal error', 'tso-stack-inspector' )
			);
		}
	}

	return $signals;
}

/**
 * PHP files of the plugin that were included during this request.
 *
 * @param string $plugin_file Plugin basename.
 * @return string[] Relative paths.
 */
function tsosi_usage_loaded_files( $plugin_file ) {
	$folder = tsosi_get_plugin_folder_raw( $plugin_file );
	$root   = '' === $folder
		? wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) . basename( (string) $plugin_file ) )
		: wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) . $folder . '/' );
	$out    = array();
	foreach ( get_included_files() as $path ) {
		$path = wp_normalize_path( (string) $path );
		if ( 0 === strpos( $path, $root ) ) {
			$out[] = ltrim( substr( $path, strlen( wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) ) ) ), '/' );
			if ( count( $out ) >= 3 ) {
				break;
			}
		}
	}
	return $out;
}

/**
 * Plugins that declare this one as a dependency ("Requires Plugins" header).
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_dependents( $plugin_file ) {
	$slug       = tsosi_usage_plugin_slug( $plugin_file );
	$dependents = array();
	$any_active = false;

	foreach ( tsosi_get_installed_plugins() as $file => $header ) {
		if ( $file === $plugin_file ) {
			continue;
		}
		$requires = isset( $header['RequiresPlugins'] ) ? (string) $header['RequiresPlugins'] : '';
		if ( '' === $requires ) {
			continue;
		}
		$slugs = array_map( 'trim', explode( ',', strtolower( $requires ) ) );
		if ( ! in_array( strtolower( $slug ), $slugs, true ) ) {
			continue;
		}
		$is_active    = tsosi_is_plugin_active_file( $file );
		$any_active   = $any_active || $is_active;
		$name         = isset( $header['Name'] ) ? (string) $header['Name'] : $file;
		$dependents[] = $name . ( $is_active ? '' : ' (' . __( 'inactive', 'tso-stack-inspector' ) . ')' );
	}

	if ( empty( $dependents ) ) {
		return array();
	}

	return array(
		tsosi_usage_signal(
			'dependents',
			$any_active ? 'danger' : 'review',
			__( 'Other plugins declare it as a required dependency', 'tso-stack-inspector' ),
			$dependents,
			__( 'another plugin requires it', 'tso-stack-inspector' )
		),
	);
}

/**
 * Hooks, shortcodes and REST routes the plugin has registered in this request.
 * Only meaningful while the plugin is active (its code is loaded).
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_runtime( $plugin_file ) {
	global $wp_filter;

	if ( '' === tsosi_get_plugin_folder_raw( $plugin_file ) || ! tsosi_is_plugin_active_file( $plugin_file ) ) {
		return array();
	}

	$dir     = wp_normalize_path( trailingslashit( tsosi_get_plugin_dir( $plugin_file ) ) );
	$hooks   = array();
	$ajax    = array();
	$total   = 0;
	$cron    = tsosi_usage_runtime_cron_hooks( $dir );
	$signals = array();

	if ( is_array( $wp_filter ) ) {
		foreach ( $wp_filter as $hook => $wp_hook ) {
			if ( ! $wp_hook instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_hook->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if ( empty( $cb['function'] ) ) {
						continue;
					}
					$file = tsosi_usage_callback_file( $cb['function'] );
					if ( '' === $file || 0 !== strpos( $file, $dir ) ) {
						continue;
					}
					++$total;
					$hook           = (string) $hook;
					$hooks[ $hook ] = isset( $hooks[ $hook ] ) ? $hooks[ $hook ] + 1 : 1;
					if ( 0 === strpos( $hook, 'wp_ajax_nopriv_' ) ) {
						$ajax[] = substr( $hook, strlen( 'wp_ajax_nopriv_' ) );
					}
				}
			}
		}
	}

	if ( $total > 0 ) {
		arsort( $hooks );
		$items = array();
		foreach ( $hooks as $hook => $count ) {
			$items[] = $hook . ' ×' . $count;
		}
		$signals[] = tsosi_usage_signal(
			'hooks',
			'info',
			sprintf(
				/* translators: 1: callbacks, 2: hooks */
				__( 'It has %1$d callback(s) attached to %2$d WordPress hook(s) in this request', 'tso-stack-inspector' ),
				$total,
				count( $hooks )
			),
			$items
		);
	}

	$output_hooks = array_values( array_intersect( array_keys( $hooks ), array( 'the_content', 'the_excerpt', 'get_the_excerpt', 'wp_footer', 'wp_head', 'wp_body_open', 'wp_enqueue_scripts', 'body_class', 'post_class', 'template_redirect', 'comment_form', 'loop_start', 'loop_end', 'pre_get_posts' ) ) );
	if ( ! empty( $output_hooks ) ) {
		$signals[] = tsosi_usage_signal(
			'frontend_hooks',
			'review',
			__( 'It hooks into the output of public pages, so it probably adds something visible to the site (check the home page)', 'tso-stack-inspector' ),
			$output_hooks,
			__( 'it hooks into public page output', 'tso-stack-inspector' )
		);
	}

	if ( ! empty( $ajax ) ) {
		$signals[] = tsosi_usage_signal(
			'ajax_public',
			'info',
			__( 'Public AJAX actions (callable by visitors)', 'tso-stack-inspector' ),
			$ajax
		);
	}

	if ( ! empty( $cron ) ) {
		$signals[] = tsosi_usage_signal(
			'cron',
			'info',
			__( 'Scheduled (WP-Cron) tasks handled by this plugin', 'tso-stack-inspector' ),
			$cron
		);
	}

	$routes = tsosi_usage_runtime_rest_routes( $dir );
	if ( ! empty( $routes ) ) {
		$signals[] = tsosi_usage_signal(
			'rest',
			'info',
			__( 'REST API routes served by this plugin', 'tso-stack-inspector' ),
			$routes
		);
	}

	$widgets = tsosi_usage_runtime_widget_classes( $dir );
	if ( ! empty( $widgets ) ) {
		$signals[] = tsosi_usage_signal(
			'widget_classes',
			'info',
			__( 'Registers widgets', 'tso-stack-inspector' ),
			$widgets
		);
	}

	return $signals;
}

/**
 * Scheduled events whose hook starts with one of the given prefixes.
 *
 * @param string[] $prefixes Hook prefixes.
 * @return string[]
 */
function tsosi_usage_scheduled_hooks( $prefixes ) {
	$cron = _get_cron_array();
	$out  = array();
	if ( ! is_array( $cron ) ) {
		return $out;
	}
	foreach ( $cron as $events ) {
		if ( ! is_array( $events ) ) {
			continue;
		}
		foreach ( array_keys( $events ) as $hook ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( (string) $hook, $prefix ) ) {
					$out[] = (string) $hook;
				}
			}
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Real-use checks for plugins whose use is not visible in content, widgets or public
 * pages: it lives in how the plugin is set up (editor choice per post, avatars per user,
 * automatic backup schedules).
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_known( $plugin_file ) {
	global $wpdb;
	if ( ! tsosi_is_plugin_active_file( $plugin_file ) ) {
		return array();
	}
	$slug    = tsosi_usage_plugin_slug( $plugin_file );
	$signals = array();

	if ( 'classic-editor' === $slug ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
		$posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'classic-editor-remember' AND pm.meta_value = 'classic-editor' AND p.post_status NOT IN ('auto-draft','trash')" );
		$all   = 'classic' === get_option( 'classic-editor-replace', 'classic' );
		if ( $posts > 0 || $all ) {
			$items = array();
			if ( $posts > 0 ) {
				/* translators: %d: number of posts */
				$items[] = sprintf( __( '%d post(s) are saved to be edited with the classic editor', 'tso-stack-inspector' ), $posts );
			}
			if ( $all ) {
				$items[] = __( 'The classic editor is the default editor for the whole site', 'tso-stack-inspector' );
			}
			$signals[] = tsosi_usage_signal(
				'classic_in_use',
				'danger',
				__( 'The classic editor is in use here: without the plugin these posts open in the block editor', 'tso-stack-inspector' ),
				$items,
				__( 'posts are written with the classic editor', 'tso-stack-inspector' )
			);
		}
	}

	if ( 'one-user-avatar' === $slug ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
		$users = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT user_id) FROM {$wpdb->usermeta} WHERE meta_key LIKE '%user\\_avatar' AND meta_value <> ''" );
		if ( $users > 0 ) {
			$signals[] = tsosi_usage_signal(
				'avatars_in_use',
				'danger',
				__( 'Users have avatars set with this plugin: without it they fall back to the default avatar', 'tso-stack-inspector' ),
				array( (string) $users ),
				__( 'users have avatars set with it', 'tso-stack-inspector' )
			);
		}
	}

	if ( 'updraftplus' === $slug ) {
		$files = (string) get_option( 'updraft_interval', 'manual' );
		$db    = (string) get_option( 'updraft_interval_database', 'manual' );
		$plan  = array();
		if ( '' !== $files && 'manual' !== $files ) {
			$plan[] = __( 'files', 'tso-stack-inspector' ) . ': ' . $files;
		}
		if ( '' !== $db && 'manual' !== $db ) {
			$plan[] = __( 'database', 'tso-stack-inspector' ) . ': ' . $db;
		}
		if ( ! empty( $plan ) ) {
			$signals[] = tsosi_usage_signal(
				'backups_scheduled',
				'review',
				__( 'Automatic backups are scheduled. Do not uninstall it if you still need backups', 'tso-stack-inspector' ),
				$plan,
				__( 'automatic backups are scheduled', 'tso-stack-inspector' )
			);
		}
	}

	if ( 'tso-options-tables-cleaner' === $slug ) {
		$hooks = tsosi_usage_scheduled_hooks( array( 'tsootc_', 'tso_options_tables_cleaner' ) );
		if ( ! empty( $hooks ) ) {
			$signals[] = tsosi_usage_signal(
				'cleaning_scheduled',
				'review',
				__( 'Scheduled automatic cleaning is active', 'tso-stack-inspector' ),
				$hooks,
				__( 'scheduled cleaning is active', 'tso-stack-inspector' )
			);
		}
	}

	return $signals;
}

/**
 * Pick the pages to read, taking one from each group in turn so every kind of page
 * (home, latest posts, shop, one entry per content type, archives, page templates) gets
 * represented before the cap is reached.
 *
 * @param array<string,string[]> $groups Group name => URLs, most representative first.
 * @param int                    $max    Maximum number of URLs.
 * @return string[]
 */
function tsosi_usage_frontend_plan( $groups, $max ) {
	$max   = max( 1, (int) $max );
	$plan  = array();
	$seen  = array();
	$more  = true;
	$count = 0;
	for ( $round = 0; $more && $count < $max; $round++ ) {
		$more = false;
		foreach ( (array) $groups as $urls ) {
			$urls = array_values( (array) $urls );
			if ( ! isset( $urls[ $round ] ) ) {
				continue;
			}
			$more = true;
			$url  = (string) $urls[ $round ];
			if ( '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$plan[]       = $url;
			$count        = count( $plan );
			if ( $count >= $max ) {
				break;
			}
		}
	}
	return $plan;
}

/**
 * Candidate public pages grouped by kind. The group order is the priority order.
 *
 * @return array<string,string[]>
 */
function tsosi_usage_frontend_candidates() {
	global $wpdb;

	$groups = array(
		'home'      => array( home_url( '/' ) ),
		'latest'    => array(),
		'shop'      => array(),
		'types'     => array(),
		'archives'  => array(),
		'templates' => array(),
	);

	// Pages that answered 404/410 on a recent scan are left out, so they are not requested (and
	// logged as a 404 by the site) every time.
	$missing = tsosi_front_missing_get();

	// The 2 latest posts and the latest page, asked separately: when pages are newer than the
	// posts, one mixed "latest 2" query would leave every blog post out of the sample.
	foreach ( array(
		'post' => 2,
		'page' => 1,
	) as $type => $limit ) {
		$found = array();
		$ids   = get_posts(
			array(
				'post_type'              => $type,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => $limit + 2,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		foreach ( (array) $ids as $post_id ) {
			$link = get_permalink( (int) $post_id );
			if ( is_string( $link ) && '' !== $link ) {
				$found[] = $link;
			}
		}
		foreach ( array_slice( tsosi_usage_drop_urls( $found, $missing ), 0, $limit ) as $link ) {
			$groups['latest'][] = $link;
		}
	}

	// Shop, cart, checkout and account pages hold most of what a store plugin outputs.
	if ( function_exists( 'wc_get_page_id' ) ) {
		foreach ( array( 'shop', 'cart', 'checkout', 'myaccount' ) as $page ) {
			$page_id = (int) wc_get_page_id( $page );
			$link    = $page_id > 0 ? get_permalink( $page_id ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$groups['shop'][] = $link;
			}
		}
	}

	// One entry (and the archive, when it has one) of every public custom content type.
	$types = get_post_types(
		array(
			'public'   => true,
			'_builtin' => false,
		),
		'names'
	);
	foreach ( array_slice( array_values( (array) $types ), 0, 10 ) as $type ) {
		$entry = get_posts(
			array(
				'post_type'              => $type,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 1,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		if ( empty( $entry ) ) {
			continue;
		}
		$link = get_permalink( (int) $entry[0] );
		if ( is_string( $link ) && '' !== $link ) {
			$groups['types'][] = $link;
		}
		$archive = get_post_type_archive_link( $type );
		if ( is_string( $archive ) && '' !== $archive ) {
			$groups['archives'][] = $archive;
		}
	}

	// One published page for each custom page template in use.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
	$templates = $wpdb->get_col(
		"SELECT MIN(p.ID) FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = '_wp_page_template' AND pm.meta_value NOT IN ('', 'default') AND p.post_type = 'page' AND p.post_status = 'publish' AND p.post_password = '' GROUP BY pm.meta_value LIMIT 10"
	);
	foreach ( (array) $templates as $page_id ) {
		$link = get_permalink( (int) $page_id );
		if ( is_string( $link ) && '' !== $link ) {
			$groups['templates'][] = $link;
		}
	}

	foreach ( $groups as $name => $urls ) {
		$groups[ $name ] = tsosi_usage_drop_urls( $urls, $missing );
	}
	return $groups;
}

/**
 * Remove from a URL list the ones that should not be requested. The home page is never removed.
 *
 * @param string[] $urls Absolute URLs.
 * @param string[] $drop URLs to remove.
 * @return string[]
 */
function tsosi_usage_drop_urls( $urls, $drop ) {
	$home = home_url( '/' );
	return array_values(
		array_filter(
			(array) $urls,
			static function ( $url ) use ( $drop, $home ) {
				return $url === $home || ! in_array( $url, (array) $drop, true );
			}
		)
	);
}

/**
 * Public pages to read when looking for a plugin's footprint.
 *
 * @return string[]
 */
function tsosi_usage_frontend_urls() {
	$urls = tsosi_usage_frontend_plan( tsosi_usage_frontend_candidates(), TSOSI_USAGE_FRONTEND_MAX_URLS );

	/**
	 * Filter the public pages read to detect plugin output.
	 *
	 * @param string[] $urls Absolute URLs of this site.
	 */
	$urls = apply_filters( 'tsosi_usage_frontend_urls', $urls );
	$urls = array_values( array_unique( array_filter( array_map( 'strval', (array) $urls ) ) ) );
	// A filter must not turn this scan into a request to another host: keep this site's own pages only.
	return array_values(
		array_filter(
			$urls,
			static function ( $url ) {
				$host = (string) wp_parse_url( $url, PHP_URL_HOST );
				return tsosi_usage_is_site_host( preg_replace( '/^www\./', '', strtolower( $host ) ) );
			}
		)
	);
}

/**
 * Read a list of pages from this same site, one after another, within a time budget.
 *
 * @param string[] $urls   Pages to read (the first one is always attempted).
 * @param float    $budget Seconds allowed for the whole batch.
 * @return array{html:array<string,string>,failed:int,missing:int,missing_urls:string[],planned:int,skipped:int,complete:bool}
 */
function tsosi_usage_frontend_read( $urls, $budget ) {
	$out     = array(
		'html'         => array(),
		'failed'       => 0,
		'missing'      => 0,
		'missing_urls' => array(),
		'planned'      => count( (array) $urls ),
		'skipped'      => 0,
		'complete'     => false,
	);
	$started = microtime( true );
	foreach ( array_values( (array) $urls ) as $i => $url ) {
		if ( $i > 0 && ( microtime( true ) - $started ) >= $budget ) {
			++$out['skipped'];
			continue;
		}
		$response = wp_remote_get(
			$url,
			array(
				'timeout'             => 6,
				'redirection'         => 3,
				'limit_response_size' => 400000,
				'user-agent'          => 'TSO-Stack-Inspector/' . TSOSI_VERSION,
				'headers'             => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		if ( is_wp_error( $response ) ) {
			++$out['failed'];
			continue;
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		// A published page that answers 404/410 (e.g. a leftover "404" page) is not content a
		// visitor reads: it neither proves nor hides anything, so it does not make the read incomplete.
		if ( 404 === $code || 410 === $code ) {
			++$out['missing'];
			$out['missing_urls'][] = (string) $url;
			continue;
		}
		if ( 200 !== $code ) {
			++$out['failed'];
			continue;
		}
		$body = substr( (string) wp_remote_retrieve_body( $response ), 0, 400000 );
		if ( '' === $body ) {
			++$out['failed'];
			continue;
		}
		$out['html'][ $url ] = str_replace( '\\/', '/', $body );
	}
	// "Complete" means every planned page that exists was read (no timeouts, errors or access denied,
	// none skipped by the time budget): only then can silence be read as absence.
	$out['complete'] = ! empty( $out['html'] ) && 0 === $out['failed'] && 0 === $out['skipped'];
	return $out;
}

/**
 * Fingerprint of what decides the HTML visitors get: the pages read, active plugins and
 * theme, widget placement, theme settings and the latest content edit. A scan right after
 * any of those changes never reuses a previous read.
 *
 * @param string[] $urls Pages that will be read.
 * @return string
 */
function tsosi_usage_frontend_fingerprint( $urls ) {
	global $wpdb;
	$stylesheet = (string) get_stylesheet();
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one cheap aggregate to detect content edits.
	$last_edit = (string) $wpdb->get_var( "SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_status = 'publish'" );
	$state     = array(
		(array) $urls,
		get_option( 'active_plugins', array() ),
		get_site_option( 'active_sitewide_plugins', array() ),
		$stylesheet,
		get_option( 'sidebars_widgets', array() ),
		get_option( 'theme_mods_' . $stylesheet, array() ),
		$last_edit,
		TSOSI_VERSION,
	);
	return md5( (string) wp_json_encode( $state ) );
}

/**
 * Read the pages to sample, or reuse the last complete read when nothing changed.
 *
 * @return array{html:array<string,string>,failed:int,missing:int,missing_urls:string[],planned:int,skipped:int,complete:bool}
 */
function tsosi_usage_frontend_load() {
	$urls = tsosi_usage_frontend_urls();
	$key  = tsosi_usage_frontend_fingerprint( $urls );

	$cached = tsosi_front_cache_read( $key, TSOSI_USAGE_FRONTEND_CACHE_TTL );
	if ( is_array( $cached ) && isset( $cached['html'], $cached['complete'] ) ) {
		return $cached;
	}

	$read = tsosi_usage_frontend_read( $urls, TSOSI_USAGE_FRONTEND_TIME_BUDGET );
	tsosi_front_missing_add( array_diff( $read['missing_urls'], array( home_url( '/' ) ) ) );
	// Only a complete read is worth reusing; a partial one must be retried.
	if ( $read['complete'] ) {
		tsosi_front_cache_write( $key, $read );
	}
	return $read;
}

/**
 * HTML of a sample of the public pages as a visitor receives it (requests to this same
 * site only, nothing is sent to third parties). Read once per request, and reused for a
 * couple of minutes by the next scan while nothing that changes the pages has changed, so
 * scanning several plugins in a row does not request the same pages again and again.
 *
 * @return array{html:array<string,string>,failed:int,missing:int,missing_urls:string[],planned:int,skipped:int,complete:bool}
 */
function tsosi_usage_frontend_snapshot() {
	static $memo = null;
	if ( null === $memo ) {
		$memo = tsosi_usage_frontend_load();
	}
	return $memo;
}

/**
 * Lower "its hooks run on the front end" from review to info when the public pages were
 * read in full and show nothing of the plugin. A partial read proves nothing, so the
 * suspicion stays.
 *
 * @param array<int,array<string,mixed>> $signals  Usage signals.
 * @param array<string,mixed>            $snapshot Result of tsosi_usage_frontend_snapshot().
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_relax_frontend_hooks( $signals, $snapshot ) {
	if ( empty( $snapshot['complete'] ) ) {
		return $signals;
	}
	$ids = wp_list_pluck( $signals, 'id' );
	if ( in_array( 'frontend_rendered', $ids, true ) || in_array( 'frontend_assets', $ids, true ) || in_array( 'frontend_unavailable', $ids, true ) ) {
		return $signals;
	}
	foreach ( $signals as $key => $signal ) {
		if ( isset( $signal['id'] ) && 'frontend_hooks' === $signal['id'] && 'review' === $signal['severity'] ) {
			$signals[ $key ]['severity'] = 'info';
			$signals[ $key ]['weight']   = 0;
			$signals[ $key ]['summary']  = $signals[ $key ]['label'];
		}
	}
	return $signals;
}

/**
 * Remember on which public page a piece of front-end evidence was seen.
 *
 * @param array<string,mixed> $out      Match result (by reference).
 * @param string              $kind     assets|markers|scripts.
 * @param string              $evidence Evidence text.
 * @param string              $path     Page path.
 * @return void
 */
function tsosi_usage_frontend_note( &$out, $kind, $evidence, $path ) {
	$key = $kind . '|' . $evidence;
	if ( ! isset( $out['where'][ $key ] ) ) {
		$out['where'][ $key ] = array();
	}
	if ( count( $out['where'][ $key ] ) < 3 && ! in_array( $path, $out['where'][ $key ], true ) ) {
		$out['where'][ $key ][] = $path;
	}
}

/**
 * Evidence lines with the pages where each one was found.
 *
 * @param array<string,mixed> $hits Result of tsosi_usage_frontend_match().
 * @param string[]            $kinds Kinds to include.
 * @return string[]
 */
function tsosi_usage_frontend_items( $hits, $kinds ) {
	$items = array();
	foreach ( $kinds as $kind ) {
		foreach ( (array) $hits[ $kind ] as $evidence ) {
			$pages   = isset( $hits['where'][ $kind . '|' . $evidence ] ) ? $hits['where'][ $kind . '|' . $evidence ] : array();
			$items[] = $evidence . ( empty( $pages ) ? '' : '  →  ' . implode( ', ', $pages ) );
		}
	}
	return $items;
}

/**
 * Read one public URL of this same site. Only a successful (200) answer is kept.
 *
 * @param string $url Absolute URL.
 * @return string Lowercase body (capped), '' when it could not be read.
 */
function tsosi_usage_endpoint_fetch( $url ) {
	$response = wp_remote_get(
		$url,
		array(
			'timeout'             => 5,
			'redirection'         => 2,
			'limit_response_size' => 200000,
			'user-agent'          => 'TSO-Stack-Inspector/' . TSOSI_VERSION,
		)
	);
	if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
		return '';
	}
	return strtolower( substr( (string) wp_remote_retrieve_body( $response ), 0, 200000 ) );
}

/**
 * Sitemap URLs that robots.txt declares ("Sitemap: ..."), on this same site only.
 *
 * @param string $robots Body of robots.txt.
 * @return string[] Absolute URLs (at most 3).
 */
function tsosi_usage_robots_sitemaps( $robots ) {
	$urls = array();
	if ( preg_match_all( '/^\s*sitemap:\s*(\S+)/im', (string) $robots, $m ) ) {
		foreach ( $m[1] as $url ) {
			$parts = wp_parse_url( (string) $url );
			$host  = isset( $parts['host'] ) ? preg_replace( '/^www\./', '', strtolower( (string) $parts['host'] ) ) : '';
			if ( isset( $parts['scheme'] ) && in_array( $parts['scheme'], array( 'http', 'https' ), true ) && tsosi_usage_is_site_host( (string) $host ) ) {
				$urls[] = (string) $url;
			}
		}
	}
	return array_slice( array_values( array_unique( $urls ) ), 0, 3 );
}

/**
 * Read the public endpoints plugins usually generate (robots.txt, sitemaps, feed) from this
 * same site, asking only for URLs that should exist: the sitemaps robots.txt declares, plus
 * /sitemap.xml; /sitemap_index.xml is a last resort when nothing else answered, so a site
 * that has no such file is not filled with 404s in its log.
 *
 * @return array<string,string> Path => lowercase body (successful responses only).
 */
function tsosi_usage_endpoints_read() {
	$out    = array();
	$robots = tsosi_usage_endpoint_fetch( home_url( '/robots.txt' ) );
	if ( '' !== $robots ) {
		$out['/robots.txt'] = $robots;
	}

	$urls     = tsosi_usage_robots_sitemaps( $robots );
	$fallback = home_url( '/sitemap.xml' );
	if ( ! in_array( $fallback, $urls, true ) ) {
		$urls[] = $fallback;
	}
	$found = false;
	foreach ( $urls as $url ) {
		$body = tsosi_usage_endpoint_fetch( $url );
		if ( '' === $body ) {
			continue;
		}
		$found = true;
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$out[ $path . ( '' === $query ? '' : '?' . $query ) ] = $body;
	}
	if ( ! $found ) {
		$body = tsosi_usage_endpoint_fetch( home_url( '/sitemap_index.xml' ) );
		if ( '' !== $body ) {
			$out['/sitemap_index.xml'] = $body;
		}
	}

	$feed = tsosi_usage_endpoint_fetch( home_url( '/feed/' ) );
	if ( '' !== $feed ) {
		$out['/feed/'] = $feed;
	}
	return $out;
}

/**
 * Public endpoints plugins usually generate (sitemaps, robots.txt, feed), read once per request.
 *
 * @return array<string,string> Path => lowercase body.
 */
function tsosi_usage_endpoints_snapshot() {
	static $memo = null;
	if ( null === $memo ) {
		$memo = tsosi_usage_endpoints_read();
	}
	return $memo;
}

/**
 * Whether a text (slug, name, description) suggests a plugin that generates sitemaps,
 * robots.txt rules or feeds. Includes the Spanish and Catalan words for "site map".
 *
 * @param string $text Text to look at.
 * @return bool
 */
function tsosi_usage_endpoint_text_is_relevant( $text ) {
	return 1 === preg_match( '/sitemap|\bseo\b|robots|\bfeeds?\b|\brss\b|\batom\b|syndicat|\bxml\b|\bmapas?\b|\bmapes?\b/i', str_replace( array( '-', '_' ), ' ', (string) $text ) );
}

/**
 * Whether it is worth reading the public endpoints for this plugin. Most plugins cannot
 * appear there, so they cause no request at all.
 *
 * @param string $plugin_file Plugin basename.
 * @return bool
 */
function tsosi_usage_endpoint_plugin_is_relevant( $plugin_file ) {
	$plugins = tsosi_get_installed_plugins();
	$header  = isset( $plugins[ $plugin_file ] ) && is_array( $plugins[ $plugin_file ] ) ? $plugins[ $plugin_file ] : array();
	$text    = tsosi_usage_plugin_slug( $plugin_file ) . ' ' . ( isset( $header['Name'] ) ? $header['Name'] : '' ) . ' ' . ( isset( $header['Description'] ) ? $header['Description'] : '' );

	/**
	 * Filter whether the public endpoints (robots.txt, sitemaps, feed) are read for a plugin.
	 *
	 * @param bool   $relevant    Whether the plugin looks like a sitemap / SEO / feed plugin.
	 * @param string $plugin_file Plugin basename.
	 */
	return (bool) apply_filters( 'tsosi_usage_endpoint_plugin_is_relevant', tsosi_usage_endpoint_text_is_relevant( $text ), $plugin_file );
}

/**
 * Whether a host is the site's own domain (or a sub/parent domain of it).
 *
 * @param string $host Host name without www.
 * @return bool
 */
function tsosi_usage_is_site_host( $host ) {
	$site = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	if ( '' === $host || '' === $site ) {
		return false;
	}
	return $host === $site || substr( $site, -( strlen( $host ) + 1 ) ) === '.' . $host || substr( $host, -( strlen( $site ) + 1 ) ) === '.' . $site;
}

/**
 * Names that identify a plugin inside the output of an endpoint: the slug, pairs of
 * consecutive slug words (google-sitemap-generator → google-sitemap, sitemap-generator)
 * and the host of its Plugin URI / Author URI.
 *
 * @param string $plugin_file Plugin basename.
 * @return string[]
 */
function tsosi_usage_identity_needles( $plugin_file ) {
	$needles = array();
	$slug    = strtolower( tsosi_usage_plugin_slug( $plugin_file ) );
	$words   = array_values( array_filter( preg_split( '/[-_]+/', $slug ) ) );
	if ( strlen( $slug ) >= 10 ) {
		$needles[] = $slug;
	}
	$last = count( $words ) - 1;
	for ( $n = 0; $n < $last; $n++ ) {
		$pair = $words[ $n ] . '-' . $words[ $n + 1 ];
		if ( strlen( $pair ) >= 10 ) {
			$needles[] = $pair;
		}
	}
	$installed = tsosi_get_installed_plugins();
	foreach ( array( 'PluginURI', 'AuthorURI' ) as $field ) {
		if ( empty( $installed[ $plugin_file ][ $field ] ) ) {
			continue;
		}
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( (string) $installed[ $plugin_file ][ $field ], PHP_URL_HOST ) ) );
		// The site's own domain (a plugin by the site owner) says nothing about usage.
		if ( tsosi_usage_is_site_host( (string) $host ) ) {
			continue;
		}
		if ( strlen( $host ) >= 8 && ! preg_match( '/(?:word[p]ress\.(?:org|com)|github\.com|gitlab\.com|wp\.org|automattic\.com|facebook\.com|twitter\.com|google\.com|youtube\.com)$/', $host ) ) {
			$needles[] = $host;
		}
	}
	return array_values( array_unique( $needles ) );
}

/**
 * Endpoints (sitemap, robots.txt, feed) whose output names this plugin.
 *
 * @param string $plugin_file Plugin basename.
 * @return string[] Evidence lines ("needle  →  /path").
 */
function tsosi_usage_endpoint_hits( $plugin_file ) {
	$items = array();
	if ( ! tsosi_usage_endpoint_plugin_is_relevant( $plugin_file ) ) {
		return $items;
	}
	$needles = tsosi_usage_identity_needles( $plugin_file );
	if ( empty( $needles ) ) {
		return $items;
	}
	foreach ( tsosi_usage_endpoints_snapshot() as $path => $body ) {
		foreach ( $needles as $needle ) {
			if ( false !== strpos( $body, $needle ) ) {
				$items[] = $needle . '  →  ' . $path;
				break;
			}
		}
	}
	return $items;
}

/**
 * Look for a plugin's footprint in the HTML of public pages: files loaded from its
 * folder, class/id names that start with one of its prefixes, and identifiers with its
 * prefixes inside inline scripts.
 *
 * @param array<string,string> $pages    HTML by URL.
 * @param string               $folder   Plugin folder.
 * @param string[]             $prefixes Option/meta/slug prefixes of the plugin.
 * @return array{assets:string[],markers:string[],scripts:string[],where:array<string,string[]>}
 */
function tsosi_usage_frontend_match( $pages, $folder, $prefixes ) {
	$out     = array(
		'assets'  => array(),
		'markers' => array(),
		'scripts' => array(),
		'where'   => array(),
	);
	$folder  = trim( (string) $folder, '/' );
	$generic = array( 'tso', 'widget', 'plugin', 'plugins', 'option', 'options', 'setting', 'settings', 'theme', 'admin', 'post', 'posts', 'page', 'pages', 'form', 'forms', 'email', 'user', 'users', 'site', 'custom', 'data', 'cache', 'image', 'images', 'comment', 'comments', 'menu', 'body', 'header', 'footer', 'content', 'button', 'title', 'text', 'link', 'links', 'media', 'search', 'login', 'main', 'sidebar', 'wp', 'jquery', 'block', 'blocks', 'style', 'script' );
	$alts    = array();
	foreach ( (array) $prefixes as $prefix ) {
		$prefix = trim( sanitize_key( (string) $prefix ), '_-' );
		if ( strlen( $prefix ) < 3 || in_array( $prefix, $generic, true ) ) {
			continue;
		}
		$alts[ $prefix ] = preg_replace( '/(?:\\\\-|_)/', '[_-]', preg_quote( $prefix, '~' ) );
	}

	foreach ( (array) $pages as $page_url => $html ) {
		$html = (string) $html;
		$path = (string) wp_parse_url( (string) $page_url, PHP_URL_PATH );
		$path = '' === $path ? '/' : $path;
		if ( '' !== $folder && preg_match_all( '~/wp-content/plugins/' . preg_quote( $folder, '~' ) . '/[^"\'\s<>)]*~i', $html, $m ) ) {
			foreach ( $m[0] as $asset ) {
				$asset = strtok( $asset, '?' );
				tsosi_usage_frontend_note( $out, 'assets', $asset, $path );
				if ( count( $out['assets'] ) < 5 && ! in_array( $asset, $out['assets'], true ) ) {
					$out['assets'][] = $asset;
				}
			}
		}
		if ( empty( $alts ) ) {
			continue;
		}
		$alt = implode( '|', $alts );
		if ( preg_match_all( '~\b(?:class|id)\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $html, $attrs ) ) {
			foreach ( array_merge( $attrs[1], $attrs[2] ) as $value ) {
				foreach ( preg_split( '/\s+/', (string) $value ) as $token ) {
					if ( '' === $token || ! preg_match( '~^(?:' . $alt . ')(?:[_-]|$)~i', $token ) ) {
						continue;
					}
					// The ids WordPress gives to enqueued scripts and styles ("handle-js",
					// "handle-js-before", "handle-css"...) only say that the plugin loads its files;
					// they are not markup rendered for visitors.
					$bucket = preg_match( '~-(?:js|css)(?:-(?:before|after|extra|translations))?$|-inline-(?:js|css)$~i', $token ) ? 'assets' : 'markers';
					tsosi_usage_frontend_note( $out, $bucket, $token, $path );
					if ( count( $out[ $bucket ] ) < 5 && ! in_array( $token, $out[ $bucket ], true ) ) {
						$out[ $bucket ][] = $token;
					}
				}
			}
		}
		if ( preg_match_all( '~<script\b[^>]*>(.*?)</script>~is', $html, $scripts ) ) {
			foreach ( $scripts[1] as $code ) {
				if ( preg_match( '~(?<![a-z0-9])(?:' . $alt . ')_[a-z0-9_]{3,}~i', (string) $code, $hit ) ) {
					tsosi_usage_frontend_note( $out, 'scripts', $hit[0], $path );
				}
				if ( preg_match( '~(?<![a-z0-9])(?:' . $alt . ')_[a-z0-9_]{3,}~i', (string) $code, $hit ) && count( $out['scripts'] ) < 5 && ! in_array( $hit[0], $out['scripts'], true ) ) {
					$out['scripts'][] = $hit[0];
				}
			}
		}
	}
	return $out;
}

/**
 * Front-end signals: does the public site actually load files or markup from this plugin?
 * This is what catches plugins that add their output with filters and no shortcode or
 * block (share buttons, cookie banners, SEO tags, popups...).
 *
 * @param string   $plugin_file Plugin basename.
 * @param string[] $prefixes    Option/meta/slug prefixes.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_frontend( $plugin_file, $prefixes ) {
	$folder = tsosi_get_plugin_folder_raw( $plugin_file );
	if ( '' === $folder || ! tsosi_is_plugin_active_file( $plugin_file ) ) {
		return array();
	}

	$endpoint_items = tsosi_usage_endpoint_hits( $plugin_file );
	$snapshot       = tsosi_usage_frontend_snapshot();
	if ( empty( $snapshot['html'] ) && empty( $endpoint_items ) ) {
		return array(
			tsosi_usage_signal(
				'frontend_unavailable',
				'review',
				__( 'The public pages could not be read from the server, so front-end usage was NOT verified', 'tso-stack-inspector' ),
				array(),
				__( 'front-end usage not verified', 'tso-stack-inspector' )
			),
		);
	}

	$hits    = tsosi_usage_frontend_match( $snapshot['html'], $folder, $prefixes );
	$signals = array();
	if ( ! empty( $hits['markers'] ) || ! empty( $endpoint_items ) ) {
		$signals[] = tsosi_usage_signal(
			'frontend_rendered',
			'danger',
			__( 'The public pages of the site load files or markup from this plugin, or its generated output (sitemap, robots.txt, feed) is served right now (visitors and crawlers see it)', 'tso-stack-inspector' ),
			array_merge( tsosi_usage_frontend_items( $hits, array( 'markers', 'assets' ) ), $endpoint_items ),
			__( 'the public pages show its output', 'tso-stack-inspector' )
		);
	} elseif ( ! empty( $hits['assets'] ) ) {
		// Only its CSS/JS files are loaded: many plugins load them on every page even when
		// they show nothing there, so this is a reason to check, not proof of use.
		$signals[] = tsosi_usage_signal(
			'frontend_assets',
			'review',
			__( 'The public pages load files (CSS/JS) of this plugin; many plugins do this on every page even when they show nothing there, so check whether anything visible depends on it', 'tso-stack-inspector' ),
			tsosi_usage_frontend_items( $hits, array( 'assets' ) ),
			__( 'the public pages load its files', 'tso-stack-inspector' )
		);
	} elseif ( ! empty( $hits['scripts'] ) ) {
		$signals[] = tsosi_usage_signal(
			'frontend_scripts',
			'review',
			__( 'Inline scripts on the public pages use names of this plugin', 'tso-stack-inspector' ),
			tsosi_usage_frontend_items( $hits, array( 'scripts' ) ),
			__( 'inline scripts on public pages use it', 'tso-stack-inspector' )
		);
	}
	return $signals;
}

/**
 * Scheduled cron hooks whose callbacks live in the plugin directory.
 *
 * @param string $dir Normalized plugin dir with trailing slash.
 * @return string[]
 */
function tsosi_usage_runtime_cron_hooks( $dir ) {
	global $wp_filter;
	$cron = _get_cron_array();
	$out  = array();
	if ( ! is_array( $cron ) ) {
		return $out;
	}
	foreach ( $cron as $events ) {
		if ( ! is_array( $events ) ) {
			continue;
		}
		foreach ( array_keys( $events ) as $hook ) {
			$hook = (string) $hook;
			if ( isset( $out[ $hook ] ) || empty( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $cb ) {
					$file = isset( $cb['function'] ) ? tsosi_usage_callback_file( $cb['function'] ) : '';
					if ( '' !== $file && 0 === strpos( $file, $dir ) ) {
						$out[ $hook ] = $hook;
						break 2;
					}
				}
			}
		}
	}
	return array_values( $out );
}

/**
 * REST routes whose callbacks live in the plugin directory.
 *
 * @param string $dir Normalized plugin dir with trailing slash.
 * @return string[]
 */
function tsosi_usage_runtime_rest_routes( $dir ) {
	if ( ! function_exists( 'rest_get_server' ) ) {
		return array();
	}
	$out = array();
	try {
		$routes = rest_get_server()->get_routes();
	} catch ( Exception $e ) {
		return array();
	}
	foreach ( (array) $routes as $route => $endpoints ) {
		foreach ( (array) $endpoints as $endpoint ) {
			$file = is_array( $endpoint ) && isset( $endpoint['callback'] ) ? tsosi_usage_callback_file( $endpoint['callback'] ) : '';
			if ( '' !== $file && 0 === strpos( $file, $dir ) ) {
				$out[] = (string) $route;
				break;
			}
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * WP_Widget classes registered from the plugin directory (id_base).
 *
 * @param string $dir Normalized plugin dir with trailing slash.
 * @return string[]
 */
function tsosi_usage_runtime_widget_classes( $dir ) {
	global $wp_widget_factory;
	$out = array();
	if ( ! is_object( $wp_widget_factory ) || empty( $wp_widget_factory->widgets ) ) {
		return $out;
	}
	foreach ( $wp_widget_factory->widgets as $widget ) {
		if ( ! is_object( $widget ) ) {
			continue;
		}
		$file = tsosi_usage_callback_file( $widget );
		if ( '' !== $file && 0 === strpos( $file, $dir ) && ! empty( $widget->id_base ) ) {
			$out[] = (string) $widget->id_base;
		}
	}
	return array_values( array_unique( $out ) );
}

/**
 * Remember which plugin registered each custom post type / taxonomy (runtime
 * attribution through the call stack). Only enabled in the admin, where the inspector runs.
 *
 * @return void
 */
function tsosi_usage_capture_register() {
	if ( ! is_admin() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	add_action( 'registered_post_type', 'tsosi_usage_capture_post_type', 10, 1 );
	add_action( 'registered_taxonomy', 'tsosi_usage_capture_taxonomy', 10, 1 );
}

/**
 * Records the plugin that registers a post type.
 *
 * @param string $post_type Post type.
 * @return void
 */
function tsosi_usage_capture_post_type( $post_type ) {
	tsosi_usage_capture_owner( 'post_type', (string) $post_type );
}

/**
 * Records the plugin that registers a taxonomy.
 *
 * @param string $taxonomy Taxonomy.
 * @return void
 */
function tsosi_usage_capture_taxonomy( $taxonomy ) {
	tsosi_usage_capture_owner( 'taxonomy', (string) $taxonomy );
}

/**
 * Store (or read) the registration owner map.
 *
 * @param string $kind post_type|taxonomy.
 * @param string $name Registered name; '' to just return the map.
 * @return array<string,string> Registered name => owner key (plugin folder or theme:slug).
 */
function tsosi_usage_capture_owner( $kind, $name = '' ) {
	static $map = array(
		'post_type' => array(),
		'taxonomy'  => array(),
	);
	if ( '' === $name ) {
		return $map[ $kind ];
	}
	// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- attribution of the registering plugin, never output.
	$frames  = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );
	$plugins = wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) );
	$themes  = wp_normalize_path( trailingslashit( get_theme_root() ) );
	foreach ( $frames as $frame ) {
		if ( empty( $frame['file'] ) ) {
			continue;
		}
		$file = wp_normalize_path( (string) $frame['file'] );
		if ( 0 === strpos( $file, wp_normalize_path( TSOSI_PATH ) ) ) {
			// This inspector registers nothing: never attribute a registration to it.
			continue;
		}
		if ( 0 === strpos( $file, $plugins ) ) {
			$rel                   = substr( $file, strlen( $plugins ) );
			$parts                 = explode( '/', $rel );
			$map[ $kind ][ $name ] = count( $parts ) > 1 ? $parts[0] : basename( $rel, '.php' );
			return $map[ $kind ];
		}
		if ( 0 === strpos( $file, $themes ) ) {
			$rel                   = substr( $file, strlen( $themes ) );
			$parts                 = explode( '/', $rel );
			$map[ $kind ][ $name ] = 'theme:' . $parts[0];
			return $map[ $kind ];
		}
	}
	return $map[ $kind ];
}

/**
 * Summarise the rows of one post type (status, count and last edit per status).
 *
 * Entries that are published, private or scheduled are "live". A type is "dormant" only
 * when WordPress says it is not public and nothing in it has been edited for
 * TSOSI_USAGE_STALE_DAYS: published entries of a public type are served at their own URLs
 * however old they are, and a type that is not registered right now cannot be judged.
 *
 * @param array<int,array<string,mixed>> $rows        Rows with post_status, total and last_modified (GMT).
 * @param object|null                    $type_object Post type object, null when not registered.
 * @param int                            $now         Current timestamp.
 * @return array{live:int,total:int,last:int,dormant:bool,private:bool}
 */
function tsosi_usage_post_type_state( $rows, $type_object, $now ) {
	$live  = 0;
	$total = 0;
	$last  = 0;
	foreach ( (array) $rows as $row ) {
		$count  = (int) $row['total'];
		$total += $count;
		if ( ! in_array( (string) $row['post_status'], array( 'publish', 'private', 'future' ), true ) ) {
			continue;
		}
		$live += $count;
		if ( ! empty( $row['last_modified'] ) ) {
			$time = strtotime( (string) $row['last_modified'] . ' UTC' );
			$last = $time && $time > $last ? $time : $last;
		}
	}
	$non_public = is_object( $type_object ) && empty( $type_object->public ) && empty( $type_object->publicly_queryable );
	$stale      = $last > 0 && ( $now - $last ) > TSOSI_USAGE_STALE_DAYS * DAY_IN_SECONDS;
	return array(
		'live'    => $live,
		'total'   => $total,
		'last'    => $last,
		'dormant' => $live > 0 && $non_public && $stale,
		'private' => $live > 0 && $non_public,
	);
}

/**
 * Evidence line for a post type: name, volume and last edit date.
 *
 * @param string                                                       $type  Post type.
 * @param array{live:int,total:int,last:int,dormant:bool,private:bool} $state State from tsosi_usage_post_type_state().
 * @return string
 */
function tsosi_usage_post_type_line( $type, $state ) {
	$count = $state['live'] > 0 ? $state['live'] : $state['total'];
	$line  = $type . ' (' . $count;
	if ( $state['live'] > 0 && $state['last'] > 0 ) {
		$line .= ' · ' . gmdate( 'Y-m-d', $state['last'] );
	}
	return $line . ')';
}

/**
 * Custom post types and taxonomies owned by the plugin, and how much data they hold.
 *
 * @param string              $plugin_file Plugin basename.
 * @param array<string,mixed> $facts       Static facts.
 * @param string              $owner_key   Registration owner key override (theme:slug).
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_content_types( $plugin_file, $facts, $owner_key = '' ) {
	global $wpdb;

	$slug       = '' !== $owner_key ? $owner_key : tsosi_usage_plugin_slug( $plugin_file );
	$owners     = tsosi_usage_capture_owner( 'post_type' );
	$tax_owners = tsosi_usage_capture_owner( 'taxonomy' );
	$builtin    = get_post_types( array( '_builtin' => true ), 'names' );
	$builtin_tx = get_taxonomies( array( '_builtin' => true ), 'names' );

	$types = (array) $facts['post_types'];
	foreach ( $owners as $type => $owner ) {
		if ( $owner === $slug ) {
			$types[] = $type;
		}
	}
	$taxes = (array) $facts['taxonomies'];
	foreach ( $tax_owners as $tax => $owner ) {
		if ( $owner === $slug ) {
			$taxes[] = $tax;
		}
	}
	$types = array_values( array_diff( array_unique( array_map( 'sanitize_key', $types ) ), (array) $builtin ) );
	$taxes = array_values( array_diff( array_unique( array_map( 'sanitize_key', $taxes ) ), (array) $builtin_tx ) );

	$signals     = array();
	$published   = array();
	$dormant     = array();
	$internal    = array();
	$other       = array();
	$by_type     = array();
	$query_types = array();
	foreach ( $types as $type ) {
		if ( '' !== $type ) {
			$query_types[] = $type;
		}
	}
	if ( ! empty( $query_types ) ) {
		$placeholders = implode( ', ', array_fill( 0, count( $query_types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one grouped read for every custom type of this plugin.
		$grouped = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $placeholders is "%s, %s, ..." sized from count( $query_types ); values are sanitize_key() post types, not request input.
				"SELECT post_type, post_status, COUNT(*) AS total, MAX(post_modified_gmt) AS last_modified FROM {$wpdb->posts} WHERE post_type IN ({$placeholders}) AND post_status NOT IN ('auto-draft') GROUP BY post_type, post_status",
				$query_types
			),
			ARRAY_A
		);
		foreach ( (array) $grouped as $row ) {
			if ( ! is_array( $row ) || empty( $row['post_type'] ) ) {
				continue;
			}
			$by_type[ (string) $row['post_type'] ][] = $row;
		}
	}
	foreach ( $types as $type ) {
		if ( '' === $type ) {
			continue;
		}
		$rows  = isset( $by_type[ $type ] ) ? $by_type[ $type ] : array();
		$state = tsosi_usage_post_type_state( $rows, get_post_type_object( $type ), time() );
		$line  = tsosi_usage_post_type_line( $type, $state );
		if ( $state['live'] > 0 ) {
			if ( $state['dormant'] ) {
				$dormant[] = $line;
			} elseif ( $state['private'] ) {
				$internal[] = $line;
			} else {
				$published[] = $line;
			}
		} elseif ( $state['total'] > 0 ) {
			$other[] = $line;
		}
	}
	if ( ! empty( $published ) ) {
		$signals[] = tsosi_usage_signal(
			'post_types_live',
			'danger',
			__( 'Custom post types with published or private entries (public pages/content depend on it)', 'tso-stack-inspector' ),
			$published,
			__( 'its custom post types have live entries', 'tso-stack-inspector' )
		);
	}
	if ( ! empty( $internal ) ) {
		$signals[] = tsosi_usage_signal(
			'post_types_internal',
			'review',
			__( 'Non-public custom post types with recently edited entries (internal data of the plugin, such as forms or settings: visitors do not see it directly, but it would be orphaned)', 'tso-stack-inspector' ),
			$internal,
			__( 'its custom post types hold recent internal data', 'tso-stack-inspector' )
		);
	}
	if ( ! empty( $dormant ) ) {
		$signals[] = tsosi_usage_signal(
			'post_types_dormant',
			'review',
			__( 'Non-public custom post types whose entries have not been edited for a long time (probably leftover data; check before deleting)', 'tso-stack-inspector' ),
			$dormant,
			__( 'its custom post types hold old entries', 'tso-stack-inspector' )
		);
	}
	if ( ! empty( $other ) ) {
		$signals[] = tsosi_usage_signal(
			'post_types_data',
			'review',
			__( 'Custom post types with drafts/trashed entries (data would be orphaned)', 'tso-stack-inspector' ),
			$other,
			__( 'its custom post types hold data', 'tso-stack-inspector' )
		);
	}

	$tax_data = array();
	foreach ( $taxes as $tax ) {
		if ( '' === $tax ) {
			continue;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s", $tax )
		);
		if ( $count > 0 ) {
			$tax_data[] = $tax . ' (' . $count . ')';
		}
	}
	if ( ! empty( $tax_data ) ) {
		$signals[] = tsosi_usage_signal(
			'taxonomies',
			'review',
			__( 'Custom taxonomies with terms', 'tso-stack-inspector' ),
			$tax_data,
			__( 'it owns taxonomies with terms', 'tso-stack-inspector' )
		);
	}

	return $signals;
}

/**
 * Widgets of the plugin parked in an inactive area. They are not shown on the site, so
 * this is only information: the leftovers can be removed before uninstalling.
 *
 * @param string[] $prefixes Option / widget id_base prefixes.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_inactive_widgets( $prefixes ) {
	$prefixes = array_values( array_filter( array_map( 'sanitize_key', (array) $prefixes ) ) );
	if ( empty( $prefixes ) ) {
		return array();
	}
	$instances = tsosi_scan_inactive_widget_instances( $prefixes );
	if ( empty( $instances ) ) {
		return array();
	}
	return array(
		tsosi_usage_signal(
			'widgets_inactive',
			'info',
			__( 'Widgets of this plugin in the inactive area (not shown on the site; remove them from Appearance → Widgets)', 'tso-stack-inspector' ),
			$instances,
			__( 'it has widgets in the inactive area', 'tso-stack-inspector' )
		),
	);
}

/**
 * Table names on this blog, read once per request.
 *
 * Later checks filter this list in PHP. SHOW TABLES LIKE was repeated for every plugin prefix.
 *
 * @return array<string,string> Lowercase name => name as reported by the database.
 */
function tsosi_usage_known_tables() {
	static $known = null;
	if ( null !== $known ) {
		return $known;
	}
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one SHOW TABLES per request, reused below.
	$rows  = $wpdb->get_col( 'SHOW TABLES' );
	$known = array();
	foreach ( (array) $rows as $table ) {
		$table                         = (string) $table;
		$known[ strtolower( $table ) ] = $table;
	}
	return $known;
}

/**
 * Tables whose name starts with a literal prefix (same result as SHOW TABLES LIKE 'prefix%').
 *
 * @param string $prefix Literal table-name prefix.
 * @return string[]
 */
function tsosi_usage_tables_with_prefix( $prefix ) {
	$prefix = strtolower( (string) $prefix );
	$found  = array();
	if ( '' === $prefix ) {
		return $found;
	}
	foreach ( tsosi_usage_known_tables() as $lower => $original ) {
		if ( 0 === strpos( $lower, $prefix ) ) {
			$found[] = $original;
		}
	}
	return $found;
}

/**
 * Canonical table name when the table exists, otherwise ''.
 *
 * Comparison is case-insensitive, matching the previous SHOW TABLES LIKE check.
 *
 * @param string $table Table name.
 * @return string
 */
function tsosi_usage_table_name( $table ) {
	$known = tsosi_usage_known_tables();
	$lower = strtolower( (string) $table );
	return isset( $known[ $lower ] ) ? $known[ $lower ] : '';
}

/**
 * Database tables created by the plugin (or named after it) that exist and hold rows.
 *
 * @param string              $plugin_file Plugin basename.
 * @param array<string,mixed> $facts       Static facts.
 * @param string[]            $prefixes    Extra name prefixes (option prefixes, slug).
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_tables( $plugin_file, $facts, $prefixes ) {
	global $wpdb;

	$candidates = array();
	foreach ( (array) $facts['tables'] as $name ) {
		$candidates[ $wpdb->prefix . $name ] = true;
		if ( is_multisite() ) {
			$candidates[ $wpdb->base_prefix . $name ] = true;
		}
	}

	$core = array_map( 'strtolower', (array) $wpdb->tables( 'all', true ) );
	foreach ( array_unique( array_filter( array_map( 'sanitize_key', (array) $prefixes ) ) ) as $prefix ) {
		if ( strlen( $prefix ) < 5 ) {
			continue;
		}
		$found = tsosi_usage_tables_with_prefix( $wpdb->prefix . $prefix );
		foreach ( (array) $found as $table ) {
			if ( ! in_array( strtolower( (string) $table ), $core, true ) ) {
				$candidates[ (string) $table ] = true;
			}
		}
	}

	$with_rows = array();
	$empty     = array();
	foreach ( array_keys( $candidates ) as $table ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table ) || in_array( strtolower( (string) $table ), $core, true ) ) {
			continue;
		}
		$exists = tsosi_usage_table_name( (string) $table );
		if ( null === $exists || strtolower( (string) $exists ) !== strtolower( (string) $table ) ) {
			continue;
		}
		// Table name validated above and confirmed by SHOW TABLES.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- bounded admin-only usage check.
		$has_rows = $wpdb->get_var( 'SELECT 1 FROM `' . esc_sql( $table ) . '` LIMIT 1' );
		if ( null !== $has_rows ) {
			$with_rows[] = $table;
		} else {
			$empty[] = $table;
		}
	}

	$signals = array();
	if ( ! empty( $with_rows ) ) {
		$signals[] = tsosi_usage_signal(
			'tables_data',
			'review',
			__( 'Database tables created by this plugin that still contain rows', 'tso-stack-inspector' ),
			$with_rows,
			__( 'its own tables hold data', 'tso-stack-inspector' )
		);
	}
	if ( ! empty( $empty ) ) {
		$signals[] = tsosi_usage_signal(
			'tables_empty',
			'info',
			__( 'Database tables created by this plugin (empty)', 'tso-stack-inspector' ),
			$empty
		);
	}
	return $signals;
}

/**
 * User counts, read once per request. Several plugins ask for the same role totals.
 *
 * @return array<string,mixed>
 */
function tsosi_usage_count_users() {
	static $counts = null;
	if ( null === $counts ) {
		$counts = count_users();
	}
	return is_array( $counts ) ? $counts : array();
}

/**
 * Roles added by the plugin that still have users.
 *
 * @param array<string,mixed> $facts Static facts.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_roles( $facts ) {
	$roles = array_filter( array_map( 'sanitize_key', (array) $facts['roles'] ) );
	if ( empty( $roles ) ) {
		return array();
	}
	$counts = tsosi_usage_count_users();
	$avail  = isset( $counts['avail_roles'] ) && is_array( $counts['avail_roles'] ) ? $counts['avail_roles'] : array();
	$items  = array();
	$users  = false;
	foreach ( $roles as $role ) {
		if ( ! get_role( $role ) ) {
			continue;
		}
		$n = isset( $avail[ $role ] ) ? (int) $avail[ $role ] : 0;
		if ( $n > 0 ) {
			$users = true;
		}
		$items[] = $role . ' (' . $n . ')';
	}
	if ( empty( $items ) ) {
		return array();
	}
	return array(
		tsosi_usage_signal(
			'roles',
			$users ? 'review' : 'info',
			__( 'User roles created by the plugin (number of users)', 'tso-stack-inspector' ),
			$items,
			__( 'users have roles it created', 'tso-stack-inspector' )
		),
	);
}

/**
 * Elementor widgets provided by the plugin that are placed in page-builder data.
 *
 * @param array<string,mixed> $facts Static facts.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_builder_widgets( $facts ) {
	global $wpdb;
	$names = array_filter( array_map( 'sanitize_key', (array) $facts['builder_widgets'] ) );
	if ( empty( $names ) ) {
		return array();
	}
	$items = array();
	foreach ( array_slice( array_unique( $names ), 0, 40 ) as $name ) {
		$like = '%' . $wpdb->esc_like( '"widgetType":"' . $name . '"' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_elementor_data' AND meta_value LIKE %s LIMIT 5",
				$like
			)
		);
		foreach ( (array) $ids as $post_id ) {
			$title   = get_the_title( (int) $post_id );
			$items[] = $name . ' → ' . ( '' !== $title ? $title : '#' . (int) $post_id ) . ' (#' . (int) $post_id . ')';
		}
	}
	if ( empty( $items ) ) {
		return array();
	}
	return array(
		tsosi_usage_signal(
			'builder_widgets',
			'danger',
			__( 'Elementor widgets from this plugin are placed in pages', 'tso-stack-inspector' ),
			$items,
			__( 'its builder widgets are used in pages', 'tso-stack-inspector' )
		),
	);
}

/**
 * Cron events still scheduled for the plugin (static hook names / slug-prefixed hooks).
 * Works for inactive plugins too, where the callbacks are no longer loaded.
 *
 * @param string              $plugin_file Plugin basename.
 * @param array<string,mixed> $facts       Static facts.
 * @param string[]            $prefixes    Slug/option prefixes.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_cron_leftovers( $plugin_file, $facts, $prefixes ) {
	if ( tsosi_is_plugin_active_file( $plugin_file ) ) {
		return array();
	}
	$cron = _get_cron_array();
	if ( ! is_array( $cron ) ) {
		return array();
	}
	$known = array_flip( (array) $facts['cron_hooks'] );
	$heads = array();
	foreach ( (array) $prefixes as $prefix ) {
		$prefix = sanitize_key( $prefix );
		if ( strlen( $prefix ) >= 6 ) {
			$heads[] = $prefix;
		}
	}
	$items = array();
	foreach ( $cron as $events ) {
		if ( ! is_array( $events ) ) {
			continue;
		}
		foreach ( array_keys( $events ) as $hook ) {
			$hook = (string) $hook;
			$hit  = isset( $known[ $hook ] );
			if ( ! $hit ) {
				foreach ( $heads as $head ) {
					if ( 0 === strpos( $hook, $head ) ) {
						$hit = true;
						break;
					}
				}
			}
			if ( $hit ) {
				$items[] = $hook;
			}
		}
	}
	if ( empty( $items ) ) {
		return array();
	}
	return array(
		tsosi_usage_signal(
			'cron_leftover',
			'review',
			__( 'Scheduled WP-Cron events left behind by this plugin', 'tso-stack-inspector' ),
			array_unique( $items ),
			__( 'cron events remain scheduled', 'tso-stack-inspector' )
		),
	);
}

/**
 * Pending Action Scheduler actions that belong to the plugin.
 *
 * @param string[] $prefixes Hook prefixes.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_scheduled_actions( $prefixes ) {
	global $wpdb;
	$table = $wpdb->prefix . 'actionscheduler_actions';
	if ( tsosi_usage_table_name( $table ) !== $table ) {
		return array();
	}
	$items = array();
	foreach ( array_unique( array_filter( array_map( 'sanitize_key', (array) $prefixes ) ) ) as $prefix ) {
		if ( strlen( $prefix ) < 6 ) {
			continue;
		}
		// Table name is built from $wpdb->prefix and confirmed to exist above.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
		$count = (int) $wpdb->get_var(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name comes from $wpdb->prefix and was confirmed to exist above.
			$wpdb->prepare( 'SELECT COUNT(*) FROM `' . esc_sql( $table ) . "` WHERE status = 'pending' AND hook LIKE %s", $wpdb->esc_like( $prefix ) . '%' )
		);
		if ( $count > 0 ) {
			$items[] = $prefix . '* (' . $count . ')';
		}
	}
	if ( empty( $items ) ) {
		return array();
	}
	return array(
		tsosi_usage_signal(
			'scheduled_actions',
			'review',
			__( 'Pending Action Scheduler actions', 'tso-stack-inspector' ),
			$items,
			__( 'it has pending scheduled actions', 'tso-stack-inspector' )
		),
	);
}

/**
 * Pages assigned to a template file shipped by the plugin.
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_page_templates( $plugin_file ) {
	global $wpdb;
	$folder = tsosi_get_plugin_folder_raw( $plugin_file );
	if ( '' === $folder || strlen( $folder ) < 4 ) {
		return array();
	}
	$like = '%' . $wpdb->esc_like( $folder ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- bounded admin-only usage check.
	$ids = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_page_template' AND meta_value LIKE %s LIMIT 10",
			$like
		)
	);
	if ( empty( $ids ) ) {
		return array();
	}
	$items = array();
	foreach ( $ids as $post_id ) {
		$title   = get_the_title( (int) $post_id );
		$items[] = ( '' !== $title ? $title : '#' . (int) $post_id ) . ' (#' . (int) $post_id . ')';
	}
	return array(
		tsosi_usage_signal(
			'page_templates',
			'danger',
			__( 'Pages use a page template provided by this plugin', 'tso-stack-inspector' ),
			$items,
			__( 'pages use its template', 'tso-stack-inspector' )
		),
	);
}

/**
 * Drop-ins, mu-plugins, root .htaccess and data folders that point at the plugin.
 *
 * @param string $plugin_file Plugin basename.
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_collect_environment( $plugin_file ) {
	$slug = tsosi_usage_plugin_slug( $plugin_file );
	if ( strlen( $slug ) < 4 ) {
		return array();
	}
	$needles = array_unique( array( strtolower( $slug ), strtolower( str_replace( '-', '_', $slug ) ) ) );
	$segment = strtolower( (string) strtok( $slug, '-_' ) );
	if ( strlen( $segment ) >= 7 && ! in_array( $segment, array( 'wordpress', 'woocommerce', 'simple', 'custom', 'advanced', 'contact' ), true ) ) {
		$needles[] = $segment;
	}
	$quoted = array();
	foreach ( $needles as $needle ) {
		$quoted[] = preg_quote( $needle, '~' );
	}
	$regex = '~(?<![a-z0-9_])(' . implode( '|', $quoted ) . ')(?![a-z0-9_])~i';

	$signals = array();
	$hits    = array();

	if ( ! function_exists( 'get_dropins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$files = array();
	foreach ( array_keys( (array) get_dropins() ) as $dropin ) {
		$files[ 'wp-content/' . $dropin ] = trailingslashit( WP_CONTENT_DIR ) . $dropin;
	}
	if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
		foreach ( (array) glob( trailingslashit( WPMU_PLUGIN_DIR ) . '*.php' ) as $mu_file ) {
			$files[ 'mu-plugins/' . basename( (string) $mu_file ) ] = (string) $mu_file;
		}
	}
	foreach ( $files as $label => $path ) {
		$raw = tsosi_usage_read_raw( $path, 200000 );
		if ( '' !== $raw && preg_match( $regex, $raw ) ) {
			$hits[] = $label;
		}
	}
	if ( ! empty( $hits ) ) {
		$signals[] = tsosi_usage_signal(
			'dropins_mu',
			'review',
			__( 'A drop-in or mu-plugin references it (it keeps working even if the plugin is deactivated)', 'tso-stack-inspector' ),
			$hits,
			__( 'a drop-in/mu-plugin references it', 'tso-stack-inspector' )
		);
	}

	if ( ! function_exists( 'get_home_path' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}
	$htaccess = trailingslashit( get_home_path() ) . '.htaccess';
	$raw      = tsosi_usage_read_raw( $htaccess, 300000 );
	if ( '' !== $raw && preg_match( $regex, $raw ) ) {
		$signals[] = tsosi_usage_signal(
			'htaccess',
			'review',
			__( 'The root .htaccess contains rules that mention this plugin', 'tso-stack-inspector' ),
			array( '.htaccess' ),
			__( '.htaccess rules mention it', 'tso-stack-inspector' )
		);
	}

	$uploads = wp_upload_dir( null, false );
	$dirs    = array(
		trailingslashit( (string) $uploads['basedir'] ) . $slug,
		trailingslashit( WP_CONTENT_DIR ) . $slug,
		trailingslashit( WP_CONTENT_DIR ) . 'cache/' . $slug,
	);
	$found   = array();
	foreach ( $dirs as $dir ) {
		if ( is_dir( $dir ) ) {
			$found[] = ltrim( str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $dir ) ), '/' );
		}
	}
	if ( ! empty( $found ) ) {
		$signals[] = tsosi_usage_signal(
			'data_dirs',
			'info',
			__( 'Data/cache folders named after the plugin exist on disk', 'tso-stack-inspector' ),
			$found
		);
	}

	return $signals;
}

/**
 * Bounded read of a file (empty string when unreadable or missing).
 *
 * @param string $path  Absolute path.
 * @param int    $bytes Max bytes.
 * @return string
 */
function tsosi_usage_read_raw( $path, $bytes ) {
	if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
		return '';
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bounded local read for detection only.
	$data = file_get_contents( $path, false, null, 0, max( 1, (int) $bytes ) );
	return is_string( $data ) ? $data : '';
}

/**
 * Code that could call into the plugins' public symbols: active theme (and parent),
 * mu-plugins and every other active plugin.
 *
 * @param string[] $exclude_files Plugin basenames to leave out.
 * @return array<int,array<string,string>> Source descriptors (type, label, dir).
 */
function tsosi_usage_corpus_sources( $exclude_files ) {
	$sources = array();

	$seen = array();
	foreach ( array( get_stylesheet(), get_template() ) as $theme_slug ) {
		$theme_slug = (string) $theme_slug;
		if ( '' === $theme_slug || isset( $seen[ $theme_slug ] ) ) {
			continue;
		}
		$seen[ $theme_slug ] = true;
		$theme               = wp_get_theme( $theme_slug );
		$sources[]           = array(
			'type'  => 'theme',
			'label' => __( 'Theme', 'tso-stack-inspector' ) . ': ' . ( $theme->exists() ? (string) $theme->get( 'Name' ) : $theme_slug ),
			'dir'   => trailingslashit( get_theme_root( $theme_slug ) ) . $theme_slug,
			'file'  => '',
		);
	}

	if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
		$sources[] = array(
			'type'  => 'mu',
			'label' => 'mu-plugins',
			'dir'   => WPMU_PLUGIN_DIR,
			'file'  => '',
		);
	}

	$active = (array) get_option( 'active_plugins', array() );
	if ( is_multisite() ) {
		$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
	}
	$installed = tsosi_get_installed_plugins();
	foreach ( array_unique( $active ) as $file ) {
		$file = (string) $file;
		if ( in_array( $file, $exclude_files, true ) || ! isset( $installed[ $file ] ) ) {
			continue;
		}
		$folder = tsosi_get_plugin_folder_raw( $file );
		if ( '' === $folder ) {
			continue;
		}
		$sources[] = array(
			'type'  => 'plugin',
			'label' => __( 'Plugin', 'tso-stack-inspector' ) . ': ' . ( isset( $installed[ $file ]['Name'] ) ? (string) $installed[ $file ]['Name'] : $file ),
			'dir'   => trailingslashit( WP_PLUGIN_DIR ) . $folder,
			'file'  => $file,
		);
	}

	return $sources;
}

/**
 * Search the code of the active theme, mu-plugins and the other active plugins for calls
 * into the target plugins' own functions, classes, namespaces and constants.
 *
 * A "hard" hit is code that uses a symbol directly (it would break or fatal without the
 * plugin). A "soft" hit is a guarded check (function_exists(), defined(), is_plugin_active())
 * or a plain mention of the plugin folder/basename, i.e. an optional integration.
 *
 * @param array<string,array<string,mixed>> $targets Keyed by plugin basename; each has 'facts'.
 * @param float                             $budget  Time budget in seconds.
 * @return array<string,array<string,mixed>> Hits per target: hard[], soft[], partial.
 */
function tsosi_usage_scan_corpus( $targets, $budget = TSOSI_USAGE_CROSS_TIME_BUDGET ) {
	$started = microtime( true );
	$result  = array();
	$regexes = array();

	foreach ( $targets as $file => $target ) {
		$result[ $file ] = array(
			'hard'    => array(),
			'soft'    => array(),
			'partial' => false,
		);
		$facts           = isset( $target['facts'] ) ? $target['facts'] : array();
		$idents          = array();
		$spaces          = array();
		foreach ( (array) ( $facts['tokens'] ?? array() ) as $token ) {
			$idents[] = preg_quote( (string) $token, '~' );
		}
		foreach ( (array) ( $facts['namespaces'] ?? array() ) as $space ) {
			if ( tsosi_usage_is_shared_namespace( $space ) ) {
				continue;
			}
			$spaces[] = preg_quote( (string) $space, '~' );
		}
		$slug     = tsosi_usage_plugin_slug( $file );
		$literals = array();
		if ( strlen( $slug ) >= 5 ) {
			$literals[] = preg_quote( $file, '~' );
		}
		$regexes[ $file ] = array(
			'ident'   => empty( $idents ) ? '' : '~(?<![A-Za-z0-9_\\\\$>:])(' . implode( '|', $idents ) . ')(?![A-Za-z0-9_])~',
			'space'   => empty( $spaces ) ? '' : '~(?<![A-Za-z0-9_])(' . implode( '|', $spaces ) . ')~',
			'literal' => empty( $literals ) ? '' : '~[\'"](' . implode( '|', $literals ) . ')[\'"]~',
		);
	}

	$sources = tsosi_usage_corpus_sources( array_keys( $targets ) );
	foreach ( $sources as $source ) {
		$tree = tsosi_profile_scan_plugin_tree( $source['dir'] );
		foreach ( $tree['php'] as $path ) {
			if ( ( microtime( true ) - $started ) > $budget ) {
				foreach ( array_keys( $result ) as $file ) {
					$result[ $file ]['partial'] = true;
				}
				return $result;
			}
			if ( tsosi_usage_is_vendor_path( $path ) ) {
				continue;
			}
			$raw = tsosi_usage_read_raw( $path, TSOSI_USAGE_CROSS_MAX_FILE_BYTES );
			if ( '' === $raw ) {
				continue;
			}
			$rel = ltrim( substr( wp_normalize_path( $path ), strlen( wp_normalize_path( $source['dir'] ) ) ), '/' );
			foreach ( $regexes as $file => $rx ) {
				if ( '' !== $source['file'] && ( $source['file'] === $file || tsosi_usage_plugin_family( $source['file'] ) === tsosi_usage_plugin_family( $file ) ) ) {
					continue;
				}
				tsosi_usage_match_file( $raw, $rx, $source['label'] . ' — ' . $rel, $result[ $file ] );
			}
		}
	}

	return $result;
}

/**
 * Match one source file against a target's regexes.
 *
 * @param string               $raw    File contents.
 * @param array<string,string> $rx     ident/space/literal regexes.
 * @param string               $where  Label for the hit.
 * @param array<string,mixed>  $result Result bucket (modified).
 * @return void
 */
function tsosi_usage_match_file( $raw, $rx, $where, &$result ) {
	$guard = '/(function_exists|class_exists|interface_exists|method_exists|defined|is_plugin_active|is_plugin_active_for_network|get_option|did_action|has_action|has_filter|shortcode_exists)\s*\(/';

	foreach ( array( 'ident', 'space' ) as $kind ) {
		if ( '' === $rx[ $kind ] || ! preg_match_all( $rx[ $kind ], $raw, $m, PREG_OFFSET_CAPTURE ) ) {
			continue;
		}
		$seen = 0;
		foreach ( $m[1] as $hit ) {
			if ( ++$seen > 20 ) {
				break;
			}
			$offset = (int) $hit[1];
			$start  = strrpos( substr( $raw, 0, $offset ), "\n" );
			$start  = false === $start ? 0 : $start + 1;
			$end    = strpos( $raw, "\n", $offset );
			$line   = substr( $raw, $start, false === $end ? 400 : $end - $start );
			$trim   = ltrim( $line );
			if ( '' === $trim || 0 === strpos( $trim, '//' ) || 0 === strpos( $trim, '#' ) || 0 === strpos( $trim, '*' ) || 0 === strpos( $trim, '/*' ) ) {
				continue;
			}
			// A file that declares the symbol itself bundles its own copy (shared library).
			$token = (string) $hit[0];
			if ( 'space' === $kind ) {
				if ( preg_match( '/namespace\s+' . preg_quote( rtrim( $token, '\\' ), '/' ) . '\b/', $raw ) ) {
					continue;
				}
			} elseif (
				preg_match( '/\b(?:class|interface|trait|function|const)\s+&?\s*' . preg_quote( $token, '/' ) . '\b/', $raw )
				|| preg_match( '/define\s*\(\s*[\'"]' . preg_quote( $token, '/' ) . '[\'"]/', $raw )
			) {
				continue;
			}
			// A name inside quotes is a plain mention (detection maps, option names), not a call.
			$head   = substr( $line, 0, max( 0, $offset - $start ) );
			$quoted = 1 === substr_count( $head, "'" ) % 2 || 1 === substr_count( $head, '"' ) % 2;
			$bucket = ( preg_match( $guard, $line ) || $quoted ) ? 'soft' : 'hard';
			if ( count( $result[ $bucket ] ) < 40 ) {
				$result[ $bucket ][] = $where . ' → ' . $token;
			}
			break;
		}
	}

	if ( '' !== $rx['literal'] && preg_match( $rx['literal'], $raw, $lm ) && count( $result['soft'] ) < 40 ) {
		$result['soft'][] = $where . ' → ' . $lm[1];
	}
}

/**
 * Signals built from corpus hits.
 *
 * @param array<string,mixed> $hits Hits for one plugin (hard, soft, partial).
 * @return array<int,array<string,mixed>>
 */
function tsosi_usage_signals_from_corpus( $hits ) {
	$signals = array();
	if ( ! empty( $hits['hard'] ) ) {
		$signals[] = tsosi_usage_signal(
			'code_hard',
			'danger',
			__( 'The active theme, a mu-plugin or another active plugin calls this plugin\'s functions/classes directly', 'tso-stack-inspector' ),
			$hits['hard'],
			__( 'other code calls its functions/classes', 'tso-stack-inspector' )
		);
	}
	if ( ! empty( $hits['soft'] ) ) {
		$signals[] = tsosi_usage_signal(
			'code_soft',
			'info',
			__( 'Other code mentions it in a guarded check or by folder name (usually an optional integration)', 'tso-stack-inspector' ),
			$hits['soft']
		);
	}
	if ( ! empty( $hits['partial'] ) ) {
		$signals[] = tsosi_usage_signal(
			'code_partial',
			'info',
			__( 'The code cross-check hit its time limit; some files were not read', 'tso-stack-inspector' )
		);
	}
	return $signals;
}

/**
 * Collect every usage signal for one plugin.
 *
 * @param string              $plugin_file Plugin basename.
 * @param array<string,mixed> $args        corpus: precomputed corpus hits (null = compute); prefixes: extra name prefixes.
 * @return array<string,mixed> { signals: array, active: bool, checked: string[], title: string }
 */
function tsosi_usage_collect( $plugin_file, $args = array() ) {
	$plugin_file = tsosi_sanitize_plugin_file( $plugin_file );
	$out         = array(
		'signals'  => array(),
		'active'   => false,
		'coverage' => array(),
		'title'    => __( 'Usage signals found (red/amber ones block uninstalling; grey ones are informational)', 'tso-stack-inspector' ),
		'checked'  => array(),
	);
	if ( '' === $plugin_file ) {
		return $out;
	}

	$facts    = tsosi_usage_static_facts( $plugin_file );
	$prefixes = isset( $args['prefixes'] ) ? (array) $args['prefixes'] : array();
	$slug_us  = sanitize_key( str_replace( '-', '_', tsosi_usage_plugin_slug( $plugin_file ) ) );
	if ( strlen( $slug_us ) >= 5 ) {
		$prefixes[] = $slug_us;
	}

	$signals = array();
	$signals = array_merge( $signals, tsosi_usage_collect_activation( $plugin_file ) );
	$signals = array_merge( $signals, tsosi_usage_collect_runtime( $plugin_file ) );
	$signals = array_merge( $signals, tsosi_usage_collect_known( $plugin_file ) );
	$front   = tsosi_usage_collect_frontend( $plugin_file, $prefixes );
	$signals = array_merge( $signals, $front );
	// Hooking into page output only suggests visible output. When the public pages were
	// read in full and show nothing of this plugin, that suspicion is refuted: keep it as information.
	if ( tsosi_is_plugin_active_file( $plugin_file ) ) {
		$signals = tsosi_usage_relax_frontend_hooks( $signals, tsosi_usage_frontend_snapshot() );
	}
	$signals = array_merge( $signals, tsosi_usage_collect_dependents( $plugin_file ) );
	$signals = array_merge( $signals, tsosi_usage_collect_content_types( $plugin_file, $facts ) );
	$signals = array_merge( $signals, tsosi_usage_collect_tables( $plugin_file, $facts, $prefixes ) );
	$signals = array_merge( $signals, tsosi_usage_collect_roles( $facts ) );
	$signals = array_merge( $signals, tsosi_usage_collect_builder_widgets( $facts ) );
	$signals = array_merge( $signals, tsosi_usage_collect_inactive_widgets( $prefixes ) );
	$signals = array_merge( $signals, tsosi_usage_collect_cron_leftovers( $plugin_file, $facts, $prefixes ) );
	$signals = array_merge( $signals, tsosi_usage_collect_scheduled_actions( $prefixes ) );
	$signals = array_merge( $signals, tsosi_usage_collect_page_templates( $plugin_file ) );
	$signals = array_merge( $signals, tsosi_usage_collect_environment( $plugin_file ) );

	if ( isset( $args['corpus'] ) && is_array( $args['corpus'] ) ) {
		$hits = $args['corpus'];
	} else {
		$scan = tsosi_usage_scan_corpus( array( $plugin_file => array( 'facts' => $facts ) ) );
		$hits = isset( $scan[ $plugin_file ] ) ? $scan[ $plugin_file ] : array();
	}
	$signals = array_merge( $signals, tsosi_usage_signals_from_corpus( $hits ) );

	// What was actually looked at: a clean result is only as good as its coverage.
	$front_cover = 'na';
	if ( tsosi_is_plugin_active_file( $plugin_file ) ) {
		$snapshot    = tsosi_usage_frontend_snapshot();
		$front_cover = ! empty( $snapshot['complete'] ) ? 'complete' : 'partial';
	}
	$out['coverage'] = array(
		'front' => $front_cover,
		'code'  => ! empty( $hits['partial'] ) ? 'partial' : 'complete',
	);

	$order = array(
		'danger' => 0,
		'review' => 1,
		'info'   => 2,
	);
	usort(
		$signals,
		static function ( $a, $b ) use ( $order ) {
			return $order[ $a['severity'] ] - $order[ $b['severity'] ];
		}
	);

	$out['signals'] = $signals;
	$out['active']  = tsosi_is_plugin_active_file( $plugin_file );
	$out['checked'] = array(
		__( 'activation state (site, network, other sites, loaded by code)', 'tso-stack-inspector' ),
		__( 'hooks, cron, REST routes and widgets in memory', 'tso-stack-inspector' ),
		__( 'files and markup of the plugin in the HTML of a sample of public pages (home, latest posts, shop pages, one entry and archive per content type, one page per template)', 'tso-stack-inspector' ),
		__( 'dependencies declared by other plugins', 'tso-stack-inspector' ),
		__( 'custom post types, taxonomies and roles with data', 'tso-stack-inspector' ),
		__( 'own database tables and pending scheduled actions', 'tso-stack-inspector' ),
		__( 'page templates and builder widgets placed in pages', 'tso-stack-inspector' ),
		__( 'drop-ins, mu-plugins, .htaccess and data folders', 'tso-stack-inspector' ),
		__( 'calls from the active theme, mu-plugins and other active plugins', 'tso-stack-inspector' ),
	);
	return $out;
}

/**
 * Merge usage signals into a scan risk. A plugin that is running, or that other code or
 * content depends on, is never reported as "safe to uninstall".
 *
 * Danger signals always block. Review signals never escalate to danger by themselves; their
 * summed weight only sets the priority of the review and the order of the reasons. The
 * result also carries how much to trust the verdict (confidence) and why.
 *
 * @param array<string,mixed> $risk  Risk from tsosi_scan_assess_risk().
 * @param array<string,mixed> $usage Result of tsosi_usage_collect().
 * @return array<string,mixed>
 */
function tsosi_usage_apply_risk( $risk, $usage ) {
	$signals    = isset( $usage['signals'] ) && is_array( $usage['signals'] ) ? $usage['signals'] : array();
	$coverage   = isset( $usage['coverage'] ) && is_array( $usage['coverage'] ) ? $usage['coverage'] : array();
	$base_level = isset( $risk['level'] ) ? (string) $risk['level'] : 'safe';
	$danger     = array();
	$review     = array();
	foreach ( $signals as $signal ) {
		if ( 'danger' === $signal['severity'] ) {
			$danger[] = $signal;
		} elseif ( 'review' === $signal['severity'] ) {
			$review[] = $signal;
		}
	}
	$review = tsosi_usage_sort_by_weight( $review );
	$score  = 0;
	foreach ( $review as $signal ) {
		$profile = tsosi_usage_signal_profile( $signal['id'], 'review' );
		$score  += $profile['weight'];
	}

	$risk['usage_danger'] = count( $danger );
	$risk['usage_review'] = count( $review );
	$risk['reasons']      = array_values( array_merge( wp_list_pluck( $danger, 'summary' ), wp_list_pluck( $review, 'summary' ) ) );
	$risk['score']        = $score;
	$risk['priority']     = '';

	$confidence              = tsosi_usage_confidence( $base_level, $danger, $review, $coverage );
	$risk['confidence']      = $confidence['level'];
	$risk['confidence_note'] = $confidence['note'];

	if ( empty( $danger ) && empty( $review ) ) {
		// Activated, but nothing depends on it: say so instead of implying it is in use.
		$is_active = false;
		foreach ( $signals as $signal ) {
			if ( 'active' === $signal['id'] ) {
				$is_active = true;
				break;
			}
		}
		if ( $is_active && 'safe' === $base_level ) {
			$risk['label'] = __( 'No real usage found. The plugin is only activated: deactivate it, check the site and then uninstall', 'tso-stack-inspector' );
		}
		return $risk;
	}

	if ( ! empty( $danger ) ) {
		$risk['level'] = 'danger';
		$risk['label'] = __( 'Do not uninstall — this plugin is still in use', 'tso-stack-inspector' );
		// The reasons are listed right below the verdict; repeating them here only adds noise.
		$risk['help'] = '';
		return $risk;
	}

	// Only "review" level traces.
	$risk['priority'] = tsosi_usage_score_priority( $score );
	if ( 'safe' === $base_level ) {
		$risk['level'] = 'review';
		if ( 'low' === $risk['priority'] ) {
			$risk['label'] = __( 'Only minor traces left — low risk, but review them before uninstalling', 'tso-stack-inspector' );
		} elseif ( 'high' === $risk['priority'] ) {
			$risk['label'] = __( 'No content found, but the plugin left important traces — check them before uninstalling', 'tso-stack-inspector' );
		} else {
			$risk['label'] = __( 'No content found, but the plugin left other traces — review before uninstalling', 'tso-stack-inspector' );
		}
	}
	$risk['total'] = (int) ( $risk['total'] ?? 0 ) + count( $review );
	return $risk;
}

add_action( 'plugins_loaded', 'tsosi_usage_capture_register', 1 );

/**
 * Usage signals for a theme (parent/child relations, page templates in use, content
 * types it registers, other network sites, fallback theme).
 *
 * @param string $stylesheet Theme stylesheet slug.
 * @return array<string,mixed> Same shape as tsosi_usage_collect().
 */
function tsosi_usage_collect_theme( $stylesheet ) {
	global $wpdb;

	$out   = array(
		'signals' => array(),
		'active'  => false,
		'title'   => __( 'Other signs that the theme is in use', 'tso-stack-inspector' ),
		'checked' => array(
			__( 'active / parent of the active theme / child themes', 'tso-stack-inspector' ),
			__( 'pages assigned to its page templates', 'tso-stack-inspector' ),
			__( 'custom post types and taxonomies it registers', 'tso-stack-inspector' ),
			__( 'other network sites and default fallback theme', 'tso-stack-inspector' ),
		),
	);
	$theme = wp_get_theme( $stylesheet );
	if ( ! $theme->exists() ) {
		return $out;
	}
	$slug    = (string) $theme->get_stylesheet();
	$signals = array();

	if ( get_stylesheet() === $slug ) {
		$out['active'] = true;
		$signals[]     = tsosi_usage_signal(
			'theme_active',
			'danger',
			__( 'It is the active theme', 'tso-stack-inspector' ),
			array(),
			__( 'it is the active theme', 'tso-stack-inspector' )
		);
	} elseif ( get_template() === $slug ) {
		$signals[] = tsosi_usage_signal(
			'theme_parent',
			'danger',
			__( 'It is the parent of the active child theme', 'tso-stack-inspector' ),
			array( get_stylesheet() ),
			__( 'parent of the active child theme', 'tso-stack-inspector' )
		);
	}

	$children = array();
	foreach ( wp_get_themes() as $other_slug => $other ) {
		if ( (string) $other_slug !== $slug && (string) $other->get_template() === $slug ) {
			$children[] = (string) $other->get( 'Name' ) . ' (' . $other_slug . ')';
		}
	}
	if ( ! empty( $children ) ) {
		$signals[] = tsosi_usage_signal(
			'theme_children',
			'review',
			__( 'Installed child themes depend on it', 'tso-stack-inspector' ),
			$children,
			__( 'child themes depend on it', 'tso-stack-inspector' )
		);
	}

	$templates = array_keys( (array) $theme->get_page_templates() );
	if ( ! empty( $templates ) ) {
		$in = implode( ',', array_fill( 0, count( $templates ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- bounded admin-only usage check.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_page_template' AND meta_value IN ({$in}) LIMIT 10", ...$templates ) );
		if ( ! empty( $ids ) ) {
			$items = array();
			foreach ( $ids as $post_id ) {
				$title   = get_the_title( (int) $post_id );
				$items[] = ( '' !== $title ? $title : '#' . (int) $post_id ) . ' (#' . (int) $post_id . ')';
			}
			$signals[] = tsosi_usage_signal(
				'theme_templates',
				'danger',
				__( 'Pages are assigned to this theme\'s page templates', 'tso-stack-inspector' ),
				$items,
				__( 'pages use its page templates', 'tso-stack-inspector' )
			);
		}
	}

	// Content types registered by the theme.
	$facts = array(
		'post_types' => array(),
		'taxonomies' => array(),
	);
	$tree  = tsosi_profile_scan_plugin_tree( (string) $theme->get_stylesheet_directory() );
	foreach ( $tree['php'] as $path ) {
		$content = tsosi_profile_read_file( $path );
		if ( '' === $content ) {
			continue;
		}
		$consts              = tsosi_usage_file_consts( $content );
		$facts['post_types'] = array_merge( $facts['post_types'], tsosi_usage_first_arg( $content, 'register_post_type', $consts ) );
		$facts['taxonomies'] = array_merge( $facts['taxonomies'], tsosi_usage_first_arg( $content, 'register_taxonomy', $consts ) );
	}
	tsosi_profile_memo_flush_sources();
	$signals = array_merge( $signals, tsosi_usage_collect_content_types( '', $facts, 'theme:' . $slug ) );

	if ( is_multisite() && function_exists( 'get_sites' ) ) {
		$others = array();
		foreach ( (array) get_sites(
			array(
				'fields' => 'ids',
				'number' => 200,
			)
		) as $site_id ) {
			if ( get_current_blog_id() === (int) $site_id ) {
				continue;
			}
			if ( (string) get_blog_option( (int) $site_id, 'stylesheet', '' ) === $slug || (string) get_blog_option( (int) $site_id, 'template', '' ) === $slug ) {
				$others[] = '#' . (int) $site_id;
			}
		}
		if ( ! empty( $others ) ) {
			$signals[] = tsosi_usage_signal(
				'theme_other_sites',
				'danger',
				__( 'Active on other sites of the network', 'tso-stack-inspector' ),
				$others,
				__( 'active on other network sites', 'tso-stack-inspector' )
			);
		}
	}

	if ( defined( 'WP_DEFAULT_THEME' ) && WP_DEFAULT_THEME === $slug && get_stylesheet() !== $slug ) {
		$signals[] = tsosi_usage_signal(
			'theme_fallback',
			'review',
			__( 'It is the configured default/fallback theme', 'tso-stack-inspector' ),
			array(),
			__( 'it is the fallback theme', 'tso-stack-inspector' )
		);
	}

	$out['signals'] = $signals;
	return $out;
}
