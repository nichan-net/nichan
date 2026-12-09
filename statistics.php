<?php
// Board speed and daily/hourly activity over the last 7 or 31 calendar days.
$stats = null;
if (isset($_GET['json'])) {
	require_once __DIR__ . '/inc/nichan-stats.php';
	$stats = nichan_stats_cached('speed', NICHAN_STATS_MAX_AGE, null);
}
if ($stats === null) {
	require_once __DIR__ . '/inc/functions.php';
	$stats = nichan_stats();
}

// statistics.php?json=1: fresh numbers for the static pages (front page table, board footers),
// filled in by js/nichan.js after the page loads, so they don't wait for the next rebuild.
if (isset($_GET['json'])) {
	$json = json_encode(nichan_stats_public_payload($stats));
	// (the numbers themselves are cached for 5 minutes, see nichan_stats())
	header('Content-Type: application/json; charset=utf-8');
	header('Cache-Control: public, max-age=60, s-maxage=120');
	echo $json;
	exit;
}

header('Cache-Control: no-cache');
$selected = isset($_GET['board']) && is_string($_GET['board']) && isset($stats['boards'][$_GET['board']]) ? $_GET['board'] : false;
$period = ($_GET['days'] ?? '') === '31' ? 31 : 7;

// Colour follows the board (fixed order of the public boards), never its rank or visibility.
// Validated categorical palette (dark surface); boards past the 8th share a neutral grey.
$palette = array('#3987e5', '#d95926', '#199e70', '#c98500', '#d55181', '#008300', '#9085e9', '#e66767');
$series = array();
$i = 0;
foreach ($stats['boards'] as $uri => $b) {
	$series[] = array(
		'uri' => $uri,
		'title' => $b['title'],
		'color' => isset($palette[$i]) ? $palette[$i] : '#8a8a8a',
		'daily' => array_values($b['daily']),
		'hourly' => $stats['hourly'][$uri],
	);
	$i++;
}
$days = array_map(function ($d) { return date('d.m.Y', strtotime($d)); }, $stats['days']);
$timezone = date_default_timezone_get();
$zone_label = in_array($timezone, array('Europe/Kiev', 'Europe/Kyiv'), true) ? 'київський час' : $timezone;
$totals = nichan_site_totals(nichan_front_excluded());

ob_start();
?>
<style>
	.nichan-stats { max-width: 1100px; margin: 0 auto; padding: 0 8px; }
	.nichan-stats h2 { margin: 1.2em 0 .4em; }
	table.nichan-speed, table.nichan-daily { border-collapse: collapse; margin: 0 auto; }
	table.nichan-speed td, table.nichan-speed th, table.nichan-daily td, table.nichan-daily th { border: 1px solid; border-color: inherit; padding: 3px 8px; }
	table.nichan-speed td:not(:first-child), table.nichan-daily td { text-align: center; }
	table.nichan-speed tfoot td { font-weight: bold; border-top-width: 2px; }
	.nichan-table-scroll { overflow-x: auto; }
	.nichan-chart { position: relative; }
	.nichan-chart svg { width: 100%; height: auto; display: block; }
	.nichan-chart .grid { stroke: currentColor; stroke-opacity: .12; }
	.nichan-chart .baseline { stroke: currentColor; stroke-opacity: .4; }
	.nichan-chart .axis { fill: currentColor; fill-opacity: .8; font: 11px sans-serif; }
	.nichan-chart .col-hit { fill: transparent; }
	.nichan-chart .col.active .col-hit { fill: currentColor; fill-opacity: .09; }
	.nichan-tip { position: absolute; pointer-events: none; display: none; min-width: 120px; padding: 6px 9px; font-size: 12px;
		background: rgba(20, 20, 20, .95); color: #eee; border: 1px solid rgba(128, 128, 128, .6); border-radius: 4px; z-index: 5; }
	.nichan-tip .row { display: flex; justify-content: space-between; gap: 14px; }
	.nichan-tip i { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin-right: 5px; }
	.nichan-stats-summary { display:grid; grid-template-columns:minmax(0,1fr) auto; align-items:baseline; gap:1em; }
	.nichan-period { display:inline-flex; gap:2px; white-space:nowrap; }
	.nichan-period a { padding:.3em .65em; border:1px solid transparent; border-radius:3px; }
	.nichan-period a[aria-current="true"] { border-color:currentColor; color:inherit; font-weight:bold; text-decoration:none; }
	.nichan-legend { display: flex; flex-wrap: wrap; gap: 6px 8px; justify-content: center; margin: 10px 0 4px; padding: 0; list-style: none; }
	.nichan-legend button { font: inherit; cursor: pointer; background: transparent; color: inherit; border: 1px solid rgba(128, 128, 128, .5);
		border-radius: 14px; padding: 4px 10px; display: inline-flex; align-items: center; gap: 6px; }
	.nichan-legend button i { width: 11px; height: 11px; border-radius: 3px; display: inline-block; }
	.nichan-legend button[aria-pressed="false"] { opacity: .45; text-decoration: line-through; }
	.nichan-legend button[aria-pressed="false"] i { background: transparent !important; outline: 1px solid currentColor; }
	.nichan-legend-actions { text-align: center; font-size: 90%; }
	.nichan-legend-actions button { font:inherit; color:inherit; background:transparent; border:0; padding:.2em; text-decoration:underline; cursor:pointer; }
	.nichan-stats-updated { text-align:center; }
	.nichan-stats-updated [role="status"] { display:block; }
	@media (max-width: 600px) {
		table.nichan-speed { font-size: 90%; }
		table.nichan-speed td, table.nichan-speed th { padding: 2px 4px; }
	}
</style>
<div class="nichan-stats">
	<div class="nichan-stats-summary">
		<p>Усього повідомлень: <strong><?= number_format($totals['total_posts']) ?></strong> · Унікальних дописувачів: <?= number_format($totals['unique_posters']) ?> · Активного контенту: <?= format_bytes($totals['active_content']) ?></p>
		<nav class="nichan-period" aria-label="Період графіків">
			<?php foreach (array(7 => '7 днів', 31 => '31 день') as $length => $label): ?>
			<a href="?<?= htmlspecialchars(http_build_query($selected ? array('board' => $selected, 'days' => $length) : array('days' => $length))) ?>" data-days="<?= $length ?>"<?= $period === $length ? ' aria-current="true"' : '' ?>><?= $label ?></a>
			<?php endforeach; ?>
		</nav>
	</div>
	<p class="nichan-online" style="display:none">Зараз на сайті: <strong data-online="site"></strong>. За останні 24 години: <strong data-online="site24"></strong></p>

	<h2>Кількість дописів</h2>
	<div id="nichan-chart" class="nichan-chart" role="group" aria-label="Дописів за день">
		<noscript><p>Графік потребує JavaScript; ті самі числа є в таблиці нижче.</p></noscript>
		<div class="nichan-tip"></div>
	</div>
	<h2>Активні години</h2>
	<div id="nichan-hours" class="nichan-chart" role="group" aria-label="Дописів за годинами доби (<?= htmlspecialchars($zone_label) ?>)">
		<div class="nichan-tip"></div>
		<noscript>
			<dl><?php for ($h = 0; $h < 24; $h++): ?>
				<dt><?= sprintf('%02d:00–%02d:59', $h, $h) ?></dt>
				<dd><?= $selected ? $stats['hourly'][$selected][$period][$h] : array_sum(array_column(array_column($stats['hourly'], $period), $h)) ?></dd>
			<?php endfor; ?></dl>
		</noscript>
	</div>
	<ul class="nichan-legend" id="nichan-legend"></ul>
	<p class="nichan-legend-actions"><button type="button" id="nichan-all">показати всі</button> · <button type="button" id="nichan-none">сховати всі</button></p>
	<p class="nichan-stats-updated unimportant">
		Останнє оновлення — <time datetime="<?= date('c', $stats['generated']) ?>"><?= date('d.m.Y H:i', $stats['generated']) ?></time> (<?= htmlspecialchars($zone_label) ?>).
		<span id="nichan-hours-note" role="status"></span>
	</p>

	<h2>Швидкість зараз</h2>
	<div class="nichan-table-scroll"><?= nichan_stats_speed_table($stats) ?></div>
	<details>
		<summary>Кількість повідомлень по днях</summary>
		<div class="nichan-table-scroll">
		<table class="nichan-daily">
			<tr><th>День</th><?php foreach ($series as $s): ?><th>/<?= htmlspecialchars($s['uri']) ?>/</th><?php endforeach; ?><th>Усього</th></tr>
			<?php foreach (array_reverse(array_keys($days)) as $d): ?>
			<tr data-day="<?= $d ?>"<?= $d < count($days) - $period ? ' hidden' : '' ?>><td><?= substr($days[$d], 0, 5) ?></td><?php $sum = 0; foreach ($series as $s): $sum += $s['daily'][$d]; ?><td><?= $s['daily'][$d] ?></td><?php endforeach; ?><td><b><?= $sum ?></b></td></tr>
			<?php endforeach; ?>
		</table>
		</div>
	</details>
</div>
<script>
(function () {
	var series = <?= json_encode($series, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
	var days = <?= json_encode($days) ?>;
	var period = <?= $period ?>;
	var selected = <?= json_encode($selected, JSON_HEX_TAG) ?>;
	var on = {};
	series.forEach(function (s) { on[s.uri] = !selected || s.uri === selected; });

	var dayChart = document.getElementById('nichan-chart'), hourChart = document.getElementById('nichan-hours');
	var legend = document.getElementById('nichan-legend');
	var NS = 'http://www.w3.org/2000/svg';
	var hours = [];
	for (var h = 0; h < 24; h++) hours.push(('0' + h).slice(-2));

	function el(name, attrs, parent) {
		var e = document.createElementNS(NS, name);
		for (var k in attrs) e.setAttribute(k, attrs[k]);
		if (parent) parent.appendChild(e);
		return e;
	}
	function niceStep(max) {
		var step = Math.pow(10, Math.floor(Math.log(Math.max(1, max)) / Math.LN10));
		var m = [1, 2, 2.5, 5, 10];
		for (var i = 0; i < m.length; i++) if (step * m[i] * 4 >= max) return step * m[i];
		return step * 10;
	}

	function drawChart(box, labels, visible, hourly) {
		var tip = box.querySelector('.nichan-tip');
		tip.style.display = 'none';
		var old = box.querySelector('svg');
		if (old) box.removeChild(old);
		function value(s, index) {
			return hourly ? s.hourly[period][index] : s.daily[days.length - period + index];
		}
		var totals = labels.map(function (_, index) { return visible.reduce(function (a, s) { return a + value(s, index); }, 0); });
		var max = Math.max.apply(null, totals.concat([1]));
		var step = Math.max(1, Math.ceil(niceStep(max))), top = Math.ceil(max / step) * step;
		var W = Math.max(240, box.clientWidth), H = hourly ? 150 : Math.min(260, Math.max(180, W * .3));
		var L = 14 + String(top).length * 7, R = 10, T = 12, B = 24;
		var pw = W - L - R, ph = H - T - B, slot = pw / labels.length;
		var svg = el('svg', {viewBox: '0 0 ' + W + ' ' + H});
		box.insertBefore(svg, tip);

		for (var v = 0; v <= top; v += step) {
			var gy = T + ph - v / top * ph;
			el('line', {'class': 'grid', x1: L, x2: W - R, y1: gy, y2: gy}, svg);
			el('text', {'class': 'axis', x: L - 6, y: gy + 4, 'text-anchor': 'end'}, svg).textContent = v;
		}

		labels.forEach(function (label, d) {
			var title = hourly ? label + ':00–' + label + ':59' : label;
			var g = el('g', {'class': 'col', tabindex: d === 0 ? 0 : -1, role: 'img',
				'aria-label': title + ' · дописів: ' + totals[d]}, svg);
			var x = L + d * slot;
			el('rect', {'class': 'col-hit', x: x, y: T, width: slot, height: ph}, g);
			var segs = visible.filter(function (s) { return value(s, d) > 0; });
			var barX = Math.round(x);
			var barWidth = Math.round(L + (d + 1) * slot) - barX - 1;
			var bottom = T + ph;
			segs.forEach(function (s) {
				var height = value(s, d) / top * ph;
				bottom -= height;
				el('rect', {fill: s.color, x: barX, y: bottom, width: barWidth, height: height}, g);
			});
			var tick = hourly ? (W < 600 ? 3 : 2) : (period === 7 ? 1 : 5);
			if (d % tick === 0)
				el('text', {'class': 'axis', x: x + slot / 2, y: H - 7, 'text-anchor': 'middle'}, svg).textContent = hourly ? label : label.slice(0, 5);

			function show() {
				hide();
				g.classList.add('active');
				tip.textContent = '';
				var heading = document.createElement('b');
				heading.textContent = title + ' · дописів: ' + totals[d];
				tip.appendChild(heading);
				segs.forEach(function (s) {
					var row = document.createElement('div'), board = document.createElement('span'), swatch = document.createElement('i');
					row.className = 'row';
					swatch.style.background = s.color;
					board.appendChild(swatch);
					board.appendChild(document.createTextNode('/' + s.uri + '/'));
					row.appendChild(board);
					row.appendChild(document.createTextNode(value(s, d)));
					tip.appendChild(row);
				});
				tip.style.display = 'block';
				tip.style.left = Math.max(0, Math.min(box.clientWidth - tip.offsetWidth, L + (d + .5) * slot - tip.offsetWidth / 2)) + 'px';
				tip.style.top = '0';
			}
			g.addEventListener('mouseenter', show);
			g.addEventListener('mouseleave', hide);
			g.addEventListener('click', show);
			g.addEventListener('focus', show);
			g.addEventListener('blur', hide);
			g.addEventListener('keydown', function (e) {
				if (e.key === 'Escape') hide();
				if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
				e.preventDefault();
				var next = Math.max(0, Math.min(labels.length - 1, d + (e.key === 'ArrowLeft' ? -1 : 1)));
				var cols = svg.querySelectorAll('.col');
				g.setAttribute('tabindex', -1);
				cols[next].setAttribute('tabindex', 0);
				cols[next].focus();
			});
		});
		el('line', {'class': 'baseline', x1: L, x2: W - R, y1: T + ph, y2: T + ph}, svg);
		return totals;

		function hide() {
			tip.style.display = 'none';
			var active = svg.querySelector('.col.active');
			if (active) active.classList.remove('active');
		}
	}

	function draw() {
		var visible = series.filter(function (s) { return on[s.uri]; });
		drawChart(dayChart, days.slice(-period), visible, false);
		var counts = drawChart(hourChart, hours, visible, true);
		var peak = Math.max.apply(null, counts), note = '';
		if (!visible.length) note = 'Вибери хоча б одну дошку.';
		else if (!peak) note = 'За цей період на вибраних дошках немає дописів.';
		else {
			var busiest = hours.filter(function (_, index) { return counts[index] === peak; });
			if (busiest.length <= 3)
				note = 'Пік активності — ' + busiest.map(function (h) { return h + ':00–' + h + ':59'; }).join(', ') +
					' · ' + (busiest.length > 1 ? 'дописів у кожну годину: ' : 'дописів: ') + peak + '.';
		}
		document.getElementById('nichan-hours-note').textContent = note;
	}

	series.forEach(function (s) {
		var li = document.createElement('li'), btn = document.createElement('button');
		btn.type = 'button';
		btn.innerHTML = '<i style="background:' + s.color + '"></i>/' + s.uri + '/ – ' + s.title.replace(/</g, '&lt;') +
			' <span class="unimportant"></span>';
		btn.setAttribute('aria-pressed', on[s.uri] ? 'true' : 'false');
		btn.addEventListener('click', function () {
			on[s.uri] = !on[s.uri];
			btn.setAttribute('aria-pressed', on[s.uri] ? 'true' : 'false');
			draw();
		});
		li.appendChild(btn);
		legend.appendChild(li);
	});
	function setAll(v) {
		series.forEach(function (s) { on[s.uri] = v; });
		Array.prototype.forEach.call(legend.querySelectorAll('button'), function (b) { b.setAttribute('aria-pressed', v ? 'true' : 'false'); });
		draw();
	}
	document.getElementById('nichan-all').addEventListener('click', function () { setAll(true); });
	document.getElementById('nichan-none').addEventListener('click', function () { setAll(false); });
	var links = document.querySelectorAll('.nichan-period a');
	function updatePeriod() {
		Array.prototype.forEach.call(links, function (a) {
			if (Number(a.dataset.days) === period) a.setAttribute('aria-current', 'true');
			else a.removeAttribute('aria-current');
		});
		Array.prototype.forEach.call(legend.querySelectorAll('.unimportant'), function (span, i) {
			var count = series[i].daily.slice(-period).reduce(function (a, b) { return a + b; }, 0);
			span.textContent = '(' + count + ')';
		});
		Array.prototype.forEach.call(document.querySelectorAll('.nichan-daily tr[data-day]'), function (tr) {
			tr.hidden = Number(tr.dataset.day) < days.length - period;
		});
		draw();
	}
	Array.prototype.forEach.call(links, function (a) {
		a.addEventListener('click', function (e) {
			if (e.button !== 0 || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
			e.preventDefault();
			period = Number(a.dataset.days);
			history.replaceState(null, '', a.href);
			updatePeriod();
		});
	});
	updatePeriod();
	if (window.ResizeObserver) {
		var chartWidth = dayChart.clientWidth;
		new ResizeObserver(function () {
			if (chartWidth === dayChart.clientWidth) return;
			chartWidth = dayChart.clientWidth;
			draw();
		}).observe(dayChart);
	}
})();
</script>
<?php
$body = ob_get_clean();

echo Element('portal.html', array(
	'portal_section' => 'statistics',
	'config' => $config,
	'title' => 'Статистика',
	'meta_description' => 'Статистика активності дошок, швидкість постингу та кількість повідомлень на ' . $config['nichan_site']['name'] . '.',
	'canonical_url' => rtrim($config['nichan_public_url'], '/') . $config['root'] . 'statistics.php',
	'body' => $body,
));
