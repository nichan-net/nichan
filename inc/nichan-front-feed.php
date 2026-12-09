<?php

defined('TINYBOARD') or exit;

// Keep inline formatting in the linked preview. Only emit our own tags and
// escape text after parsing so literal user markup remains visible as text.
function recent_snippet_html($body, $limit = 240) {
	$remaining = $limit;
	$truncated = false;
	$text = function ($value) use (&$remaining, &$truncated) {
		$length = mb_strlen($value, 'UTF-8');
		if ($length > $remaining) {
			$value = mb_substr($value, 0, $remaining, 'UTF-8') . '…';
			$truncated = true;
		}
		$remaining -= min($length, $remaining);
		return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	};
	if (strpos($body, '<') === false)
		return $text(html_entity_decode($body, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

	$doc = new DOMDocument();
	if (!$doc->loadHTML('<meta http-equiv="Content-Type" content="text/html; charset=UTF-8"><body>' . $body . '</body>',
		LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))
		return '';
	$render = function ($node) use (&$render, &$truncated, $text) {
		if ($node instanceof DOMText)
			return $text($node->data);
		if (!($node instanceof DOMElement) || in_array($node->tagName, array('script', 'style', 'template'), true))
			return '';
		if ($node->tagName === 'br')
			return $text(' ');
		if ($node->tagName === 'math' && $node->hasAttribute('aria-label'))
			return $text($node->getAttribute('aria-label'));

		$html = '';
		foreach ($node->childNodes as $child) {
			$html .= $render($child);
			if ($truncated) break;
		}
		if ($html === '') return '';
		if (in_array($node->tagName, array('b', 'strong', 'i', 'em', 'u', 's', 'strike', 'del', 'code', 'sub', 'sup'), true))
			return '<' . $node->tagName . '>' . $html . '</' . $node->tagName . '>';
		if ($node->tagName === 'span') {
			$classes = array_intersect(array('spoiler', 'heading', 'quote'), preg_split('/\s+/', $node->getAttribute('class')));
			if ($classes)
				return '<span class="' . implode(' ', $classes) . '">' . $html . '</span>';
		}
		return $html;
	};
	return $render($doc->getElementsByTagName('body')->item(0));
}

function recent_is_image_thumb($thumb) {
	return is_string($thumb) && preg_match('/^[a-z0-9_-][a-z0-9_.-]*\.(?:jpe?g|gif|png|webp|avif)$/iD', $thumb);
}

// Called with the attachment's board open, so its thumbnail directory and file icons apply.
function recent_attachment_thumbs($files) {
	global $config;
	$thumbs = array();
	$attachments = json_decode((string)$files, true);
	if (!is_array($attachments)) return $thumbs;
	foreach ($attachments as $attachment) {
		if (empty($attachment['file']) || $attachment['file'] === 'deleted') continue;
		$thumb = $attachment['thumb'] ?? '';
		if ($thumb === 'deleted') continue;
		if ($thumb === 'spoiler') {
			$thumbs[] = array('url' => $config['root'] . $config['spoiler_image']);
		} elseif (recent_is_image_thumb($thumb)) {
			$thumbs[] = array('url' => nichan_media_url($config['uri_thumb'], $thumb));
		} else {
			$thumbs[] = array('url' => nichan_file_icon($attachment['file'], $config)['url'], 'file_icon' => true);
		}
	}
	return $thumbs;
}

// Called with the post's board open.
function recent_set_feed_links(&$post) {
	global $config, $board;
	$prefix = $config['root'] . $board['dir'] . $config['dir']['res'];
	$post['board_name'] = $board['name'];
	$thread = array('id' => $post['thread'] ?: $post['id'], 'slug' => (string)$post['thread_slug']);
	$post['link'] = $prefix . link_for($thread) . '#' . $post['id'];
	$post['thumbs'] = recent_attachment_thumbs($post['files']);
}

// Fetch another batch only if the front-page word filter hid too many posts in the first one.
function recent_feed_posts($boards, $limit) {
	$posts = array();
	if (!$boards || !$limit) return $posts;
	$batch = $limit * 2 + 5;
	$cursor = null;
	do {
		$parts = array();
		foreach ($boards as $b) {
			$uri = $b['uri'];
			$conds = array();
			if (nichan_board_bot_threads_only($uri)) {
				// On bot-only boards (/dead/), only human replies appear in "Нові дописи" — never bot OPs or automod stubs.
				$conds[] = "p.thread IS NOT NULL AND (p.capcode IS NULL OR p.capcode = '')";
			}
			if ($cursor !== null) {
				$op = strcmp($uri, $cursor['board']) > 0 ? '<=' : '<';
				$conds[] = sprintf('(p.time, p.id) %s (%d, %d)', $op, $cursor['time'], $cursor['id']);
			}
			$where = $conds ? ('WHERE ' . implode(' AND ', $conds)) : '';
			$parts[] = sprintf("(SELECT p.id, p.thread, p.time, p.body, p.body_nomarkup, p.files, p.subject,
				CASE WHEN p.thread IS NULL THEN p.subject ELSE op.subject END AS thread_subject,
				CASE WHEN p.thread IS NULL THEN p.slug ELSE op.slug END AS thread_slug, '%s' AS board
				FROM ``posts_%s`` p LEFT JOIN ``posts_%s`` op ON op.id = p.thread
				%s ORDER BY p.time DESC, p.id DESC LIMIT %d)", $uri, $uri, $uri, $where, $batch);
		}
		$result = query(implode(' UNION ALL ', $parts) . ' ORDER BY time DESC, id DESC, board LIMIT ' . $batch) or error(db_error());
		$count = 0;
		while ($post = $result->fetch(PDO::FETCH_ASSOC)) {
			$count++;
			$cursor = $post;
			if (nichan_front_blocked($post['subject'] . "\n" . $post['body_nomarkup'])) continue;
			if (nichan_front_blocked($post['thread_subject'])) $post['thread_subject'] = '';
			if ($post['body'] !== '') {
				$post['snippet_html'] = recent_snippet_html($post['body']);
				$post['classic_snippet'] = recent_snippet_html($post['body'], 80);
			} else {
				$post['snippet'] = _('(no comment)');
			}
			$posts[] = $post;
			if (count($posts) === $limit) return $posts;
		}
	} while ($count === $batch);
	return $posts;
}
