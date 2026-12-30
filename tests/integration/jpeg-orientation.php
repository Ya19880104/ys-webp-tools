<?php
/**
 * JPEG EXIF 方向回歸。只在測試站執行，需載入 GD、EXIF 與 WebP 支援。
 * php -d extension=gd -d extension=exif wp-cli.phar eval-file tests/integration/jpeg-orientation.php --path=站台路徑
 * 可另傳 imagick，指定由 Imagick 處理輸出，仍使用 GD 產生與驗證測試圖。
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

$editor_class = ( 'imagick' === ( $args[0] ?? '' ) ) ? WP_Image_Editor_Imagick::class : WP_Image_Editor_GD::class;
$editor_only  = static fn() => [ $editor_class ];
add_filter( 'wp_image_editors', $editor_only, PHP_INT_MAX );

if ( ! function_exists( 'imagecreatefromwebp' ) || ! function_exists( 'exif_read_data' ) || ! wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] ) ) {
	fwrite( STDERR, "SKIP: 需要 GD、EXIF 與可輸出 WebP 的編輯器\n" );
	exit( 2 );
}

require_once ABSPATH . 'wp-admin/includes/file.php';

// 原始像素永遠是 800 × 600，四個象限是紅、綠、藍、黃。
$image = imagecreatetruecolor( 800, 600 );
imagefilledrectangle( $image, 0, 0, 399, 299, 0xec1515 );
imagefilledrectangle( $image, 400, 0, 799, 299, 0x15dd15 );
imagefilledrectangle( $image, 0, 300, 399, 599, 0x1515ec );
imagefilledrectangle( $image, 400, 300, 799, 599, 0xdede15 );
ob_start();
imagejpeg( $image, null, 95 );
$jpeg = ob_get_clean();
unset( $image );

$tagged_jpeg = static function ( int $orientation ) use ( $jpeg ): string {
	// JPEG APP1 的小端序 TIFF，IFD0 含一個 Orientation (SHORT) 欄位。
	$payload = "Exif\0\0II" . pack( 'vVvvvVvvV', 42, 8, 1, 0x0112, 3, 1, $orientation, 0, 0 );
	return substr( $jpeg, 0, 2 ) . "\xff\xe1" . pack( 'n', strlen( $payload ) + 2 ) . $payload . substr( $jpeg, 2 );
};

$settings   = K::all();
$upload_dir = trailingslashit( wp_get_upload_dir()['basedir'] ) . 'ys-webp-exif-' . wp_generate_password( 8, false );
$route_dir  = static function ( array $uploads ) use ( $upload_dir ): array {
	$uploads['subdir'] = '/' . basename( $upload_dir );
	$uploads['path']   = $upload_dir;
	$uploads['url']    = $uploads['baseurl'] . $uploads['subdir'];
	return $uploads;
};
$temporary_files = [];
$pass = 0;
$fail = 0;

$check = static function ( bool $ok, string $case, string $details ) use ( &$pass, &$fail ): void {
	if ( $ok ) {
		++$pass;
		echo "PASS: {$case}\n";
		return;
	}
	++$fail;
	echo "FAIL: {$case} — {$details}\n";
};

$test = static function ( string $name, int $turn, bool $webp, bool $resize, int $max_w, int $max_h, array $expected, bool $keep = false ) use ( $tagged_jpeg, $upload_dir, &$temporary_files, $check ): void {
	Repo::set( K::WEBP_ENABLED, $webp );
	Repo::set( K::WEBP_KEEP_ORIGINAL, $keep );
	Repo::set( K::RESIZE_ENABLED, $resize );
	Repo::set( K::RESIZE_MAX_WIDTH, $max_w );
	Repo::set( K::RESIZE_MAX_HEIGHT, $max_h );
	Repo::flush_cache();

	$bytes             = $tagged_jpeg( $turn );
	$tmp               = wp_tempnam( $name );
	$temporary_files[] = $tmp;
	file_put_contents( $tmp, $bytes );
	$input_exif = (int) ( exif_read_data( $tmp )['Orientation'] ?? 0 );
	if ( $turn !== $input_exif ) {
		throw new RuntimeException( "{$name}: 測試圖應有 EXIF {$turn}，實際為 {$input_exif}" );
	}

	$file_data = [ 'name' => "{$name}.jpg", 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen( $bytes ) ];
	$upload = wp_handle_sideload( $file_data, [ 'test_form' => false ] );
	$mime   = $webp ? 'image/webp' : 'image/jpeg';
	if ( $mime !== ( $upload['type'] ?? '' ) || ! is_file( $upload['file'] ) ) {
		$check( false, $name, wp_json_encode( $upload ) );
		return;
	}

	$file = $upload['file'];
	$im   = $webp ? imagecreatefromwebp( $file ) : imagecreatefromjpeg( $file );
	$w    = imagesx( $im );
	$h    = imagesy( $im );
	$quadrants = '';
	foreach ( [ [ 0.25, 0.25 ], [ 0.75, 0.25 ], [ 0.25, 0.75 ], [ 0.75, 0.75 ] ] as [ $x, $y ] ) {
		$color = imagecolorat( $im, (int) ( $w * $x ), (int) ( $h * $y ) );
		$red   = ( $color & 0x800000 ) > 0;
		$green = ( $color & 0x008000 ) > 0;
		$quadrants .= $red ? ( $green ? 'Y' : 'R' ) : ( $green ? 'G' : 'B' );
	}
	// 轉正過的 JPEG 不可保留 2–8，避免核心產縮圖時再轉一次。
	$exif   = $webp ? 1 : (int) ( @exif_read_data( $file )['Orientation'] ?? 1 );
	$actual = [ $w, $h, $quadrants, $exif ];
	$check( $expected === $actual, $name, '預期 ' . wp_json_encode( $expected ) . '，實際 ' . wp_json_encode( $actual ) );
	if ( $webp ) {
		$jpg = "$upload_dir/{$name}.jpg";
		$check( $keep ? is_file( $jpg ) && $bytes === file_get_contents( $jpg ) : ! is_file( $jpg ), "$name 的原檔處理", "預期原檔" . ( $keep ? '保留且未變更' : '已移除' ) );
	}
};

add_filter( 'upload_dir', $route_dir );
try {
	Repo::set( K::MASTER_ENABLED, true );
	Repo::set( K::WEBP_FORMATS, [ 'jpeg' ] );
	foreach ( [ 1 => 'RGBY', 'GRYB', 'YBGR', 'BYRG', 'RBGY', 'BRYG', 'YGBR', 'GYRB' ] as $turn => $quadrants ) {
		$portrait = $turn >= 5;
		$test( "webp-$turn", $turn, true, false, 0, 0, [ $portrait ? 600 : 800, $portrait ? 800 : 600, $quadrants, 1 ], 6 === $turn );
		$expected = [ $portrait ? 300 : 500, $portrait ? 400 : 375, $quadrants, 1 ];
		$test( "resize-$turn", $turn, false, true, 500, 400, $expected );
		$test( "both-$turn", $turn, true, true, 500, 400, $expected );
	}
	$test( 'display-exceeds-height', 6, false, true, 900, 700, [ 525, 700, 'BRYG', 1 ] );
	$test( 'display-fits', 6, false, true, 700, 900, [ 800, 600, 'RGBY', 6 ] );
	$test( 'height-only', 8, false, true, 0, 500, [ 375, 500, 'GYRB', 1 ] );
	$test( 'width-only', 5, true, true, 500, 0, [ 500, 667, 'RBGY', 1 ] );
	$test( 'unknown-orientation', 9, true, false, 0, 0, [ 800, 600, 'RGBY', 1 ] );

	// 區塊編輯器的瀏覽器端處理會讓核心略過旋轉，外掛自行寫出衍生檔仍須轉正。
	add_filter( 'wp_image_maybe_exif_rotate', '__return_false', PHP_INT_MAX );
	try {
		$test( 'core-skips-rotation-webp', 6, true, false, 0, 0, [ 600, 800, 'BRYG', 1 ] );
		$test( 'core-skips-rotation-resize', 6, false, true, 500, 400, [ 300, 400, 'BRYG', 1 ] );
		$check( false === apply_filters( 'wp_image_maybe_exif_rotate', 6, "$upload_dir/core-skips-rotation-resize.jpg" ), '旋轉 filter 執行後還原', '原有 filter 應仍回傳 false' );
	} finally {
		remove_filter( 'wp_image_maybe_exif_rotate', '__return_false', PHP_INT_MAX );
	}
} finally {
	remove_filter( 'wp_image_editors', $editor_only, PHP_INT_MAX );
	remove_filter( 'upload_dir', $route_dir );
	foreach ( array_merge( $temporary_files, glob( "$upload_dir/*" ) ?: [] ) as $file ) {
		if ( is_file( $file ) ) {
			unlink( $file );
		}
	}
	if ( is_dir( $upload_dir ) ) {
		rmdir( $upload_dir );
	}
	foreach ( $settings as $key => $value ) {
		Repo::set( $key, $value );
	}
	Repo::flush_cache();
}

echo 'SUMMARY: pass=' . $pass . ' fail=' . $fail . ' php=' . PHP_VERSION . ' editor=' . $editor_class . "\n";
exit( $fail > 0 ? 1 : 0 );
