<?php
// Publishing: turns pending items into gallery entries and keeps media/ in step with items.json.
// Used by the nightly cron job and by the "Publish now" button.
//
// Two kinds of items:
//  - Uploaded items (photos uploaded in the admin panel, YouTube links added there). Their files live in
//    gallery_data/ and media/, and deleting them removes those files.
//  - Site items (id starts with "site-"): photos and videos that were on gallery.html before the admin
//    panel, listed in assets/data/gallery-seed.json. Their files are part of the git repository, so the
//    admin panel never deletes them; removing one only hides it, and it can be shown again.
declare(strict_types=1);

require_once __DIR__ . '/app.php';

/** Files in media/ that the publisher must never delete. */
const SA_MEDIA_KEEP = ['.htaccess', 'index.html', 'gallery.json'];

function sa_is_site_item(array $item): bool
{
    return str_starts_with((string) ($item['id'] ?? ''), 'site-');
}

/** A safe path to a file inside assets/, as used by site items. */
function sa_valid_site_path(string $path): bool
{
    return (bool) preg_match('~^assets/[A-Za-z0-9_./-]+\.(jpe?g|png|webp|mp4)$~i', $path) && !str_contains($path, '..');
}

function sa_media_names(array $item): array
{
    $ext = $item['out'] ?? 'webp';
    return [
        'full' => $item['id'] . '.' . $ext,
        'thumb' => $item['id'] . '-thumb.' . $ext,
    ];
}

/**
 * Adds each item from assets/data/gallery-seed.json to items.json the first time it is seen.
 * Remembers what was imported, so an item the admin removed is not brought back. Call while holding the lock.
 */
function sa_import_seed(): int
{
    $seed = sa_read_json(sa_site_dir() . '/assets/data/gallery-seed.json', []);
    $importedFile = sa_data_dir() . '/seed-imported.json';
    $imported = array_flip(sa_read_json($importedFile, []));
    $items = sa_load_items();
    $existing = array_flip(array_column($items, 'id'));
    $added = 0;
    foreach ($seed['items'] ?? [] as $s) {
        $id = (string) ($s['id'] ?? '');
        if (!preg_match('/^site-[a-z0-9-]{1,40}$/', $id) || isset($imported[$id])) {
            continue;
        }
        $imported[$id] = true;
        if (isset($existing[$id])) {
            continue;
        }
        $item = [
            'id' => $id,
            'type' => (string) ($s['type'] ?? ''),
            'status' => 'published',
            'event' => sa_clean_text((string) ($s['event'] ?? ''), SA_MAX_EVENT),
            'caption' => sa_clean_text((string) ($s['caption'] ?? ''), SA_MAX_CAPTION),
            'created' => (string) ($s['created'] ?? '2026-01-01T00:00:00+00:00'),
            'published' => (string) ($s['created'] ?? ''),
        ];
        if ($item['type'] === 'photo' && sa_valid_site_path((string) ($s['full'] ?? ''))) {
            $item['src'] = $s['full'];
        } elseif ($item['type'] === 'videofile' && sa_valid_site_path((string) ($s['video'] ?? ''))) {
            $item['src'] = $s['video'];
        } elseif ($item['type'] === 'youtube' && preg_match('/^[A-Za-z0-9_-]{11}$/', (string) ($s['youtube'] ?? ''))) {
            $item['youtube'] = $s['youtube'];
        } else {
            continue;
        }
        $items[] = $item;
        $added++;
    }
    if ($added > 0) {
        sa_save_items($items);
    }
    sa_write_json($importedFile, array_keys($imported), 0640);
    return $added;
}

/** Imports any new site items and refreshes gallery.json if something was added. Used when the admin page opens. */
function sa_sync_seed(): void
{
    sa_with_lock(function () {
        if (sa_import_seed() > 0 || !is_file(sa_media_dir() . '/gallery.json')) {
            sa_write_gallery_json(sa_load_items());
        }
    });
}

/** Makes the full-size and thumbnail copies of a published uploaded photo if either is missing. */
function sa_render_photo(array &$item): void
{
    $names = sa_media_names($item);
    $full = sa_media_dir() . '/' . $names['full'];
    $thumb = sa_media_dir() . '/' . $names['thumb'];
    if (is_file($full) && is_file($thumb) && !empty($item['width'])) {
        return;
    }
    $original = sa_data_dir() . '/originals/' . $item['original'];
    if (!is_file($original)) {
        throw new RuntimeException('Original file missing for ' . $item['id']);
    }
    // GD images are freed automatically when they go out of scope (PHP 8+).
    $image = sa_open_image($original);
    [$w, $h] = sa_save_resized($image, $full, SA_FULL_WIDTH, 80);
    sa_save_resized($image, $thumb, SA_THUMB_WIDTH, 78);
    $item['width'] = $w;
    $item['height'] = $h;
}

/** The public list the gallery page reads. Contains only published items and public file paths. */
function sa_write_gallery_json(array $items): void
{
    $out = [];
    foreach ($items as $item) {
        if (($item['status'] ?? '') !== 'published') {
            continue;
        }
        $entry = [
            'id' => $item['id'],
            'type' => $item['type'],
            'event' => $item['event'] ?? '',
            'caption' => $item['caption'] ?? '',
            'published' => $item['published'] ?? '',
        ];
        if ($item['type'] === 'photo' && isset($item['src'])) {
            $entry['full'] = $item['src'];
            $entry['thumb'] = $item['src'];
        } elseif ($item['type'] === 'photo') {
            $names = sa_media_names($item);
            $entry['full'] = 'media/' . $names['full'];
            $entry['thumb'] = 'media/' . $names['thumb'];
            $entry['width'] = $item['width'] ?? null;
            $entry['height'] = $item['height'] ?? null;
        } elseif ($item['type'] === 'videofile') {
            $entry['video'] = $item['src'];
        } else {
            $entry['youtube'] = $item['youtube'];
        }
        $out[] = $entry;
    }
    sa_write_json(sa_media_dir() . '/gallery.json', ['updated' => gmdate('c'), 'items' => $out], 0644);
}

/** Deletes media files that no longer belong to a published uploaded photo. */
function sa_remove_orphan_media(array $items): int
{
    $keep = array_flip(SA_MEDIA_KEEP);
    foreach ($items as $item) {
        if (($item['status'] ?? '') === 'published' && $item['type'] === 'photo' && !sa_is_site_item($item)) {
            foreach (sa_media_names($item) as $name) {
                $keep[$name] = true;
            }
        }
    }
    $removed = 0;
    foreach (scandir(sa_media_dir()) ?: [] as $name) {
        if ($name === '.' || $name === '..' || isset($keep[$name])) {
            continue;
        }
        // Only touch files this publisher created.
        if (preg_match('/^\d{8}-[0-9a-f]{12}(-thumb)?\.(webp|jpg)$/', $name) && is_file(sa_media_dir() . '/' . $name)) {
            unlink(sa_media_dir() . '/' . $name);
            $removed++;
        }
    }
    return $removed;
}

/**
 * Imports new site items, publishes every pending item (when $publishPending is true), rebuilds any
 * missing media files, rewrites media/gallery.json and removes stale files. Returns a summary.
 */
function sa_publish(bool $publishPending = true): array
{
    @ini_set('memory_limit', '512M');
    @set_time_limit(600);
    return sa_with_lock(function () use ($publishPending) {
        sa_import_seed();
        $items = sa_load_items();
        $summary = ['published' => 0, 'rebuilt' => 0, 'removed' => 0, 'errors' => []];
        foreach ($items as &$item) {
            $wasPending = ($item['status'] ?? '') === 'pending';
            if ($wasPending && !$publishPending) {
                continue;
            }
            if (!$wasPending && ($item['status'] ?? '') !== 'published') {
                continue;
            }
            try {
                if ($item['type'] === 'photo' && !sa_is_site_item($item)) {
                    $names = sa_media_names($item);
                    $hadFiles = is_file(sa_media_dir() . '/' . $names['full']) && is_file(sa_media_dir() . '/' . $names['thumb']);
                    sa_render_photo($item);
                    if (!$wasPending && !$hadFiles) {
                        $summary['rebuilt']++;
                    }
                }
                if ($wasPending) {
                    $item['status'] = 'published';
                    $item['published'] = gmdate('c');
                    $summary['published']++;
                }
            } catch (Throwable $e) {
                $summary['errors'][] = $item['id'] . ': ' . $e->getMessage();
            }
        }
        unset($item);
        sa_save_items($items);
        sa_write_gallery_json(sa_load_items());
        $summary['removed'] = sa_remove_orphan_media($items);
        return $summary;
    });
}

/** Small preview shown in the admin list while a photo is still pending. */
function sa_make_preview(string $originalPath, string $id): void
{
    $image = sa_open_image($originalPath);
    sa_save_resized($image, sa_data_dir() . '/previews/' . $id . '.jpg', SA_PREVIEW_WIDTH, 75);
}

/**
 * Removes an item from the gallery. Uploaded items are deleted with their files.
 * Site items are only hidden (their files belong to the repository) and can be shown again.
 * Returns 'deleted', 'hidden' or null when the item does not exist.
 */
function sa_delete_item(string $id): ?string
{
    return sa_with_lock(function () use ($id) {
        $items = sa_load_items();
        $result = null;
        foreach ($items as $i => $item) {
            if ($item['id'] !== $id) {
                continue;
            }
            if (sa_is_site_item($item)) {
                $items[$i]['status'] = 'hidden';
                $result = 'hidden';
            } else {
                if ($item['type'] === 'photo') {
                    @unlink(sa_data_dir() . '/originals/' . $item['original']);
                    @unlink(sa_data_dir() . '/previews/' . $item['id'] . '.jpg');
                    foreach (sa_media_names($item) as $name) {
                        @unlink(sa_media_dir() . '/' . $name);
                    }
                }
                unset($items[$i]);
                $result = 'deleted';
            }
            break;
        }
        if ($result !== null) {
            sa_save_items($items);
            sa_write_gallery_json(sa_load_items());
        }
        return $result;
    });
}

/** Shows a hidden site item on the gallery again. */
function sa_restore_item(string $id): bool
{
    return sa_with_lock(function () use ($id) {
        $items = sa_load_items();
        $found = false;
        foreach ($items as &$item) {
            if ($item['id'] === $id && ($item['status'] ?? '') === 'hidden') {
                $item['status'] = 'published';
                $found = true;
            }
        }
        unset($item);
        if ($found) {
            sa_save_items($items);
            sa_write_gallery_json(sa_load_items());
        }
        return $found;
    });
}
