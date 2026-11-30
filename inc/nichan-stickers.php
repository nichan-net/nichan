<?php
defined('TINYBOARD') or exit;

// Bump when replacing sticker artwork so cached posts and pickers request the updated pack.
const NICHAN_STICKER_REVISION = 4;

// The picker and the posting endpoint share this list. Only the filename is posted.
function nichan_stickers() {
	static $stickers = [
		'sticker-01-owari-no-seraph.webp' => 'Owari no Seraph',
		'sticker-02-youmu-konpaku.webp' => 'Youmu Konpaku',
		'sticker-03-cirno.webp' => 'Cirno',
		'sticker-04-sen-to-man.webp' => 'Sen to Man',
		'sticker-05-chitose.webp' => 'Chitose',
		'sticker-06-reaction.webp' => 'Реакція',
		'sticker-07-suiseiseki.webp' => 'Suiseiseki',
		'sticker-08-fry.webp' => 'Fry',
		'sticker-09-captain.webp' => 'Captain',
		'sticker-10-blank-stare.webp' => 'Порожній погляд',
		'sticker-11-haruhi.webp' => 'Haruhi Suzumiya',
		'sticker-12-haruhi-sad.webp' => 'Сумна Харухі',
		'sticker-13-ariel.webp' => 'Ariel',
		'sticker-14-foreman.webp' => 'Foreman',
		'sticker-15-sus-fry.webp' => 'Sus Fry',
		'sticker-16-gentelman-fry.webp' => 'Gentleman Fry',
		'sticker-17-wtf-reading.webp' => 'WTF am I reading',
		'sticker-18-thumbs-up.webp' => 'Палець угору',
		'sticker-19-cigarette.webp' => 'Із цигаркою',
		'sticker-20-hopota.webp' => 'гопота',
		'sticker-21-no-country.webp' => 'No Country for Old Men',
		'sticker-22-leaning-back.webp' => 'Відхилилася назад',
		'sticker-23-keyboard-fury.webp' => 'Лють за клавіатурою',
		'sticker-24-elite.webp' => 'Еліта',
		'sticker-25-kimoi-girls.webp' => 'Kimoi Girls',
		'sticker-26-risitas.webp' => 'El Risitas',
		'sticker-27-yuri-yuri.webp' => 'Yuri-Yuri',
		'sticker-28-k-on-yui.webp' => 'Yui',
		'sticker-29-higurashi.webp' => 'Rena',
		'sticker-30-k-on-mio.webp' => 'Mio',
	];
	return $stickers;
}

function nichan_is_sticker($filename) {
	return is_string($filename) && isset(nichan_stickers()[$filename]);
}

function nichan_media_url($directory, $filename) {
	global $config;
	if (nichan_is_sticker($filename))
		return $config['root'] . 'static/stickers/' . $filename . '?v=' . NICHAN_STICKER_REVISION;
	return $directory . $filename;
}

function nichan_sticker_thumb($width, $height, $op) {
	global $config;
	$scale = min(1, min(144, $config[$op ? 'thumb_op_width' : 'thumb_width']) / $width,
		min(144, $config[$op ? 'thumb_op_height' : 'thumb_height']) / $height);
	return [max(1, (int)round($width * $scale)), max(1, (int)round($height * $scale))];
}

function nichan_sticker_attachment($name, $op, $spoiler) {
	global $config;
	if (!nichan_is_sticker($name)) error($config['error']['invalidimg']);
	$path = 'static/stickers/' . $name;
	$size = @getimagesize($path);
	if (!$size) error($config['error']['invalidimg']);
	list($width, $height) = $size;
	list($tw, $th) = $spoiler ? getimagesize($config['spoiler_image']) : nichan_sticker_thumb($width, $height, $op);
	return ['file' => $name, 'thumb' => $spoiler ? 'spoiler' : $name, 'tmp_name' => $path,
		'name' => $name, 'filename' => $name, 'extension' => 'webp', 'size' => filesize($path),
		'width' => $width, 'height' => $height, 'thumbwidth' => $tw, 'thumbheight' => $th];
}
