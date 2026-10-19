<?php
/**
 * 縮圖尺寸管理模組（需求 3）
 *
 * 自動偵測站台所有已註冊的縮圖尺寸，並關閉使用者勾選停用的尺寸，
 * 避免每次上傳產生大量用不到的縮圖檔案。
 *
 * 核心邏輯參考 plugins-reference/image-sizes/app/Controllers/Common/Thumbnails.php
 *
 * @package YangSheep\WebpTools\Modules
 * @since   1.0.0
 */

namespace YangSheep\WebpTools\Modules;

use YangSheep\WebpTools\Settings\YSSettingKeys;

defined( 'ABSPATH' ) || exit;

class YSThumbnailManager {

    /** WP 內建尺寸名稱 */
    private const BUILTIN_SIZES = [ 'thumbnail', 'medium', 'medium_large', 'large' ];

    /** WP 大圖門檻特殊識別（停用即關閉 -scaled 機制） */
    public const SCALED_KEY = 'scaled';

    /** WP 大圖門檻預設值（px） */
    private const SCALED_DEFAULT = 2560;

    public function __construct() {
        add_filter( 'intermediate_image_sizes_advanced', [ $this, 'filter_sizes' ] );
        // 1.2.4：「還缺哪些尺寸」清單也要拿掉停用尺寸，見 filter_sizes() 說明
        add_filter( 'wp_get_missing_image_subsizes', [ $this, 'filter_sizes' ] );
        add_filter( 'big_image_size_threshold', [ $this, 'filter_big_image_threshold' ] );
    }

    /**
     * 移除被停用的縮圖尺寸
     *
     * 掛在兩個 filter：
     * - intermediate_image_sizes_advanced：伺服器上傳時一次產生全部縮圖（wp_create_image_subsizes）。
     * - wp_get_missing_image_subsizes：WP 7.1 區塊編輯器在瀏覽器端處理圖片時，伺服器不產生縮圖，
     *   瀏覽器照附件回應的 missing_image_sizes 逐一做好再補傳；這份清單只經過這個 filter。
     *   上傳中斷後的「補產生缺少的縮圖」（wp_update_image_subsizes）也用同一份清單。
     *
     * @since 1.0.0
     * @since 1.2.4 同時處理 wp_get_missing_image_subsizes。
     *
     * @param mixed $sizes 即將產生（或尚缺）的尺寸陣列，以尺寸名稱為鍵
     * @return mixed
     */
    public function filter_sizes( $sizes ) {
        if ( ! is_array( $sizes ) ) {
            return $sizes;
        }
        if ( ! YSSettingKeys::is_on( YSSettingKeys::MASTER_ENABLED ) ) {
            return $sizes;
        }

        $disabled = (array) YSSettingKeys::get( YSSettingKeys::DISABLED_SIZES );
        if ( empty( $disabled ) ) {
            return $sizes;
        }

        foreach ( $disabled as $name ) {
            unset( $sizes[ $name ] );
        }

        return $sizes;
    }

    /**
     * 若停用 scaled，則關閉 WP 大圖 -scaled 機制
     *
     * WP 7.1 瀏覽器端處理時，REST 首頁的 image_size_threshold 也是取這個 filter 的值，
     * 回 false（轉成 0）瀏覽器就不做 -scaled，所以兩條路都只需要這一個 filter。
     *
     * @param mixed $threshold 原門檻值
     * @return mixed
     */
    public function filter_big_image_threshold( $threshold ) {
        if ( ! YSSettingKeys::is_on( YSSettingKeys::MASTER_ENABLED ) ) {
            return $threshold;
        }

        $disabled = (array) YSSettingKeys::get( YSSettingKeys::DISABLED_SIZES );
        return in_array( self::SCALED_KEY, $disabled, true ) ? false : $threshold;
    }

    /**
     * 自動偵測所有已註冊的縮圖尺寸（供設定頁列出）
     *
     * @return array<string, array{label:string, width:int, height:int, crop:bool, source:string}>
     */
    public static function detect_sizes(): array {
        global $_wp_additional_image_sizes;

        $result = [];

        $names = get_intermediate_image_sizes();
        if ( ! is_array( $names ) ) {
            $names = [];
        }

        foreach ( $names as $name ) {
            if ( in_array( $name, self::BUILTIN_SIZES, true ) ) {
                $width  = (int) get_option( "{$name}_size_w" );
                $height = (int) get_option( "{$name}_size_h" );
                $crop   = (bool) get_option( "{$name}_crop" );
                $source = __( 'WordPress 內建', 'ys-webp-tools' );
            } elseif ( isset( $_wp_additional_image_sizes[ $name ] ) ) {
                $width  = (int) ( $_wp_additional_image_sizes[ $name ]['width'] ?? 0 );
                $height = (int) ( $_wp_additional_image_sizes[ $name ]['height'] ?? 0 );
                $crop   = (bool) ( $_wp_additional_image_sizes[ $name ]['crop'] ?? false );
                $source = __( '主題／外掛', 'ys-webp-tools' );
            } else {
                $width  = 0;
                $height = 0;
                $crop   = false;
                $source = __( '主題／外掛', 'ys-webp-tools' );
            }

            $result[ $name ] = [
                'label'  => $name,
                'width'  => $width,
                'height' => $height,
                'crop'   => $crop,
                'source' => $source,
            ];
        }

        // 特殊：WP 大圖 -scaled 門檻機制
        $result[ self::SCALED_KEY ] = [
            'label'  => self::SCALED_KEY,
            'width'  => self::SCALED_DEFAULT,
            'height' => self::SCALED_DEFAULT,
            'crop'   => false,
            'source' => __( 'WordPress 大圖門檻', 'ys-webp-tools' ),
        ];

        return $result;
    }
}
