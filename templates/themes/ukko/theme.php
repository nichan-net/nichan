<?php
	require 'info.php';
	
	function ukko_build($action, $settings) {
		global $config;

		$ukko = new ukko();
		$ukko->settings = $settings;

		if (! ($action == 'all' || $action == 'post' || $action == 'post-thread' || $action == 'post-delete')) {
			return;
		}

		$action = generation_strategy('sb_ukko', array());

		if ($action == 'delete') {
			file_unlink($settings['uri'] . '/index.html');
		}
		elseif ($action == 'rebuild') {
			// the page's script, kept in the theme (templates/themes/ukko/ukko.js); before the page, which
			// links it with its modification time
			$js = __DIR__ . '/ukko.js';
			$dst_js = $settings['uri'] . '/ukko.js';
			if (is_file($js) && (!is_file($dst_js) || @filesize($js) !== @filesize($dst_js) || @filemtime($js) > @filemtime($dst_js)))
				file_write($dst_js, file_get_contents($js));
			file_write($settings['uri'] . '/index.html', $ukko->build());
		}
	}
	
	class ukko {
		public $settings;
		public function build($mod = false) {
			global $config;
			$boards = nichan_boards_for(false);
			
			$body = '';
			$overflow = array();
			$board = array(
				'url' => $this->settings['uri'],
				'name' => $this->settings['title'],
				'title' => sprintf($this->settings['subtitle'], $this->settings['thread_limit'])
			);

			$titles = array();
			$query = '';
			$excluded = explode(' ', $this->settings['exclude']);
			foreach ($boards as $_board) {
				if (in_array($_board['uri'], $excluded, true))
					continue;
				$titles[$_board['uri']] = $_board['title'];
				// Fetch only lightweight ordering columns across all boards; full rows & previews load in batches for the top N.
				$query .= sprintf("SELECT `id`, `bump`, '%s' AS `board` FROM ``posts_%s`` WHERE `thread` IS NULL UNION ALL ", $_board['uri'], $_board['uri']);
			}
			$query = preg_replace('/UNION ALL $/', 'ORDER BY `bump` DESC', $query);
			$query = $query !== '' ? query($query) : null;
			if ($query === false) error(db_error());

			$count = 0;
			$threads = array();
			$top_by_board = array();
			$limit = (int)$this->settings['thread_limit'];
			while ($query && ($post = $query->fetch(PDO::FETCH_ASSOC))) {
				$b_uri = $post['board'];
				$threads[$b_uri] = isset($threads[$b_uri]) ? $threads[$b_uri] + 1 : 1;

				if ($count < $limit) {
					$top_by_board[$b_uri][] = array('idx' => $count, 'id' => (int)$post['id']);
				} else {
					$page = 'index';
					if (floor($threads[$b_uri] / $config['threads_per_page']) > 0) {
						$page = floor($threads[$b_uri] / $config['threads_per_page']) + 1;
					}
					$overflow[] = array('id' => $post['id'], 'board' => $b_uri, 'page' => $page . '.html');
				}
				$count += 1;
			}

			$rendered = array();
			foreach ($top_by_board as $b_uri => $items) {
				openBoard($b_uri);
				$id_list = array();
				$idx_by_id = array();
				foreach ($items as $it) {
					$id_list[] = $it['id'];
					$idx_by_id[$it['id']] = $it['idx'];
				}
				$ops_q = query(sprintf('SELECT * FROM ``posts_%s`` WHERE `thread` IS NULL AND `id` IN (%s)', $b_uri, implode(',', $id_list))) or error(db_error());
				$ops = $ops_q->fetchAll(PDO::FETCH_ASSOC);
				$previews = indexThreadPreviews($ops);
				foreach ($ops as $op) {
					$tid = (int)$op['id'];
					$thread = new Thread($op, $mod ? '?/' : $config['root'], $mod);
					$replies = $previews[$tid]['replies'];
					$omitted = $previews[$tid]['omitted'];
					$num_images = 0;
					foreach ($replies as $po) {
						if ($po['num_files'])
							$num_images += $po['num_files'];
						$thread->add(new Post($po, $mod ? '?/' : $config['root'], $mod));
					}
					if ($omitted) {
						$thread->omitted = $omitted['post_count'] - ($op['sticky'] ? $config['threads_preview_sticky'] : $config['threads_preview']);
						$thread->omitted_images = $omitted['image_count'] - $num_images;
					}
					$rendered[$idx_by_id[$tid]] = '<h2 class="ukko-board"><a href="' . $config['root'] . $b_uri . '/">/' . $b_uri . '/ - ' . utf8tohtml($titles[$b_uri]) . '</a> </h2>' . $thread->build(true);
				}
			}
			ksort($rendered);
			$body = implode('', $rendered);

			$body .= '<script> var overflow = ' . json_encode($overflow) . ', ukkoTitles = ' . json_encode($titles, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) . ';</script>';
			$body .= '<script type="text/javascript" defer src="' . nichan_asset('/' . $this->settings['uri'] . '/ukko.js') . '"></script>';

			return Element('index.html', array(
				'config' => $config,
				'board' => $board,
				'no_post_form' => true,
				'body' => $body,
				'mod' => $mod,
				'boardlist' => createBoardlist($mod),
			));
		}
		
	};
	
?>
