<?php

declare(strict_types=1);

namespace App\Insightly;

use App\Insightly\Exceptions\AuthenticationFailed;
use App\Insightly\Exceptions\BadRequest;
use App\Insightly\Exceptions\DeleteFailed;
use App\Insightly\Exceptions\RecordLimitReached;
use App\Insightly\Exceptions\RecordNotFound;
use App\Insightly\Exceptions\UnexpectedResponse;
use App\Insightly\Resources\ContactResource;
use App\Insightly\Resources\InsightlyContactResource;
use App\Insightly\Resources\InsightlyOpportunityResource;
use App\Insightly\Resources\InsightlyOrganizationResource;
use App\Insightly\Resources\InsightlyProjectResource;
use App\Insightly\Resources\OpportunityResource;
use App\Insightly\Resources\OrganizationResource;
use App\Insightly\Resources\ProjectResource;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class HttpInsightlyClient implements InsightlyClient
{
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly string $apiKey,
        public readonly Pipelines $pipelines
    ) {
    }

    public function contacts(): ContactResource
    {
        return new InsightlyContactResource($this);
    }

    public function opportunities(): OpportunityResource
    {
        return new InsightlyOpportunityResource($this);
    }

    public function projects(): ProjectResource
    {
        return new InsightlyProjectResource($this);
    }

    public function organizations(): OrganizationResource
    {
        return new InsightlyOrganizationResource($this);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $requestWithHeaders = $request
            ->withAddedHeader(
                'Authorization',
                'Basic ' . base64_encode($this->apiKey . ':')
            )
            ->withAddedHeader(
                'Content-Type',
                'application/json'
            );

        $response = $this->httpClient->sendRequest($requestWithHeaders);
        $this->validateResponse($response);

        return $response;
    }

    public function getPipelines(): Pipelines
    {
        return $this->pipelines;
    }

    private function validateResponse(ResponseInterface $response): void
    {
        $statusCode = $response->getStatusCode();
        if ($statusCode < 300) {
            return;
        }

        $message = sprintf(
            'Insightly responded with %d %s: %s',
            $statusCode,
            $response->getReasonPhrase(),
            mb_strimwidth((string) $response->getBody(), 0, 1000, '…')
        );

        throw match ($statusCode) {
            400 => new BadRequest($message, $statusCode),
            401 => new AuthenticationFailed($message, $statusCode),
            402 => new RecordLimitReached($message, $statusCode),
            404 => new RecordNotFound($message, $statusCode),
            417 => new DeleteFailed($message, $statusCode),
            default => new UnexpectedResponse($message, $statusCode),
        };
    }
}
