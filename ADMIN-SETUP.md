# Gallery admin panel: setup and use

The admin panel lets one admin add photos and YouTube videos to the website's gallery. New items wait as **pending**. Every night a Hostinger cron job publishes them to `gallery.html`. The admin can also press **Publish now**.

The whole gallery page is built from the published list (`media/gallery.json`) and grouped by event, newest first. The photos and videos that were on the gallery before the admin panel are listed in `assets/data/gallery-seed.json`. They are imported automatically, marked **Original gallery** in the admin panel, and can be edited like any other item. Until the first publish on a server, the gallery page shows the seed list directly.

It runs on the existing Hostinger plan with PHP. No database and no extra services are needed.

## How it fits together

| Where | What | In git? |
| --- | --- | --- |
| `public_html/admin/` | The admin page (`index.php`), the nightly job (`cron-publish.php`) and shared code (`lib/`) | Yes |
| `gallery_data/` (next to `public_html`, **outside** the website) | Original uploads, pending previews, `items.json` (the list of every item), the admin password hash, sign-in attempts | No, and not reachable from the web |
| `public_html/media/` | Resized WebP photos, thumbnails and `gallery.json`, which the gallery page reads | No (ignored by git; only its `.htaccess` is tracked) |
| `public_html/assets/data/gallery-seed.json` | The original gallery's photos and videos, imported once | Yes |

Because the originals live outside `public_html`, a Git deploy can never delete them. If `media/` is ever emptied, the next publish (nightly or **Publish now**) rebuilds every photo from the originals.

## One-time setup in hPanel

1. **Deploy** this branch as usual (hPanel → Websites → sreeaaradhana.in → Advanced → Git → Deploy).
2. **Set the admin password.**
   1. Open `https://www.sreeaaradhana.in/admin/`. The page asks for a setup code and creates the `gallery_data` folder.
   2. In hPanel → Files → **File Manager**, open the `gallery_data` folder next to `public_html` and open `setup-code.txt`.
   3. Type that code on the setup page, choose a password of at least 10 characters, and save. The code file is deleted automatically.
3. **Add the nightly cron job.** hPanel → Advanced → **Cron Jobs**:
   - Type: **PHP**, or **Custom** with the command below.
   - Command (replace `u123456789` with your account's user name, shown in File Manager's path):
     ```
     php /home/u123456789/domains/sreeaaradhana.in/public_html/admin/cron-publish.php
     ```
   - Schedule: every day at **2:00 AM**. Hostinger's cron uses the server's clock. If that is UTC, 2:00 AM India time is **20:30 UTC** (minute `30`, hour `20`).
   - The cron output shows lines like `published 3, rebuilt 0, removed 0 stale file(s)`.
4. **Optional: allow bigger uploads.** hPanel → Advanced → **PHP Configuration** → PHP options: `upload_max_filesize` (for example `25M`), `post_max_size` (for example `200M`) and `max_file_uploads` (for example `30`). The admin page shows the current limit.

## Using it

- **Photos:** choose one or many JPEG, PNG or WebP photos, up to 20 MB each. Add an event name (photos with the same event are grouped on the gallery page) and an optional caption. Phone photos are turned the right way up, resized to 1600 px and converted to WebP when published.
- **Videos:** paste a YouTube link from YouTube's **Share** button. Videos are not uploaded to the server.
- **Pending items** can be edited or deleted before publishing. **Publish now** publishes them straight away.
- **Published items** can have their event or caption changed, which shows on the website immediately, or be deleted.
- **Original gallery items** have **Remove from gallery** instead of Delete. Their files belong to the git repository, so they are only hidden. They appear under **Removed from the gallery**, with **Show on the gallery again** to bring them back. A removed item is not re-imported later.
- **Forgotten password:** delete `gallery_data/admin.json` in File Manager, then open `/admin/` again to set a new password with a fresh setup code.

## Security

- The password is stored only as a hash in `gallery_data/admin.json`, outside the website.
- After 5 wrong passwords from one address, or 30 in total, sign-in is paused for 15 minutes.
- Every form carries a CSRF token. The session cookie is HTTP-only, `SameSite=Strict` and sent only to `/admin/`, and it expires after an hour without activity.
- Uploads are checked by their contents, not their names, saved under random names, and re-encoded before publishing, which strips anything hidden inside them.
- `admin/lib/` and `admin/cron-publish.php` are blocked from the web, the cron job also refuses to run outside the command line, and `media/` cannot run scripts.
- The admin page sends a strict Content-Security-Policy and is marked `noindex`.

## Local testing

```bash
SA_DATA_DIR=/tmp/sa-gallery-data php -S localhost:8092
```

Then open http://localhost:8092/admin/. `SA_DATA_DIR` keeps test data away from the real `gallery_data` location. The PHP built-in server ignores `.htaccess`, so check the blocked paths after deploying.
