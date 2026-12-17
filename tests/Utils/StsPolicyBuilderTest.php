<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Tests\Utils;

use Dtyq\CloudFile\Kernel\Utils\StsPolicyBuilder;
use PHPUnit\Framework\TestCase;

/**
 * 云存储 STS 组合策略测试。
 * @internal
 * @coversNothing
 */
class StsPolicyBuilderTest extends TestCase
{
    /**
     * 验证 OSS 组合权限生成独立 Statement。
     */
    public function testBuildOssPolicyWithMultipleTypes(): void
    {
        $policy = (new StsPolicyBuilder())->buildOss(
            'mock-bucket',
            'mock-dir/',
            ['upload_objects', 'list_objects', 'del_objects']
        );

        self::assertCount(3, $policy['Statement']);
        self::assertSame(['oss:PutObject', 'oss:AbortMultipartUpload', 'oss:GetObject', 'oss:ListParts', 'oss:GetObjectMeta'], $policy['Statement'][0]['Action']);
        self::assertSame(['oss:ListObjects', 'oss:ListObjectVersions'], $policy['Statement'][1]['Action']);
        self::assertSame(['oss:DeleteObject', 'oss:DeleteObjectVersion', 'oss:DeleteObjectTagging', 'oss:DeleteObjectVersionTagging'], $policy['Statement'][2]['Action']);
    }

    /**
     * S3 空目录时对象权限覆盖整个 bucket 的对象（bucket/*）；桶 ARN 只用于列举，写成桶 ARN 会让读写对象全部被拒绝。
     */
    public function testBuildS3PolicyCoversAllObjectsForEmptyDirectory(): void
    {
        $policy = (new StsPolicyBuilder())->buildS3('mock-bucket', '', ['upload_objects', 'list_objects', 'del_objects']);

        self::assertCount(3, $policy['Statement']);
        self::assertContains('s3:GetObject', $policy['Statement'][0]['Action']);
        self::assertSame('arn:aws:s3:::mock-bucket/*', $policy['Statement'][0]['Resource']);
        self::assertSame('arn:aws:s3:::mock-bucket', $policy['Statement'][1]['Resource']);
        self::assertSame('arn:aws:s3:::mock-bucket/*', $policy['Statement'][2]['Resource']);
    }

    /**
     * S3 指定目录时同时覆盖目录标记本身和目录下的对象。
     */
    public function testBuildS3PolicyCoversDirectoryMarkerAndObjects(): void
    {
        $policy = (new StsPolicyBuilder())->buildS3('mock-bucket', 'mock-dir/', []);

        self::assertSame(['arn:aws:s3:::mock-bucket/mock-dir/', 'arn:aws:s3:::mock-bucket/mock-dir/*'], $policy['Statement'][0]['Resource']);
    }

    /**
     * 验证重复的等价权限不会产生重复 Statement。
     */
    public function testBuildTosPolicyDeduplicatesEquivalentStatements(): void
    {
        $policy = (new StsPolicyBuilder())->buildTos(
            'mock-bucket',
            'mock-dir/',
            ['upload_objects', 'set_object_meta']
        );

        self::assertCount(1, $policy['Statement']);
        self::assertSame([
            'tos:AppendObject',
            'tos:PutObject',
            'tos:GetObject',
            'tos:AbortMultipartUpload',
            'tos:ListMultipartUploadParts',
            'tos:GetObjectVersion',
        ], $policy['Statement'][0]['Action']);
    }

    /**
     * 新标签类型仅增加标签写入和清空权限，不落入默认上传权限。
     */
    public function testObjectTaggingIsAnIsolatedPermission(): void
    {
        $builder = new StsPolicyBuilder();
        foreach (['Oss' => 'oss', 'Tos' => 'tos', 'S3' => 's3'] as $name => $prefix) {
            $policy = $builder->{'build' . $name}('mock-bucket', 'mock-dir/', ['object_tagging']);
            self::assertCount(1, $policy['Statement']);
            self::assertSame([$prefix . ':PutObjectTagging', $prefix . ':DeleteObjectTagging'], $policy['Statement'][0]['Action']);
        }
        $policy = $builder->buildS3('mock-bucket', '', ['object_tagging']);
        self::assertSame('arn:aws:s3:::mock-bucket/*', $policy['Statement'][0]['Resource']);
    }
}
