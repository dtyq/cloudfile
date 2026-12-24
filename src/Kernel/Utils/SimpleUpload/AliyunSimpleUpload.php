<?php

declare(strict_types=1);
/**
 * Copyright (c) The Magic , Distributed under the software license
 */

namespace Dtyq\CloudFile\Kernel\Utils\SimpleUpload;

use Dtyq\CloudFile\Kernel\Driver\OSS\OSSImageProcessor;
use Dtyq\CloudFile\Kernel\Exceptions\ChunkUploadException;
use Dtyq\CloudFile\Kernel\Exceptions\CloudFileException;
use Dtyq\CloudFile\Kernel\Struct\AppendUploadFile;
use Dtyq\CloudFile\Kernel\Struct\ChunkUploadFile;
use Dtyq\CloudFile\Kernel\Struct\ImageProcessOptions;
use Dtyq\CloudFile\Kernel\Struct\UploadFile;
use Dtyq\CloudFile\Kernel\Utils\CurlHelper;
use Dtyq\CloudFile\Kernel\Utils\EasyFileTools;
use AlibabaCloud\Oss\V2\Client as OssClient;
use AlibabaCloud\Oss\V2\Config as OssConfig;
use AlibabaCloud\Oss\V2\Credentials\StaticCredentialsProvider;
use AlibabaCloud\Oss\V2\Exception\OperationException;
use AlibabaCloud\Oss\V2\Exception\ServiceException;
use AlibabaCloud\Oss\V2\Models;
use DateInterval;
use DateTimeInterface;
use DateTimeZone;
use Dtyq\CloudFile\Kernel\Utils\MimeTypes;
use Dtyq\CloudFile\Kernel\Utils\SharedHttpHandler;
use Dtyq\CloudFile\Kernel\Utils\SimpleUpload;
use Dtyq\SdkBase\SdkBase;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use Throwable;

class AliyunSimpleUpload extends SimpleUpload
{
    private OSSImageProcessor $imageProcessor;

    private array $signKeyList = [
        'acl', 'uploads', 'location', 'cors',
        'logging', 'website', 'referer', 'lifecycle',
        'delete', 'append', 'tagging', 'objectMeta',
        'uploadId', 'partNumber', 'security-token', 'x-oss-security-token',
        'position', 'img', 'style', 'styleName',
        'replication', 'replicationProgress',
        'replicationLocation', 'cname', 'bucketInfo',
        'comp', 'qos', 'live', 'status', 'vod',
        'startTime', 'endTime', 'symlink',
        'x-oss-process', 'response-content-type', 'x-oss-traffic-limit',
        'response-content-language', 'response-expires',
        'response-cache-control', 'response-content-disposition',
        'response-content-encoding', 'udf', 'udfName', 'udfImage',
        'udfId', 'udfImageDesc', 'udfApplication',
        'udfApplicationLog', 'restore', 'callback', 'callback-var', 'qosInfo',
        'policy', 'stat', 'encryption', 'versions', 'versioning', 'versionId', 'requestPayment',
        'x-oss-request-payer', 'sequential',
        'inventory', 'inventoryId', 'continuation-token', 'asyncFetch',
        'worm', 'wormId', 'wormExtend', 'withHashContext',
        'x-oss-enable-md5', 'x-oss-enable-sha1', 'x-oss-enable-sha256',
        'x-oss-hash-ctx', 'x-oss-md5-ctx', 'transferAcceleration',
        'regionList', 'cloudboxes', 'x-oss-ac-source-ip', 'x-oss-ac-subnet-mask', 'x-oss-ac-vpc-id', 'x-oss-ac-forward-allow',
        'metaQuery', 'resourceGroup', 'rtc', 'x-oss-async-process', 'responseHeader',
    ];

    public function __construct(SdkBase $sdkContainer)
    {
        parent::__construct($sdkContainer);
        $this->imageProcessor = new OSSImageProcessor();
    }

    /**
     * @see https://help.aliyun.com/document_detail/31926.html
     */
    public function uploadObject(array $credential, UploadFile $uploadFile): void
    {
        if (isset($credential['temporary_credential'])) {
            $credential = $credential['temporary_credential'];
        }
        // 检查必填参数
        if (! isset($credential['host']) || ! isset($credential['dir']) || ! isset($credential['policy']) || ! isset($credential['accessid']) || ! isset($credential['signature'])) {
            throw new CloudFileException('Oss upload credential is invalid');
        }
        $key = $credential['dir'] . $uploadFile->getKeyPath();

        $body = [
            'key' => $key,
            'policy' => $credential['policy'],
            'OSSAccessKeyId' => $credential['accessid'],
            'success_action_status' => 200,
            'signature' => $credential['signature'],
            'callback' => '',
            'file' => curl_file_create($uploadFile->getRealPath(), $uploadFile->getMimeType(), $uploadFile->getName()),
        ];
        try {
            CurlHelper::sendRequest($credential['host'], $body, ['Content-Type' => 'multipart/form-data'], 200);
        } catch (Throwable $exception) {
            $errorMsg = $exception->getMessage();
            throw $exception;
        } finally {
            if (isset($errorMsg)) {
                $this->sdkContainer->getLogger()->warning('simple_upload_fail', ['key' => $key, 'host' => $credential['host'], 'error_msg' => $errorMsg]);
            } else {
                $this->sdkContainer->getLogger()->info('simple_upload_success', ['key' => $key, 'host' => $credential['host']]);
            }
        }
        $uploadFile->setKey($key);
    }

    /**
     * OSS chunk upload implementation - using official SDK's multiuploadFile method.
     * @see https://help.aliyun.com/zh/oss/developer-reference/multipart-upload
     */
    public function uploadObjectByChunks(array $credential, ChunkUploadFile $chunkUploadFile): void
    {
        // Check if chunk upload is needed
        if (! $chunkUploadFile->shouldUseChunkUpload()) {
            // File is small, use simple upload
            $this->uploadObjectWithSts($credential, $chunkUploadFile);
            return;
        }

        // Convert credential format to SDK configuration
        $sdkConfig = $this->convertCredentialToSdkConfig($credential);

        // Create OSS official SDK client
        $ossClient = $this->createOssClient($sdkConfig);

        $bucket = $sdkConfig['bucket'];
        $dir = $sdkConfig['dir'] ?? '';
        $key = $dir . $chunkUploadFile->getKeyPath();
        $filePath = $chunkUploadFile->getRealPath();

        try {
            $chunkUploadFile->setKey($key);

            $this->sdkContainer->getLogger()->info('chunk_upload_start', [
                'key' => $key,
                'file_size' => $chunkUploadFile->getSize(),
                'chunk_size' => $chunkUploadFile->getChunkConfig()->getChunkSize(),
            ]);

            // 官方 SDK 的分片上传器按分片大小切分、上传并合并；完整性由 SDK 默认开启的 CRC64 校验保证
            // （旧版 SDK 这里用的是逐片 MD5 校验）。
            $request = new Models\PutObjectRequest(
                bucket: $bucket,
                key: $key,
                contentType: $chunkUploadFile->getMimeType() ?: 'application/octet-stream',
            );
            $ossClient->newUploader(['part_size' => $chunkUploadFile->getChunkConfig()->getChunkSize()])
                ->uploadFile($request, $filePath);

            $this->sdkContainer->getLogger()->info('chunk_upload_success', [
                'key' => $key,
                'file_size' => $chunkUploadFile->getSize(),
            ]);
        } catch (OperationException $exception) {
            // OSS SDK exception
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('chunk_upload_failed', [
                'key' => $key,
                'bucket' => $bucket,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);

            throw ChunkUploadException::createInitFailed(
                sprintf(
                    'OSS SDK error: %s (ErrorCode: %s, RequestId: %s)',
                    $exception->getMessage(),
                    $service?->getErrorCode(),
                    $service?->getRequestId()
                ),
                '',
                $exception
            );
        } catch (Throwable $exception) {
            // Other exceptions
            $this->sdkContainer->getLogger()->error('chunk_upload_failed', [
                'key' => $key,
                'bucket' => $bucket,
                'error' => $exception->getMessage(),
            ]);

            if ($exception instanceof ChunkUploadException) {
                throw $exception;
            }

            throw ChunkUploadException::createInitFailed(
                $exception->getMessage(),
                '',
                $exception
            );
        }
    }

    /**
     * @see https://help.aliyun.com/zh/oss/developer-reference/appendobject
     */
    public function appendUploadObject(array $credential, AppendUploadFile $appendUploadFile): void
    {
        // Handle FileService credential structure (temporary_credential wrapper)
        if (isset($credential['temporary_credential'])) {
            $credential = $credential['temporary_credential'];
        }

        $object = ($credential['dir'] ?? '') . $appendUploadFile->getKeyPath();

        // Check required parameters
        if (! isset($credential['host']) || ! isset($credential['dir']) || ! isset($credential['access_key_id']) || ! isset($credential['access_key_secret'])) {
            throw new CloudFileException('Oss upload credential is invalid');
        }

        // Get the file first
        $key = $credential['dir'] . $appendUploadFile->getKeyPath();

        try {
            $fileContent = file_get_contents($appendUploadFile->getRealPath());
            if ($fileContent === false) {
                throw new CloudFileException('Failed to read file: ' . $appendUploadFile->getRealPath());
            }

            $contentType = mime_content_type($appendUploadFile->getRealPath());
            $date = gmdate('D, d M Y H:i:s \G\M\T');

            $headers = [
                'Host' => parse_url($credential['host'])['host'] ?? '',
                'Content-Type' => $contentType,
                'Content-Length' => strlen($fileContent),
                'Content-Md5' => base64_encode(md5($fileContent, true)),
                'x-oss-security-token' => $credential['sts_token'],
                'Date' => $date,
            ];

            $stringToSign = $this->aliyunCalcStringToSign('POST', $date, $headers, '/' . $credential['bucket'] . '/' . $key, [
                'append' => '',
                'position' => (string) $appendUploadFile->getPosition(),
            ]);
            $signature = base64_encode(hash_hmac('sha1', $stringToSign, $credential['access_key_secret'], true));
            $headers['Authorization'] = 'OSS ' . $credential['access_key_id'] . ':' . $signature;

            $body = file_get_contents($appendUploadFile->getRealPath());

            $url = $credential['host'] . '/' . $object . '?append&position=' . $appendUploadFile->getPosition();
            CurlHelper::sendRequest($url, $body, $headers, 200);
        } catch (Throwable $exception) {
            $errorMsg = $exception->getMessage();
            throw $exception;
        } finally {
            if (isset($errorMsg)) {
                $this->sdkContainer->getLogger()->warning('simple_upload_fail', ['key' => $key, 'host' => $credential['host'], 'error_msg' => $errorMsg]);
            } else {
                $this->sdkContainer->getLogger()->info('simple_upload_success', ['key' => $key, 'host' => $credential['host']]);
            }
        }
        $appendUploadFile->setKey($key);
        $appendUploadFile->setPosition($appendUploadFile->getPosition() + $appendUploadFile->getSize());
    }

    /**
     * List objects by credential using OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $prefix Object prefix to filter
     * @param array $options Additional options (marker, max-keys, etc.)
     * @return array List of objects
     */
    public function listObjectsByCredential(array $credential, string $prefix = '', array $options = []): array
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Execute list objects
            $listInfo = $ossClient->listObjects(new Models\ListObjectsRequest(
                bucket: $sdkConfig['bucket'],
                delimiter: $options['delimiter'] ?? null,
                marker: $options['marker'] ?? null,
                maxKeys: (int) min($options['max-keys'] ?? 1000, 1000),
                prefix: $prefix,
            ));

            // Format response
            $objects = [];
            foreach ($listInfo->contents ?? [] as $objectInfo) {
                $objects[] = [
                    'key' => $objectInfo->key,
                    'size' => $objectInfo->size,
                    'last_modified' => $this->formatListTime($objectInfo->lastModified),
                    'etag' => $objectInfo->etag,
                    'storage_class' => $objectInfo->storageClass,
                ];
            }

            $result = [
                'name' => $sdkConfig['bucket'],
                'prefix' => $listInfo->prefix,
                'marker' => $listInfo->marker,
                'max_keys' => $listInfo->maxKeys,
                'next_marker' => $listInfo->nextMarker,
                'objects' => $objects,
                'common_prefixes' => [],
            ];

            // Add common prefixes if available
            foreach ($listInfo->commonPrefixes ?? [] as $prefixInfo) {
                $result['common_prefixes'][] = [
                    'prefix' => $prefixInfo->prefix,
                ];
            }

            $this->sdkContainer->getLogger()->info('list_objects_success', [
                'bucket' => $sdkConfig['bucket'],
                'prefix' => $prefix,
                'object_count' => count($objects),
            ]);

            return $result;
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('list_objects_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'prefix' => $prefix,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('list_objects_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'prefix' => $prefix,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('List objects failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Delete object by credential using OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $objectKey Object key to delete
     * @param array $options Additional options
     */
    public function deleteObjectByCredential(array $credential, string $objectKey, array $options = []): void
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Execute delete object
            $ossClient->deleteObject(new Models\DeleteObjectRequest(bucket: $sdkConfig['bucket'], key: $objectKey));

            $this->sdkContainer->getLogger()->info('delete_object_success', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
            ]);
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('delete_object_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('delete_object_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Delete object failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Copy object by credential using OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $sourceKey Source object key
     * @param string $destinationKey Destination object key
     * @param array $options Additional options
     */
    public function copyObjectByCredential(array $credential, string $sourceKey, string $destinationKey, array $options = []): void
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Set source bucket and key
            $sourceBucket = $options['source_bucket'] ?? $sdkConfig['bucket'];

            $request = new Models\CopyObjectRequest(
                bucket: $sdkConfig['bucket'],
                key: $destinationKey,
                sourceBucket: $sourceBucket,
                sourceKey: $sourceKey,
            );

            // For OSS, when we need to change metadata, we use REPLACE directive
            $needsReplace = isset($options['content_type'])
                          || isset($options['download_name'])
                          || isset($options['metadata'])
                          || isset($options['storage_class']);

            if ($needsReplace) {
                $request->metadataDirective = 'REPLACE';

                // Set content type if provided
                if (isset($options['content_type'])) {
                    $request->contentType = $options['content_type'];
                }

                // Set Content-Disposition for download filename
                if (isset($options['download_name'])) {
                    $downloadName = $options['download_name'];
                    $request->contentDisposition = 'attachment; filename="' . addslashes($downloadName) . '"';
                }

                // Set custom metadata if provided (sent as x-oss-meta-* headers)
                if (isset($options['metadata']) && is_array($options['metadata'])) {
                    $request->metadata = array_map('strval', $options['metadata']);
                }

                // Set storage class if provided
                if (isset($options['storage_class'])) {
                    $request->storageClass = $options['storage_class'];
                }
            }

            // Execute copy object
            $ossClient->copyObject($request);

            $this->sdkContainer->getLogger()->info('copy_object_success', [
                'source_bucket' => $sourceBucket,
                'source_key' => $sourceKey,
                'destination_bucket' => $sdkConfig['bucket'],
                'destination_key' => $destinationKey,
            ]);
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('copy_object_error', [
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('copy_object_failed', [
                'source_key' => $sourceKey,
                'destination_key' => $destinationKey,
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Copy object failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Get object metadata by credential using OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $objectKey Object key to get metadata
     * @param array $options Additional options
     * @return array Object metadata
     * @throws CloudFileException
     */
    public function getHeadObjectByCredential(array $credential, string $objectKey, array $options = []): array
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Execute head object（旧版 SDK 的 getObjectMeta 发的也是 HEAD，返回全部响应头）
            $objectMeta = $ossClient->headObject(new Models\HeadObjectRequest(bucket: $sdkConfig['bucket'], key: $objectKey));

            // Format response
            $metadata = [
                // 没有返回长度时是未知，不能记成 0
                'content_length' => $objectMeta->contentLength,
                'content_type' => $objectMeta->contentType ?? '',
                'etag' => $objectMeta->etag ?? '',
                'last_modified' => $objectMeta->lastModified?->getTimestamp(),
                'version_id' => $objectMeta->versionId,
                'storage_class' => $objectMeta->storageClass,
                'content_disposition' => $objectMeta->contentDisposition,
                'content_encoding' => $objectMeta->contentEncoding,
                'expires' => $objectMeta->expires,
                'meta' => [],
            ];

            // Extract custom metadata（SDK 已去掉 x-oss-meta- 前缀；键名按旧版统一小写）
            foreach ($objectMeta->metadata ?? [] as $key => $value) {
                $metadata['meta'][strtolower((string) $key)] = is_array($value) ? (string) reset($value) : (string) $value;
            }

            $this->sdkContainer->getLogger()->info('head_object_success', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'content_length' => $metadata['content_length'],
                'last_modified' => $metadata['last_modified'],
            ]);

            return $metadata;
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('head_object_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
                'http_status' => $service?->getStatusCode(),
            ]);

            // If object not found, throw specific exception
            // OSS returns 404 status code for missing objects
            if ((int) $service?->getStatusCode() === 404) {
                throw new CloudFileException('Object not found: ' . $objectKey, 404, $exception);
            }

            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('head_object_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Head object failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Create object by credential using OSS SDK (file or folder).
     *
     * @param array $credential Credential information
     * @param string $objectKey Object key to create
     * @param array $options Additional options
     */
    public function createObjectByCredential(array $credential, string $objectKey, array $options = []): void
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Determine content based on object type
            $content = '';
            $isFolder = str_ends_with($objectKey, '/');

            if (isset($options['content'])) {
                $content = $options['content'];
            } elseif ($isFolder) {
                // For folders, always use empty content
                $content = '';
            }

            // Set content type
            if (isset($options['content_type'])) {
                $contentType = $options['content_type'];
            } elseif ($isFolder) {
                // For folders, use a specific content type
                $contentType = 'application/x-directory';
            } else {
                // For files, try to determine content type from extension
                $extension = pathinfo($objectKey, PATHINFO_EXTENSION);
                $contentType = MimeTypes::getMimeType($extension);
            }

            $request = new Models\PutObjectRequest(
                bucket: $sdkConfig['bucket'],
                key: $objectKey,
                // Set storage class if provided
                storageClass: $options['storage_class'] ?? null,
                // Set custom metadata if provided (sent as x-oss-meta-* headers)
                metadata: isset($options['metadata']) && is_array($options['metadata']) ? array_map('strval', $options['metadata']) : null,
                // Set Content-Disposition if provided
                contentDisposition: $options['content_disposition'] ?? null,
                contentType: $contentType,
                body: Psr7Utils::streamFor($content),
            );

            // Execute put object
            $ossClient->putObject($request);

            $this->sdkContainer->getLogger()->info('create_object_success', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'object_type' => $isFolder ? 'folder' : 'file',
                'content_length' => strlen($content),
            ]);
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('create_object_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('create_object_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Create object failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Generate pre-signed URL by credential using OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $objectKey Object key to generate URL for
     * @param array $options Additional options
     * @return string Pre-signed URL
     */
    public function getPreSignedUrlByCredential(array $credential, string $objectKey, array $options = []): string
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            // Set expiration time (default 1 hour)
            $expires = $options['expires'] ?? 3600;

            $this->sdkContainer->getLogger()->info('Aliyun OSS getPreSignedUrlByCredential request', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'method' => $options['method'] ?? 'GET',
                'expires' => $expires,
            ]);

            // Prepare signed URL options
            // For OSS signUrl, response override parameters are set directly in options array
            $signedUrlOptions = [];

            // Apply custom query parameters first
            if (isset($options['custom_query']) && is_array($options['custom_query'])) {
                $signedUrlOptions = $options['custom_query'];
                // 阿里云不允许 response-content-type
                unset($signedUrlOptions['response-content-type']);
            }

            // 设置响应文件名和内容处置方式，默认保持附件下载行为
            if (isset($options['filename'])) {
                $filename = (string) $options['filename'];
                $download = (bool) ($options['download'] ?? true);
                $signedUrlOptions['response-content-disposition']
                    = $this->buildContentDisposition($filename, $download);
            }

            // Handle image processing parameters (only for GET method)
            $method = strtoupper($options['method'] ?? 'GET');
            if ($method === 'GET' && isset($options['image']) && EasyFileTools::isImage($objectKey)) {
                $paramName = $this->imageProcessor->getParameterName();
                // Support new ImageProcessOptions object
                if ($options['image'] instanceof ImageProcessOptions) {
                    $processString = $this->imageProcessor->buildProcessString($options['image']);
                    if (! empty($processString)) {
                        if (! empty($signedUrlOptions[$paramName])) {
                            // 已存在处理参数，追加新的处理指令（去掉 image/ 前缀避免重复）
                            $newPart = preg_replace('/^image\//', '', $processString);
                            $signedUrlOptions[$paramName] = rtrim($signedUrlOptions[$paramName], '/') . '/' . $newPart;
                        } else {
                            $signedUrlOptions[$paramName] = $processString;
                        }
                    }
                }
                // Backward compatibility: support old process string
                elseif (! empty($options['image']['process'])) {
                    $processString = $options['image']['process'];
                    if (! empty($signedUrlOptions[$paramName])) {
                        // 已存在处理参数，追加新的处理指令（去掉 image/ 前缀避免重复）
                        $newPart = preg_replace('/^image\//', '', $processString);
                        $signedUrlOptions[$paramName] = rtrim($signedUrlOptions[$paramName], '/') . '/' . $newPart;
                    } else {
                        $signedUrlOptions[$paramName] = $processString;
                    }
                }
            }

            // Generate signed URL - pass relative seconds, not absolute timestamp
            // 上面整理出的查询参数原样作为请求参数参与签名，和旧版 signUrl 的 options 一致。
            $requestOptions = ['parameters' => array_map('strval', $signedUrlOptions)];
            $request = match ($method) {
                'GET' => new Models\GetObjectRequest(bucket: $sdkConfig['bucket'], key: $objectKey, options: $requestOptions),
                'HEAD' => new Models\HeadObjectRequest(bucket: $sdkConfig['bucket'], key: $objectKey, options: $requestOptions),
                'PUT' => new Models\PutObjectRequest(bucket: $sdkConfig['bucket'], key: $objectKey, options: $requestOptions),
                default => throw new CloudFileException('Unsupported pre-signed URL method for OSS: ' . $method),
            };
            $signedUrl = $ossClient->presign($request, ['expires' => new DateInterval('PT' . (int) $expires . 'S')])->url;

            $this->sdkContainer->getLogger()->info('get_presigned_url_success', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'method' => $method,
                'expires' => $expires,
                'url_length' => strlen($signedUrl),
            ]);

            return $signedUrl;
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('get_presigned_url_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('get_presigned_url_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Generate pre-signed URL failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * 使用 OSS STS 逐项设置或清空完整标签集。
     */
    public function setTagsByCredential(array $credential, array $paths, array $tags, array $options = []): void
    {
        $config = $this->convertCredentialToSdkConfig($credential);
        $client = $this->createOssClient($config);
        $tagging = new Models\Tagging(new Models\TagSet(array_map(
            static fn (array $tag): Models\Tag => new Models\Tag((string) $tag['key'], (string) $tag['value']),
            $tags
        )));
        foreach ($paths as $path) {
            if ($tags === []) {
                $client->deleteObjectTagging(new Models\DeleteObjectTaggingRequest(bucket: $config['bucket'], key: $path));
            } else {
                $client->putObjectTagging(new Models\PutObjectTaggingRequest(bucket: $config['bucket'], key: $path, tagging: $tagging));
            }
        }
    }

    /**
     * Delete multiple objects by credential using Aliyun OSS SDK.
     *
     * @param array $credential Credential information
     * @param array $objectKeys Array of object keys to delete
     * @param array $options Additional options
     * @return array Delete result with success and error information
     * @throws CloudFileException
     */
    public function deleteObjectsByCredential(array $credential, array $objectKeys, array $options = []): array
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create Aliyun OSS client
            $ossClient = $this->createOssClient($sdkConfig);

            // Validate input
            if (empty($objectKeys)) {
                return [
                    'deleted' => [],
                    'errors' => [],
                ];
            }

            // Aliyun OSS supports maximum 1000 objects per request
            $maxObjectsPerRequest = 1000;
            $allDeleted = [];
            $allErrors = [];

            // Process in chunks if there are more than 1000 objects
            $chunks = array_chunk($objectKeys, $maxObjectsPerRequest);

            foreach ($chunks as $chunk) {
                $this->sdkContainer->getLogger()->info('Aliyun OSS deleteObjectsByCredential request', [
                    'bucket' => $sdkConfig['bucket'],
                    'object_count' => count($chunk),
                ]);

                // Execute batch delete using Aliyun OSS deleteObjects method
                $deleteResult = $ossClient->deleteMultipleObjects(new Models\DeleteMultipleObjectsRequest(
                    bucket: $sdkConfig['bucket'],
                    objects: array_map(static fn (string $key): Models\DeleteObject => new Models\DeleteObject(key: $key), $chunk),
                    quiet: false,
                ));

                // 仅记录云端响应明确确认的成功项，不能按请求清单推断全部成功。
                foreach ($deleteResult->deletedObjects ?? [] as $deletedObject) {
                    $allDeleted[] = [
                        'key' => (string) $deletedObject->key,
                        'version_id' => null, // Aliyun doesn't return version info for simple delete
                        'delete_marker' => false,
                        'delete_marker_version_id' => null,
                    ];
                }
            }

            $result = [
                'deleted' => $allDeleted,
                'errors' => $allErrors,
            ];

            $this->sdkContainer->getLogger()->info('delete_objects_success', [
                'bucket' => $sdkConfig['bucket'],
                'total_requested' => count($objectKeys),
                'total_deleted' => count($allDeleted),
            ]);

            return $result;
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('delete_objects_oss_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_count' => count($objectKeys),
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('delete_objects_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_count' => count($objectKeys),
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Delete objects failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Set object metadata by credential using Aliyun OSS SDK.
     *
     * @param array $credential Credential information
     * @param string $objectKey Object key to set metadata
     * @param array $metadata Metadata to set
     * @param array $options Additional options
     */
    public function setHeadObjectByCredential(array $credential, string $objectKey, array $metadata, array $options = []): void
    {
        try {
            // Convert credential to SDK config
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS SDK client
            $ossClient = $this->createOssClient($sdkConfig);

            $this->sdkContainer->getLogger()->info('Aliyun OSS setHeadObjectByCredential request', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'metadata_count' => count($metadata),
            ]);

            // Prepare copy options for metadata modification
            // In Aliyun OSS, modifying metadata is done through copyObject with REPLACE directive
            $request = new Models\CopyObjectRequest(
                bucket: $sdkConfig['bucket'],      // destination bucket (same as source)
                key: $objectKey,                   // destination object (same as source)
                sourceBucket: $sdkConfig['bucket'],
                sourceKey: $objectKey,
                // Set metadata directive to REPLACE - ignore source metadata and use new metadata
                metadataDirective: 'REPLACE',
                // 请求模型没有 Content-Language 字段，按原样作为请求头发送
                options: isset($metadata['content_language']) ? ['headers' => ['Content-Language' => (string) $metadata['content_language']]] : null,
            );

            // Set standard HTTP headers if provided
            if (isset($metadata['content_type'])) {
                $request->contentType = (string) $metadata['content_type'];
            }
            if (isset($metadata['content_disposition'])) {
                $request->contentDisposition = (string) $metadata['content_disposition'];
            }
            if (isset($metadata['content_encoding'])) {
                $request->contentEncoding = (string) $metadata['content_encoding'];
            }
            if (isset($metadata['cache_control'])) {
                $request->cacheControl = (string) $metadata['cache_control'];
            }
            if (isset($metadata['expires'])) {
                $request->expires = (string) $metadata['expires'];
            }

            // Set custom metadata (sent as x-oss-meta-* headers)
            $customMeta = [];
            foreach ($metadata as $key => $value) {
                // Skip standard HTTP headers
                if (in_array($key, ['content_type', 'content_disposition', 'content_encoding', 'content_language', 'cache_control', 'expires'])) {
                    continue;
                }
                $customMeta[$key] = (string) $value;
            }
            if ($customMeta !== []) {
                $request->metadata = $customMeta;
            }

            // Execute copy object to same location with new metadata (metadata modification)
            $ossClient->copyObject($request);

            $this->sdkContainer->getLogger()->info('set_object_meta_success', [
                'bucket' => $sdkConfig['bucket'],
                'object_key' => $objectKey,
                'metadata_count' => count($metadata),
            ]);
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('set_object_meta_oss_error', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);
            throw new CloudFileException('OSS SDK error: ' . $exception->getMessage(), 0, $exception);
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('set_object_meta_failed', [
                'bucket' => $sdkConfig['bucket'] ?? 'unknown',
                'object_key' => $objectKey,
                'error' => $exception->getMessage(),
            ]);
            throw new CloudFileException('Set object metadata failed: ' . $exception->getMessage(), 0, $exception);
        }
    }

    /**
     * Create OSS client - using OSS SDK v2 approach.
     *
     * 使用阿里云新版 SDK（alibabacloud/oss-v2）。旧版 aliyuncs/oss-sdk-php 每个请求都新建并关闭 curl 句柄，
     * 连同一个客户端内部都不复用连接，也没有注入入口。新版允许传入底层处理器：客户端随临时凭证每次新建，
     * 连接层用进程内共用的 SharedHttpHandler，和 TOS 一样，不同凭证的请求复用同一批连接。签名默认 V4。
     */
    protected function createOssClient(array $config): OssClient
    {
        $endpoint = $config['endpoint'];
        $accessKeyId = $config['accessKeyId'];
        $accessKeySecret = $config['accessKeySecret'];
        $securityToken = $config['securityToken'] ?? null;
        $region = $config['region'] ?? 'cn-hangzhou';

        // Use StaticCredentialsProvider to create credential provider (supports STS)
        $ossConfig = OssConfig::loadDefault();
        $ossConfig->setCredentialsProvider(new StaticCredentialsProvider($accessKeyId, $accessKeySecret, $securityToken));
        $ossConfig->setEndpoint($endpoint);
        $ossConfig->setRegion($region);

        return new OssClient($ossConfig, ['handler' => $this->ossHttpHandler()]);
    }

    /**
     * OSS 客户端最底层的 HTTP 处理器，默认是进程内共用的连接层；隔离测试可替换成模拟处理器。
     */
    protected function ossHttpHandler(): callable
    {
        return SharedHttpHandler::get();
    }

    /**
     * 从 SDK 的操作异常里取出服务端返回的错误（状态码、错误码、请求 ID），网络错误等没有时返回 null。
     */
    private function serviceError(Throwable $exception): ?ServiceException
    {
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof ServiceException) {
                return $cause;
            }
        }
        return null;
    }

    /**
     * 列目录的修改时间沿用旧版 SDK 的格式：OSS 返回的原始 UTC 时间字符串，如 2026-12-07T04:22:02.000Z。
     */
    private function formatListTime(?DateTimeInterface $time): ?string
    {
        if ($time === null) {
            return null;
        }
        $utc = (new \DateTimeImmutable('@' . $time->getTimestamp()))->setTimezone(new DateTimeZone('UTC'));
        return $utc->format('Y-m-d\TH:i:s') . sprintf('.%03dZ', (int) $time->format('v'));
    }

    /**
     * Upload single object using STS credential via OSS SDK.
     * @see https://help.aliyun.com/zh/oss/developer-reference/simple-upload
     */
    private function uploadObjectWithSts(array $credential, UploadFile $uploadFile): void
    {
        $key = '';
        try {
            // Convert credential format to SDK configuration
            $sdkConfig = $this->convertCredentialToSdkConfig($credential);

            // Create OSS client with STS credential
            $ossClient = $this->createOssClient($sdkConfig);

            $bucket = $sdkConfig['bucket'];
            $dir = $sdkConfig['dir'] ?? '';
            $key = $dir . $uploadFile->getKeyPath();
            $filePath = $uploadFile->getRealPath();

            // Use OSS SDK's putObjectFromFile method for simple upload
            $ossClient->putObjectFromFile(
                new Models\PutObjectRequest(bucket: $bucket, key: $key, contentType: $uploadFile->getMimeType() ?: 'application/octet-stream'),
                $filePath
            );

            $uploadFile->setKey($key);

            $this->sdkContainer->getLogger()->info('simple_upload_success_sts', [
                'key' => $key,
                'bucket' => $bucket,
                'file_size' => $uploadFile->getSize(),
            ]);
        } catch (OperationException $exception) {
            $service = $this->serviceError($exception);
            $this->sdkContainer->getLogger()->error('simple_upload_fail_sts', [
                'key' => $key,
                'bucket' => $sdkConfig['bucket'] ?? '',
                'error' => $exception->getMessage(),
                'error_code' => $service?->getErrorCode(),
                'request_id' => $service?->getRequestId(),
            ]);

            throw new CloudFileException(
                sprintf(
                    'OSS STS simple upload failed: %s (ErrorCode: %s, RequestId: %s)',
                    $exception->getMessage(),
                    $service?->getErrorCode(),
                    $service?->getRequestId()
                ),
                0,
                $exception
            );
        } catch (Throwable $exception) {
            $this->sdkContainer->getLogger()->error('simple_upload_fail_sts', [
                'key' => $key,
                'bucket' => $sdkConfig['bucket'] ?? '',
                'error' => $exception->getMessage(),
            ]);

            throw new CloudFileException(
                'OSS STS simple upload failed: ' . $exception->getMessage(),
                0,
                $exception
            );
        }
    }

    /**
     * Convert credential to OSS SDK configuration format.
     */
    private function convertCredentialToSdkConfig(array $credential): array
    {
        if (! isset($credential['temporary_credential'])) {
            throw new CloudFileException('Missing temporary_credential in credential');
        }

        $tempCredential = $credential['temporary_credential'];

        // 优先使用临时凭证返回的 endpoint，缺省时再按 region 兼容旧格式
        $region = $tempCredential['region'];
        $endpoint = $tempCredential['endpoint'] ?? "https://{$region}.aliyuncs.com";

        // OSS SDK V4 签名使用标准区域名，需要移除 endpoint 中的协议前缀和内网后缀
        $signingRegion = preg_replace('/^oss-/', '', $region) ?? $region;
        $signingRegion = preg_replace('/-internal$/', '', $signingRegion) ?? $signingRegion;

        return [
            'endpoint' => $endpoint,
            'accessKeyId' => $tempCredential['access_key_id'],
            'accessKeySecret' => $tempCredential['access_key_secret'],
            'securityToken' => $tempCredential['sts_token'],
            'bucket' => $tempCredential['bucket'],
            'dir' => $tempCredential['dir'],
            'region' => $signingRegion,
        ];
    }

    private function aliyunCalcStringToSign($method, $date, array $headers, $resourcePath, array $query): string
    {
        /*
        SignToString =
            VERB + "\n"
            + Content-MD5 + "\n"
            + Content-Type + "\n"
            + Date + "\n"
            + CanonicalizedOSSHeaders
            + CanonicalizedResource
        Signature = base64(hmac-sha1(AccessKeySecret, SignToString))
        */
        $contentMd5 = '';
        $contentType = '';
        // CanonicalizedOSSHeaders
        $signheaders = [];
        foreach ($headers as $key => $value) {
            $lowk = strtolower($key);
            if (strncmp($lowk, 'x-oss-', 6) == 0) {
                $signheaders[$lowk] = $value;
            } elseif ($lowk === 'content-md5') {
                $contentMd5 = $value;
            } elseif ($lowk === 'content-type') {
                $contentType = $value;
            }
        }
        ksort($signheaders);
        $canonicalizedOSSHeaders = '';
        foreach ($signheaders as $key => $value) {
            $canonicalizedOSSHeaders .= $key . ':' . $value . "\n";
        }
        // CanonicalizedResource
        $signquery = [];
        foreach ($query as $key => $value) {
            if (in_array($key, $this->signKeyList)) {
                $signquery[$key] = $value;
            }
        }
        ksort($signquery);
        $sortedQueryList = [];
        foreach ($signquery as $key => $value) {
            if (strlen($value) > 0) {
                $sortedQueryList[] = $key . '=' . $value;
            } else {
                $sortedQueryList[] = $key;
            }
        }
        $queryStringSorted = implode('&', $sortedQueryList);
        $canonicalizedResource = $resourcePath;
        if (! empty($queryStringSorted)) {
            $canonicalizedResource .= '?' . $queryStringSorted;
        }
        return $method . "\n" . $contentMd5 . "\n" . $contentType . "\n" . $date . "\n" . $canonicalizedOSSHeaders . $canonicalizedResource;
    }
}
