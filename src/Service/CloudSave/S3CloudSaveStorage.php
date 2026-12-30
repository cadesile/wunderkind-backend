<?php

declare(strict_types=1);

namespace App\Service\CloudSave;

use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\S3\Input\GetObjectRequest;
use AsyncAws\S3\Input\PutObjectRequest;
use AsyncAws\S3\S3Client;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** Hetzner Object Storage, or anything else that speaks S3. */
#[AsAlias(CloudSaveStorage::class)]
final class S3CloudSaveStorage implements CloudSaveStorage
{
    private ?S3Client $client = null;

    public function __construct(
        #[Autowire(env: 'CLOUD_SAVES_ENDPOINT')] private readonly string $endpoint,
        #[Autowire(env: 'CLOUD_SAVES_REGION')] private readonly string $region,
        #[Autowire(env: 'CLOUD_SAVES_BUCKET')] private readonly string $bucket,
        #[Autowire(env: 'CLOUD_SAVES_KEY')] private readonly string $accessKey,
        #[Autowire(env: 'CLOUD_SAVES_SECRET')] #[\SensitiveParameter] private readonly string $secretKey,
        #[Autowire(env: 'CLOUD_SAVES_PREFIX')] private readonly string $prefix,
        private readonly HttpClientInterface $httpClient,
    ) {}

    public function isConfigured(): bool
    {
        foreach ([$this->endpoint, $this->region, $this->bucket, $this->accessKey, $this->secretKey, $this->prefix] as $value) {
            if (trim($value) === '') {
                return false;
            }
        }

        return true;
    }

    public function uploadUrl(string $key, \DateTimeImmutable $expires): string
    {
        return $this->client()->presign(
            new PutObjectRequest(['Bucket' => $this->bucket, 'Key' => $this->path($key)]),
            $expires,
        );
    }

    public function downloadUrl(string $key, \DateTimeImmutable $expires): string
    {
        return $this->client()->presign(
            new GetObjectRequest(['Bucket' => $this->bucket, 'Key' => $this->path($key)]),
            $expires,
        );
    }

    public function stat(string $key): ?array
    {
        try {
            $head = $this->client()->headObject(['Bucket' => $this->bucket, 'Key' => $this->path($key)]);

            // A file sent in one PUT has its MD5 as its ETag.
            return ['size' => (int) $head->getContentLength(), 'md5' => strtolower(trim((string) $head->getEtag(), '"'))];
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404) {
                return null;
            }
            throw $e;
        }
    }

    public function delete(string $key): void
    {
        $this->client()->deleteObject(['Bucket' => $this->bucket, 'Key' => $this->path($key)])->resolve();
    }

    public function all(): iterable
    {
        $root = $this->path('');
        foreach ($this->client()->listObjectsV2(['Bucket' => $this->bucket, 'Prefix' => $root])->getContents() as $object) {
            yield substr((string) $object->getKey(), \strlen($root)) => $object->getLastModified() ?? new \DateTimeImmutable();
        }
    }

    private function path(string $key): string
    {
        return trim($this->prefix, '/') . '/' . $key;
    }

    private function client(): S3Client
    {
        return $this->client ??= new S3Client([
            'endpoint'          => $this->endpoint,
            'region'            => $this->region,
            'accessKeyId'       => $this->accessKey,
            'accessKeySecret'   => $this->secretKey,
            'pathStyleEndpoint' => true,
        ], null, $this->httpClient);
    }
}
