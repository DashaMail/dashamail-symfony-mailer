<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Installed as framework.http_client.mock_response_factory by TestKernel.
 *
 * @internal
 */
final class TestHttpClientFactory
{
    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    public static array $requests = [];

    /** @var list<MockResponse|\Throwable> */
    public static array $queue = [];

    /**
     * @param array<string, mixed> $options
     */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        self::$requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
        $response = array_shift(self::$queue);
        if ($response instanceof \Throwable) {
            throw $response;
        }
        if (null !== $response) {
            return $response;
        }

        return new MockResponse(
            '{"response":{"msg":{"err_code":0},"data":{"transaction_id":"bundle-tx"}}}',
            [
                'http_code' => 201,
                'response_headers' => ['Content-Type: application/json'],
            ],
        );
    }

    public static function reset(): void
    {
        self::$requests = [];
        self::$queue = [];
    }
}
