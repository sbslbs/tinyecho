(() => {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);

  // Copy buttons (execCommand works everywhere, also without clipboard permissions)
  document.addEventListener('click', e => {
    const b = e.target.closest('[data-copy]');
    if (!b) return;
    const t = document.createElement('textarea');
    t.value = b.dataset.copy;
    t.setAttribute('readonly', '');
    t.style.position = 'fixed'; t.style.opacity = '0';
    document.body.append(t);
    t.select();
    let ok = false;
    try { ok = document.execCommand('copy'); } catch (_) {}
    t.remove();
    if (!ok) { prompt('Copy this:', b.dataset.copy); return; }
    const was = b.textContent;
    b.textContent = 'Copied';
    setTimeout(() => { b.textContent = was; }, 1500);
  });

  // Confirm before deleting, restoring or installing
  document.addEventListener('submit', e => {
    const b = e.submitter || e.target.querySelector('[data-confirm]');
    const msg = b && b.dataset.confirm;
    if (msg && !confirm(msg)) e.preventDefault();
  });

  // Long actions: show that something is happening
  document.addEventListener('submit', e => {
    const b = e.submitter;
    if (!e.defaultPrevented && b && b.dataset.busy) setTimeout(() => { b.disabled = true; b.textContent = b.dataset.busy; });
  });

  // Looks: own colors on or off, and a small live preview
  const looks = $('.looks');
  if (looks) {
    const tog = $('[data-toggle=colors]', looks), box = $('[data-colors]', looks), pv = $('[data-preview]', looks);
    const fontMap = {};
    $('select[name=font]', looks).querySelectorAll('option').forEach(o => { fontMap[o.value] = o.style.fontFamily; });
    const paint = () => {
      const own = tog.checked;
      box.hidden = !own;
      const bg = own ? $('input[name=bg]', looks).value : '', fg = own ? $('input[name=fg]', looks).value : '';
      pv.style.background = bg || ''; pv.style.color = fg || '';
      pv.style.setProperty('--pv-accent', $('input[name=accent]', looks).value);
      pv.style.fontFamily = fontMap[$('select[name=font]', looks).value] || '';
    };
    looks.addEventListener('input', paint); looks.addEventListener('change', paint);
    paint();
  }

  // Short names follow the title until you edit them yourself
  const slugify = t => t.toLowerCase().replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
    .normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 60).replace(/-+$/, '');
  const from = $('[data-slug-from]'), slug = $('[data-slug]'), prev = $('[data-slug-preview]');
  if (slug) {
    let touched = slug.hasAttribute('data-locked') || slug.value !== '';
    const show = () => { if (prev) prev.textContent = slug.value || '…'; };
    slug.addEventListener('input', () => { touched = true; show(); });
    if (from) from.addEventListener('input', () => { if (!touched) slug.value = slugify(from.value); show(); });
  }

  // Audio upload in small pieces, so big files get past the server's upload limit
  const up = $('.uploader');
  if (up) {
    const input = $('[data-audio]', up), bar = $('.progress', up), fill = $('i', bar), txt = $('span', bar);
    const token = $('input[name=upload]'), dur = $('input[name=duration]'), submit = $('[data-submit]');
    const CHUNK = 2 * 1024 * 1024;
    let busy = false;
    const fmt = s => { const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0'); };
    const mb = b => (b / 1048576).toFixed(1) + ' MB';
    const sleep = ms => new Promise(r => setTimeout(r, ms));
    const randId = () => Array.from(crypto.getRandomValues(new Uint8Array(12)), x => x.toString(16).padStart(2, '0')).join('');

    window.addEventListener('beforeunload', e => { if (busy) { e.preventDefault(); e.returnValue = ''; } });

    input.addEventListener('change', async () => {
      const f = input.files[0];
      if (!f) return;
      if (!/\.(mp3|m4a)$/i.test(f.name)) { alert('Please choose an MP3 or M4A file.'); input.value = ''; return; }

      // read the length in the browser, no server tools needed
      const url = URL.createObjectURL(f), a = new Audio();
      a.preload = 'metadata';
      a.addEventListener('loadedmetadata', () => { if (isFinite(a.duration) && a.duration > 0) dur.value = fmt(Math.round(a.duration)); });
      a.src = url;
      document.dispatchEvent(new CustomEvent('te:audio', { detail: url }));   // the chapter tool can play the new file right away

      const id = randId(), total = Math.max(1, Math.ceil(f.size / CHUNK));
      busy = true; token.value = ''; submit.disabled = true; input.disabled = true;
      bar.hidden = false; bar.classList.remove('bad', 'ok');
      try {
        for (let i = 0; i < total; i++) {
          let r = null;
          for (let attempt = 0; attempt < 4; attempt++) {
            try {
              r = await fetch(up.dataset.endpoint, {
                method: 'POST', credentials: 'same-origin', body: f.slice(i * CHUNK, (i + 1) * CHUNK),
                headers: { 'Content-Type': 'application/octet-stream', 'X-CSRF': up.dataset.csrf, 'X-Upload-Id': id, 'X-Chunk-Index': String(i), 'X-Chunk-Total': String(total) },
              });
              if (r.status < 500) break;
            } catch (err) { if (attempt === 3) throw new Error('The connection dropped.'); }
            await sleep(1500 * (attempt + 1));
          }
          let j;
          try { j = await r.json(); } catch (_) { throw new Error(r.status === 413 ? 'The server refused a piece as too large.' : 'The server answered with HTTP ' + r.status + '.'); }
          if (j.error) throw new Error(j.error);
          const pct = Math.round((i + 1) / total * 100);
          fill.style.width = pct + '%';
          txt.textContent = 'Uploading ' + f.name + ' · ' + pct + ' %';
          if (j.done) {
            token.value = j.token;
            bar.classList.add('ok');
            txt.textContent = f.name + ' · ' + mb(j.size) + ' uploaded. Save the episode to keep it.';
          }
        }
      } catch (err) {
        bar.classList.add('bad');
        txt.textContent = 'Upload failed: ' + err.message;
        input.value = '';
      } finally {
        busy = false; submit.disabled = false; input.disabled = false;
      }
    });
  }

  // Chapters: listen to the episode and mark the start of each part. Each chapter is a row that can be
  // retitled, retimed or deleted; the hidden textarea (the form field) is rewritten from the rows.
  const tool = $('[data-chap-tool]'), text = $('[data-chap-text]'), field = $('[data-chap-field]');
  if (tool && text && field) {
    const ui = $('[data-chap-ui]', tool), empty = $('[data-chap-empty]', tool), au = $('audio', tool), now = $('[data-chap-now]', tool);
    const list = $('[data-chap-list]', field), none = $('[data-chap-none]', field), foot = $('[data-chap-foot]', field), modeBtn = $('[data-chap-mode]', field);
    const undoBox = $('[data-chap-undo]', field), hint = $('[data-chap-hint]', field), textHint = $('[data-chap-texthint]', field);
    const fmt = s => { s = Math.max(0, Math.floor(s)); const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0'); };
    const LINE = /^\s*\(?((?:\d{1,2}:)?\d{1,2}:\d{2})\)?\s*[-–—:·]?\s*(.*?)\s*$/;
    const secs = t => { const m = String(t).trim().match(/^(?:(\d{1,2}):)?(\d{1,3}):(\d{2})$/) || String(t).trim().match(/^()()(\d+)$/); if (!m) return null; return (+m[1] || 0) * 3600 + (+m[2] || 0) * 60 + +m[3]; };
    const ICON = {
      play: '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path d="M8 5.5v13l10.5-6.5z" fill="currentColor"/></svg>',
      pin: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round"><path d="M12 21s-6.5-6.1-6.5-11a6.5 6.5 0 0 1 13 0c0 4.9-6.5 11-6.5 11z"/><circle cx="12" cy="10" r="2.3"/></svg>',
      del: '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>'
    };
    let chs = [], hasAudio = false, textMode = false, lastDeleted = null, undoTimer = 0;

    const parse = t => t.replace(/\r/g, '').split('\n').map(l => {
      const m = l.match(LINE); if (!m) return null;
      let title = m[2], url = '';
      const u = title.match(/\s(https?:\/\/\S+)$/) || title.match(/^(https?:\/\/\S+)$/);
      if (u) { url = u[1]; title = title.slice(0, title.length - u[0].length).trim(); }
      return { t: secs(m[1]), title, url };
    }).filter(Boolean).sort((a, b) => a.t - b.t);
    const write = () => { text.value = chs.map(c => (fmt(c.t) + ' ' + c.title + (c.url ? ' ' + c.url : '')).trimEnd()).join('\n'); };
    const sortChs = () => chs.sort((a, b) => a.t - b.t);
    const play = t => { if (!hasAudio) return; au.currentTime = t; au.play().catch(() => {}); };

    function render(focus) {
      // keep the caret where it was when the rows are redrawn (e.g. when the audio arrives while typing)
      const act = document.activeElement, keep = act && list.contains(act) ? { c: act.closest('li').chapter, cls: act.className, a: act.selectionStart, b: act.selectionEnd } : null;
      list.textContent = '';
      list.hidden = textMode || !chs.length;
      none.hidden = textMode || chs.length > 0;
      chs.forEach(c => {
        const li = document.createElement('li');
        li.className = 'chap-row';
        li.innerHTML = '<button type="button" class="chap-play" title="Listen from here">' + ICON.play + '</button>'
          + '<input class="chap-time" aria-label="Start" autocomplete="off" spellcheck="false">'
          + '<input class="chap-title" placeholder="Chapter title" aria-label="Title" maxlength="200" autocomplete="off">'
          + '<button type="button" class="chap-icon" data-set title="Move to where the player is">' + ICON.pin + '</button>'
          + '<button type="button" class="chap-icon chap-del" title="Delete chapter">' + ICON.del + '</button>';
        const [bPlay, iTime, iTitle, bSet, bDel] = li.children;
        iTime.value = fmt(c.t);
        iTitle.value = c.title;
        li.chapter = c;
        bPlay.addEventListener('click', () => play(c.t));
        iTitle.addEventListener('input', () => { c.title = iTitle.value; write(); });
        iTitle.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); iTitle.blur(); } });
        iTime.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); iTime.blur(); } });
        iTime.addEventListener('change', () => {
          const t = secs(iTime.value);
          if (t === null) { iTime.value = fmt(c.t); return; }
          c.t = t; sortChs(); write(); render();
        });
        bSet.addEventListener('click', () => { c.t = Math.floor(au.currentTime); sortChs(); write(); render(); flash(c); });
        bDel.addEventListener('click', () => {
          const i = chs.indexOf(c);
          chs.splice(i, 1); write(); render();
          lastDeleted = c; undoBox.hidden = false;
          clearTimeout(undoTimer); undoTimer = setTimeout(() => { undoBox.hidden = true; lastDeleted = null; }, 8000);
        });
        list.append(li);
        if (focus === c) iTitle.focus();
        else if (keep && keep.c === c && !focus) { const el = li.querySelector('.' + keep.cls.split(' ')[0]); if (el) { el.focus(); if (el.setSelectionRange && keep.a !== null) el.setSelectionRange(keep.a, keep.b); } }
      });
      list.classList.toggle('no-audio', !hasAudio);
      mark();
    }
    const flash = c => { const li = [...list.children].find(l => l.chapter === c); if (li) { li.classList.remove('hl'); void li.offsetWidth; li.classList.add('hl'); } };
    function mark() {
      const t = au.currentTime || 0;
      let cur = -1;
      chs.forEach((c, i) => { if (c.t <= t) cur = i; });
      [...list.children].forEach((li, i) => li.classList.toggle('now', hasAudio && i === cur && (!au.paused || t > 0)));
    }
    function add(t) {
      t = Math.floor(t);
      let c = chs.find(x => x.t === t);
      if (!c) { c = { t, title: '', url: '' }; chs.push(c); sortChs(); write(); }
      render(c); flash(c);
    }
    function setMode(on) {
      if (!on) { chs = parse(text.value); write(); }
      textMode = on;
      text.hidden = !on; textHint.hidden = !on; hint.hidden = on;
      modeBtn.textContent = on ? 'Done' : 'Edit as text';
      $('[data-chap-new]', field).hidden = on;
      undoBox.hidden = true;
      render();
      if (on) text.focus();
    }

    undoBox.querySelector('button').addEventListener('click', () => {
      if (lastDeleted) { chs.push(lastDeleted); sortChs(); write(); render(); flash(lastDeleted); lastDeleted = null; }
      undoBox.hidden = true;
    });
    modeBtn.addEventListener('click', () => setMode(!textMode));
    $('[data-chap-new]', field).addEventListener('click', () => add(hasAudio ? au.currentTime : (chs.length ? chs[chs.length - 1].t + 60 : 0)));
    // the server reads the textarea; make sure text edits are taken in when saving straight from text mode
    text.form && text.form.addEventListener('submit', () => { if (textMode) { chs = parse(text.value); write(); } });

    const use = src => { if (!src) return; au.src = src; ui.hidden = false; empty.hidden = true; hasAudio = true; render(); };
    chs = parse(text.value);
    if (text.value.trim() !== '') write();
    foot.hidden = false; text.hidden = true;
    use(tool.dataset.src);
    render();
    document.addEventListener('te:audio', e => use(e.detail));
    const pinTips = () => list.querySelectorAll('[data-set]').forEach(b => { b.title = 'Move this chapter to ' + fmt(au.currentTime) + ', where the player is'; });
    au.addEventListener('timeupdate', () => { now.textContent = fmt(au.currentTime); mark(); pinTips(); });
    au.addEventListener('seeked', mark);
    $('[data-chap-add]', tool).addEventListener('click', () => add(au.currentTime));
    tool.querySelectorAll('[data-chap-skip]').forEach(b => b.addEventListener('click', () => {
      au.currentTime = Math.min(au.duration || Infinity, Math.max(0, au.currentTime + +b.dataset.chapSkip));
      now.textContent = fmt(au.currentTime);
    }));
  }
})();
