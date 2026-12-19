# Changelog

All notable changes to tinyecho. Versions follow `MAJOR.MINOR.PATCH`; while the major version is 0, anything can still change.

## 0.2.0 · 2026-12-20

- People: hosts, guests and crew with picture, role and link. Hosts appear on every episode, guests on the episodes you pick. They show on the public pages and, in apps that support it, in the feed (podcast:person)
- Up to three categories per show. Apple only uses the first, some other apps list the show under all of them
- Looks per show: highlight color, your own background and text colors (or light and dark following the visitor's device), and a type style: sans, serif, rounded or mono. With a live preview
- Show page with Episodes and About tabs, play buttons and a player that stays at the bottom while you scroll
- Follow page (SHOW/follow) with buttons for Apple Podcasts, Spotify, YouTube, Overcast, Pocket Casts and AntennaPod, and the feed address to copy
- Embeddable player for your website: the newest episodes with a list, or a single episode. Embed codes under Share and embed and on each episode
- Episode pages show who's in the episode and use the new player
- Stats: where listeners are (country and region), devices, time of day and day of the week. Locations come from the free DB-IP database, which you download once in Stats; IP addresses are still never stored. With a cron job it updates monthly
- Settings: the timezone is now a list to choose from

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
