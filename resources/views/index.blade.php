<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>AI Log Search</title>
<style>
    :root {
        --bg: #f5f6f8; --card: #ffffff; --border: #e2e5ea; --text: #1f2430;
        --muted: #6b7280; --primary: #3b5bdb; --primary-soft: #eef1fd;
        --mono: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--bg); color: var(--text);
           font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    .wrap { max-width: 1100px; margin: 0 auto; padding: 24px 16px 60px; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 10px;
            padding: 18px 20px; margin-bottom: 18px; }
    h1 { font-size: 18px; margin: 0 0 16px; display: flex; align-items: center; gap: 8px; }
    h1 svg { color: var(--primary); }
    .row { display: flex; gap: 10px; flex-wrap: wrap; }
    select, input[type=text] {
        border: 1px solid var(--border); border-radius: 6px; padding: 9px 12px;
        font: inherit; color: inherit; background: var(--card); outline: none; min-width: 0;
    }
    select:focus, input:focus { border-color: var(--primary); }
    select { flex: 0 1 320px; }
    input[type=text] { flex: 1 1 340px; }
    button {
        border: 0; border-radius: 6px; padding: 9px 18px; font: inherit; cursor: pointer;
        background: var(--primary); color: #fff; display: inline-flex; align-items: center; gap: 6px;
    }
    button:disabled { opacity: .5; cursor: default; }
    button.ghost { background: transparent; color: var(--primary); border: 1px solid var(--primary); }
    .chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 12px; }
    .chip { border-radius: 999px; padding: 3px 11px; font-size: 12px; border: 1px solid var(--border);
            background: var(--card); cursor: default; }
    .chip.click { cursor: pointer; color: var(--primary); border-color: var(--primary); background: var(--primary-soft); }
    .chip.lvl { color: #fff; border: 0; }
    .muted { color: var(--muted); font-size: 12px; }
    .explanation { margin: 14px 0 6px; font-size: 13px; }
    .alert { background: #fdecec; border: 1px solid #f5c2c7; color: #842029;
             border-radius: 6px; padding: 10px 14px; margin-top: 14px; }
    .results-head { display: flex; align-items: baseline; justify-content: space-between; margin-bottom: 10px; }
    .entry { border: 1px solid var(--border); border-radius: 8px; margin-bottom: 8px; overflow: hidden; }
    .entry-head { display: flex; align-items: center; gap: 10px; padding: 9px 12px; cursor: pointer;
                  background: var(--card); }
    .entry-head:hover { background: var(--primary-soft); }
    .entry-head .lvl { flex: 0 0 auto; min-width: 76px; text-align: center; border-radius: 999px;
                       color: #fff; font-size: 11px; font-weight: 600; padding: 2px 8px; }
    .entry-head .ts { flex: 0 0 auto; white-space: nowrap; }
    .entry-head .msg { flex: 1 1 auto; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .entry-body { display: none; border-top: 1px solid var(--border); background: #14181f; color: #dbe2ea;
                  padding: 12px 14px; }
    .entry.open .entry-body { display: block; }
    .entry-body pre { margin: 0; font: 12px/1.55 var(--mono); white-space: pre-wrap; word-break: break-word; }
    .center { text-align: center; margin: 26px 0; }
    .spinner { width: 26px; height: 26px; border: 3px solid var(--primary-soft);
               border-top-color: var(--primary); border-radius: 50%; margin: 0 auto 8px;
               animation: spin .8s linear infinite; }
    @keyframes spin { to { transform: rotate(360deg); } }
    .hidden { display: none !important; }
</style>
</head>
<body>
<div class="wrap">
    <div class="card">
        <h1>
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="11" cy="11" r="7"></circle><path d="m20 20-3.5-3.5"></path>
            </svg>
            AI Log Search
        </h1>

        <div class="row">
            <select id="file"></select>
            <input id="prompt" type="text"
                   placeholder="Ask in plain language — e.g. errors that happened today · entries mentioning PaymentJob">
            <button id="go">Search</button>
        </div>

        <div class="chips" id="suggestions"></div>

        <div id="error" class="alert hidden"></div>

        <div id="interpreted" class="hidden">
            <div id="explanation" class="explanation"></div>
            <div class="chips" id="filter-chips"></div>
        </div>
    </div>

    <div id="results" class="card hidden">
        <div class="results-head">
            <strong id="count"></strong>
            <span class="muted" id="scanned"></span>
        </div>
        <div id="entries"></div>
        <div class="center">
            <div id="loading" class="hidden"><div class="spinner"></div><span class="muted">Scanning the log file…</span></div>
            <button id="more" class="ghost hidden">Load older</button>
            <div id="bof" class="muted hidden">Beginning of file reached.</div>
        </div>
    </div>
</div>

<script>
(function () {
    var base = @json(url(config('ai-log-search.route_prefix', 'ai-log-search')));
    var csrf = document.querySelector('meta[name=csrf-token]').content;

    var state = {
        filter: { levels: [], keywords: [], date_from: null, date_to: null },
        nextOffset: 0, eof: true, fileSize: 0, scannedBytes: 0, entries: 0,
        busy: false
    };

    var el = function (id) { return document.getElementById(id); };
    var LEVEL_COLORS = {
        DEBUG: '#9aa0a6', INFO: '#1e88e5', NOTICE: '#00acc1', WARNING: '#fb8c00',
        ERROR: '#e53935', CRITICAL: '#b71c1c', ALERT: '#8e24aa', EMERGENCY: '#000'
    };
    var SUGGESTIONS = ['errors that happened today', 'warnings today', 'critical entries', 'entries mentioning '];

    function api(path, opts) {
        opts = opts || {};
        opts.headers = Object.assign({
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf,
            'X-Requested-With': 'XMLHttpRequest'
        }, opts.headers || {});
        return fetch(base + path, opts).then(function (res) {
            return res.json().catch(function () { return {}; }).then(function (data) {
                if (!res.ok) {
                    var msg = data.message || 'Something went wrong while searching the logs.';
                    throw new Error(msg);
                }
                return data;
            });
        });
    }

    function humanBytes(bytes) {
        if (!bytes) return '0 B';
        var units = ['B', 'KB', 'MB', 'GB'], i = 0, v = bytes;
        while (v >= 1024 && i < units.length - 1) { v /= 1024; i++; }
        return Math.round(v * 10) / 10 + ' ' + units[i];
    }

    function setError(msg) {
        el('error').textContent = msg || '';
        el('error').classList.toggle('hidden', !msg);
    }

    function chip(text, cls, bg) {
        var s = document.createElement('span');
        s.className = 'chip' + (cls ? ' ' + cls : '');
        if (bg) s.style.background = bg;
        s.textContent = text;
        return s;
    }

    function renderFilter(explanation) {
        var f = state.filter, box = el('filter-chips');
        box.innerHTML = '';
        box.appendChild(chip('Filter:', ''));
        (f.levels || []).forEach(function (l) { box.appendChild(chip(l, 'lvl', LEVEL_COLORS[l] || '#9aa0a6')); });
        (f.keywords || []).forEach(function (k) { box.appendChild(chip('“' + k + '”')); });
        if (f.date_from) box.appendChild(chip('from ' + f.date_from));
        if (f.date_to) box.appendChild(chip('to ' + f.date_to));
        if (!(f.levels || []).length && !(f.keywords || []).length && !f.date_from && !f.date_to) {
            box.appendChild(chip('none (all entries)'));
        }
        el('explanation').textContent = explanation || '';
        el('explanation').classList.toggle('hidden', !explanation);
        el('interpreted').classList.remove('hidden');
    }

    function renderEntries(entries, replace) {
        var box = el('entries');
        if (replace) { box.innerHTML = ''; state.entries = 0; }
        entries.forEach(function (e) {
            var wrap = document.createElement('div');
            wrap.className = 'entry';

            var head = document.createElement('div');
            head.className = 'entry-head';
            var lvl = chip(e.level, 'lvl', LEVEL_COLORS[e.level] || '#9aa0a6');
            lvl.classList.add('lvl');
            var ts = document.createElement('span'); ts.className = 'ts muted'; ts.textContent = e.timestamp;
            var msg = document.createElement('span'); msg.className = 'msg'; msg.textContent = e.message;
            head.appendChild(lvl); head.appendChild(ts); head.appendChild(msg);
            head.addEventListener('click', function () { wrap.classList.toggle('open'); });

            var body = document.createElement('div');
            body.className = 'entry-body';
            var pre = document.createElement('pre'); pre.textContent = e.raw;
            body.appendChild(pre);

            wrap.appendChild(head); wrap.appendChild(body);
            box.appendChild(wrap);
        });
        state.entries += entries.length;
        el('count').textContent = state.entries + (state.entries === 1 ? ' entry' : ' entries');
        el('scanned').textContent = 'scanned ' + humanBytes(state.scannedBytes) + ' of ' + humanBytes(state.fileSize);
    }

    function updatePager() {
        el('more').classList.toggle('hidden', state.eof || state.busy);
        el('bof').classList.toggle('hidden', !state.eof || state.busy);
        el('loading').classList.toggle('hidden', !state.busy);
    }

    function applyPage(data, replace) {
        state.nextOffset = data.next_offset;
        state.eof = data.eof;
        state.fileSize = data.file_size;
        state.scannedBytes = replace ? data.scanned_bytes : state.scannedBytes + data.scanned_bytes;
        renderEntries(data.entries || [], replace);
        el('results').classList.remove('hidden');

        // If a page returned no matches but we're not at EOF, keep scanning.
        if (!(data.entries || []).length && !state.eof) {
            loadMore();
            return;
        }
        state.busy = false;
        updatePager();
    }

    function fail(err) {
        state.busy = false;
        updatePager();
        setError(err.message);
    }

    function runQuery() {
        var file = el('file').value, prompt = el('prompt').value.trim();
        if (!file || !prompt || state.busy) return;

        state.busy = true;
        setError('');
        el('results').classList.remove('hidden');
        el('entries').innerHTML = '';
        state.entries = 0;
        el('count').textContent = '';
        el('scanned').textContent = '';
        updatePager();

        api('/query', { method: 'POST', body: JSON.stringify({ file: file, prompt: prompt }) })
            .then(function (data) {
                state.filter = data.filter || state.filter;
                renderFilter(data.explanation);
                applyPage(data, true);
            })
            .catch(fail);
    }

    function loadMore() {
        if (state.eof) return;
        state.busy = true;
        updatePager();

        api('/results', {
            method: 'POST',
            body: JSON.stringify({ file: el('file').value, filter: state.filter, offset: state.nextOffset })
        })
            .then(function (data) { applyPage(data, false); })
            .catch(fail);
    }

    function loadFiles() {
        api('/files').then(function (data) {
            var sel = el('file');
            sel.innerHTML = '';
            (data.files || []).forEach(function (f) {
                var o = document.createElement('option');
                o.value = f.name;
                o.textContent = f.name + '  (' + f.size_human + ')';
                sel.appendChild(o);
            });
        }).catch(function () { setError('Could not load the list of log files.'); });
    }

    // Suggestions
    SUGGESTIONS.forEach(function (q) {
        var c = chip(q, 'click');
        c.addEventListener('click', function () {
            el('prompt').value = q;
            if (!/\s$/.test(q)) runQuery(); else el('prompt').focus();
        });
        el('suggestions').appendChild(c);
    });

    el('go').addEventListener('click', runQuery);
    el('prompt').addEventListener('keyup', function (e) { if (e.key === 'Enter') runQuery(); });
    el('more').addEventListener('click', loadMore);
    el('file').addEventListener('change', function () {
        el('results').classList.add('hidden');
        el('interpreted').classList.add('hidden');
        setError('');
    });

    loadFiles();
})();
</script>
</body>
</html>
