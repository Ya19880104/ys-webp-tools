<?php
/**
 * 一般設定頁「目前狀態」（1.2.4）：照設定顯示，不再寫死「預設為關閉」
 *
 * 執行：php tests/admin-status.php
 *
 * @package YangSheep\WebpTools\Tests
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap-unit.php';
require_once YS_WEBP_TEST_ROOT . '/src/Admin/YSWebpToolsStatus.php';
if ( is_file( YS_WEBP_TEST_ROOT . '/src/Support/YSWebpOutput.php' ) ) {
	require_once YS_WEBP_TEST_ROOT . '/src/Support/YSWebpOutput.php';
}

use YangSheep\WebpTools\Admin\YSWebpToolsStatus as Status;
use YangSheep\WebpTools\Settings\YSSettingKeys as K;

/**
 * 依 key 取出狀態列
 *
 * @param array<string, mixed> $settings 設定
 * @return array<string, array<string, string>>
 */
function ys_status_by_key( array $settings ): array {
	$out = [];
	foreach ( Status::items( $settings ) as $item ) {
		$out[ $item['key'] ] = $item;
	}
	return $out;
}

// 1) 全新安裝（預設值）：兩項都「未開啟」
$s = ys_status_by_key( K::defaults() );
ys_t_eq( [ 'webp', 'resize' ], array_keys( $s ), '狀態列依序為 WebP、自動縮小' );
ys_t_eq( '未開啟', $s['webp']['text'], '預設：上傳時轉 WebP 未開啟' );
ys_t_eq( Status::STATE_OFF, $s['webp']['state'], '預設：WebP 狀態 off' );
ys_t_eq( '未開啟', $s['resize']['text'], '預設：自動縮小未開啟' );
ys_t_eq( '上傳時轉 WebP', $s['webp']['label'], 'WebP 標籤文字' );
ys_t_eq( '自動縮小', $s['resize']['label'], '自動縮小標籤文字' );
ys_t_eq( 'webp', $s['webp']['tab'], 'WebP 連到 webp 頁籤' );
ys_t_eq( 'resize', $s['resize']['tab'], '自動縮小連到 resize 頁籤' );

// 2) 常見設定：轉 WebP 開、品質 82，其餘預設
$s = ys_status_by_key( array_merge( K::defaults(), [ K::WEBP_ENABLED => true ] ) );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '轉 WebP 開啟時顯示品質' );
ys_t_eq( Status::STATE_ON, $s['webp']['state'], '轉 WebP 開啟時狀態 on' );
ys_t_eq( '未開啟', $s['resize']['text'], '自動縮小仍未開啟' );

// 3) 品質照存的值顯示，超出範圍夾在 1–100
$s = ys_status_by_key( [ K::WEBP_ENABLED => true, K::WEBP_QUALITY => 70 ] );
ys_t_eq( '已開啟（品質 70）', $s['webp']['text'], '品質 70' );
$s = ys_status_by_key( [ K::WEBP_ENABLED => true, K::WEBP_QUALITY => 150 ] );
ys_t_eq( '已開啟（品質 100）', $s['webp']['text'], '品質超過 100 顯示 100' );

// 4) 總開關關閉：功能開著也標「未生效」
$s = ys_status_by_key( [ K::MASTER_ENABLED => false, K::WEBP_ENABLED => true, K::RESIZE_ENABLED => true ] );
ys_t_eq( '未生效（總開關已關閉）', $s['webp']['text'], '總開關關閉時 WebP 未生效' );
ys_t_eq( Status::STATE_IDLE, $s['webp']['state'], '總開關關閉時 WebP 狀態 idle' );
ys_t_eq( '未生效（總開關已關閉）', $s['resize']['text'], '總開關關閉時自動縮小未生效' );
$s = ys_status_by_key( [ K::MASTER_ENABLED => false ] );
ys_t_eq( '未開啟', $s['webp']['text'], '總開關關閉、功能也沒開：仍是未開啟' );

// 5) WebP 開著但沒勾任何格式
$s = ys_status_by_key( [ K::WEBP_ENABLED => true, K::WEBP_FORMATS => [] ] );
ys_t_eq( '已開啟，但沒有勾選要轉換的格式', $s['webp']['text'], '沒勾格式時提醒' );
ys_t_eq( Status::STATE_IDLE, $s['webp']['state'], '沒勾格式時狀態 idle' );

// 6) 自動縮小的四種上限
$s = ys_status_by_key( [ K::RESIZE_ENABLED => true ] );
ys_t_eq( '已開啟（寬度上限 2560 px）', $s['resize']['text'], '預設寬度上限 2560' );
$s = ys_status_by_key( [ K::RESIZE_ENABLED => true, K::RESIZE_MAX_WIDTH => 0, K::RESIZE_MAX_HEIGHT => 1600 ] );
ys_t_eq( '已開啟（高度上限 1600 px）', $s['resize']['text'], '只設高度上限' );
$s = ys_status_by_key( [ K::RESIZE_ENABLED => true, K::RESIZE_MAX_WIDTH => 1920, K::RESIZE_MAX_HEIGHT => 1080 ] );
ys_t_eq( '已開啟（寬度上限 1920 px、高度上限 1080 px）', $s['resize']['text'], '寬高都設' );
$s = ys_status_by_key( [ K::RESIZE_ENABLED => true, K::RESIZE_MAX_WIDTH => 0, K::RESIZE_MAX_HEIGHT => 0 ] );
ys_t_eq( '已開啟，但沒有設定寬度或高度上限', $s['resize']['text'], '寬高都 0 時提醒不會縮小' );
ys_t_eq( Status::STATE_IDLE, $s['resize']['state'], '寬高都 0 時狀態 idle' );

// 7) 舊資料的字串值也判讀得出來
$s = ys_status_by_key( [ K::WEBP_ENABLED => '1', K::RESIZE_ENABLED => 'no', K::WEBP_QUALITY => '82' ] );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], "字串 '1' 視為開啟" );
ys_t_eq( '未開啟', $s['resize']['text'], "字串 'no' 視為關閉" );

// 8) 從設定表讀（YSSettingKeys::all）也一致
ys_t_settings( [ K::WEBP_ENABLED => true, K::WEBP_QUALITY => 82 ] );
$s = ys_status_by_key( K::all() );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '從設定表讀出的狀態' );

// 9) 輸出的 HTML
$html = Status::render( array_merge( K::defaults(), [ K::WEBP_ENABLED => true ] ) );
ys_t_ok( str_contains( $html, 'id="ys-webp-status"' ) && str_contains( $html, 'aria-live="polite"' ), '狀態區塊有固定 id 與 aria-live' );
ys_t_ok( str_contains( $html, '目前狀態' ), '狀態區塊有標題' );
ys_t_eq( 2, substr_count( $html, 'class="ys-webp-status-item' ), '兩列狀態' );
ys_t_ok( str_contains( $html, 'is-on" data-ys-webp-status="webp"' ), 'WebP 列帶 is-on' );
ys_t_ok( str_contains( $html, 'is-off" data-ys-webp-status="resize"' ), '自動縮小列帶 is-off' );
ys_t_ok( str_contains( $html, '上傳時轉 WebP：</span>已開啟（品質 82）' ), 'WebP 列文字' );
ys_t_ok( str_contains( $html, 'data-ys-webp-goto="webp"' ) && str_contains( $html, 'data-ys-webp-goto="resize"' ), '兩個頁籤連結' );
ys_t_ok( str_contains( $html, '前往 WebP 轉換 →' ) && str_contains( $html, '前往自動縮圖 →' ), '連結文字' );
ys_t_ok( ! str_contains( $html, '預設為關閉' ) && ! str_contains( $html, '安全提醒' ), '不再出現寫死的「預設為關閉」' );

// 10) 主機的圖片處理元件不能輸出 WebP（1.2.4，審查 N5）：WebP 那一列標「未生效」並寫出原因
$no_webp = '未生效（主機的圖片處理元件不支援 WebP）';
$on_set  = array_merge( K::defaults(), [ K::WEBP_ENABLED => true ] );
$by_key  = static function ( array $settings, ?bool $supported ): array {
	$out = [];
	foreach ( Status::items( $settings, $supported ) as $item ) {
		$out[ $item['key'] ] = $item;
	}
	return $out;
};
$s = $by_key( $on_set, false );
ys_t_eq( $no_webp, $s['webp']['text'], '不支援 WebP：轉 WebP 開著也標未生效並寫出原因' );
ys_t_eq( Status::STATE_IDLE, $s['webp']['state'], '不支援 WebP：狀態 idle' );
ys_t_eq( '未開啟', $s['resize']['text'], '不支援 WebP：自動縮小那一列不受影響' );
$s = $by_key( $on_set, true );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '支援 WebP：照常顯示已開啟' );
$s = $by_key( K::defaults(), false );
ys_t_eq( '未開啟', $s['webp']['text'], '不支援 WebP、功能也沒開：仍是未開啟' );
$s = $by_key( array_merge( $on_set, [ K::MASTER_ENABLED => false ] ), false );
ys_t_eq( '未生效（總開關已關閉）', $s['webp']['text'], '總開關關閉優先於主機不支援' );
$s = $by_key( array_merge( $on_set, [ K::WEBP_FORMATS => [] ] ), false );
ys_t_eq( '已開啟，但沒有勾選要轉換的格式', $s['webp']['text'], '沒勾格式優先於主機不支援' );
$html = Status::render( $on_set, false );
ys_t_ok( str_contains( $html, '上傳時轉 WebP：</span>' . $no_webp ) && str_contains( $html, 'is-idle" data-ys-webp-status="webp"' ), '輸出的 HTML 帶未生效原因與 is-idle' );

// 沒有指定時自動偵測：照 wp_image_editor_supports( mime_type＝image/webp )
$GLOBALS['ys_test_webp_supported'] = false;
$s = ys_status_by_key( $on_set );
ys_t_eq( $no_webp, $s['webp']['text'], '自動偵測：主機不支援時標未生效' );
ys_t_eq( [ 'mime_type' => 'image/webp' ], $GLOBALS['ys_test_webp_supports_args'] ?? null, '自動偵測用 wp_image_editor_supports( mime_type＝image/webp )' );
$GLOBALS['ys_test_webp_supported'] = true;
$s = ys_status_by_key( $on_set );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '自動偵測：主機支援時照常' );
ys_t_eq( true, method_exists( Status::class, 'host_supports_webp' ) ? Status::host_supports_webp() : null, 'host_supports_webp() 回傳偵測結果' );

// 11) 別的外掛把 image/webp 對應成別的格式（審查第 2 輪 R1）：轉檔會跳過，狀態同步寫未生效
$remapped = '未生效（其他外掛會把 WebP 轉成別的格式）';
$by_key3  = static function ( array $settings, ?bool $supported, ?bool $mapped ): array {
	$out = [];
	foreach ( Status::items( $settings, $supported, $mapped ) as $item ) {
		$out[ $item['key'] ] = $item;
	}
	return $out;
};
$s = $by_key3( $on_set, true, true );
ys_t_eq( $remapped, $s['webp']['text'], 'WebP 被對應成別的格式：標未生效並寫出原因' );
ys_t_eq( Status::STATE_IDLE, $s['webp']['state'], 'WebP 被對應成別的格式：狀態 idle' );
$s = $by_key3( $on_set, false, true );
ys_t_eq( $no_webp, $s['webp']['text'], '主機不支援 WebP 優先於被對應' );
$s = $by_key3( K::defaults(), true, true );
ys_t_eq( '未開啟', $s['webp']['text'], '被對應、功能也沒開：仍是未開啟' );
$s = $by_key3( $on_set, true, false );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '沒有被對應：照常已開啟' );
ys_t_ok( str_contains( Status::render( $on_set, true, true ), '上傳時轉 WebP：</span>' . $remapped ), '輸出的 HTML 帶被對應的原因' );

// 沒有指定時自動偵測：跟轉檔用同一個判斷（wp_get_image_editor_output_format 的 image/webp）
$GLOBALS['ys_test_output_map'] = [ 'image/webp' => 'image/jpeg' ];
$s = ys_status_by_key( $on_set );
ys_t_eq( $remapped, $s['webp']['text'], '自動偵測：image/webp 被對應成 JPEG 時標未生效' );
ys_t_eq( 'image/webp', $GLOBALS['ys_test_output_map_mime'] ?? null, '自動偵測查的是 image/webp 的對應' );
$GLOBALS['ys_test_output_map'] = [ 'image/webp' => 'image/webp', 'image/jpeg' => 'image/avif' ];
$s = ys_status_by_key( $on_set );
ys_t_eq( '已開啟（品質 82）', $s['webp']['text'], '自動偵測：WebP 對應到自己、或只對應別的格式時照常' );
$GLOBALS['ys_test_output_map'] = null;

ys_t_done();

/**
 * 替身：核心的輸出格式對應（預設只有 HEIC／HEIF）
 *
 * @param string $filename  檔名
 * @param string $mime_type 來源格式
 */
function wp_get_image_editor_output_format( $filename, $mime_type ) {
	$GLOBALS['ys_test_output_map_mime'] = $mime_type;
	return $GLOBALS['ys_test_output_map'] ?? [ 'image/heic' => 'image/jpeg', 'image/heif' => 'image/jpeg' ];
}

/**
 * 替身：主機能不能輸出 WebP（預設可以，讓前面各段照舊）
 *
 * @param array<string, string> $args 參數
 */
function wp_image_editor_supports( $args = [] ) {
	$GLOBALS['ys_test_webp_supports_args'] = $args;
	return $GLOBALS['ys_test_webp_supported'] ?? true;
}
