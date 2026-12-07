<?php

declare(strict_types=1);

namespace Tests\Insightly;

use App\Insightly\Exceptions\AuthenticationFailed;
use App\Insightly\Exceptions\BadRequest;
use App\Insightly\Exceptions\DeleteFailed;
use App\Insightly\Exceptions\RecordLimitReached;
use App\Insightly\Exceptions\RecordNotFound;
use App\Insightly\Exceptions\UnexpectedResponse;
use App\Insightly\HttpInsightlyClient;
use App\Insightly\Pipelines;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

final class HttpInsightlyClientResponseTest extends TestCase
{
    public function test_it_returns_a_successful_response(): void
    {
        $response = new Response(200, [], '{"PROJECT_ID":1}');

        $this->assertSame($response, $this->givenAClientResponding($response)->sendRequest(new Request('GET', 'Projects/1')));
    }

    /**
     * @param class-string<\Throwable> $expectedException
     */
    #[DataProvider('errorResponses')]
    public function test_it_throws_with_the_status_code_and_response_body(int $statusCode, string $expectedException): void
    {
        $client = $this->givenAClientResponding(new Response($statusCode, [], '{"Message":"Invalid picklist value"}'));

        $this->expectException($expectedException);
        $this->expectExceptionCode($statusCode);
        $this->expectExceptionMessageMatches('/^Insightly responded with ' . $statusCode . ' .*: {"Message":"Invalid picklist value"}$/');

        $client->sendRequest(new Request('PUT', 'Projects'));
    }

    public static function errorResponses(): array
    {
        return [
            'bad request' => [400, BadRequest::class],
            'authentication failed' => [401, AuthenticationFailed::class],
            'record limit reached' => [402, RecordLimitReached::class],
            'record not found' => [404, RecordNotFound::class],
            'delete failed' => [417, DeleteFailed::class],
            'too many requests' => [429, UnexpectedResponse::class],
            'server error' => [500, UnexpectedResponse::class],
        ];
    }

    private function givenAClientResponding(Response $response): HttpInsightlyClient
    {
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->method('sendRequest')->willReturn($response);

        return new HttpInsightlyClient($httpClient, 'api-key', new Pipelines([]));
    }
}
