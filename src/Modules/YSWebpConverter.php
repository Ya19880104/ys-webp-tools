<?php
/**
 * WebP 轉換模組（需求 1）
 *
 * 上傳圖片時自動轉成 WebP。預設「取代原檔」（刪除原 JPG/PNG），
 * 可透過「保留原始檔」開關保留原檔並存。保留的是使用者上傳的那張圖；
 * WP 7.1 瀏覽器端處理補傳的縮圖是衍生檔，轉好後原格式一律不留。
 *
 * Hook priority 20 —— 晚於自動縮圖（priority 10），對縮小後的圖轉檔。
 *
 * 所有上傳入口最後都經過 wp_handle_upload 這個 filter（媒體庫視窗、媒體新增頁、
 * REST 上傳、媒體側載 media_handle_sideload／media_sideload_image、WP-CLI 匯入、
 * WP 7.1 瀏覽器端處理補傳的子尺寸），所以轉檔只在這裡做一次判斷。
 * 每次真的要轉之前都會問 ys_webp_tools_convert_upload，回 false 就保留原檔。
 * wp_upload_bits() 不經過這個 filter，本來就不會轉。
 *
 * 核心轉換邏輯參考 plugins-reference/image-sizes/app/Controllers/Common/Convert_Webp.php
 *
 * @package YangSheep\WebpTools\Modules
 * @since   1.0.0
 */

namespace YangSheep\WebpTools\Modules;

use YangSheep\WebpTools\Settings\YSSettingKeys;
use YangSheep\WebpTools\Support\YSJpegOrientation;
use YangSheep\WebpTools\Support\YSUploadsFile;
use YangSheep\WebpTools\Support\YSWebpOutput;

defined( 'ABSPATH' ) || exit;

class YSWebpConverter {

    /** 格式短碼 → MIME 對應 */
    private const FORMAT_MIME_MAP = [
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
    ];

    /** 對外 filter：決定這個上傳檔要不要轉成 WebP */
    public const FILTER_CONVERT_UPLOAD = 'ys_webp_tools_convert_upload';

    /**
     * 目前這個 REST 請求若是 WP 7.1 的子尺寸補傳（/wp/v2/media/{id}/sideload），記下所屬附件 ID
     *
     * @var int 0 = 不是補傳
     */
    private int $rest_sideload_parent = 0;

    /**
     * 同一個補傳請求的 image_size（可能是單一名稱或名稱陣列）
     *
     * @var string[]
     */
    private array $rest_sideload_sizes = [];

    /** WP 7.1 補傳時，核心刻意保留的原始格式檔（例如 HEIC 旁邊的原檔），絕不轉 */
    private const SIZE_SOURCE_ORIGINAL = 'source_original';

    public function __construct() {
        add_filter( 'wp_handle_upload', [ $this, 'convert_on_upload' ], 20 );
        add_filter( 'rest_request_before_callbacks', [ $this, 'remember_rest_sideload' ], 10, 3 );
        add_filter( 'rest_request_after_callbacks', [ $this, 'forget_rest_sideload' ], 10, 3 );
    }

    /**
     * 上傳時轉成 WebP（取代或保留原檔）
     *
     * @param mixed $upload wp_handle_upload 結果（file/url/type）
     * @return mixed
     */
    public function convert_on_upload( $upload ) {
        if ( ! is_array( $upload ) || isset( $upload['error'] ) ) {
            return $upload;
        }
        if ( ! YSSettingKeys::is_on( YSSettingKeys::MASTER_ENABLED ) ) {
            return $upload;
        }
        if ( ! YSSettingKeys::is_on( YSSettingKeys::WEBP_ENABLED ) ) {
            return $upload;
        }

        $type = $upload['type'] ?? '';
        if ( ! $this->is_convertible_mime( $type ) ) {
            return $upload;
        }

        $source = $upload['file'] ?? '';
        if ( ! $source || ! file_exists( $source ) ) {
            return $upload;
        }

        // 補傳的 source_original 是核心刻意留下的原始格式檔，不轉也不問 filter（1.2.4）
        if ( $this->rest_sideload_parent > 0 && in_array( self::SIZE_SOURCE_ORIGINAL, $this->rest_sideload_sizes, true ) ) {
            return $upload;
        }

        if ( ! $this->should_convert( $upload ) ) {
            return $upload;
        }

        $webp_path = $this->convert_to_webp( $source );
        if ( ! $webp_path ) {
            return $upload;
        }

        // 取代或保留原檔（安全閥）。「保留原始檔」只管使用者上傳的那張圖（附件的主檔）。
        // WP 7.1 瀏覽器端處理補傳到既有附件的縮圖、scaled 是從主檔衍生的檔，
        // 附件只記轉好的 WebP，原格式那份沒有人引用、刪附件也不會刪，所以一律不留（1.2.4）。
        if ( $this->rest_sideload_parent > 0 || ! YSSettingKeys::is_on( YSSettingKeys::WEBP_KEEP_ORIGINAL ) ) {
            YSUploadsFile::delete( $source ); // 只刪 uploads 底下的檔
        }

        return [
            'file' => $webp_path,
            'url'  => $this->path_to_url( $webp_path ),
            'type' => 'image/webp',
        ];
    }

    /**
     * 設定已決定要轉之後，最後再問一次外部 filter
     *
     * 一般上傳預設轉。WP 7.1 瀏覽器端處理補傳子尺寸時，預設跟著主檔：
     * 主檔已是 WebP 才轉，主檔保留原格式（例如 filter 回 false）就不轉，
     * 同一個附件的各尺寸格式才會一致。
     *
     * @param array $upload wp_handle_upload 結果（file/url/type）
     */
    private function should_convert( array $upload ): bool {
        $default = true;
        if ( $this->rest_sideload_parent > 0 ) {
            $default = ( 'image/webp' === get_post_mime_type( $this->rest_sideload_parent ) );
        }

        /**
         * 決定這個上傳的圖要不要轉成 WebP。
         *
         * 只在設定本來就會轉的時候才呼叫：總開關與「上傳時轉 WebP」都開著，
         * 且檔案格式在「要轉換的來源格式」裡。回 false 就保留原檔、不轉 WebP；
         * 「自動縮圖」不受影響。
         *
         * 媒體庫視窗（wp.media）上傳器帶的 multipart 參數，在這個 filter 執行時
         * 就在同一個請求的 $_POST 裡，可以用來判斷上傳的用途。
         *
         * @since 1.2.4
         *
         * @param bool  $convert 預設 true（WP 7.1 子尺寸補傳時跟著主檔格式）。
         * @param array $file    wp_handle_upload 的結果：file（伺服器上的完整路徑）、url、type（MIME）。
         */
        return (bool) apply_filters( self::FILTER_CONVERT_UPLOAD, $default, $upload );
    }

    /**
     * REST 請求開始：若是 WP 7.1 子尺寸補傳，記下所屬附件與 image_size
     *
     * @param mixed $response 目前的回應（通常是 null）
     * @param mixed $handler  路由處理資訊
     * @param mixed $request  WP_REST_Request
     * @return mixed 原樣回傳
     */
    public function remember_rest_sideload( $response, $handler, $request ) {
        if ( $request instanceof \WP_REST_Request && self::is_rest_sideload( $handler ) ) {
            $this->rest_sideload_parent = absint( $request['id'] );
            $size                       = $request['image_size'];
            $this->rest_sideload_sizes  = array_map( 'strval', is_array( $size ) ? array_values( $size ) : [ $size ] );
        }
        return $response;
    }

    /**
     * REST 請求結束：清掉補傳記號
     *
     * @param mixed $response 回應
     * @param mixed $handler  路由處理資訊
     * @param mixed $request  WP_REST_Request
     * @return mixed 原樣回傳
     */
    public function forget_rest_sideload( $response, $handler, $request ) {
        if ( self::is_rest_sideload( $handler ) ) {
            $this->rest_sideload_parent = 0;
            $this->rest_sideload_sizes  = [];
        }
        return $response;
    }

    /**
     * 判斷路由是否為核心附件控制器的子尺寸補傳（WP 7.1 起才有）
     *
     * @param mixed $handler 路由處理資訊
     */
    private static function is_rest_sideload( $handler ): bool {
        $callback = is_array( $handler ) ? ( $handler['callback'] ?? null ) : null;
        return is_array( $callback )
            && isset( $callback[0], $callback[1] )
            && $callback[0] instanceof \WP_REST_Attachments_Controller
            && 'sideload_item' === $callback[1];
    }

    /**
     * 檢查 MIME 是否在使用者勾選的轉換格式白名單內
     *
     * 永不轉換 WebP 自身、SVG 或白名單外格式。
     *
     * @param string $mime 待檢查的 MIME
     */
    private function is_convertible_mime( string $mime ): bool {
        $formats = (array) YSSettingKeys::get( YSSettingKeys::WEBP_FORMATS );
        $allowed = [];
        foreach ( $formats as $f ) {
            $f = strtolower( (string) $f );
            if ( isset( self::FORMAT_MIME_MAP[ $f ] ) ) {
                $allowed[] = self::FORMAT_MIME_MAP[ $f ];
            }
        }
        return in_array( $mime, $allowed, true );
    }

    /**
     * 將來源圖轉為 WebP
     *
     * @param string $source 來源檔路徑
     * @return string|false 轉換後的 webp 路徑，失敗回 false
     */
    private function convert_to_webp( string $source ) {
        $info = pathinfo( $source );
        $ext  = strtolower( $info['extension'] ?? '' );
        if ( 'webp' === $ext || '' === $ext ) {
            return false;
        }

        $dir       = $info['dirname'];
        $name      = $info['filename'];
        $webp_path = $dir . '/' . $name . '.webp';

        // 避免不同來源產生同一個 webp（foo.jpg + foo.png → foo.webp）
        if ( file_exists( $webp_path ) ) {
            $unique    = wp_unique_filename( $dir, $name . '.webp' );
            $webp_path = $dir . '/' . $unique;
        }

        // 別的外掛把 image/webp 對應成別的格式：不轉，原檔照留（1.2.4，審查第 2 輪 R1）。
        // 轉了的話核心產生縮圖時會把 WebP 主檔再轉一次、存成同名檔（不檢查同名），覆寫原圖或別的附件的檔。
        // 設定頁「目前狀態」用同一個判斷。
        if ( YSWebpOutput::is_remapped( $webp_path ) ) {
            return false;
        }

        wp_raise_memory_limit( 'image' );

        // 記憶體保護（防大圖 OOM）
        $dims = @getimagesize( $source );
        $orientation = IMAGETYPE_JPEG === ( $dims[2] ?? null ) ? YSJpegOrientation::read( $source ) : 1;
        if ( is_array( $dims ) ) {
            $pixels       = (int) $dims[0] * (int) $dims[1];
            $needed_bytes = $pixels * ( $orientation >= 5 ? 9 : 8 ); // 解碼緩衝、工作副本與旋轉預留
            $memory_limit = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
            $memory_usage = memory_get_usage( true );
            if ( $memory_limit > 0 && ( $memory_usage + $needed_bytes ) > $memory_limit ) {
                return false;
            }
        }

        // 取編輯器與存檔期間，不讓 image_editor_output_format 把格式改掉：
        // 改了格式，副檔名就跟著改，可能寫到別的附件的同名檔（1.2.4）。
        // 用自己的 closure，不用 __return_empty_array——核心補傳時也掛它，移除時不能把核心的拿掉。
        $keep_webp = static function () {
            return [];
        };

        // 「WebP 品質」設定（1.2.4，審查第 2 輪 R2）：核心 save() 轉格式時會不帶參數再呼叫
        // set_quality()，品質被改回 wp_editor_set_quality 給 WebP 的預設 86；1.0.0 起設定一直沒用到。
        // 存檔期間用自己的 closure 讓 WebP 回傳設定值，其他格式原樣交回，finally 拿掉。
        $quality      = max( 1, min( 100, (int) YSSettingKeys::get( YSSettingKeys::WEBP_QUALITY ) ) );
        $webp_quality = static function ( $value, $mime_type = '' ) use ( $quality ) {
            return 'image/webp' === $mime_type ? $quality : $value;
        };

        add_filter( 'image_editor_output_format', $keep_webp, PHP_INT_MAX );
        add_filter( 'wp_editor_set_quality', $webp_quality, PHP_INT_MAX, 2 );
        try {
            return $this->save_as_webp( $source, $webp_path, $quality, $orientation );
        } finally {
            remove_filter( 'image_editor_output_format', $keep_webp, PHP_INT_MAX );
            remove_filter( 'wp_editor_set_quality', $webp_quality, PHP_INT_MAX );
        }
    }

    /**
     * 用能輸出 WebP 的編輯器存出 $webp_path；失敗時只會清掉自己剛建的那個路徑
     *
     * 1.2.3 以前：取編輯器沒指定輸出格式，WP 預設先選 Imagick；Imagick 不支援 WebP 時，
     * 核心改存預設的 JPEG、檔名也改成 .jpg，接著被當成「轉檔失敗的檔」刪掉——
     * 來源是 JPEG 就刪到上傳原圖，來源是 PNG 就覆寫、刪掉同名 .jpg（可能是別的附件的主檔）。
     *
     * @param string $source    來源檔路徑
     * @param string $webp_path 要存出的 WebP 路徑（存檔前確認不存在）
     * @param int    $quality   WebP 品質 1–100（設定值）
     * @param int    $orientation JPEG 的 EXIF 方向，1 表示毋須調整
     * @return string|false 存好的 WebP 路徑；不轉或失敗回 false（任何既有的檔都不動）
     */
    private function save_as_webp( string $source, string $webp_path, int $quality, int $orientation ) {
        // 要求能輸出 WebP：核心會優先挑兩種格式都支援的編輯器（例如 Imagick 不支援、GD 支援時改用 GD）
        $editor = wp_get_image_editor( $source, [ 'output_mime_type' => 'image/webp' ] );
        if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/webp' ) ) {
            return false; // 主機不能輸出 WebP：不轉、不刪，原檔原樣保留
        }

        if ( $orientation > 1 && ! YSJpegOrientation::apply( $editor, $source, $orientation ) ) {
            return false; // 轉正失敗時保留 JPEG 及原有的 EXIF 方向
        }

        // 目的檔在這之前就存在（例如剛好被別的請求建立）：不覆寫，也不能當成自己的檔清掉
        if ( file_exists( $webp_path ) ) {
            return false;
        }

        $editor->set_quality( $quality );

        $result = $editor->save( $webp_path, 'image/webp' );
        if ( is_wp_error( $result ) ) {
            return false;
        }

        $saved_path = (string) ( $result['path'] ?? $webp_path );
        $saved_mime = (string) ( $result['mime-type'] ?? '' );

        // 編輯器把路徑改掉了：不知道寫到哪個檔，那可能是來源或別的附件的檔，一律不刪、不採用
        if ( wp_normalize_path( $saved_path ) !== wp_normalize_path( $webp_path ) ) {
            return false;
        }

        // 存在自己指定的路徑、卻不是 WebP：那是剛建的檔，清掉
        if ( '' !== $saved_mime && 'image/webp' !== $saved_mime ) {
            YSUploadsFile::delete( $saved_path ); // 只刪 uploads 底下的檔
            return false;
        }

        return $saved_path;
    }

    /**
     * 檔案路徑轉 URL（優先以 uploads 目錄對應）
     *
     * @param string $path 檔案絕對路徑
     */
    private function path_to_url( string $path ): string {
        $uploads = wp_get_upload_dir();
        if ( ! empty( $uploads['basedir'] ) && ! empty( $uploads['baseurl'] )
            && 0 === strpos( $path, $uploads['basedir'] ) ) {
            return str_replace( $uploads['basedir'], $uploads['baseurl'], $path );
        }
        // 後備：以 ABSPATH 對應 home_url
        return str_replace( ABSPATH, trailingslashit( home_url( '/' ) ), $path );
    }
}
