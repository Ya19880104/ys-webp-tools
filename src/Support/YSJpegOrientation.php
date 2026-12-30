<?php
/**
 * 將 JPEG 的 EXIF 方向套用到像素，再由呼叫端存檔。
 *
 * @package YangSheep\WebpTools\Support
 */

namespace YangSheep\WebpTools\Support;

defined( 'ABSPATH' ) || exit;

final class YSJpegOrientation {

    public static function read( string $file ): int {
        $exif = is_callable( 'exif_read_data' ) ? @exif_read_data( $file ) : false;
        $orientation = (int) ( $exif['Orientation'] ?? 1 );
        return $orientation >= 2 && $orientation <= 8 ? $orientation : 1;
    }

    public static function apply( \WP_Image_Editor $editor, string $file, int $orientation ): bool {
        // 區塊編輯器的瀏覽器端縮圖會暫停核心的旋轉。這裡先校正即將重編碼的檔案。
        $keep_orientation = static function ( $value, $path ) use ( $file, $orientation ) {
            return $file === $path ? $orientation : $value;
        };
        add_filter( 'wp_image_maybe_exif_rotate', $keep_orientation, PHP_INT_MAX, 2 );
        try {
            return true === $editor->maybe_exif_rotate();
        } finally {
            remove_filter( 'wp_image_maybe_exif_rotate', $keep_orientation, PHP_INT_MAX );
        }
    }
}
