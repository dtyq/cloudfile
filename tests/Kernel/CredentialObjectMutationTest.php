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
 * 用 Mock 官方客户端验证 STS 标签操作与删除确认，不访问真实存储。
 *
 * @internal
 * @coversNothing
 */
class CredentialObjectMutationTest extends TestCase
{
    /**
     * TOS 客户端必须使用 STS 三字段，按对象调用标签设置和清空接口。
     */
    public function testTosTaggingUsesSessionCredentials(): void
    {
        $sdk = $this->getMockBuilder(TosClient::class)->disableOriginalConstructor()->addMethods(['putObjectTagging', 'deleteObjectTagging', 'deleteObject'])->getMock();
        $sdk->expects(self::once())->method('putObjectTagging')->with(self::callback(static fn ($input): bool => $input->getBucket() === 'mock-bucket' && $input->getKey() === 'mock-org/1001/a.txt' && $input->getTagSet()->getTags()[0]->getValue() === 'mock'));
        $sdk->expects(self::once())->method('deleteObjectTagging');
        $sdk->expects(self::never())->method('deleteObject');
        $upload = $this->getMockBuilder(TosSimpleUpload::class)->setConstructorArgs([$this->sdk()])->onlyMethods(['createTosClient'])->getMock();
        $upload->method('createTosClient')->willReturnCallback(static function (array $config) use ($sdk): TosClient {
            self::assertSame('mock-session', $config['securityToken']);
            self::assertSame('mock-id', $config['ak']);
            return $sdk;
        });
        $credential = ['temporary_credential' => ['region' => 'cn-beijing', 'endpoint' => 'https://tos.example.test', 'bucket' => 'mock-bucket', 'dir' => 'mock-org/1001/', 'credentials' => ['AccessKeyId' => 'mock-id', 'SecretAccessKey' => 'mock-secret', 'SessionToken' => 'mock-session']]];
        $upload->setTagsByCredential($credential, ['mock-org/1001/a.txt'], [['key' => 'source', 'value' => 'mock']]);
        $upload->setTagsByCredential($credential, ['mock-org/1001/a.txt'], []);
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
