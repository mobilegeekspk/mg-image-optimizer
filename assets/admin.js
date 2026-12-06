/* Mobile Geeks Image Optimizer admin: bulk progress, Media Library buttons, tools. No dependencies. */
(function () {
	'use strict';

	var cfg = window.MGIO || {};
	var t = cfg.i18n || {};
	var pollTimer = null;

	// Works with pretty permalinks (/wp-json/mgio/v1/) and plain ones (?rest_route=/mgio/v1/).
	function url(path) {
		var parts = path.split('?');
		var glue = cfg.rest.indexOf('?') > -1 ? '&' : '?';
		return cfg.rest + parts[0] + (parts[1] ? glue + parts[1] : '');
	}

	function api(path, method, body) {
		return fetch(url(path), {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce, 'Content-Type': 'application/json' },
			body: body ? JSON.stringify(body) : undefined
		}).then(function (res) {
			return res.json().then(function (json) {
				if (!res.ok) {
					var err = new Error(json && json.message ? json.message : res.statusText);
					err.data = json && json.data;
					throw err;
				}
				return json;
			});
		});
	}

	function bytes(n) {
		n = Number(n) || 0;
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var i = 0;
		while (n >= 1024 && i < units.length - 1) { n /= 1024; i++; }
		return (i ? n.toFixed(1) : n) + ' ' + units[i];
	}

	function get(obj, path) {
		return path.split('.').reduce(function (o, k) { return o == null ? undefined : o[k]; }, obj);
	}

	/* ---------------------------------------------------------------- Dashboard */

	function bulkText(b) {
		if (b.running) {
			return (t.working || 'Working…') + ' ' + b.done + ' / ' + b.total + (b.errors ? ' · ' + b.errors + ' errors' : '');
		}
		if (b.finished) {
			return (t.done || 'Finished.') + ' ' + b.done + ' / ' + b.total + (b.errors ? ' · ' + b.errors + ' errors' : '');
		}
		return t.idle || 'Not running.';
	}

	function render(data) {
		var root = document.getElementById('mgio-dashboard');
		if (!root) { return; }
		var b = data.bulk;
		b.pct = b.total ? Math.round(1000 * b.done / b.total) / 10 : 0;
		b.text = bulkText(b);
		b.current = b.running ? b.current : '';

		root.querySelectorAll('[data-k]').forEach(function (el) {
			var v = get(data, el.getAttribute('data-k'));
			if (v === undefined) { return; }
			el.textContent = el.getAttribute('data-fmt') === 'bytes' ? bytes(v) : (typeof v === 'number' ? v.toLocaleString() : v);
		});
		root.querySelectorAll('[data-bar]').forEach(function (el) {
			el.style.width = Math.min(100, Number(get(data, el.getAttribute('data-bar'))) || 0) + '%';
		});
		root.querySelectorAll('.mgio-bulk-btn').forEach(function (btn) { btn.disabled = !!b.running; });
		var stop = root.querySelector('.mgio-bulk-stop');
		if (stop) { stop.disabled = !b.running; }

		var log = document.getElementById('mgio-log');
		if (log && data.log) {
			log.innerHTML = '';
			if (!data.log.length) {
				var li = document.createElement('li');
				li.className = 'mgio-muted';
				li.textContent = 'No errors.';
				log.appendChild(li);
			}
			data.log.forEach(function (e) {
				var li = document.createElement('li');
				li.textContent = '#' + e.id + ' ' + e.message;
				log.appendChild(li);
			});
		}

		if (b.running) {
			// The server should advance on its own. If it has not moved for a minute
			// (blocked cron or loopback), push it forward from this browser tab.
			var stuck = data.now - b.updated > 60;
			schedule(stuck ? 'tick' : 'poll');
		} else if (pollTimer) {
			clearTimeout(pollTimer);
			pollTimer = null;
			api('status?fresh=1').then(render);
		}
	}

	function schedule(kind) {
		clearTimeout(pollTimer);
		pollTimer = setTimeout(function () {
			var req = kind === 'tick' ? api('bulk', 'POST', { action: 'tick' }) : api('status');
			req.then(render).catch(function () { schedule('poll'); });
		}, kind === 'tick' ? 500 : 3000);
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('.mgio-bulk-btn');
		if (btn) {
			var scope = btn.getAttribute('data-scope');
			if (scope === 'all' && !window.confirm(t.confirm)) { return; }
			btn.disabled = true;
			api('bulk', 'POST', { action: 'start', scope: scope }).then(render).catch(alertError);
			return;
		}
		if (e.target.closest('.mgio-bulk-stop')) {
			api('bulk', 'POST', { action: 'stop' }).then(render).catch(alertError);
			return;
		}

		var tool = e.target.closest('.mgio-tool');
		if (tool) {
			var name = tool.getAttribute('data-tool');
			var out = document.querySelector('.mgio-tool-result[data-for~="' + name + '"]');
			tool.disabled = true;
			if (out) { out.textContent = t.working || 'Working…'; out.className = 'mgio-tool-result'; }
			api('tools/' + name, 'POST').then(function (res) {
				if (out) {
					out.textContent = res.message;
					out.className = 'mgio-tool-result ' + (res.ok ? 'is-ok' : 'is-bad');
				}
				if (tool.getAttribute('data-reload') && res.ok) { window.location.reload(); }
			}).catch(function (err) {
				if (out) { out.textContent = (t.failed || 'Failed:') + ' ' + err.message; out.className = 'mgio-tool-result is-bad'; }
			}).then(function () { tool.disabled = false; });
			return;
		}

		/* ---------------------------------------------------------- Media Library */
		var act = e.target.closest('.mgio-act');
		if (act) {
			e.preventDefault();
			var id = act.getAttribute('data-id');
			var what = act.getAttribute('data-act');
			if (what === 'restore' && !window.confirm(t.restore)) { return; }
			var cell = act.closest('.mgio-cell');
			cell.classList.add('is-busy');
			cell.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
			act.textContent = t.working || 'Working…';
			api('media/' + id + '/' + what, 'POST').then(function (res) {
				replaceCell(cell, res.html);
			}).catch(function (err) {
				if (err.data && err.data.html) { replaceCell(cell, err.data.html); }
				alertError(err);
			});
		}
	});

	function replaceCell(cell, html) {
		var wrap = document.createElement('div');
		wrap.innerHTML = html;
		cell.replaceWith(wrap.firstElementChild || wrap);
	}

	function alertError(err) {
		window.alert((t.failed || 'Failed:') + ' ' + err.message);
	}

	if (document.getElementById('mgio-dashboard')) {
		api('status').then(render).catch(function () {});
	}
})();
