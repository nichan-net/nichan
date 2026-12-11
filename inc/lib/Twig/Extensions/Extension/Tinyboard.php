<?php

class Twig_Extensions_Extension_Tinyboard extends Twig_Extension
{
	/**
	* Returns a list of filters to add to the existing list.
	*
	* @return array An array of filters
	*/
	public function getFilters()
	{
		return array(
			new Twig_SimpleFilter('filesize', 'format_bytes'),
			new Twig_SimpleFilter('truncate', 'twig_truncate_filter'),
			new Twig_SimpleFilter('truncate_body', 'truncate'),
			new Twig_SimpleFilter('nichan_plain', 'nichan_plain_text'),
			new Twig_SimpleFilter('truncate_filename', 'twig_filename_truncate_filter'),
			new Twig_SimpleFilter('extension', 'twig_extension_filter'),
			new Twig_SimpleFilter('sprintf', 'sprintf'),
			new Twig_SimpleFilter('capcode', 'capcode'),
			new Twig_SimpleFilter('remove_modifiers', 'remove_modifiers'),
			new Twig_SimpleFilter('hasPermission', 'twig_hasPermission_filter'),
			new Twig_SimpleFilter('date', 'twig_date_filter'),
			new Twig_SimpleFilter('ldate', 'twig_ldate_filter'),
			new Twig_SimpleFilter('poster_id', 'poster_id'),
			new Twig_SimpleFilter('remove_whitespace', 'twig_remove_whitespace_filter'),
			new Twig_SimpleFilter('count', 'count'),
			new Twig_SimpleFilter('ago', 'ago'),
			new Twig_SimpleFilter('until', 'until'),
			new Twig_SimpleFilter('push', 'twig_push_filter'),
			new Twig_SimpleFilter('bidi_cleanup', 'bidi_cleanup'),
			new Twig_SimpleFilter('addslashes', 'addslashes'),
		);
	}
	
	/**
	* Returns a list of functions to add to the existing list.
	*
	* @return array An array of filters
	*/
	public function getFunctions()
	{
		return array(
			new Twig_SimpleFunction('time', 'time'),
			new Twig_SimpleFunction('floor', 'floor'),
			new Twig_SimpleFunction('timezone', 'twig_timezone_function'),
			new Twig_SimpleFunction('hiddenInputs', 'hiddenInputs'),
			new Twig_SimpleFunction('hiddenInputsHash', 'hiddenInputsHash'),
			new Twig_SimpleFunction('ratio', 'twig_ratio_function'),
			new Twig_SimpleFunction('secure_link_confirm', 'twig_secure_link_confirm'),
			new Twig_SimpleFunction('secure_link', 'twig_secure_link'),
			new Twig_SimpleFunction('link_for', 'link_for'),
			new Twig_SimpleFunction('nichan_nav_boards', 'nichan_boards_for'),
			new Twig_SimpleFunction('nichan_cached_board_stats', 'nichan_cached_board_stats'),
			new Twig_SimpleFunction('nichan_trip_html', 'nichan_trip_html'),
			new Twig_SimpleFunction('nichan_default_capcode', 'nichan_default_capcode'),
			new Twig_SimpleFunction('nichan_language', 'nichan_language'),
			new Twig_SimpleFunction('nichan_t', 'nichan_template_message', array('needs_context' => true)),
			new Twig_SimpleFunction('nichan_file_count', 'nichan_file_count'),
			new Twig_SimpleFunction('nichan_asset', 'nichan_asset'),
			new Twig_SimpleFunction('nichan_bundle', 'nichan_bundle'),
			new Twig_SimpleFunction('nichan_stickers', 'nichan_stickers'),
			new Twig_SimpleFunction('nichan_is_sticker', 'nichan_is_sticker'),
			new Twig_SimpleFunction('nichan_media_url', 'nichan_media_url'),
			new Twig_SimpleFunction('nichan_file_icon', 'nichan_file_icon'),
			new Twig_SimpleFunction('nichan_upload_icon_urls', 'nichan_upload_icon_urls'),
			new Twig_SimpleFunction('nichan_deleted_file_image', 'nichan_deleted_file_image'),
			new Twig_SimpleFunction('nichan_fate_text', 'nichan_fate_text'),
			new Twig_SimpleFunction('nichan_mod_board_status', 'nichan_mod_board_status'),
			new Twig_SimpleFunction('nichan_footer', 'nichan_footer', array('is_safe' => array('html'))),
			new Twig_SimpleFunction('nichan_archived', 'nichan_archived'),
			new Twig_SimpleFunction('nichan_bump_remaining', 'nichan_bump_remaining'),
			new Twig_SimpleFunction('nichan_continuation', 'nichan_continuation'),
			new Twig_SimpleFunction('nichan_continuation_of', 'nichan_continuation_of'),
			new Twig_SimpleFunction('nichan_board_bot_threads_only', 'nichan_board_bot_threads_only'),
			new Twig_SimpleFunction('nichan_board_archive_enabled', 'nichan_board_archive_enabled'),
			new Twig_SimpleFunction('nichan_dead_origin', 'nichan_dead_origin')
		);
	}
	
	/**
	* Returns the name of the extension.
	*
	* @return string The extension name
	*/
	public function getName()
	{
		return 'tinyboard';
	}
}

function twig_timezone_function() {
	return 'Z';
}

function twig_push_filter($array, $value) {
	array_push($array, $value);
	return $array;
}

function twig_remove_whitespace_filter($data) {
	return preg_replace('/[\t\r\n]/', '', $data);
}

// PHP date() formats ("d.m.Y H:i") in the site's time zone; the old "date" filter takes strftime formats in GMT
function twig_ldate_filter($time, $format) {
	return date($format, (int)$time);
}

function twig_date_filter($date, $format) {
	return gmstrftime($format, $date);
}

function twig_hasPermission_filter($mod, $permission, $board = null) {
	// board index pages in mod.php pass mod = true instead of the moderator (see nichan_resolve_mod())
	return hasPermission($permission, $board, nichan_resolve_mod($mod));
}

function twig_extension_filter($value, $case_insensitive = true) {
	$ext = mb_substr($value, mb_strrpos($value, '.') + 1);
	if($case_insensitive)
		$ext = mb_strtolower($ext);		
	return $ext;
}

function twig_sprintf_filter( $value, $var) {
	return sprintf($value, $var);
}

function twig_truncate_filter($value, $length = 30, $preserve = false, $separator = '…') {
	if (mb_strlen($value) > $length) {
		if ($preserve) {
			if (false !== ($breakpoint = mb_strpos($value, ' ', $length))) {
				$length = $breakpoint;
			}
		}
		return mb_substr($value, 0, $length) . $separator;
	}
	return $value;
}

function twig_filename_truncate_filter($value, $length = 30, $separator = '…') {
	if (mb_strlen($value) > $length) {
		$value = strrev($value);
		$array = array_reverse(explode(".", $value, 2));
		$array = array_map("strrev", $array);
		
		$filename = &$array[0];
		$extension = isset($array[1]) ? $array[1] : false;

		$filename = mb_substr($filename, 0, $length - ($extension ? mb_strlen($extension) + 1 : 0)) . $separator;

		return implode(".", $array);
	}
	return $value;
}

function twig_ratio_function($w, $h) {
	return fraction($w, $h, ':');
}
function twig_secure_link_confirm($text, $title, $confirm_message, $href) {
	global $config;

	return '<a onclick="if (event.which==2) return true;if (confirm(\'' . htmlentities(addslashes($confirm_message)) . '\')) document.location=\'?/' . htmlspecialchars(addslashes($href . '/' . make_secure_link_token($href))) . '\';return false;" title="' . htmlentities($title) . '" href="?/' . $href . '">' . $text . '</a>';
}
function twig_secure_link($href) {
	return $href . '/' . make_secure_link_token($href);
}
