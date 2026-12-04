<?php

declare(strict_types=1);

namespace App\Searching\Tests\Service\Provider;

use App\Searching\Service\Provider\SearchHttpBackendClient;
use App\Searching\Service\Security\SearchPermissionChecker;
use App\Searching\ValueObject\Provider\SearchProviderConfiguration;
use App\Searching\ValueObject\Query\SearchQuery;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class SearchHttpBackendClientTest extends TestCase
{
    private function client(MockHttpClient $http, bool $enabled = true): SearchHttpBackendClient
    {
        return new SearchHttpBackendClient($http, new SearchProviderConfiguration('elasticsearch', $enabled, 'https://search.example.test', 'sr'));
    }

    public function testMapsHitsAndPreservesAuthorizationMetadataWithoutSendingTrace(): void
    {
        $source = [
            'component' => 'catalog', 'resource_type' => 'product', 'resource_id' => 'synthetic-1',
            'title' => 'Fixture product', 'summary' => 'Example', 'route_name' => 'catalog_view',
            'route_parameters' => ['id' => 'synthetic-1'], 'owner_id' => 'fixture-owner',
            'vendor_id' => 'fixture-vendor', 'permissions' => ['catalog.view'],
        ];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($source): MockResponse {
            self::assertSame('POST', $method);
            self::assertSame('https://search.example.test/sr_catalog_product/_search', $url);
            self::assertSame(['query' => ['match_all' => []]], json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR));
            return new MockResponse(json_encode([
                'hits' => ['total' => ['value' => 1], 'hits' => [['_source' => $source, '_score' => 2.5, 'highlight' => ['title' => ['Fixture']]]]],
                'aggregations' => ['status' => ['buckets' => [['key' => 'active', 'doc_count' => 1]]]],
            ], JSON_THROW_ON_ERROR));
        });
        $result = $this->client($http)->search('sr_catalog_product', ['query' => ['match_all' => []], '_searching' => ['internal' => true]]);
        self::assertSame(1, $result->total);
        self::assertSame('synthetic-1', $result->items[0]->resourceId);
        self::assertSame('fixture-owner', $result->items[0]->metadata['ownerId']);
        self::assertSame('fixture-vendor', $result->items[0]->metadata['vendorId']);
        self::assertSame(['catalog.view'], $result->items[0]->metadata['requiredPermissions']);
        self::assertSame('private', $result->items[0]->metadata['visibility']);
        self::assertSame(2.5, $result->items[0]->score);
        self::assertSame(['Fixture'], $result->items[0]->highlights[0]->fragments);
        self::assertSame(['active' => 1], $result->facets[0]->buckets);
        self::assertFalse((new SearchPermissionChecker())->decide($result->items[0], new SearchQuery(query: 'fixture'))->allowed);
    }

    public function testRejectsMalformedAuthorizationMetadata(): void
    {
        $source = ['component' => 'catalog', 'resource_type' => 'product', 'resource_id' => 'fixture', 'title' => 'Fixture', 'route_name' => 'catalog_view', 'route_parameters' => []];
        $http = new MockHttpClient(new MockResponse(json_encode(['hits' => ['total' => 1, 'hits' => [['_source' => $source]]]], JSON_THROW_ON_ERROR)));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('authorization metadata');
        $this->client($http)->search('sr_catalog_product', []);
    }

    public function testLifecycleAndBulkHttpContracts(): void
    {
        $calls = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
            $path = parse_url($url, PHP_URL_PATH);
            $calls[] = [$method, $path];
            return match ($path) {
                '/' => new MockResponse('{"version":{"number":"8.0.0"}}'),
                '/sr_test/_bulk' => $this->bulkResponse($options),
                '/sr_test/_doc/fixture' => new MockResponse('{}', ['http_code' => 'PUT' === $method ? 201 : 404]),
                '/sr_test' => 'HEAD' === $method ? new MockResponse('', ['http_code' => 404]) : new MockResponse('{"acknowledged":true}'),
                default => throw new \LogicException('Unexpected request.'),
            };
        });
        $client = $this->client($http);
        self::assertTrue($client->getStatus('elasticsearch')->available);
        self::assertFalse($client->indexExists('sr_test'));
        $client->createIndex('sr_test', ['mappings' => ['properties' => []]]);
        $client->index('sr_test', 'fixture', ['title' => 'Fixture']);
        $client->bulkIndex('sr_test', [['documentId' => 'fixture', 'payload' => ['title' => 'Fixture']]]);
        $client->delete('sr_test', 'fixture');
        $client->deleteIndex('sr_test');
        self::assertSame([
            ['GET', '/'], ['HEAD', '/sr_test'], ['PUT', '/sr_test'], ['PUT', '/sr_test/_doc/fixture'],
            ['POST', '/sr_test/_bulk'], ['DELETE', '/sr_test/_doc/fixture'], ['DELETE', '/sr_test'],
        ], $calls);
    }

    public function testBulkItemFailureIsNotReportedAsSuccess(): void
    {
        $http = new MockHttpClient(new MockResponse('{"errors":true,"items":[{"index":{"status":400}}]}'));
        $this->expectException(\RuntimeException::class);
        $this->client($http)->bulkIndex('sr_test', [['documentId' => 'fixture', 'payload' => []]]);
    }

    public function testDisabledStatusAndInvalidIndexDoNotMakeRequests(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('Unexpected HTTP request.'));
        self::assertFalse($this->client($http, false)->getStatus('elasticsearch')->available);
        $this->expectException(\InvalidArgumentException::class);
        $this->client($http)->deleteIndex('*');
    }

    public function testInvalidDocumentIdentifierDoesNotMakeRequest(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('Unexpected HTTP request.'));
        $this->expectException(\InvalidArgumentException::class);
        $this->client($http)->delete('sr_test', '..');
    }

    public function testUnavailableStatusDoesNotExposeRawBackendError(): void
    {
        $http = new MockHttpClient(new MockResponse('{"error":"fixture internal details"}', ['http_code' => 503]));
        $status = $this->client($http)->getStatus('elasticsearch');
        self::assertFalse($status->available);
        self::assertSame('unavailable', $status->status);
        self::assertSame([], $status->metadata);
    }

    private function bulkResponse(array $options): MockResponse
    {
        self::assertSame("{\"index\":{\"_id\":\"fixture\"}}\n{\"title\":\"Fixture\"}\n", $options['body']);
        return new MockResponse('{"errors":false,"items":[{"index":{"status":201}}]}');
    }
}
