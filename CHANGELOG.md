# Changelog

All notable changes to tinyecho. Versions follow `MAJOR.MINOR.PATCH`; while the major version is 0, anything can still change.

## 0.4.0 · 2026-12-20

- Mark chapters while you listen: the episode page in the admin area has a player with an Add chapter button and −5/−1/+1/+5 second steps. Each chapter is its own row: rename it, change its time, move it to where the player is, play from it or delete it (with undo). Edit as text still lets you paste a list
- The player on your pages shows chapters: marks on the progress bar, the current chapter's title, and buttons to jump to the previous or next chapter. The chapter list on the episode page highlights the one playing

## 0.3.0 · 2026-12-20

- New logo: "tiny" in the highlight color, the echo thinning out letter by letter
- The admin area can be added to your phone's home screen like an app
- Show notes and descriptions understand a little Markdown: **bold**, *italic*, [links](…), lists and headings. Plain text works as before
- Chapters: one line per chapter ("12:34 Title"). Apps show them as chapters, the episode page as a list to jump to, and the show notes get them as timestamps
- Transcripts: upload a .vtt or .srt file. Apple Podcasts and other apps can show it, and the episode page shows it with times to jump to
- Episode image: its own artwork per episode, if you like
- Shows: a short description (for search results, shared links, the start and follow page), a banner at the top of the show page, and an icon for browser tabs and home screens
- Support links (Ko-fi, Patreon …) on the show and episode pages and in the feed
- Language is now a list to choose from
- Owner email can be hidden in the feed once Apple and Spotify have confirmed the show
- Advanced: switch the lock off for a move, hide the show from directories, mark it as finished, add an ownership code, and forward the feed after a move
- New episodes reach apps faster: tinyecho tells WebSub and the Podcast Index right after publishing (scheduled ones on the next visit to the admin area or with the cron job)
- Search engines and shared links: structured data for shows and episodes, better previews with banner or episode image
- Start page: a description and an icon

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
