<?php
// Build the cacheable browser catalogs from the same source as PHP and Twig.
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__) . '/inc/nichan-locale.php';
$root = dirname(__DIR__);
$out = $root . '/js/locale';
if (!is_dir($out) && !mkdir($out, 0755, true)) exit(1);
foreach (glob($root . '/inc/locale/*/LC_MESSAGES/nichan.json') as $source) {
	$lang = basename(dirname($source, 2));
	if (nichan_locale_code($lang) !== $lang) throw new RuntimeException("Invalid locale directory: $lang");
	$data = nichan_catalog($lang)['browser'];
	$js = '// Generated from inc/locale. Run php tools/build-nichan-locales.php to update.' . "\n"
		. 'window.nichanI18n = ' . json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ";\n";
	$file = $out . '/' . $lang . '.js';
	if (is_file($file) && file_get_contents($file) === $js) continue;
	$tmp = tempnam($out, 'locale-');
	if (!$tmp || file_put_contents($tmp, $js) !== strlen($js) || !chmod($tmp, 0644) || !rename($tmp, $file))
		throw new RuntimeException("Could not write $file");
}
