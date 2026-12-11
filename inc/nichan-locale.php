<?php

// Catalogs are installed by placing nichan.json alongside the Vichan translation files.
function nichan_locale_code($locale) {
	static $installed = array();
	if (!is_string($locale) || !preg_match('/^([a-z]{2,3})(?:[-_]([a-z]{2}))?(?:\.[a-z0-9-]+)?$/iD', $locale, $parts))
		return 'en';
	$base = strtolower($parts[1]);
	$code = empty($parts[2]) ? $base : $base . '_' . strtoupper($parts[2]);
	if (!isset($installed[$code])) {
		$installed[$code] = 'en';
		foreach (array_unique(array($code, $base)) as $candidate) {
			if (is_file(__DIR__ . '/locale/' . $candidate . '/LC_MESSAGES/nichan.json')) {
				$installed[$code] = $candidate;
				break;
			}
		}
	}
	return $installed[$code];
}

function nichan_language($locale = null) {
	global $config;
	if (is_bool($locale)) return $locale ? 'en' : 'uk'; // legacy callers used an English flag
	return nichan_locale_code($locale ?? ($config['locale'] ?? 'uk'));
}

function nichan_merge_catalog($base, $translation) {
	foreach ($translation as $key => $value) {
		// Ordered choices and plural forms must come from one language.
		if (is_array($value) && isset($base[$key]) && is_array($base[$key])
			&& !isset($base[$key]['other']) && !isset($base[$key][0])) {
			$base[$key] = nichan_merge_catalog($base[$key], $value);
		} else {
			$base[$key] = $value;
		}
	}
	return $base;
}

function nichan_catalog($locale = null) {
	static $catalogs = array();
	$lang = nichan_language($locale);
	if (!isset($catalogs[$lang])) {
		$path = __DIR__ . '/locale/' . $lang . '/LC_MESSAGES/nichan.json';
		$data = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
		$catalogs[$lang] = $lang === 'en' ? $data : nichan_merge_catalog(nichan_catalog('en'), $data);
	}
	return $catalogs[$lang];
}

function nichan_t($message, $locale = null) {
	return nichan_catalog($locale)['messages'][$message] ?? $message;
}

function nichan_template_message($context, $message, $locale = null) {
	return nichan_t($message, $locale ?? ($context['config']['locale'] ?? null));
}

// Most hosts have intl. Keep existing Ukrainian inflection on minimal installations as well.
function nichan_plural_category($n, $locale) {
	$lang = nichan_language($locale);
	if (class_exists('MessageFormatter')) {
		static $rules = array();
		if (!isset($rules[$lang]))
			$rules[$lang] = new MessageFormatter($lang, '{0, plural, zero {zero} one {one} two {two} few {few} many {many} other {other}}');
		return $rules[$lang]->format(array($n));
	}
	if ($lang === 'uk') {
		if ($n % 10 === 1 && $n % 100 !== 11) return 'one';
		return $n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? 'few' : 'many';
	}
	return $n === 1 ? 'one' : 'other';
}

function nichan_file_count($count, $locale) {
	$count = (int)$count;
	$forms = nichan_catalog($locale)['fileCount'];
	return sprintf($forms[nichan_plural_category($count, $locale)] ?? $forms['other'], $count);
}
