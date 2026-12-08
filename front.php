<?php
// Only active rankings take this route. An empty home is served directly by Apache.
$deadline = __DIR__ . '/tmp/front-popular-until';
$lock = fopen(__DIR__ . '/tmp/front-page.lock', 'c');
if (!$lock || !flock($lock, LOCK_SH))
	throw new RuntimeException('Could not read the home page');
try {
	$until = is_file($deadline) ? (int)file_get_contents($deadline) : null;
	if ($until !== null && $until <= time()) {
		flock($lock, LOCK_UN);
		require_once __DIR__ . '/inc/functions.php';
		rebuildTheme('recent', 'popular-expired');
		if (!flock($lock, LOCK_SH))
			throw new RuntimeException('Could not read the rebuilt home page');
		clearstatcache(true, $deadline);
		$until = is_file($deadline) ? (int)file_get_contents($deadline) : null;
	}
	$ttl = $until !== null ? max(0, min(86400, $until - time())) : 86400;
	$classic = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH)) === 'recent-classic.html';
	$file = __DIR__ . ($classic ? '/recent-classic.html' : '/recent.html');
	header('Content-Type: text/html; charset=utf-8');
	header('Cache-Control: public, max-age=0, s-maxage=' . $ttl . ', stale-while-revalidate=30, stale-if-error=3600');
	$mtime = @filemtime($file);
	$size = @filesize($file);
	if ($mtime !== false && $size !== false) {
		$etag = '"' . dechex($size) . '-' . dechex($mtime) . '"';
		header('ETag: ' . $etag);
		header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
		$inm = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim($_SERVER['HTTP_IF_NONE_MATCH']) : '';
		if ($inm !== '' && ($inm === $etag || $inm === 'W/' . $etag)) {
			http_response_code(304);
			return;
		}
		if ($inm === '' && !empty($_SERVER['HTTP_IF_MODIFIED_SINCE']) && ($ims = @strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE'])) !== false && $ims >= $mtime) {
			http_response_code(304);
			return;
		}
	}
	readfile($file);
} finally {
	fclose($lock);
}
