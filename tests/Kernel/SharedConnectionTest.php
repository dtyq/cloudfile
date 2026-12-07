<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Tests\Kernel;

use Dtyq\CloudFile\Kernel\Utils\SharedHttpHandler;
use Dtyq\CloudFile\Kernel\Utils\SimpleUpload\TosSimpleUpload;
use Dtyq\CloudFile\Tests\Container;
use Dtyq\SdkBase\SdkBase;
use GuzzleHttp\HandlerStack;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Tos\TosClient;

/**
 * 不同凭证建出的对象存储客户端共用同一个连接层，不访问真实存储。
 *
 * TOS SDK 没有注入 HTTP 处理器的入口，TosSimpleUpload 依赖它的私有属性替换处理器；SDK 升级改了实现时，
 * 这里会先失败，而不是在线上悄悄退回每次新建连接。
 *
 * @internal
 * @coversNothing
 */
class SharedConnectionTest extends TestCase
{
    public function testTosClientsWithDifferentCredentialsShareOneHandler(): void
    {
        $upload = new class($this->sdk()) extends TosSimpleUpload {
            public function client(array $config): TosClient
            {
                return $this->createTosClient($config);
            }
        };

        $first = $upload->client(['region' => 'cn-beijing', 'endpoint' => 'https://tos.example.test', 'ak' => 'mock-a', 'sk' => 'mock-a-secret', 'securityToken' => 'mock-a-session']);
        $second = $upload->client(['region' => 'cn-beijing', 'endpoint' => 'https://tos.example.test', 'ak' => 'mock-b', 'sk' => 'mock-b-secret', 'securityToken' => 'mock-b-session']);

        self::assertNotSame($first, $second);
        self::assertSame(SharedHttpHandler::get(), self::handlerOf($first));
        self::assertSame(self::handlerOf($first), self::handlerOf($second));
    }

    public function testSharedHandlerIsReusedWithinOneProcess(): void
    {
        self::assertSame(SharedHttpHandler::get(), SharedHttpHandler::get());
    }

    /**
     * 取出 TosClient 内部 Guzzle 客户端最底层的处理器。
     */
    private static function handlerOf(TosClient $client): mixed
    {
        $stack = (new ReflectionProperty(TosClient::class, 'client'))->getValue($client)->getConfig('handler');
        self::assertInstanceOf(HandlerStack::class, $stack);
        return (new ReflectionProperty(HandlerStack::class, 'handler'))->getValue($stack);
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
