# tinyecho

**A tiny podcast host for your own server.**

tinyecho publishes your podcast from any PHP web host: upload an episode, and it builds the RSS feed that Apple Podcasts, Spotify and every other podcast app read. It also gives each show a simple public page, and an episode list your own website can use.

No database, no framework, no social network features. Just the feed, your files and a small admin area.

Early and changing. See [CHANGELOG.md](CHANGELOG.md) for what's new in each version.

## Features

- **Shows and episodes:** one or more shows, each with its own feed. Episodes have show notes (with a little Markdown), numbers, seasons, trailers and bonus episodes, their own artwork if you like
- **Chapters and transcripts:** mark chapters while you listen to the episode in the admin area (each chapter a row you can rename, retime or delete), or paste simple "12:34 Title" lines; transcripts as .vtt or .srt files. Apps show both, and your player shows chapter marks, the current chapter and buttons to skip between them
- **Faster updates:** after publishing, tinyecho tells WebSub and the Podcast Index, so supporting apps show new episodes within minutes
- **Big uploads:** audio is uploaded in small pieces, so hour-long episodes get past your host's upload limit. The length is read in the browser
- **Scheduling:** set a date in the future and the episode appears on its own. No cron job needed
- **A feed apps accept:** Apple Podcasts tags, Podcasting 2.0 tags (`podcast:guid`, `podcast:locked`, episode and season), and a reminder of what Apple and Spotify still need before you submit
- **Video stays elsewhere:** add the YouTube or Spotify link of an episode's video. It's embedded on the episode page and linked in the show notes, so video files never fill up your server
- **People:** hosts, guests and crew with pictures, on your pages and (via Podcasting 2.0 `podcast:person`) in apps that support it
- **Public pages:** a page for each show (with Episodes and About tabs) and each episode, with a player that keeps playing while you browse
- **Your look:** highlight, background and text colors and a type style per show, used on the pages, the follow page and the player
- **Support links:** Ko-fi, Patreon or your shop, on the pages and in the feed
- **Search friendly:** short descriptions, banners, link previews and structured data for search engines
- **Follow page:** one link with buttons for Apple Podcasts, Spotify, YouTube, Overcast, Pocket Casts and AntennaPod, and the feed to copy
- **Embeddable player:** paste one line into any website to play your newest episodes or a single one
- **Your own website:** every show has an `episodes.json` with everything a website needs to list its episodes
- **Download stats:** counted once per listener, episode and day: apps, devices, time of day and, optionally, country and region. No IP addresses are stored
- **On your phone:** add the admin area to your home screen and it opens like an app
- **One-click updates:** installs new releases from GitHub, with automatic backups and a way back

## Requirements

- A web host with PHP 8.1 or newer, the `curl`, `mbstring` and `zip` extensions, Apache (for the `.htaccess` file) and HTTPS
- Enough space for your audio: an hour at 128 kbps is about 58 MB
- No database: data is stored in protected files in `data/`, audio and images in `media/`
- Optional: about 125 MB more for the location database

## Install

1. **Create a domain or subdomain** for tinyecho in your hosting panel, point it to its own folder and turn on HTTPS (e.g. Let's Encrypt). Podcast apps expect HTTPS.
2. **Upload** all files from this repository into that folder, including the hidden `.htaccess` file. `index.php` must end up at the top level. You don't need to upload `README.md`, `CHANGELOG.md` or `CLAUDE.md`.
3. **Open `https://YOUR-DOMAIN/admin.php`** and choose a password. This creates the `data/` and `media/` folders. If you see an error, make the app folder writable for PHP (usually 755, on some hosts 775).
4. **Create your show:** title, author, description, cover art (a square JPEG or PNG, 1400 to 3000 px), owner email, category and language.
5. **Add an episode:** choose the audio file (MP3 or M4A), fill in the show notes and publish.
6. **Submit the feed:** copy the feed address from the show page (`https://YOUR-DOMAIN/SHOW/feed`) and add it in [Apple Podcasts Connect](https://podcastsconnect.apple.com) and [Spotify for Creators](https://creators.spotify.com). Apple and Spotify send a code to the owner email to confirm the show is yours.
7. **Optional:** once the show is listed, paste its Apple Podcasts, Spotify and YouTube links into the show settings. They appear as buttons on the public page.

## Addresses

For a show with the short name `myshow`:

| Address | What |
|---|---|
| `/admin.php` | Admin area |
| `/` | Start page: a list of your shows, or only a title (Settings) |
| `/myshow/` | The show's page |
| `/myshow/feed` | RSS feed for podcast apps |
| `/myshow/follow` | Follow page with buttons for podcast apps |
| `/myshow/embed` | Player for other websites: newest episodes |
| `/myshow/embed/EPISODE` | Player for one episode |
| `/myshow/episodes.json` | Episodes for your own website (CORS enabled) |
| `/myshow/chapters/ID.json` | An episode's chapters (Podcasting 2.0 JSON) |
| `/myshow/EPISODE` | An episode's page |
| `/myshow/play/ID.mp3` | Counts a download and forwards to the audio file |

The feed address is your show's identity in every podcast app. Choose the domain and short name you want to keep. If you ever move, set **New feed address** in the show settings so apps follow.

## Video

Podcast apps handle video in different ways, and video files are large. tinyecho keeps the audio and leaves the video where it's already hosted:

- **YouTube:** upload the video there and paste its link into the episode. The episode page embeds it (privacy-enhanced, without cookies until played).
- **Spotify:** upload the video to the episode in Spotify for Creators. Spotify shows it instead of the audio; your feed stays the same. Paste the episode link if you want it in the show notes.
- **Apple Podcasts:** Apple's new video format is only available through partner hosts for now, so Apple listeners get the audio.

## Where listeners are

Stats can show the country and region of downloads. For that, tinyecho needs the free [DB-IP City Lite](https://db-ip.com/db/download/ip-to-city-lite) database (about 125 MB, CC BY 4.0) on your server: open **Stats** and tap **Download location database**. Each download's IP address is looked up there and thrown away right after; only the country and region are counted. The daily cron job fetches the new version once a month. Locations are approximate, and Spotify downloads are left out, because Spotify fetches episodes from its own servers.

Apple Podcasts Connect and Spotify for Creators show more about their own listeners (for example how far they listen). Those numbers only exist there.

## Your own website

The easiest way is the embeddable player: the show page in the admin area has the embed code under **Share and embed**, and each episode has its own.

For a fully custom design, each show's `episodes.json` lists the published episodes, newest first, with title, show notes (as text and HTML), date, length, the audio address, the page address and the YouTube video id. For example:

```js
const res = await fetch('https://YOUR-DOMAIN/myshow/episodes.json');
const { show, episodes } = await res.json();
for (const ep of episodes) {
  // ep.title, ep.descriptionHtml, ep.audio, ep.youtubeId, ep.published …
}
```

## Scheduled tasks (cron)

Not needed: scheduled episodes appear on their own. A cron job (hourly or daily) tells WebSub and the Podcast Index when a scheduled episode went live (otherwise that happens on your next visit to the admin area), tidies up unfinished uploads, updates the location database once a month (if you use it) and, if you turn on automatic updates, installs new versions. **Settings → Scheduled tasks** shows the URL:

```
wget -q -O - "https://YOUR-DOMAIN/cron.php?key=YOUR_CRON_KEY"
```

If your host can run PHP directly: `php /path/to/tinyecho/cron.php`

## Updating

**In the app:** Settings → Updates. Enter the GitHub repository you want updates from (e.g. `yourname/tinyecho`), then tap **Check for updates**. If a newer release exists, **Install** does the rest:

1. tinyecho saves a zip of the current program files in `data/backups/` (the newest five are kept).
2. It downloads the release from GitHub and checks that it's complete and that its version matches the release tag.
3. It replaces the program files. `data/` and `media/` are never touched.

**Settings → Earlier versions** lists the backups; **Go back** restores one. For this to work, PHP needs permission to overwrite the app's files, which is the default on most hosts.

**By hand:** replace the program files with the new version. Never overwrite or delete `data/` or `media/`.

### Publishing a release (for maintainers)

1. Set `VERSION` in `lib.php` to the new version, e.g. `0.2.0`, and add an entry to `CHANGELOG.md`.
2. Commit the changes to the repository.
3. Create a release with the tag `v0.2.0`. Don't mark it as a pre-release, because the updater only sees the latest full release.

## Files

| File | Purpose |
|---|---|
| `index.php` | Public side: start page, show and episode pages, feed, `episodes.json`, download counting |
| `admin.php` | Admin area and uploads |
| `cron.php` | Optional daily tasks |
| `lib.php` | Storage, feed, uploads, stats and update logic |
| `geo.php` | Location lookup (a small reader for the DB-IP database) |
| `.htaccess` | Sends every address to `index.php` |
| `assets/` | Styles, admin script, player, logo, icons |
| `data/` | Your settings, shows, episodes, stats, the location database and update backups. Created on first run and blocked from web access |
| `media/` | Audio, images and transcripts, served directly. Created on first run; scripts can't run there |
