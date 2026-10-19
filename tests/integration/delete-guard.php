<?php
/**
 * 整合測試：外掛只刪 uploads 資料夾底下的檔（1.2.4，審查 N3）
 *
 * 轉檔那邊的刪檔另有單元測試（tests/convert-filter.php 第 12 段）。這支看「既有圖片工具」的
 * 批次重生縮圖（YSThumbnailRegenerator），它也會刪附件的縮圖檔：
 *   1. 附件在 uploads 底下：「清理停用尺寸」照常刪檔、從 metadata 拿掉（行為不變）。
 *   2. 附件的檔在 uploads 外面：清理、完整重建都不刪那裡的檔；清理時檔還在，metadata 也不拿掉。
 *
 * 要在已啟用本外掛的 WordPress 裡跑，PHP 需有 GD：
 *   php -d extension=gd wp-cli.phar eval-file tests/integration/delete-guard.php --path=站台路徑
 * 會暫時改本外掛設定、建立測試附件（檔名都以 ys-dg- 開頭），結束（含中途失敗）時還原與刪除。只能在測試站跑。
 *
 * @package YangSheep\WebpTools\Tests
 */

use YangSheep\WebpTools\Database\YSWebpToolsSettingsRepo as Repo;
use YangSheep\WebpTools\Modules\YSThumbnailRegenerator;
use YangSheep\WebpTools\Settings\YSSettingKeys as K;

if ( ! defined( 'ABSPATH' ) || ! class_exists( YSThumbnailRegenerator::class ) ) {
	fwrite( STDERR, "SKIP: 需要在啟用 YS WebP Tools 的 WordPress 裡執行（wp eval-file）\n" );
	exit( 2 );
}
if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	fwrite( STDERR, "SKIP: PHP 沒有 GD\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$GLOBALS['ys_dg'] = [
	'pass'        => 0,
	'fail'        => 0,
	'attachments' => [],
	'files'       => [],
	'dirs'        => [],
	'settings'    => K::all(),
	// get_temp_dir() 在 Windows 是 C:\…\Temp/，get_attached_file() 才認得是絕對路徑
	'outside'     => get_temp_dir() . 'ys-dg-outside-' . wp_generate_password( 6, false ),
];

function ys_dg_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_dg']['pass'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_dg']['fail'];
	echo "FAIL: {$message}\n";
}

function ys_dg_eq( $expected, $actual, string $message ): void {
	$ok = ( $expected === $actual );
	ys_dg_ok( $ok, $ok ? $message : $message . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

register_shutdown_function( static function () {
	$dg = $GLOBALS['ys_dg'];
	foreach ( $dg['attachments'] as $id ) {
		$file = get_attached_file( $id, true );
		if ( $file ) {
			$GLOBALS['ys_dg']['dirs'][ trailingslashit( dirname( $file ) ) ] = true;
		}
		wp_delete_attachment( $id, true );
	}
	foreach ( array_keys( $GLOBALS['ys_dg']['dirs'] ) as $dir ) {
		foreach ( glob( $dir . 'ys-dg-*' ) ?: [] as $f ) {
			unlink( $f );
		}
	}
	foreach ( $dg['files'] as $f ) {
		if ( is_file( $f ) ) {
			unlink( $f );
		}
	}
	foreach ( glob( $dg['outside'] . '/*' ) ?: [] as $f ) {
		unlink( $f );
	}
	if ( is_dir( $dg['outside'] ) ) {
		rmdir( $dg['outside'] );
	}
	foreach ( $dg['settings'] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
	$same = ( wp_json_encode( K::all() ) === wp_json_encode( $dg['settings'] ) );
	echo ( $same ? 'CLEANUP: 設定已還原' : 'CLEANUP-FAIL: 設定沒有還原' ) . '，刪除附件 ' . count( $dg['attachments'] ) . " 個\n";
	echo 'SUMMARY: pass=' . $dg['pass'] . ' fail=' . $dg['fail'] . ' php=' . PHP_VERSION . ' wp=' . get_bloginfo( 'version' ) . "\n";
} );

wp_set_current_user( 1 );
wp_mkdir_p( $GLOBALS['ys_dg']['outside'] );

function ys_dg_settings( array $over = [] ): void {
	$base = [
		K::MASTER_ENABLED => true,
		K::WEBP_ENABLED   => false,
		K::RESIZE_ENABLED => false,
		K::DISABLED_SIZES => [],
	];
	foreach ( array_merge( $base, $over ) as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
}

function ys_dg_jpeg( string $path, int $w, int $h ): void {
	$im = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 120, 160, 90 ) );
	imagejpeg( $im, $path, 85 );
}

/* ── 1. 附件在 uploads 底下：清理停用尺寸照常刪 ── */
ys_dg_settings();
$src = $GLOBALS['ys_dg']['outside'] . '/src.jpg';
ys_dg_jpeg( $src, 900, 600 );
$tmp = wp_tempnam( 'ys-dg-in.jpg' );
copy( $src, $tmp );
$GLOBALS['ys_dg']['files'][] = $tmp;
$in_id = media_handle_sideload( [ 'name' => 'ys-dg-in.jpg', 'tmp_name' => $tmp ], 0 );
$in_id = is_int( $in_id ) ? $in_id : 0;
if ( $in_id ) {
	$GLOBALS['ys_dg']['attachments'][] = $in_id;
}
$in_meta = wp_get_attachment_metadata( $in_id );
$in_dir  = trailingslashit( dirname( (string) get_attached_file( $in_id ) ) );
$medium  = (string) ( $in_meta['sizes']['medium']['file'] ?? '' );
ys_dg_ok( '' !== $medium && is_file( $in_dir . $medium ), '1 uploads 底下的附件有 medium 縮圖' );
ys_dg_settings( [ K::DISABLED_SIZES => [ 'medium' ] ] );
$r1 = YSThumbnailRegenerator::regenerate_one( $in_id, 'cleanup' );
ys_dg_eq( 1, $r1['deleted'], '1 清理停用尺寸：刪了 1 個檔' );
ys_dg_ok( ! file_exists( $in_dir . $medium ), '1 medium 檔已刪' );
ys_dg_ok( ! isset( wp_get_attachment_metadata( $in_id )['sizes']['medium'] ), '1 metadata 拿掉 medium' );
ys_dg_ok( is_file( (string) get_attached_file( $in_id ) ), '1 主檔還在' );

/* ── 2. 附件的檔在 uploads 外面：一律不刪 ── */
$out_dir  = trailingslashit( $GLOBALS['ys_dg']['outside'] );
$out_main = $out_dir . 'ys-dg-out.jpg';
ys_dg_jpeg( $out_main, 900, 600 );
ys_dg_jpeg( $out_dir . 'ys-dg-out-300x200.jpg', 300, 200 );
ys_dg_jpeg( $out_dir . 'ys-dg-out-custom.jpg', 120, 80 );
$out_id = wp_insert_attachment(
	[
		'post_mime_type' => 'image/jpeg',
		'post_title'     => 'ys-dg-out',
		'post_status'    => 'inherit',
	],
	$out_main
);
$out_id = is_int( $out_id ) ? $out_id : 0;
if ( $out_id ) {
	$GLOBALS['ys_dg']['attachments'][] = $out_id;
}
// update_post_meta 會 unslash；Windows 的反斜線路徑要先 wp_slash 才存得進去
update_post_meta( $out_id, '_wp_attached_file', wp_slash( $out_main ) );
wp_update_attachment_metadata(
	$out_id,
	[
		'width'  => 900,
		'height' => 600,
		'file'   => $out_main,
		'sizes'  => [
			'medium' => [ 'file' => 'ys-dg-out-300x200.jpg', 'width' => 300, 'height' => 200, 'mime-type' => 'image/jpeg' ],
			'custom' => [ 'file' => 'ys-dg-out-custom.jpg', 'width' => 120, 'height' => 80, 'mime-type' => 'image/jpeg' ],
		],
	]
);
ys_dg_eq( wp_normalize_path( $out_main ), wp_normalize_path( (string) get_attached_file( $out_id ) ), '2 測試附件的主檔在 uploads 外面' );

ys_dg_settings( [ K::DISABLED_SIZES => [ 'medium' ] ] );
$r2 = YSThumbnailRegenerator::regenerate_one( $out_id, 'cleanup' );
ys_dg_eq( 0, $r2['deleted'], '2 清理停用尺寸：uploads 外面的檔一個都不刪' );
ys_dg_ok( is_file( $out_dir . 'ys-dg-out-300x200.jpg' ), '2 清理：uploads 外面的 medium 檔還在' );
ys_dg_ok( isset( wp_get_attachment_metadata( $out_id )['sizes']['medium'] ), '2 清理：檔還在，metadata 也不拿掉' );

ys_dg_settings();
YSThumbnailRegenerator::regenerate_one( $out_id, 'rebuild' );
ys_dg_ok( is_file( $out_dir . 'ys-dg-out-custom.jpg' ), '2 完整重建：uploads 外面的舊縮圖不刪' );
ys_dg_ok( is_file( $out_main ), '2 完整重建：主檔還在' );

exit( $GLOBALS['ys_dg']['fail'] > 0 ? 1 : 0 );
