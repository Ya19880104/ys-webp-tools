<?php
/**
 * 外掛刪檔的唯一出口：只刪 uploads 資料夾底下的檔（1.2.4）
 *
 * 核心流程下，上傳檔、轉好的 WebP、縮圖都在 uploads 裡；這裡多擋一層，
 * 路徑在 uploads 外面（含用 .. 繞出去、附件主檔存在別處）時一律不刪。
 *
 * @package YangSheep\WebpTools\Support
 * @since   1.2.4
 */

namespace YangSheep\WebpTools\Support;

defined( 'ABSPATH' ) || exit;

final class YSUploadsFile {

    /**
     * 刪掉 uploads 底下的檔
     *
     * @param string $path 檔案完整路徑
     * @return bool 有刪（或交給 wp_delete_file 處理）回 true；不在 uploads 底下、找不到檔或沒有 uploads 資料夾回 false
     */
    public static function delete( string $path ): bool {
        if ( '' === $path ) {
            return false;
        }

        $uploads = wp_get_upload_dir();
        $basedir = is_array( $uploads ) ? (string) ( $uploads['basedir'] ?? '' ) : '';
        if ( '' === $basedir ) {
            return false;
        }

        return (bool) wp_delete_file_from_directory( $path, $basedir );
    }
}
