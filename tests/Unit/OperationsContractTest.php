<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Api\Routes;
use DashaMail\SymfonyMailer\DashaMailClient;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class OperationsContractTest extends TestCase
{
    public function test_route_table_covers_every_pinned_openapi_operation(): void
    {
        $contract = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/spec/operations.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );

        $this->assertSame(177, count($contract['operations']));
        $this->assertCount(177, Routes::ALL);

        foreach ($contract['operations'] as $operation) {
            $this->assertArrayHasKey($operation['id'], Routes::ALL);
            $route = Routes::ALL[$operation['id']];
            foreach (['verb', 'path', 'status', 'query', 'body', 'required', 'flags'] as $field) {
                $this->assertSame($operation[$field], $route[$field], "{$operation['id']}: {$field}");
            }
        }
    }

    public function test_every_documented_operation_has_a_public_generated_method(): void
    {
        $contract = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/spec/operations.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );
        $methods = [];
        foreach ((new \ReflectionClass(DashaMailClient::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            $methods[strtolower($method->getName())] = true;
        }

        foreach ($contract['operations'] as $operation) {
            $method = lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $operation['id']))));
            $this->assertArrayHasKey(strtolower($method), $methods, $operation['id']);
            $reflection = new \ReflectionMethod(DashaMailClient::class, $method);
            $expected = count($operation['ids']) + (($operation['query'] || $operation['body']) ? 1 : 0);
            $this->assertSame($expected, $reflection->getNumberOfParameters(), $operation['id']);
        }
    }

    public function test_every_operation_can_be_invoked_against_a_loopback_http_mock(): void
    {
        $contract = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/spec/operations.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );
        $checked = 0;

        foreach ($contract['operations'] as $operation) {
            $ids = [];
            foreach ($operation['ids'] as $id) {
                $ids[$id] = 1;
            }
            $params = [];
            foreach ($operation['required'] as $required) {
                if (! \in_array($required, $operation['ids'], true)) {
                    $params[$required] = self::requiredValue($required, $operation['flags']);
                }
            }

            $requests = [];
            $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $operation): MockResponse {
                $requests[] = [$method, $url, $options];
                if (204 === $operation['status']) {
                    return new MockResponse('', ['http_code' => 204]);
                }
                $data = 'send-message' === $operation['id'] ? ['transaction_id' => 'contract-tx'] : [];

                return new MockResponse(
                    json_encode([
                        'response' => [
                            'msg' => ['err_code' => 0, 'text' => 'OK'],
                            'data' => $data,
                        ],
                    ], \JSON_THROW_ON_ERROR),
                    [
                        'http_code' => $operation['status'],
                        'response_headers' => ['Content-Type: application/json'],
                    ],
                );
            });
            $client = new DashaMailClient('contract-key', $http);

            $args = array_values($ids);
            if ($operation['query'] || $operation['body']) {
                $args[] = $params;
            }
            $method = lcfirst(str_replace(' ', '', ucwords(str_replace(['-', '_'], ' ', $operation['id']))));

            $response = $client->{$method}(...$args);

            $this->assertSame($operation['status'], $response->status, $operation['id']);
            $this->assertCount(1, $requests, $operation['id']);
            $this->assertSame($operation['verb'], $requests[0][0], $operation['id']);
            $expectedPath = preg_replace('/\{(\w+)\}/', '1', $operation['path']);
            $actualPath = (string) parse_url($requests[0][1], \PHP_URL_PATH);
            $this->assertStringEndsWith($expectedPath, $actualPath, $operation['id']);
            $this->assertContains('Authorization: Bearer contract-key', $requests[0][2]['headers'], $operation['id']);
            ++$checked;
        }

        $this->assertSame(177, $checked);
    }

    /**
     * @param list<string> $flags
     */
    private static function requiredValue(string $field, array $flags): mixed
    {
        if (\in_array($field, $flags, true)) {
            return 1;
        }

        return match ($field) {
            'email', 'to' => 'reader@example.org',
            'from_email' => 'sender@example.org',
            'url' => 'https://example.org/',
            'subject' => 'Contract check',
            'name', 'from_name' => 'Contract check',
            'domain' => 'example.org',
            'type' => 'text',
            'event' => 'open',
            'delivery_time' => 1893456000,
            'message' => '<p>Contract check</p>',
            'html', 'template' => '<p>Contract check</p>',
            'body', 'body_text' => 'Contract check',
            'batch' => [['email' => 'reader@example.org']],
            'actions' => [['type' => 'forward', 'email' => 'reader@example.org']],
            'periods' => [['start' => '2026-01-01', 'end' => '2026-01-02']],
            'esegment' => '{}',
            'order' => [1, 2],
            'code' => '123456',
            default => '1',
        };
    }
}
