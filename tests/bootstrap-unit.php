<?php
/**
 * 單元測試用的最小 WordPress 替身（不載入 WordPress）
 *
 * 只提供本外掛被測程式碼會用到的函式；設定表用記憶體裡的假 $wpdb。
 * 用法：在測試檔開頭 require 這個檔，再 require 要測的類別。
 *
 * @package YangSheep\WebpTools\Tests
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ . '/' );
define( 'YS_WEBP_TEST_ROOT', dirname( __DIR__ ) );

$GLOBALS['ys_test_failures'] = 0;
$GLOBALS['ys_test_passes']   = 0;

function ys_t_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_test_passes'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_test_failures'];
	fwrite( STDERR, "FAIL: {$message}\n" );
}

function ys_t_eq( $expected, $actual, string $message ): void {
	$ok = ( $expected === $actual );
	if ( ! $ok ) {
		$message .= ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true );
	}
	ys_t_ok( $ok, $message );
}

function ys_t_done(): void {
	$pass = $GLOBALS['ys_test_passes'];
	$fail = $GLOBALS['ys_test_failures'];
	echo "SUMMARY: pass={$pass} fail={$fail} php=" . PHP_VERSION . "\n";
	exit( $fail > 0 ? 1 : 0 );
}

/* ── i18n／跳脫 ───────────────────────────────── */
function __( $text, $domain = 'default' ) {
	return $text;
}
function esc_html__( $text, $domain = 'default' ) {
	return esc_html( $text );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function absint( $value ) {
	return abs( (int) $value );
}

/* ── hooks ────────────────────────────────────── */
$GLOBALS['ys_test_hooks'] = [];

function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['ys_test_hooks'][ $hook ][ $priority ][] = [ $callback, $accepted_args ];
	ksort( $GLOBALS['ys_test_hooks'][ $hook ] );
	return true;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $hook, $callback, $priority, $accepted_args );
}
function remove_all_filters( $hook ) {
	unset( $GLOBALS['ys_test_hooks'][ $hook ] );
}
function remove_filter( $hook, $callback, $priority = 10 ) {
	if ( empty( $GLOBALS['ys_test_hooks'][ $hook ][ $priority ] ) ) {
		return false;
	}
	foreach ( $GLOBALS['ys_test_hooks'][ $hook ][ $priority ] as $i => $entry ) {
		if ( $entry[0] === $callback ) {
			unset( $GLOBALS['ys_test_hooks'][ $hook ][ $priority ][ $i ] );
			if ( empty( $GLOBALS['ys_test_hooks'][ $hook ][ $priority ] ) ) {
				unset( $GLOBALS['ys_test_hooks'][ $hook ][ $priority ] );
			}
			return true;
		}
	}
	return false;
}
function has_filter( $hook, $callback = false ) {
	if ( empty( $GLOBALS['ys_test_hooks'][ $hook ] ) ) {
		return false;
	}
	if ( false === $callback ) {
		return true;
	}
	foreach ( $GLOBALS['ys_test_hooks'][ $hook ] as $priority => $callbacks ) {
		foreach ( $callbacks as $entry ) {
			if ( $entry[0] === $callback ) {
				return $priority;
			}
		}
	}
	return false;
}
function __return_true() {
	return true;
}
function __return_false() {
	return false;
}
function __return_empty_array() {
	return [];
}
function apply_filters( $hook, $value, ...$args ) {
	$GLOBALS['ys_test_filter_calls'][ $hook ][] = array_merge( [ $value ], $args );
	if ( empty( $GLOBALS['ys_test_hooks'][ $hook ] ) ) {
		return $value;
	}
	foreach ( $GLOBALS['ys_test_hooks'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as [ $callback, $accepted ] ) {
			$value = $callback( ...array_slice( array_merge( [ $value ], $args ), 0, max( 1, (int) $accepted ) ) );
		}
	}
	return $value;
}

/* ── 設定表：記憶體裡的假 $wpdb ──────────────────── */
final class YS_Test_Wpdb {
	public string $prefix = 'wp_';
	/** @var array<string, string> setting_key => setting_val（JSON） */
	public array $rows = [];

	public function prepare( $query, ...$args ) {
		return [ 'query' => $query, 'args' => $args ];
	}
	public function get_var( $prepared ) {
		$key = is_array( $prepared ) ? ( $prepared['args'][0] ?? '' ) : '';
		return $this->rows[ $key ] ?? null;
	}
	public function query( $prepared ) {
		if ( is_array( $prepared ) && isset( $prepared['args'][0], $prepared['args'][1] ) ) {
			$this->rows[ $prepared['args'][0] ] = $prepared['args'][1];
		}
		return 1;
	}
	public function get_charset_collate() {
		return '';
	}
}
$GLOBALS['wpdb'] = new YS_Test_Wpdb();

function wp_json_encode( $data ) {
	return json_encode( $data );
}

/**
 * 直接改設定（同時清掉設定 repo 的記憶體快取）
 *
 * @param array<string, mixed> $settings 設定鍵 => 值
 */
function ys_t_settings( array $settings ): void {
	$GLOBALS['wpdb']->rows = [];
	foreach ( $settings as $key => $value ) {
		$GLOBALS['wpdb']->rows[ $key ] = json_encode( $value );
	}
	\YangSheep\WebpTools\Database\YSWebpToolsSettingsRepo::flush_cache();
}

require_once YS_WEBP_TEST_ROOT . '/src/Database/YSWebpToolsTableMaker.php';
require_once YS_WEBP_TEST_ROOT . '/src/Database/YSWebpToolsSettingsRepo.php';
require_once YS_WEBP_TEST_ROOT . '/src/Settings/YSSettingKeys.php';
