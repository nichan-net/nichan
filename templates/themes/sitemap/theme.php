<?php
	require 'info.php';

	/*
	 * sitemap.xml for search engines (nichan version):
	 *  - the front page, every public non-bot board (hidden, staff-only and bot-import boards
	 *    like /dead/ never appear), statistics and FAQ pages
	 *  - active (non-archived) substantive threads of those boards, newest activity first,
	 *    with <lastmod> = time of the latest post (archived threads stay reachable via archive.html)
	 * Addresses use $config['nichan_public_url'], so a copy on another host (new.example.org)
	 * still writes the real site's addresses. Rebuilt on new threads and deletions, and on new
	 * replies at most every 15 minutes, so <lastmod> stays close to the truth.
	 */
	function sitemap_build($action, $settings, $board) {
		global $config;

		if ($action != 'all') {
			if (!in_array($action, array('post', 'post-thread', 'post-delete')))
				return;
			$min_age = $action == 'post' ? 900 : (isset($settings['regen_time']) ? (int)$settings['regen_time'] : 0);
			if ($min_age > 0 && ($last_gen = @filemtime($settings['path'])) && time() - $last_gen < $min_age)
				return; // too soon
		}

		$action = generation_strategy('sb_sitemap', array());
		if ($action == 'delete') {
			file_unlink($settings['path']);
			return;
		}
		if ($action != 'rebuild')
			return;

		$base = rtrim(isset($config['nichan_public_url']) ? $config['nichan_public_url'] : $settings['url'], '/') . $config['root'];
		$w3c = function ($t) { return gmdate('Y-m-d\TH:i:s\Z', (int)$t); };
		$board_urls = array();
		$thread_urls = array();
		$newest = 0;

		foreach (nichan_sort_boards(nichan_boards_for(false)) as $b) {
			$uri = $b['uri'];
			// Bot-imported boards (e.g. /dead/) carry noindex and must not dilute the sitemap.
			if (function_exists('nichan_board_bot_threads_only') && nichan_board_bot_threads_only($uri))
				continue;

			$archive_enabled = nichan_board_archive_enabled($uri);
			$active_limit = ($archive_enabled ? nichan_archive_pages() : (int)$config['max_pages']) * (int)$config['threads_per_page'];
			$limit_sql = $active_limit > 0 ? (' LIMIT ' . $active_limit) : '';
			$active_only = $archive_enabled ? ' AND NOT EXISTS (SELECT 1 FROM ``nichan_archive`` a WHERE a.board = :uri AND a.thread = op.id)' : '';
			$query = prepare(sprintf('SELECT op.id, op.time, op.slug, op.subject, op.body_nomarkup FROM ``posts_%s`` op WHERE op.thread IS NULL%s ORDER BY op.sticky DESC, op.bump DESC, op.id DESC%s', $uri, $active_only, $limit_sql));
			if ($archive_enabled) $query->bindValue(':uri', $uri);
			$query->execute() or error(db_error($query));
			$threads = $query->fetchAll(PDO::FETCH_ASSOC);

			// The thread index also covers replies to threads that have already left the active pages.
			// Restrict the lookup to the OPs selected above.
			$last_reply = array();
			if ($threads) {
				$ids = implode(',', array_map('intval', array_column($threads, 'id')));
				$query = query(sprintf('SELECT thread, MAX(time) FROM ``posts_%s`` WHERE thread IN (%s) GROUP BY thread', $uri, $ids)) or error(db_error());
				$last_reply = $query->fetchAll(PDO::FETCH_KEY_PAIR);
			}
			$board_newest = 0;
			foreach ($threads as $t) {
				$tid = (int)$t['id'];
				$lm = max((int)$t['time'], (int)($last_reply[$tid] ?? 0));
				if ($lm > $board_newest)
					$board_newest = $lm;
				// Skip thin 0-reply threads without substantive text.
				if (!isset($last_reply[$tid])) {
					$plain = nichan_plain_text(trim((string)$t['subject'] . ' ' . (string)$t['body_nomarkup']), 200);
					if (mb_strlen($plain, 'UTF-8') < 80)
						continue;
				}
				$thread_urls[] = array($base . sprintf($config['board_path'], $uri) . $config['dir']['res'] . link_for($t, false, $b, $t), $lm);
			}
			if ($board_newest > $newest)
				$newest = $board_newest;
			$board_urls[] = array($base . sprintf($config['board_path'], $uri), $board_newest);
		}

		// Order active threads by latest activity so crawlers see the freshest discussions first.
		usort($thread_urls, function ($a, $b) {
			return $b[1] <=> $a[1];
		});

		$urls = array_merge(
			array(array($base, $newest)),
			$board_urls,
			array(
				array($base . 'rules.php', 0),
				array($base . 'intrules.php', 0),
				array($base . 'statistics.php', 0),
			),
			$thread_urls
		);

		$xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
		foreach (array_slice($urls, 0, 50000) as $u) {
			$xml .= '<url><loc>' . htmlspecialchars($u[0], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</loc>' .
				($u[1] ? '<lastmod>' . $w3c($u[1]) . '</lastmod>' : '') . "</url>\n";
		}
		$xml .= "</urlset>\n";
		file_write($settings['path'], $xml);
	}
