<?php
/**
 * ys_webp_tools_convert_upload（1.2.4）：轉檔前最後一關的 filter
 *
 * 不載入 WordPress，影像編輯器用替身（照核心 get_output_format 的順序決定存成什麼、寫出假檔），
 * 驗證：預設照轉、回 false 保留原檔、只在設定會轉時才問、
 * WP 7.1 子尺寸補傳時預設跟著主檔格式、README 範例（看 $_POST），
 * 以及主機不能輸出 WebP 時不轉、不刪（第 10 段）。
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

	/**
	 * 影像編輯器替身。save() 照核心 WP_Image_Editor::get_output_format() 的順序：
	 * 先套 image_editor_output_format 的對應，再檢查能不能輸出，不能就改存預設的 JPEG（副檔名跟著改）。
	 * $GLOBALS['ys_test_editor_webp']＝能不能輸出 WebP；ys_test_editor_mode：
	 *   'jpeg-at-source'＝說自己支援 WebP，save 卻回傳「路徑＝來源、mime＝jpeg」（不寫檔）；
	 *   'jpeg-at-own-path'＝在指定的 .webp 路徑寫出 JPEG。
	 */
	final class YS_Test_Editor {
		public int $quality = 0;
		public function __construct( public string $source ) {}
		public function supports_mime_type( $mime ) {
			return 'image/webp' !== $mime || ! empty( $GLOBALS['ys_test_editor_webp'] );
		}
		public function set_quality( $quality ) {
			$this->quality = (int) $quality;
			return true;
		}
		public function save( $path, $mime ) {
			// 照核心 get_output_format()：存成不同格式時會不帶參數再呼叫 set_quality()，
			// 品質改回 wp_editor_set_quality 的結果（WebP 預設 86），先前 set_quality( 82 ) 的值被蓋掉
			if ( 'image/webp' === $mime ) {
				$this->quality = (int) apply_filters( 'wp_editor_set_quality', 86, 'image/webp', [] );
			}
			$GLOBALS['ys_test_editor_saves'][] = [ $this->source, $path, $mime, $this->quality ];
			if ( ! empty( $GLOBALS['ys_test_editor_fail'] ) ) {
				return new WP_Error( 'save_failed', 'fail' );
			}
			$mode = $GLOBALS['ys_test_editor_mode'] ?? '';
			if ( 'jpeg-at-source' === $mode ) {
				return [ 'path' => $this->source, 'file' => basename( $this->source ), 'mime-type' => 'image/jpeg' ];
			}
			if ( 'jpeg-at-own-path' === $mode ) {
				file_put_contents( $path, 'JPEG-at-webp-path' );
				return [ 'path' => $path, 'file' => basename( $path ), 'mime-type' => 'image/jpeg' ];
			}
			$map = apply_filters( 'image_editor_output_format', [ 'image/heic' => 'image/jpeg' ], $path, $mime );
			if ( isset( $map[ $mime ] ) && $this->supports_mime_type( $map[ $mime ] ) ) {
				$mime = $map[ $mime ];
			}
			if ( ! $this->supports_mime_type( $mime ) ) {
				$mime = 'image/jpeg';
			}
			$ext   = [ 'image/webp' => 'webp', 'image/jpeg' => 'jpg', 'image/png' => 'png' ][ $mime ] ?? 'jpg';
			$final = preg_replace( '/\.[^.\/]+$/', '.' . $ext, $path );
			file_put_contents( $final, 'image/webp' === $mime ? 'RIFF-fake-webp' : 'JPEG-written-by-editor' );
			return [ 'path' => $final, 'file' => basename( $final ), 'mime-type' => $mime ];
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function wp_get_image_editor( $path, $args = [] ) {
		$GLOBALS['ys_test_editor_opens'][] = $path;
		$GLOBALS['ys_test_editor_args'][]  = $args;
		return new YS_Test_Editor( (string) $path );
	}
	/** 照核心：預設只對應 HEIC／HEIF，其餘交給 image_editor_output_format */
	function wp_get_image_editor_output_format( $filename, $mime_type ) {
		return apply_filters( 'image_editor_output_format', [ 'image/heic' => 'image/jpeg', 'image/heif' => 'image/jpeg' ], $filename, $mime_type );
	}
	function wp_normalize_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '|(?<=.)/+|', '/', $path );
		if ( ':' === substr( $path, 1, 1 ) ) {
			$path = ucfirst( $path );
		}
		return $path;
	}
	function wp_delete_file( $path ) {
		if ( is_file( $path ) ) {
			unlink( $path );
		}
		return true;
	}
	function wp_is_stream( $path ) {
		return str_contains( (string) $path, '://' );
	}
	/** 照核心：realpath 後確認在目錄底下才刪 */
	function wp_delete_file_from_directory( $file, $directory ) {
		$real_file      = realpath( wp_normalize_path( $file ) );
		$real_directory = realpath( wp_normalize_path( $directory ) );
		if ( false !== $real_file ) {
			$real_file = wp_normalize_path( $real_file );
		}
		if ( false !== $real_directory ) {
			$real_directory = wp_normalize_path( $real_directory );
		}
		if ( false === $real_file || false === $real_directory || ! str_starts_with( $real_file, trailingslashit( $real_directory ) ) ) {
			return false;
		}
		return wp_delete_file( $file );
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

	define( 'YS_TEST_OUTSIDE', str_replace( '\\', '/', sys_get_temp_dir() ) . '/ys-webp-outside-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) ) );
	mkdir( YS_TEST_OUTSIDE, 0777, true );

	if ( is_file( YS_WEBP_TEST_ROOT . '/src/Support/YSUploadsFile.php' ) ) {
		require_once YS_WEBP_TEST_ROOT . '/src/Support/YSUploadsFile.php';
	}
	if ( is_file( YS_WEBP_TEST_ROOT . '/src/Support/YSWebpOutput.php' ) ) {
		require_once YS_WEBP_TEST_ROOT . '/src/Support/YSWebpOutput.php';
	}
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
		$GLOBALS['ys_test_editor_args']  = [];
		$GLOBALS['ys_test_editor_saves'] = [];
		$GLOBALS['ys_test_filter_calls'] = [];
		$GLOBALS['ys_test_editor_fail']  = false;
		$GLOBALS['ys_test_editor_webp']  = true;
		$GLOBALS['ys_test_editor_mode']  = '';
		remove_all_filters( YSWebpConverter::FILTER_CONVERT_UPLOAD );
		remove_all_filters( 'image_editor_output_format' );
		remove_all_filters( 'wp_editor_set_quality' );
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

	// 10) 主機的圖片編輯器不能輸出 WebP（例如 Imagick 沒有 WEBP、GD 沒編 WebP）：不轉、不刪任何檔（1.2.4，1.0.0 起的問題）
	ys_t_settings( $on );
	reset_calls();
	$in  = upload( 'cam.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( [ 'output_mime_type' => 'image/webp' ], $GLOBALS['ys_test_editor_args'][0] ?? null, '取編輯器時要求能輸出 WebP（核心會優先挑兩種格式都支援的那個）' );
	ys_t_eq( 'image/webp', $out['type'], '能輸出 WebP 時照轉' );

	reset_calls();
	$GLOBALS['ys_test_editor_webp'] = false;
	$in  = upload( 'nowebp.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( $in, $out, '不能輸出 WebP：原樣回傳' );
	ys_t_ok( is_file( $in['file'] ) && 'original-nowebp.jpg' === file_get_contents( $in['file'] ), '不能輸出 WebP：上傳的 JPEG 原圖還在、內容沒被覆寫' );
	ys_t_ok( ! file_exists( YS_TEST_UPLOADS . '/nowebp.webp' ), '不能輸出 WebP：沒有產生 .webp' );

	ys_t_settings( array_merge( $on, [ K::WEBP_KEEP_ORIGINAL => true ] ) );
	reset_calls();
	$GLOBALS['ys_test_editor_webp'] = false;
	$in  = upload( 'nowebp-keep.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( $in === $out && is_file( $in['file'] ), '不能輸出 WebP＋保留原始檔：原圖還在' );
	ys_t_settings( $on );

	// 別的附件的同名主檔：PNG 轉不成 WebP 時，核心會改存成同名 .jpg
	reset_calls();
	$GLOBALS['ys_test_editor_webp'] = false;
	file_put_contents( YS_TEST_UPLOADS . '/shared.jpg', 'other-attachment-main' );
	$in  = upload( 'shared.png', 'image/png' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( $in === $out && is_file( $in['file'] ), '不能輸出 WebP：PNG 原圖還在' );
	ys_t_ok( is_file( YS_TEST_UPLOADS . '/shared.jpg' ) && 'other-attachment-main' === file_get_contents( YS_TEST_UPLOADS . '/shared.jpg' ), '不能輸出 WebP：別的附件的同名 .jpg 沒被覆寫、沒被刪' );

	// 編輯器說支援 WebP，save 卻回傳「路徑＝來源、mime＝jpeg」：路徑被改掉，一律不刪
	reset_calls();
	$GLOBALS['ys_test_editor_mode'] = 'jpeg-at-source';
	$in  = upload( 'odd-editor.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( $in, $out, 'save 回傳來源路徑＋jpeg：原樣回傳' );
	ys_t_ok( is_file( $in['file'] ), 'save 回傳來源路徑＋jpeg：來源還在' );

	// 在自己指定的 .webp 路徑存出不是 WebP 的檔：那是剛建的檔，清掉；來源不動
	reset_calls();
	$GLOBALS['ys_test_editor_mode'] = 'jpeg-at-own-path';
	$in  = upload( 'own-path.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( $in === $out && is_file( $in['file'] ), '自己的 .webp 路徑存成 jpeg：來源還在' );
	ys_t_ok( ! file_exists( YS_TEST_UPLOADS . '/own-path.webp' ), '自己的 .webp 路徑存成 jpeg：剛建的檔清掉' );

	// 別的外掛把 image/webp 對應成別的格式（審查第 2 輪 R1）：不轉、原檔照留。
	// 轉了的話，核心產生縮圖時會把 WebP 主檔再轉一次、存成同名檔，覆寫原圖或別的附件的檔。
	reset_calls();
	file_put_contents( YS_TEST_UPLOADS . '/remap.jpg', 'other-attachment-main' );
	add_filter( 'image_editor_output_format', static function ( $formats ) {
		$formats['image/webp'] = 'image/jpeg';
		return $formats;
	} );
	$in  = upload( 'remap.png', 'image/png' );
	$out = $c->convert_on_upload( $in );
	ys_t_eq( $in, $out, '別的外掛把 WebP 對應成 JPEG：不轉，原樣回傳' );
	ys_t_ok( is_file( $in['file'] ) && ! file_exists( YS_TEST_UPLOADS . '/remap.webp' ), '別的外掛把 WebP 對應成 JPEG：原檔照留、沒有 .webp' );
	ys_t_eq( [], $GLOBALS['ys_test_editor_saves'], '別的外掛把 WebP 對應成 JPEG：沒有存檔' );
	ys_t_ok( is_file( YS_TEST_UPLOADS . '/remap.jpg' ) && 'other-attachment-main' === file_get_contents( YS_TEST_UPLOADS . '/remap.jpg' ), '別的外掛把 WebP 對應成 JPEG：別的附件的同名 .jpg 沒被動到' );
	ys_t_eq( 1, array_sum( array_map( 'count', $GLOBALS['ys_test_hooks']['image_editor_output_format'] ?? [] ) ), '之後 image_editor_output_format 上沒有殘留外掛自己的 callback' );

	reset_calls();
	add_filter( 'image_editor_output_format', static function ( $formats ) {
		$formats['image/webp'] = 'image/webp';
		$formats['image/jpeg'] = 'image/avif';
		return $formats;
	} );
	$out = $c->convert_on_upload( upload( 'identity.jpg', 'image/jpeg' ) );
	ys_t_eq( 'image/webp', $out['type'], 'WebP 對應到 WebP 自己、或只對應別的格式：照轉' );

	// 核心在 WP 7.1 補傳（convert_format=false）時掛 __return_empty_array：外掛只能移除自己的 closure
	reset_calls();
	add_filter( 'image_editor_output_format', '__return_empty_array', 100 );
	$out = $c->convert_on_upload( upload( 'core-cb.jpg', 'image/jpeg' ) );
	ys_t_eq( 'image/webp', $out['type'], '核心掛了 __return_empty_array 時照樣轉' );
	ys_t_eq( 100, has_filter( 'image_editor_output_format', '__return_empty_array' ), '轉完之後，核心掛的 __return_empty_array 還在' );

	// 11) WP 7.1 補傳 image_size=source_original（核心刻意保留的原始格式檔，例如 HEIC）：不轉、原檔照留
	$GLOBALS['ys_test_mimes'][44] = 'image/webp';
	foreach ( [ true, false ] as $keep ) {
		ys_t_settings( array_merge( $on, [ K::WEBP_KEEP_ORIGINAL => $keep ] ) );
		reset_calls();
		$label = $keep ? '保留原始檔開' : '保留原始檔關';
		$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44, 'image_size' => 'source_original' ] ) );
		$in  = upload( 'src-orig-' . ( $keep ? 'keep' : 'nokeep' ) . '.jpg', 'image/jpeg' );
		$out = $c->convert_on_upload( $in );
		$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44, 'image_size' => 'source_original' ] ) );
		ys_t_eq( $in, $out, "source_original（{$label}）：原樣回傳" );
		ys_t_ok( is_file( $in['file'] ), "source_original（{$label}）：原格式檔留著" );
		ys_t_eq( [], $GLOBALS['ys_test_editor_opens'], "source_original（{$label}）：沒開影像編輯器" );
		ys_t_eq( 0, count( filter_calls() ), "source_original（{$label}）：不問 filter（不是可以轉的檔）" );
	}
	ys_t_settings( $on );

	// 同一個請求參數若是陣列也一樣（核心只送字串，第三方 client 可能送陣列）
	reset_calls();
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44, 'image_size' => [ 'source_original' ] ] ) );
	$in  = upload( 'src-orig-array.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44 ] ) );
	ys_t_ok( $in === $out && is_file( $in['file'] ), 'source_original（陣列）：不轉、原檔留著' );

	// 一般補傳縮圖照轉；補傳結束後一般上傳也照轉
	reset_calls();
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44, 'image_size' => 'thumbnail' ] ) );
	$out = $c->convert_on_upload( upload( 'src-orig-150x150.jpg', 'image/jpeg' ) );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 44, 'image_size' => 'thumbnail' ] ) );
	ys_t_eq( 'image/webp', $out['type'], '補傳 thumbnail 照轉' );
	$out = $c->convert_on_upload( upload( 'after-source-original.jpg', 'image/jpeg' ) );
	ys_t_eq( 'image/webp', $out['type'], '補傳結束後一般上傳照轉' );

	// 12) 外掛只刪 uploads 資料夾底下的檔（1.2.4，多一層防護）
	ys_t_settings( $on );
	reset_calls();
	$in  = upload( 'inside.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	ys_t_ok( 'image/webp' === $out['type'] && ! file_exists( $in['file'] ), 'uploads 底下：照常轉好就刪原檔' );

	$outside = YS_TEST_OUTSIDE . '/outside.jpg';
	file_put_contents( $outside, 'outside-original' );
	$out = $c->convert_on_upload( [ 'file' => $outside, 'url' => 'http://example.test/outside.jpg', 'type' => 'image/jpeg' ] );
	ys_t_ok( is_file( $outside ), 'uploads 外面的檔：轉完也不刪' );

	$sneaky = YS_TEST_UPLOADS . '/../' . basename( YS_TEST_OUTSIDE ) . '/sneaky.jpg';
	file_put_contents( YS_TEST_OUTSIDE . '/sneaky.jpg', 'outside-original' );
	$c->convert_on_upload( [ 'file' => $sneaky, 'url' => 'http://example.test/sneaky.jpg', 'type' => 'image/jpeg' ] );
	ys_t_ok( is_file( YS_TEST_OUTSIDE . '/sneaky.jpg' ), '路徑用 .. 繞出 uploads：不刪' );

	$GLOBALS['ys_test_mimes'][45] = 'image/webp';
	$c->remember_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 45, 'image_size' => 'thumbnail' ] ) );
	$side = YS_TEST_OUTSIDE . '/side-150x150.jpg';
	file_put_contents( $side, 'outside-thumb' );
	$c->convert_on_upload( [ 'file' => $side, 'url' => 'http://example.test/side-150x150.jpg', 'type' => 'image/jpeg' ] );
	$in  = upload( 'side-in-150x150.jpg', 'image/jpeg' );
	$out = $c->convert_on_upload( $in );
	$c->forget_rest_sideload( null, $sideload, new \WP_REST_Request( [ 'id' => 45, 'image_size' => 'thumbnail' ] ) );
	ys_t_ok( is_file( $side ), '補傳的檔在 uploads 外面：不刪' );
	ys_t_ok( 'image/webp' === $out['type'] && ! file_exists( $in['file'] ), '補傳的檔在 uploads 底下：照常刪原格式' );

	reset_calls();
	$GLOBALS['ys_test_editor_mode'] = 'jpeg-at-own-path';
	$odd = YS_TEST_OUTSIDE . '/odd.jpg';
	file_put_contents( $odd, 'outside-original' );
	$c->convert_on_upload( [ 'file' => $odd, 'url' => 'http://example.test/odd.jpg', 'type' => 'image/jpeg' ] );
	ys_t_ok( is_file( $odd ) && is_file( YS_TEST_OUTSIDE . '/odd.webp' ), '存檔失敗的清理也只限 uploads 底下：外面的檔都不刪' );

	foreach ( glob( YS_TEST_OUTSIDE . '/*' ) as $f ) {
		unlink( $f );
	}
	rmdir( YS_TEST_OUTSIDE );

	// 13) 「WebP 品質」設定要真的用到（審查第 2 輪 R2；1.0.0 起一律是核心預設 86）
	foreach ( [ 10, 82, 100 ] as $q ) {
		ys_t_settings( array_merge( $on, [ K::WEBP_QUALITY => $q ] ) );
		reset_calls();
		$c->convert_on_upload( upload( "quality-{$q}.jpg", 'image/jpeg' ) );
		ys_t_eq( $q, $GLOBALS['ys_test_editor_saves'][0][3] ?? null, "品質設定 {$q}：存 WebP 時用的就是 {$q}" );
	}
	ys_t_settings( $on );

	// 存檔期間的品質 closure 用完就拿掉；別的外掛掛的 wp_editor_set_quality 不受影響
	reset_calls();
	$jpeg_only = static function ( $quality, $mime_type = '' ) {
		return 'image/jpeg' === $mime_type ? 70 : $quality;
	};
	add_filter( 'wp_editor_set_quality', $jpeg_only, 10, 2 );
	$c->convert_on_upload( upload( 'quality-hooks.jpg', 'image/jpeg' ) );
	ys_t_eq( 82, $GLOBALS['ys_test_editor_saves'][0][3] ?? null, '別的外掛只管 JPEG 品質時，WebP 照設定 82' );
	ys_t_eq( 1, array_sum( array_map( 'count', $GLOBALS['ys_test_hooks']['wp_editor_set_quality'] ?? [] ) ), '轉完之後 wp_editor_set_quality 上只剩別的外掛那一個（外掛自己的 closure 已拿掉）' );
	ys_t_eq( 70, apply_filters( 'wp_editor_set_quality', 82, 'image/jpeg', [] ), '之後存 JPEG 的品質照別的外掛的設定' );
	ys_t_eq( 86, apply_filters( 'wp_editor_set_quality', 86, 'image/webp', [] ), '之後核心自己存 WebP 時回到核心預設（外掛的設定沒有殘留）' );

	// 清掉暫存檔
	foreach ( glob( YS_TEST_UPLOADS . '/*' ) as $f ) {
		unlink( $f );
	}
	rmdir( YS_TEST_UPLOADS );

	ys_t_done();
}
