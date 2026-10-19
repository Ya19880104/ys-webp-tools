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

ys_t_done();
