<?php
// Recalculate the IP flag of one opening post or reply. Run from the installed site.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$usage = "php tools/reflag-post.php BOARD POST [--from=BOARD] [--dry-run]\n";
if ($argc < 3 || !preg_match('/^\w{1,58}$/D', $argv[1]) ||
		!filter_var($argv[2], FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)))) {
	fwrite(STDERR, $usage);
	exit(1);
}
$uri = $argv[1];
$post_id = (int)$argv[2];
$from = null;
$dry_run = false;
foreach (array_slice($argv, 3) as $arg) {
	if ($arg === '--dry-run') $dry_run = true;
	elseif (preg_match('/^--from=(\w{1,58})$/D', $arg, $match)) $from = $match[1];
	else { fwrite(STDERR, $usage); exit(1); }
}

require __DIR__ . '/inc/cli.php';
if (!openBoard($from ?? $uri)) { fwrite(STDERR, "Дошку не знайдено.\n"); exit(1); }
$origin = nichan_flag_origin();
if ($from !== null && $from !== $uri && !openBoard($uri)) { fwrite(STDERR, "Дошку не знайдено.\n"); exit(1); }

$query = prepare(sprintf('SELECT thread, body_nomarkup, ip FROM ``posts_%s`` WHERE id = :id', $uri));
$query->execute(array('id' => $post_id)) or error(db_error($query));
$row = $query->fetch(PDO::FETCH_ASSOC);
if (!$row) { fwrite(STDERR, "Допис не знайдено.\n"); exit(1); }
$body = $row['body_nomarkup'];
if ($body === null) { fwrite(STDERR, "Вихідний текст допису недоступний.\n"); exit(1); }
$before = extract_modifiers($body);
if ($from === null && $origin['optional'] && empty($before['flag']) && empty($before['nichan flag choice'])) {
	fwrite(STDERR, "На цій дошці можна приховати прапорець. Якщо допис перенесено, вкажіть вихідну дошку через --from=BOARD.\n");
	exit(1);
}
$updated = nichan_reflag_body($body, $row['ip'], $origin);
$after = extract_modifiers($updated);
echo "/$uri/ №$post_id  ", $before['flag'] ?? 'без прапорця', ' → ', $after['flag'] ?? 'без прапорця', "\n";
if (($after['nichan flag choice'] ?? '') === 'hidden') echo "Прапорець приховано.\n";
elseif (($after['nichan flag choice'] ?? '') === 'custom') echo "Збережено вибраний автором прапорець.\n";
elseif (empty($config['country_flags'])) echo "На цій дошці геолокацію вимкнено.\n";
elseif (empty($after['flag'])) echo "За збереженою IP-адресою країну визначити не вдалося.\n";
if ($dry_run) { echo "Попередній перегляд.\n"; exit; }
if ($body !== $updated) {
	$query = prepare(sprintf('UPDATE ``posts_%s`` SET body_nomarkup = :updated
		WHERE id = :id AND BINARY body_nomarkup = :original AND ip <=> :ip', $uri));
	$query->execute(array('updated' => $updated, 'id' => $post_id, 'original' => $body, 'ip' => $row['ip'])) or error(db_error($query));
	if ($query->rowCount() !== 1) { fwrite(STDERR, "Допис змінився. Запустіть команду ще раз.\n"); exit(1); }
}
// Rebuild even on a retry after an interrupted page generation.
buildThread((int)($row['thread'] ?: $post_id));
buildIndex();
rebuildThemes('post', $uri);
echo "Сторінки оновлено.\n";
