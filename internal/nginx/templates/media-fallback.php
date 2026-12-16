<?php
/**
 * Managed by MageBox: rewritten on every `magebox start`, do not edit.
 *
 * Runs before Magento's pub/get.php when the project sets media_fallback.
 * When a requested media file is missing locally, the ORIGINAL file is
 * downloaded from the remote shop into pub/media. Resized catalog images
 * (catalog/product/cache/<hash>/...) are never downloaded: their original
 * is, and get.php resizes it locally with the local image settings.
 *
 * PHP-FPM keeps PHP_VALUE settings in a worker for later requests, so this
 * file can also be prepended to other scripts. It only acts on get.php
 * requests that carry the MAGEBOX_MEDIA_FALLBACK parameter from nginx.
 */
(static function (): void {
    $source = $_SERVER['MAGEBOX_MEDIA_FALLBACK'] ?? '';
    $script = $_SERVER['SCRIPT_FILENAME'] ?? '';
    if ($source === '' || basename($script) !== 'get.php') {
        return;
    }

    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if (!is_string($path) || strncmp($path, '/media/', 7) !== 0) {
        return;
    }
    $relative = rawurldecode(substr($path, 7));

    // A resized image: fetch its original and let get.php resize it.
    $resized = false;
    if (preg_match('#^catalog/product/cache/[0-9a-f]+/(.+)$#', $relative, $m)) {
        $relative = 'catalog/product/' . $m[1];
        $resized = true;
    }

    if ($relative === '' || strpos($relative, "\0") !== false || strpos($relative, '\\') !== false
        || preg_match('#(^|/)\.{1,2}(/|$)#', $relative)) {
        return;
    }
    // Same paths the vhost refuses to serve.
    foreach (['customer/', 'downloadable/', 'import/', 'custom_options/', 'theme_customization/'] as $denied) {
        if (strncmp($relative, $denied, strlen($denied)) === 0) {
            return;
        }
    }

    $target = dirname($script) . '/media/' . $relative;
    if (!is_file($target)) {
        $url = $source . '/media/' . implode('/', array_map('rawurlencode', explode('/', $relative)));
        if (!magebox_media_fallback_download($url, $target)) {
            return; // Not on the remote either: get.php answers as it would without MageBox.
        }
    }

    if ($resized) {
        return; // get.php resizes the original we now have.
    }

    // A plain file: serve it now. Later requests are served by nginx directly.
    $type = function_exists('mime_content_type') ? mime_content_type($target) : false;
    header('Content-Type: ' . ($type ?: 'application/octet-stream'));
    header('Content-Length: ' . filesize($target));
    header('X-MageBox-Media-Fallback: fetched');
    readfile($target);
    exit;
})();

function magebox_media_fallback_download(string $url, string $target): bool
{
    $dir = dirname($target);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $tmp = @tempnam($dir, '.magebox-fetch-');
    if ($tmp === false) {
        return false;
    }

    $ok = false;
    if (function_exists('curl_init')) {
        $fh = fopen($tmp, 'wb');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_FAILONERROR => true,
            CURLOPT_USERAGENT => 'MageBox media fallback',
        ]);
        $ok = curl_exec($ch) !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
        fclose($fh);
    } else {
        $ctx = stream_context_create(['http' => [
            'timeout' => 30,
            'user_agent' => 'MageBox media fallback',
            'ignore_errors' => false,
        ]]);
        $data = @file_get_contents($url, false, $ctx);
        $ok = $data !== false && @file_put_contents($tmp, $data) !== false;
    }

    if (!$ok || filesize($tmp) === 0 || !@rename($tmp, $target)) {
        @unlink($tmp);
        return false;
    }
    @chmod($target, 0664);
    return true;
}
