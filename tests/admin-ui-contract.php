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

exit($failures > 0 ? 1 : 0);
