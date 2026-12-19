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
      a.addEventListener('loadedmetadata', () => { if (isFinite(a.duration) && a.duration > 0) dur.value = fmt(Math.round(a.duration)); URL.revokeObjectURL(url); });
      a.src = url;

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
})();
