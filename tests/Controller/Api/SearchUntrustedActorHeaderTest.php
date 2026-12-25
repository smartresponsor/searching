<?php

declare(strict_types=1);

namespace App\Searching\Tests\Controller\Api;

use App\Searching\Contract\Observability\SearchExecutionContextResolverInterface;
use App\Searching\Contract\Query\SearchQueryExecutorInterface;
use App\Searching\Contract\Query\SearchResponseProviderInterface;
use App\Searching\Contract\Query\SearchSuggestionProviderInterface;
use App\Searching\Contract\Query\SearchSuggestionResponseProviderInterface;
use App\Searching\Controller\Api\SearchApiController;
use App\Searching\Controller\Api\SearchResponseApiController;
use App\Searching\Controller\Api\SearchSuggestionApiController;
use App\Searching\Service\SearchResponseSerializer;
use App\Searching\Service\Serialization\SearchResultSerializer;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class SearchUntrustedActorHeaderTest extends TestCase
{
    public function testPublicSearchEndpointsRejectSpoofedActorHeadersBeforeCallingProviders(): void
    {
        $resolver = $this->createMock(SearchExecutionContextResolverInterface::class);
        $resolver->expects(self::never())->method('resolve');
        $executor = $this->createMock(SearchQueryExecutorInterface::class);
        $executor->expects(self::never())->method('execute');
        $suggestions = $this->createMock(SearchSuggestionProviderInterface::class);
        $suggestions->expects(self::never())->method('suggestByQuery');
        $responses = $this->createMock(SearchResponseProviderInterface::class);
        $responses->expects(self::never())->method('search');
        $responseSuggestions = $this->createMock(SearchSuggestionResponseProviderInterface::class);
        $responseSuggestions->expects(self::never())->method('suggest');

        $search = new SearchApiController($executor, new SearchResultSerializer(), $resolver);
        $suggest = new SearchSuggestionApiController($suggestions, new SearchResultSerializer(), $resolver);
        $response = new SearchResponseApiController($responses, $responseSuggestions, new SearchResponseSerializer(), $resolver);

        foreach (['X-Actor-Id', 'X-User-Id'] as $header) {
            $request = new Request(['q' => 'needle']);
            $request->headers->set($header, 'synthetic-actor');

            foreach ([
                $search($request),
                $suggest($request),
                $response->search($request),
                $response->suggest($request),
            ] as $httpResponse) {
                $payload = json_decode((string) $httpResponse->getContent(), true);
                self::assertSame(400, $httpResponse->getStatusCode());
                self::assertIsArray($payload);
                self::assertSame('untrusted_search_identity', $payload['error']);
            }
        }
    }
}
