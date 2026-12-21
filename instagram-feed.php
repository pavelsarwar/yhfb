<?php
// Public read-only feed. Credentials and cache live outside the document root.
ini_set('display_errors', '0');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=60');
function respond($data, $status = 200) {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respond(['error' => 'Method not allowed'], 405);
}
$dir = dirname(__DIR__) . '/.yhfb-instagram';
$cache = $dir . '/feed.json';
$tokenFile = $dir . '/access-token.txt';
$cached = is_readable($cache) ? json_decode(file_get_contents($cache), true) : null;
$valid = is_array($cached) && isset($cached['items'], $cached['updated_at']) && is_array($cached['items']);
if ($valid && time() - $cached['updated_at'] < 1800) respond($cached);
function fallback($cached, $valid) {
    if ($valid && time() - $cached['updated_at'] < 21600) respond($cached);
    header('Cache-Control: no-store');
    respond(['error' => 'Instagram feed temporarily unavailable'], 503);
}
if (!is_readable($tokenFile) || !function_exists('curl_init')) fallback($cached, $valid);
$token = trim(file_get_contents($tokenFile));
if ($token === '' || preg_match('/[\r\n]/', $token)) fallback($cached, $valid);
$lock = @fopen($dir . '/refresh.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) fallback($cached, $valid);
// Recheck cache after acquiring lock.
clearstatcache(true, $cache);
$latest = is_readable($cache) ? json_decode(file_get_contents($cache), true) : null;
if (is_array($latest) && isset($latest['items'], $latest['updated_at']) && time() - $latest['updated_at'] < 1800) respond($latest);
$attempt = $dir . '/last-attempt';
if (is_file($attempt) && time() - filemtime($attempt) < 120) fallback($cached, $valid);
@touch($attempt);
$url = 'https://graph.facebook.com/v27.0/17841410883473285/media?' . http_build_query([
    'fields' => 'id,caption,media_type,media_url,thumbnail_url,permalink,timestamp',
    'limit' => 48
]);
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_TIMEOUT => 15,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Accept: application/json']
]);
$raw = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
$data = is_string($raw) ? json_decode($raw, true) : null;
if ($status !== 200 || !isset($data['data']) || !is_array($data['data'])) fallback($cached, $valid);
$items = [];
foreach ($data['data'] as $post) {
    $image = ($post['media_type'] ?? '') === 'VIDEO' ? ($post['thumbnail_url'] ?? '') : ($post['media_url'] ?? '');
    $link = $post['permalink'] ?? '';
    if (parse_url($image, PHP_URL_SCHEME) !== 'https' || parse_url($link, PHP_URL_SCHEME) !== 'https' || parse_url($link, PHP_URL_HOST) !== 'www.instagram.com') continue;
    $items[] = ['url' => $link, 'image' => $image, 'caption' => $post['caption'] ?? ''];
}
$payload = ['items' => $items, 'updated_at' => time()];
$tmp = tempnam($dir, 'feed-');
if ($tmp !== false) {
    chmod($tmp, 0600);
    if (file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
        if (!rename($tmp, $cache)) @unlink($tmp);
    } else @unlink($tmp);
}
respond($payload);
