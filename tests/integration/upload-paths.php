<?php
/**
 * 整合測試：每個上傳入口都會問 ys_webp_tools_convert_upload（1.2.4）
 *
 * 要在已啟用本外掛的 WordPress 裡跑，PHP 需有 GD 或 Imagick 的 WebP：
 *   php -d extension=gd wp-cli.phar eval-file tests/integration/upload-paths.php --path=站台路徑
 *
 * 會暫時改本外掛設定、建立測試附件，結束（含中途失敗）時還原設定、刪掉附件與檔案。
 * 只能在測試站跑。
 *
 * 入口：
 *   A. wp_handle_upload()：媒體庫視窗、媒體新增頁、REST multipart 上傳最後都走這裡（context=upload）
 *   B. media_handle_upload()：async-upload.php 建附件的同一個函式
 *   C. media_handle_sideload()：media_sideload_image()、WP-CLI 匯入（context=sideload）
 *   D. REST POST /wp/v2/media 原始內容上傳（wp_handle_sideload）
 *   E. WP 7.1 瀏覽器端處理：REST 建附件不產縮圖，再由 /wp/v2/media/{id}/sideload 補傳子尺寸
 *   F. wp_upload_bits()：不經過 wp_handle_upload，本來就不轉
 *   G. 保留原始檔（伺服器那條路），對照 E4 的瀏覽器端處理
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
if ( ! function_exists( 'imagecreatetruecolor' ) || ! wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
	fwrite( STDERR, "SKIP: PHP 沒有可輸出 WebP 的影像函式庫\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$GLOBALS['ys_it'] = [
	'pass'        => 0,
	'fail'        => 0,
	'attachments' => [],
	'files'       => [],
	'settings'    => K::all(),
	'seen'        => [],
	'tmp'         => trailingslashit( get_temp_dir() ) . 'ys-webp-it-' . wp_generate_password( 6, false ),
];

function ys_it_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_it']['pass'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_it']['fail'];
	echo "FAIL: {$message}\n";
}

function ys_it_eq( $expected, $actual, string $message ): void {
	$ok = ( $expected === $actual );
	ys_it_ok( $ok, $ok ? $message : $message . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

/** 結束時一定還原：設定、附件、檔案、$_POST */
register_shutdown_function( static function () {
	$it   = $GLOBALS['ys_it'];
	$dirs = [];
	foreach ( $it['attachments'] as $id ) {
		$file = get_attached_file( $id, true );
		$meta = wp_get_attachment_metadata( $id );
		$dir  = $file ? trailingslashit( dirname( $file ) ) : '';
		if ( $dir ) {
			$dirs[ $dir ] = true;
		}
		$all  = $file ? [ $file ] : [];
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
			if ( ! empty( $size['file'] ) && $dir ) {
				$all[] = $dir . $size['file'];
			}
		}
		if ( ! empty( $meta['original_image'] ) && $dir ) {
			$all[] = $dir . $meta['original_image'];
		}
		wp_delete_attachment( $id, true );
		foreach ( $all as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // Windows 上 wp_delete_attachment 不一定刪得到子尺寸
			}
		}
	}
	foreach ( $it['files'] as $f ) {
		if ( is_file( $f ) ) {
			unlink( $f );
		}
	}
	// 刻意保留的上傳原圖（保留原始檔）與萬一留下的檔：測試檔名都以 ys-it- 開頭
	foreach ( array_keys( $dirs ) as $dir ) {
		foreach ( glob( $dir . 'ys-it-*' ) ?: [] as $f ) {
			unlink( $f );
		}
	}
	foreach ( glob( $it['tmp'] . '/*' ) ?: [] as $f ) {
		unlink( $f );
	}
	if ( is_dir( $it['tmp'] ) ) {
		rmdir( $it['tmp'] );
	}
	foreach ( $it['settings'] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
	$_POST = [];
	$after = K::all();
	$same  = ( wp_json_encode( $after ) === wp_json_encode( $it['settings'] ) );
	echo ( $same ? 'CLEANUP: 設定已還原' : 'CLEANUP-FAIL: 設定沒有還原' ) . '，刪除附件 ' . count( $it['attachments'] ) . " 個\n";
	echo 'SUMMARY: pass=' . $it['pass'] . ' fail=' . $it['fail'] . ' php=' . PHP_VERSION . ' wp=' . get_bloginfo( 'version' ) . "\n";
} );

wp_mkdir_p( $GLOBALS['ys_it']['tmp'] );
wp_set_current_user( 1 );

// E 段要用 WP 7.1 的子尺寸補傳路由：必須在 REST 伺服器第一次建立前打開瀏覽器端處理
if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
}

/** 產生測試圖 */
function ys_it_image( string $name, int $w, int $h ): string {
	$path = $GLOBALS['ys_it']['tmp'] . '/src-' . $name;
	$im   = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 143, 168, 184 ) );
	imagefilledellipse( $im, intdiv( $w, 2 ), intdiv( $h, 2 ), intdiv( $w, 2 ), intdiv( $h, 2 ), imagecolorallocate( $im, 125, 171, 142 ) );
	str_ends_with( $name, '.png' ) ? imagepng( $im, $path ) : imagejpeg( $im, $path, 90 );
	return $path;
}

/** 複製成一個「剛上傳的暫存檔」，回傳 $_FILES 形狀 */
function ys_it_tmp_upload( string $src, string $name ): array {
	$tmp = wp_tempnam( $name );
	copy( $src, $tmp );
	$GLOBALS['ys_it']['files'][] = $tmp;
	return [
		'name'     => $name,
		'type'     => wp_check_filetype( $name )['type'],
		'tmp_name' => $tmp,
		'error'    => 0,
		'size'     => filesize( $tmp ),
	];
}

function ys_it_track_file( array $result ): void {
	if ( ! empty( $result['file'] ) ) {
		$GLOBALS['ys_it']['files'][] = $result['file'];
	}
}

function ys_it_track_attachment( $id ): void {
	if ( is_int( $id ) && $id > 0 ) {
		$GLOBALS['ys_it']['attachments'][] = $id;
	}
}

function ys_it_seen_reset(): void {
	$GLOBALS['ys_it']['seen'] = [];
}

/**
 * 附件資料夾裡以 $prefix 開頭、附件卻沒有引用的檔（$allowed＝刻意保留的檔名，例如保留的上傳原圖）
 */
function ys_it_orphans( int $id, string $prefix, array $allowed = [] ): array {
	$file       = (string) get_attached_file( $id, true );
	$meta       = wp_get_attachment_metadata( $id );
	$referenced = [ wp_basename( $file ) ];
	foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
		$referenced[] = (string) ( $size['file'] ?? '' );
	}
	if ( ! empty( $meta['original_image'] ) ) {
		$referenced[] = (string) $meta['original_image'];
	}
	$orphans = [];
	foreach ( glob( dirname( $file ) . '/' . $prefix . '*' ) ?: [] as $path ) {
		$name = wp_basename( $path );
		if ( ! in_array( $name, $referenced, true ) && ! in_array( $name, $allowed, true ) ) {
			$orphans[] = $name;
		}
	}
	sort( $orphans );
	return $orphans;
}

/** 附件主檔與各尺寸的副檔名 */
function ys_it_exts( int $id ): array {
	$meta = wp_get_attachment_metadata( $id );
	$exts = [ 'main' => strtolower( pathinfo( (string) get_attached_file( $id ), PATHINFO_EXTENSION ) ) ];
	foreach ( (array) ( $meta['sizes'] ?? [] ) as $name => $size ) {
		$exts[ $name ] = strtolower( pathinfo( (string) $size['file'], PATHINFO_EXTENSION ) );
	}
	return $exts;
}

// 測試設定：轉 WebP 開、品質 82，其餘預設
foreach ( [
	K::MASTER_ENABLED     => true,
	K::WEBP_ENABLED       => true,
	K::WEBP_QUALITY       => 82,
	K::WEBP_FORMATS       => [ 'jpeg', 'png' ],
	K::WEBP_KEEP_ORIGINAL => false,
	K::RESIZE_ENABLED     => false,
	K::DISABLED_SIZES     => [],
] as $key => $value ) {
	Repo::set( $key, $value );
}
Repo::flush_cache();

// README 範例 filter（一字不差），外加一個記錄器排在後面
add_filter( 'ys_webp_tools_convert_upload', function ( $convert, $file ) {
	$context = isset( $_POST['myplugin_upload_context'] ) ? sanitize_key( wp_unslash( $_POST['myplugin_upload_context'] ) ) : '';
	if ( 'email_logo' === $context ) {
		return false;
	}
	return $convert;
}, 10, 2 );
add_filter( 'ys_webp_tools_convert_upload', static function ( $convert, $file ) {
	$GLOBALS['ys_it']['seen'][] = [ 'file' => wp_basename( $file['file'] ), 'type' => $file['type'], 'convert' => $convert, 'keys' => array_keys( $file ) ];
	return $convert;
}, 99, 2 );

$png = ys_it_image( 'logo.png', 600, 300 );
$jpg = ys_it_image( 'photo.jpg', 900, 600 );

/* ── A. wp_handle_upload() ─────────────────────────── */
ys_it_seen_reset();
$_POST = [ 'action' => 'upload-attachment', 'myplugin_upload_context' => 'email_logo' ];
$file  = ys_it_tmp_upload( $png, 'ys-it-a-logo.png' );
$a1    = wp_handle_upload( $file, [ 'test_form' => false, 'action' => 'ys_webp_it_upload' ] );
ys_it_track_file( $a1 );
ys_it_eq( 'image/png', $a1['type'] ?? null, 'A wp_handle_upload：帶 email_logo 時保留 PNG' );
ys_it_ok( str_ends_with( (string) ( $a1['file'] ?? '' ), '.png' ) && is_file( (string) $a1['file'] ), 'A 原檔留在 uploads' );
ys_it_eq( 1, count( $GLOBALS['ys_it']['seen'] ), 'A filter 被呼叫一次' );
ys_it_eq( false, $GLOBALS['ys_it']['seen'][0]['convert'] ?? null, 'A filter 執行時讀得到 $_POST 的 myplugin_upload_context' );
ys_it_eq( [ 'file', 'url', 'type' ], $GLOBALS['ys_it']['seen'][0]['keys'] ?? null, 'A filter 第二個參數是 wp_handle_upload 結果（file／url／type）' );

ys_it_seen_reset();
$_POST = [ 'action' => 'upload-attachment' ];
$file  = ys_it_tmp_upload( $png, 'ys-it-a-banner.png' );
$a2    = wp_handle_upload( $file, [ 'test_form' => false, 'action' => 'ys_webp_it_upload' ] );
ys_it_track_file( $a2 );
ys_it_eq( 'image/webp', $a2['type'] ?? null, 'A wp_handle_upload：沒帶參數照轉 WebP' );
ys_it_ok( is_file( (string) $a2['file'] ) && ! file_exists( str_replace( '.webp', '.png', (string) $a2['file'] ) ), 'A 照轉時刪掉原 PNG' );
ys_it_eq( true, $GLOBALS['ys_it']['seen'][0]['convert'] ?? null, 'A 沒帶參數 filter 收到 true' );

/* ── B. media_handle_upload()（async-upload.php 用的函式）──── */
ys_it_seen_reset();
$_POST  = [ 'action' => 'upload-attachment', 'myplugin_upload_context' => 'email_logo' ];
$_FILES = [ 'async-upload' => ys_it_tmp_upload( $png, 'ys-it-b-logo.png' ) ];
$b1     = media_handle_upload( 'async-upload', 0, [], [ 'test_form' => false, 'action' => 'ys_webp_it_upload' ] );
ys_it_track_attachment( $b1 );
ys_it_ok( is_int( $b1 ), 'B media_handle_upload：建立附件' );
ys_it_eq( 'image/png', get_post_mime_type( $b1 ), 'B 帶 email_logo：附件是 PNG' );
$exts = ys_it_exts( (int) $b1 );
ys_it_eq( [ 'png' ], array_values( array_unique( $exts ) ), 'B 帶 email_logo：主檔與縮圖都是 PNG' );

ys_it_seen_reset();
$_POST  = [ 'action' => 'upload-attachment' ];
$_FILES = [ 'async-upload' => ys_it_tmp_upload( $jpg, 'ys-it-b-photo.jpg' ) ];
$b2     = media_handle_upload( 'async-upload', 0, [], [ 'test_form' => false, 'action' => 'ys_webp_it_upload' ] );
ys_it_track_attachment( $b2 );
ys_it_eq( 'image/webp', get_post_mime_type( $b2 ), 'B 沒帶參數：附件是 WebP' );
$exts = ys_it_exts( (int) $b2 );
ys_it_eq( [ 'webp' ], array_values( array_unique( $exts ) ), 'B 沒帶參數：主檔與縮圖都是 WebP' );
ys_it_ok( count( $exts ) >= 3, 'B 有產生縮圖' );
$_FILES = [];

/* ── C. media_handle_sideload()（media_sideload_image、WP-CLI 匯入）──── */
ys_it_seen_reset();
$_POST = [ 'myplugin_upload_context' => 'email_logo' ];
$c1    = media_handle_sideload( ys_it_tmp_upload( $png, 'ys-it-c-logo.png' ), 0 );
ys_it_track_attachment( $c1 );
ys_it_eq( 'image/png', get_post_mime_type( $c1 ), 'C media_handle_sideload：filter 回 false 保留 PNG' );
ys_it_eq( 1, count( $GLOBALS['ys_it']['seen'] ), 'C filter 被呼叫一次' );

ys_it_seen_reset();
$_POST = [];
$c2    = media_handle_sideload( ys_it_tmp_upload( $jpg, 'ys-it-c-photo.jpg' ), 0 );
ys_it_track_attachment( $c2 );
ys_it_eq( 'image/webp', get_post_mime_type( $c2 ), 'C media_handle_sideload：預設照轉' );

/* ── D. REST POST /wp/v2/media 原始內容（wp_handle_sideload）──── */
$keep_by_name = static function ( $convert, $file ) {
	return 'ys-it-d-keep.png' === wp_basename( $file['file'] ) ? false : $convert;
};
add_filter( 'ys_webp_tools_convert_upload', $keep_by_name, 20, 2 );

function ys_it_finalize( int $id, array $sub_sizes ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', '/wp/v2/media/' . $id . '/finalize' );
	$request->set_param( 'sub_sizes', $sub_sizes );
	return rest_do_request( $request );
}

function ys_it_rest_raw( string $route, string $src, string $name, array $params = [] ): WP_REST_Response {
	$request = new WP_REST_Request( 'POST', $route );
	$request->set_header( 'content-type', wp_check_filetype( $name )['type'] );
	$request->set_header( 'content-disposition', 'attachment; filename=' . $name );
	$request->set_body( file_get_contents( $src ) );
	foreach ( $params as $k => $v ) {
		$request->set_param( $k, $v );
	}
	return rest_do_request( $request );
}

ys_it_seen_reset();
$d1 = ys_it_rest_raw( '/wp/v2/media', $png, 'ys-it-d-keep.png' );
ys_it_track_attachment( (int) ( $d1->get_data()['id'] ?? 0 ) );
ys_it_eq( 201, $d1->get_status(), 'D REST 原始內容上傳成功' );
ys_it_eq( 'image/png', $d1->get_data()['mime_type'] ?? null, 'D REST：filter 回 false 保留 PNG' );

ys_it_seen_reset();
$d2 = ys_it_rest_raw( '/wp/v2/media', $jpg, 'ys-it-d-photo.jpg' );
ys_it_track_attachment( (int) ( $d2->get_data()['id'] ?? 0 ) );
ys_it_eq( 'image/webp', $d2->get_data()['mime_type'] ?? null, 'D REST：預設照轉' );
ys_it_eq( 1, count( $GLOBALS['ys_it']['seen'] ), 'D REST：filter 被呼叫一次' );

/* ── E. WP 7.1 瀏覽器端處理：子尺寸補傳跟著主檔 ──── */
if ( function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	$routes = rest_get_server()->get_routes();
	ys_it_ok( isset( $routes['/wp/v2/media/(?P<id>[\d]+)/sideload'] ), 'E 子尺寸補傳路由存在' );

	// E1 主檔照轉成 WebP → 補傳的 JPEG 縮圖也轉
	ys_it_seen_reset();
	$e1 = ys_it_rest_raw( '/wp/v2/media', $jpg, 'ys-it-e-photo.jpg', [ 'generate_sub_sizes' => false ] );
	$e1_id = (int) ( $e1->get_data()['id'] ?? 0 );
	ys_it_track_attachment( $e1_id );
	ys_it_eq( 'image/webp', get_post_mime_type( $e1_id ), 'E1 主檔轉成 WebP' );
	ys_it_eq( [], (array) ( wp_get_attachment_metadata( $e1_id )['sizes'] ?? [] ), 'E1 伺服器沒有產生縮圖（交給瀏覽器）' );
	$thumb = $GLOBALS['ys_it']['tmp'] . '/thumb.jpg';
	$editor = wp_get_image_editor( $jpg );
	$editor->resize( 150, 150, true );
	$editor->save( $thumb, 'image/jpeg' );
	$base = pathinfo( (string) get_attached_file( $e1_id ), PATHINFO_FILENAME );
	ys_it_seen_reset();
	$e1s = ys_it_rest_raw( '/wp/v2/media/' . $e1_id . '/sideload', $thumb, $base . '-150x150.jpg', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	ys_it_eq( 200, $e1s->get_status(), 'E1 補傳 thumbnail 成功' );
	ys_it_eq( 'image/webp', $e1s->get_data()['mime_type'] ?? null, 'E1 主檔是 WebP：補傳的縮圖也轉 WebP' );
	ys_it_eq( true, $GLOBALS['ys_it']['seen'][0]['convert'] ?? null, 'E1 filter 收到 true' );
	$e1f = ys_it_finalize( $e1_id, [ $e1s->get_data() ] );
	ys_it_eq( 200, $e1f->get_status(), 'E1 finalize 成功' );
	$meta = wp_get_attachment_metadata( $e1_id );
	ys_it_ok( str_ends_with( (string) ( $meta['sizes']['thumbnail']['file'] ?? '' ), '.webp' ), 'E1 finalize 後 thumbnail 記在附件上且是 .webp' );

	// E2 主檔保留 PNG（filter 只對主檔回 false）→ 補傳的 PNG 縮圖預設也保留
	add_filter( 'ys_webp_tools_convert_upload', $e2_keep = static function ( $convert, $file ) {
		return 'ys-it-e-logo.png' === wp_basename( $file['file'] ) ? false : $convert;
	}, 20, 2 );
	ys_it_seen_reset();
	$e2 = ys_it_rest_raw( '/wp/v2/media', $png, 'ys-it-e-logo.png', [ 'generate_sub_sizes' => false ] );
	$e2_id = (int) ( $e2->get_data()['id'] ?? 0 );
	ys_it_track_attachment( $e2_id );
	ys_it_eq( 'image/png', get_post_mime_type( $e2_id ), 'E2 主檔保留 PNG' );
	$thumb2 = $GLOBALS['ys_it']['tmp'] . '/thumb2.png';
	$editor = wp_get_image_editor( $png );
	$editor->resize( 150, 150, true );
	$editor->save( $thumb2, 'image/png' );
	ys_it_seen_reset();
	$e2s = ys_it_rest_raw( '/wp/v2/media/' . $e2_id . '/sideload', $thumb2, 'ys-it-e-logo-150x150.png', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	ys_it_eq( 200, $e2s->get_status(), 'E2 補傳 thumbnail 成功' );
	ys_it_eq( 'image/png', $e2s->get_data()['mime_type'] ?? null, 'E2 主檔是 PNG：補傳的縮圖預設也保留 PNG' );
	ys_it_eq( false, $GLOBALS['ys_it']['seen'][0]['convert'] ?? null, 'E2 filter 收到 false（跟著主檔）' );
	ys_it_ok( ! file_exists( dirname( (string) get_attached_file( $e2_id ) ) . '/ys-it-e-logo-150x150.webp' ), 'E2 沒有多出 WebP 縮圖' );
	$e2f = ys_it_finalize( $e2_id, [ $e2s->get_data() ] );
	ys_it_eq( 200, $e2f->get_status(), 'E2 finalize 成功' );
	ys_it_ok( str_ends_with( (string) ( wp_get_attachment_metadata( $e2_id )['sizes']['thumbnail']['file'] ?? '' ), '.png' ), 'E2 finalize 後 thumbnail 記在附件上且是 .png' );
	remove_filter( 'ys_webp_tools_convert_upload', $e2_keep, 20 );

	// E3 補傳請求結束後，一般上傳恢復預設照轉
	ys_it_seen_reset();
	$e3 = ys_it_rest_raw( '/wp/v2/media', $png, 'ys-it-e-after.png' );
	ys_it_track_attachment( (int) ( $e3->get_data()['id'] ?? 0 ) );
	ys_it_eq( 'image/webp', $e3->get_data()['mime_type'] ?? null, 'E3 補傳結束後一般上傳照轉' );

	// E4 開「保留原始檔」：使用者上傳的原圖保留；瀏覽器補傳的縮圖與 scaled 轉成 WebP 後，原格式那份不能留成孤兒檔
	Repo::set( K::WEBP_KEEP_ORIGINAL, true );
	Repo::flush_cache();
	$big   = ys_it_image( 'big.jpg', 3000, 1800 );
	$e4    = ys_it_rest_raw( '/wp/v2/media', $big, 'ys-it-e-keep.jpg', [ 'generate_sub_sizes' => false ] );
	$e4_id = (int) ( $e4->get_data()['id'] ?? 0 );
	ys_it_track_attachment( $e4_id );
	$e4_dir = dirname( (string) get_attached_file( $e4_id ) );
	ys_it_eq( 'image/webp', get_post_mime_type( $e4_id ), 'E4 保留原始檔：主檔轉成 WebP' );
	ys_it_ok( is_file( $e4_dir . '/ys-it-e-keep.jpg' ), 'E4 保留原始檔：使用者上傳的原圖留著' );
	$t4     = $GLOBALS['ys_it']['tmp'] . '/t4.jpg';
	$editor = wp_get_image_editor( $big );
	$editor->resize( 150, 150, true );
	$editor->save( $t4, 'image/jpeg' );
	$s4     = $GLOBALS['ys_it']['tmp'] . '/s4.jpg';
	$editor = wp_get_image_editor( $big );
	$editor->resize( 2560, 2560, false );
	$editor->save( $s4, 'image/jpeg' );
	$e4t = ys_it_rest_raw( '/wp/v2/media/' . $e4_id . '/sideload', $t4, 'ys-it-e-keep-150x150.jpg', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	ys_it_eq( 'image/webp', $e4t->get_data()['mime_type'] ?? null, 'E4 補傳縮圖轉成 WebP' );
	ys_it_ok( ! file_exists( $e4_dir . '/ys-it-e-keep-150x150.jpg' ), 'E4 補傳縮圖：原格式那份沒留下' );
	$e4s = ys_it_rest_raw( '/wp/v2/media/' . $e4_id . '/sideload', $s4, 'ys-it-e-keep-scaled.jpg', [ 'image_size' => 'scaled', 'convert_format' => false ] );
	ys_it_eq( 200, $e4s->get_status(), 'E4 補傳 scaled 成功' );
	ys_it_ok( ! file_exists( $e4_dir . '/ys-it-e-keep-scaled.jpg' ), 'E4 補傳 scaled：原格式那份沒留下' );
	$e4f = ys_it_finalize( $e4_id, [ $e4t->get_data(), $e4s->get_data() ] );
	ys_it_eq( 200, $e4f->get_status(), 'E4 finalize 成功' );
	$meta4 = wp_get_attachment_metadata( $e4_id );
	ys_it_ok(
		str_ends_with( (string) ( $meta4['file'] ?? '' ), 'ys-it-e-keep-scaled.webp' ) && 'ys-it-e-keep.webp' === ( $meta4['original_image'] ?? '' ),
		'E4 主檔換成 scaled 的 WebP，original_image 記原本的 WebP'
	);
	ys_it_eq( [], ys_it_orphans( $e4_id, 'ys-it-e-keep', [ 'ys-it-e-keep.jpg' ] ), 'E4 沒有孤兒檔（除了刻意保留的上傳原圖）' );
	Repo::set( K::WEBP_KEEP_ORIGINAL, false );
	Repo::flush_cache();

	// E5 補傳 image_size=source_original（核心保留的原始格式檔）：不轉，原檔照留，附件記原格式（審查 CE4）
	foreach ( [ true, false ] as $keep ) {
		$label = $keep ? '保留原始檔開' : '保留原始檔關';
		$tag   = $keep ? 'keep' : 'nokeep';
		Repo::set( K::WEBP_KEEP_ORIGINAL, $keep );
		Repo::flush_cache();
		$e5    = ys_it_rest_raw( '/wp/v2/media', $jpg, 'ys-it-e5-' . $tag . '.jpg', [ 'generate_sub_sizes' => false ] );
		$e5_id = (int) ( $e5->get_data()['id'] ?? 0 );
		ys_it_track_attachment( $e5_id );
		$e5_dir = dirname( (string) get_attached_file( $e5_id ) );
		ys_it_seen_reset();
		$e5s = ys_it_rest_raw( '/wp/v2/media/' . $e5_id . '/sideload', $jpg, 'ys-it-e5-' . $tag . '-source.jpg', [ 'image_size' => 'source_original', 'convert_format' => false ] );
		ys_it_eq( 200, $e5s->get_status(), "E5 {$label}：補傳 source_original 成功" );
		ys_it_eq( 'ys-it-e5-' . $tag . '-source.jpg', $e5s->get_data()['file'] ?? null, "E5 {$label}：回傳的檔名維持 .jpg" );
		ys_it_ok( is_file( $e5_dir . '/ys-it-e5-' . $tag . '-source.jpg' ), "E5 {$label}：原格式檔留著" );
		ys_it_ok( ! file_exists( $e5_dir . '/ys-it-e5-' . $tag . '-source.webp' ), "E5 {$label}：沒有轉出 .webp" );
		ys_it_eq( 0, count( $GLOBALS['ys_it']['seen'] ), "E5 {$label}：不問 filter" );
		$e5f = ys_it_finalize( $e5_id, [ $e5s->get_data() ] );
		ys_it_eq( 200, $e5f->get_status(), "E5 {$label}：finalize 成功" );
		ys_it_eq( 'ys-it-e5-' . $tag . '-source.jpg', wp_get_attachment_metadata( $e5_id )['source_image'] ?? null, "E5 {$label}：附件的 source_image 記原格式檔" );
	}
	Repo::set( K::WEBP_KEEP_ORIGINAL, false );
	Repo::flush_cache();

	// E6 同一張縮圖補傳兩次（瀏覽器重試），保留原始檔開（審查 CE2）
	Repo::set( K::WEBP_KEEP_ORIGINAL, true );
	Repo::flush_cache();
	$e6    = ys_it_rest_raw( '/wp/v2/media', $jpg, 'ys-it-e6.jpg', [ 'generate_sub_sizes' => false ] );
	$e6_id = (int) ( $e6->get_data()['id'] ?? 0 );
	ys_it_track_attachment( $e6_id );
	$e6_dir = dirname( (string) get_attached_file( $e6_id ) );
	$t6     = $GLOBALS['ys_it']['tmp'] . '/t6.jpg';
	$editor = wp_get_image_editor( $jpg );
	$editor->resize( 150, 150, true );
	$editor->save( $t6, 'image/jpeg' );
	$e6a   = ys_it_rest_raw( '/wp/v2/media/' . $e6_id . '/sideload', $t6, 'ys-it-e6-150x150.jpg', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	$e6b   = ys_it_rest_raw( '/wp/v2/media/' . $e6_id . '/sideload', $t6, 'ys-it-e6-150x150.jpg', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	$e6_1  = (string) ( $e6a->get_data()['file'] ?? '' );
	$e6_2  = (string) ( $e6b->get_data()['file'] ?? '' );
	ys_it_ok( 200 === $e6a->get_status() && 200 === $e6b->get_status(), 'E6 兩次補傳都成功' );
	ys_it_ok( '' !== $e6_1 && '' !== $e6_2 && $e6_1 !== $e6_2 && str_ends_with( $e6_2, '.webp' ), 'E6 第二次存成另一個 WebP 檔名，不覆寫第一次的' );
	ys_it_ok( is_file( $e6_dir . '/ys-it-e6.jpg' ) && is_file( (string) get_attached_file( $e6_id ) ), 'E6 上傳原圖與主檔都還在' );
	ys_it_ok( is_file( $e6_dir . '/' . $e6_1 ) && is_file( $e6_dir . '/' . $e6_2 ), 'E6 第二次補傳沒有刪掉第一次的 WebP' );
	ys_it_ok( ! file_exists( $e6_dir . '/ys-it-e6-150x150.jpg' ), 'E6 兩次都沒留下原格式縮圖' );
	$e6f = ys_it_finalize( $e6_id, [ $e6b->get_data() ] );
	ys_it_eq( 200, $e6f->get_status(), 'E6 finalize 成功' );
	ys_it_eq( $e6_2, wp_get_attachment_metadata( $e6_id )['sizes']['thumbnail']['file'] ?? null, 'E6 附件記第二次的縮圖，而且檔案在' );
	ys_it_ok( is_file( $e6_dir . '/' . $e6_2 ), 'E6 附件引用的縮圖在硬碟上' );

	// E7 補傳被核心拒絕（尺寸不符）：不留下任何檔；同一個行程之後的一般上傳照「保留原始檔」留原圖（審查 CE3）
	$e7    = ys_it_rest_raw( '/wp/v2/media', $jpg, 'ys-it-e7.jpg', [ 'generate_sub_sizes' => false ] );
	$e7_id = (int) ( $e7->get_data()['id'] ?? 0 );
	ys_it_track_attachment( $e7_id );
	$e7_dir = dirname( (string) get_attached_file( $e7_id ) );
	$t7     = $GLOBALS['ys_it']['tmp'] . '/t7.jpg';
	$editor = wp_get_image_editor( $jpg );
	$editor->resize( 400, 400, true );
	$editor->save( $t7, 'image/jpeg' );
	$e7s = ys_it_rest_raw( '/wp/v2/media/' . $e7_id . '/sideload', $t7, 'ys-it-e7-400x400.jpg', [ 'image_size' => 'thumbnail', 'convert_format' => false ] );
	ys_it_eq( 400, $e7s->get_status(), 'E7 尺寸不符的補傳被核心拒絕' );
	ys_it_eq( 'rest_upload_dimension_mismatch', $e7s->get_data()['code'] ?? null, 'E7 拒絕原因是尺寸不符' );
	ys_it_ok( ! file_exists( $e7_dir . '/ys-it-e7-400x400.jpg' ) && ! file_exists( $e7_dir . '/ys-it-e7-400x400.webp' ), 'E7 被拒的補傳不留下 .jpg 也不留下 .webp' );
	ys_it_eq( [], ys_it_orphans( $e7_id, 'ys-it-e7', [ 'ys-it-e7.jpg' ] ), 'E7 附件資料夾沒有孤兒檔（除了刻意保留的上傳原圖）' );
	$e7b = media_handle_sideload( ys_it_tmp_upload( $jpg, 'ys-it-e7-after.jpg' ), 0 );
	ys_it_track_attachment( $e7b );
	ys_it_ok( is_file( dirname( (string) get_attached_file( (int) $e7b ) ) . '/ys-it-e7-after.jpg' ), 'E7 之後一般上傳的原圖照「保留原始檔」留著（補傳記號已清）' );
	Repo::set( K::WEBP_KEEP_ORIGINAL, false );
	Repo::flush_cache();

	remove_filter( 'wp_client_side_media_processing_enabled', '__return_true' );
} else {
	echo "SKIP: E 需要 WordPress 7.1 以上（瀏覽器端處理）\n";
}
remove_filter( 'ys_webp_tools_convert_upload', $keep_by_name, 20 );

/* ── F. wp_upload_bits()：不經過 wp_handle_upload ──── */
ys_it_seen_reset();
$f1 = wp_upload_bits( 'ys-it-f-bits.png', null, file_get_contents( $png ) );
ys_it_track_file( $f1 );
ys_it_ok( empty( $f1['error'] ) && str_ends_with( (string) $f1['file'], '.png' ), 'F wp_upload_bits：保持原檔（不轉）' );
ys_it_eq( 0, count( $GLOBALS['ys_it']['seen'] ), 'F wp_upload_bits：不呼叫 filter' );

/* ── G. 保留原始檔（伺服器那條路，對照用）──── */
Repo::set( K::WEBP_KEEP_ORIGINAL, true );
Repo::flush_cache();
$g1 = media_handle_sideload( ys_it_tmp_upload( $jpg, 'ys-it-g-keep.jpg' ), 0 );
ys_it_track_attachment( $g1 );
$g_dir = dirname( (string) get_attached_file( (int) $g1 ) );
ys_it_eq( 'image/webp', get_post_mime_type( $g1 ), 'G 保留原始檔：伺服器那條路主檔轉 WebP' );
ys_it_ok( is_file( $g_dir . '/ys-it-g-keep.jpg' ), 'G 使用者上傳的原圖留著' );
ys_it_eq( [ 'webp' ], array_values( array_unique( ys_it_exts( (int) $g1 ) ) ), 'G 縮圖都是 WebP' );
ys_it_eq( [], ys_it_orphans( (int) $g1, 'ys-it-g-keep', [ 'ys-it-g-keep.jpg' ] ), 'G 沒有孤兒檔（除了刻意保留的上傳原圖）' );
Repo::set( K::WEBP_KEEP_ORIGINAL, false );
Repo::flush_cache();

exit( $GLOBALS['ys_it']['fail'] > 0 ? 1 : 0 );
