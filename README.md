# YS WebP Tools

YANGSHEEP DESIGN 圖片優化外掛 — 上傳自動轉 WebP、自動縮圖、關閉不需要的縮圖尺寸，降低圖片體積、節省磁碟空間、加快網站載入。

目前版本：**1.2.5**（更新內容見 CHANGELOG.md）

## 功能

| 功能 | 說明 |
|------|------|
| **WebP 轉換** | 新上傳的 JPG/PNG 自動轉成 WebP。預設取代原檔（最省空間），可開啟「保留原始檔」並存。品質與來源格式可設定。 |
| **自動縮圖** | 上傳超過設定最大寬/高的圖片時，自動等比例縮小並覆寫原圖。 |
| **縮圖尺寸管理** | 自動偵測所有已註冊的縮圖尺寸（含主題／外掛動態尺寸與 WP 大圖 `-scaled` 門檻），可逐項或**一鍵全部**停用，減少多餘檔案。 |
| **既有圖片工具** | 對既有媒體：批次重生縮圖（**清理停用尺寸**／**完整重建**兩模式）；**內容圖片網址修復**——掃描文章／頁面，把指向已刪除檔案的破圖網址替換成有效網址（先預覽再執行）。偵測到 WooCommerce 時引導至其內建重生工具。 |

本外掛僅處理「啟用後新上傳」的圖片，**不會變動既有媒體庫**。

## 安裝

1. 將 `ys-webp-tools` 目錄上傳至 `wp-content/plugins/`
2. 於「外掛」頁面啟用「YS WebP Tools」
3. 進入後台「電商工具箱 → WebP 工具」進行設定

需求：WordPress 6.0+、PHP 8.0+。轉 WebP 要靠主機的 GD 或 Imagick 能輸出 WebP，有一個能就會用它轉；都不能時不會轉檔、上傳的原圖原樣保留，設定頁「目前狀態」會顯示「未生效」。

## 設定

後台「電商工具箱 → WebP 工具」分為六個頁籤：

1. **一般設定** — 外掛總開關，以及「上傳時轉 WebP」「自動縮小」目前是否生效（附連結到對應頁籤）
2. **WebP 轉換** — 啟用開關、品質（1–100）、來源格式（JPEG/PNG/GIF）、是否保留原始檔
3. **自動縮圖** — 啟用開關、最大寬度、最大高度（0 = 不限）
4. **縮圖尺寸管理** — 自動偵測尺寸列表、逐項或一鍵全部停用
5. **既有圖片工具** — 批次重生縮圖（清理停用尺寸／完整重建）、內容圖片網址修復、WooCommerce 引導
6. **說明文件**

### 安全預設

所有具破壞性的功能（WebP 取代原檔、縮圖覆寫原圖）**預設關閉**，需於設定頁明確開啟後才生效。安裝啟用外掛本身不會改動任何檔案。目前開了哪些，看「一般設定」的「目前狀態」。

## 注意事項

- 「WebP 品質」用在外掛轉出的 WebP：上傳的那張圖，以及 WordPress 7.1 由瀏覽器做好補傳的縮圖與 `-scaled` 大圖。由伺服器處理時，WordPress 自己從主檔產生的縮圖，以及超過 2560 px 時網站實際用的 `-scaled` 大圖，用 WordPress 的品質設定（預設 86，其他外掛可能改過）。
- 其他外掛（或自訂程式）把 WebP 轉成別的格式時，外掛不會轉檔、上傳的原圖保留，設定頁「目前狀態」顯示「未生效（其他外掛會把 WebP 轉成別的格式）」。
- 「取代原檔」會刪除原始 JPG/PNG，無法復原；若需保留請開啟「保留原始檔」。保留的是上傳的那張原圖，縮圖一律只留 WebP（含 WordPress 7.1 由瀏覽器做好補傳的縮圖）。
- GIF 動圖轉 WebP 會失去動畫，因此 GIF 預設不勾選轉換。
- 自動縮圖排除 GIF，避免破壞動畫。
- 支援 JPG／JPEG／PNG（`.jpg` 與 `.jpeg` 同屬 image/jpeg，皆可轉換）。
- 手機拍攝的 JPEG 在自動縮小或轉成 WebP 時，依 EXIF 記錄的方向轉正。辨識拍攝方向需要 PHP 的 EXIF 擴充套件。
- 「批次重新產生縮圖」會刪除既有縮圖後重建，無法復原，執行前建議備份。
- WordPress 7.1 起，在 https 網站用較新的 Chrome／Edge 從區塊編輯器上傳圖片時，縮圖改由瀏覽器做好再逐張上傳。1.2.4 起這條路一樣會跳過停用的尺寸（包括 `scaled`）；上傳中斷後補做縮圖時，也不會補出停用的尺寸。

## 開發者：讓特定上傳保留原檔

`ys_webp_tools_convert_upload` 在每張圖真的要轉成 WebP 之前呼叫，回傳 `false` 就保留原檔、不轉 WebP。

- 參數：`( bool $convert, array $file )`
  - `$convert`：預設 `true`。
  - `$file`：`wp_handle_upload` 的結果，含 `file`（伺服器上的完整路徑）、`url`、`type`（MIME）。
- 只在設定本來就會轉的時候才呼叫：總開關與「上傳時轉 WebP」都開著，而且格式在「要轉換的來源格式」裡。
- 只影響轉檔；「自動縮圖」照設定執行。
- 經過這個 filter 的入口：媒體庫視窗（wp.media）、媒體 → 新增媒體檔案、區塊編輯器上傳（REST）、`media_handle_sideload()`／`media_sideload_image()`、WP-CLI `wp media import`、WordPress 7.1 瀏覽器端處理時補傳的縮圖。`wp_upload_bits()` 不走上傳流程，本來就不會轉。
- WordPress 7.1 區塊編輯器在瀏覽器端處理圖片時，縮圖是做好後一張張補傳到同一個附件。這時 `$convert` 的預設值跟著主檔：主檔是 WebP 才轉，主檔保留原格式就不轉，同一個附件的格式才會一致。

### 範例：通知信用的 Logo 維持原圖

Outlook 桌面版不顯示 WebP，只出現在信件裡的 Logo 可以保留原本的 PNG／JPG。

1. 在「選擇信件 Logo」的媒體庫視窗，替上傳器加一個 multipart 參數（名稱由你的外掛決定，這裡用 `myplugin_upload_context`）：

```js
var frame = wp.media( { title: '信件 Logo', library: { type: 'image' }, multiple: false } );
frame.on( 'uploader:ready', function () {
	frame.uploader.uploader.param( 'myplugin_upload_context', 'email_logo' );
} );
frame.open();
```

2. 在 filter 裡判斷這個參數。媒體庫視窗的上傳由 `async-upload.php` 處理，filter 執行時參數就在同一個請求的 `$_POST` 裡（`async-upload.php` 已先檢查過 nonce 與上傳權限）：

```php
add_filter( 'ys_webp_tools_convert_upload', function ( $convert, $file ) {
	$context = isset( $_POST['myplugin_upload_context'] ) ? sanitize_key( wp_unslash( $_POST['myplugin_upload_context'] ) ) : '';
	if ( 'email_logo' === $context ) {
		return false;
	}
	return $convert;
}, 10, 2 );
```

- 參數只帶在那個媒體庫視窗的上傳器上，其他地方上傳照常轉檔；從媒體庫挑既有的圖不會重新處理。
- 區塊編輯器上傳時，在 `mediaUpload` 的 `additionalData` 帶同名參數一樣有效。

## 技術資訊

- 命名空間：`YangSheep\WebpTools`（PSR-4，`src/`）
- 設定儲存於自訂資料表 `{prefix}ys_webp_tools_settings`（非 wp_options）
- 後台操作走 AJAX（nonce + 權限驗證），非 form POST
- HPOS 相容（WooCommerce 非必要依賴）
- 透過 YS Plugin Hub Client 提供自動更新

## 作者

**YANGSHEEP DESIGN** — https://yangsheep.com.tw
