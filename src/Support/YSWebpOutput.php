<?php
/**
 * WebP 輸出條件：轉檔與設定頁「目前狀態」共用同一個判斷（1.2.4）
 *
 * @package YangSheep\WebpTools\Support
 * @since   1.2.4
 */

namespace YangSheep\WebpTools\Support;

defined( 'ABSPATH' ) || exit;

final class YSWebpOutput {

    /**
     * 別的外掛（或自訂程式）有沒有透過 image_editor_output_format 把 image/webp 對應成別的格式
     *
     * 有的話，外掛轉出的 WebP 主檔會在核心產生縮圖時被再轉一次，而且核心用
     * generate_filename('') 存成同名檔、不檢查同名，會覆寫使用者的原圖或別的附件的檔。
     * 所以這種情況外掛不轉，設定頁也標成未生效。
     *
     * @param string $filename 要存的 WebP 路徑（給 filter 參考；設定頁沒有檔案時傳空字串）
     */
    public static function is_remapped( string $filename = '' ): bool {
        if ( ! function_exists( 'wp_get_image_editor_output_format' ) ) {
            return false;
        }
        $map = wp_get_image_editor_output_format( $filename, 'image/webp' );
        return is_array( $map ) && isset( $map['image/webp'] ) && 'image/webp' !== $map['image/webp'];
    }
}
