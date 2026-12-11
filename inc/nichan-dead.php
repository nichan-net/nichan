<?php

/*
 * Dead Internet (/dead/ — «Мертвий Інтернет»):
 *  - Bot-only thread creation on configured boards (humans can reply, not start threads).
 *  - Optional per-board no-archive mode (threads past max_pages are deleted instead of archived).
 *  - Automatic thread revival: once a thread gets >= N replies from >= M distinct human IPs,
 *    it moves to the target board (/b/), leaving a locked stub on the source board with all
 *    other replies removed and a single automoderator reply ("Нитка ожила в >>>/b/XXXXXX").
 *  - Pruning of stale 0-reply threads after X days.
 *  - Admin panel settings (mod.php?/nichan-dead): enable/disable, board title/subtitle,
 *    automod name & message, 4chan boards, banned words, link/numbered/general filters, limits.
 */

defined('TINYBOARD') or exit;

define('NICHAN_DEAD_BOARD', 'dead');

/* ----------------------------------------------------------- per-board config */

function nichan_board_bot_threads_only($uri) {
	return (bool)nichan_setting('bot_threads_only_' . $uri, 0);
}

function nichan_board_no_archive($uri) {
	return (bool)nichan_setting('no_archive_' . $uri, 0);
}

function nichan_board_archive_enabled($uri) {
	return nichan_archive_pages() > 0 && !nichan_board_no_archive($uri);
}

function nichan_dead_defaults() {
	return array(
		'enabled' => true,
		'uri' => NICHAN_DEAD_BOARD,
		'title' => 'Мертвий Інтернет',
		'subtitle' => 'Нитки створює бот. 5 відповідей від 2 людей — і нитка оживає в /b/',
		'target' => 'b',
		'mod_name' => 'Автомодератор',
		'mod_message' => 'Нитка ожила в %s',
		'src_boards' => 'g, v, tv, int, sci, his',
		'src_8kun_boards' => '',
		'banned_words' => '',
		'exclude_links' => false,
		'exclude_numbered' => false,
		'exclude_generals' => false,
		'min_replies' => 5,
		'min_authors' => 2,
		'stale_days' => 3,
	);
}

function nichan_dead_parse_boards($raw) {
	$parts = preg_split('/[\s,;\/]+/', strtolower((string)$raw), -1, PREG_SPLIT_NO_EMPTY);
	$out = array();
	foreach ($parts as $b) {
		if (preg_match('/^[a-z0-9_-]{1,24}$/', $b) && !in_array($b, $out, true))
			$out[] = $b;
	}
	return $out;
}

function nichan_dead_source_key($site, $board) {
	return $site === '8kun' ? ('8kun:' . $board) : $board;
}

function nichan_dead_source_label($srcBoard) {
	$srcBoard = (string)$srcBoard;
	if (strpos($srcBoard, '8kun:') === 0)
		return '8kun /' . substr($srcBoard, 5) . '/';
	if (strpos($srcBoard, '4chan:') === 0)
		return '4chan /' . substr($srcBoard, 6) . '/';
	return '4chan /' . $srcBoard . '/';
}

// Origin board URI (e.g. "dead") for a thread auto-moved from a Dead Internet board, or null.
function nichan_dead_origin($boardUri, $threadId, $modifiers = array()) {
	global $config, $nichan_dead_origin_cache;
	$boardUri = (string)$boardUri;
	$threadId = (int)$threadId;
	if ($boardUri === '' || $threadId <= 0)
		return null;
	if (!empty($modifiers['nichan dead_origin'])) {
		$origin = (string)$modifiers['nichan dead_origin'];
		if (preg_match('/^' . $config['board_regex'] . '$/uD', $origin))
			return nichan_board_listed($origin) ? $origin : null;
	}
	if (!isset($nichan_dead_origin_cache[$boardUri])) {
		$nichan_dead_origin_cache[$boardUri] = array();
		if (nichan_table_engine('nichan_dead_imports') !== null) {
			$q = prepare('SELECT `revived_thread`, `dest_board` FROM ``nichan_dead_imports`` WHERE `revived_board` = :b AND `revived_thread` IS NOT NULL');
			$q->bindValue(':b', $boardUri);
			if ($q->execute()) {
				foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $row) {
					$origin = trim((string)$row['dest_board']);
					$nichan_dead_origin_cache[$boardUri][(int)$row['revived_thread']] = $origin;
				}
			}
		}
	}
	$origin = $nichan_dead_origin_cache[$boardUri][$threadId] ?? null;
	return $origin !== null && nichan_board_listed($origin) ? $origin : null;
}

function nichan_dead_parse_banned_words($raw) {
	$lines = preg_split('/\R/u', (string)$raw);
	$out = array();
	foreach ($lines as $line) {
		$w = trim($line);
		if ($w !== '')
			$out[] = $w;
	}
	return $out;
}

function nichan_dead_settings($uri = NICHAN_DEAD_BOARD) {
	$d = nichan_dead_defaults();
	$info = getBoardInfo($uri);
	$enabledSetting = nichan_setting('dead_enabled_' . $uri);
	$enabled = $enabledSetting !== null
		? ($enabledSetting === '1')
		: ($info && isset($info['visibility']) ? ((int)$info['visibility'] === NICHAN_VISIBILITY_PUBLIC) : false);

	$modName = nichan_setting('dead_mod_name_' . $uri);
	$modMessage = nichan_setting('dead_revive_message_' . $uri);
	$srcBoards = nichan_setting('dead_4chan_boards_' . $uri);
	$src8kunBoards = nichan_setting('dead_8kun_boards_' . $uri);

	return array(
		'enabled' => $enabled,
		'uri' => $uri,
		'title' => ($info && isset($info['title']) && trim((string)$info['title']) !== '') ? (string)$info['title'] : $d['title'],
		'subtitle' => ($info && array_key_exists('subtitle', $info)) ? (string)$info['subtitle'] : $d['subtitle'],
		'target' => trim((string)nichan_setting('dead_revive_target_' . $uri, $d['target'])) ?: $d['target'],
		'mod_name' => $modName !== null ? (string)$modName : $d['mod_name'],
		'mod_message' => ($modMessage !== null && trim((string)$modMessage) !== '') ? (string)$modMessage : $d['mod_message'],
		'src_boards' => $srcBoards !== null ? (string)$srcBoards : $d['src_boards'],
		'src_8kun_boards' => $src8kunBoards !== null ? (string)$src8kunBoards : $d['src_8kun_boards'],
		'banned_words' => (string)nichan_setting('dead_banned_words_' . $uri, $d['banned_words']),
		'exclude_links' => nichan_setting('dead_exclude_links_' . $uri, '0') === '1',
		'exclude_numbered' => nichan_setting('dead_exclude_numbered_' . $uri, '0') === '1',
		'exclude_generals' => nichan_setting('dead_exclude_generals_' . $uri, '0') === '1',
		'min_replies' => max(1, (int)nichan_setting('dead_revive_replies_' . $uri, $d['min_replies'])),
		'min_authors' => max(1, (int)nichan_setting('dead_revive_authors_' . $uri, $d['min_authors'])),
		'stale_days' => max(1, (int)nichan_setting('dead_stale_days_' . $uri, $d['stale_days'])),
	);
}

function nichan_dead_config($uri) {
	$target = trim((string)nichan_setting('dead_revive_target_' . $uri, ''));
	if ($target === '' || $target === $uri)
		return array('enabled' => false);
	$s = nichan_dead_settings($uri);
	return array(
		'enabled' => true,
		'board_enabled' => $s['enabled'],
		'target' => $target,
		'min_replies' => $s['min_replies'],
		'min_authors' => $s['min_authors'],
		'stale_days' => $s['stale_days'],
		'mod_name' => $s['mod_name'],
		'mod_message' => $s['mod_message'],
	);
}

/* ----------------------------------------------------------- scraper filters */

function nichan_dead_text_matches_banned($text, array $bannedWords) {
	$text = (string)$text;
	if ($text === '' || !$bannedWords)
		return null;
	foreach ($bannedWords as $word) {
		if ($word !== '' && mb_stripos($text, $word, 0, 'UTF-8') !== false)
			return $word;
	}
	return null;
}

function nichan_dead_has_links($text, $rawHtml = '') {
	$s = (string)$text;
	if (preg_match('~(?:https?://|www\.)\S+~i', $s))
		return true;
	if (preg_match('~\b[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.(?:com|org|net|io|gg|tv|me|co|edu|gov|info|xyz|ua|uk|de|jp|fr|ru|su|ch|ai|dev|app)/\S*~i', $s))
		return true;
	if ($rawHtml !== '' && preg_match('~<a\b(?![^>]*class="quotelink")[^>]*href=~i', (string)$rawHtml))
		return true;
	return false;
}

function nichan_dead_is_numbered_thread($subject, $body = '') {
	$sub = trim((string)$subject);
	$firstLine = '';
	if ($body !== '') {
		$lines = preg_split('/\R/u', trim((string)$body), 2);
		$firstLine = trim((string)($lines[0] ?? ''));
	}
	$targets = $sub !== '' ? array($sub) : ($firstLine !== '' ? array($firstLine) : array());
	foreach ($targets as $t) {
		// #7, №7, № 7, No. 7
		if (preg_match('/(?:^|[\s(\[-])(?:#|№)\s*\d+\b/u', $t))
			return true;
		// English: Thread 7, Part 7, Pt. 7, Vol 7, Edition 7, Round 7, No. 7
		if (preg_match('/\b(?:thread|part|pt\.?|vol\.?|volume|edition|ed\.?|round|issue|no\.?)\s*(?:#|№)?\s*\d+\b/iu', $t))
			return true;
		// Ukrainian: Тред 7, Нитка 7, Частина 7, Випуск 7
		if (preg_match('/\b(?:тред|нитка|частина|випуск|раунд)\s*(?:#|№)?\s*\d+\b/iu', $t))
			return true;
		// 7th edition / General II / General IV
		if (preg_match('/\b\d+(?:st|nd|rd|th)\s+(?:edition|thread|part)\b/iu', $t))
			return true;
		if (preg_match('/\bgeneral\s+(?:[ivxlcdm]{2,}|[vx])\b/iu', $t))
			return true;
	}
	return false;
}

function nichan_dead_is_general_thread($subject, $body = '') {
	$sub = trim((string)$subject);
	$firstLine = '';
	if ($body !== '') {
		$lines = preg_split('/\R/u', trim((string)$body), 2);
		$firstLine = trim((string)($lines[0] ?? ''));
	}
	$targets = array_filter(array($sub, $sub === '' ? $firstLine : ''), function ($v) { return $v !== ''; });
	foreach ($targets as $t) {
		// 4chan general board-tag prefix/marker like /vcg/, /aocg/, /dpt/, /norgetråden/
		if (preg_match('/(?:^|[\s(\[-])\/[\p{L}][\p{L}\p{N}_-]{1,24}\/(?:$|[\s)\],.:;–—-])/u', $t))
			return true;
		// Explicit "General" / "Megathread" / Ukrainian "Загальний" / "Загальне про ..."
		if (preg_match('/\b(?:general|megathread|containment)\b/iu', $t))
			return true;
		if (preg_match('/\bзагальн(?:ий|е|а|і)\b/iu', $t))
			return true;
	}
	return false;
}

/* ---------------------------------------------------------- board provisioning */

function nichan_dead_ensure_board($uri = NICHAN_DEAD_BOARD, $title = null, $subtitle = null) {
	global $config, $board;

	$d = nichan_dead_defaults();
	if ($title === null || trim((string)$title) === '')
		$title = $d['title'];
	if ($subtitle === null)
		$subtitle = $d['subtitle'];

	$created = false;
	if (!getBoardInfo($uri)) {
		$query = prepare('INSERT INTO ``boards`` (`uri`, `title`, `subtitle`) VALUES (:uri, :title, :subtitle)');
		$query->bindValue(':uri', $uri);
		$query->bindValue(':title', $title);
		$query->bindValue(':subtitle', $subtitle);
		$query->execute() or error(db_error($query));

		if ($config['cache']['enabled']) {
			cache::delete('all_boards');
			cache::delete('all_boards_uri');
			cache::delete('board_' . $uri);
		}
		unset($GLOBALS['_nichan_board_info_cache'][$uri]);
		$created = true;
	}

	if (!openBoard($uri))
		error("Couldn't open board /{$uri}/");

	if (nichan_table_engine('posts_' . $uri) === null) {
		if (nichan_table_engine('posts_' . $d['target']) !== null) {
			// Cross-board feeds need the same collation, including per-column overrides.
			$sql = sprintf('CREATE TABLE IF NOT EXISTS ``posts_%s`` LIKE ``posts_%s``', $uri, $d['target']);
		} else {
			$sql = Element('posts.sql', array('board' => $board['uri']));
			if (mysql_version() < 50503)
				$sql = preg_replace('/(CHARSET=|CHARACTER SET )utf8mb4/', '$1utf8', $sql);
		}
		query($sql) or error(db_error());
	}

	// Ensure board directories exist.
	$base = sprintf($config['board_path'], $uri);
	foreach (array($base, $base . $config['dir']['img'], $base . $config['dir']['thumb'], $base . $config['dir']['res']) as $dir) {
		if (!is_dir($dir))
			@mkdir($dir, 0777, true);
	}

	// Configure Dead Internet behavior (preserve any values already customized in mod.php).
	nichan_set_setting('bot_threads_only_' . $uri, '1');
	nichan_set_setting('no_archive_' . $uri, '1');
	if (nichan_setting('dead_enabled_' . $uri) === null)
		nichan_set_setting('dead_enabled_' . $uri, '1');
	if (nichan_setting('dead_revive_target_' . $uri) === null)
		nichan_set_setting('dead_revive_target_' . $uri, $d['target']);
	if (nichan_setting('dead_revive_replies_' . $uri) === null)
		nichan_set_setting('dead_revive_replies_' . $uri, (string)$d['min_replies']);
	if (nichan_setting('dead_revive_authors_' . $uri) === null)
		nichan_set_setting('dead_revive_authors_' . $uri, (string)$d['min_authors']);
	if (nichan_setting('dead_mod_name_' . $uri) === null)
		nichan_set_setting('dead_mod_name_' . $uri, $d['mod_name']);
	if (nichan_setting('dead_revive_message_' . $uri) === null)
		nichan_set_setting('dead_revive_message_' . $uri, $d['mod_message']);
	if (nichan_setting('dead_stale_days_' . $uri) === null)
		nichan_set_setting('dead_stale_days_' . $uri, (string)$d['stale_days']);
	if (nichan_setting('dead_4chan_boards_' . $uri) === null)
		nichan_set_setting('dead_4chan_boards_' . $uri, $d['src_boards']);

	// Add to board_order if not already listed.
	$order = preg_split('/\s+/', trim((string)nichan_setting('board_order', '')), -1, PREG_SPLIT_NO_EMPTY);
	if ($order && !in_array($uri, $order, true)) {
		$order[] = $uri;
		nichan_set_setting('board_order', implode(' ', $order));
	}

	if ($config['cache']['enabled'])
		cache::delete('all_boards');
	nichan_write_posting_status_files();
	buildIndex();
	if ($created)
		rebuildThemes('boards');

	return $created;
}

/* ----------------------------------------------------------- revival / moving */

function nichan_dead_count_human_replies($uri, $threadId) {
	$query = prepare(sprintf(
		"SELECT COUNT(*) AS `replies`, COUNT(DISTINCT `ip`) AS `authors` FROM ``posts_%s`` WHERE `thread` = :t AND (`capcode` IS NULL OR `capcode` = '')",
		$uri
	));
	$query->bindValue(':t', (int)$threadId, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$row = $query->fetch(PDO::FETCH_ASSOC);
	return array(
		'replies' => $row ? (int)$row['replies'] : 0,
		'authors' => $row ? (int)$row['authors'] : 0,
	);
}

/*
 * Called right after a reply is posted on $originBoard (and its thread page is built).
 * If the thread reached the revival threshold, moves it to the target board (/b/),
 * leaves a locked stub on $originBoard with only the OP and the automod message,
 * and returns array('board', 'thread', 'post', 'url') for redirecting the poster.
 */
function nichan_dead_lock($uri) {
	$path = dirname(__DIR__) . '/tmp/locks/dead-' . hash('sha256', $uri) . '.lock';
	$lock = fopen($path, 'c');
	if (!$lock || !flock($lock, LOCK_EX))
		throw new RuntimeException('Cannot lock the Dead Internet board.');
	return $lock;
}

function nichan_dead_maybe_revive($originBoard, $threadId, $triggerReplyId = 0, $lock = null) {
	$cfg = nichan_dead_config($originBoard);
	if (!$cfg['enabled'] || empty($cfg['board_enabled']))
		return null;
	$counts = nichan_dead_count_human_replies($originBoard, (int)$threadId);
	if ($counts['replies'] < $cfg['min_replies'] || $counts['authors'] < $cfg['min_authors'])
		return null;
	$lock = $lock ?: nichan_dead_lock($originBoard);
	return nichan_dead_revive_locked($originBoard, (int)$threadId, $cfg['target'], $cfg, (int)$triggerReplyId);
}

function nichan_dead_format_mod_message($template, $targetBoard, $newID) {
	$cite = '>>>/' . $targetBoard . '/' . (int)$newID;
	$template = trim((string)$template);
	if ($template === '')
		$template = 'Нитка ожила в %s';
	if (strpos($template, '%s') !== false)
		return str_replace('%s', $cite, $template);
	return $template . ' ' . $cite;
}

// Copy each attachment under a new name so moderation on either board is independent.
function nichan_dead_copy_files($json, array $sourceDirs, array $targetDirs, array &$created, array &$originals) {
	if (!$json)
		return $json;
	$files = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
	foreach ($files as &$file) {
		if (empty($file['file']) || $file['file'] === 'deleted' || nichan_is_sticker($file['file']))
			continue;
		$id = time() . random_int(10000000, 99999999);
		foreach ($sourceDirs as $field => $dir) {
			$name = $file[$field] ?? '';
			if ($field === 'thumb' && in_array($name, array('', 'file', 'deleted', 'spoiler'), true))
				continue;
			if ($name !== basename($name) || !preg_match('/\.([a-z0-9]+)$/iD', $name, $ext))
				throw new RuntimeException('Invalid attachment name.');
			$newName = $id . '.' . $ext[1];
			$source = $dir . $name;
			$target = $targetDirs[$field] . $newName;
			$input = @fopen($source, 'rb');
			if (!$input)
				throw new RuntimeException('Missing source attachment.');
			try {
				$output = @fopen($target, 'xb');
				if (!$output)
					throw new RuntimeException('Cannot create destination attachment.');
				$created[] = $target;
				try {
					$size = fstat($input)['size'];
					if ($size <= 0 || stream_copy_to_stream($input, $output) !== $size || !fflush($output))
						throw new RuntimeException('Incomplete destination attachment.');
				} finally {
					fclose($output);
				}
			} finally {
				fclose($input);
			}
			$originals[] = $source;
			$file[$field] = $newName;
		}
		if (isset($file['file_id'])) $file['file_id'] = $id;
	}
	return json_encode($files, JSON_THROW_ON_ERROR);
}

function nichan_dead_store_cites($uri, $id, $cites) {
	if (!$cites) return;
	$q = prepare('INSERT INTO ``cites`` (`board`, `post`, `target_board`, `target`) VALUES (?, ?, ?, ?)');
	foreach ($cites as $cite)
		$q->execute(array($uri, $id, $cite[0], $cite[1])) or error(db_error($q));
}

function nichan_dead_revive_locked($originBoard, $threadId, $targetBoard, array $cfg, $triggerReplyId) {
	global $board, $config, $pdo;
	if (!nichan_board_listed($originBoard) || !nichan_board_listed($targetBoard) || !openBoard($originBoard))
		return null;
	$src = array('file' => $board['dir'] . $config['dir']['img'], 'thumb' => $board['dir'] . $config['dir']['thumb']);
	$flagOrigin = nichan_flag_origin();
	$created = $remove = $ids = $referrers = array();
	$committed = false;
	// Some engine errors terminate the request. InnoDB rolls back those writes, too.
	register_shutdown_function(static function () use (&$created, &$committed) {
		if (!$committed) foreach ($created as $path) @unlink($path);
	});
	$pdo->beginTransaction();
	try {
		$q = prepare(sprintf('SELECT * FROM ``posts_%s`` WHERE id = ? OR thread = ? ORDER BY id FOR UPDATE', $originBoard));
		$q->execute(array($threadId, $threadId)) or error(db_error($q));
		$rows = $q->fetchAll(PDO::FETCH_ASSOC);
		if (!$rows || (int)$rows[0]['id'] !== $threadId || $rows[0]['thread'] !== null || $rows[0]['locked'])
			return null;
		$q = prepare('SELECT id FROM ``nichan_dead_imports`` WHERE dest_board = ? AND dest_thread = ? AND revived_thread IS NULL FOR UPDATE');
		$q->execute(array($originBoard, $threadId)) or error(db_error($q));
		if (!($import = $q->fetchColumn())) return null;
		$counts = nichan_dead_count_human_replies($originBoard, $threadId);
		if ($counts['replies'] < $cfg['min_replies'] || $counts['authors'] < $cfg['min_authors']) return null;
		if (!openBoard($targetBoard)) return null;
		$dst = array('file' => $board['dir'] . $config['dir']['img'], 'thumb' => $board['dir'] . $config['dir']['thumb']);
		$fields = 'subject,email,name,trip,capcode,body,body_nomarkup,time,num_files,filehash,password,ip,sticky,locked,cycle,sage,embed,slug';
		$copy = prepare(sprintf('INSERT INTO ``posts_%s`` (thread, files, bump, %s) SELECT ?, ?, ?, %s FROM ``posts_%s`` WHERE id = ?', $targetBoard, $fields, $fields, $originBoard));
		$newID = null;
		foreach ($rows as $r) {
			$originals = array();
			$files = nichan_dead_copy_files($r['files'], $src, $dst, $created, $originals);
			$copy->execute(array($newID, $files, $newID === null ? time() : $r['bump'], $r['id'])) or error(db_error($copy));
			$newPost = (int)$pdo->lastInsertId();
			$ids[(int)$r['id']] = $newPost;
			if ($newID === null) $newID = $newPost;
			else $remove = array_merge($remove, $originals);
		}
		$save = prepare(sprintf('UPDATE ``posts_%s`` SET body = ?, body_nomarkup = ? WHERE id = ?', $targetBoard));
		$reports = prepare('UPDATE ``reports`` SET board = ?, post = ? WHERE board = ? AND post = ?');
		foreach ($rows as $r) {
			$id = (int)$r['id'];
			$body = preg_replace_callback('~>>>/([a-z0-9_]+)/([0-9]+)|>>([0-9]+)~i', static function ($m) use ($ids, $originBoard) {
				if ($m[1] !== '' && $m[1] !== $originBoard) return $m[0];
				$old = (int)($m[3] ?? $m[2]);
				return isset($ids[$old]) ? '>>' . $ids[$old] : '>>>/' . $originBoard . '/' . $old;
			}, (string)$r['body_nomarkup']);
			$plain = nichan_reflag_body($body, $r['ip'], $flagOrigin);
			if ($id === $threadId) {
				$plain = preg_replace('@\n?<tinyboard nichan dead_origin>.*?</tinyboard>@us', '', $plain);
				$plain .= "\n<tinyboard nichan dead_origin>" . $originBoard . '</tinyboard>';
			}
			$html = $plain;
			$cites = markup($html, true);
			$save->execute(array($html, $plain, $ids[$id])) or error(db_error($save));
			nichan_dead_store_cites($targetBoard, $ids[$id], $cites);
			if ($id !== $threadId)
				$reports->execute(array($targetBoard, $ids[$id], $originBoard, $id)) or error(db_error($reports));
		}
		$destUrl = $config['root'] . $board['dir'] . $config['dir']['res'] . link_for(array('id'=>$newID, 'slug'=>$rows[0]['slug']), false, $board);
		openBoard($originBoard);
		$oldReplies = implode(',', array_slice(array_keys($ids), 1));
		$q = prepare('SELECT DISTINCT board, post FROM ``cites`` WHERE target_board = ? AND target IN (' . $oldReplies . ')');
		$q->execute(array($originBoard)) or error(db_error($q));
		$referrers = $q->fetchAll(PDO::FETCH_ASSOC);
		$q = prepare('DELETE FROM ``cites`` WHERE (board = ? AND post IN (' . $oldReplies . ')) OR (target_board = ? AND target IN (' . $oldReplies . '))');
		$q->execute(array($originBoard, $originBoard)) or error(db_error($q));
		query(sprintf('DELETE FROM ``posts_%s`` WHERE thread = %d', $originBoard, $threadId)) or error(db_error());
		query(sprintf('UPDATE ``posts_%s`` SET locked = 1 WHERE id = %d', $originBoard, $threadId)) or error(db_error());
		nichan_translations_forget($originBoard, array_slice(array_keys($ids), 1));
		$name = trim((string)$cfg['mod_name']);
		$plain = escape_markup_modifiers(nichan_dead_format_mod_message($cfg['mod_message'], $targetBoard, $newID));
		$html = $plain;
		$cites = markup($html, true);
		$stub = (int)post(array('mod'=>true, 'op'=>false, 'thread'=>$threadId, 'has_file'=>false,
			'name'=>$name !== '' ? $name : ($config['mod']['shadow_name'] ?: $config['anonymous']),
			'capcode'=>$config['mod']['shadow_capcode'], 'ip'=>'127.0.0.1', 'password'=>'',
			'body'=>$html, 'body_nomarkup'=>$plain));
		nichan_dead_store_cites($originBoard, $stub, $cites);
		$q = prepare('UPDATE ``nichan_dead_imports`` SET revived_board = ?, revived_thread = ?, revived_at = ? WHERE id = ?');
		$q->execute(array($targetBoard, $newID, time(), $import)) or error(db_error($q));
		$pdo->commit();
		$committed = true;
		unset($GLOBALS['nichan_dead_origin_cache'][$targetBoard]);
	} catch (Throwable $e) {
		error_log('Dead Internet: thread move deferred: ' . $e->getMessage());
		return null;
	} finally {
		if ($pdo->inTransaction()) $pdo->rollBack();
		if (!$committed) {
			foreach ($created as $path) @unlink($path);
			$created = array();
			openBoard($originBoard);
		}
	}
	foreach ($remove as $path) file_unlink($path);
	rebuild_batch_begin();
	foreach ($referrers as $ref) {
		if ($ref['board'] === $originBoard && isset($ids[$ref['post']]) && $ref['post'] != $threadId) continue;
		if (openBoard($ref['board'])) rebuildPost($ref['post']);
	}
	foreach (array($targetBoard=>$newID, $originBoard=>$threadId) as $uri=>$id) {
		openBoard($uri);
		nichan_invalidate_board_activity($uri);
		buildThread($id);
		if ($uri === $targetBoard) clean($id);
		buildIndex();
		rebuildThemes($uri === $targetBoard ? 'post-thread' : 'post', $uri);
	}
	rebuild_batch_end();
	openBoard($originBoard);
	$destPost = $ids[$triggerReplyId] ?? $newID;
	return array('board'=>$targetBoard, 'thread'=>$newID, 'post'=>$destPost,
		'url'=>$destUrl . ($destPost !== $newID ? '#' . $destPost : ''), 'stub_reply'=>$stub);
}

/* ----------------------------------------------------------- stale pruning */

/*
 * Delete threads on $uri that have 0 replies and are older than $days days.
 * Locked stubs (revived threads) are left alone so they naturally roll off after 10 pages.
 */
function nichan_dead_prune_stale($uri, $days = null) {
	global $board;

	if (!openBoard($uri) || !nichan_board_bot_threads_only($uri))
		return array();
	$lock = nichan_dead_lock($uri);

	if ($days === null) {
		$cfg = nichan_dead_config($uri);
		$days = $cfg['enabled'] ? $cfg['stale_days'] : 3;
	}
	$days = max(1, (int)$days);
	$cutoff = time() - ($days * 86400);

	$query = prepare(sprintf(
		'SELECT `p`.`id` FROM ``posts_%s`` AS `p`
		 JOIN ``nichan_dead_imports`` i ON i.dest_board = :board AND i.dest_thread = p.id AND i.revived_thread IS NULL
		 WHERE `p`.`thread` IS NULL AND `p`.`locked` = 0 AND `p`.`time` < :cutoff
		   AND NOT EXISTS (SELECT 1 FROM ``posts_%s`` AS `r` WHERE `r`.`thread` = `p`.`id`)',
		$uri,
		$uri
	));
	$query->bindValue(':board', $uri);
	$query->bindValue(':cutoff', $cutoff, PDO::PARAM_INT);
	$query->execute() or error(db_error($query));
	$ids = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));

	if (!$ids)
		return array();

	rebuild_batch_begin();
	foreach ($ids as $id) {
		deletePost($id, false, false);
	}
	buildIndex();
	rebuildThemes('post-delete', $uri);
	rebuild_batch_end();

	return $ids;
}
