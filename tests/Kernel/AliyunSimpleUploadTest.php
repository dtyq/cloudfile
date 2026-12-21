<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Tests\Kernel;

use Dtyq\CloudFile\Kernel\Exceptions\CloudFileException;
use Dtyq\CloudFile\Kernel\Utils\SharedHttpHandler;
use Dtyq\CloudFile\Kernel\Utils\SimpleUpload\AliyunSimpleUpload;
use Dtyq\CloudFile\Tests\Container;
use Dtyq\SdkBase\SdkBase;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * 用模拟的 HTTP 处理器核对 OSS 新版 SDK 发出的请求和解析出的结果，结果结构与旧版 SDK 时保持一致；不访问真实存储。
 *
 * @internal
 * @coversNothing
 */
class AliyunSimpleUploadTest extends TestCase
{
    private const CREDENTIAL = ['temporary_credential' => ['region' => 'oss-cn-shenzhen', 'bucket' => 'mock-bucket', 'dir' => 'mock-org/1001/', 'access_key_id' => 'mock-id', 'access_key_secret' => 'mock-secret', 'sts_token' => 'mock-session']];

    /** @var RequestInterface[] */
    private array $requests = [];

    public function testClientUsesSharedHandlerByDefault(): void
    {
        $upload = new class($this->sdk()) extends AliyunSimpleUpload {
            public function handler(): callable
            {
                return $this->ossHttpHandler();
            }
        };
        self::assertSame(SharedHttpHandler::get(), $upload->handler());
    }

    public function testHeadObjectKeepsTheResultShape(): void
    {
        $upload = $this->upload([new Response(200, [
            'Content-Length' => '5',
            'Content-Type' => 'text/plain',
            'ETag' => '"mock-etag"',
            'Last-Modified' => 'Mon, 07 Dec 2026 04:22:02 GMT',
            'x-oss-meta-Source' => 'mock',
            'x-oss-storage-class' => 'Standard',
            'x-oss-request-id' => 'mock-request',
        ])]);

        $head = $upload->getHeadObjectByCredential(self::CREDENTIAL, 'mock-org/1001/a.txt');

        self::assertSame(5, $head['content_length']);
        self::assertSame('text/plain', $head['content_type']);
        self::assertSame('"mock-etag"', $head['etag']);
        self::assertSame(strtotime('Mon, 07 Dec 2026 04:22:02 GMT'), $head['last_modified']);
        self::assertSame('Standard', $head['storage_class']);
        self::assertSame(['source' => 'mock'], $head['meta']);
        $request = $this->requests[0];
        self::assertSame('HEAD', $request->getMethod());
        self::assertSame('mock-bucket.oss-cn-shenzhen.aliyuncs.com', $request->getUri()->getHost());
        self::assertSame('/mock-org/1001/a.txt', $request->getUri()->getPath());
        self::assertSame('mock-session', $request->getHeaderLine('x-oss-security-token'));
        self::assertStringStartsWith('OSS4-HMAC-SHA256 Credential=mock-id/', $request->getHeaderLine('Authorization'));
        self::assertStringContainsString('/cn-shenzhen/oss/aliyun_v4_request', $request->getHeaderLine('Authorization'));
    }

    public function testMissingObjectBecomesNotFound(): void
    {
        $upload = $this->upload([new Response(404, ['x-oss-request-id' => 'mock-request', 'x-oss-ec' => '0026-00000001'])]);

        try {
            $upload->getHeadObjectByCredential(self::CREDENTIAL, 'mock-org/1001/missing.txt');
            self::fail('expected not found');
        } catch (CloudFileException $exception) {
            self::assertSame(404, $exception->getCode());
        }
    }

    public function testCreateObjectSendsContentAndMetadata(): void
    {
        $upload = $this->upload([new Response(200, ['ETag' => '"mock-etag"'])]);

        $upload->createObjectByCredential(self::CREDENTIAL, 'mock-org/1001/a.txt', ['content' => 'hello', 'content_type' => 'text/plain', 'metadata' => ['source' => 'mock']]);

        $request = $this->requests[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('hello', (string) $request->getBody());
        self::assertSame('text/plain', $request->getHeaderLine('Content-Type'));
        self::assertSame('mock', $request->getHeaderLine('x-oss-meta-source'));
    }

    public function testCopyWithReplaceSendsNewMetadata(): void
    {
        $upload = $this->upload([new Response(200, [], '<CopyObjectResult><ETag>"mock-etag"</ETag><LastModified>2026-12-07T04:22:02.000Z</LastModified></CopyObjectResult>')]);

        $upload->copyObjectByCredential(self::CREDENTIAL, 'mock-org/1001/a.txt', 'mock-org/1001/b.txt', ['content_type' => 'text/markdown']);

        $request = $this->requests[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('/mock-org/1001/b.txt', $request->getUri()->getPath());
        self::assertSame('/mock-bucket/mock-org/1001/a.txt', rawurldecode($request->getHeaderLine('x-oss-copy-source')));
        self::assertSame('REPLACE', $request->getHeaderLine('x-oss-metadata-directive'));
        self::assertSame('text/markdown', $request->getHeaderLine('Content-Type'));
    }

    public function testListObjectsKeepsTheResultShape(): void
    {
        $upload = $this->upload([new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?><ListBucketResult><Name>mock-bucket</Name><Prefix>mock-org/1001/</Prefix><Marker></Marker><MaxKeys>1000</MaxKeys><Delimiter>/</Delimiter><IsTruncated>false</IsTruncated>'
            . '<Contents><Key>mock-org/1001/a.txt</Key><LastModified>2026-12-07T04:22:02.000Z</LastModified><ETag>"mock-etag"</ETag><Type>Normal</Type><Size>5</Size><StorageClass>Standard</StorageClass></Contents>'
            . '<CommonPrefixes><Prefix>mock-org/1001/sub/</Prefix></CommonPrefixes></ListBucketResult>')]);

        $list = $upload->listObjectsByCredential(self::CREDENTIAL, 'mock-org/1001/', ['delimiter' => '/']);

        self::assertSame([['key' => 'mock-org/1001/a.txt', 'size' => 5, 'last_modified' => '2026-12-07T04:22:02.000Z', 'etag' => '"mock-etag"', 'storage_class' => 'Standard']], $list['objects']);
        self::assertSame([['prefix' => 'mock-org/1001/sub/']], $list['common_prefixes']);
        parse_str($this->requests[0]->getUri()->getQuery(), $query);
        self::assertSame('mock-org/1001/', $query['prefix']);
        self::assertSame('/', $query['delimiter']);
    }

    /**
     * 批量删除只记录云端响应明确确认的路径，不把遗漏的目标算作成功。
     */
    public function testDeletionUsesActualResponse(): void
    {
        $upload = $this->upload([new Response(200, [], '<?xml version="1.0" encoding="UTF-8"?><DeleteResult><Deleted><Key>mock-a</Key></Deleted></DeleteResult>')]);

        $result = $upload->deleteObjectsByCredential(self::CREDENTIAL, ['mock-a', 'mock-b']);

        self::assertSame(['mock-a'], array_column($result['deleted'], 'key'));
        self::assertSame('POST', $this->requests[0]->getMethod());
        self::assertStringContainsString('<Quiet>false</Quiet>', (string) $this->requests[0]->getBody());
    }

    /**
     * 设置标签和清空标签分别调用标签接口，清空时不删除对象。
     */
    public function testTaggingUsesTaggingApi(): void
    {
        $upload = $this->upload([new Response(200), new Response(204)]);

        $upload->setTagsByCredential(self::CREDENTIAL, ['mock-org/1001/a.txt'], [['key' => 'source', 'value' => 'mock']]);
        $upload->setTagsByCredential(self::CREDENTIAL, ['mock-org/1001/a.txt'], []);

        self::assertSame(['PUT', 'DELETE'], array_map(static fn (RequestInterface $r): string => $r->getMethod(), $this->requests));
        foreach ($this->requests as $request) {
            self::assertStringContainsString('tagging', $request->getUri()->getQuery());
            self::assertSame('mock-session', $request->getHeaderLine('x-oss-security-token'));
        }
        self::assertStringContainsString('<Key>source</Key><Value>mock</Value>', (string) $this->requests[0]->getBody());
    }

    public function testPresignedUrlKeepsQueryParameters(): void
    {
        $upload = $this->upload([]);

        $url = $upload->getPreSignedUrlByCredential(self::CREDENTIAL, 'mock-org/1001/a.png', [
            'expires' => 600,
            'filename' => 'a.png',
            'custom_query' => ['x-oss-process' => 'image/resize,w_100', 'response-content-type' => 'image/png'],
        ]);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        self::assertSame('mock-bucket.oss-cn-shenzhen.aliyuncs.com', parse_url($url, PHP_URL_HOST));
        self::assertSame('image/resize,w_100', $query['x-oss-process']);
        self::assertStringContainsString('a.png', $query['response-content-disposition']);
        self::assertArrayNotHasKey('response-content-type', $query);
        self::assertSame('mock-session', $query['x-oss-security-token']);
        self::assertSame('600', $query['x-oss-expires']);
        self::assertSame([], $this->requests);
    }

    /**
     * 构造请求都交给模拟处理器的上传器，并记录发出的请求。
     */
    private function upload(array $responses): AliyunSimpleUpload
    {
        $mock = new MockHandler($responses);
        $handler = function (RequestInterface $request, array $options) use ($mock) {
            $this->requests[] = $request;
            return $mock($request, $options);
        };
        return new class($this->sdk(), $handler) extends AliyunSimpleUpload {
            /** @var callable */
            private $handler;

            public function __construct(SdkBase $sdk, callable $handler)
            {
                parent::__construct($sdk);
                $this->handler = $handler;
            }

            protected function ossHttpHandler(): callable
            {
                return $this->handler;
            }
        };
    }

    /**
     * 构造无外部依赖且不输出日志的测试 SDK。
     */
    private function sdk(): SdkBase
    {
        $container = new Container();
        $container->set(LoggerInterface::class, new NullLogger());
        return new SdkBase($container, ['sdk_name' => 'mock-sts']);
    }
}
