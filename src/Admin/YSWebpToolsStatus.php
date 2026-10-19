<?php
/**
 * 一般設定頁的「目前狀態」
 *
 * 取代 1.2.3 以前寫死的「安全提醒：…預設為關閉…」——功能已經打開時，那句話會讓人以為還沒開。
 * 改成照已儲存的設定，逐項顯示上傳時轉 WebP、自動縮小目前有沒有在作用，並附連結到對應頁籤。
 * 設定頁第一次輸出與 AJAX 儲存後的更新都用這裡的輸出，文字只有一份。
 *
 * @package YangSheep\WebpTools\Admin
 * @since   1.2.4
 */

namespace YangSheep\WebpTools\Admin;

use YangSheep\WebpTools\Settings\YSSettingKeys;
use YangSheep\WebpTools\Support\YSWebpOutput;

defined( 'ABSPATH' ) || exit;

final class YSWebpToolsStatus {

    /** 狀態：作用中 */
    public const STATE_ON = 'on';

    /** 狀態：未開啟 */
    public const STATE_OFF = 'off';

    /** 狀態：開著但不會作用（總開關關閉、沒選格式、沒設上限、主機不能輸出 WebP、WebP 被別的外掛對應成別的格式） */
    public const STATE_IDLE = 'idle';

    /**
     * 依設定算出各功能的狀態列
     *
     * @since 1.2.4 第二個參數：主機能不能輸出 WebP；第三個參數：WebP 有沒有被別的外掛對應成別的格式（null＝自動偵測）。
     *
     * @param array<string, mixed> $settings       YSSettingKeys::all() 的結果（缺的鍵用預設值）
     * @param bool|null            $webp_supported 主機能不能輸出 WebP；null 時用 host_supports_webp() 偵測
     * @param bool|null            $webp_remapped  WebP 有沒有被對應成別的格式；null 時用轉檔同一個判斷 YSWebpOutput::is_remapped()
     * @return list<array{key:string, label:string, state:string, text:string, tab:string, link:string}>
     */
    public static function items( array $settings, ?bool $webp_supported = null, ?bool $webp_remapped = null ): array {
        $settings = array_merge( YSSettingKeys::defaults(), $settings );
        $master   = YSSettingKeys::to_bool( $settings[ YSSettingKeys::MASTER_ENABLED ] );

        if ( null === $webp_supported ) {
            $webp_supported = self::host_supports_webp();
        }
        if ( null === $webp_remapped ) {
            $webp_remapped = YSWebpOutput::is_remapped();
        }

        return [
            self::webp_item( $settings, $master, $webp_supported, $webp_remapped ),
            self::resize_item( $settings, $master ),
        ];
    }

    /**
     * 主機能不能輸出 WebP（GD 或 Imagick 有一個能就算；轉檔時核心會挑能輸出的那個）
     *
     * @since 1.2.4
     */
    public static function host_supports_webp(): bool {
        if ( ! function_exists( 'wp_image_editor_supports' ) ) {
            return true;
        }
        return (bool) wp_image_editor_supports( [ 'mime_type' => 'image/webp' ] );
    }

    /**
     * 輸出狀態區塊 HTML（各欄位已跳脫）
     *
     * @param array<string, mixed> $settings       YSSettingKeys::all() 的結果
     * @param bool|null            $webp_supported 主機能不能輸出 WebP；null＝自動偵測
     * @param bool|null            $webp_remapped  WebP 有沒有被對應成別的格式；null＝自動偵測
     */
    public static function render( array $settings, ?bool $webp_supported = null, ?bool $webp_remapped = null ): string {
        $rows = '';
        foreach ( self::items( $settings, $webp_supported, $webp_remapped ) as $item ) {
            $rows .= sprintf(
                '<li class="ys-webp-status-item is-%1$s" data-ys-webp-status="%2$s">'
                . '<span class="ys-webp-status-dot" aria-hidden="true"></span>'
                . '<span class="ys-webp-status-text"><span class="ys-webp-status-label">%3$s</span>%4$s</span>'
                . '<a href="#" class="ys-webp-status-link" data-ys-webp-goto="%5$s">%6$s</a>'
                . '</li>',
                esc_attr( $item['state'] ),
                esc_attr( $item['key'] ),
                esc_html( $item['label'] . '：' ),
                esc_html( $item['text'] ),
                esc_attr( $item['tab'] ),
                esc_html( $item['link'] )
            );
        }

        return '<div class="ys-webp-status" id="ys-webp-status" aria-live="polite">'
            . '<div class="ys-webp-status-title"><span class="dashicons dashicons-visibility" aria-hidden="true"></span>'
            . esc_html__( '目前狀態', 'ys-webp-tools' ) . '</div>'
            . '<ul class="ys-webp-status-list">' . $rows . '</ul>'
            . '</div>';
    }

    /**
     * 上傳時轉 WebP
     *
     * @param array<string, mixed> $settings  設定（已補預設值）
     * @param bool                 $master    總開關
     * @param bool                 $supported 主機能不能輸出 WebP
     * @param bool                 $remapped  WebP 有沒有被別的外掛對應成別的格式
     * @return array{key:string, label:string, state:string, text:string, tab:string, link:string}
     */
    private static function webp_item( array $settings, bool $master, bool $supported, bool $remapped ): array {
        $enabled = YSSettingKeys::to_bool( $settings[ YSSettingKeys::WEBP_ENABLED ] );
        $quality = max( 1, min( 100, (int) $settings[ YSSettingKeys::WEBP_QUALITY ] ) );
        $formats = array_intersect(
            array_map( 'strtolower', array_map( 'strval', (array) $settings[ YSSettingKeys::WEBP_FORMATS ] ) ),
            [ 'jpeg', 'png', 'gif' ]
        );

        if ( ! $enabled ) {
            $state = self::STATE_OFF;
            $text  = __( '未開啟', 'ys-webp-tools' );
        } elseif ( ! $master ) {
            $state = self::STATE_IDLE;
            $text  = __( '未生效（總開關已關閉）', 'ys-webp-tools' );
        } elseif ( empty( $formats ) ) {
            $state = self::STATE_IDLE;
            $text  = __( '已開啟，但沒有勾選要轉換的格式', 'ys-webp-tools' );
        } elseif ( ! $supported ) {
            // 1.2.4：主機不能輸出 WebP 時，上傳照常、原圖保留，不會轉
            $state = self::STATE_IDLE;
            $text  = __( '未生效（主機的圖片處理元件不支援 WebP）', 'ys-webp-tools' );
        } elseif ( $remapped ) {
            // 1.2.4：別的外掛把 WebP 對應成別的格式時，轉檔會跳過（跟 YSWebpConverter 同一個判斷）
            $state = self::STATE_IDLE;
            $text  = __( '未生效（其他外掛會把 WebP 轉成別的格式）', 'ys-webp-tools' );
        } else {
            $state = self::STATE_ON;
            /* translators: %d: WebP 品質 1–100 */
            $text = sprintf( __( '已開啟（品質 %d）', 'ys-webp-tools' ), $quality );
        }

        return [
            'key'   => 'webp',
            'label' => __( '上傳時轉 WebP', 'ys-webp-tools' ),
            'state' => $state,
            'text'  => $text,
            'tab'   => 'webp',
            'link'  => __( '前往 WebP 轉換 →', 'ys-webp-tools' ),
        ];
    }

    /**
     * 上傳時自動縮小
     *
     * @param array<string, mixed> $settings 設定（已補預設值）
     * @param bool                 $master   總開關
     * @return array{key:string, label:string, state:string, text:string, tab:string, link:string}
     */
    private static function resize_item( array $settings, bool $master ): array {
        $enabled = YSSettingKeys::to_bool( $settings[ YSSettingKeys::RESIZE_ENABLED ] );
        $max_w   = max( 0, (int) $settings[ YSSettingKeys::RESIZE_MAX_WIDTH ] );
        $max_h   = max( 0, (int) $settings[ YSSettingKeys::RESIZE_MAX_HEIGHT ] );

        if ( ! $enabled ) {
            $state = self::STATE_OFF;
            $text  = __( '未開啟', 'ys-webp-tools' );
        } elseif ( ! $master ) {
            $state = self::STATE_IDLE;
            $text  = __( '未生效（總開關已關閉）', 'ys-webp-tools' );
        } elseif ( $max_w > 0 && $max_h > 0 ) {
            $state = self::STATE_ON;
            /* translators: 1: 最大寬度 px, 2: 最大高度 px */
            $text = sprintf( __( '已開啟（寬度上限 %1$d px、高度上限 %2$d px）', 'ys-webp-tools' ), $max_w, $max_h );
        } elseif ( $max_w > 0 ) {
            $state = self::STATE_ON;
            /* translators: %d: 最大寬度 px */
            $text = sprintf( __( '已開啟（寬度上限 %d px）', 'ys-webp-tools' ), $max_w );
        } elseif ( $max_h > 0 ) {
            $state = self::STATE_ON;
            /* translators: %d: 最大高度 px */
            $text = sprintf( __( '已開啟（高度上限 %d px）', 'ys-webp-tools' ), $max_h );
        } else {
            $state = self::STATE_IDLE;
            $text  = __( '已開啟，但沒有設定寬度或高度上限', 'ys-webp-tools' );
        }

        return [
            'key'   => 'resize',
            'label' => __( '自動縮小', 'ys-webp-tools' ),
            'state' => $state,
            'text'  => $text,
            'tab'   => 'resize',
            'link'  => __( '前往自動縮圖 →', 'ys-webp-tools' ),
        ];
    }
}
