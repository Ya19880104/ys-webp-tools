<?php
/**
 * 版本與發布說明契約：外掛標頭、版本常數、CHANGELOG 最上面一版、README 一致；
 * README 與 CHANGELOG 不能有角括號（Hub 用 wp_kses_post 存更新說明，會被濾掉）。
 *
 * 執行：php tests/version-contract.php
 *
 * @package YangSheep\WebpTools\Tests
 */

declare(strict_types=1);

$root      = dirname(__DIR__);
// Windows 上 core.autocrlf 取出的檔案是 CRLF，先統一成 LF 再比對
$main      = str_replace("\r\n", "\n", file_get_contents($root . '/ys-webp-tools.php'));
$changelog = str_replace("\r\n", "\n", file_get_contents($root . '/CHANGELOG.md'));
$readme    = str_replace("\r\n", "\n", file_get_contents($root . '/README.md'));
$failures  = 0;

function ys_webp_version_assert(bool $condition, string $message, int &$failures): void
{
	if (!$condition) {
		++$failures;
		fwrite(STDERR, "FAIL: {$message}\n");
		return;
	}

	echo "PASS: {$message}\n";
}

preg_match('/^\s*\*\s*Version:\s*(\S+)\s*$/m', $main, $header);
preg_match("/define\(\s*'YS_WEBP_TOOLS_VERSION',\s*'([^']+)'\s*\);/", $main, $constant);
preg_match('/^## \[([^\]]+)\] - (\d{4}-\d{2}-\d{2})$/m', $changelog, $latest);

$version = $header[1] ?? '';

ys_webp_version_assert('' !== $version, "plugin header has a Version ({$version})", $failures);
ys_webp_version_assert(($constant[1] ?? null) === $version, 'YS_WEBP_TOOLS_VERSION matches the header', $failures);
ys_webp_version_assert(($latest[1] ?? null) === $version, 'CHANGELOG top entry matches the header', $failures);
ys_webp_version_assert(str_contains($readme, '目前版本：**' . $version . '**'), 'README states the current version', $failures);

foreach (['CHANGELOG.md' => $changelog, 'README.md' => $readme] as $name => $text) {
	ys_webp_version_assert(
		!str_contains($text, '<') && !str_contains($text, '>'),
		"{$name} has no angle brackets (Hub stores notes through wp_kses_post)",
		$failures
	);
}

exit($failures > 0 ? 1 : 0);
