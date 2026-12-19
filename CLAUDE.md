# tinyecho: notes for working on this repository

tinyecho is "a tiny podcast host for your own server": a small self-hosted PHP app (no framework, no database) that stores podcast episodes, builds the RSS feed for Apple Podcasts, Spotify and other apps, and serves simple public pages, an `episodes.json` per show and download stats. Video stays on YouTube or Spotify; episodes only link to it.

## How we work

- **Never push to `main` directly.** Work on a branch named `claude/<short-topic>` and open a pull request. The owner reviews and merges.
- **Every app change that should reach users is a new version:**
  1. Bump `VERSION` in `lib.php` (semantic versioning, still `0.x`: features → minor, fixes → patch).
  2. Add an entry at the top of `CHANGELOG.md`.
  3. Put short release notes (plain dashes, no heavy markdown, since they're shown inside the app) in the PR description, ready to paste into the GitHub release.
  4. After merging, the owner creates a release tagged `vX.Y.Z` (never marked as pre-release). The in-app updater refuses releases whose tag doesn't match `VERSION`.
- Docs-only changes (README, CHANGELOG, this file) need no version bump and no release.
- **Removing or renaming a shipped file:** the updater only adds and replaces files, so add the old path to `RETIRED` in `lib.php`; the new version deletes it once after installing. Markdown files and dotfiles (like `.htaccess`) are never shipped by the updater.

## Rules

- **No personal data in the repository:** no real names, domains, email addresses, show names or anyone's personal interests, not even in placeholders, examples, defaults or tests. The repo is public. Use neutral examples (`YOUR-DOMAIN`, `myshow`, `yourname/tinyecho`).
- **This also applies to commits and pull requests:** no links to Claude sessions or chats in commit messages or PR descriptions. A `Co-Authored-By: Claude` line is fine.
- **`data/` is sacred:** it holds the password hash, shows, episodes and stats. Never commit it.
- **`media/` holds the user's audio and cover art.** It's the only folder besides `data/` that the app writes to (besides the updater). It's public, so its `.htaccess` blocks scripts and uploads are checked by their first bytes, not their names. The updater never touches it.
- **The feed must not break podcast apps:** a show's feed address and an episode's `guid` never change on their own. `podcast:guid` is fixed when a show is created. Check feed changes with `xmllint` and keep the Apple tags valid.
- **Listeners' privacy:** download counting stores a daily-salted hash, never an IP address. The IP is only used for the location lookup and then dropped; stats keep country and region counts only. Public pages load nothing from third parties except a YouTube embed (youtube-nocookie) when an episode has a video.
- **DB-IP attribution:** the location data is CC BY 4.0. Keep the "IP Geolocation by DB-IP" link wherever locations are shown.
- **Show notes are a small Markdown subset** (`text_html()`): plain text must keep rendering exactly as before. Chapters come from "time title" lines (`parse_chapters()`), served as JSON at `/SHOW/chapters/ID.json`; transcripts are VTT/SRT files in `media/`.
- **Pings** (`ping_feed()`, WebSub hub + Podcast Index pubnotify) are best effort with short timeouts; never let them block or fail a save.
- **People in the feed:** item-level `podcast:person` tags replace the show's in apps, so `episode_people()` repeats the regular crew when only guests are picked.
- Keep it dependency-free: plain PHP 8.1+ (curl, mbstring, zip, gd's `getimagesize`), vanilla JS, plain CSS. No external fonts or scripts.

## Structure

| File | Purpose |
|---|---|
| `index.php` | Public router: start page, show page (Episodes/About tabs), episode pages, `/SHOW/follow`, `/SHOW/embed[/EPISODE]` (framable), `/SHOW/feed`, `/SHOW/episodes.json`, `/SHOW/play/ID.ext` (counts, then redirects to `media/`). Also the router for `php -S` |
| `admin.php` | Login, server-rendered admin pages (`?p=`), form actions (`act`), chunked upload endpoint (`?a=chunk`) |
| `cron.php` | Optional: cleans unfinished uploads, automatic updates (CLI or `?key=`) |
| `lib.php` | Storage (`mutate()` with file lock), auth, CSRF, shows/episodes, people, looks (`theme_css()`), uploads, feed builder, stats, updater |
| `geo.php` | Pure-PHP MMDB reader for DB-IP City Lite (`data/geo/city.mmdb`), monthly download, country flags. Loaded only when needed |
| `assets/admin.js` | Chunked uploader (reads the length in the browser), slug helper, looks preview, copy and confirm |
| `assets/wordmark.svg` | The logo: Roboto Flex outlines (OFL), "tiny" at weight 800 filled with `var(--accent)`, "echo" at 640/470/300/150 with falling opacity in `currentColor`. Made with fontTools from the variable font (instancer + SVGPathPen); remake it the same way rather than editing paths |
| `assets/admin.webmanifest`, `assets/icon-*.png` | Home-screen app for the admin area |
| `assets/player.js` | The public player: one audio element per page, every `[data-src]` button plays into the `[data-player]` bar |
| `assets/admin.css`, `assets/site.css` | Admin and public styles (light and dark) |

State lives in `data/state.php` (JSON behind a PHP exit guard): `shows` and `episodes` keyed by id. New fields need a default in `defaults()`, `show_defaults()` or `episode_defaults()`; `load_state()` merges defaults into older states. Stats live in `data/stats.php`.

## Testing before a pull request

- `php -l` on every PHP file and `node --check assets/admin.js`.
- For location stats, test with a real DB-IP City Lite file (the `python-geoacumen-city` package on PyPI ships one) and compare lookups with the `maxminddb` Python package. `php -S` always sees 127.0.0.1, so call `count_download()` from the CLI with a set `REMOTE_ADDR`.
- Run `php -S 127.0.0.1:8790 index.php` in the repo folder (`index.php` as router), set a password, create a show with a cover, upload an MP3 larger than 2 MB (to test several chunks), publish and schedule episodes, and click through admin and public pages with a headless browser (watch for page errors). Check the feed with `xmllint --noout`.
- The built-in server doesn't read `.htaccess` and doesn't answer range requests; Apache does both. Say so in the PR when a change depends on them.
- GitHub can't be reached from the build environment; say so when a change touches the updater, so the owner tests it on the server.
- Delete the generated `data/` and `media/` afterwards.
