<?php

declare(strict_types=1);

$root     = dirname(__DIR__);
$template = file_get_contents($root . '/templates/admin/settings.php');
$css      = file_get_contents($root . '/assets/css/ys-webp-tools-admin.css');
$loader   = file_get_contents($root . '/vendor/yangsheep/ys-plugin-hub-client/ys-plugin-hub-client.php');
$failures = 0;

function ys_webp_ui_assert(bool $condition, string $message, int &$failures): void
{
	if (!$condition) {
		++$failures;
		fwrite(STDERR, "FAIL: {$message}\n");
		return;
	}

	echo "PASS: {$message}\n";
}

ys_webp_ui_assert(
	str_contains($css, 'max-width: 1200px;')
		&& str_contains($css, 'linear-gradient(135deg, #8fa8b8 0%, #7a95a6 100%)'),
	'WebP uses the shared width and hero treatment',
	$failures
);

ys_webp_ui_assert(
	str_contains($template, 'class="ys-webp-settings-form"')
		&& str_contains($css, '.ys-webp-settings-form {')
		&& str_contains($css, 'border-radius: 0 0 12px 12px;'),
	'WebP connects tabs, panels, and save footer into one settings shell',
	$failures
);

ys_webp_ui_assert(
	str_contains($loader, 'Version:     2.0.5')
		&& str_contains($loader, 'YSToolboxMenuNormalizer')
		&& !str_contains($loader, 'FeaturesUtil::declare_compatibility'),
	'WebP vendors Hub Client 2.0.5 without a library-owned HPOS declaration',
	$failures
);

// P1（2026-07-26）：縮圖尺寸表在窄幅只能於專用容器內水平捲動，
// 容器須為可聚焦的 named region；桌面五欄不變。
ys_webp_ui_assert(
	str_contains($template, 'class="ys-webp-size-scroll"')
		&& str_contains($template, 'role="region"')
		&& str_contains($template, 'tabindex="0"')
		&& preg_match('/\.ys-webp-size-scroll\s*\{[^}]*overflow-x:\s*auto/s', $css)
		&& preg_match('/\.ys-webp-size-scroll\s+\.ys-webp-size-table\s*\{[^}]*min-width/s', $css),
	'WebP size table scrolls inside a focusable region instead of overflowing the admin body',
	$failures
);

// 1.2.4：一般設定的「安全提醒：…預設為關閉…」改成照設定顯示目前狀態，
// 附連結切到對應頁籤，儲存後由 AJAX 回傳的 status_html 更新。
$js     = file_get_contents($root . '/assets/js/ys-webp-tools-admin.js');
$ajax   = file_get_contents($root . '/src/Admin/YSWebpToolsAjaxHandler.php');
$status = is_file($root . '/src/Admin/YSWebpToolsStatus.php') ? file_get_contents($root . '/src/Admin/YSWebpToolsStatus.php') : '';

ys_webp_ui_assert(
	!str_contains($template, '預設為關閉')
		&& !str_contains($template, '安全提醒')
		&& str_contains($template, 'YSWebpToolsStatus::render( $s )'),
	'General tab renders the saved status instead of the hard-coded "off by default" note',
	$failures
);

ys_webp_ui_assert(
	str_contains($status, 'data-ys-webp-goto="%5$s"')
		&& str_contains($status, "'tab'   => 'webp'")
		&& str_contains($status, "'tab'   => 'resize'")
		&& str_contains($template, 'data-tab="webp"')
		&& str_contains($template, 'data-tab="resize"'),
	'Status links point at tabs that exist in the template',
	$failures
);

ys_webp_ui_assert(
	str_contains($js, "'[data-ys-webp-goto]'")
		&& str_contains($js, "\$tab.trigger( 'click' )")
		&& str_contains($js, 'refreshStatus( response.data && response.data.status_html )')
		&& str_contains($js, "\$box.html( \$fresh.html() )"),
	'JS switches tabs from status links and refreshes the status after saving',
	$failures
);

ys_webp_ui_assert(
	str_contains($ajax, "'status_html' => YSWebpToolsStatus::render( YSSettingKeys::all() )"),
	'Save response carries the re-rendered status',
	$failures
);

ys_webp_ui_assert(
	(bool) preg_match('/\.ys-webp-status\s*\{/', $css)
		&& (bool) preg_match('/\.ys-webp-status-item\.is-on \.ys-webp-status-dot\s*\{[^}]*--ys-adm-success/s', $css)
		&& (bool) preg_match('/\.ys-webp-status-item\.is-idle \.ys-webp-status-dot\s*\{[^}]*--ys-adm-warning/s', $css)
		&& (bool) preg_match('/\.ys-webp-status-item\s*\{[^}]*flex-wrap:\s*wrap/s', $css),
	'Status block is styled (on/idle colours, wraps on narrow screens)',
	$failures
);

exit($failures > 0 ? 1 : 0);
