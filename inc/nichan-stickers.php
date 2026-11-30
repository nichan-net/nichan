<?php
defined('TINYBOARD') or exit;

// Bump when replacing sticker artwork so cached posts and pickers request the updated pack.
const NICHAN_STICKER_REVISION = 2;

// The picker and the posting endpoint share this list. Only the filename is posted.
function nichan_stickers() {
	static $stickers = [
		'sticker-01-unimpressed.webp' => 'Не вражає',
		'sticker-02-curious.webp' => 'Цікавість',
		'sticker-03-furious.webp' => 'Лють',
		'sticker-04-shy.webp' => 'Сором’язливість',
		'sticker-05-awkward.webp' => 'Ніяковість',
		'sticker-06-at-computer.webp' => 'За комп’ютером',
		'sticker-07-facepalm.webp' => 'Рука до обличчя',
		'sticker-08-coffee.webp' => 'Кава',
		'sticker-09-dialogue-pointing.webp' => 'Показує пальцем',
		'sticker-10-blank-stare.webp' => 'Порожній погляд',
		'sticker-11-leaning-back.webp' => 'Відкинувся назад',
		'sticker-12-cheek-in-hand.webp' => 'Підперла щоку',
		'sticker-13-little-smirk.webp' => 'Усмішка',
		'sticker-14-side-glance.webp' => 'Погляд убік',
		'sticker-15-suspicious-squint.webp' => 'Підозра',
		'sticker-16-bewildered-toast.webp' => 'Розгублений тост',
		'sticker-17-peering-at-pages.webp' => 'За читанням',
		'sticker-18-thumbs-up.webp' => 'Палець угору',
		'sticker-19-cigarette.webp' => 'Із цигаркою',
		'sticker-20-squatting.webp' => 'Навпочіпки',
		'sticker-21-over-the-glasses.webp' => 'Погляд поверх окулярів',
		'sticker-22-leaning-back.webp' => 'Відхилилася назад',
		'sticker-23-keyboard-fury.webp' => 'Лють за клавіатурою',
		'sticker-24-monocle-and-bottle.webp' => 'Монокль і пляшка',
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
