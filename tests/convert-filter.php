<?php
/**
 * ys_webp_tools_convert_upload（1.2.4）：轉檔前最後一關的 filter
 *
 * 不載入 WordPress，影像編輯器用替身（只記錄有沒有被叫、寫出假檔），
 * 驗證：預設照轉、回 false 保留原檔、只在設定會轉時才問、
 * WP 7.1 子尺寸補傳時預設跟著主檔格式，以及 README 範例（看 $_POST）。
 *
 * 執行：php tests/convert-filter.php
 *
 * @package YangSheep\WebpTools\Tests
 */

declare(strict_types=1);

namespace {

	require __DIR__ . '/bootstrap-unit.php';

	/* ── 這支測試額外需要的 WordPress 替身 ── */
	class WP_Error {
		public function __construct( public string $code = '', public string $message = '' ) {}
	}
	class WP_REST_Request implements ArrayAccess {
		public function __construct( private array $params = [] ) {}
		public function offsetExists( mixed $offset ): bool {
			return isset( $this->params[ $offset ] );
		}
		public function offsetGet( mixed $offset ): mixed {
			return $this->params[ $offset ] ?? null;
		}
		public function offsetSet( mixed $offset, mixed $value ): void {
			$this->params[ $offset ] = $value;
		}
		public function offsetUnset( mixed $offset ): void {
			unset( $this->params[ $offset ] );
		}
	}
	class WP_REST_Controller {}
	class WP_REST_Attachments_Controller extends WP_REST_Controller {}

	final class YS_Test_Editor {
		public int $quality = 0;
		public function __construct( public string $source ) {}
		public function set_quality( $quality ) {
			$this->quality = (int) $quality;
			return true;
		}
		public function save( $path, $mime ) {
			$GLOBALS['ys_test_editor_saves'][] = [ $this->source, $path, $mime, $this->quality ];
			if ( ! empty( $GLOBALS['ys_test_editor_fail'] ) ) {
				return new WP_Error( 'save_failed', 'fail' );
			}
			file_put_contents( $path, 'RIFF-fake-webp' );
			return [ 'path' => $path, 'file' => basename( $path ), 'mime-type' => 'image/webp' ];
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function wp_get_image_editor( $path ) {
		$GLOBALS['ys_test_editor_opens'][] = $path;
		return new YS_Test_Editor( (string) $path );
	}
	function wp_delete_file( $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
	}
	function wp_unique_filename( $dir, $name ) {
		$info = pathinfo( $name );
		$i    = 1;
		while ( file_exists( $dir . '/' . $info['filename'] . '-' . $i . '.' . $info['extension'] ) ) {
			++$i;
		}
		return $info['filename'] . '-' . $i . '.' . $info['extension'];
	}
	function wp_raise_memory_limit( $context = 'admin' ) {
		return false;
	}
	function wp_convert_hr_to_bytes( $value ) {
		return -1;
	}
	function wp_get_upload_dir() {
		return [ 'basedir' => YS_TEST_UPLOADS, 'baseurl' => 'http://example.test/wp-content/uploads' ];
	}
	function home_url( $path = '' ) {
		return 'http://example.test' . $path;
	}
	function trailingslashit( $value ) {
		return rtrim( (string) $value, '/\\' ) . '/';
	}
	function get_post_mime_type( $post = null ) {
		return $GLOBALS['ys_test_mimes'][ (int) $post ] ?? false;
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}

	define( 'YS_TEST_UPLOADS', str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-webp-unit-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) ) );
	mkdir( YS_TEST_UPLOADS, 0777, true );

	require_once YS_WEBP_TEST_ROOT . '/src/Modules/YSWebpConverter.php';
}

namespace YangSheep\WebpTools\Tests {

	use YangSheep\WebpTools\Modules\YSWebpConverter;
	use YangSheep\WebpTools\Settings\YSSettingKeys as K;

	/**
	 * 在暫存 uploads 放一個上傳檔，回傳 wp_handle_upload 形狀的陣列
	 */
	function upload( string $name, string $mime ): array {
		$path = YS_TEST_UPLOADS . '/' . $name;
		file_put_contents( $path, 'original-' . $name );
		return [ 'file' => $path, 'url' => 'http://example.test/wp-content/uploads/' . $name, 'type' => $mime ];
	}

	function reset_calls(): void {
		$GLOBALS['ys_test_editor_opens'] = [];
		$GLOBALS['ys_test_editor_saves'] = [];
		$GLOBALS['ys_test_filter_calls'] = [];
		$GLOBALS['ys_test_editor_fail']  = false;
		remove_all_filters( YSWebpConverter::FILTER_CONVERT_UPLOAD );
	}

	function filter_calls(): array {
		return $GLOBALS['ys_test_filter_calls'][ YSWebpConverter::FILTER_CONVERT_UPLOAD ] ?? [];
	}

	$on = [ K::MASTER_ENABLED => true, K::WEBP_ENABLED => true, K::WEBP_QUALITY => 82, K::WEBP_FORMATS => [ 'jpeg', 'png' ] ];
	ys_t_settings( $on );

	$c = new YSWebpConverter();
	ys_t_eq( 'ys_webp_tools_convert_upload', YSWebpConverter::FILTER_CONVERT_UPLOAD, 'filter 名稱' );
	ys_t_eq( 20, has_filter( 'wp_handle_upload', [ $c, 'convert_on_upload' ] ), '轉檔仍掛在 wp_handle_upload priority 20' );
	ys_t_eq( 10, has_filter( 'rest_request_before_callbacks', [ $c, 'remember_rest_sideload' ] ), '掛 REST 請求開始' );
	ys_t_eq( 10, has_filter( 'rest_request_after_callbacks', [ $c, 'forget_rest_sideload' ] ), '掛 REST 請求結束' );

	// 1) 沒人掛 filter：照轉（與 1.2.3 相同）
	reset_calls();
	$in  = upload( 'photo.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( 'image/webp', $out['type'], '沒掛 filter：轉成 WebP' );
	ys_t_eq( YS_TEST_UPLOADS . '/photo.webp', $out['file'], '沒掛 filter：WebP 路徑' );
	ys_t_eq( 'http://example.test/wp-content/uploads/photo.webp', $out['url'], '沒掛 filter：WebP 網址' );
	ys_t_ok( ! file_exists( $in['file'] ), '沒掛 filter：預設刪掉原檔' );
	ys_t_eq( 1, count( filter_calls() ), '沒掛 filter：仍呼叫一次 filter' );
	ys_t_eq( [ true, $in ], filter_calls()[0], 'filter 參數＝( true, wp_handle_upload 結果 )' );
	ys_t_eq( 82, $GLOBALS['ys_test_editor_saves'][0][3], '品質照設定 82' );

	// 2) filter 回 false：原樣回傳、不開影像編輯器、原檔還在
	reset_calls();
	add_filter( YSWebpConverter::FILTER_CONVERT_UPLOAD, static fn () => false );
	$in  = upload( 'logo.png', 'image/png' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( $in, $out, 'filter 回 false：回傳與原本完全相同' );
	ys_t_ok( file_exists( $in['file'] ), 'filter 回 false：原檔還在' );
	ys_t_ok( ! file_exists( YS_TEST_UPLOADS . '/logo.webp' ), 'filter 回 false：沒有產生 WebP' );
	ys_t_eq( [], $GLOBALS['ys_test_editor_opens'], 'filter 回 false：沒開影像編輯器' );

	// 3) filter 只看得到這個檔：可依檔名決定
	reset_calls();
	add_filter(
		YSWebpConverter::FILTER_CONVERT_UPLOAD,
		static function ( $convert, $file ) {
			return str_contains( basename( $file['file'] ), 'keep' ) ? false : $convert;
		},
		10,
		2
	);
	$keep = $c->convert_on_upload( upload( 'keep-me.jpg', 'image/jpeg' ) );
	$conv = $c->convert_on_upload( upload( 'convert-me.jpg', 'image/jpeg' ) );
	ys_t_eq( 'image/jpeg', $keep['type'], '依檔名保留' );
	ys_t_eq( 'image/webp', $conv['type'], '其他照轉' );

	// 4) 設定本來就不會轉時，不問 filter
	foreach ( [
		'總開關關閉'           => [ array_merge( $on, [ K::MASTER_ENABLED => false ] ), 'a.jpg', 'image/jpeg' ],
		'上傳時轉 WebP 關閉'   => [ array_merge( $on, [ K::WEBP_ENABLED => false ] ), 'b.jpg', 'image/jpeg' ],
		'格式不在勾選清單'     => [ $on, 'c.gif', 'image/gif' ],
		'本來就是 WebP'        => [ $on, 'd.webp', 'image/webp' ],
		'SVG'                  => [ $on, 'e.svg', 'image/svg+xml' ],
	] as $why => [ $settings, $name, $mime ] ) {
		reset_calls();
		ys_t_settings( $settings );
		$in  = upload( $name, $mime );
		$out = $c->convert_on_upload( $in );
		ys_t_eq( $in, $out, "{$why}：原樣回傳" );
		ys_t_eq( 0, count( filter_calls() ), "{$why}：不呼叫 filter" );
	}
	ys_t_settings( $on );

	// 5) 上傳錯誤或非陣列：不呼叫 filter
	reset_calls();
	ys_t_eq( [ 'error' => 'x' ], $c->convert_on_upload( [ 'error' => 'x' ] ), '上傳錯誤原樣回傳' );
	ys_t_eq( 0, count( filter_calls() ), '上傳錯誤不呼叫 filter' );

	// 6) filter 回 true 但轉檔失敗：保留原檔
	reset_calls();
	$GLOBALS['ys_test_editor_fail'] = true;
	$in  = upload( 'broken.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( $in, $out, '轉檔失敗：原樣回傳' );
	ys_t_ok( file_exists( $in['file'] ), '轉檔失敗：原檔還在' );

	// 7) README 範例：wp.media 上傳器帶 myplugin_upload_context=email_logo
	reset_calls();
	add_filter(
		YSWebpConverter::FILTER_CONVERT_UPLOAD,
		function ( $convert, $file ) {
			$context = isset( $_POST['myplugin_upload_context'] ) ? sanitize_key( wp_unslash( $_POST['myplugin_upload_context'] ) ) : '';
			if ( 'email_logo' === $context ) {
				return false;
			}
			return $convert;
		},
		10,
		2
	);
	$_POST = [ 'action' => 'upload-attachment', 'myplugin_upload_context' => 'email_logo' ];
	$logo  = $c->convert_on_upload( upload( 'mail-logo.png', 'image/png' ) );
	ys_t_eq( 'image/png', $logo['type'], 'README 範例：信件 Logo 保留 PNG' );
	$_POST = [ 'action' => 'upload-attachment' ];
	$plain = $c->convert_on_upload( upload( 'banner.png', 'image/png' ) );
	ys_t_eq( 'image/webp', $plain['type'], 'README 範例：其他上傳照轉' );
	$_POST = [];

	// 8) WP 7.1 瀏覽器端處理：/wp/v2/media/{id}/sideload 補傳子尺寸，預設跟著主檔
	reset_calls();
	$GLOBALS['ys_test_mimes'] = [ 41 => 'image/webp', 42 => 'image/png' ];
	$controller = new \WP_REST_Attachments_Controller();
	$sideload   = [ 'callback' => [ $controller, 'sideload_item' ] ];
	$create     = [ 'callback' => [ $controller, 'create_item' ] ];

	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 41 ] ) );
	$t1 = $c->convert_on_upload( upload( 'p41-150x150.jpg', 'image/jpeg' ) );
	ys_t_eq( 'image/webp', $t1['type'], '主檔已是 WebP：補傳的子尺寸照轉' );
	ys_t_eq( true, filter_calls()[0][0], '主檔 WebP：filter 收到 true' );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 41 ] ) );

	reset_calls();
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 42 ] ) );
	$in = upload( 'p42-150x150.png', 'image/png' );
	$t2 = $c->convert_on_upload( $in );
	ys_t_eq( $in, $t2, '主檔保留 PNG：補傳的子尺寸也保留' );
	ys_t_eq( false, filter_calls()[0][0], '主檔 PNG：filter 收到 false' );
	add_filter( YSWebpConverter::FILTER_CONVERT_UPLOAD, static fn () => true );
	$t3 = $c->convert_on_upload( upload( 'p42-300x150.png', 'image/png' ) );
	ys_t_eq( 'image/webp', $t3['type'], 'filter 仍可改回要轉' );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 42 ] ) );

	reset_calls();
	$t4 = $c->convert_on_upload( upload( 'after.png', 'image/png' ) );
	ys_t_eq( 'image/webp', $t4['type'], '補傳請求結束後恢復預設照轉' );
	ys_t_eq( true, filter_calls()[0][0], '補傳請求結束後 filter 收到 true' );

	reset_calls();
	$c->remember_rest_sideload( null, $create, new \WP_REST_Request( [ 'id' => 42 ] ) );
	$t5 = $c->convert_on_upload( upload( 'create.png', 'image/png' ) );
	ys_t_eq( 'image/webp', $t5['type'], '一般 REST 建立附件不算補傳，照轉' );
	$c->forget_rest_sideload( null, $create, new \WP_REST_Request( [ 'id' => 42 ] ) );

	reset_calls();
	ys_t_eq( 'pass-through', $c->remember_rest_sideload( 'pass-through', 'not-a-handler', null ), '非陣列 handler 原樣回傳' );
	$t6 = $c->convert_on_upload( upload( 'odd.png', 'image/png' ) );
	ys_t_eq( 'image/webp', $t6['type'], '非陣列 handler 不影響預設' );

	// 9) 開「保留原始檔」：使用者上傳的主檔原檔照樣保留；
	//    WP 7.1 補傳到既有附件的縮圖、scaled 是衍生檔，轉成 WebP 後原格式那份沒有人引用，要刪掉
	ys_t_settings( array_merge( $on, [ K::WEBP_KEEP_ORIGINAL => true ] ) );
	reset_calls();
	$in  = upload( 'keep-main.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( 'image/webp', $out['type'], '保留原始檔：主檔照轉 WebP' );
	ys_t_ok( file_exists( $in['file'] ), '保留原始檔：使用者上傳的主檔原檔留著' );

	$GLOBALS['ys_test_mimes'][43] = 'image/webp';
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 43 ] ) );
	$in  = upload( 'keep-main-150x150.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( 'image/webp', $out['type'], '保留原始檔＋補傳縮圖：轉成 WebP' );
	ys_t_ok( is_file( $out['file'] ), '保留原始檔＋補傳縮圖：WebP 在' );
	ys_t_ok( ! file_exists( $in['file'] ), '保留原始檔＋補傳縮圖：原格式那份刪掉（附件不會引用它）' );
	$in  = upload( 'keep-main-scaled.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( 'image/webp' === $out['type'] && ! file_exists( $in['file'] ), '保留原始檔＋補傳 scaled：原格式那份也刪掉' );

	// 補傳的檔沒轉成功、或 filter 不轉：它就是要記在附件上的檔，不能刪
	$GLOBALS['ys_test_editor_fail'] = true;
	$in  = upload( 'keep-main-300x188.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( $in === $out && file_exists( $in['file'] ), '補傳縮圖轉檔失敗：原樣回傳、檔案留著' );
	$GLOBALS['ys_test_editor_fail'] = false;
	add_filter( YSWebpConverter::FILTER_CONVERT_UPLOAD, static fn () => false );
	$in  = upload( 'keep-main-768x480.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( $in === $out && file_exists( $in['file'] ), '補傳縮圖 filter 回 false：原樣回傳、檔案留著' );
	remove_all_filters( YSWebpConverter::FILTER_CONVERT_UPLOAD );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 43 ] ) );

	// 補傳請求結束：一般上傳又照「保留原始檔」保留原檔
	$in  = upload( 'keep-after.png', 'image/png' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( 'image/webp' === $out['type'] && file_exists( $in['file'] ), '補傳結束後：一般上傳的原檔照樣保留' );

	// 「保留原始檔」關著：主檔與補傳縮圖的原格式都刪（與 1.2.3 相同）
	ys_t_settings( $on );
	$in  = upload( 'nokeep-main.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( 'image/webp' === $out['type'] && ! file_exists( $in['file'] ), '不保留原始檔：主檔原檔刪掉' );
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 43 ] ) );
	$in  = upload( 'nokeep-main-150x150.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( 'image/webp' === $out['type'] && ! file_exists( $in['file'] ), '不保留原始檔：補傳縮圖原格式刪掉' );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 43 ] ) );

	// 清掉暫存檔
	foreach ( glob( YS_TEST_UPLOADS . '/*' ) as $f ) {
		unlink( $f );
	}
	rmdir( YS_TEST_UPLOADS );

	ys_t_done();
}
