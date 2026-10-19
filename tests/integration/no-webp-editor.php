<?php
/**
 * 整合測試：主機的圖片編輯器不能輸出 WebP 時，不轉、不刪任何檔（1.2.4；1.0.0 起的問題，審查 F1）
 *
 * 要在已啟用本外掛的 WordPress 裡跑，PHP 需有 GD（含 WebP）：
 *   php -d extension=gd wp-cli.phar eval-file tests/integration/no-webp-editor.php --path=站台路徑
 *
 * 用 wp_image_editors 換成一個「回報不支援 WebP」的 GD 子類別，模擬 Imagick 沒有 WEBP、GD 沒編 WebP 的主機。
 * 會暫時改本外掛設定、建立測試附件（檔名都以 ys-nw- 開頭），結束（含中途失敗）時全部還原與刪除。只能在測試站跑。
 *
 *   1. 不保留原始檔：上傳的 JPEG 原圖還在、附件照常建立。
 *   2. 保留原始檔開著：同上。
 *   3. 別的附件的同名主檔：上傳同名 PNG 不會覆寫、刪掉別人的 .jpg。
 *   4. 「Imagick」不支援 WebP、GD 支援：照樣轉成 WebP（核心改挑 GD）。
 *   5. 別的外掛把 image/webp 對應成別的格式：外掛這次存檔照樣存成 WebP，不會寫到別人的同名檔。
 *   6. WP 7.1 補傳（convert_format=false）時，核心掛的 __return_empty_array 不會被外掛拿掉。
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
if ( ! function_exists( 'imagecreatetruecolor' ) || ! WP_Image_Editor_GD::supports_mime_type( 'image/webp' ) ) {
	fwrite( STDERR, "SKIP: PHP 的 GD 沒有 WebP\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

/** 模擬「圖片編輯器不能輸出 WebP」（例如 Imagick 沒有 WEBP 格式） */
class YS_NW_NoWebp_Editor extends WP_Image_Editor_GD {
	public static function supports_mime_type( $mime_type ) {
		return 'image/webp' === $mime_type ? false : parent::supports_mime_type( $mime_type );
	}
}

$GLOBALS['ys_nw'] = [
	'pass'        => 0,
	'fail'        => 0,
	'attachments' => [],
	'files'       => [],
	'dirs'        => [],
	'settings'    => K::all(),
	'tmp'         => trailingslashit( get_temp_dir() ) . 'ys-nw-' . wp_generate_password( 6, false ),
];

function ys_nw_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_nw']['pass'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_nw']['fail'];
	echo "FAIL: {$message}\n";
}

function ys_nw_eq( $expected, $actual, string $message ): void {
	$ok = ( $expected === $actual );
	ys_nw_ok( $ok, $ok ? $message : $message . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

register_shutdown_function( static function () {
	$nw = $GLOBALS['ys_nw'];
	foreach ( $nw['attachments'] as $id ) {
		$file = get_attached_file( $id, true );
		if ( $file ) {
			$GLOBALS['ys_nw']['dirs'][ trailingslashit( dirname( $file ) ) ] = true;
		}
		wp_delete_attachment( $id, true );
	}
	// 測試檔名都以 ys-nw- 開頭（Windows 上 wp_delete_attachment 不一定刪得到子尺寸）
	foreach ( array_keys( $GLOBALS['ys_nw']['dirs'] ) as $dir ) {
		foreach ( glob( $dir . 'ys-nw-*' ) ?: [] as $f ) {
			unlink( $f );
		}
	}
	foreach ( $nw['files'] as $f ) {
		if ( is_file( $f ) ) {
			unlink( $f );
		}
	}
	foreach ( glob( $nw['tmp'] . '/*' ) ?: [] as $f ) {
		unlink( $f );
	}
	if ( is_dir( $nw['tmp'] ) ) {
		rmdir( $nw['tmp'] );
	}
	foreach ( $nw['settings'] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
	$same = ( wp_json_encode( K::all() ) === wp_json_encode( $nw['settings'] ) );
	echo ( $same ? 'CLEANUP: 設定已還原' : 'CLEANUP-FAIL: 設定沒有還原' ) . '，刪除附件 ' . count( $nw['attachments'] ) . " 個\n";
	echo 'SUMMARY: pass=' . $nw['pass'] . ' fail=' . $nw['fail'] . ' php=' . PHP_VERSION . ' wp=' . get_bloginfo( 'version' ) . "\n";
} );

wp_mkdir_p( $GLOBALS['ys_nw']['tmp'] );
wp_set_current_user( 1 );
// 第 6 段要用 WP 7.1 的子尺寸補傳路由：在 REST 伺服器第一次建立前打開瀏覽器端處理
if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
}

function ys_nw_settings( array $over = [] ): void {
	$base = [
		K::MASTER_ENABLED     => true,
		K::WEBP_ENABLED       => true,
		K::WEBP_QUALITY       => 82,
		K::WEBP_FORMATS       => [ 'jpeg', 'png' ],
		K::WEBP_KEEP_ORIGINAL => false,
		K::RESIZE_ENABLED     => false,
		K::DISABLED_SIZES     => [],
	];
	foreach ( array_merge( $base, $over ) as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
}

function ys_nw_image( string $name, int $w, int $h ): string {
	$path = $GLOBALS['ys_nw']['tmp'] . '/' . $name;
	$im   = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 200, 120, 60 ) );
	imagefilledellipse( $im, intdiv( $w, 2 ), intdiv( $h, 2 ), intdiv( $w, 2 ), intdiv( $h, 2 ), imagecolorallocate( $im, 30, 90, 160 ) );
	str_ends_with( $name, '.png' ) ? imagepng( $im, $path ) : imagejpeg( $im, $path, 90 );
	return $path;
}

function ys_nw_tmp_upload( string $src, string $name ): array {
	$tmp = wp_tempnam( $name );
	copy( $src, $tmp );
	$GLOBALS['ys_nw']['files'][] = $tmp;
	return [ 'name' => $name, 'type' => wp_check_filetype( $name )['type'], 'tmp_name' => $tmp, 'error' => 0, 'size' => filesize( $tmp ) ];
}

function ys_nw_sideload( string $src, string $name ): int {
	$id = media_handle_sideload( ys_nw_tmp_upload( $src, $name ), 0 );
	if ( is_int( $id ) && $id > 0 ) {
		$GLOBALS['ys_nw']['attachments'][] = $id;
		return $id;
	}
	return 0;
}

function ys_nw_files( string $dir, string $prefix ): array {
	$out = array_map( 'wp_basename', glob( trailingslashit( $dir ) . $prefix . '*' ) ?: [] );
	sort( $out );
	return $out;
}

/** 附件引用到、硬碟上卻沒有的檔 */
function ys_nw_missing( int $id ): array {
	$file    = (string) get_attached_file( $id, true );
	$dir     = trailingslashit( dirname( $file ) );
	$meta    = wp_get_attachment_metadata( $id );
	$missing = is_file( $file ) ? [] : [ wp_basename( $file ) ];
	foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
		if ( ! empty( $size['file'] ) && ! is_file( $dir . $size['file'] ) ) {
			$missing[] = $size['file'];
		}
	}
	return $missing;
}

$no_webp_only  = static fn () => [ 'YS_NW_NoWebp_Editor' ];
$no_webp_first = static fn () => [ 'YS_NW_NoWebp_Editor', 'WP_Image_Editor_GD' ];

$jpg = ys_nw_image( 'src-photo.jpg', 900, 600 );
$png = ys_nw_image( 'src-logo.png', 600, 300 );

/* ── 1、2. 不能輸出 WebP：上傳原圖不能被刪 ── */
foreach ( [ false, true ] as $keep ) {
	$label = $keep ? '保留原始檔開著' : '不保留原始檔';
	ys_nw_settings( [ K::WEBP_KEEP_ORIGINAL => $keep ] );
	add_filter( 'wp_image_editors', $no_webp_only );
	$name = 'ys-nw-1-' . ( $keep ? 'keep' : 'nokeep' ) . '.jpg';
	$id   = ys_nw_sideload( $jpg, $name );
	remove_filter( 'wp_image_editors', $no_webp_only );
	$file = (string) get_attached_file( $id, true );
	ys_nw_ok( $id > 0, "1／2 {$label}：附件建立" );
	ys_nw_eq( 'image/jpeg', get_post_mime_type( $id ), "1／2 {$label}：附件維持 JPEG（沒轉）" );
	ys_nw_ok( is_file( $file ) && $name === wp_basename( $file ), "1／2 {$label}：上傳的原圖還在硬碟上" );
	ys_nw_eq( [], ys_nw_missing( $id ), "1／2 {$label}：附件引用的檔都在" );
	ys_nw_ok( ! in_array( str_replace( '.jpg', '.webp', $name ), ys_nw_files( dirname( $file ), 'ys-nw-1-' ), true ), "1／2 {$label}：沒有產生 .webp" );
}

/* ── 3. 別的附件的同名主檔 ── */
ys_nw_settings( [ K::WEBP_ENABLED => false ] );
$a_id   = ys_nw_sideload( $jpg, 'ys-nw-3-shared.jpg' );
$a_file = (string) get_attached_file( $a_id, true );
$a_hash = is_file( $a_file ) ? md5_file( $a_file ) : '';
ys_nw_settings();
add_filter( 'wp_image_editors', $no_webp_only );
$b_id = ys_nw_sideload( $png, 'ys-nw-3-shared.png' );
remove_filter( 'wp_image_editors', $no_webp_only );
$b_file = (string) get_attached_file( $b_id, true );
ys_nw_ok( '' !== $a_hash && is_file( $a_file ) && md5_file( $a_file ) === $a_hash, '3 別的附件的同名 .jpg 主檔沒被覆寫、沒被刪' );
ys_nw_eq( [], ys_nw_missing( $a_id ), '3 別的附件引用的檔都在' );
ys_nw_ok( is_file( $b_file ) && 'image/png' === get_post_mime_type( $b_id ), '3 這次上傳的 PNG 維持 PNG、檔案還在' );

/* ── 4. 「Imagick」不支援 WebP、GD 支援：照樣轉 ── */
ys_nw_settings();
add_filter( 'wp_image_editors', $no_webp_first );
$c_id = ys_nw_sideload( $jpg, 'ys-nw-4-fallback.jpg' );
remove_filter( 'wp_image_editors', $no_webp_first );
$c_file = (string) get_attached_file( $c_id, true );
ys_nw_eq( 'image/webp', get_post_mime_type( $c_id ), '4 第一個編輯器不支援 WebP、第二個支援：照樣轉成 WebP' );
ys_nw_ok( str_ends_with( $c_file, 'ys-nw-4-fallback.webp' ) && is_file( $c_file ), '4 主檔是 .webp 而且在硬碟上' );
ys_nw_eq( [], ys_nw_missing( $c_id ), '4 附件引用的檔都在' );

/* ── 5. 別的外掛把 image/webp 對應成別的格式：外掛自己這次存檔不受影響 ──
 * 只看 wp_handle_upload 這一步（外掛轉檔）。之後核心產生縮圖時，若 image/webp 被對應成 JPEG，
 * 核心會自己再把主檔轉一次、存成同名 .jpg（不檢查同名），那是核心行為，不在這裡測。 */
ys_nw_settings( [ K::WEBP_ENABLED => false ] );
$d_id   = ys_nw_sideload( $jpg, 'ys-nw-5-remap.jpg' );
$d_file = (string) get_attached_file( $d_id, true );
$d_hash = is_file( $d_file ) ? md5_file( $d_file ) : '';
ys_nw_settings();
$remap = static function ( $formats ) {
	$formats['image/webp'] = 'image/jpeg';
	return $formats;
};
add_filter( 'image_editor_output_format', $remap );
$e_upload = ys_nw_tmp_upload( $png, 'ys-nw-5-remap.png' );
$e_result = wp_handle_upload( $e_upload, [ 'test_form' => false, 'action' => 'ys_nw_upload' ] );
remove_filter( 'image_editor_output_format', $remap );
$e_file = (string) ( $e_result['file'] ?? '' );
if ( '' !== $e_file ) {
	$GLOBALS['ys_nw']['files'][] = $e_file;
	$GLOBALS['ys_nw']['dirs'][ trailingslashit( dirname( $e_file ) ) ] = true;
}
ys_nw_eq( 'image/webp', $e_result['type'] ?? null, '5 別的外掛改輸出格式：外掛照樣存成 WebP' );
ys_nw_ok( str_ends_with( $e_file, 'ys-nw-5-remap.webp' ) && is_file( $e_file ), '5 存在自己指定的 .webp' );
ys_nw_ok( '' !== $d_hash && is_file( $d_file ) && md5_file( $d_file ) === $d_hash, '5 別的附件的同名 .jpg 沒被動到' );

/* ── 6. WP 7.1 補傳時，核心掛的 __return_empty_array 不能被外掛拿掉 ── */
if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	ys_nw_settings();
	$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
	$request->set_header( 'content-type', 'image/jpeg' );
	$request->set_header( 'content-disposition', 'attachment; filename=ys-nw-6.jpg' );
	$request->set_body( file_get_contents( $jpg ) );
	$request->set_param( 'generate_sub_sizes', false );
	$created = rest_do_request( $request );
	$f_id    = (int) ( $created->get_data()['id'] ?? 0 );
	if ( $f_id > 0 ) {
		$GLOBALS['ys_nw']['attachments'][] = $f_id;
	}
	$thumb  = $GLOBALS['ys_nw']['tmp'] . '/thumb.jpg';
	$editor = wp_get_image_editor( $jpg );
	$editor->resize( 150, 150, true );
	$editor->save( $thumb, 'image/jpeg' );
	$seen  = [];
	$probe = static function ( $upload ) use ( &$seen ) {
		$seen[] = has_filter( 'image_editor_output_format', '__return_empty_array' );
		return $upload;
	};
	add_filter( 'wp_handle_upload', $probe, 99 );
	$side = new WP_REST_Request( 'POST', '/wp/v2/media/' . $f_id . '/sideload' );
	$side->set_header( 'content-type', 'image/jpeg' );
	$side->set_header( 'content-disposition', 'attachment; filename=ys-nw-6-150x150.jpg' );
	$side->set_body( file_get_contents( $thumb ) );
	$side->set_param( 'image_size', 'thumbnail' );
	$side->set_param( 'convert_format', false );
	$sideloaded = rest_do_request( $side );
	remove_filter( 'wp_handle_upload', $probe, 99 );
	ys_nw_eq( 200, $sideloaded->get_status(), '6 補傳縮圖成功' );
	ys_nw_eq( 'image/webp', $sideloaded->get_data()['mime_type'] ?? null, '6 補傳縮圖照樣轉成 WebP' );
	ys_nw_eq( [ 100 ], $seen, '6 外掛轉完之後，核心為 convert_format=false 掛的 __return_empty_array 還在' );
} else {
	echo "SKIP: 6 需要 WordPress 7.1 以上\n";
}

/* ── 7. 設定頁「目前狀態」照主機能不能輸出 WebP 顯示（審查 N5） ── */
$status_class = 'YangSheep\\WebpTools\\Admin\\YSWebpToolsStatus';
if ( ! class_exists( $status_class ) && defined( 'YS_WEBP_TOOLS_PLUGIN_DIR' ) && is_file( YS_WEBP_TOOLS_PLUGIN_DIR . 'src/Admin/YSWebpToolsStatus.php' ) ) {
	require_once YS_WEBP_TOOLS_PLUGIN_DIR . 'src/Admin/YSWebpToolsStatus.php';
}
$has_probe = class_exists( $status_class ) && method_exists( $status_class, 'host_supports_webp' );
ys_nw_settings();
$webp_text = static function () use ( $status_class ): string {
	foreach ( $status_class::items( K::all() ) as $item ) {
		if ( 'webp' === $item['key'] ) {
			return $item['text'];
		}
	}
	return '';
};
add_filter( 'wp_image_editors', $no_webp_only );
$probe_off = $has_probe ? $status_class::host_supports_webp() : null;
$text_off  = $webp_text();
remove_filter( 'wp_image_editors', $no_webp_only );
add_filter( 'wp_image_editors', $no_webp_first );
$probe_mixed = $has_probe ? $status_class::host_supports_webp() : null;
remove_filter( 'wp_image_editors', $no_webp_first );
$probe_on = $has_probe ? $status_class::host_supports_webp() : null;
$text_on  = $webp_text();
ys_nw_eq( false, $probe_off, '7 只有不支援 WebP 的編輯器：偵測為不支援' );
ys_nw_eq( '未生效（主機的圖片處理元件不支援 WebP）', $text_off, '7 只有不支援 WebP 的編輯器：狀態寫未生效與原因' );
ys_nw_eq( true, $probe_mixed, '7 第一個不支援、第二個支援：偵測為支援（和轉檔挑編輯器一致）' );
ys_nw_eq( true, $probe_on, '7 一般主機（GD 支援 WebP）：偵測為支援' );
ys_nw_eq( '已開啟（品質 82）', $text_on, '7 一般主機：狀態照常已開啟' );

exit( $GLOBALS['ys_nw']['fail'] > 0 ? 1 : 0 );
