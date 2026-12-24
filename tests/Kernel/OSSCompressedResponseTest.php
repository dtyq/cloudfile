<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Tests\Kernel;

use Dtyq\CloudFile\Kernel\Driver\OSS\OSSExpand;
use Dtyq\CloudFile\Kernel\Exceptions\ChunkDownloadException;
use Dtyq\CloudFile\Kernel\Struct\ChunkDownloadConfig;
use Dtyq\CloudFile\Kernel\Utils\SimpleUpload\AliyunSimpleUpload;
use Dtyq\CloudFile\Tests\Container;
use Dtyq\SdkBase\SdkBase;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 用本机 HTTP 服务模拟 OSS：请求声明接受 gzip 时压缩返回，且不带 Content-Length 和 ETag。
 *
 * @internal
 * @coversNothing
 */
class OSSCompressedResponseTest extends TestCase
{
    private const SIZE = 3000;

    /** @var resource */
    private static $server;

    private static string $endpoint;

    private string $target;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        self::$endpoint = 'http://' . $address;
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/../Support/oss_compressing_server.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', (int) substr(strrchr($address, ':'), 1)); ++$i) {
            usleep(20000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        proc_terminate(self::$server);
        proc_close(self::$server);
    }

    protected function setUp(): void
    {
        $this->target = (string) tempnam(sys_get_temp_dir(), 'cloudfile');
    }

    protected function tearDown(): void
    {
        @unlink($this->target);
    }

    public function testMetadataReportsRealSizeOfCompressibleObject(): void
    {
        self::assertSame(self::SIZE, $this->driver()->getMetas(['text.txt'])['text.txt']->getFileAttributes()->fileSize());
        self::assertSame(0, $this->driver()->getMetas(['empty.txt'])['empty.txt']->getFileAttributes()->fileSize());
        self::assertNull($this->driver()->getMetas(['unknown.txt'])['unknown.txt']->getFileAttributes()->fileSize());
    }

    public function testSmallCompressibleObjectIsDownloadedWhole(): void
    {
        $this->driver()->downloadByChunks('text.txt', $this->target, $this->chunks(10000));
        self::assertSame(self::body(), file_get_contents($this->target));
    }

    public function testCompressibleObjectIsDownloadedInRawChunks(): void
    {
        // 超过一个分片（最小 1 MB）才能看出分片内容是否按原始字节返回
        $this->driver()->downloadByChunks('large.txt', $this->target, $this->chunks(1000));
        self::assertSame(self::body(2500000), file_get_contents($this->target));
    }

    public function testEmptyAndUnknownSizeAreReportedSeparately(): void
    {
        foreach (['empty.txt' => 'File is empty', 'unknown.txt' => 'no content length'] as $path => $message) {
            try {
                $this->driver()->downloadByChunks($path, $this->target, $this->chunks(1000));
                self::fail("{$path} should not be downloaded");
            } catch (ChunkDownloadException $exception) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function testCredentialHeadReportsSizeAndEtag(): void
    {
        $head = $this->head('text.txt');
        self::assertSame(self::SIZE, $head['content_length']);
        self::assertSame('"text"', $head['etag']);
        self::assertNull($head['content_encoding']);
        self::assertSame(0, $this->head('empty.txt')['content_length']);
        self::assertNull($this->head('unknown.txt')['content_length']);
    }

    private static function body(int $size = self::SIZE): string
    {
        return substr(str_repeat('0123456789', 250000), 0, $size);
    }

    private function driver(): OSSExpand
    {
        return new OSSExpand(['accessId' => 'mock', 'accessSecret' => 'mock', 'bucket' => 'mock-bucket', 'endpoint' => self::$endpoint]);
    }

    private function chunks(int $threshold): ChunkDownloadConfig
    {
        return ChunkDownloadConfig::fromArray([
            'chunk_size' => 1024 * 1024, 'threshold' => $threshold, 'max_concurrency' => 1, 'max_retries' => 1,
            'retry_delay' => 1, 'temp_dir' => sys_get_temp_dir() . '/cloudfile-chunks',
        ]);
    }

    private function head(string $key): array
    {
        $container = new Container();
        $container->set(LoggerInterface::class, new NullLogger());
        return (new AliyunSimpleUpload(new SdkBase($container, ['sdk_name' => 'mock-sts'])))->getHeadObjectByCredential([
            'temporary_credential' => [
                'region' => 'oss-cn-hangzhou', 'endpoint' => self::$endpoint, 'access_key_id' => 'mock',
                'access_key_secret' => 'mock', 'sts_token' => 'mock', 'bucket' => 'mock-bucket', 'dir' => '',
            ],
        ], $key);
    }
}
