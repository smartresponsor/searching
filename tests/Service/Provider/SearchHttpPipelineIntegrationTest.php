<?php

declare(strict_types=1);

namespace App\Searching\Tests\Service\Provider;

use App\Searching\Builder\Provider\SearchBackendQueryBuilder;
use App\Searching\Builder\Provider\SearchBackendSuggestionBuilder;
use App\Searching\Builder\Provider\SearchBulkOperationBuilder;
use App\Searching\Builder\Provider\SearchIndexMappingBuilder;
use App\Searching\Builder\Provider\SearchIndexNameBuilder;
use App\Searching\Builder\SearchResultPayloadBuilder;
use App\Searching\Factory\SearchResultPayloadFactory;
use App\Searching\Provider\Backend\SearchElasticsearchProvider;
use App\Searching\Provider\Backend\SearchOpenSearchProvider;
use App\Searching\Provider\Query\SearchSuggestionProvider;
use App\Searching\Provider\SearchResponseProvider;
use App\Searching\Resolver\Observability\SearchExecutionContextResolver;
use App\Searching\Service\Flow\SearchNullOperationLimiter;
use App\Searching\Service\Provider\SearchDocumentPayloadMapper;
use App\Searching\Service\Provider\SearchHttpBackendClient;
use App\Searching\Service\Query\SearchNullQueryLogger;
use App\Searching\Service\Query\SearchQueryExecutor;
use App\Searching\Service\Query\SearchResultHydrator;
use App\Searching\Service\Registry\SearchableResourceRegistry;
use App\Searching\Service\SearchResponseMapper;
use App\Searching\Service\SearchResponseSerializer;
use App\Searching\Service\Security\SearchPermissionChecker;
use App\Searching\Service\Security\SearchPermissionFilter;
use App\Searching\ValueObject\Document\SearchDocument;
use App\Searching\ValueObject\Provider\SearchProviderConfiguration;
use App\Searching\ValueObject\Query\SearchSuggestionQuery;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

/** All application services are real; only the remote HTTP engine is simulated. */
final class SearchHttpPipelineIntegrationTest extends TestCase
{
    public function testElasticsearchAnonymousPayloadExcludesRestrictedHits(): void
    {
        $this->assertAnonymousPipeline('elasticsearch');
    }

    public function testOpenSearchAnonymousPayloadExcludesRestrictedHits(): void
    {
        $this->assertAnonymousPipeline('opensearch');
    }

    private function assertAnonymousPipeline(string $name): void
    {
        $docs = [];
        $requests = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$docs, &$requests): MockResponse {
            $path = parse_url($url, PHP_URL_PATH);
            $requests[] = [$method, $path];
            if ('/' === $path && 'GET' === $method) {
                return new MockResponse('{"version":{"number":"8.0.0"}}');
            }
            if ('/sr_catalog_product/_bulk' === $path && 'POST' === $method) {
                $lines = explode("\n", trim($options['body']));
                $items = [];
                for ($i = 0; $i < count($lines); $i += 2) {
                    $action = json_decode($lines[$i], true, flags: JSON_THROW_ON_ERROR);
                    $docs[$action['index']['_id']] = json_decode($lines[$i + 1], true, flags: JSON_THROW_ON_ERROR);
                    $items[] = ['index' => ['status' => 201]];
                }
                return new MockResponse(json_encode(['errors' => false, 'items' => $items], JSON_THROW_ON_ERROR));
            }
            if ('/sr_catalog_product/_search' === $path && 'POST' === $method) {
                $query = json_decode($options['body'], true, flags: JSON_THROW_ON_ERROR);
                self::assertArrayNotHasKey('_searching', $query);
                self::assertArrayHasKey('query', $query);
                // Deliberately return all fixture hits; test application-side filtering.
                return new MockResponse(json_encode([
                    'hits' => ['total' => ['value' => count($docs)], 'hits' => array_values(array_map(
                        static fn (array $doc): array => ['_source' => $doc, '_score' => 1.0],
                        $docs,
                    ))],
                    'aggregations' => ['classification' => ['buckets' => [['key' => 'fixture-private', 'doc_count' => 3]]]],
                ], JSON_THROW_ON_ERROR));
            }
            throw new \LogicException('Unexpected fixture HTTP operation.');
        });
        $config = new SearchProviderConfiguration($name, true, 'https://search.example.test', 'sr');
        $names = new SearchIndexNameBuilder();
        $class = 'elasticsearch' === $name ? SearchElasticsearchProvider::class : SearchOpenSearchProvider::class;
        $provider = new $class(
            $config, $names, new SearchBackendQueryBuilder(), new SearchBackendSuggestionBuilder(),
            new SearchBulkOperationBuilder($names, new SearchDocumentPayloadMapper()),
            new SearchIndexMappingBuilder(), new SearchHttpBackendClient($client, $config),
        );
        $provider->bulkIndex([
            $this->document('fixture-public', null, null, []),
            $this->document('fixture-owner-only', 'fixture-owner', null, []),
            $this->document('fixture-vendor-only', null, 'fixture-vendor', []),
            $this->document('fixture-permission-only', null, null, ['catalog.private']),
        ]);
        self::assertCount(4, $docs);
        $suggestions = new SearchSuggestionProvider($provider);
        $executor = new SearchQueryExecutor(
            $provider, new SearchResultHydrator(), new SearchPermissionFilter(new SearchPermissionChecker()),
            new SearchNullQueryLogger(), new SearchNullOperationLimiter(),
        );
        $response = new SearchResponseProvider($executor, $suggestions, $provider, new SearchableResourceRegistry(), new SearchResponseMapper());
        $builder = new SearchResultPayloadBuilder($response, new SearchExecutionContextResolver(), new SearchResultPayloadFactory(new SearchResponseSerializer()));
        $payload = $builder->build(new Request(['q' => 'fixture', 'component' => 'catalog', 'resourceType' => 'product']));
        $result = $payload['data']['result'];
        self::assertSame(200, $payload['meta']['status_code']);
        self::assertSame(1, $result['total']);
        self::assertSame(['fixture-public'], array_column($result['items'], 'resourceId'));
        self::assertSame([], $result['facets']);
        self::assertSame([], $result['suggestions']);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach (['fixture-owner-only', 'fixture-vendor-only', 'fixture-permission-only', 'fixture-private', 'provider_total'] as $restricted) {
            self::assertStringNotContainsString($restricted, $json);
        }
        // Existing suggestion contract is fail-closed until explicit public metadata is available.
        self::assertSame([], $suggestions->suggestByQuery(new SearchSuggestionQuery('fixture', components: ['catalog'], resourceTypes: ['product'])));
        self::assertSame([
            ['POST', '/sr_catalog_product/_bulk'], ['GET', '/'],
            ['POST', '/sr_catalog_product/_search'], ['POST', '/sr_catalog_product/_search'],
        ], $requests);
    }

    /** @param list<string> $permissions */
    private function document(string $id, ?string $owner, ?string $vendor, array $permissions): SearchDocument
    {
        return new SearchDocument(
            component: 'catalog', resourceType: 'product', resourceId: $id, title: $id,
            summary: 'Synthetic fixture', body: null, keywords: ['fixture'], facets: [],
            permissions: $permissions, locale: 'en', vendorId: $vendor, ownerId: $owner,
            routeName: 'catalog_view', routeParameters: ['id' => $id],
            updatedAt: new \DateTimeImmutable('2026-12-04T00:00:00+00:00'),
        );
    }
}
