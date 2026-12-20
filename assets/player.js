// One audio player for a page: every [data-src] button plays into the [data-player] bar.
(() => {
  'use strict';
  const bar = document.querySelector('[data-player]');
  if (!bar) return;
  const audio = new Audio();
  audio.preload = 'none';
  const toggleBtn = bar.querySelector('[data-toggle]'), title = bar.querySelector('[data-title]');
  const seek = bar.querySelector('[data-seek]'), time = bar.querySelector('[data-time]');
  const chapLine = bar.querySelector('[data-chapter]'), marks = bar.querySelector('[data-marks]'), chapBtns = [...bar.querySelectorAll('[data-chap]')];
  const listBtns = [...document.querySelectorAll('.chapters [data-at]')];
  let chapters = [], marksFor = -1;
  const items = [...document.querySelectorAll('[data-src]')];
  let cur = null, dragging = false;

  const fmt = s => {
    s = Math.max(0, Math.floor(s || 0));
    const h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
    return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0');
  };
  const duration = () => (isFinite(audio.duration) && audio.duration > 0) ? audio.duration : +(cur && cur.dataset.dur || 0);

  // the chapter playing at time t (index into chapters, or -1)
  const chapterAt = t => { let i = -1; chapters.forEach((c, j) => { if (c[0] <= t + 0.5) i = j; }); return i; };

  function drawMarks(d) {
    if (!marks || marksFor === d) return;
    marksFor = d;
    marks.textContent = '';
    if (!d) return;
    chapters.forEach(c => {
      if (c[0] <= 0 || c[0] >= d) return;
      const m = document.createElement('i');
      m.style.left = (c[0] / d * 100) + '%';
      marks.append(m);
    });
  }

  function paint() {
    const d = duration(), t = dragging ? +seek.value : audio.currentTime;
    seek.max = Math.round(d) || 0;
    if (!dragging) seek.value = Math.floor(audio.currentTime);
    seek.style.setProperty('--p', d ? (t / d * 100) + '%' : '0%');
    time.textContent = fmt(t) + ' / ' + fmt(d);
    drawMarks(d);
    const i = chapterAt(t);
    if (chapLine) { chapLine.hidden = i < 0; chapLine.textContent = i >= 0 ? chapters[i][1] : ''; }
    listBtns.forEach(b => b.classList.toggle('now', i >= 0 && +b.dataset.at === chapters[i][0]));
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
    try { chapters = JSON.parse(el.dataset.chapters || '[]'); } catch (_) { chapters = []; }
    marksFor = -1;
    chapBtns.forEach(b => { b.hidden = chapters.length < 2; });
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
  chapBtns.forEach(b => b.addEventListener('click', () => {
    if (!cur || !chapters.length) return;
    const t = audio.currentTime, i = chapterAt(t), dir = +b.dataset.chap;
    // back: to the start of this chapter, or the one before if we're right at its start
    const target = dir > 0 ? chapters[i + 1] : (i >= 0 && t - chapters[i][0] > 3 ? chapters[i] : chapters[Math.max(0, i - 1)]);
    if (!target) return;
    audio.currentTime = target[0];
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
