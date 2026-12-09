/*
 * nichan-dm.js - demotivator and meme maker for /demotivator/ and the inline popup on posts.
 * Everything happens on a canvas in the browser; long texts are wrapped onto new lines and
 * shrunk until they fit.
 */
(function () {
	'use strict';

	var DEFAULTS = {
		title: 'Демотиватор або мем',
		modeLegend: 'Що зробити',
		demotivator: 'Демотиватор',
		meme: 'Мем',
		dmTitle: 'Заголовок',
		dmTitlePh: 'ЗАГОЛОВОК',
		dmSubtitle: 'Підпис',
		dmSubtitlePh: 'Дрібніший текст під заголовком',
		memeTop: 'Текст зверху',
		memeBottom: 'Текст знизу',
		watermark: 'підпис «%s»',
		loading: 'Завантаження…',
		empty: "Тут з'явиться результат",
		loadError: 'Не вдалося відкрити цю картинку.',
		attach: 'Прикріпити до допису',
		save: 'Зберегти картинку',
		copy: 'Копіювати',
		copied: 'Скопійовано',
		copyError: 'Браузер не дозволив скопіювати картинку.',
		close: 'Закрити'
	};

	function labels() {
		var src = (window.nichanI18n && window.nichanI18n.dm) || {};
		var out = {};
		Object.keys(DEFAULTS).forEach(function (k) { out[k] = src[k] || DEFAULTS[k]; });
		return out;
	}

	function esc(s) {
		return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
	}

	function pageBackground() {
		var els = [document.body, document.documentElement];
		for (var i = 0; i < els.length; i++) {
			if (!els[i]) continue;
			var c = getComputedStyle(els[i]).backgroundColor;
			if (c && c !== 'transparent' && !/rgba\(.*,\s*0\)$/.test(c)) return c;
		}
		return '#fff';
	}

	var SERIF = function (s) { return 'bold ' + s + 'px "Times New Roman", Times, "Liberation Serif", "Noto Serif", Georgia, serif'; };
	var SANS = function (s) { return s + 'px Arial, "Helvetica Neue", "Liberation Sans", "Noto Sans", sans-serif'; };
	var IMPACT = function (s) { return '700 ' + s + 'px NichanImpact, Impact, "Arial Black", sans-serif'; };

	function ensureModalStyles() {
		if (document.getElementById('nichan-dm-styles')) return;
		var root = window.configRoot || '/';
		var style = document.createElement('style');
		style.id = 'nichan-dm-styles';
		style.textContent =
			"@font-face { font-family: 'NichanImpact'; font-weight: 200 700; font-display: block; src: local('Impact'), local('Impact Regular'), url(" + root + "stylesheets/fonts/oswald-cyrillic-ext.woff2) format('woff2'); unicode-range: U+0460-052F, U+1C80-1C8A, U+20B4, U+2DE0-2DFF, U+A640-A69F, U+FE2E-FE2F; }\n" +
			"@font-face { font-family: 'NichanImpact'; font-weight: 200 700; font-display: block; src: local('Impact'), local('Impact Regular'), url(" + root + "stylesheets/fonts/oswald-cyrillic.woff2) format('woff2'); unicode-range: U+0301, U+0400-045F, U+0490-0491, U+04B0-04B1, U+2116; }\n" +
			"@font-face { font-family: 'NichanImpact'; font-weight: 200 700; font-display: block; src: local('Impact'), local('Impact Regular'), url(" + root + "stylesheets/fonts/oswald-latin-ext.woff2) format('woff2'); unicode-range: U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF; }\n" +
			"@font-face { font-family: 'NichanImpact'; font-weight: 200 700; font-display: block; src: local('Impact'), local('Impact Regular'), url(" + root + "stylesheets/fonts/oswald-latin.woff2) format('woff2'); unicode-range: U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD; }\n" +
			'html.nichan-dm-open { overflow: hidden; }\n' +
			'.nichan-dm-overlay { position: fixed; inset: 0; z-index: 5600; background: rgba(0, 0, 0, .55); display: flex; align-items: center; justify-content: center; padding: 12px; box-sizing: border-box; }\n' +
			'.nichan-dm-modal { --dm-line: rgba(128, 128, 128, .45); width: 960px; max-width: 100%; max-height: calc(100vh - 24px); display: flex; flex-direction: column; text-align: left; border: 1px solid var(--dm-line); border-radius: 6px; box-shadow: 0 6px 30px rgba(0, 0, 0, .5); background: var(--dm-bg, #fff); overflow: hidden; }\n' +
			'.nichan-dm-head { position: relative; flex: none; padding: 9px 36px 8px 14px; border-bottom: 1px solid var(--dm-line); font-weight: bold; font-size: 1.1em; }\n' +
			'.nichan-dm-close { position: absolute; right: 8px; top: 4px; border: 0; background: transparent; color: inherit; font-size: 22px; line-height: 1; padding: 2px 6px; cursor: pointer; opacity: .75; }\n' +
			'.nichan-dm-close:hover { opacity: 1; }\n' +
			'.nichan-dm-body { flex: 1; overflow-y: auto; padding: 12px 14px 14px; }\n' +
			'.nichan-dm-modal .dm { max-width: none; margin: 0; padding: 0; }\n' +
			'.nichan-dm-modal .dm-grid { display: grid; grid-template-columns: minmax(240px, 320px) 1fr; gap: 16px; align-items: start; }\n' +
			'.nichan-dm-modal .dm fieldset { margin: 0 0 10px; border: 1px solid var(--dm-line); border-radius: 4px; padding: 8px 10px 10px; background: none; }\n' +
			'.nichan-dm-modal .dm legend { padding: 0 4px; }\n' +
			'.nichan-dm-modal .dm label.block { display: block; margin: 6px 0 2px; font-weight: bold; }\n' +
			'.nichan-dm-modal .dm input[type="text"], .nichan-dm-modal .dm textarea { width: 100%; box-sizing: border-box; font-size: 15px; }\n' +
			'.nichan-dm-modal .dm textarea { min-height: 3.2em; resize: vertical; }\n' +
			'.nichan-dm-modal .dm-modes { display: flex; gap: 6px; }\n' +
			'.nichan-dm-modal .dm-modes label { flex: 1; text-align: center; cursor: pointer; padding: 6px; border: 1px solid rgba(128,128,128,.6); border-radius: 4px; }\n' +
			'.nichan-dm-modal .dm-modes input { position: absolute; opacity: 0; pointer-events: none; }\n' +
			'.nichan-dm-modal .dm-modes input:checked + span { font-weight: bold; text-decoration: underline; }\n' +
			'.nichan-dm-modal .dm-preview { text-align: center; }\n' +
			'.nichan-dm-modal .dm-preview canvas { max-width: 100%; max-height: 62vh; width: auto; height: auto; box-shadow: 0 2px 8px rgba(0,0,0,.4); }\n' +
			'.nichan-dm-modal .dm-empty { padding: 60px 10px; border: 1px dashed rgba(128,128,128,.5); border-radius: 6px; }\n' +
			'.nichan-dm-modal .dm-actions { margin-top: 10px; display: flex; flex-wrap: wrap; gap: 8px; justify-content: center; }\n' +
			'.nichan-dm-modal .dm-actions button { font-size: 14px; padding: 6px 14px; cursor: pointer; }\n' +
			'.nichan-dm-modal .dm-attach-btn { font-weight: bold; }\n' +
			'.nichan-dm-modal .dm [hidden] { display: none !important; }\n' +
			'@media (max-width: 720px) { .nichan-dm-overlay { padding: 0; align-items: stretch; } .nichan-dm-modal { width: 100%; max-height: 100%; border-radius: 0; } .nichan-dm-modal .dm-grid { grid-template-columns: 1fr; } .nichan-dm-modal .dm-preview canvas { max-height: 50vh; } }\n';
		document.head.appendChild(style);
	}

	function cleanStem(name) {
		return String(name || 'nichan').replace(/^.*[\\/]/, '').replace(/\.[^.]+$/, '').slice(0, 40) || 'nichan';
	}

	function mount(els, options) {
		options = options || {};
		var L = labels();
		var canvas = els.canvas;
		var ctx = canvas.getContext('2d');
		var img = null;
		var objectUrl = null;
		var fileName = cleanStem(options.fileName);
		var destroyed = false;

		function mode() {
			var checked = els.form.querySelector('input[type="radio"]:checked');
			return checked ? checked.value : 'demotivator';
		}

		function revokeObjectUrl() {
			if (objectUrl) { URL.revokeObjectURL(objectUrl); objectUrl = null; }
		}

		/* ---------- loading the picture ---------- */

		function loadFile(file) {
			if (!file || !/^image\//.test(file.type)) return;
			fileName = cleanStem(file.name);
			var url = URL.createObjectURL(file);
			var im = new Image();
			im.onload = function () {
				if (destroyed) { URL.revokeObjectURL(url); return; }
				revokeObjectUrl();
				objectUrl = url;
				img = im;
				if (els.dropText) {
					els.dropText.textContent = (file.name || 'картинка') + ' — ' + im.naturalWidth + '×' + im.naturalHeight + ' (натисніть, щоб замінити)';
				}
				render(true);
			};
			im.onerror = function () {
				URL.revokeObjectURL(url);
				if (!destroyed) alert(L.loadError);
			};
			im.src = url;
		}

		function loadUrl(url, suggestedName) {
			if (!url) return;
			if (suggestedName) fileName = cleanStem(suggestedName);
			img = null;
			canvas.hidden = true;
			if (els.actions) els.actions.hidden = true;
			if (els.empty) {
				els.empty.textContent = L.loading;
				els.empty.hidden = false;
			}
			var im = new Image();
			var sameOrigin = false;
			try { sameOrigin = new URL(url, location.href).origin === location.origin; } catch (e) {}
			if (!sameOrigin) im.crossOrigin = 'anonymous';
			im.onload = function () {
				if (destroyed) return;
				revokeObjectUrl();
				img = im;
				render(true);
			};
			im.onerror = function () {
				if (destroyed) return;
				if (els.empty) {
					els.empty.textContent = L.loadError;
					els.empty.hidden = false;
				}
			};
			im.src = url;
		}

		if (els.file) {
			els.file.addEventListener('change', function () { loadFile(this.files[0]); });
		}
		if (els.drop) {
			['dragenter', 'dragover'].forEach(function (ev) {
				els.drop.addEventListener(ev, function (e) { e.preventDefault(); els.drop.classList.add('over'); });
			});
			['dragleave', 'drop'].forEach(function (ev) {
				els.drop.addEventListener(ev, function (e) { e.preventDefault(); els.drop.classList.remove('over'); });
			});
			els.drop.addEventListener('drop', function (e) { loadFile(e.dataTransfer.files[0]); });
		}

		var onPaste = null;
		if (options.listenPaste) {
			onPaste = function (e) {
				var items = (e.clipboardData || {}).items || [];
				for (var i = 0; i < items.length; i++) {
					if (items[i].type.indexOf('image/') === 0) {
						loadFile(items[i].getAsFile());
						e.preventDefault();
						return;
					}
				}
			};
			document.addEventListener('paste', onPaste);
		}

		/* ---------- text layout ---------- */

		// Splits text into lines no wider than maxWidth (explicit line breaks are kept). If a single
		// word is wider than maxWidth, returns null so the caller can try a smaller font.
		function wrap(text, maxWidth) {
			var lines = [];
			var paragraphs = String(text).replace(/\r/g, '').split('\n');
			for (var p = 0; p < paragraphs.length; p++) {
				var words = paragraphs[p].split(/\s+/).filter(Boolean), line = '';
				if (!words.length) { lines.push(''); continue; }
				for (var i = 0; i < words.length; i++) {
					if (ctx.measureText(words[i]).width > maxWidth) return null;
					var test = line ? line + ' ' + words[i] : words[i];
					if (ctx.measureText(test).width > maxWidth && line) {
						lines.push(line);
						line = words[i];
					} else {
						line = test;
					}
				}
				lines.push(line);
			}
			while (lines.length && lines[lines.length - 1] === '') lines.pop();
			return lines;
		}

		// Largest font size (from `size` down to `min`) at which the text wraps into at most maxLines
		// lines of maxWidth and fits into maxHeight.
		function fit(text, font, size, min, maxWidth, maxLines, maxHeight, lineHeight) {
			for (var s = size; s >= min; s = Math.floor(s * 0.92)) {
				ctx.font = font(s);
				var lines = wrap(text, maxWidth);
				if (lines && lines.length <= maxLines && lines.length * s * lineHeight <= maxHeight)
					return { size: s, lines: lines };
			}
			ctx.font = font(min);
			return { size: min, lines: wrap(text, maxWidth) || hardWrap(text, maxWidth) };
		}

		// Last resort for very long "words" (links, keyboard mashing): break them anywhere.
		function hardWrap(text, maxWidth) {
			var lines = [], line = '';
			String(text).replace(/\s+/g, ' ').split('').forEach(function (ch) {
				if (ctx.measureText(line + ch).width > maxWidth && line) { lines.push(line); line = ch.trim(); }
				else line += ch;
			});
			if (line) lines.push(line);
			return lines;
		}

		/* ---------- demotivator ---------- */

		function drawDemotivator() {
			var iw = Math.min(img.naturalWidth, 800);
			if (iw < 360) iw = Math.min(360, img.naturalWidth * 3);
			var ih = Math.round(img.naturalHeight * iw / img.naturalWidth);
			var pad = Math.max(40, Math.round(iw * 0.1));
			var W = iw + pad * 2, textW = W - pad;
			var title = els.title.value.trim(), sub = els.subtitle.value.trim();

			var t = title ? fit(title, SERIF, Math.round(iw * 0.1), 14, textW, 4, iw * 0.6, 1.15) : { size: 0, lines: [] };
			var s = sub ? fit(sub, SANS, Math.round(iw * 0.045), 11, textW, 6, iw * 0.5, 1.3) : { size: 0, lines: [] };
			var titleH = t.lines.length * t.size * 1.15, subH = s.lines.length * s.size * 1.3;
			var gap = Math.round(pad * 0.45);
			var H = Math.round(pad + ih + gap + titleH + (subH ? gap * 0.4 + subH : 0) + pad * 0.7);

			canvas.width = W;
			canvas.height = H;
			ctx.fillStyle = '#000';
			ctx.fillRect(0, 0, W, H);
			ctx.drawImage(img, pad, pad, iw, ih);
			// the classic thin white frame around the picture
			var off = Math.max(4, Math.round(iw * 0.008)), lw = Math.max(2, Math.round(iw * 0.004));
			ctx.strokeStyle = '#fff';
			ctx.lineWidth = lw;
			ctx.strokeRect(pad - off, pad - off, iw + off * 2, ih + off * 2);

			ctx.fillStyle = '#fff';
			ctx.textAlign = 'center';
			ctx.textBaseline = 'top';
			var y = pad + ih + gap;
			ctx.font = SERIF(t.size);
			t.lines.forEach(function (line) { ctx.fillText(line, W / 2, y); y += t.size * 1.15; });
			if (subH) y += gap * 0.4;
			ctx.font = SANS(s.size);
			s.lines.forEach(function (line) { ctx.fillText(line, W / 2, y); y += s.size * 1.3; });
			watermark(W, H, 'rgba(160,160,160,.8)');
		}

		/* ---------- meme ---------- */

		function drawMeme() {
			var W = Math.min(img.naturalWidth, 1000);
			if (W < 500) W = Math.min(500, img.naturalWidth * 3);
			var H = Math.round(img.naturalHeight * W / img.naturalWidth);
			canvas.width = W;
			canvas.height = H;
			ctx.drawImage(img, 0, 0, W, H);

			var margin = Math.round(W * 0.03), maxW = W - margin * 2;
			var top = els.top.value.trim().toUpperCase(), bottom = els.bottom.value.trim().toUpperCase();
			var start = Math.round(Math.min(W, H * 1.4) * 0.11), min = Math.max(12, Math.round(W * 0.03));
			ctx.textAlign = 'center';
			ctx.lineJoin = 'round';
			ctx.miterLimit = 2;

			function block(text, fromTop) {
				if (!text) return;
				var f = fit(text, IMPACT, start, min, maxW, 4, H * 0.3, 1.08);
				ctx.font = IMPACT(f.size);
				ctx.lineWidth = Math.max(2, f.size * 0.12);
				ctx.strokeStyle = '#000';
				ctx.fillStyle = '#fff';
				var lh = f.size * 1.08;
				ctx.textBaseline = fromTop ? 'top' : 'bottom';
				f.lines.forEach(function (line, i) {
					var y = fromTop ? margin + i * lh : H - margin - (f.lines.length - 1 - i) * lh;
					ctx.strokeText(line, W / 2, y);
					ctx.fillText(line, W / 2, y);
				});
			}
			block(top, true);
			block(bottom, false);
			watermark(W, H, 'rgba(255,255,255,.55)');
		}

		function watermark(W, H, color) {
			// the site's address is always signed, unless the admins let visitors switch it off (the checkbox is there then)
			var opt = els.watermark;
			if (opt && !opt.checked) return;
			var s = Math.max(10, Math.round(W * 0.018));
			ctx.font = SANS(s);
			ctx.textAlign = 'right';
			ctx.textBaseline = 'bottom';
			ctx.fillStyle = color;
			ctx.fillText(window.nichan_site_host || location.host, W - s * 0.6, H - s * 0.4);
		}

		/* ---------- rendering & saving ---------- */

		var pending = null;
		function drawNow(done) {
			if (destroyed || !img) { if (done) done(); return; }
			var m = mode();
			var go = function () {
				if (destroyed || !img) { if (done) done(); return; }
				if (m === 'meme') drawMeme(); else drawDemotivator();
				canvas.hidden = false;
				if (els.empty) els.empty.hidden = true;
				if (els.actions) els.actions.hidden = false;
				if (done) done();
			};
			// make sure the Impact / Oswald font is ready before measuring text with it
			if (m === 'meme' && document.fonts && document.fonts.load)
				document.fonts.load(IMPACT(40), 'АБВЇЄҐ ABC').then(go, go);
			else go();
		}

		function render(immediate) {
			var m = mode();
			els.demotivatorFields.hidden = m !== 'demotivator';
			els.memeFields.hidden = m !== 'meme';
			if (!img) return;
			clearTimeout(pending);
			pending = null;
			if (immediate) { drawNow(); return; }
			pending = setTimeout(function () {
				pending = null;
				drawNow();
			}, 60);
		}

		function exportBlob(cb, onErr) {
			if (!img) { if (onErr) onErr(); return; }
			clearTimeout(pending);
			pending = null;
			drawNow(function () {
				if (destroyed) return;
				try {
					canvas.toBlob(function (blob) {
						if (destroyed) return;
						if (blob) cb(blob, fileName + '-' + mode() + '.png');
						else if (onErr) onErr();
					}, 'image/png');
				} catch (e) {
					alert(L.loadError);
					if (onErr) onErr();
				}
			});
		}

		Array.prototype.forEach.call(els.form.querySelectorAll('textarea, input'), function (el) {
			if (el.type === 'file') return;
			el.addEventListener(el.type === 'radio' || el.type === 'checkbox' ? 'change' : 'input', function () { render(false); });
		});

		if (els.save) {
			els.save.addEventListener('click', function () {
				exportBlob(function (blob, outName) {
					var a = document.createElement('a');
					a.href = URL.createObjectURL(blob);
					a.download = outName;
					document.body.appendChild(a);
					a.click();
					setTimeout(function () { URL.revokeObjectURL(a.href); a.remove(); }, 1000);
				});
			});
		}

		if (els.copy && window.ClipboardItem && navigator.clipboard && navigator.clipboard.write) {
			els.copy.hidden = false;
			els.copy.addEventListener('click', function () {
				exportBlob(function (blob) {
					navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]).then(function () {
						els.copy.textContent = L.copied;
						setTimeout(function () { if (!destroyed) els.copy.textContent = L.copy; }, 1500);
					}, function () { alert(L.copyError); });
				});
			});
		}

		if (els.attach && typeof options.onAttach === 'function') {
			els.attach.addEventListener('click', function () {
				if (els.attach.disabled) return;
				els.attach.disabled = true;
				els.attach.setAttribute('aria-busy', 'true');
				var resetBtn = function () {
					if (destroyed) return;
					els.attach.disabled = false;
					els.attach.removeAttribute('aria-busy');
				};
				exportBlob(function (blob, outName) {
					Promise.resolve().then(function () {
						return options.onAttach(blob, outName);
					}).then(function (ok) {
						if (ok && typeof options.onClose === 'function') options.onClose(true);
						else resetBtn();
					}, function () {
						resetBtn();
					});
				}, resetBtn);
			});
		}

		render(false);
		if (options.imageUrl) loadUrl(options.imageUrl, options.fileName);

		return {
			loadUrl: loadUrl,
			destroy: function () {
				destroyed = true;
				clearTimeout(pending);
				revokeObjectUrl();
				if (onPaste) document.removeEventListener('paste', onPaste);
			}
		};
	}

	/* ---------- popup modal ---------- */

	var activeModal = null;

	function closeModal(skipFocus) {
		if (!activeModal) return;
		var m = activeModal;
		activeModal = null;
		m.instance.destroy();
		document.removeEventListener('keydown', m.onKey);
		document.documentElement.classList.remove('nichan-dm-open');
		m.overlay.remove();
		if (skipFocus !== true && m.trigger && m.trigger.isConnected) {
			try { m.trigger.focus(); } catch (e) {}
		}
	}

	function openModal(options) {
		options = options || {};
		closeModal();
		ensureModalStyles();

		var L = labels();
		var host = window.nichan_site_host || location.host;
		var wmOpt = options.watermarkOptional !== undefined
			? !!options.watermarkOptional
			: !!(window.nichanStatus && window.nichanStatus.dmWatermarkOptional);
		var uid = 'ndm-' + Date.now().toString(36);

		var overlay = document.createElement('div');
		overlay.className = 'nichan-dm-overlay';
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', L.title);

		overlay.innerHTML =
			'<div class="nichan-dm-modal">' +
				'<div class="nichan-dm-head">' +
					'<span class="nichan-dm-title">' + esc(L.title) + '</span>' +
					'<button type="button" class="nichan-dm-close" title="' + esc(L.close) + '" aria-label="' + esc(L.close) + '">×</button>' +
				'</div>' +
				'<div class="nichan-dm-body">' +
					'<div class="dm">' +
						'<div class="dm-grid">' +
							'<form class="dm-controls" data-dm="form" onsubmit="return false">' +
								'<fieldset>' +
									'<legend>' + esc(L.modeLegend) + '</legend>' +
									'<div class="dm-modes">' +
										'<label><input type="radio" name="' + uid + '-mode" value="demotivator" checked><span>' + esc(L.demotivator) + '</span></label>' +
										'<label><input type="radio" name="' + uid + '-mode" value="meme"><span>' + esc(L.meme) + '</span></label>' +
									'</div>' +
									'<div data-dm="demotivator-fields">' +
										'<label class="block" for="' + uid + '-title">' + esc(L.dmTitle) + '</label>' +
										'<textarea id="' + uid + '-title" data-dm="title" maxlength="200" placeholder="' + esc(L.dmTitlePh) + '"></textarea>' +
										'<label class="block" for="' + uid + '-subtitle">' + esc(L.dmSubtitle) + '</label>' +
										'<textarea id="' + uid + '-subtitle" data-dm="subtitle" maxlength="400" placeholder="' + esc(L.dmSubtitlePh) + '"></textarea>' +
									'</div>' +
									'<div data-dm="meme-fields" hidden>' +
										'<label class="block" for="' + uid + '-top">' + esc(L.memeTop) + '</label>' +
										'<textarea id="' + uid + '-top" data-dm="top" maxlength="200"></textarea>' +
										'<label class="block" for="' + uid + '-bottom">' + esc(L.memeBottom) + '</label>' +
										'<textarea id="' + uid + '-bottom" data-dm="bottom" maxlength="200"></textarea>' +
									'</div>' +
									(wmOpt
										? '<label style="display:block;margin-top:8px"><input type="checkbox" data-dm="watermark" checked> ' + esc(L.watermark.replace('%s', host)) + '</label>'
										: '') +
								'</fieldset>' +
							'</form>' +
							'<div class="dm-preview">' +
								'<div class="dm-empty" data-dm="empty">' + esc(L.loading) + '</div>' +
								'<canvas data-dm="canvas" hidden></canvas>' +
								'<div class="dm-actions" data-dm="actions" hidden>' +
									(options.canAttach ? '<button type="button" class="dm-attach-btn" data-dm="attach">' + esc(L.attach) + '</button>' : '') +
									'<button type="button" data-dm="save">' + esc(L.save) + '</button>' +
									'<button type="button" data-dm="copy" hidden>' + esc(L.copy) + '</button>' +
								'</div>' +
							'</div>' +
						'</div>' +
					'</div>' +
				'</div>' +
			'</div>';

		var modal = overlay.querySelector('.nichan-dm-modal');
		modal.style.setProperty('--dm-bg', pageBackground());
		document.body.appendChild(overlay);
		document.documentElement.classList.add('nichan-dm-open');

		var q = function (name) { return overlay.querySelector('[data-dm="' + name + '"]'); };
		var instance = mount({
			form: q('form'),
			canvas: q('canvas'),
			title: q('title'),
			subtitle: q('subtitle'),
			top: q('top'),
			bottom: q('bottom'),
			demotivatorFields: q('demotivator-fields'),
			memeFields: q('meme-fields'),
			watermark: q('watermark'),
			empty: q('empty'),
			actions: q('actions'),
			attach: q('attach'),
			save: q('save'),
			copy: q('copy')
		}, {
			imageUrl: options.imageUrl,
			fileName: options.fileName,
			listenPaste: false,
			onAttach: options.onAttach,
			onClose: closeModal
		});

		var onKey = function (e) {
			if (e.key === 'Escape') {
				e.preventDefault();
				closeModal();
			} else if (e.key === 'Tab') {
				var controls = Array.from(overlay.querySelectorAll('button:not(:disabled), textarea, input:checked, input[type="checkbox"]'))
					.filter(function (el) { return el.getClientRects().length > 0; });
				var first = controls[0], last = controls[controls.length - 1];
				if (e.shiftKey && document.activeElement === first || !e.shiftKey && document.activeElement === last) {
					e.preventDefault();
					(e.shiftKey ? last : first).focus();
				}
			}
		};
		document.addEventListener('keydown', onKey);
		overlay.querySelector('.nichan-dm-close').addEventListener('click', closeModal);
		overlay.addEventListener('click', function (e) { if (e.target === overlay) closeModal(); });

		activeModal = { overlay: overlay, instance: instance, onKey: onKey, trigger: options.trigger };

		var firstField = q('title');
		if (firstField) firstField.focus();
	}

	window.nichanDemotivator = {
		open: openModal,
		close: closeModal
	};

	/* ---------- standalone /demotivator/ page ---------- */

	var pageForm = document.getElementById('dm-form');
	var pageCanvas = document.getElementById('dm-canvas');
	if (pageForm && pageCanvas) {
		var byId = function (id) { return document.getElementById(id); };
		mount({
			form: pageForm,
			canvas: pageCanvas,
			file: byId('dm-file'),
			drop: byId('dm-drop'),
			dropText: byId('dm-drop-text'),
			title: byId('dm-title'),
			subtitle: byId('dm-subtitle'),
			top: byId('dm-top'),
			bottom: byId('dm-bottom'),
			demotivatorFields: byId('dm-demotivator-fields'),
			memeFields: byId('dm-meme-fields'),
			watermark: byId('dm-watermark'),
			empty: byId('dm-empty'),
			actions: byId('dm-actions'),
			save: byId('dm-save'),
			copy: byId('dm-copy')
		}, {
			listenPaste: true
		});
	}
})();
