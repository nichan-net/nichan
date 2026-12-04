<?php
// "Page not found". .htaccess sends every missing file here.
http_response_code(404);

// Missing images, scripts etc. get a short answer: no point in rendering a whole page for them.
$path = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);
if (preg_match('/\.(jpe?g|png|gif|webp|webm|mp4|mp3|ogg|svg|ico|css|js|json|map|woff2?|ttf|txt|xml)$/i', $path)) {
	header('Content-Type: text/plain; charset=utf-8');
	echo "404 Not Found\n";
	exit;
}

header('Cache-Control: no-store');
require_once __DIR__ . '/inc/functions.php';
require_once __DIR__ . '/inc/nichan-front-feed.php';

$pictures = array();
foreach (glob(__DIR__ . '/images/404/*') ?: array() as $file) {
	if (is_file($file) && preg_match('/\.(?:png|jpe?g|gif|webp|avif)$/iD', $file))
		$pictures[] = basename($file);
}

$front = nichan_front_settings();
$eligible = array_filter(nichan_boards_for(false), static function ($b) use ($front) {
	return !in_array($b['uri'], $front['exclude'], true);
});
// A changed board, deletion or new word filter invalidates the previous public preview immediately.
$activity = array();
foreach ($eligible as $b) $activity[$b['uri']] = nichan_board_activity_revision($b['uri']);
$revision = hash('sha256', serialize(array($activity, $front['words'], $config['root'], $config['locale'])));
$feed = nichan_stats_cached('404-feed', 60, static function () use ($eligible) {
	global $board;
	$posts = recent_feed_posts($eligible, 5);
	$by_board = array();
	foreach ($posts as $i => $post) $by_board[$post['board']][] = $i;
	foreach ($by_board as $uri => $indices) {
		if (!openBoard($uri)) {
			foreach ($indices as $i) unset($posts[$i]);
			continue;
		}
		foreach ($indices as $i) {
			recent_set_feed_links($posts[$i]);
			unset($posts[$i]['body'], $posts[$i]['body_nomarkup'], $posts[$i]['files'], $posts[$i]['classic_snippet']);
		}
	}
	if ($by_board) {
		$board = false;
		loadConfig();
		nichan_apply_site_settings();
	}
	return array('posts' => array_values($posts));
}, false, $revision);

echo Element('404.html', array(
	'config' => $config, 'portal_section' => 'not-found',
	'title' => nichan_t('404 - Nothing found'),
	'picture' => $pictures ? $config['root'] . 'images/404/' . rawurlencode($pictures[array_rand($pictures)]) : '',
	'recent_posts' => $feed['posts'],
));
