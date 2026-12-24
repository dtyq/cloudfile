<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */
// 供 php -S 使用：请求声明接受 gzip 时压缩返回，且不带 Content-Length 和 ETag，和 OSS 的行为一致。
$name = basename((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$body = substr(str_repeat('0123456789', 250000), 0, ['empty.txt' => 0, 'large.txt' => 2500000][$name] ?? 3000);
$gzip = str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip');
header('Last-Modified: Thu, 01 Jan 2026 00:00:00 GMT');
header('Content-Type: text/plain');
if ($name === 'unknown.txt') {
    return;
}
if ($body !== '' && $gzip) {
    header('Content-Encoding: gzip');
    echo $_SERVER['REQUEST_METHOD'] === 'HEAD' ? '' : gzencode($body);
    return;
}
if (preg_match('/^bytes=(\d+)-(\d+)$/', $_SERVER['HTTP_RANGE'] ?? '', $range)) {
    http_response_code(206);
    header("Content-Range: bytes {$range[1]}-{$range[2]}/" . strlen($body));
    $body = substr($body, (int) $range[1], (int) $range[2] - (int) $range[1] + 1);
}
header('ETag: "text"');
header('Content-Length: ' . strlen($body));
echo $body;
