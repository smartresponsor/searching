<?php

declare(strict_types=1);

namespace App\Searching\Service\Provider;

use App\Searching\Contract\Provider\SearchBackendClientInterface;
use App\Searching\ValueObject\Provider\SearchProviderConfiguration;
use App\Searching\ValueObject\Provider\SearchProviderResult;
use App\Searching\ValueObject\Provider\SearchProviderStatus;
use App\Searching\ValueObject\Result\SearchFacet;
use App\Searching\ValueObject\Result\SearchHighlight;
use App\Searching\ValueObject\Result\SearchResultItem;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * HTTP JSON transport for the existing Elasticsearch/OpenSearch provider contracts.
 * Endpoint selection is configuration-only; permission decisions remain application-owned.
 */
final readonly class SearchHttpBackendClient implements SearchBackendClientInterface
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private SearchProviderConfiguration $configuration,
    ) {
    }

    public function index(string $indexName, string $documentId, array $payload): void
    {
        $this->request('PUT', $this->indexPath($indexName).'/_doc/'.$this->documentPath($documentId), [200, 201], ['json' => $payload]);
    }

    public function bulkIndex(string $indexName, iterable $documents): void
    {
        $path = $this->indexPath($indexName).'/_bulk';
        $lines = [];
        foreach ($documents as $document) {
            $lines[] = json_encode(['index' => ['_id' => $this->documentId($document['documentId'])]], JSON_THROW_ON_ERROR);
            $lines[] = json_encode($document['payload'], JSON_THROW_ON_ERROR);
            if (200 <= count($lines)) {
                $this->flushBulk($path, $lines);
                $lines = [];
            }
        }

        if ([] !== $lines) {
            $this->flushBulk($path, $lines);
        }
    }

    public function delete(string $indexName, string $documentId): void
    {
        $this->request('DELETE', $this->indexPath($indexName).'/_doc/'.$this->documentPath($documentId), [200, 404]);
    }

    public function search(string $indexName, array $payload): SearchProviderResult
    {
        // Internal tracing metadata is not a backend request field.
        unset($payload['_searching']);
        $data = $this->json($this->request('POST', $this->indexPath($indexName).'/_search', [200], ['json' => $payload]));
        $hits = $data['hits'] ?? null;
        if (!is_array($hits) || !is_array($hits['hits'] ?? null) || !array_is_list($hits['hits'])) {
            throw new \RuntimeException('Invalid search backend response.');
        }
        $total = $hits['total'] ?? null;
        $total = is_array($total) ? ($total['value'] ?? null) : $total;
        if (!is_int($total) || 0 > $total) {
            throw new \RuntimeException('Invalid search backend hit count.');
        }
        $items = [];
        foreach ($hits['hits'] as $hit) {
            $items[] = $this->mapHit($hit);
        }

        $facets = [];
        foreach ($data['aggregations'] ?? [] as $name => $aggregation) {
            if (!is_string($name) || !is_array($aggregation) || !is_array($aggregation['buckets'] ?? null)) {
                continue;
            }
            $buckets = [];
            foreach ($aggregation['buckets'] as $bucket) {
                if (!is_array($bucket) || !is_int($bucket['doc_count'] ?? null) || !is_scalar($bucket['key'] ?? null)) {
                    throw new \RuntimeException('Invalid search backend facet.');
                }
                $buckets[(string) $bucket['key']] = $bucket['doc_count'];
            }
            $facets[] = new SearchFacet($name, $buckets);
        }

        return new SearchProviderResult($total, $items, $facets);
    }

    public function indexExists(string $indexName): bool
    {
        return 200 === $this->request('HEAD', $this->indexPath($indexName), [200, 404])->getStatusCode();
    }

    public function createIndex(string $indexName, array $mapping): void
    {
        $data = $this->json($this->request('PUT', $this->indexPath($indexName), [200, 201], ['json' => $mapping]));
        if (true !== ($data['acknowledged'] ?? false)) {
            throw new \RuntimeException('Search backend did not acknowledge index creation.');
        }
    }

    public function deleteIndex(string $indexName): void
    {
        $response = $this->request('DELETE', $this->indexPath($indexName), [200, 404]);
        if (200 === $response->getStatusCode() && true !== ($this->json($response)['acknowledged'] ?? false)) {
            throw new \RuntimeException('Search backend did not acknowledge index deletion.');
        }
    }

    public function getStatus(string $providerName, array $configuration = []): SearchProviderStatus
    {
        if ($providerName !== $this->configuration->nameEntity || !$this->configuration->enabled || null === $this->configuration->dsn) {
            return new SearchProviderStatus($providerName, false, 'disabled');
        }
        try {
            $data = $this->json($this->request('GET', '/', [200]));
            if (!is_string($data['version']['number'] ?? null)) {
                throw new \RuntimeException('Invalid search backend identity.');
            }

            return new SearchProviderStatus($providerName, true, 'available');
        } catch (\Throwable) {
            // Never include endpoint credentials or raw backend bodies in status metadata.
            return new SearchProviderStatus($providerName, false, 'unavailable');
        }
    }

    /** @param list<string> $lines */
    private function flushBulk(string $path, array $lines): void
    {
        $data = $this->json($this->request('POST', $path, [200], [
            'headers' => ['Content-Type' => 'application/x-ndjson'],
            'body' => implode("\n", $lines)."\n",
        ]));
        if (false !== ($data['errors'] ?? null) || !is_array($data['items'] ?? null) || count($data['items']) !== intdiv(count($lines), 2)) {
            throw new \RuntimeException('Search backend bulk indexing failed.');
        }
        foreach ($data['items'] as $item) {
            if (!in_array($item['index']['status'] ?? null, [200, 201], true)) {
                throw new \RuntimeException('Search backend bulk indexing failed.');
            }
        }
    }

    private function mapHit(mixed $hit): SearchResultItem
    {
        $source = is_array($hit) ? ($hit['_source'] ?? null) : null;
        if (!is_array($source)) {
            throw new \RuntimeException('Invalid search backend document.');
        }
        foreach (['component', 'resource_type', 'resource_id', 'title', 'route_name'] as $name) {
            if (!is_string($source[$name] ?? null) || '' === $source[$name]) {
                throw new \RuntimeException('Invalid search backend document.');
            }
        }
        // All three fields are emitted by SearchDocumentPayloadMapper. Missing or
        // malformed authorization metadata is not equivalent to unrestricted data.
        foreach (['owner_id', 'vendor_id'] as $name) {
            if (!array_key_exists($name, $source) || (null !== $source[$name] && (!is_string($source[$name]) || '' === $source[$name]))) {
                throw new \RuntimeException('Invalid search backend authorization metadata.');
            }
        }
        $permissions = $source['permissions'] ?? null;
        if (!is_array($permissions) || !array_is_list($permissions)) {
            throw new \RuntimeException('Invalid search backend authorization metadata.');
        }
        foreach ($permissions as $permission) {
            if (!is_string($permission) || '' === $permission) {
                throw new \RuntimeException('Invalid search backend authorization metadata.');
            }
        }
        if (!is_array($source['route_parameters'] ?? null) || (isset($source['summary']) && !is_string($source['summary']))) {
            throw new \RuntimeException('Invalid search backend document.');
        }
        $metadata = [
            'ownerId' => $source['owner_id'],
            'vendorId' => $source['vendor_id'],
            'requiredPermissions' => $permissions,
        ];
        if (null !== $source['owner_id']) {
            $metadata['visibility'] = 'private';
        }
        $highlights = [];
        foreach ($hit['highlight'] ?? [] as $field => $fragments) {
            if (!is_string($field) || !is_array($fragments) || !array_is_list($fragments) || count($fragments) !== count(array_filter($fragments, 'is_string'))) {
                throw new \RuntimeException('Invalid search backend highlight.');
            }
            $highlights[] = new SearchHighlight($field, $fragments);
        }

        return new SearchResultItem(
            component: $source['component'],
            resourceType: $source['resource_type'],
            resourceId: $source['resource_id'],
            title: $source['title'],
            summary: $source['summary'] ?? null,
            routeName: $source['route_name'],
            routeParameters: $source['route_parameters'],
            score: is_numeric($hit['_score'] ?? null) ? (float) $hit['_score'] : 0.0,
            highlights: $highlights,
            metadata: $metadata,
        );
    }

    private function indexPath(string $name): string
    {
        // Never accept wildcard, multi-index or path expressions for lifecycle operations.
        if (!preg_match('/^[a-z0-9][a-z0-9_\\-]{0,254}$/D', $name)) {
            throw new \InvalidArgumentException('Invalid search index name.');
        }

        return '/'.$name;
    }

    private function documentId(string $id): string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9_\\-]{0,511}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid search document identifier.');
        }

        return $id;
    }

    private function documentPath(string $id): string
    {
        return rawurlencode($this->documentId($id));
    }

    /**
     * @param list<int> $expected
     * @param array<string,mixed> $options
     */
    private function request(string $method, string $path, array $expected, array $options = []): ResponseInterface
    {
        $dsn = $this->configuration->dsn;
        $parts = null === $dsn ? false : parse_url($dsn);
        if (!$this->configuration->enabled || !is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || !isset($parts['host']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \RuntimeException('Search backend is not configured.');
        }

        try {
            $response = $this->httpClient->request($method, rtrim($dsn, '/').$path, $options + [
                'headers' => ['Accept' => 'application/json'],
                'max_redirects' => 0,
                'timeout' => 5.0,
                'max_duration' => 15.0,
            ]);
            $status = $response->getStatusCode();
        } catch (\Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface) {
            throw new \RuntimeException('Search backend transport failed.');
        }
        if (!in_array($status, $expected, true)) {
            throw new \RuntimeException('Unexpected search backend HTTP status.');
        }

        return $response;
    }

    /** @return array<string,mixed> */
    private function json(ResponseInterface $response): array
    {
        try {
            return $response->toArray(false);
        } catch (\Symfony\Contracts\HttpClient\Exception\ExceptionInterface) {
            throw new \RuntimeException('Invalid search backend response.');
        }
    }
}
