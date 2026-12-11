<?php
/*
 * The API for the mobile app: /api/v1/<route> (.htaccess), described in API.md.
 * Reading boards and threads is mostly the static JSON the site writes anyway (/<board>/catalog.json,
 * /<board>/res/<id>.json); this adds what those files can't give. Posting, deleting and reporting go through
 * post.php with every check of the site's own form (bans, captcha, cooldowns, closed boards), only the answers
 * are the API's: {"ok": true, ...} or {"error": "<code>", "message": "<text>"} with an HTTP status (inc/nichan-api.php).
 */

define('NICHAN_API', 1);
require_once 'inc/functions.php';
require_once 'inc/bans.php';

$route = isset($_GET['route']) ? trim((string)$_GET['route'], '/') : '';
$method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$lang = nichan_language();
$reads = array('boards', 'thread/new', 'captcha', 'search', 'translate/languages', 'archive');
$writes = array('post', 'delete', 'report', 'translate', 'notifications/check');

if (!in_array($route, $reads) && !in_array($route, $writes))
	nichan_api_fail(404, 'not_found', nichan_t('No such API method.', $lang));
if (in_array($route, $reads)) {
	header('Access-Control-Allow-Origin: *');
	if ($method !== 'GET' && $method !== 'HEAD')
		nichan_api_fail(405, 'method_not_allowed', nichan_t('Use GET.', $lang));
} elseif ($method !== 'POST') {
	nichan_api_fail(405, 'method_not_allowed', nichan_t('Use POST.', $lang));
}

// ?board= / board=: a board a visitor may open, opened
function api_open_board($uri) {
	global $config, $lang;
	$uri = (string)$uri;
	if (!preg_match('/^' . $config['board_regex'] . '$/u', $uri) || !getBoardInfo($uri) || !nichan_can_see_board($uri, false) || !openBoard($uri))
		nichan_api_fail(404, 'board_not_found', nichan_t('No such board.', $lang));
}

function api_param($name, $default = null) {
	$v = isset($_POST[$name]) ? $_POST[$name] : (isset($_GET[$name]) ? $_GET[$name] : $default);
	return is_string($v) ? $v : $default;
}

// retry_after of an answer, also sent as the Retry-After header
function api_retry($seconds) {
	$seconds = max(1, (int)$seconds);
	header('Retry-After: ' . $seconds);
	return $seconds;
}

// post ids from "post=123" or "posts=123,124"
function api_ids() {
	$ids = array();
	foreach (preg_split('/[\s,]+/', (string)api_param('posts', api_param('post', ''))) as $id)
		if (ctype_digit($id) && (int)$id > 0)
			$ids[(int)$id] = true;
	return array_slice(array_keys($ids), 0, 20);
}

// a JSON body ({"board": "b", ...}) is read as the form's fields
if ($method === 'POST' && $route !== 'notifications/check' && stripos(isset($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '', 'application/json') === 0) {
	$json = json_decode((string)file_get_contents('php://input', false, null, 0, 65536), true);
	if (!is_array($json))
		nichan_api_fail(400, 'bad_request', nichan_t('The body is not JSON.', $lang));
	foreach ($json as $k => $v)
		if (is_string($v) || is_int($v))
			$_POST[$k] = (string)$v;
}

switch ($route) {

case 'archive':
	// a page of the board's archive (inc/nichan-notify.php): the archived threads' first posts, as in catalog.json
	if (($wait = nichan_rate_per_minute('archive', nichan_translate_who($_SERVER['REMOTE_ADDR']), NICHAN_ARCHIVE_PER_MINUTE)))
		nichan_api_fail(429, 'rate_limited', nichan_t('Too many requests. Try again in a minute.', $lang),
			array('retry_after' => api_retry($wait)));
	api_open_board(api_param('board', ''));
	$limit = api_param('limit', '50');
	if (!ctype_digit($limit) || (int)$limit < 1 || (int)$limit > 100)
		nichan_api_fail(400, 'bad_request', nichan_t('limit must be 1-100.', $lang));
	$after = null;
	if (($cursor = api_param('cursor')) !== null && ($after = nichan_archive_cursor_key($board['uri'], $cursor)) === false)
		nichan_api_fail(400, 'cursor_invalid', nichan_t('The cursor is not valid. Start the list again.', $lang));
	if (nichan_archive_pages() <= 0)
		nichan_api_send(200, array('board' => $board['uri'], 'available' => false, 'threads' => array(), 'nextCursor' => null), 'no-cache', true);
	$page = nichan_archive_page($board['uri'], (int)$limit, $after);
	nichan_api_send(200, array('board' => $board['uri'], 'available' => true, 'threads' => $page['threads'], 'nextCursor' => $page['next']), 'no-cache', true);

case 'notifications/check':
	// what is new on the boards and in the threads the app follows (inc/nichan-notify.php); it only reads
	header('Cache-Control: private, no-store');
	if (($wait = nichan_notify_rate(nichan_translate_who($_SERVER['REMOTE_ADDR']))))
		nichan_api_fail(429, 'rate_limited', nichan_t('Too many checks. Try again in a minute.', $lang),
			array('retry_after' => api_retry($wait)));
	if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > NICHAN_NOTIFY_BODY)
		nichan_api_fail(413, 'too_large', nichan_t('The request is too large.', $lang));
	$raw = (string)file_get_contents('php://input', false, null, 0, NICHAN_NOTIFY_BODY + 1);
	$req = json_decode($raw, true);
	if (strlen($raw) > NICHAN_NOTIFY_BODY)
		nichan_api_fail(413, 'too_large', nichan_t('The request is too large.', $lang));
	$bad = function ($what) use ($lang) {
		nichan_api_fail(400, 'bad_request', nichan_t('Bad request: ', $lang) . $what);
	};
	if (!is_array($req) || ($req && array_keys($req) === range(0, count($req) - 1)))
		$bad(nichan_t('the body must be a JSON object', $lang));
	$lists = array();
	foreach (array('boards' => NICHAN_NOTIFY_BOARDS, 'threads' => NICHAN_NOTIFY_THREADS, 'ownPosts' => NICHAN_NOTIFY_OWN) as $key => $max) {
		$list = isset($req[$key]) ? $req[$key] : array();
		if (!is_array($list) || ($list && array_keys($list) !== range(0, count($list) - 1)))
			$bad("$key");
		if (count($list) > $max)
			nichan_api_fail(400, 'too_many_items', sprintf(nichan_t('At most %1$d items in %2$s.', $lang), $max, $key));
		foreach ($list as $i => $it) {
			$ok = is_array($it) && isset($it['board']) && is_string($it['board']) && $it['board'] !== '' && strlen($it['board']) <= 58;
			if ($ok && $key !== 'boards')
				$ok = isset($it[$key === 'threads' ? 'thread' : 'post']) && is_int($it[$key === 'threads' ? 'thread' : 'post'])
					&& $it[$key === 'threads' ? 'thread' : 'post'] > 0;
			if ($ok && $key !== 'ownPosts')
				$ok = !isset($it['cursor']) || (is_string($it['cursor']) && strlen($it['cursor']) <= 100);
			if (!$ok)
				$bad("{$key}[$i]");
		}
		$lists[$key] = $list;
	}
	$own = array();
	foreach ($lists['ownPosts'] as $it)
		$own[$it['board'] . ':' . $it['post']] = true;
	// (the same board or thread twice is answered once)
	$out = array('boards' => array(), 'threads' => array());
	$seen = array();
	foreach ($lists['boards'] as $it) {
		if (isset($seen['b:' . $it['board']]))
			continue;
		$seen['b:' . $it['board']] = true;
		$out['boards'][] = nichan_notify_board($it['board'], isset($it['cursor']) ? $it['cursor'] : null, $lang);
	}
	$thread_reqs = array();
	foreach ($lists['threads'] as $it) {
		if (isset($seen['t:' . $it['board'] . ':' . $it['thread']]))
			continue;
		$seen['t:' . $it['board'] . ':' . $it['thread']] = true;
		$thread_reqs[] = $it;
	}
	$out['threads'] = $thread_reqs ? nichan_notify_threads_batch($thread_reqs, $own, $lang) : array();
	nichan_api_send(200, $out, 'private, no-store');

case 'translate/languages':
	$languages = array();
	foreach (nichan_translate_languages() as $code => $name)
		$languages[] = array('code' => $code, 'name' => $name);
	nichan_api_send(200, array('available' => nichan_translate_ready(), 'languages' => $languages), 'public, max-age=3600');

case 'translate':
	$lang = nichan_language(api_param('lang'));
	// a post of the site into one of nichan_translate_languages() (inc/nichan-translate.php); never any other text
	if (!nichan_translate_ready())
		nichan_api_fail(503, 'not_configured', nichan_t('Translation is not available.', $lang));
	$to = nichan_translate_language(api_param('to', ''));
	if ($to === null)
		nichan_api_fail(400, 'unsupported_language', nichan_t('This language is not offered.', $lang));
	api_open_board(api_param('board', ''));
	$id = api_param('post', '');
	if (!ctype_digit($id) || (int)$id < 1)
		nichan_api_fail(400, 'bad_request', nichan_t('Which post?', $lang));
	$who = nichan_translate_who($_SERVER['REMOTE_ADDR']);
	if (nichan_rate_count('translate', $who, 600) >= NICHAN_TRANSLATE_REQUESTS_10MIN)
		nichan_api_fail(429, 'rate_limited', nichan_t('Too many translations. Try again in a few minutes.', $lang),
			array('retry_after' => api_retry(nichan_rate_wait('translate', $who, 600))));
	nichan_rate_hit('translate', $who);

	$query = prepare(sprintf('SELECT `subject`, `body_nomarkup` FROM ``posts_%s`` WHERE `id` = :id', $board['uri']));
	$query->bindValue(':id', (int)$id, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	if (!($row = $query->fetch(PDO::FETCH_ASSOC)))
		nichan_api_fail(404, 'post_not_found', nichan_t('No such post.', $lang));
	$subject = trim((string)$row['subject']);
	$text = nichan_translate_source($row['body_nomarkup']);
	if ($subject === '' && $text === '')
		nichan_api_fail(400, 'nothing_to_translate', nichan_t('The post has no text.', $lang));
	if (mb_strlen($subject) + mb_strlen($text) > NICHAN_TRANSLATE_MAX_CHARS)
		nichan_api_fail(413, 'too_long', nichan_t('The post is too long to translate.', $lang));

	$texts = $subject !== '' ? array($subject) : array();
	$layout = nichan_translate_layout($text, $texts);
	// Plain posts can reuse their translations. Old entries never protected quote markers.
	$hash = md5((count($layout) > 1 ? "quotes-v1\0" : '') . $to . "\0" . $subject . "\0" . $text);
	if ($kept = nichan_translation_get($board['uri'], (int)$id, $to, $hash))
		nichan_api_send(200, array('translatedText' => (string)$kept['body'], 'translatedSubject' => $subject !== '' ? (string)$kept['subject'] : null,
			'from' => $kept['from_lang'] !== '' ? $kept['from_lang'] : null, 'to' => $to, 'cached' => true));

	// what this address and the whole site may still send to Azure
	if (!$texts)
		nichan_api_send(200, array('translatedText' => $text, 'translatedSubject' => null, 'from' => null, 'to' => $to, 'cached' => false));
	$chars = mb_strlen(implode('', $texts));
	if (nichan_translate_used($who, 600) + $chars > NICHAN_TRANSLATE_IP_10MIN)
		$wait = nichan_translate_wait($who, 600, NICHAN_TRANSLATE_IP_10MIN, $chars);
	elseif (nichan_translate_used($who, 86400) + $chars > NICHAN_TRANSLATE_IP_DAY)
		$wait = nichan_translate_wait($who, 86400, NICHAN_TRANSLATE_IP_DAY, $chars);
	if (isset($wait))
		nichan_api_fail(429, 'rate_limited', nichan_t('Too many translations. Try again later.', $lang),
			array('retry_after' => api_retry($wait)));
	$budget = nichan_translate_budgets();
	if (nichan_translate_month_used() + $chars > $budget['month'])
		$wait = mktime(0, 0, 0, (int)date('n') + 1, 1) - time();
	elseif (nichan_translate_used(null, 86400) + $chars > $budget['day'])
		$wait = nichan_translate_wait(null, 86400, $budget['day'], $chars);
	if (isset($wait))
		nichan_api_fail(503, 'translate_unavailable', nichan_t('Translation is unavailable for now. Try again later.', $lang),
			array('retry_after' => api_retry($wait)));

	$translated = array();
	$from = null;
	// Azure Translate accepts up to 1,000 texts per request.
	foreach (array_chunk($texts, 1000) as $batch) {
		$res = nichan_translate_azure($batch, $to);
		if (isset($res['error'])) {
			$extra = $res['retry_after'] ? array('retry_after' => api_retry($res['retry_after'])) : array();
			nichan_api_fail(503, $res['error'] === 429 ? 'translate_busy' : 'translate_unavailable',
				nichan_t('Translation is unavailable for now. Try again later.', $lang), $extra);
		}
		nichan_translate_count($who, mb_strlen(implode('', $batch)));
		$translated = array_merge($translated, $res['texts']);
		$from = $from ?? $res['from'];
	}
	$out_subject = $subject !== '' ? $translated[0] : null;
	foreach ($layout as $i => $part) {
		if (is_int($part))
			$layout[$i] = $translated[$part];
	}
	$out_text = implode('', $layout);
	nichan_translation_put($board['uri'], (int)$id, $to, $hash, $out_subject, $out_text, $from);
	nichan_api_send(200, array('translatedText' => $out_text, 'translatedSubject' => $out_subject, 'from' => $from, 'to' => $to, 'cached' => false));

case 'search':
	require_once 'inc/nichan-search.php';
	$q = isset($_GET['q']) && is_string($_GET['q']) ? trim(preg_replace('/\s+/u', ' ', $_GET['q'])) : '';
	$q = mb_substr($q, 0, 100);
	$words = array_slice(array_values(array_unique(array_filter(
		explode(' ', mb_strtolower($q)),
		function ($word) { return mb_strlen($word) >= 2; }
	))), 0, 6);
	if ($q !== '' && (!$words || mb_strlen(implode('', $words)) < 3))
		nichan_api_fail(400, 'bad_request', nichan_t('Type at least 3 letters.', $lang));

	$search_boards = array_column(nichan_boards_for(false), 'title', 'uri');
	$board_uri = isset($_GET['board']) && is_string($_GET['board']) ? $_GET['board'] : '';
	if ($board_uri !== '' && !isset($search_boards[$board_uri]))
		nichan_api_fail(404, 'board_not_found', nichan_t('No such board.', $lang));

	$results = array();
	$next_cursor = null;
	if ($q !== '') {
		$ip = $_SERVER['REMOTE_ADDR'];
		list($per_ip, $minutes) = $config['search']['queries_per_minutes'];
		list($overall, $minutes_all) = $config['search']['queries_per_minutes_all'];
		$rate_query = prepare('SELECT SUM(`ip` = :ip AND `time` > :t1) AS `mine`, SUM(`time` > :t2) AS `overall` FROM ``search_queries`` WHERE `time` > :t3');
		$rate_query->bindValue(':ip', $ip);
		$rate_query->bindValue(':t1', time() - 60 * $minutes, PDO::PARAM_INT);
		$rate_query->bindValue(':t2', time() - 60 * $minutes_all, PDO::PARAM_INT);
		$rate_query->bindValue(':t3', time() - 60 * max($minutes, $minutes_all), PDO::PARAM_INT);
		$rate_query->execute() or error(db_error($rate_query));
		$rate = $rate_query->fetch(PDO::FETCH_ASSOC);
		if ((int)$rate['mine'] >= $per_ip || (int)$rate['overall'] >= $overall) {
			header('Retry-After: 120');
			nichan_api_fail(429, 'rate_limited',
				nichan_t('Too many searches. Try again in a minute or two.', $lang),
				array('retry_after' => 120));
		}
		$rate_query = prepare("INSERT INTO ``search_queries`` (`ip`, `time`, `query`) VALUES (:ip, :time, '')");
		$rate_query->bindValue(':ip', $ip);
		$rate_query->bindValue(':time', time(), PDO::PARAM_INT);
		$rate_query->execute() or error(db_error($rate_query));
		if (mt_rand(1, 20) == 1)
			query('DELETE FROM ``search_queries`` WHERE `time` < ' . (time() - 3600));

		list($results, $next_cursor) = nichan_search_page($board_uri !== '' ? array($board_uri) : array_keys($search_boards), $words, $_GET['before'] ?? '');
	}

	$items = array();
	foreach ($results as $row) {
		$body = nichan_plain_text($row['body_nomarkup'], 100000);
		$lower = mb_strtolower($body);
		$position = false;
		foreach ($words as $word) {
			$found = mb_strpos($lower, $word);
			if ($found !== false && ($position === false || $found < $position))
				$position = $found;
		}
		$start = $position === false || $position < 80 ? 0 : $position - 80;
		$snippet = ($start ? '…' : '') . mb_substr($body, $start, 300);
		if (mb_strlen($body) > $start + 300)
			$snippet .= '…';
		$thumbnail = null;
		foreach ((array)json_decode((string)$row['files']) as $file) {
			if (($file->thumb ?? '') === 'file' && !empty($file->file) && $file->file !== 'deleted')
				$thumbnail = $thumbnail ?? nichan_file_icon($file->file, $config)['url'];
			if (is_object($file) && !empty($file->thumb)
				&& !in_array($file->thumb, array('spoiler', 'file', 'deleted'))
				&& isset($file->file) && $file->file !== 'deleted') {
				$thumbnail = nichan_media_url($config['root'] . sprintf($config['board_path'], $row['board'])
					. $config['dir']['thumb'], $file->thumb);
				break;
			}
		}
		$items[] = array(
			'board' => $row['board'],
			'board_title' => $search_boards[$row['board']],
			'id' => (int)$row['id'],
			'thread' => (int)$row['thread'],
			'time' => (int)$row['time'],
			'subject' => (string)$row['subject'],
			'snippet' => $snippet,
			'thumb_path' => $thumbnail
		);
	}
	nichan_api_send(200, array(
		'results' => $items,
		'has_more' => $next_cursor !== null,
		'nextCursor' => $next_cursor,
		'before' => $items ? end($items)['time'] : null
	));

case 'boards':
	$tor = nichan_is_tor_request();
	// the boards in the menu's order, with what the app's post form needs to know about each
	$ip = $_SERVER['REMOTE_ADDR'];
	$use_apcu = nichan_uses_apcu();
	$apcu_key = $use_apcu ? Cache::apcuPrefix() . 'api:boards' : null;
	$base_boards = null;
	if ($use_apcu) {
		$hit = false;
		$cached = apcu_fetch($apcu_key, $hit);
		if ($hit && is_array($cached))
			$base_boards = $cached;
	}
	if ($base_boards === null) {
		$base_boards = array();
		foreach (nichan_boards_for(false) as $b) {
			if (!openBoard($b['uri']))
				continue;
			$uri = $b['uri'];
			$closed = nichan_posting_closed($uri);
			$geo = nichan_board_geo_mode($uri);
			$board_lang = nichan_board_language($uri);
			// flags the author may pick, and the board's own pictures for flags (the site draws them with CSS:
			// static/flags/custom.css, geo.css); a code not listed is static/flags/<code>.png, a region of Ukraine is ua's
			$root = $config['root'] . 'static/flags/';
			$flags = $images = array();
			if (!empty($config['user_flag']) && $config['user_flags']) {
				$files = array();
				foreach (nichan_user_flags($uri, $config['user_flags']) as $f)
					$files[$f['key']] = $f['file'];
				foreach ($config['user_flags'] as $code => $name) {
					$image = !empty($files[$code]) ? $root . $files[$code] : null;
					$flags[] = array('code' => (string)$code, 'name' => $name, 'image' => $image);
					if ($image)
						$images[$code] = $image;
				}
			}
			foreach (nichan_board_geo_flags($uri) as $code => $file)
				if (preg_match('/^[a-z0-9-]+$/', $code) && preg_match('/^[a-z0-9_\/.?=-]+$/i', $file))
					$images[$code] = $root . $file;
			$base_boards[] = array(
				'uri' => $uri,
				'title' => $b['title'],
				'subtitle' => isset($b['subtitle']) && $b['subtitle'] !== '' ? $b['subtitle'] : null,
				'lang' => $board_lang,
				'closed' => $closed ? nichan_posting_closed_message($closed, $board_lang) : null,
				'bot_threads_only' => nichan_board_bot_threads_only($uri),
				'no_archive' => nichan_board_no_archive($uri),
				'captcha' => null,
				'anonymous' => (string)$config['anonymous'],
				'name_field' => empty($config['field_disable_name']),
				'max_files' => (int)$config['max_images'],
				'max_filesize' => (int)$config['max_filesize'],
				'filesize_per' => $config['multiimage_method'] === 'each' ? 'file' : 'post',
				'file_types' => array_values(array_unique(array_merge((array)$config['allowed_ext'], (array)$config['allowed_ext_files']))),
				'max_body' => (int)$config['max_body'],
				'op_file_required' => (bool)$config['force_image_op'],
				'op_body_required' => (bool)($config['force_body_op'] || $config['force_body']),
				'bump_limit' => (int)$config['reply_limit'],
				'threads_per_page' => (int)$config['threads_per_page'],
				'pages' => (int)$config['max_pages'],
				'flags' => $flags ? $flags : null,
				'flag_images' => $images,
				'geo' => $geo ? array('mode' => $geo == 2 ? 'detailed' : 'country', 'optional' => !nichan_board_geo_required($uri)) : null,
				'fate' => nichan_board_fate_on($uri),
				'archiveAvailable' => nichan_board_archive_enabled($uri),
			);
		}
		if ($use_apcu)
			apcu_store($apcu_key, $base_boards, 30);
	}
	$out = array();
	$public_boards = array_flip(nichan_public_board_uris());
	foreach ($base_boards as $entry) {
		if (!isset($public_boards[$entry['uri']]))
			continue;
		$entry['captcha'] = nichan_captcha_type_for($entry['uri'], $ip) ?: null;
		if ($tor) {
			$entry['max_files'] = 0;
			$entry['op_file_required'] = false;
		}
		$entry['flag_images'] = (object)$entry['flag_images'];
		$out[] = $entry;
	}
	// the captcha may depend on the visitor's country: not for shared caches
	nichan_api_send(200, array('api' => 1, 'site' => array('name' => substr($lang, 0, 2) === 'en' ? $config['nichan_site']['name_en'] : $config['nichan_site']['name'],
		'closed' => nichan_site_closed() ? nichan_posting_closed_message('site', $lang) : null,
		'thread_continuations' => true), 'boards' => $out), 'private, no-cache', true);

case 'thread/new':
	// the thread's replies after a given one (for refreshing a thread the app already shows), in the format of res/<id>.json
	api_open_board(api_param('board', ''));
	$thread = (int)api_param('thread', '0');
	$after = max(0, (int)api_param('after', '0'));
	$query = prepare(sprintf('SELECT op.id, op.sticky, op.locked, op.sage, op.cycle,
		(SELECT c.`old` FROM ``nichan_continuations`` c WHERE c.board = :prev_board AND c.`new` = op.id LIMIT 1) AS continuation_of,
		(SELECT c.`new` FROM ``nichan_continuations`` c WHERE c.board = :next_board AND c.`old` = op.id) AS continuation_to
		FROM ``posts_%s`` op WHERE op.id = :id AND op.thread IS NULL', $board['uri']));
	$query->bindValue(':prev_board', $board['uri']);
	$query->bindValue(':next_board', $board['uri']);
	$query->bindValue(':id', $thread, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	if (!($op = $query->fetch(PDO::FETCH_ASSOC)))
		nichan_api_fail(404, 'thread_not_found', nichan_t('The thread is gone (deleted or archived).', $lang));
	// The site rewrites res/<id>.json on every change of the thread (a post, an edit, a deletion, a lock), so the
	// answer's validator comes from that file and the query: an unchanged thread is answered 304 without reading it.
	$etag = $modified = null;
	$json_file = $board['dir'] . $config['dir']['res'] . $thread . '.json';
	if (is_file($json_file) && ($modified = @filemtime($json_file)) !== false && ($json_size = @filesize($json_file)) !== false) {
		$etag = nichan_api_etag(implode('|', array('thread/new', $board['uri'], $thread, $after, $modified . ':' . $json_size, implode(',', $op))));
		nichan_api_not_modified($etag, $modified);
	}
	$limit = 250;
	$query = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE `thread` = :thread AND `id` > :after ORDER BY `id` LIMIT ' . ($limit + 1), $board['uri']));
	$query->bindValue(':thread', $thread, PDO::PARAM_INT);
	$query->bindValue(':after', $after, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$rows = $query->fetchAll(PDO::FETCH_ASSOC);
	$more = count($rows) > $limit;
	$api = new Api();
	$posts = array();
	foreach (array_slice($rows, 0, $limit) as $row)
		$posts[] = $api->translatePost(new Post($row));
	$query = prepare(sprintf('SELECT COUNT(*) FROM ``posts_%s`` WHERE `thread` = :thread', $board['uri']));
	$query->bindValue(':thread', $thread, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	nichan_api_send(200, array(
		'thread' => array('no' => (int)$op['id'], 'sticky' => (int)$op['sticky'], 'locked' => (int)$op['locked'],
			'bumplocked' => (int)$op['sage'], 'cyclical' => (int)$op['cycle'], 'replies' => (int)$query->fetchColumn(),
			'continuation_of' => (int)$op['continuation_of'], 'continuation_to' => (int)$op['continuation_to']),
		'posts' => $posts,
		'more' => $more,
	), 'private, no-cache', $etag !== null ? $etag : true, $modified);

case 'captcha':
	// the captcha this visitor gets on the board: none, reCAPTCHA (its site key) or a new picture of ours
	api_open_board(api_param('board', ''));
	$type = nichan_captcha_type_for($board['uri'], $_SERVER['REMOTE_ADDR']);
	if ($type === 'unavailable')
		nichan_api_fail(503, 'captcha_unavailable', nichan_t('Captcha is temporarily unavailable.', $lang));
	if ($type === 'recaptcha')
		nichan_api_send(200, array('type' => 'recaptcha', 'key' => (string)nichan_setting('recaptcha_public', '')));
	if ($type !== 'uk' && $type !== 'en')
		nichan_api_send(200, array('type' => null));
	// every picture costs drawing and a database row: at most 30 in 10 minutes from one IP (shared with captcha.php)
	if (nichan_rate_count('captcha', $_SERVER['REMOTE_ADDR'], 600) >= 30)
		nichan_api_fail(429, 'rate_limited', nichan_t('Too many pictures. Try again in a few minutes.', $type),
			array('retry_after' => max(60, nichan_rate_wait('captcha', $_SERVER['REMOTE_ADDR'], 600))));
	nichan_rate_hit('captcha', $_SERVER['REMOTE_ADDR']);
	list($id, $png) = nichan_captcha_new($type);
	nichan_api_send(200, array('type' => $type, 'id' => $id, 'image' => 'data:image/png;base64,' . base64_encode($png)));

case 'post':
	// the post form's fields, nothing else (no staff fields: the app posts as a visitor)
	$in = $_POST;
	$_POST = array('post' => '1', 'json_response' => '1');
	if (isset($in['spoiler_files']) && is_array($in['spoiler_files']))
		$_POST['spoiler_files'] = $in['spoiler_files'];
	foreach (array('board', 'thread', 'name', 'email', 'subject', 'body', 'password', 'spoiler', 'no_country', 'user_flag',
		'nichan_fate', 'nichan_opmark', 'nichan_sticker', 'nichan_continues') as $k)
		if (isset($in[$k]) && is_string($in[$k]) && ($k !== 'thread' || $in[$k] !== ''))
			$_POST[$k] = $in[$k];
	foreach (array('captcha_id' => 'nichan_captcha_id', 'captcha' => 'nichan_captcha', 'recaptcha' => 'g-recaptcha-response') as $from => $to)
		if (isset($in[$from]) && is_string($in[$from]))
			$_POST[$to] = $in[$from];
	if (!isset($_POST['body']))
		$_POST['body'] = '';
	if (isset($_POST['thread']) && !ctype_digit($_POST['thread']))
		nichan_api_fail(400, 'bad_request', 'thread');
	if (isset($_POST['nichan_continues']) && (isset($_POST['thread'])
			|| !ctype_digit($_POST['nichan_continues']) || (int)$_POST['nichan_continues'] <= 0))
		nichan_api_fail(400, 'bad_request', 'nichan_continues');
	api_open_board(isset($_POST['board']) ? $_POST['board'] : '');
	// files: file, file2, file3, file4 (one file each)
	$files = array();
	foreach (array('file', 'file2', 'file3', 'file4') as $k) {
		if (!isset($_FILES[$k]))
			continue;
		if (is_array($_FILES[$k]['name']))
			nichan_api_fail(400, 'bad_request', sprintf(nichan_t('One file per field: %s', $lang), $k));
		if ($_FILES[$k]['error'] === UPLOAD_ERR_NO_FILE)
			continue;
		$files[$k] = $_FILES[$k];
	}
	$_FILES = $files;
	require 'post.php';
	exit;

case 'delete':
	// the author's own posts (or only their files), by the password sent with them
	$ids = api_ids();
	$_POST = array('delete' => '1', 'json_response' => '1', 'board' => (string)api_param('board', ''), 'password' => (string)api_param('password', ''));
	foreach ($ids as $id)
		$_POST['delete_' . $id] = '1';
	if (api_param('file_only') === '1')
		$_POST['file'] = '1';
	api_open_board($_POST['board']);
	require 'post.php';
	exit;

case 'report':
	$ids = api_ids();
	$_POST = array('report' => '1', 'json_response' => '1', 'board' => (string)api_param('board', ''), 'reason' => (string)api_param('reason', ''));
	foreach ($ids as $id)
		$_POST['delete_' . $id] = '1';
	api_open_board($_POST['board']);
	require 'post.php';
	exit;
}
