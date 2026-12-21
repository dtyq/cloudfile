<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Kernel\Utils;

use Closure;
use GuzzleHttp\Handler\CurlFactory;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Handler\Proxy;
use GuzzleHttp\Handler\StreamHandler;

/**
 * 进程内共用的对象存储 HTTP 连接层。
 *
 * 对象存储的临时凭证按目录签发，几乎每次调用都要用新的凭证建 SDK 客户端；SDK 客户端各自带一个
 * Guzzle 处理器，处理器里才有 curl 句柄和它们的长连接，所以每次调用都要重新做 TCP 和 TLS 握手。
 * 这里把连接层和凭证分开：签名、中间件和请求选项仍由各 SDK 客户端负责，只有最底层的处理器共用。
 *
 * | 层次                     | 谁负责            | 生命周期           |
 * | 凭证、签名、请求选项     | 每次新建的 SDK 客户端 | 一次调用           |
 * | curl 句柄和长连接        | 本类              | 进程               |
 *
 * 连接按协议、主机和端口复用，和请求头、凭证无关（libcurl 的连接缓存）。并发多少个请求就同时用多少个
 * 句柄，结束后最多保留 MAX_IDLE_HANDLES 个空闲句柄，其余关闭。复用前 libcurl 会检查连接是否已被
 * 服务端关闭，已关闭就新建连接，调用方看不到错误。
 */
final class SharedHttpHandler
{
    /**
     * 空闲时保留的 curl 句柄数。Guzzle 的同步处理器默认只留 3 个，一个进程里同时访问对象存储的请求
     * 超过 3 个时，突发过后多出的连接会被关掉，下次又要重新握手。
     */
    private const MAX_IDLE_HANDLES = 32;

    private static ?Closure $handler = null;

    /**
     * 创建处理器的进程号。fork 出的子进程不能和父进程共用同一批连接，发现进程号变了就重新创建。
     */
    private static int $ownerPid = 0;

    /**
     * 返回本进程共用的处理器，可作为 Guzzle HandlerStack 的底层处理器。
     *
     * 所有非流式请求都走同一个 CurlHandler（同步发送：Swow 等协程运行时下 curl_exec 只挂起当前协程，
     * 一个句柄同一时间只属于一个请求）。不使用 CurlMultiHandler：它的 multi 句柄由所有等待中的请求
     * 一起驱动，多个协程共用时没有安全依据。流式请求和 Guzzle 默认一样交给 StreamHandler。
     */
    public static function get(): Closure
    {
        $pid = (int) getmypid();
        if (self::$handler === null || self::$ownerPid !== $pid) {
            $curlHandler = new CurlHandler(['handle_factory' => new CurlFactory(self::MAX_IDLE_HANDLES)]);
            self::$handler = ini_get('allow_url_fopen')
                ? Proxy::wrapStreaming($curlHandler, new StreamHandler())
                : Closure::fromCallable($curlHandler);
            self::$ownerPid = $pid;
        }
        return self::$handler;
    }
}
