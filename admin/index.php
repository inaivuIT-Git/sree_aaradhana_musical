<?php
// Gallery admin panel: one password-protected admin uploads photos and adds YouTube links.
// New items wait as "pending" until the nightly cron job (or "Publish now") puts them on the gallery page.
declare(strict_types=1);

require __DIR__ . '/lib/app.php';
require __DIR__ . '/lib/publish.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https://i.ytimg.com; style-src 'self'; script-src 'self'; frame-ancestors 'none'; form-action 'self'; base-uri 'none'");

try {
    sa_ensure_dirs();
} catch (Throwable $e) {
    http_response_code(500);
    exit('The gallery data folder could not be created. Check folder permissions in hPanel.');
}
sa_start_session();

function sa_flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function sa_redirect(string $anchor = ''): void
{
    header('Location: ./' . ($anchor !== '' ? '#' . $anchor : ''), true, 303);
    exit;
}

/** Converts PHP's $_FILES layout for name="photos[]" into a simple list. */
function sa_uploaded_files(string $field): array
{
    $f = $_FILES[$field] ?? null;
    if (!is_array($f) || !isset($f['name'])) {
        return [];
    }
    if (!is_array($f['name'])) {
        return [$f];
    }
    $list = [];
    foreach ($f['name'] as $i => $name) {
        $list[] = [
            'name' => $name,
            'tmp_name' => $f['tmp_name'][$i],
            'error' => $f['error'][$i],
            'size' => $f['size'][$i],
        ];
    }
    return $list;
}

function sa_upload_error(int $code): string
{
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            return 'is larger than the server allows';
        case UPLOAD_ERR_PARTIAL:
            return 'was only partly uploaded; please try again';
        case UPLOAD_ERR_NO_FILE:
            return 'was not received';
        default:
            return 'could not be uploaded (error ' . $code . ')';
    }
}

/* ---------- Pending photo previews (only for the signed-in admin) ---------- */

if (isset($_GET['preview'])) {
    $id = (string) $_GET['preview'];
    $file = sa_data_dir() . '/previews/' . $id . '.jpg';
    if (!sa_signed_in() || !sa_valid_id($id) || !is_file($file)) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($file));
    header('Cache-Control: private, max-age=3600');
    readfile($file);
    exit;
}

/* ---------- Form actions ---------- */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A request larger than post_max_size arrives with an empty $_POST.
    if (empty($_POST) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        sa_flash('error', 'That upload was too large for the server. Try fewer photos at once.');
        sa_redirect();
    }
    if (!sa_check_csrf()) {
        sa_flash('error', 'Your session expired. Please try again.');
        sa_redirect();
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'setup') {
        if (sa_admin_exists()) {
            sa_redirect();
        }
        $password = (string) ($_POST['password'] ?? '');
        if (sa_login_blocked()) {
            sa_flash('error', 'Too many attempts. Please wait 15 minutes and try again.');
        } elseif (!sa_check_setup_code((string) ($_POST['code'] ?? ''))) {
            sa_record_failure();
            sa_flash('error', 'That setup code is not correct.');
        } elseif (mb_strlen($password) < SA_MIN_PASSWORD) {
            sa_flash('error', 'Please choose a password of at least ' . SA_MIN_PASSWORD . ' characters.');
        } elseif ($password !== (string) ($_POST['confirm'] ?? '')) {
            sa_flash('error', 'The two passwords do not match.');
        } else {
            sa_set_password($password);
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            sa_flash('ok', 'Your admin password is set. You are signed in.');
        }
        sa_redirect();
    }

    if ($action === 'login') {
        if (sa_login_blocked()) {
            sa_flash('error', 'Too many attempts. Please wait 15 minutes and try again.');
        } elseif (sa_verify_password((string) ($_POST['password'] ?? ''))) {
            sa_clear_failures();
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
        } else {
            sa_record_failure();
            sa_flash('error', 'That password is not correct.');
        }
        sa_redirect();
    }

    if (!sa_signed_in()) {
        sa_flash('error', 'Please sign in first.');
        sa_redirect();
    }

    switch ($action) {
        case 'logout':
            $_SESSION = [];
            session_regenerate_id(true);
            sa_redirect();

        case 'upload':
            $event = sa_clean_text((string) ($_POST['event'] ?? ''), SA_MAX_EVENT);
            $caption = sa_clean_text((string) ($_POST['caption'] ?? ''), SA_MAX_CAPTION);
            $files = array_filter(sa_uploaded_files('photos'), fn($f) => $f['error'] !== UPLOAD_ERR_NO_FILE);
            if (!$files) {
                sa_flash('error', 'Please choose at least one photo.');
                sa_redirect('add');
            }
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $added = 0;
            foreach ($files as $file) {
                $label = '"' . sa_clean_text((string) $file['name'], 60) . '"';
                if ($file['error'] !== UPLOAD_ERR_OK) {
                    sa_flash('error', $label . ' ' . sa_upload_error((int) $file['error']) . '.');
                    continue;
                }
                if (!is_uploaded_file($file['tmp_name'])) {
                    sa_flash('error', $label . ' was not a valid upload.');
                    continue;
                }
                if ($file['size'] > SA_MAX_PHOTO_BYTES) {
                    sa_flash('error', $label . ' is larger than 20 MB.');
                    continue;
                }
                $mime = (string) $finfo->file($file['tmp_name']);
                $ext = SA_ALLOWED_PHOTO_TYPES[$mime] ?? null;
                if ($ext === null) {
                    sa_flash('error', $label . ' is not a JPEG, PNG or WebP photo.');
                    continue;
                }
                $id = sa_new_id();
                $original = sa_data_dir() . '/originals/' . $id . '.' . $ext;
                if (!move_uploaded_file($file['tmp_name'], $original)) {
                    sa_flash('error', $label . ' could not be saved.');
                    continue;
                }
                chmod($original, 0640);
                try {
                    sa_make_preview($original, $id);
                } catch (Throwable $e) {
                    @unlink($original);
                    sa_flash('error', $label . ': ' . $e->getMessage());
                    continue;
                }
                sa_with_lock(function () use ($id, $ext, $event, $caption) {
                    $items = sa_load_items();
                    $items[] = [
                        'id' => $id,
                        'type' => 'photo',
                        'status' => 'pending',
                        'event' => $event,
                        'caption' => $caption,
                        'original' => $id . '.' . $ext,
                        'out' => sa_output_ext(),
                        'created' => gmdate('c'),
                    ];
                    sa_save_items($items);
                });
                $added++;
            }
            if ($added > 0) {
                sa_flash('ok', $added . ' photo' . ($added === 1 ? '' : 's') . ' added. They will appear on the gallery after tonight\'s publish, or press "Publish now".');
            }
            sa_redirect('pending');

        case 'youtube':
            $videoId = sa_youtube_id((string) ($_POST['url'] ?? ''));
            if ($videoId === null) {
                sa_flash('error', 'That does not look like a YouTube video link. Copy the link from YouTube\'s Share button.');
                sa_redirect('add');
            }
            $event = sa_clean_text((string) ($_POST['event'] ?? ''), SA_MAX_EVENT);
            $caption = sa_clean_text((string) ($_POST['caption'] ?? ''), SA_MAX_CAPTION);
            sa_with_lock(function () use ($videoId, $event, $caption) {
                $items = sa_load_items();
                $items[] = [
                    'id' => sa_new_id(),
                    'type' => 'youtube',
                    'status' => 'pending',
                    'event' => $event,
                    'caption' => $caption,
                    'youtube' => $videoId,
                    'created' => gmdate('c'),
                ];
                sa_save_items($items);
            });
            sa_flash('ok', 'YouTube video added. It will appear on the gallery after tonight\'s publish, or press "Publish now".');
            sa_redirect('pending');

        case 'update':
            $id = (string) ($_POST['id'] ?? '');
            $event = sa_clean_text((string) ($_POST['event'] ?? ''), SA_MAX_EVENT);
            $caption = sa_clean_text((string) ($_POST['caption'] ?? ''), SA_MAX_CAPTION);
            $updated = sa_with_lock(function () use ($id, $event, $caption) {
                $items = sa_load_items();
                $published = false;
                $found = false;
                foreach ($items as &$item) {
                    if ($item['id'] === $id) {
                        $item['event'] = $event;
                        $item['caption'] = $caption;
                        $published = $item['status'] === 'published';
                        $found = true;
                    }
                }
                unset($item);
                if ($found) {
                    sa_save_items($items);
                    if ($published) {
                        sa_write_gallery_json(sa_load_items());
                    }
                }
                return $found;
            });
            sa_flash($updated ? 'ok' : 'error', $updated ? 'Saved.' : 'That item no longer exists.');
            sa_redirect($id);

        case 'delete':
            $result = sa_delete_item((string) ($_POST['id'] ?? ''));
            if ($result === 'hidden') {
                sa_flash('ok', 'Removed from the gallery. You can show it again from "Removed from the gallery" below.');
            } elseif ($result === 'deleted') {
                sa_flash('ok', 'Deleted.');
            } else {
                sa_flash('error', 'That item no longer exists.');
            }
            sa_redirect($result === 'hidden' ? 'hidden' : '');

        case 'restore':
            $id = (string) ($_POST['id'] ?? '');
            $restored = sa_restore_item($id);
            sa_flash($restored ? 'ok' : 'error', $restored ? 'It is back on the gallery page.' : 'That item could not be found.');
            sa_redirect($id);

        case 'publish_now':
            $result = sa_publish(true);
            if ($result['published'] > 0) {
                sa_flash('ok', $result['published'] . ' item' . ($result['published'] === 1 ? ' is' : 's are') . ' now on the gallery page.');
            } else {
                sa_flash('ok', 'Nothing was waiting to be published.');
            }
            foreach ($result['errors'] as $error) {
                sa_flash('error', 'Not published: ' . $error);
            }
            sa_redirect('published');

        case 'password':
            $new = (string) ($_POST['new'] ?? '');
            if (!sa_verify_password((string) ($_POST['current'] ?? ''))) {
                sa_flash('error', 'Your current password is not correct.');
            } elseif (mb_strlen($new) < SA_MIN_PASSWORD) {
                sa_flash('error', 'Please choose a password of at least ' . SA_MIN_PASSWORD . ' characters.');
            } elseif ($new !== (string) ($_POST['confirm'] ?? '')) {
                sa_flash('error', 'The two new passwords do not match.');
            } else {
                sa_set_password($new);
                session_regenerate_id(true);
                sa_flash('ok', 'Password changed.');
            }
            sa_redirect('account');

        default:
            sa_redirect();
    }
}

/* ---------- Page ---------- */

$flash = $_SESSION['flash'] ?? [];
unset($_SESSION['flash']);
if (sa_signed_in()) {
    try {
        sa_sync_seed();
    } catch (Throwable $e) {
        $flash[] = ['error', 'The existing gallery items could not be loaded: ' . $e->getMessage()];
    }
}
$items = sa_signed_in() ? sa_load_items() : [];
$pending = array_values(array_filter($items, fn($i) => $i['status'] === 'pending'));
$published = array_values(array_filter($items, fn($i) => $i['status'] === 'published'));
$hidden = array_values(array_filter($items, fn($i) => $i['status'] === 'hidden'));
$events = array_values(array_unique(array_filter(array_map(fn($i) => $i['event'] ?? '', $items))));
if (!sa_admin_exists()) {
    sa_ensure_setup_code();
}
$maxUpload = ini_get('upload_max_filesize');
$maxFiles = ini_get('max_file_uploads');

function sa_item_card(array $item, bool $isPending): void
{
    $id = h($item['id']);
    $isSite = sa_is_site_item($item);
    $isHidden = ($item['status'] ?? '') === 'hidden';
    $noun = $item['type'] === 'photo' ? 'photo' : 'video';
    if ($item['type'] === 'photo') {
        if ($isSite) {
            $src = '../' . $item['src'];
        } elseif ($isPending) {
            $src = './?preview=' . rawurlencode($item['id']);
        } else {
            $src = '../media/' . sa_media_names($item)['thumb'];
        }
        $media = '<img src="' . h($src) . '" alt="" loading="lazy">';
        $kind = 'Photo';
    } elseif ($item['type'] === 'videofile') {
        $media = '<video src="../' . h($item['src']) . '" preload="metadata" controls muted playsinline></video>';
        $kind = 'Video file';
    } else {
        $media = '<img src="https://i.ytimg.com/vi/' . h($item['youtube']) . '/mqdefault.jpg" alt="" loading="lazy">';
        $kind = '<a href="https://www.youtube.com/watch?v=' . h($item['youtube']) . '" target="_blank" rel="noopener noreferrer">YouTube video ↗</a>';
    }
    if ($isSite) {
        $kind .= ' · <span class="tag">Original gallery</span>';
    }
    echo '<article class="item', $isHidden ? ' is-hidden' : '', '" id="', $id, '">', $media, '<div class="item-body"><p class="item-kind">', $kind, '</p>';
    echo '<form method="post" class="item-form">', sa_csrf_field(),
        '<input type="hidden" name="action" value="update"><input type="hidden" name="id" value="', $id, '">',
        '<label>Event<input name="event" list="event-names" maxlength="', SA_MAX_EVENT, '" value="', h($item['event'] ?? ''), '"></label>',
        '<label>Caption<input name="caption" maxlength="', SA_MAX_CAPTION, '" value="', h($item['caption'] ?? ''), '"></label>',
        '<button class="secondary">Save</button></form>';
    if ($isHidden) {
        echo '<form method="post" class="delete-form">', sa_csrf_field(),
            '<input type="hidden" name="action" value="restore"><input type="hidden" name="id" value="', $id, '">',
            '<button class="secondary">Show on the gallery again</button></form>';
    } elseif ($isSite) {
        echo '<form method="post" class="delete-form" data-confirm="Remove this ', $noun, ' from the gallery? You can show it again later.">', sa_csrf_field(),
            '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="', $id, '">',
            '<button class="danger">Remove from gallery</button></form>';
    } else {
        echo '<form method="post" class="delete-form" data-confirm="Delete this ', $noun, '? This cannot be undone.">', sa_csrf_field(),
            '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="', $id, '">',
            '<button class="danger">Delete</button></form>';
    }
    echo '</div></article>';
}
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Gallery admin | Sree Aaradhana</title>
<link rel="icon" href="../assets/images/Logo_10.ico">
<link rel="stylesheet" href="admin.css?v=20261130">
<script src="admin.js?v=20261130" defer></script>
</head>
<body>
<header class="bar">
  <a class="brand" href="../gallery.html"><img src="../assets/images/academy-logo.jpeg" alt="" width="40" height="40"> Gallery admin</a>
  <?php if (sa_signed_in()): ?>
  <form method="post"><?= sa_csrf_field() ?><input type="hidden" name="action" value="logout"><button class="link">Sign out</button></form>
  <?php endif; ?>
</header>
<main>
<?php foreach ($flash as [$type, $message]): ?>
  <p class="flash <?= $type === 'ok' ? 'ok' : 'error' ?>" role="status"><?= h($message) ?></p>
<?php endforeach; ?>

<?php if (!sa_admin_exists()): ?>
  <section class="card narrow">
    <h1>Set up the admin password</h1>
    <p>This is a one-time step. To prove you manage this website, open <strong>hPanel → Files → File Manager</strong>, go to the <code>gallery_data</code> folder next to <code>public_html</code>, and open <code>setup-code.txt</code>. Type the code from that file below.</p>
    <form method="post">
      <?= sa_csrf_field() ?><input type="hidden" name="action" value="setup">
      <label>Setup code<input name="code" required autocomplete="off" autocapitalize="characters"></label>
      <label>New password (at least <?= SA_MIN_PASSWORD ?> characters)<input type="password" name="password" required minlength="<?= SA_MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <label>Repeat the password<input type="password" name="confirm" required minlength="<?= SA_MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <button>Save password and sign in</button>
    </form>
  </section>

<?php elseif (!sa_signed_in()): ?>
  <section class="card narrow">
    <h1>Sign in</h1>
    <form method="post">
      <?= sa_csrf_field() ?><input type="hidden" name="action" value="login">
      <label>Password<input type="password" name="password" required autocomplete="current-password" autofocus></label>
      <button>Sign in</button>
    </form>
  </section>

<?php else: ?>
  <datalist id="event-names"><?php foreach ($events as $event): ?><option value="<?= h($event) ?>"><?php endforeach; ?></datalist>

  <section class="card" id="add">
    <h1>Add to the gallery</h1>
    <p class="hint">New items wait below until tonight's automatic publish. Use <strong>Publish now</strong> if they should appear straight away.</p>
    <div class="two">
      <form method="post" enctype="multipart/form-data" class="add-form">
        <?= sa_csrf_field() ?><input type="hidden" name="action" value="upload">
        <h2>Photos</h2>
        <label>Choose photos<input type="file" name="photos[]" accept="image/jpeg,image/png,image/webp" multiple required></label>
        <p class="hint">JPEG, PNG or WebP, up to 20 MB each<?= $maxFiles ? ', ' . h($maxFiles) . ' at a time' : '' ?>. The server's upload limit is <?= h($maxUpload) ?>.</p>
        <label>Event (optional)<input name="event" list="event-names" maxlength="<?= SA_MAX_EVENT ?>" placeholder="e.g. Annual Day 2026"></label>
        <label>Caption for these photos (optional)<input name="caption" maxlength="<?= SA_MAX_CAPTION ?>"></label>
        <button>Upload photos</button>
      </form>
      <form method="post" class="add-form">
        <?= sa_csrf_field() ?><input type="hidden" name="action" value="youtube">
        <h2>YouTube video</h2>
        <label>YouTube link<input name="url" type="url" required placeholder="https://youtu.be/..."></label>
        <p class="hint">On YouTube, press <strong>Share</strong> and copy the link.</p>
        <label>Event (optional)<input name="event" list="event-names" maxlength="<?= SA_MAX_EVENT ?>"></label>
        <label>Caption (optional)<input name="caption" maxlength="<?= SA_MAX_CAPTION ?>"></label>
        <button>Add video</button>
      </form>
    </div>
  </section>

  <section class="card" id="pending">
    <div class="heading-row">
      <h2>Waiting to be published (<?= count($pending) ?>)</h2>
      <?php if ($pending): ?>
      <form method="post"><?= sa_csrf_field() ?><input type="hidden" name="action" value="publish_now"><button>Publish now</button></form>
      <?php endif; ?>
    </div>
    <?php if (!$pending): ?><p class="hint">Nothing is waiting.</p><?php endif; ?>
    <div class="items"><?php foreach ($pending as $item) { sa_item_card($item, true); } ?></div>
  </section>

  <section class="card" id="published">
    <h2>On the gallery page (<?= count($published) ?>)</h2>
    <p class="hint">Newest first, grouped on the website by event. Changes show on the website straight away. <a href="../gallery.html" target="_blank" rel="noopener">View the gallery ↗</a></p>
    <?php if (!$published): ?><p class="hint">Nothing published yet.</p><?php endif; ?>
    <div class="items"><?php foreach ($published as $item) { sa_item_card($item, false); } ?></div>
  </section>

  <?php if ($hidden): ?>
  <section class="card" id="hidden">
    <h2>Removed from the gallery (<?= count($hidden) ?>)</h2>
    <p class="hint">These photos and videos were on the gallery before the admin panel. They are hidden, not deleted. Press <strong>Show on the gallery again</strong> to bring one back.</p>
    <div class="items"><?php foreach ($hidden as $item) { sa_item_card($item, false); } ?></div>
  </section>
  <?php endif; ?>

  <section class="card narrow" id="account">
    <h2>Change password</h2>
    <form method="post">
      <?= sa_csrf_field() ?><input type="hidden" name="action" value="password">
      <label>Current password<input type="password" name="current" required autocomplete="current-password"></label>
      <label>New password (at least <?= SA_MIN_PASSWORD ?> characters)<input type="password" name="new" required minlength="<?= SA_MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <label>Repeat the new password<input type="password" name="confirm" required minlength="<?= SA_MIN_PASSWORD ?>" autocomplete="new-password"></label>
      <button class="secondary">Change password</button>
    </form>
  </section>
<?php endif; ?>
</main>
</body>
</html>
