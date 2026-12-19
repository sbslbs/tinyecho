# Changelog

All notable changes to tinyecho. Versions follow `MAJOR.MINOR.PATCH`; while the major version is 0, anything can still change.

## 0.1.1 · 2026-12-19

- Admin: a message like "Saved." now shows once, after the action, instead of on every page until you sign out

## 0.1.0 · 2026-12-19

First version.

- Shows: title, author, description, cover art, owner email, category, language, explicit, episodic or serial, copyright, links to Apple Podcasts, Spotify and YouTube, a page color, and a new feed address for moving later
- Episodes: audio upload in 2 MB pieces (MP3 or M4A, length read in the browser), show notes, number, season, full episode, trailer or bonus, explicit, YouTube and Spotify video links
- Draft, publish or schedule: a date in the future publishes on its own, without a cron job
- RSS feed per show with Apple Podcasts and Podcasting 2.0 tags, and a reminder of what Apple and Spotify still need
- Public start page, show pages and episode pages with a player, the YouTube video and listen buttons
- `episodes.json` per show for your own website
- Download stats: once per listener, episode and day, per app, without storing IP addresses
- Updates from GitHub releases with backups and a way back; optional daily cron job
