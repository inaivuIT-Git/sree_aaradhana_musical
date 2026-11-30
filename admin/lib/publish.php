<?php
// Publishing: turns pending items into gallery entries and keeps media/ in step with items.json.
// Used by the nightly cron job and by the "Publish now" button.
declare(strict_types=1);

require_once __DIR__ . '/app.php';

/** Files in media/ that the publisher must never delete. */
const SA_MEDIA_KEEP = ['.htaccess', 'index.html', 'gallery.json'];

function sa_media_names(array $item): array
{
    $ext = $item['out'] ?? 'webp';
    return [
        'full' => $item['id'] . '.' . $ext,
        'thumb' => $item['id'] . '-thumb.' . $ext,
    ];
}

/** Makes the full-size and thumbnail copies of a published photo if either is missing. */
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

/** The public list the gallery page reads. Contains only published items and public file names. */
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
        if ($item['type'] === 'photo') {
            $names = sa_media_names($item);
            $entry['full'] = 'media/' . $names['full'];
            $entry['thumb'] = 'media/' . $names['thumb'];
            $entry['width'] = $item['width'] ?? null;
            $entry['height'] = $item['height'] ?? null;
        } else {
            $entry['youtube'] = $item['youtube'];
        }
        $out[] = $entry;
    }
    sa_write_json(sa_media_dir() . '/gallery.json', ['updated' => gmdate('c'), 'items' => $out], 0644);
}

/** Deletes media files that no longer belong to a published photo. */
function sa_remove_orphan_media(array $items): int
{
    $keep = array_flip(SA_MEDIA_KEEP);
    foreach ($items as $item) {
        if (($item['status'] ?? '') === 'published' && $item['type'] === 'photo') {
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
 * Publishes every pending item (when $publishPending is true), rebuilds any missing media files,
 * rewrites media/gallery.json and removes stale files. Returns a summary.
 */
function sa_publish(bool $publishPending = true): array
{
    @ini_set('memory_limit', '512M');
    @set_time_limit(600);
    return sa_with_lock(function () use ($publishPending) {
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
                if ($item['type'] === 'photo') {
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

/** Removes an item and all of its files, then refreshes the public gallery list. */
function sa_delete_item(string $id): bool
{
    return sa_with_lock(function () use ($id) {
        $items = sa_load_items();
        $found = null;
        foreach ($items as $i => $item) {
            if ($item['id'] === $id) {
                $found = $item;
                unset($items[$i]);
                break;
            }
        }
        if ($found === null) {
            return false;
        }
        if ($found['type'] === 'photo') {
            @unlink(sa_data_dir() . '/originals/' . $found['original']);
            @unlink(sa_data_dir() . '/previews/' . $found['id'] . '.jpg');
            foreach (sa_media_names($found) as $name) {
                @unlink(sa_media_dir() . '/' . $name);
            }
        }
        sa_save_items($items);
        sa_write_gallery_json(sa_load_items());
        return true;
    });
}
