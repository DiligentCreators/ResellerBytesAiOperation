<?php

namespace App\Billing\Kelviq;

use App\Services\Billing\BillingSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class KelviqClient
{
    /**
     * Create a Kelviq customer. Duplicate customerId is treated as success
     * (409 / already-exists body). When possible we look up the existing
     * customer via GET /customers/{customerId}/; if lookup is unsupported we
     * still continue with the requested customerId.
     *
     * Assumption (TODO resolved defensively): Kelviq may reject duplicate
     * POSTs with 409 or a 4xx whose body mentions already exists / duplicate.
     * Confirm with Kelviq when convenient; behaviour stays fail-open only for
     * that duplicate class, not for auth/server errors.
     *
     * @param  array{customerId: string, name?: string, email?: string}  $payload
     * @return array<string, mixed>
     */
    public function createCustomer(array $payload): array
    {
        $customerId = (string) ($payload['customerId'] ?? '');
        if ($customerId === '') {
            throw new RuntimeException('billing_kelviq_customer_id_missing');
        }

        try {
            return $this->request('POST', '/customers/', $payload, retry: false);
        } catch (RuntimeException $exception) {
            if (! $this->isDuplicateCustomerException($exception)) {
                throw $exception;
            }
        }

        try {
            $existing = $this->getCustomer($customerId);
            if ($existing !== []) {
                return $existing;
            }
        } catch (Throwable) {
            // Assumption: GET /customers/{id}/ may 404 or be undocumented.
            // Duplicate create is still safe to treat as "customer exists".
        }

        return [
            'customerId' => $customerId,
            'already_exists' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getCustomer(string $customerId): array
    {
        $encoded = rawurlencode($customerId);

        return $this->request('GET', '/customers/'.$encoded.'/', null, retry: true);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{checkoutUrl: string, checkoutSessionId: string}
     */
    public function createCheckout(array $payload): array
    {
        $response = $this->request('POST', '/checkout/', $payload, retry: false);
        $checkoutUrl = $response['checkoutUrl'] ?? null;
        $checkoutSessionId = $response['checkoutSessionId'] ?? null;

        if (! is_string($checkoutUrl) || $checkoutUrl === ''
            || ! is_string($checkoutSessionId) || $checkoutSessionId === '') {
            throw new RuntimeException('billing_kelviq_checkout_response_invalid');
        }

        return [
            'checkoutUrl' => $checkoutUrl,
            'checkoutSessionId' => $checkoutSessionId,
        ];
    }

    /**
     * Harmless documented read used by billing:kelviq:check and the settings test button.
     *
     * @return array<string, mixed>
     */
    public function listWebhookLogs(?int $pageSize = null): array
    {
        $query = $pageSize !== null ? ['page_size' => max(1, $pageSize)] : null;

        return $this->request('GET', '/webhook/logs/', $query, retry: true, asQuery: true);
    }

    public function baseUrl(): string
    {
        return app(BillingSettings::class)->kelviqBaseUrl();
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $payload, bool $retry, bool $asQuery = false): array
    {
        $apiKey = app(BillingSettings::class)->kelviqApiKey();
        if ($apiKey === '') {
            throw new RuntimeException('billing_kelviq_api_key_missing');
        }

        $pending = $this->http($apiKey, throwOnError: $retry);
        if ($retry) {
            $pending = $pending->retry([100, 500, 1000], 0, function (Throwable $exception): bool {
                return $exception instanceof ConnectionException
                    || ($exception instanceof RequestException
                        && ($exception->response->serverError() || $exception->response->status() === 429));
            });
        }

        try {
            $response = match (strtoupper($method)) {
                'GET' => $asQuery
                    ? $pending->get($path, $payload ?? [])
                    : $pending->get($path),
                'POST' => $pending->post($path, $payload ?? []),
                default => throw new RuntimeException('billing_kelviq_method_unsupported'),
            };
        } catch (RequestException $exception) {
            throw new RuntimeException(
                'billing_kelviq_http_'.$exception->response->status(),
                previous: $exception,
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'billing_kelviq_http_'.$response->status(),
                previous: $this->duplicateHintException($response),
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            return [];
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function http(string $apiKey, bool $throwOnError): PendingRequest
    {
        $timeout = max(1, (int) config('billing.kelviq.timeout', 15));
        $connectTimeout = max(1, (int) config('billing.kelviq.connect_timeout', 5));

        $pending = Http::baseUrl(rtrim($this->baseUrl(), '/'))
            ->withToken($apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout($connectTimeout)
            ->timeout($timeout);

        return $throwOnError ? $pending->throw() : $pending;
    }

    private function isDuplicateCustomerException(RuntimeException $exception): bool
    {
        if ($exception->getMessage() === 'billing_kelviq_http_409') {
            return true;
        }

        $previous = $exception->getPrevious();
        if ($previous instanceof RuntimeException && $previous->getMessage() === 'billing_kelviq_duplicate_customer') {
            return true;
        }

        if ($previous instanceof RequestException) {
            return $this->responseSuggestsDuplicate($previous->response);
        }

        return false;
    }

    private function duplicateHintException(Response $response): ?RuntimeException
    {
        if ($this->responseSuggestsDuplicate($response)) {
            return new RuntimeException('billing_kelviq_duplicate_customer');
        }

        return null;
    }

    private function responseSuggestsDuplicate(Response $response): bool
    {
        $status = $response->status();
        if ($status === 409) {
            return true;
        }

        if (! in_array($status, [400, 422], true)) {
            return false;
        }

        $body = strtolower($response->body());

        return str_contains($body, 'already exists')
            || str_contains($body, 'already_exists')
            || str_contains($body, 'duplicate')
            || str_contains($body, 'customerid');
    }
}
