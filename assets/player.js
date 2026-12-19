// One audio player for a page: every [data-src] button plays into the [data-player] bar.
(() => {
  'use strict';
  const bar = document.querySelector('[data-player]');
  if (!bar) return;
  const audio = new Audio();
  audio.preload = 'none';
  const toggleBtn = bar.querySelector('[data-toggle]'), title = bar.querySelector('[data-title]');
  const seek = bar.querySelector('[data-seek]'), time = bar.querySelector('[data-time]');
  const items = [...document.querySelectorAll('[data-src]')];
  let cur = null, dragging = false;

  const fmt = s => {
    s = Math.max(0, Math.floor(s || 0));
    const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0');
  };
  const duration = () => (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : +(cur && cur.dataset.dur || 0);

  function paint() {
    const d = duration(), t = dragging ? +seek.value : audio.currentTime;
    seek.max = Math.round(d) || 0;
    if (!dragging) seek.value = Math.floor(audio.currentTime);
    seek.style.setProperty('--p', d ? (t / d * 100) + '%' : '0%');
    time.textContent = fmt(t) + ' / ' + fmt(d);
  }

  function sync() {
    const playing = !audio.paused;
    bar.classList.toggle('is-playing', playing);
    items.forEach(i => i.classList.toggle('is-playing', i === cur && playing));
  }

  function select(el, play) {
    if (cur) cur.classList.remove('on');
    cur = el;
    el.classList.add('on');
    if (audio.dataset.src !== el.dataset.src) { audio.src = el.dataset.src; audio.dataset.src = el.dataset.src; }
    title.textContent = el.dataset.title || '';
    bar.hidden = false;
    document.body.classList.add('has-player');
    if (play) audio.play().catch(() => {});
    paint(); sync();
  }

  const toggle = () => { if (audio.paused) audio.play().catch(() => {}); else audio.pause(); };

  items.forEach(el => el.addEventListener('click', e => {
    e.preventDefault();
    if (cur === el) toggle(); else select(el, true);
  }));
  toggleBtn.addEventListener('click', () => { if (!cur && items[0]) select(items[0], true); else toggle(); });
  bar.querySelectorAll('[data-skip]').forEach(b => b.addEventListener('click', () => {
    if (!cur) return;
    audio.currentTime = Math.max(0, Math.min(duration() || 1e9, audio.currentTime + +b.dataset.skip));
    paint();
  }));
  seek.addEventListener('input', () => { dragging = true; paint(); });
  seek.addEventListener('change', () => { if (cur) audio.currentTime = +seek.value; dragging = false; paint(); });
  ['play', 'pause', 'ended'].forEach(ev => audio.addEventListener(ev, sync));
  ['timeupdate', 'loadedmetadata', 'durationchange'].forEach(ev => audio.addEventListener(ev, paint));
  audio.addEventListener('ended', () => { const i = items.indexOf(cur); if (document.body.classList.contains('embed') && items[i + 1]) select(items[i + 1], true); });

  // lock screen and headphone controls
  if ('mediaSession' in navigator) {
    audio.addEventListener('play', () => {
      try {
        const cover = document.querySelector('.cover, .em-cover');
        navigator.mediaSession.metadata = new MediaMetadata({ title: cur ? cur.dataset.title : '', artwork: cover ? [{ src: cover.src }] : [] });
        navigator.mediaSession.setActionHandler('seekbackward', () => bar.querySelector('[data-skip="-15"]').click());
        navigator.mediaSession.setActionHandler('seekforward', () => bar.querySelector('[data-skip="30"]').click());
      } catch (_) {}
    });
  }

  // chapter and transcript times jump there
  document.querySelectorAll('[data-at]').forEach(b => b.addEventListener('click', () => {
    if (!cur && items[0]) select(items[0], false);
    const at = +b.dataset.at;
    const go = () => { audio.currentTime = at; audio.play().catch(() => {}); paint(); };
    if (audio.readyState >= 1) go(); else { audio.addEventListener('loadedmetadata', go, { once: true }); audio.load(); }
  }));

  if (bar.hasAttribute('data-preselect') && items[0]) select(items[0], false);
})();
