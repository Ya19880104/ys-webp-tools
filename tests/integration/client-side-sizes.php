<?php
/**
 * 整合測試：WordPress 7.1 瀏覽器端處理時，「停用縮圖尺寸」照樣生效（1.2.4）
 *
 * 要在已啟用本外掛的 WordPress 7.1 以上跑，PHP 需有 GD 或 Imagick：
 *   php -d extension=gd wp-cli.phar eval-file tests/integration/client-side-sizes.php --path=站台路徑
 *
 * 會暫時改本外掛設定、建立測試附件，結束（含中途失敗）時還原設定、刪掉附件與檔案。只能在測試站跑。
 *
 * 瀏覽器端處理的流程：REST 建附件時帶 generate_sub_sizes=false，伺服器不產縮圖；
 * 瀏覽器照回應的 missing_image_sizes 做縮圖、逐一補傳，大圖門檻取 REST 首頁的 image_size_threshold。
 *
 * @package YangSheep\WebpTools\Tests
 */

use YangSheep\WebpTools\Database\YSWebpToolsSettingsRepo as Repo;
use YangSheep\WebpTools\Modules\YSThumbnailManager;
use YangSheep\WebpTools\Settings\YSSettingKeys as K;

if ( ! defined( 'ABSPATH' ) || ! class_exists( YSThumbnailManager::class ) ) {
	fwrite( STDERR, "SKIP: 需要在啟用 YS WebP Tools 的 WordPress 裡執行（wp eval-file）\n" );
	exit( 2 );
}
if ( ! function_exists( 'wp_is_client_side_media_processing_enabled' ) ) {
	fwrite( STDERR, "SKIP: 需要 WordPress 7.1 以上\n" );
	exit( 2 );
}
if ( ! function_exists( 'imagecreatetruecolor' ) ) {
	fwrite( STDERR, "SKIP: PHP 沒有 GD\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$GLOBALS['ys_cs'] = [
	'pass'        => 0,
	'fail'        => 0,
	'attachments' => [],
	'settings'    => K::all(),
	'tmp'         => trailingslashit( get_temp_dir() ) . 'ys-webp-cs-' . wp_generate_password( 6, false ),
];

function ys_cs_ok( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['ys_cs']['pass'];
		echo "PASS: {$message}\n";
		return;
	}
	++$GLOBALS['ys_cs']['fail'];
	echo "FAIL: {$message}\n";
}

function ys_cs_eq( $expected, $actual, string $message ): void {
	$ok = ( $expected === $actual );
	ys_cs_ok( $ok, $ok ? $message : $message . ' — expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
}

register_shutdown_function( static function () {
	$cs = $GLOBALS['ys_cs'];
	foreach ( $cs['attachments'] as $id ) {
		$file = get_attached_file( $id, true );
		$meta = wp_get_attachment_metadata( $id );
		$dir  = $file ? trailingslashit( dirname( $file ) ) : '';
		$all  = $file ? [ $file ] : [];
		foreach ( (array) ( $meta['sizes'] ?? [] ) as $size ) {
			if ( ! empty( $size['file'] ) && $dir ) {
				$all[] = $dir . $size['file'];
			}
		}
		wp_delete_attachment( $id, true );
		foreach ( $all as $f ) {
			if ( is_file( $f ) ) {
				unlink( $f ); // Windows 上 wp_delete_attachment 不一定刪得到子尺寸
			}
		}
	}
	foreach ( glob( $cs['tmp'] . '/*' ) ?: [] as $f ) {
		unlink( $f );
	}
	if ( is_dir( $cs['tmp'] ) ) {
		rmdir( $cs['tmp'] );
	}
	foreach ( $cs['settings'] as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
	$same = ( wp_json_encode( K::all() ) === wp_json_encode( $cs['settings'] ) );
	echo ( $same ? 'CLEANUP: 設定已還原' : 'CLEANUP-FAIL: 設定沒有還原' ) . '，刪除附件 ' . count( $cs['attachments'] ) . " 個\n";
	echo 'SUMMARY: pass=' . $cs['pass'] . ' fail=' . $cs['fail'] . ' php=' . PHP_VERSION . ' wp=' . get_bloginfo( 'version' ) . "\n";
} );

wp_mkdir_p( $GLOBALS['ys_cs']['tmp'] );
wp_set_current_user( 1 );
// 等同 https 站或 localhost：瀏覽器端處理開著（要在 REST 伺服器建立前）
add_filter( 'wp_client_side_media_processing_enabled', '__return_true' );

function ys_cs_settings( array $settings ): void {
	foreach ( $settings as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
}

function ys_cs_jpeg( string $name, int $w, int $h ): string {
	$path = $GLOBALS['ys_cs']['tmp'] . '/' . $name;
	$im   = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $im, 0, 0, $w, $h, imagecolorallocate( $im, 143, 168, 184 ) );
	imagejpeg( $im, $path, 85 );
	return $path;
}

/** 照區塊編輯器瀏覽器端處理的方式建附件：伺服器不產縮圖 */
function ys_cs_create( string $src, string $name ): array {
	$request = new WP_REST_Request( 'POST', '/wp/v2/media' );
	$request->set_header( 'content-type', 'image/jpeg' );
	$request->set_header( 'content-disposition', 'attachment; filename=' . $name );
	$request->set_body( file_get_contents( $src ) );
	$request->set_param( 'generate_sub_sizes', false );
	$response = rest_do_request( $request );
	$data     = $response->get_data();
	if ( ! empty( $data['id'] ) ) {
		$GLOBALS['ys_cs']['attachments'][] = (int) $data['id'];
	}
	return [ $response->get_status(), $data ];
}

/** 尺寸名稱排序後比較（WordPress 產生縮圖的順序和註冊順序不同） */
function ys_cs_names( $sizes ): array {
	$names = array_keys( (array) $sizes );
	sort( $names );
	return $names;
}

function ys_cs_index(): array {
	$request = new WP_REST_Request( 'GET', '/' );
	$request->set_param( '_fields', 'image_sizes,image_size_threshold' );
	return (array) rest_do_request( $request )->get_data();
}

// 轉檔關掉，只看尺寸（轉檔另有 upload-paths.php）
ys_cs_settings( [
	K::MASTER_ENABLED => true,
	K::WEBP_ENABLED   => false,
	K::RESIZE_ENABLED => false,
	K::DISABLED_SIZES => [ 'medium_large' ],
] );

$photo = ys_cs_jpeg( 'cs-photo.jpg', 1600, 1000 );

// 1) 瀏覽器拿到的 missing_image_sizes 不再有停用尺寸
[ $status, $data ] = ys_cs_create( $photo, 'ys-cs-photo.jpg' );
ys_cs_eq( 201, $status, '1 REST 建附件（generate_sub_sizes=false）' );
$id = (int) ( $data['id'] ?? 0 );
ys_cs_eq( [], (array) ( wp_get_attachment_metadata( $id )['sizes'] ?? [] ), '1 伺服器沒有產生縮圖（交給瀏覽器）' );
$missing = (array) ( $data['missing_image_sizes'] ?? [] );
ys_cs_ok( ! in_array( 'medium_large', $missing, true ), '1 回應的 missing_image_sizes 沒有停用的 medium_large' );
ys_cs_eq( [ 'thumbnail', 'medium', 'large', '1536x1536' ], array_values( $missing ), '1 其他尺寸照常交給瀏覽器做' );
ys_cs_eq( $missing, array_keys( wp_get_missing_image_subsizes( $id ) ), '1 wp_get_missing_image_subsizes() 一致' );

// 2) 上傳中斷後補產生縮圖（wp_update_image_subsizes，伺服器做）也不產生停用尺寸
$meta = wp_update_image_subsizes( $id );
ys_cs_ok( is_array( $meta ), '2 wp_update_image_subsizes 成功' );
ys_cs_eq( ys_cs_names( array_flip( [ 'thumbnail', 'medium', 'large', '1536x1536' ] ) ), ys_cs_names( $meta['sizes'] ?? [] ), '2 補產生的縮圖沒有 medium_large' );
ys_cs_ok( ! file_exists( dirname( (string) get_attached_file( $id ) ) . '/ys-cs-photo-768x480.jpg' ), '2 硬碟上沒有 768×480 檔' );

// 3) 總開關關閉：停用清單不作用，瀏覽器會做 medium_large（與外掛停用時相同）
ys_cs_settings( [ K::MASTER_ENABLED => false ] );
[ , $data_off ] = ys_cs_create( $photo, 'ys-cs-master-off.jpg' );
ys_cs_ok( in_array( 'medium_large', (array) ( $data_off['missing_image_sizes'] ?? [] ), true ), '3 總開關關閉：missing_image_sizes 含 medium_large' );
ys_cs_settings( [ K::MASTER_ENABLED => true ] );

// 4) 停用全部尺寸：瀏覽器一張縮圖都不做
ys_cs_settings( [ K::DISABLED_SIZES => array_keys( YSThumbnailManager::detect_sizes() ) ] );
[ , $data_all ] = ys_cs_create( $photo, 'ys-cs-all-off.jpg' );
ys_cs_eq( [], (array) ( $data_all['missing_image_sizes'] ?? [ 'x' ] ), '4 全部停用：missing_image_sizes 為空' );

// 5) 大圖門檻：REST 首頁的 image_size_threshold（瀏覽器用它決定要不要做 -scaled）
$index = ys_cs_index();
ys_cs_eq( 0, $index['image_size_threshold'] ?? null, '5 停用 scaled：image_size_threshold＝0（瀏覽器不做 -scaled）' );
ys_cs_settings( [ K::DISABLED_SIZES => [ 'medium_large' ] ] );
$index = ys_cs_index();
ys_cs_eq( 2560, $index['image_size_threshold'] ?? null, '5 沒停用 scaled：image_size_threshold＝2560' );
ys_cs_ok( isset( $index['image_sizes']['medium_large'] ), '5 image_sizes 仍列出全部已註冊尺寸（瀏覽器只拿來查寬高）' );

// 6) 伺服器那條路（一般上傳）照舊：停用尺寸不產生
$tmp = wp_tempnam( 'ys-cs-server.jpg' );
copy( $photo, $tmp );
$sid = media_handle_sideload( [ 'name' => 'ys-cs-server.jpg', 'tmp_name' => $tmp ], 0 );
if ( is_int( $sid ) ) {
	$GLOBALS['ys_cs']['attachments'][] = $sid;
}
ys_cs_eq( ys_cs_names( array_flip( [ 'thumbnail', 'medium', 'large', '1536x1536' ] ) ), ys_cs_names( wp_get_attachment_metadata( $sid )['sizes'] ?? [] ), '6 伺服器產生縮圖：沒有 medium_large' );

exit( $GLOBALS['ys_cs']['fail'] > 0 ? 1 : 0 );
