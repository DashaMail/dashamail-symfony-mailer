<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\DashaMailClient;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\ConnectionException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use PHPUnit\Framework\TestCase;

final class ClientTest extends TestCase
{
    public function test_request_authentication_query_and_envelope_decoding(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return self::json([
                'response' => [
                    'msg' => ['err_code' => 0],
                    'data' => [['id' => '001', 'custom' => 'v']],
                ],
                'meta' => ['has_more' => true],
            ]);
        });
        $client = new DashaMailClient('secret-key', $http);

        $response = $client->getLists(['limit' => 1, 'offset' => 0]);

        $this->assertCount(1, $requests);
        $this->assertSame('GET', $requests[0][0]);
        $this->assertSame('https://api.dashamail.com/v2/lists?limit=1&offset=0', $requests[0][1]);
        $this->assertContains('Authorization: Bearer secret-key', $requests[0][2]['headers']);
        $this->assertContains('Accept: application/json', $requests[0][2]['headers']);
        $this->assertContains('User-Agent: dashamail-symfony-mailer/1.0.0', $requests[0][2]['headers']);
        $options = $requests[0][2];
        unset($options['normalized_headers']);
        $this->assertSame(
            [],
            array_diff_key($options, HttpClientInterface::OPTIONS_DEFAULTS),
            'Every request option must be supported by every Symfony HttpClient implementation.',
        );
        $httpClientVersion = \Composer\InstalledVersions::getVersion('symfony/http-client');
        $this->assertSame(
            null !== $httpClientVersion && version_compare($httpClientVersion, '8.1.0.0', '>='),
            array_key_exists('max_connect_duration', $options),
            'The connect-duration option must only be sent to an HttpClient that supports it.',
        );
        $this->assertTrue($response->meta['has_more']);
        $this->assertSame('v', $response->data[0]['custom']);
    }

    public function test_transactional_message_is_sent_as_json_with_encoded_structured_fields(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return self::json(['response' => ['data' => ['transaction_id' => 'order-42']]], 201);
        });
        $client = new DashaMailClient('secret-key', $http);

        $response = $client->send([
            'to' => 'reader@example.org',
            'from_email' => 'sender@example.org',
            'subject' => 'Order',
            'message' => '<p>Paid</p>',
            'message_id' => 'order-42',
            'headers' => ['Reply-To' => 'support@example.org'],
        ]);

        $this->assertSame('order-42', $response->transactionId());
        $this->assertSame('POST', $requests[0][0]);
        $this->assertSame('https://api.dashamail.com/v2/transactional/messages', $requests[0][1]);
        $this->assertContains('Content-Type: application/json', $requests[0][2]['headers']);
        $body = json_decode($requests[0][2]['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('{"Reply-To":"support@example.org"}', $body['headers']);
        $this->assertSame('order-42', $body['message_id']);
    }

    public function test_api_errors_are_decoded_from_http_and_message_status(): void
    {
        $http = new MockHttpClient([
            self::json(['response' => ['msg' => ['err_code' => '62', 'text' => 'forbidden'], 'data' => null]]),
            new MockResponse(
                '{"error":{"code":62,"message":"denied","details":{"required_scope":"sites.read"}}}',
                ['http_code' => 403, 'response_headers' => ['Content-Type: application/json']],
            ),
        ]);
        $client = new DashaMailClient('offline', $http);

        try {
            $client->getBalance();
            $this->fail('The 200-with-error response was accepted.');
        } catch (ApiException $error) {
            $this->assertSame(200, $error->status);
            $this->assertSame(62, $error->apiCode);
        }

        try {
            $client->sitesList();
            $this->fail('The 403 response was accepted.');
        } catch (ApiException $error) {
            $this->assertSame(403, $error->status);
            $this->assertSame('sites.read', $error->requiredScope);
            $this->assertStringNotContainsString('denied', $error->getMessage());
        }
    }

    public function test_get_requests_retry_but_writes_are_never_replayed(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            if (1 === $calls) {
                return new MockResponse(
                    '{"error":{"code":32,"message":"busy"}}',
                    [
                        'http_code' => 503,
                        'response_headers' => ['Content-Type: application/json', 'Retry-After: 0'],
                    ],
                );
            }

            return self::json(['response' => ['data' => ['balance' => 1]]]);
        });
        $client = new DashaMailClient('offline', $http, readRetries: 1);
        $this->assertSame(['balance' => 1], $client->getBalance()->data);
        $this->assertSame(2, $calls);

        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse(
                '{"error":{"code":32,"message":"busy"}}',
                [
                    'http_code' => 503,
                    'response_headers' => ['Content-Type: application/json'],
                ],
            );
        });
        $client = new DashaMailClient('offline', $http, readRetries: 3);

        try {
            $client->send(self::validMessage());
            $this->fail('A failed message send was replayed.');
        } catch (ApiException $error) {
            $this->assertSame(503, $error->status);
            $this->assertSame(1, $calls);
        }
    }

    public function test_retry_after_above_five_seconds_is_not_waited_out(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse(
                '{"error":{"code":32,"message":"busy"}}',
                [
                    'http_code' => 503,
                    'response_headers' => ['Content-Type: application/json', 'Retry-After: 6'],
                ],
            );
        });
        $client = new DashaMailClient('offline', $http, readRetries: 3);

        $this->expectException(ApiException::class);
        try {
            $client->getBalance();
        } finally {
            $this->assertSame(1, $calls);
        }
    }

    public function test_connection_failure_is_wrapped_without_leaking_transport_details(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): never {
            ++$calls;
            throw new TransportException('sensitive transport error');
        });
        $client = new DashaMailClient('offline', $http, readRetries: 3);

        try {
            $client->send(self::validMessage());
            $this->fail('The connection failure was lost.');
        } catch (ConnectionException $error) {
            $this->assertSame(1, $calls);
            $this->assertStringNotContainsString('sensitive', $error->getMessage());
        }
    }

    public function test_get_connection_failure_is_retried(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;
            if (1 === $calls) {
                throw new TransportException('temporary');
            }

            return self::json(['response' => ['data' => ['ok' => true]]]);
        });
        $client = new DashaMailClient('offline', $http, readRetries: 1);

        $this->assertTrue($client->getBalance()->data['ok']);
        $this->assertSame(2, $calls);
    }

    public function test_redirects_are_not_followed(): void
    {
        $calls = 0;
        $http = new MockHttpClient(function () use (&$calls): MockResponse {
            ++$calls;

            return new MockResponse('', [
                'http_code' => 307,
                'response_headers' => ['Location: https://example.org/redir'],
            ]);
        });
        $client = new DashaMailClient('offline', $http);

        try {
            $client->getBalance();
            $this->fail('The redirect was followed.');
        } catch (ApiException $error) {
            $this->assertSame(307, $error->status);
            $this->assertSame(1, $calls);
        }
    }

    public function test_unknown_receipt_does_not_look_accepted(): void
    {
        $http = new MockHttpClient(self::json(['response' => ['data' => []]], 201));

        $this->expectException(InvalidResponse::class);
        (new DashaMailClient('offline', $http))->send(self::validMessage());
    }

    public function test_empty_and_acknowledged_deletes(): void
    {
        $http = new MockHttpClient([
            new MockResponse('', ['http_code' => 204]),
            self::json(['response' => ['data' => ['deleted_members' => 'empty']]]),
        ]);
        $client = new DashaMailClient('offline', $http);
        $this->assertSame(204, $client->deleteList(42)->status);
        $this->assertSame(200, $client->deleteList(43)->status);
    }

    public function test_binary_upload_uses_multipart_and_returns_image_bytes(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse('bytes', [
                'http_code' => 200,
                'response_headers' => ['Content-Type: Image/PNG; charset=binary'],
            ]);
        });
        $client = new DashaMailClient('offline', $http);

        $response = $client->optimizeFile('abc', 'demo.png', ['response' => 'binary', 'resize' => 0]);

        $this->assertSame('bytes', $response->data);
        $this->assertSame('image/png', $response->contentType);
        $this->assertStringContainsString('response=binary', $requests[0][1]);
        $this->assertStringContainsString('multipart/form-data; boundary=', implode("\n", $requests[0][2]['headers']));
        $this->assertStringContainsString('name="file"', $requests[0][2]['body']);
        $this->assertStringContainsString('name="resize"', $requests[0][2]['body']);
    }

    public function test_csv_export_uses_text_accept_and_returns_raw_csv(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return new MockResponse("id,email\n1,reader@example.org\n", [
                'http_code' => 200,
                'response_headers' => ['Content-Type: text/csv; charset=utf-8'],
            ]);
        });
        $client = new DashaMailClient('offline', $http);

        $response = $client->siteLeads(42, ['format' => 'csv']);

        $this->assertSame("id,email\n1,reader@example.org\n", $response->data);
        $this->assertSame('text/csv', $response->contentType);
        $this->assertStringContainsString('format=csv', $requests[0][1]);
        $this->assertContains('Accept: text/csv', $requests[0][2]['headers']);
    }

    public function test_subscriber_import_uses_the_documented_multipart_field(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];

            return self::json(['response' => ['data' => ['task_id' => 77]]], 202);
        });
        $client = new DashaMailClient('offline', $http);

        $response = $client->importMembersFile(
            5,
            "email,name\nreader@example.org,Reader\n",
            'subscribers.csv',
            ['email' => 0, 'type' => 'csv', 'merge_1' => 1],
        );

        $this->assertSame(['task_id' => 77], $response->data);
        $this->assertSame('POST', $requests[0][0]);
        $this->assertSame('https://api.dashamail.com/v2/lists/5/members/import', $requests[0][1]);
        $this->assertStringContainsString('multipart/form-data; boundary=', implode("\n", $requests[0][2]['headers']));
        $this->assertStringContainsString('name="import-file"; filename="subscribers.csv"', $requests[0][2]['body']);
        $this->assertStringContainsString('name="email"', $requests[0][2]['body']);
        $this->assertStringContainsString('name="type"', $requests[0][2]['body']);
        $this->assertStringContainsString('name="merge_1"', $requests[0][2]['body']);
    }

    public function test_batch_preserves_indices_and_partial_failures(): void
    {
        $responses = [
            self::json(['response' => ['data' => ['transaction_id' => 'one']]], 201),
            self::json(['error' => ['code' => 35, 'message' => 'bad']], 422),
            self::json(['response' => ['data' => ['transaction_id' => 'three']]], 201),
        ];
        $http = new MockHttpClient($responses);
        $client = new DashaMailClient('offline', $http);
        $out = $client->sendBatch(['a' => self::validMessage(), 'b' => self::validMessage(), 'c' => self::validMessage()]);

        $this->assertSame('one', $out['a']->transactionId());
        $this->assertInstanceOf(ApiException::class, $out['b']);
        $this->assertSame('three', $out['c']->transactionId());
    }

    public function test_template_loads_escapes_variables_and_sends(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = [$method, $url, $options];
            if (str_ends_with($url, '/templates/72')) {
                return self::json(['response' => ['data' => [['id' => 72, 'html' => '<p>{{name}}</p>']]]]);
            }

            return self::json(['response' => ['data' => ['transaction_id' => 'tx']]], 201);
        });
        $client = new DashaMailClient('offline', $http);
        $client->sendWithTemplate(
            72,
            ['name' => '<img>'],
            ['to' => 'reader@example.org', 'from_email' => 'sender@example.org'],
        );

        $body = json_decode($requests[1][2]['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('<p>&lt;img&gt;</p>', $body['message']);
        $this->assertStringEndsWith('/transactional/messages', $requests[1][1]);
    }

    public function test_template_substitution_does_not_touch_attributes_comments_or_script_contexts(): void
    {
        $template = '<p title="{{name}}" data-x={{name}}>{{name}}</p>'
            .'<script>const x="{{name}}";</script>'
            .'<style>.x{content:"{{name}}"}</style>'
            .'<!-- {{name}} -->';
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests, $template): MockResponse {
            $requests[] = [$method, $url, $options];
            if (str_ends_with($url, '/templates/72')) {
                return self::json(['response' => ['data' => [['id' => 72, 'html' => $template]]]]);
            }

            return self::json(['response' => ['data' => ['transaction_id' => 'tx']]], 201);
        });
        $client = new DashaMailClient('offline', $http);
        $client->sendWithTemplate(
            72,
            ['name' => 'x onmouseover=alert(1)'],
            ['to' => 'reader@example.org', 'from_email' => 'sender@example.org'],
        );

        $body = json_decode($requests[1][2]['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(
            '<p title="{{name}}" data-x={{name}}>x onmouseover=alert(1)</p>'
            .'<script>const x="{{name}}";</script>'
            .'<style>.x{content:"{{name}}"}</style>'
            .'<!-- {{name}} -->',
            $body['message'],
        );
    }

    public function test_debug_output_redacts_the_key_and_serialization_is_refused(): void
    {
        $client = new DashaMailClient('sensitive-placeholder', new MockHttpClient());
        ob_start();
        var_dump($client);
        $dump = (string) ob_get_clean();
        $this->assertStringNotContainsString('sensitive-placeholder', $dump);
        $this->assertStringContainsString('[redacted]', $dump);
        $this->assertStringNotContainsString(
            'sensitive-placeholder',
            var_export($client, true),
            'var_export must not expose the API key.',
        );

        $this->expectException(\LogicException::class);
        serialize($client);
    }

    public function test_with_key_returns_an_independent_authenticated_client(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests): MockResponse {
            $requests[] = $options;

            return self::json(['response' => ['data' => []]]);
        });
        $client = (new DashaMailClient('first', $http))->withKey('second');
        $client->getBalance();

        $this->assertContains('Authorization: Bearer second', $requests[0]['headers']);
    }

    public function test_invalid_credentials_and_base_uris_are_rejected_before_io(): void
    {
        foreach (['', 'has a space', "line\nbreak"] as $key) {
            try {
                new DashaMailClient($key, new MockHttpClient());
                $this->fail('Invalid API key accepted.');
            } catch (\InvalidArgumentException) {
            }
        }

        foreach ([
            'http://api.dashamail.com/v2',
            'https://user:pass@api.dashamail.com/v2',
            'https://api.dashamail.com/v2?x=1',
            'not-a-url',
        ] as $uri) {
            try {
                new DashaMailClient('offline', new MockHttpClient(), $uri);
                $this->fail('Invalid base URI accepted.');
            } catch (\InvalidArgumentException) {
            }
        }

        $loopback = new DashaMailClient('offline', new MockHttpClient(), 'http://127.0.0.1:8080/v2/');
        $this->assertSame('http://127.0.0.1:8080/v2', $loopback->getBaseUri());
    }

    /**
     * @return array<string, mixed>
     */
    private static function validMessage(): array
    {
        return [
            'to' => 'recipient@example.org',
            'from_email' => 'sender@example.org',
            'message' => 'HTML',
        ];
    }

    /**
     * @param array<string, mixed> $messageData
     */
    private static function json(array $messageData, int $status = 200): MockResponse
    {
        return new MockResponse(
            json_encode($messageData, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            [
                'http_code' => $status,
                'response_headers' => ['Content-Type: application/json'],
            ],
        );
    }
}
