<?php
/**
 * 停用的縮圖尺寸也要從「還缺哪些尺寸」拿掉（1.2.4，WP 7.1 瀏覽器端處理）
 *
 * WP 7.1 區塊編輯器在瀏覽器端處理圖片時，伺服器不產生縮圖，瀏覽器照附件回應的
 * missing_image_sizes（wp_get_missing_image_subsizes）逐一做好再補傳；
 * 這份清單不經過 intermediate_image_sizes_advanced，所以 1.2.3 停用尺寸在那條路不生效。
 *
 * 執行：php tests/missing-sizes.php
 *
 * @package YangSheep\WebpTools\Tests
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap-unit.php';
require_once YS_WEBP_TEST_ROOT . '/src/Modules/YSThumbnailManager.php';

use YangSheep\WebpTools\Modules\YSThumbnailManager;
use YangSheep\WebpTools\Settings\YSSettingKeys as K;

$m = new YSThumbnailManager();

ys_t_eq( 10, has_filter( 'intermediate_image_sizes_advanced', [ $m, 'filter_sizes' ] ), '伺服器產生縮圖：掛 intermediate_image_sizes_advanced' );
ys_t_eq( 10, has_filter( 'wp_get_missing_image_subsizes', [ $m, 'filter_sizes' ] ), '瀏覽器端處理與補產生縮圖：掛 wp_get_missing_image_subsizes' );
ys_t_eq( 10, has_filter( 'big_image_size_threshold', [ $m, 'filter_big_image_threshold' ] ), '大圖門檻：掛 big_image_size_threshold' );

// wp_get_missing_image_subsizes() 回傳的形狀：尺寸名稱 => 寬高裁切
$missing = [
	'thumbnail'    => [ 'width' => 150, 'height' => 150, 'crop' => true ],
	'medium'       => [ 'width' => 300, 'height' => 300, 'crop' => false ],
	'medium_large' => [ 'width' => 768, 'height' => 0, 'crop' => false ],
	'large'        => [ 'width' => 1024, 'height' => 1024, 'crop' => false ],
	'1536x1536'    => [ 'width' => 1536, 'height' => 1536, 'crop' => false ],
];
$meta = [ 'width' => 1600, 'height' => 1000, 'file' => '2026/10/photo.webp', 'sizes' => [] ];

// 1) 停用 medium_large：瀏覽器拿到的清單不再有它
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [ 'medium_large' ] ] );
$out = apply_filters( 'wp_get_missing_image_subsizes', $missing, $meta, 42 );
ys_t_eq( [ 'thumbnail', 'medium', 'large', '1536x1536' ], array_keys( $out ), '停用 medium_large：清單拿掉它，其他照留' );
ys_t_eq( $missing['large'], $out['large'], '保留的尺寸資料不變' );

// 2) 停用多個（含不在清單的 scaled 與不存在的名稱）
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [ 'thumbnail', '1536x1536', 'scaled', 'no-such-size' ] ] );
$out = apply_filters( 'wp_get_missing_image_subsizes', $missing, $meta, 42 );
ys_t_eq( [ 'medium', 'medium_large', 'large' ], array_keys( $out ), '停用多個尺寸' );

// 3) 全部停用：瀏覽器一張縮圖都不做
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => array_keys( $missing ) ] );
ys_t_eq( [], apply_filters( 'wp_get_missing_image_subsizes', $missing, $meta, 42 ), '全部停用時清單為空' );

// 4) 總開關關閉：不動清單
ys_t_settings( [ K::MASTER_ENABLED => false, K::DISABLED_SIZES => [ 'medium_large' ] ] );
ys_t_eq( $missing, apply_filters( 'wp_get_missing_image_subsizes', $missing, $meta, 42 ), '總開關關閉時不動' );

// 5) 沒有停用任何尺寸：不動清單
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [] ] );
ys_t_eq( $missing, apply_filters( 'wp_get_missing_image_subsizes', $missing, $meta, 42 ), '沒停用尺寸時不動' );

// 6) 別的外掛先把清單改成非陣列：原樣交回
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [ 'medium_large' ] ] );
ys_t_eq( null, $m->filter_sizes( null ), '非陣列原樣交回' );

// 7) 伺服器那條路（intermediate_image_sizes_advanced）行為不變
$out = apply_filters( 'intermediate_image_sizes_advanced', $missing, $meta, 42 );
ys_t_eq( [ 'thumbnail', 'medium', 'large', '1536x1536' ], array_keys( $out ), '伺服器產生縮圖時同樣拿掉 medium_large' );

// 8) 大圖門檻：停用 scaled 回 false；WP 7.1 的 REST 首頁會轉成 0，瀏覽器就不做 -scaled
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [ 'scaled' ] ] );
$threshold = apply_filters( 'big_image_size_threshold', 2560, [ 0, 0 ], '', 0 );
ys_t_eq( false, $threshold, '停用 scaled：門檻回 false' );
ys_t_eq( 0, (int) $threshold, 'REST 首頁的 image_size_threshold 會是 0' );
ys_t_settings( [ K::MASTER_ENABLED => true, K::DISABLED_SIZES => [] ] );
ys_t_eq( 2560, apply_filters( 'big_image_size_threshold', 2560, [ 0, 0 ], '', 0 ), '沒停用 scaled：門檻照舊' );

ys_t_done();
