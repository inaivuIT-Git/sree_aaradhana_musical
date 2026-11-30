<?php
// Nightly publish job. Run by Hostinger's cron, never from the web:
//   php /home/<user>/domains/sreeaaradhana.in/public_html/admin/cron-publish.php
// It publishes everything waiting in the admin panel, rebuilds any missing media files
// (for example after a deploy) and refreshes media/gallery.json.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/lib/publish.php';

try {
    $result = sa_publish(true);
} catch (Throwable $e) {
    fwrite(STDERR, gmdate('c') . ' publish failed: ' . $e->getMessage() . "\n");
    exit(1);
}
echo gmdate('c'), " published {$result['published']}, rebuilt {$result['rebuilt']}, removed {$result['removed']} stale file(s)\n";
foreach ($result['errors'] as $error) {
    fwrite(STDERR, "not published: $error\n");
}
exit($result['errors'] ? 1 : 0);
