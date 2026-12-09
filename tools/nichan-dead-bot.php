#!/usr/bin/php
<?php
/*
 * nichan-dead-bot.php - Dead Internet (/dead/) imageboard bot (4chan & 8kun.top).
 *
 * Fetches today's popular threads from selected 4chan and/or 8kun.top boards, translates them into
 * Ukrainian, downloads the OP attachment, and posts them to /dead/. Also prunes stale 0-reply threads.
 *
 * Usage:
 *   php tools/nichan-dead-bot.php --setup --count=3
 *   php tools/nichan-dead-bot.php --boards=g,v,tv,int,sci,his --count=1
 *   php tools/nichan-dead-bot.php --8kun-boards=random,pol,tech,v --count=1
 *   php tools/nichan-dead-bot.php --prune-only
 *   php tools/nichan-dead-bot.php --dry-run --verbose
 */

require dirname(__FILE__) . '/inc/cli.php';
require_once 'inc/image.php';

$opts = getopt('', array(
	'setup',
	'board:',
	'boards:',
	'8kun-boards:',
	'count:',
	'min-age:',
	'max-age:',
	'min-replies:',
	'stale-days:',
	'no-prune',
	'prune-only',
	'dry-run',
	'verbose',
));

$destBoard   = isset($opts['board']) && $opts['board'] !== '' ? $opts['board'] : NICHAN_DEAD_BOARD;
$count       = isset($opts['count']) ? max(0, (int)$opts['count']) : 1;
$minAge      = isset($opts['min-age']) ? max(0, (int)$opts['min-age']) : 1800;
$maxAge      = isset($opts['max-age']) ? max(3600, (int)$opts['max-age']) : 86400;
$minRepliesOpt = isset($opts['min-replies']) ? max(1, (int)$opts['min-replies']) : null;
$staleDays   = isset($opts['stale-days']) ? max(1, (int)$opts['stale-days']) : null;
$noPrune     = array_key_exists('no-prune', $opts);
$pruneOnly   = array_key_exists('prune-only', $opts);
$dryRun      = array_key_exists('dry-run', $opts);
$verbose     = array_key_exists('verbose', $opts) || $dryRun;

$log = function ($msg) use ($verbose) {
	if ($verbose)
		echo '[' . date('H:i:s') . '] ' . $msg . "\n";
};

if (!preg_match('/^(?:' . $config['board_regex'] . ')$/uD', $destBoard) || $destBoard === nichan_dead_defaults()['target']) {
	fwrite(STDERR, "Invalid bot board.\n");
	exit(1);
}
if ($dryRun && array_key_exists('setup', $opts)) {
	fwrite(STDERR, "--setup changes the board and cannot be used with --dry-run.\n");
	exit(1);
}
$importLock = fopen('tmp/locks/dead-import.lock', 'c');
if (!$importLock) throw new RuntimeException('Cannot open the import lock.');
if (!flock($importLock, LOCK_EX | LOCK_NB)) exit("Import already running.\n");
// Make sure schema v26 (nichan_dead_imports) is in place.
nichan_schema_check();

if (array_key_exists('setup', $opts)) {
	$created = nichan_dead_ensure_board($destBoard);
	echo ($created ? "Created" : "Verified") . " board /{$destBoard}/ («Мертвий Інтернет»).\n";
}

$deadSettings = nichan_dead_settings($destBoard);
$sources = array();
$cli4chan = array_key_exists('boards', $opts);
$cli8kun  = array_key_exists('8kun-boards', $opts);

if ($cli4chan || $cli8kun) {
	if ($cli4chan && trim((string)$opts['boards']) !== '') {
		foreach (preg_split('/[\s,;]+/', strtolower((string)$opts['boards']), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
			$site = '4chan';
			$b = trim($entry, '/');
			if (strpos($b, '8kun:') === 0) {
				$site = '8kun';
				$b = trim(substr($b, 5), '/');
			} elseif (strpos($b, '4chan:') === 0) {
				$b = trim(substr($b, 6), '/');
			}
			foreach (nichan_dead_parse_boards($b) as $boardName)
				$sources[nichan_dead_source_key($site, $boardName)] = array('site' => $site, 'board' => $boardName);
		}
	}
	if ($cli8kun && trim((string)$opts['8kun-boards']) !== '') {
		foreach (nichan_dead_parse_boards($opts['8kun-boards']) as $b)
			$sources[nichan_dead_source_key('8kun', $b)] = array('site' => '8kun', 'board' => $b);
	}
} else {
	foreach (nichan_dead_parse_boards($deadSettings['src_boards']) as $b)
		$sources[] = array('site' => '4chan', 'board' => $b);
	foreach (nichan_dead_parse_boards($deadSettings['src_8kun_boards']) as $b)
		$sources[] = array('site' => '8kun', 'board' => $b);
}
$bannedWords = nichan_dead_parse_banned_words($deadSettings['banned_words']);
$excludeLinks = !empty($deadSettings['exclude_links']);
$excludeNumbered = !empty($deadSettings['exclude_numbered']);
$excludeGenerals = !empty($deadSettings['exclude_generals']);
if ($staleDays === null)
	$staleDays = (int)$deadSettings['stale_days'];

if (!$deadSettings['enabled'] || !nichan_board_bot_threads_only($destBoard)) {
	echo "Board /{$destBoard}/ is disabled in mod.php?/nichan-dead; skipping import.\n";
	exit(0);
}

if (!openBoard($destBoard)) {
	fwrite(STDERR, "Board /{$destBoard}/ does not exist. Run with --setup first.\n");
	exit(1);
}

// 1. Prune stale 0-reply threads unless --no-prune or --dry-run.
if (!$noPrune && !$dryRun) {
	$pruned = nichan_dead_prune_stale($destBoard, $staleDays);
	if ($pruned) {
		echo "Pruned " . count($pruned) . " stale 0-reply thread(s) on /{$destBoard}/: #" . implode(', #', $pruned) . "\n";
	} else {
		$log("No stale 0-reply threads to prune on /{$destBoard}/.");
	}
}

if ($pruneOnly || $count === 0) {
	exit(0);
}

/* --------------------------------------------------------------- HTTP helpers */

$last4chanRequest = 0.0;

function dead_bot_http_get($url, $is4chan = true, $maxBytes = 15728640) {
	global $last4chanRequest;
	if ($is4chan && $last4chanRequest > 0) {
		$wait = 1.1 - (microtime(true) - $last4chanRequest);
		if ($wait > 0)
			usleep((int)($wait * 1000000));
	}
	$body = '';
	$tooLarge = false;
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body, &$tooLarge, $maxBytes) {
			if (strlen($body) + strlen($chunk) > $maxBytes) {
				$tooLarge = true;
				return 0;
			}
			$body .= $chunk;
			return strlen($chunk);
		},
		CURLOPT_CONNECTTIMEOUT => 8,
		CURLOPT_TIMEOUT => 25,
		CURLOPT_USERAGENT => 'nichan-dead-bot/1.0',
		CURLOPT_HTTPHEADER => array('Accept: */*'),
	));
	$ok = curl_exec($ch);
	$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$err = curl_error($ch);
	curl_close($ch);
	if ($is4chan)
		$last4chanRequest = microtime(true);
	if ($tooLarge) return array('ok'=>false, 'status'=>413, 'error'=>'response too large');
	if (!$ok || $status !== 200) {
		return array('ok' => false, 'status' => $status, 'error' => $err ?: ('HTTP ' . $status));
	}
	if ($maxBytes > 0 && strlen($body) > $maxBytes) {
		return array('ok' => false, 'status' => 413, 'error' => 'response too large');
	}
	return array('ok' => true, 'body' => $body);
}

/* ----------------------------------------------------------- HTML formatting */

function dead_bot_4chan_html_to_markup($html) {
	$s = (string)$html;
	$s = str_replace('<wbr>', '', $s);
	// 8kun (OpenIB) encodes lines as <p class="body-line ..."> and blank lines as <p class="body-line empty "></p>.
	$s = preg_replace('~<p\b[^>]*class="[^"]*\bempty\b[^"]*"[^>]*>\s*</p>~is', "\n", $s);
	$s = preg_replace('~</p>~i', "\n", $s);
	$s = preg_replace('~<br\s*/?>~i', "\n", $s);
	$s = preg_replace('~<s\b[^>]*>(.*?)</s>~is', '[spoiler]$1[/spoiler]', $s);
	$s = preg_replace('~<span\b[^>]*class="[^"]*\bspoiler\b[^"]*"[^>]*>(.*?)</span>~is', '[spoiler]$1[/spoiler]', $s);
	$s = preg_replace('~<pre\b[^>]*>(.*?)</pre>~is', "\n[code]$1[/code]\n", $s);
	// Drop internal quote links (4chan class="quotelink", 8kun onclick="highlightReply...").
	$s = preg_replace('~<a\b[^>]*(?:class="quotelink"|onclick="highlightReply)[^>]*>.*?</a>~is', '', $s);
	$s = strip_tags($s);
	$s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	$s = str_replace("\r", '', $s);
	$s = preg_replace("~[ \t]+\n~u", "\n", $s);
	$s = preg_replace("~\n{3,}~", "\n\n", $s);
	return trim($s);
}

/* --------------------------------------------------------------- translation */

function dead_bot_translate_google($text, $to = 'uk') {
	$text = (string)$text;
	if (trim($text) === '')
		return $text;
	// Split long texts into ~1800-char chunks on newline boundaries so GET URL stays well within limits.
	$chunks = array();
	$cur = '';
	foreach (explode("\n", $text) as $line) {
		if ($cur !== '' && mb_strlen($cur) + mb_strlen($line) + 1 > 1600) {
			$chunks[] = $cur;
			$cur = $line;
		} else {
			$cur = $cur === '' ? $line : ($cur . "\n" . $line);
		}
	}
	if ($cur !== '')
		$chunks[] = $cur;

	$out = array();
	foreach ($chunks as $chunk) {
		$url = 'https://translate.googleapis.com/translate_a/single?client=gtx&sl=auto&tl=' . rawurlencode($to) . '&dt=t&q=' . rawurlencode($chunk);
		$res = dead_bot_http_get($url, false, 524288);
		if (!$res['ok'])
			return null;
		$json = json_decode($res['body'], true);
		if (!is_array($json) || !isset($json[0]) || !is_array($json[0]))
			return null;
		$piece = '';
		foreach ($json[0] as $seg) {
			if (isset($seg[0]) && is_string($seg[0]))
				$piece .= $seg[0];
		}
		$out[] = $piece;
	}
	return implode("\n", $out);
}

function dead_bot_translate_mymemory($text, $to = 'uk') {
	$text = (string)$text;
	if (trim($text) === '')
		return $text;
	// MyMemory documented GET query limit is 500 bytes; keep chunks <= 420 bytes.
	$chunks = array();
	$cur = '';
	foreach (explode("\n", $text) as $line) {
		if (strlen($line) > 420) {
			if ($cur !== '') {
				$chunks[] = $cur;
				$cur = '';
			}
			// Split long paragraph on sentence boundaries, then words.
			$parts = preg_split('~(?<=[.!?])\s+~u', $line);
			$buf = '';
			foreach ($parts as $p) {
				if (strlen($p) > 420) {
					if ($buf !== '') { $chunks[] = $buf; $buf = ''; }
					foreach (preg_split('~\s+~u', $p) as $w) {
						if ($buf !== '' && strlen($buf) + strlen($w) + 1 > 420) {
							$chunks[] = $buf;
							$buf = $w;
						} else {
							$buf = $buf === '' ? $w : ($buf . ' ' . $w);
						}
					}
				} elseif ($buf !== '' && strlen($buf) + strlen($p) + 1 > 420) {
					$chunks[] = $buf;
					$buf = $p;
				} else {
					$buf = $buf === '' ? $p : ($buf . ' ' . $p);
				}
			}
			if ($buf !== '')
				$chunks[] = $buf;
		} elseif ($cur !== '' && strlen($cur) + strlen($line) + 1 > 420) {
			$chunks[] = $cur;
			$cur = $line;
		} else {
			$cur = $cur === '' ? $line : ($cur . "\n" . $line);
		}
	}
	if ($cur !== '')
		$chunks[] = $cur;

	$out = array();
	foreach ($chunks as $chunk) {
		$url = 'https://api.mymemory.translated.net/get?langpair=' . rawurlencode('en|' . $to) . '&q=' . rawurlencode($chunk);
		$res = dead_bot_http_get($url, false, 524288);
		if (!$res['ok'])
			return null;
		$json = json_decode($res['body'], true);
		if (!is_array($json) || (int)($json['responseStatus'] ?? 0) !== 200 || !isset($json['responseData']['translatedText']))
			return null;
		$out[] = html_entity_decode((string)$json['responseData']['translatedText'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
	return implode("\n", $out);
}

function dead_bot_translate_text($text, $to = 'uk') {
	$text = trim((string)$text);
	if ($text === '')
		return '';

	// Preserve >greentext prefixes and newlines using nichan's own layout splitter.
	$segments = array();
	$layout = nichan_translate_layout($text, $segments);
	if (!$segments)
		return $text;

	$translated = null;

	// 1. Prefer Azure Translator when configured in mod.php.
	$chars = mb_strlen(implode('', $segments));
	$budget = nichan_translate_budgets();
	if (nichan_translate_ready() && nichan_translate_month_used() + $chars <= $budget['month']
			&& nichan_translate_used(null, 86400) + $chars <= $budget['day']) {
		$az = nichan_translate_azure($segments, $to);
		if (isset($az['texts']) && count($az['texts']) === count($segments)) {
			nichan_translate_count('dead-bot', $chars);
			$translated = $az['texts'];
		}
	}

	// 2. Fallback to MyMemory public API (no key required, great for simulation/PoC).
	if ($translated === null) {
		$mm = array();
		$mmOk = true;
		foreach ($segments as $seg) {
			$one = dead_bot_translate_mymemory($seg, $to);
			if ($one === null) {
				$mmOk = false;
				break;
			}
			$mm[] = $one;
		}
		if ($mmOk)
			$translated = $mm;
	}

	// 3. Final fallback to Google Translate public endpoint.
	if ($translated === null) {
		$translated = array();
		$sep = "\n<<<NICHAN_SEG_BREAK>>>\n";
		$joined = implode($sep, $segments);
		$g = dead_bot_translate_google($joined, $to);
		if ($g !== null) {
			$parts = preg_split('~\s*<<<\s*NICHAN_SEG_BREAK\s*>>>\s*~u', $g);
			if (count($parts) === count($segments)) {
				$translated = $parts;
			} else {
				foreach ($segments as $seg) {
					$one = dead_bot_translate_google($seg, $to);
					$translated[] = $one !== null ? $one : $seg;
				}
			}
		} else {
			return null;
		}
	}

	$rebuilt = '';
	foreach ($layout as $part) {
		$rebuilt .= is_int($part) ? (isset($translated[$part]) ? $translated[$part] : $segments[$part]) : $part;
	}
	return trim($rebuilt);
}

/* ----------------------------------------------------------- candidate scan */

function dead_bot_already_imported($srcBoard, $srcThread) {
	$q = prepare('SELECT 1 FROM ``nichan_dead_imports`` WHERE `src_board` = :b AND `src_thread` = :t LIMIT 1');
	$q->bindValue(':b', $srcBoard);
	$q->bindValue(':t', (int)$srcThread, PDO::PARAM_INT);
	$q->execute() or error(db_error($q));
	return (bool)$q->fetchColumn();
}

function dead_bot_media_urls(array $cand) {
	$b = $cand['board'];
	$file = $cand['tim'] . '.' . $cand['raw_ext'];
	if ($cand['site'] === '8kun') {
		if (isset($cand['fpath']) && (int)$cand['fpath'] === 0) {
			return array(
				'https://nerv.8kun.top/' . rawurlencode($b) . '/src/' . rawurlencode($file),
				'https://8kun.top/' . rawurlencode($b) . '/src/' . rawurlencode($file),
			);
		}
		return array(
			'https://nerv.8kun.top/file_store/' . rawurlencode($file),
			'https://8kun.top/' . rawurlencode($b) . '/src/' . rawurlencode($file),
		);
	}
	return array('https://i.4cdn.org/' . rawurlencode($b) . '/' . rawurlencode($file));
}

$now = time();
$allowedExts = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'webm', 'mp4');
$candidates = array();

foreach ($sources as $src) {
	$site = $src['site'];
	$b = $src['board'];
	if (!preg_match('/^[a-z0-9_-]{1,24}$/i', $b))
		continue;
	$srcKey = nichan_dead_source_key($site, $b);
	$url = $site === '8kun'
		? ('https://8kun.top/' . rawurlencode($b) . '/catalog.json')
		: ('https://a.4cdn.org/' . rawurlencode($b) . '/catalog.json');
	$boardMinReplies = $minRepliesOpt !== null ? $minRepliesOpt : ($site === '8kun' ? 1 : 15);
	$log("Fetching {$url}...");
	$res = dead_bot_http_get($url, true, 4194304);
	if (!$res['ok']) {
		fwrite(STDERR, "Warning: failed to fetch {$site} /{$b}/ catalog ({$res['error']})\n");
		continue;
	}
	$pages = json_decode($res['body'], true);
	if (!is_array($pages))
		continue;

	$boardCandidates = array();
	foreach ($pages as $page) {
		if (empty($page['threads']) || !is_array($page['threads']))
			continue;
		foreach ($page['threads'] as $t) {
			if (empty($t['no']) || !empty($t['sticky']) || !empty($t['closed']) || !empty($t['locked']) || !empty($t['filedeleted']))
				continue;
			if (empty($t['tim']) || empty($t['ext']))
				continue;
			$rawExt = strtolower(ltrim((string)$t['ext'], '.'));
			if (!in_array($rawExt, $allowedExts, true))
				continue;
			$ext = $rawExt === 'jpeg' ? 'jpg' : $rawExt;
			$fsize = isset($t['fsize']) ? (int)$t['fsize'] : 0;
			if ($fsize <= 0 || $fsize > $config['max_filesize'])
				continue;

			$created = isset($t['time']) ? (int)$t['time'] : 0;
			$age = $now - $created;
			if ($age < $minAge || $age > $maxAge)
				continue;

			$replies = isset($t['replies']) ? (int)$t['replies'] : 0;
			if ($replies < $boardMinReplies)
				continue;

			$rawSub = isset($t['sub']) ? html_entity_decode(strip_tags((string)$t['sub']), ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
			$rawHtmlCom = isset($t['com']) ? (string)$t['com'] : '';
			$rawCom = $rawHtmlCom !== '' ? dead_bot_4chan_html_to_markup($rawHtmlCom) : '';
			if ($rawSub === '' && mb_strlen($rawCom) < 15)
				continue;
			// Dead Internet admin filters (mod.php?/nichan-dead).
			if ($excludeLinks && (nichan_dead_has_links($rawSub) || nichan_dead_has_links($rawCom, $rawHtmlCom)))
				continue;
			if ($excludeNumbered && nichan_dead_is_numbered_thread($rawSub, $rawCom))
				continue;
			if ($excludeGenerals && nichan_dead_is_general_thread($rawSub, $rawCom))
				continue;
			if ($bannedWords && nichan_dead_text_matches_banned($rawSub . "\n" . $rawCom, $bannedWords) !== null)
				continue;
			// Skip link-dump generals that would trip nichan's max_links / max_newlines limits.
			if (!empty($config['max_links']) && preg_match_all('~https?://~i', $rawCom) > $config['max_links'])
				continue;
			if (!empty($config['max_newlines']) && substr_count($rawCom, "\n") > $config['max_newlines'])
				continue;

			if (dead_bot_already_imported($srcKey, (int)$t['no']))
				continue;

			$images = isset($t['images']) ? (int)$t['images'] : 0;
			$score = $replies + ($images * 0.5);

			$boardCandidates[] = array(
				'site' => $site,
				'board' => $b,
				'src_board' => $srcKey,
				'src_label' => nichan_dead_source_label($srcKey),
				'no' => (int)$t['no'],
				'tim' => (string)$t['tim'],
				'fpath' => isset($t['fpath']) ? (int)$t['fpath'] : 1,
				'raw_ext' => $rawExt,
				'ext' => $ext,
				'filename' => (isset($t['filename']) ? html_entity_decode((string)$t['filename'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : (string)$t['tim']) . '.' . $ext,
				'fsize' => $fsize,
				'sub' => trim($rawSub),
				'com' => $rawCom,
				'replies' => $replies,
				'images' => $images,
				'age' => $age,
				'score' => $score,
			);
		}
	}

	usort($boardCandidates, function ($a, $b) {
		return $b['score'] <=> $a['score'];
	});

	// Keep top few per board so multi-thread runs pull variety across boards.
	$log("  {$site} /{$b}/: " . count($boardCandidates) . " eligible thread(s) from today");
	foreach (array_slice($boardCandidates, 0, max(3, $count)) as $rank => $cand) {
		$cand['board_rank'] = $rank;
		$candidates[] = $cand;
	}
}

if (!$candidates) {
	echo "No eligible threads found today.\n";
	exit(0);
}

// Prefer top-ranked thread from each board first, ordered by popularity score.
usort($candidates, function ($a, $b) {
	if ($a['board_rank'] !== $b['board_rank'])
		return $a['board_rank'] <=> $b['board_rank'];
	return $b['score'] <=> $a['score'];
});

/* -------------------------------------------------------- media + posting */

function dead_bot_prepare_file(array $cand) {
	global $config, $board;

	$res = array('ok' => false, 'error' => 'no media URL');
	foreach (dead_bot_media_urls($cand) as $url) {
		$res = dead_bot_http_get($url, true, $config['max_filesize']);
		if ($res['ok'])
			break;
	}
	if (!$res['ok'])
		return array('error' => 'media download failed: ' . $res['error']);

	$tmp = tempnam(sys_get_temp_dir(), 'deadbot_');
	if (!$tmp || file_put_contents($tmp, $res['body']) === false)
		return array('error' => 'could not write temp file');

	$ext = $cand['ext'] === 'jpeg' ? 'jpg' : $cand['ext'];
	$fileId = time() . random_int(10000000, 99999999);
	$imgFilename = $fileId . '.' . $ext;
	$imgPath = $board['dir'] . $config['dir']['img'] . $imgFilename;
	$sizeBytes = filesize($tmp);
	$hash = md5_file($tmp);
	$types = array('jpg'=>'image/jpeg', 'png'=>'image/png', 'webp'=>'image/webp', 'gif'=>'image/gif', 'mp4'=>'video/mp4', 'webm'=>'video/webm');
	$allowed = array_merge((array)$config['allowed_ext'], (array)$config['allowed_ext_files']);
	if (!in_array($ext, $allowed, true) || (new finfo(FILEINFO_MIME_TYPE))->file($tmp) !== $types[$ext]) {
		unlink($tmp);
		return array('error'=>'unsupported attachment type');
	}

	// Check banned files (MD5 & perceptual dHash) if enabled.
	$isImage = in_array($ext, array('jpg', 'png', 'gif', 'webp'), true);
	$file = array(
		'name' => mb_substr($cand['filename'], 0, 255),
		'filename' => mb_substr($cand['filename'], 0, 255),
		'extension' => $ext,
		'size' => $sizeBytes,
		'hash' => $hash,
		'is_an_image' => $isImage,
		'file_id' => $fileId,
		'file' => $imgFilename,
		'type' => $isImage ? ('image/' . ($ext === 'jpg' ? 'jpeg' : $ext)) : ('video/' . $ext),
	);

	if ($isImage) {
		$imgSize = @getimagesize($tmp);
		if (!$imgSize || empty($imgSize[0]) || empty($imgSize[1])) {
			@unlink($tmp);
			return array('error' => 'invalid image');
		}
		if ($imgSize[0] > $config['max_width'] || $imgSize[1] > $config['max_height']) {
			@unlink($tmp);
			return array('error' => 'image dimensions exceed board limit');
		}
	}
	$ban = nichan_banned_file_match($hash, null);
	if (!$ban && $isImage && nichan_banned_dhashes()) $ban = nichan_banned_file_match($hash, nichan_dhash($tmp));
	if ($ban) {
		unlink($tmp);
		return array('error' => 'file matches banned file list');
	}
	if ($isImage) {
		$image = new Image($tmp, $ext, $imgSize);
		$file['width'] = $image->size->width;
		$file['height'] = $image->size->height;

		$thumbExt = !empty($config['thumb_ext']) ? $config['thumb_ext'] : $ext;
		$thumbFilename = $fileId . '.' . $thumbExt;
		$thumbPath = $board['dir'] . $config['dir']['thumb'] . $thumbFilename;

		$thumb = $image->resize($thumbExt, $config['thumb_op_width'], $config['thumb_op_height']);
		$thumb->to($thumbPath);
		$file['thumb'] = $thumbFilename;
		$file['thumbwidth'] = $thumb->width;
		$file['thumbheight'] = $thumb->height;
		$thumb->_destroy();
		$image->destroy();

		if (!@rename($tmp, $imgPath)) {
			@unlink($tmp);
			if (isset($thumbPath)) @unlink($thumbPath);
			return array('error'=>'cannot publish attachment');
		}
		@chmod($imgPath, 0644);
		@chmod($thumbPath, 0644);
		nichan_strip_metadata($imgPath, $ext);
		if (substr($thumbPath, -5) !== '.webp')
			nichan_strip_metadata($thumbPath);
	} else {
		if (!@rename($tmp, $imgPath)) {
			@unlink($tmp);
			if (isset($thumbPath)) @unlink($thumbPath);
			return array('error'=>'cannot publish attachment');
		}
		@chmod($imgPath, 0644);

		$file['thumb'] = 'file';
		$icon = nichan_file_icon($imgPath, $config);
		$file['thumbwidth'] = $icon['width'];
		$file['thumbheight'] = $icon['height'];

		if (in_array($ext, array('mp4', 'webm'), true)) {
			$thumbPath = $board['dir'] . $config['dir']['thumb'] . $fileId . '.webp';
			if ($t = nichan_video_thumb($imgPath, $thumbPath, $config['thumb_op_width'], $config['thumb_op_height'])) {
				$file['thumb'] = $fileId . '.webp';
				list($file['thumbwidth'], $file['thumbheight'], $file['width'], $file['height']) = $t;
			}
		}
	}

	return array('ok' => true, 'file' => $file, 'img_path' => $imgPath, 'thumb_path' => ($file['thumb'] !== 'file' ? $board['dir'] . $config['dir']['thumb'] . $file['thumb'] : null));
}

$imported = 0;

foreach ($candidates as $cand) {
	if ($imported >= $count)
		break;

	$log("Candidate: {$cand['src_label']}#{$cand['no']} (replies={$cand['replies']}, images={$cand['images']}, age=" . round($cand['age'] / 60) . "m)");

	$ukSub = $cand['sub'] !== '' ? dead_bot_translate_text($cand['sub'], 'uk') : '';
	$ukBody = $cand['com'] !== '' ? dead_bot_translate_text($cand['com'], 'uk') : '';

	if ($ukSub === null || $ukBody === null) {
		fwrite(STDERR, "Warning: translation failed for {$cand['src_label']}#{$cand['no']}, skipping\n");
		continue;
	}

	// Enforce board body/subject limits.
	$ukSub = mb_substr($ukSub, 0, 100);
	$ukBody = mb_substr($ukBody, 0, (int)$config['max_body']);

	// Re-check Dead Internet filters on the translated Ukrainian text as well.
	if ($excludeNumbered && nichan_dead_is_numbered_thread($ukSub, $ukBody)) {
		$log("  Skipped: numbered thread after translation");
		continue;
	}
	if ($excludeGenerals && nichan_dead_is_general_thread($ukSub, $ukBody)) {
		$log("  Skipped: general thread after translation");
		continue;
	}
	if ($bannedWords && ($hit = nichan_dead_text_matches_banned($ukSub . "\n" . $ukBody, $bannedWords)) !== null) {
		$log("  Skipped: matched banned word ({$hit}) after translation");
		continue;
	}

	// Respect nichan word filters so banned terms don't get auto-imported.
	if (function_exists('nichan_word_filters_apply')) {
		$texts = array(&$ukSub, &$ukBody);
		if (nichan_word_filters_apply($texts, true, false) !== null) {
			$log("  Skipped: blocked by word filter");
			continue;
		}
	}

	if ($dryRun) {
		$mediaUrls = dead_bot_media_urls($cand);
		echo "=== DRY RUN: {$cand['src_label']}#{$cand['no']} -> /{$destBoard}/ ===\n";
		if ($ukSub !== '') echo "Subject: {$ukSub}\n";
		echo "Body:\n{$ukBody}\n";
		echo "Media: {$mediaUrls[0]} ({$cand['filename']})\n\n";
		$imported++;
		continue;
	}

	$boardLock = nichan_dead_lock($destBoard);
	$q = prepare('SELECT visibility FROM ``boards`` WHERE uri = ?');
	$q->execute(array($destBoard)) or error(db_error($q));
	$visibility = $q->fetchColumn();
	if ($visibility === false || (int)$visibility !== NICHAN_VISIBILITY_PUBLIC || nichan_posting_closed($destBoard)) {
		fclose($boardLock);
		break;
	}
	$media = dead_bot_prepare_file($cand);
	if (empty($media['ok'])) {
		fclose($boardLock);
		fwrite(STDERR, "Warning: media skipped for /{$cand['src_board']}/#{$cand['no']}: {$media['error']}\n");
		continue;
	}

	$file = $media['file'];
	$ukBody = escape_markup_modifiers($ukBody);
	$bodyRendered = $ukBody;
	$trackedCites = markup($bodyRendered, true);

	$post = array(
		'op' => true,
		'mod' => false,
		'subject' => $ukSub,
		'email' => '',
		'name' => $config['anonymous'],
		'trip' => '',
		'capcode' => null,
		'body' => $bodyRendered,
		'body_nomarkup' => $ukBody,
		'password' => bin2hex(random_bytes(8)),
		'ip' => '127.0.0.1',
		'sticky' => false,
		'locked' => false,
		'cycle' => false,
		'embed' => null,
		'has_file' => true,
		'files' => array($file),
		'num_files' => 1,
		'filehash' => $file['hash'],
	);

	$pdo->beginTransaction();
	try {
		$newId = (int)post($post);

		if (!empty($trackedCites)) {
			$rows = array();
			foreach ($trackedCites as $cite)
				$rows[] = '(' . $pdo->quote($board['uri']) . ', ' . $newId . ', ' . $pdo->quote($cite[0]) . ', ' . (int)$cite[1] . ')';
			query('INSERT INTO ``cites`` VALUES ' . implode(', ', $rows)) or error(db_error());
		}

		$iq = prepare('INSERT INTO ``nichan_dead_imports`` (`src_board`, `src_thread`, `dest_board`, `dest_thread`, `imported_at`) VALUES (:sb, :st, :db, :dt, :at)');
		$iq->bindValue(':sb', $cand['src_board']);
		$iq->bindValue(':st', $cand['no'], PDO::PARAM_INT);
		$iq->bindValue(':db', $destBoard);
		$iq->bindValue(':dt', $newId, PDO::PARAM_INT);
		$iq->bindValue(':at', time(), PDO::PARAM_INT);
		$iq->execute() or error(db_error($iq));

		$pdo->commit();
	} catch (Throwable $e) {
		if ($pdo->inTransaction()) $pdo->rollBack();
		@unlink($media['img_path']);
		if ($media['thumb_path']) @unlink($media['thumb_path']);
		throw $e;
	}
	rebuild_batch_begin();
	buildThread($newId);
	clean($newId);
	buildIndex();
	rebuildThemes('post-thread', $destBoard);
	rebuild_batch_end();
	fclose($boardLock);

	echo "Imported {$cand['src_label']}#{$cand['no']} -> /{$destBoard}/res/{$newId}.html" . ($ukSub !== '' ? " ({$ukSub})" : '') . "\n";
	$imported++;
}

echo "Done: imported {$imported} thread(s) into /{$destBoard}/.\n";
