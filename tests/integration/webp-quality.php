<?php
/**
 * 整合測試：「WebP 品質」設定要真的用到（1.2.4，審查第 2 輪 R2；1.0.0 起一律存成核心預設 86）
 *
 * 核心 save() 轉格式時會不帶參數再呼叫 set_quality()，把外掛設的品質改回 WebP 預設 86。
 * 外掛在存檔期間用自己的 closure 掛 wp_editor_set_quality，用完拿掉。
 *
 *   1. 同一張有雜訊的 JPEG，品質設 10 與 100：存出的大小不同，而且分別接近直接用 imagewebp() 存的大小。
 *   2. 品質設 86：跟直接用 imagewebp( 86 ) 存的大小相同（等於以前的結果）。
 *   3. closure 用完有拿掉：wp_editor_set_quality 的 callback 數不變，之後核心存 JPEG 的結果跟轉檔前一樣。
 *
 * 要在已啟用本外掛的 WordPress 裡跑，PHP 需有 GD（含 WebP）：
 *   php -d extension=gd wp-cli.phar eval-file tests/integration/webp-quality.php --path=站台路徑
 * 會暫時改本外掛設定、在 uploads 建測試檔（檔名都以 ys-wq- 開頭），結束（含中途失敗）時還原與刪除。只能在測試站跑。
 *
 * @package YangSheep\WebpTools\Tests
 */

use YangSheep\WebpTools\Database\YSWebpToolsSettingsRepo as Repo;
use YangSheep\WebpTools\Modules\YSWebpConverter;
use YangSheep\WebpTools\Settings\YSSettingKeys as K;

if ( ! defined( 'ABSPATH' ) || ! class_exists( YSWebpConverter::class ) ) {
	fwrite( STDERR, "SKIP: 需要在啟用 YS WebP Tools 的 WordPress 裡執行（wp eval-file）\n" );
	exit( 2 );
}
require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
if ( ! function_exists( 'imagewebp' ) || ! WP_Image_Editor_GD::supports_mime_type( 'image/webp' ) ) {
	fwrite( STDERR, "SKIP: PHP 的 GD 沒有 WebP\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';

$GLOBALS['ys_wq'] = [
	'pass'     => 0,
	'fail'     => 0,
	'files'    => [],
	'settings' => K::all(),
	'tmp'      => trailingslashit( get_temp_dir() ) . 'ys-wq-' . wp_generate_password( 6, false ),
];

function ys_wq_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_wq']['pass'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_wq']['fail'];
	echo "FAIL: {$message}\n";
}

register_shutdown_function( static function () {
	$wq = $GLOBALS['ys_wq'];
	foreach ( $wq['files'] as $f ) {
		if ( is_file( $f ) ) {
			unlink( $f );
		}
	}
	foreach ( glob( $wq['tmp'] . '/*' ) ?: [] as $f ) {
		unlink( $f );
	}
	if ( is_dir( $wq['tmp'] ) ) {
		rmdir( $wq['tmp'] );
	}
	foreach ( $wq['settings'] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
	$same = ( wp_json_encode( K::all() ) === wp_json_encode( $wq['settings'] ) );
	echo ( $same ? 'CLEANUP: 設定已還原' : 'CLEANUP-FAIL: 設定沒有還原' ) . '，刪除檔案 ' . count( $wq['files'] ) . " 個\n";
	echo 'SUMMARY: pass=' . $wq['pass'] . ' fail=' . $wq['fail'] . ' php=' . PHP_VERSION . ' wp=' . get_bloginfo( 'version' ) . "\n";
} );

wp_mkdir_p( $GLOBALS['ys_wq']['tmp'] );

function ys_wq_settings( int $quality ): void {
	foreach ( [
		K::MASTER_ENABLED     => true,
		K::WEBP_ENABLED       => true,
		K::WEBP_QUALITY       => $quality,
		K::WEBP_FORMATS       => [ 'jpeg', 'png' ],
		K::WEBP_KEEP_ORIGINAL => false,
		K::RESIZE_ENABLED     => false,
		K::DISABLED_SIZES     => [],
	] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
}

/** 有雜訊的 JPEG（品質差異才看得出來），固定亂數種子 */
function ys_wq_noisy( string $path, int $w, int $h ): void {
	$im = imagecreatetruecolor( $w, $h );
	mt_srand( 20261019 );
	for ( $y = 0; $y < $h; $y += 2 ) {
		for ( $x = 0; $x < $w; $x += 2 ) {
			$c = imagecolorallocate( $im, ( $x + mt_rand( 0, 80 ) ) % 256, ( $y + mt_rand( 0, 80 ) ) % 256, mt_rand( 0, 255 ) );
			imagefilledrectangle( $im, $x, $y, $x + 1, $y + 1, $c );
		}
	}
	imagejpeg( $im, $path, 95 );
}

/** 只跑外掛轉檔那一步（wp_handle_upload），回傳存出的 WebP 大小 */
function ys_wq_convert( string $src, string $name ): int {
	$tmp = wp_tempnam( $name );
	copy( $src, $tmp );
	$GLOBALS['ys_wq']['files'][] = $tmp;
	$file   = [ 'name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize( $tmp ) ];
	$result = wp_handle_upload( $file, [ 'test_form' => false, 'action' => 'ys_wq_upload' ] );
	$out    = (string) ( $result['file'] ?? '' );
	if ( '' !== $out ) {
		$GLOBALS['ys_wq']['files'][] = $out;
	}
	return ( 'image/webp' === ( $result['type'] ?? '' ) && is_file( $out ) ) ? (int) filesize( $out ) : -1;
}

function ys_wq_hooks( string $hook ): int {
	global $wp_filter;
	if ( empty( $wp_filter[ $hook ] ) ) {
		return 0;
	}
	$n = 0;
	foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
		$n += count( $callbacks );
	}
	return $n;
}

$src = $GLOBALS['ys_wq']['tmp'] . '/src-noise.jpg';
ys_wq_noisy( $src, 800, 600 );

// 直接用 imagewebp() 存的參考大小
$gd  = imagecreatefromjpeg( $src );
$ref = [];
foreach ( [ 10, 86, 100 ] as $q ) {
	$p = $GLOBALS['ys_wq']['tmp'] . "/ref-{$q}.webp";
	imagewebp( $gd, $p, $q );
	$ref[ $q ] = (int) filesize( $p );
}
echo 'INFO: imagewebp 參考大小 q10=' . $ref[10] . ' q86=' . $ref[86] . ' q100=' . $ref[100] . "\n";

// 核心存 JPEG 的對照：轉檔前先存一次
$jpeg_before = $GLOBALS['ys_wq']['tmp'] . '/jpeg-before.jpg';
$editor      = wp_get_image_editor( $src );
$editor->resize( 300, 225, false );
$editor->save( $jpeg_before, 'image/jpeg' );
$hooks_before = ys_wq_hooks( 'wp_editor_set_quality' );

/* ── 1. 品質 10 與 100 ── */
$got = [];
foreach ( [ 10, 100 ] as $q ) {
	ys_wq_settings( $q );
	$got[ $q ] = ys_wq_convert( $src, "ys-wq-q{$q}.jpg" );
	echo "INFO: 外掛設定 {$q} 存出 {$got[ $q ]} B\n";
}
ys_wq_ok( $got[10] > 0 && $got[100] > 0 && $got[10] < $got[100], '1 品質 10 存出的 WebP 比品質 100 小（設定有作用）' );
foreach ( [ 10, 100 ] as $q ) {
	$diff = abs( $got[ $q ] - $ref[ $q ] ) / max( 1, $ref[ $q ] );
	ys_wq_ok( $got[ $q ] > 0 && $diff <= 0.01, "1 品質 {$q}：跟 imagewebp( {$q} ) 的大小相差 1% 以內（" . $got[ $q ] . ' vs ' . $ref[ $q ] . '）' );
}

/* ── 2. 品質 86＝以前一律存出的結果 ── */
ys_wq_settings( 86 );
$got86 = ys_wq_convert( $src, 'ys-wq-q86.jpg' );
ys_wq_ok( $got86 === $ref[86], '2 品質 86：跟 imagewebp( 86 ) 一樣大（' . $got86 . ' vs ' . $ref[86] . '）' );

/* ── 3. closure 用完拿掉，之後核心存 JPEG 不受影響 ── */
ys_wq_ok( ys_wq_hooks( 'wp_editor_set_quality' ) === $hooks_before, '3 轉完之後 wp_editor_set_quality 的 callback 數跟轉檔前一樣' );
$jpeg_after = $GLOBALS['ys_wq']['tmp'] . '/jpeg-after.jpg';
$editor     = wp_get_image_editor( $src );
$editor->resize( 300, 225, false );
$editor->save( $jpeg_after, 'image/jpeg' );
ys_wq_ok( md5_file( $jpeg_after ) === md5_file( $jpeg_before ), '3 之後核心存的 JPEG 跟轉檔前存的逐位元相同' );
$webp_core = $GLOBALS['ys_wq']['tmp'] . '/core-after.webp';
$editor    = wp_get_image_editor( $src );
$editor->save( $webp_core, 'image/webp' );
ys_wq_ok( (int) filesize( $webp_core ) === $ref[86], '3 之後核心自己存 WebP 回到核心預設 86（外掛的設定沒有殘留）' );

exit( $GLOBALS['ys_wq']['fail'] > 0 ? 1 : 0 );
