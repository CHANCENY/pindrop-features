# Sunnify Downloader (`sunnify_downloader`) for Pindrop CMS

A queue-based Spotify downloader built on the **Sunnify v2.4.3** standalone CLI.
Admins queue Spotify track / album / playlist links; a cron subscriber runs the
Sunnify binary and delivers finished album folders into the `music_cron` inbox
(`sites/default/files/music/albums/untrace`) by default, so downloads flow into
the `music` plugin automatically.

Requires: `cron`. **No `ffmpeg_worker` dependency**: the Sunnify binaries bundle
ffmpeg and yt-dlp (confirmed with `sunnify doctor`).

> This replaces the earlier `spotdl_downloader` plugin (same design, different
> engine, new names: `sunnify_links` table, `SunnifyController.*` routes,
> `sunnify_downloader_links` permission). Nothing to migrate if you never
> installed that one.

## Install

```bash
cp -r sunnify_downloader /path/to/pindrop/modules/
./pindro plugin:enable sunnify_downloader
./pindro sunnify:install     # ~200MB; SHA256-checked against the release's checksums.txt
./pindro sunnify:version     # sunnify 2.4.3
./pindro sunnify:doctor      # ffmpeg / config / Spotify reachability
```

| OS | Asset |
|---|---|
| Linux (x86_64 only) | `Sunnify-Linux` |
| Windows | `Sunnify-Windows-CLI.exe` (the console build) |
| macOS | not supplied: set `SUNNIFY_BINARY` to the executable inside the app bundle |

Binaries are downloaded rather than bundled (≈200MB). The installer streams to a
`.part` file and only moves it into place if the hash matches the release's
`checksums.txt`; if that file can't be fetched it refuses to install.

Then create a scheduler job in the cron admin UI under **Sunnify Downloader
Cron** pointing at **Sunnify Downloader Cron Subscriber**, and queue links at
`/admin/sunnify/links` (permission `sunnify_downloader_links`, super_admin by default).

Use **Import links from a file** on the add-link page to queue links in bulk
from CSV, XLS or XLSX. Provide one Spotify URL per row, or use `Link`, `Name`
and `Local Path` columns; the latter two are optional. Invalid and duplicate
rows are skipped and reported individually.

## How a run works

- **One link per run**; the schedule cadence sets throughput.
- **Atomic claim**: `pending → downloading` is a conditional UPDATE, so
  overlapping runs can't take the same link. Sunnify also keeps its own
  per-folder pid lock.
- **Real outcome tracking**: the plugin reads Sunnify's `--json` NDJSON stream
  (`track_done`, `track_skipped`, `warning`, `error`, `run_summary`) and its
  documented exit codes (0 ok · 1 some failed · 2 usage · 3 fatal).
- **Retries are cheap**: Sunnify skips tracks already on disk, so a retry only
  re-attempts what failed. Up to 3 attempts. Fatal errors (`invalid_url`,
  `ffmpeg_missing`, `out_dir_unusable`, `conflicting_flags`) skip the retries.
- **Partial results**: if some tracks keep failing, the last attempt delivers
  what was downloaded and marks the link `completed`, with the failed titles
  kept in `last_error`.
- A link stuck in `downloading` for 6 hours (crashed run) is recovered automatically.

## Staging and hand-off

Sunnify creates one subfolder per album/playlist inside `--out` and leaves a
resume manifest (`.sunnify-manifest.jsonl`) and a run lock beside the audio.
Downloading straight into `untrace/` would show half-finished albums to
`music_cron` and leave dotfiles that stop it removing emptied folders. So:

1. Each link downloads into `var/sunnify_staging/link-<id>/` (outside the web
   root; reused across retries).
2. When done, finished folders are moved into the link's `local_path`
   (a single `rename`, or a per-file merge if the folder exists / the move
   crosses filesystems) **without** the Sunnify dotfiles.
3. A single-track link has no folder of its own, so it is filed under a folder
   named after the link's **Name**.

Files are named `01. Title - Artist.mp3` (`--track-numbers`), which is the
leading-number format `music_cron` already parses for track order.

## Safety

`local_path` must resolve inside `sites/default/files` (`..` tricks rejected).
URLs must be `https://open.spotify.com/{track|album|playlist}/…`. Arguments are
passed as an argv array, never through a shell. Delete and requeue are POST-only.
Sunnify's config, logs and unpack directory live in `var/sunnify_home`
(its `HOME`/`XDG_*`/`TMPDIR` are redirected there), outside the web root.

## Optional environment settings

`SUNNIFY_BINARY`, `SUNNIFY_FORMAT` (mp3 default | m4a | opus | flac | wav),
`SUNNIFY_QUALITY` (128|192|256|320), `SUNNIFY_SAMPLE_RATE` (auto|44100|48000),
`SUNNIFY_LOOSE_MATCH` (1/true: fall back to the closest YouTube match),
`SUNNIFY_TIMEOUT` (seconds, default 10800).
Use mp3, m4a, flac or wav if the output feeds `music_cron`: it does not
recognise `.opus` files.

## CLI

`sunnify:install [--force] [--all]`, `sunnify:version`, `sunnify:doctor`,
`sunnify:info -u <url>`, `sunnify:download -u <url> [-d <dir>] [-n <name>]`,
`sunnify:run`, `sunnify:help`.

## Known limits / unverified

- **Not run end to end.** The build sandbox can't reach Spotify or YouTube.
  Verified against the real v2.4.3 Linux binary: it runs, its `--help` matches
  every flag used here, `doctor` reports the bundled ffmpeg, the `error`
  events/exit code 3 for an invalid URL and a network failure match what this
  plugin parses, and the Linux hash matches `checksums.txt`. The successful
  paths (`track_done`/`run_summary`, folder layout, hand-off) follow
  Sunnify's CLI reference and source but were not exercised. Run
  `sunnify:download` once with a real link before scheduling.
- **Playlists vs `music_cron`.** A playlist lands in one folder with many
  artists; `music_cron` assumes one artist per folder and skips tracks that
  don't match the first one. Prefer album or track links for the inbox.
- **Artist tags.** Collaboration tracks may carry several artists in the
  `artist` tag, which `music_cron` also treats as a mismatch; preferring the
  `album_artist` tag there would fix it. Not changed here.
- **Artist pages are not supported** by Sunnify (track, album, playlist only).
- The PyInstaller binary unpacks ~200MB into `TMPDIR` on every run (set to
  `var/sunnify_home/tmp`); don't put that on a `noexec` mount.
- Hosts with an arm64 CPU need their own build via `SUNNIFY_BINARY`.

Use only for content you have the right to download and keep.
