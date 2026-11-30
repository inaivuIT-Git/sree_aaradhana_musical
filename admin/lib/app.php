<?php
// Shared code for the gallery admin panel and the nightly publish job.
// This folder is blocked from the web by admin/lib/.htaccess; the files only define functions.
declare(strict_types=1);

const SA_MAX_PHOTO_BYTES = 20 * 1024 * 1024; // per photo
const SA_MAX_PHOTO_PIXELS = 40000000;        // about 40 megapixels, keeps memory use safe
const SA_MAX_CAPTION = 160;
const SA_MAX_EVENT = 80;
const SA_FULL_WIDTH = 1600;
const SA_THUMB_WIDTH = 600;
const SA_PREVIEW_WIDTH = 320;
const SA_MIN_PASSWORD = 10;
const SA_LOGIN_MAX_FAILS = 5;      // per IP address within the window
const SA_LOGIN_MAX_GLOBAL = 30;    // all IP addresses together within the window
const SA_LOGIN_WINDOW = 900;       // 15 minutes
const SA_SESSION_IDLE = 3600;      // sign out after an hour without activity

/* ---------- Paths ---------- */

/** The website folder (public_html), which is the git checkout. */
function sa_site_dir(): string
{
    return dirname(__DIR__, 2);
}

/** Private data folder next to public_html, outside the website and outside git. */
function sa_data_dir(): string
{
    $override = getenv('SA_DATA_DIR');
    if (is_string($override) && $override !== '') {
        return rtrim($override, '/');
    }
    return dirname(__DIR__, 3) . '/gallery_data';
}

/** Public folder for processed photos and gallery.json. Ignored by git. */
function sa_media_dir(): string
{
    return sa_site_dir() . '/media';
}

function sa_ensure_dirs(): void
{
    $dirs = [
        sa_data_dir() => 0750,
        sa_data_dir() . '/originals' => 0750,
        sa_data_dir() . '/previews' => 0750,
        sa_media_dir() => 0755,
    ];
    foreach ($dirs as $dir => $mode) {
        if (!is_dir($dir) && !mkdir($dir, $mode, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create folder: ' . basename($dir));
        }
    }
}

/* ---------- JSON storage ---------- */

function sa_read_json(string $file, array $default): array
{
    if (!is_file($file)) {
        return $default;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : $default;
}

function sa_write_json(string $file, array $data, int $mode = 0640): void
{
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || file_put_contents($tmp, $json) === false) {
        @unlink($tmp);
        throw new RuntimeException('Could not save ' . basename($file));
    }
    chmod($tmp, $mode);
    if (!rename($tmp, $file)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save ' . basename($file));
    }
}

/** Run $fn while holding an exclusive lock, so the admin panel and the cron job never write at the same time. */
function sa_with_lock(callable $fn)
{
    sa_ensure_dirs();
    $handle = fopen(sa_data_dir() . '/.lock', 'c');
    if ($handle === false || !flock($handle, LOCK_EX)) {
        throw new RuntimeException('Could not lock the gallery data.');
    }
    try {
        return $fn();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function sa_items_file(): string
{
    return sa_data_dir() . '/items.json';
}

/** All items, newest first. Each item is pending or published. */
function sa_load_items(): array
{
    return sa_read_json(sa_items_file(), []);
}

function sa_save_items(array $items): void
{
    usort($items, fn($a, $b) => strcmp($b['created'], $a['created']));
    sa_write_json(sa_items_file(), array_values($items));
}

function sa_new_id(): string
{
    return gmdate('Ymd') . '-' . bin2hex(random_bytes(6));
}

function sa_valid_id(string $id): bool
{
    return (bool) preg_match('/^\d{8}-[0-9a-f]{12}$/', $id);
}

/* ---------- Text clean-up ---------- */

function sa_clean_text(string $value, int $max): string
{
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '';
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    return mb_substr($value, 0, $max);
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- YouTube ---------- */

/** Returns the 11-character video ID from a YouTube link, or null. */
function sa_youtube_id(string $url): ?string
{
    $url = trim($url);
    $patterns = [
        '~^https?://(?:www\.|m\.)?youtube\.com/watch\?(?:.*&)?v=([A-Za-z0-9_-]{11})(?:[&#].*)?$~',
        '~^https?://(?:www\.|m\.)?youtube\.com/(?:shorts|embed|live)/([A-Za-z0-9_-]{11})(?:[/?#].*)?$~',
        '~^https?://youtu\.be/([A-Za-z0-9_-]{11})(?:[/?#].*)?$~',
        '~^https?://(?:www\.)?youtube-nocookie\.com/embed/([A-Za-z0-9_-]{11})(?:[/?#].*)?$~',
    ];
    foreach ($patterns as $pattern) {
        if (preg_match($pattern, $url, $m)) {
            return $m[1];
        }
    }
    return null;
}

/* ---------- Images ---------- */

const SA_ALLOWED_PHOTO_TYPES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

/** Opens a photo with GD, turned the right way up. */
function sa_open_image(string $path)
{
    $info = @getimagesize($path);
    if ($info === false) {
        throw new RuntimeException('This file is not a readable photo.');
    }
    [$width, $height] = $info;
    if ($width < 1 || $height < 1 || $width * $height > SA_MAX_PHOTO_PIXELS) {
        throw new RuntimeException('This photo is too large in pixels. Please use one under 40 megapixels.');
    }
    switch ($info[2]) {
        case IMAGETYPE_JPEG:
            $image = @imagecreatefromjpeg($path);
            break;
        case IMAGETYPE_PNG:
            $image = @imagecreatefrompng($path);
            break;
        case IMAGETYPE_WEBP:
            $image = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
            break;
        default:
            $image = false;
    }
    if (!$image) {
        throw new RuntimeException('This photo could not be opened. Please use a JPEG, PNG or WebP file.');
    }
    if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated) {
                $image = $rotated;
            }
        }
    }
    return $image;
}

/** True when the server can write WebP; otherwise photos are saved as JPEG. */
function sa_output_ext(): string
{
    return function_exists('imagewebp') ? 'webp' : 'jpg';
}

/**
 * Saves a resized copy of $image no wider than $maxWidth, on a white background.
 * Re-encoding also strips anything hidden in the original file. Returns [width, height].
 */
function sa_save_resized($image, string $dest, int $maxWidth, int $quality): array
{
    $srcW = imagesx($image);
    $srcH = imagesy($image);
    $w = min($srcW, $maxWidth);
    $h = max(1, (int) round($srcH * $w / $srcW));
    $canvas = imagecreatetruecolor($w, $h);
    imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
    imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $srcW, $srcH);
    $tmp = $dest . '.tmp-' . bin2hex(random_bytes(4));
    $ok = str_ends_with($dest, '.webp') ? imagewebp($canvas, $tmp, $quality) : imagejpeg($canvas, $tmp, $quality);
    if (!$ok || !rename($tmp, $dest)) {
        @unlink($tmp);
        throw new RuntimeException('Could not save the resized photo.');
    }
    chmod($dest, 0644);
    return [$w, $h];
}

/* ---------- Requests, sessions and sign-in ---------- */

function sa_is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function sa_start_session(): void
{
    session_name('sa_admin');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/admin/',
        'secure' => sa_is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
    ini_set('session.use_strict_mode', '1');
    session_start();
    $now = time();
    if (isset($_SESSION['last_seen']) && $now - (int) $_SESSION['last_seen'] > SA_SESSION_IDLE) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    $_SESSION['last_seen'] = $now;
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function sa_csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

function sa_check_csrf(): bool
{
    $sent = $_POST['csrf'] ?? '';
    return is_string($sent) && hash_equals((string) ($_SESSION['csrf'] ?? ''), $sent);
}

function sa_admin_file(): string
{
    return sa_data_dir() . '/admin.json';
}

function sa_admin_exists(): bool
{
    return is_file(sa_admin_file());
}

function sa_setup_code_file(): string
{
    return sa_data_dir() . '/setup-code.txt';
}

/** Creates the one-time setup code file if needed. Only someone with access to the server files can read it. */
function sa_ensure_setup_code(): void
{
    if (sa_admin_exists() || is_file(sa_setup_code_file())) {
        return;
    }
    sa_ensure_dirs();
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 10; $i++) {
        $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    file_put_contents(sa_setup_code_file(), $code . "\n");
    chmod(sa_setup_code_file(), 0600);
}

function sa_check_setup_code(string $code): bool
{
    if (!is_file(sa_setup_code_file())) {
        return false;
    }
    $expected = trim((string) file_get_contents(sa_setup_code_file()));
    return $expected !== '' && hash_equals($expected, strtoupper(trim($code)));
}

function sa_set_password(string $password): void
{
    sa_write_json(sa_admin_file(), ['hash' => password_hash($password, PASSWORD_DEFAULT), 'changed' => gmdate('c')], 0600);
    @unlink(sa_setup_code_file());
}

function sa_verify_password(string $password): bool
{
    $admin = sa_read_json(sa_admin_file(), []);
    $hash = (string) ($admin['hash'] ?? '');
    if ($hash === '' || !password_verify($password, $hash)) {
        return false;
    }
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        sa_set_password($password);
    }
    return true;
}

function sa_client_ip(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}

function sa_attempts_file(): string
{
    return sa_data_dir() . '/login-attempts.json';
}

/** Recent failed sign-ins, older ones dropped. */
function sa_recent_failures(): array
{
    $cutoff = time() - SA_LOGIN_WINDOW;
    $all = sa_read_json(sa_attempts_file(), []);
    return array_values(array_filter($all, fn($a) => is_array($a) && ($a['t'] ?? 0) > $cutoff));
}

function sa_login_blocked(): bool
{
    $recent = sa_recent_failures();
    $ip = sa_client_ip();
    $mine = array_filter($recent, fn($a) => ($a['ip'] ?? '') === $ip);
    return count($mine) >= SA_LOGIN_MAX_FAILS || count($recent) >= SA_LOGIN_MAX_GLOBAL;
}

function sa_record_failure(): void
{
    $recent = sa_recent_failures();
    $recent[] = ['ip' => sa_client_ip(), 't' => time()];
    sa_write_json(sa_attempts_file(), $recent, 0600);
}

function sa_clear_failures(): void
{
    $ip = sa_client_ip();
    $left = array_values(array_filter(sa_recent_failures(), fn($a) => ($a['ip'] ?? '') !== $ip));
    sa_write_json(sa_attempts_file(), $left, 0600);
}

function sa_signed_in(): bool
{
    return !empty($_SESSION['admin']);
}
