<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Tests\Kernel;

use Dtyq\CloudFile\Kernel\Utils\SimpleUpload\TosSimpleUpload;
use Dtyq\CloudFile\Tests\Container;
use Dtyq\SdkBase\SdkBase;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Tos\TosClient;

/**
 * @internal
 * @coversNothing
 */
class TosClientReuseTest extends TestCase
{
    /**
     * 同一组临时凭证的多次调用复用同一个客户端（保住连接），凭证换了才新建。
     */
    public function testClientIsReusedPerCredential(): void
    {
        $sdk = $this->getMockBuilder(TosClient::class)->disableOriginalConstructor()->addMethods(['deleteObjectTagging'])->getMock();
        $sdk->expects(self::exactly(3))->method('deleteObjectTagging');
        $tokens = [];
        $upload = $this->getMockBuilder(TosSimpleUpload::class)->setConstructorArgs([$this->sdk()])->onlyMethods(['createTosClient'])->getMock();
        $upload->expects(self::exactly(2))->method('createTosClient')->willReturnCallback(static function (array $config) use ($sdk, &$tokens): TosClient {
            $tokens[] = $config['securityToken'];
            return $sdk;
        });

        $upload->setTagsByCredential($this->credential('mock-session-a'), ['mock-org/1001/a.txt'], []);
        $upload->setTagsByCredential($this->credential('mock-session-a'), ['mock-org/1001/b.txt'], []);
        $upload->setTagsByCredential($this->credential('mock-session-b'), ['mock-org/1001/a.txt'], []);

        self::assertSame(['mock-session-a', 'mock-session-b'], $tokens);
    }

    /**
     * 缓存有上限：超过后淘汰最久没用的那组凭证，再用到时重新建客户端。
     */
    public function testLeastRecentlyUsedClientIsEvicted(): void
    {
        $sdk = $this->getMockBuilder(TosClient::class)->disableOriginalConstructor()->addMethods(['deleteObjectTagging'])->getMock();
        $created = [];
        $upload = $this->getMockBuilder(TosSimpleUpload::class)->setConstructorArgs([$this->sdk()])->onlyMethods(['createTosClient'])->getMock();
        $upload->method('createTosClient')->willReturnCallback(static function (array $config) use ($sdk, &$created): TosClient {
            $created[] = $config['securityToken'];
            return $sdk;
        });

        for ($i = 0; $i < 32; ++$i) {
            $upload->setTagsByCredential($this->credential('mock-session-' . $i), ['mock-org/1001/a.txt'], []);
        }
        // 用一次第 0 组，让第 1 组成为最久没用的。
        $upload->setTagsByCredential($this->credential('mock-session-0'), ['mock-org/1001/a.txt'], []);
        $upload->setTagsByCredential($this->credential('mock-session-new'), ['mock-org/1001/a.txt'], []);
        $upload->setTagsByCredential($this->credential('mock-session-0'), ['mock-org/1001/a.txt'], []);
        $upload->setTagsByCredential($this->credential('mock-session-1'), ['mock-org/1001/a.txt'], []);

        self::assertCount(34, $created);
        self::assertSame(['mock-session-new', 'mock-session-1'], array_slice($created, 32));
    }

    private function credential(string $session): array
    {
        return ['temporary_credential' => ['region' => 'cn-beijing', 'endpoint' => 'https://tos.example.test', 'bucket' => 'mock-bucket', 'dir' => 'mock-org/1001/', 'credentials' => ['AccessKeyId' => 'mock-id', 'SecretAccessKey' => 'mock-secret', 'SessionToken' => $session]]];
    }

    private function sdk(): SdkBase
    {
        $container = new Container();
        $container->set(LoggerInterface::class, new NullLogger());
        return new SdkBase($container, ['sdk_name' => 'mock-sts']);
    }
}
