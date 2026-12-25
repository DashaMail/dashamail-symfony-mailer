<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Api\Decoder;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DecoderTest extends TestCase
{
    /**
     * @param array<string, list<string>> $headers
     */
    private static function json(mixed $value, int $status = 200, array $headers = []): \DashaMail\SymfonyMailer\Api\Response
    {
        return Decoder::decode(
            $status,
            json_encode($value, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            $headers + ['content-type' => ['application/json']],
            false,
            false,
        );
    }

    public function test_success_envelope_keeps_data_meta_and_raw(): void
    {
        $response = self::json([
            'response' => ['msg' => ['err_code' => 0], 'data' => [['id' => '001']]],
            'meta' => ['has_more' => true],
        ]);

        $this->assertSame([['id' => '001']], $response->data);
        $this->assertTrue($response->meta['has_more']);
        $this->assertArrayHasKey('response', $response->raw);
        $this->assertSame('application/json', $response->contentType);
    }

    public function test_message_level_error_can_be_present_in_http_200(): void
    {
        try {
            self::json(['response' => ['msg' => ['err_code' => '62', 'text' => 'forbidden'], 'data' => null]]);
            $this->fail('The API error was lost.');
        } catch (ApiException $error) {
            $this->assertSame(200, $error->status);
            $this->assertSame(62, $error->apiCode);
            $this->assertSame('forbidden', $error->getApiMessage());
        }
    }

    public function test_error_details_retry_after_and_required_scope_are_typed(): void
    {
        try {
            Decoder::decode(
                403,
                (string) json_encode([
                    'error' => [
                        'code' => 62,
                        'message' => 'Insufficient scope',
                        'details' => ['required_scope' => 'sites.read'],
                    ],
                ]),
                ['Content-Type' => ['application/json'], 'Retry-After' => ['12']],
                false,
                false,
            );
            $this->fail('The API error was lost.');
        } catch (ApiException $error) {
            $this->assertSame(403, $error->status);
            $this->assertSame(62, $error->apiCode);
            $this->assertSame('sites.read', $error->requiredScope);
            $this->assertSame(12, $error->retryAfter);
            $this->assertFalse($error->isRetryable());
            $this->assertStringNotContainsString('Insufficient', $error->getMessage());
        }
    }

    public function test_non_json_error_has_status_and_zero_code(): void
    {
        try {
            Decoder::decode(
                503,
                '<html>gateway error</html>',
                ['Content-Type' => ['text/html'], 'Retry-After' => ['0']],
                false,
                false,
            );
            $this->fail('The HTTP error was lost.');
        } catch (ApiException $error) {
            $this->assertSame(503, $error->status);
            $this->assertSame(0, $error->apiCode);
            $this->assertSame(0, $error->retryAfter);
        }
    }

    public function test_request_timeout_and_server_errors_are_marked_retryable(): void
    {
        $this->assertTrue((new ApiException(408, 0))->isRetryable());
        $this->assertTrue((new ApiException(429, 0))->isRetryable());
        $this->assertTrue((new ApiException(503, 0))->isRetryable());
        $this->assertFalse((new ApiException(422, 0))->isRetryable());
    }

    #[DataProvider('malformedSuccess')]
    public function test_malformed_success_does_not_look_like_data(string $body): void
    {
        $this->expectException(InvalidResponse::class);
        Decoder::decode(200, $body, ['content-type' => ['application/json']], false, false);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedSuccess(): iterable
    {
        yield 'html' => ['<html></html>'];
        yield 'null' => ['null'];
        yield 'empty object' => ['{}'];
        yield 'list' => ['[]'];
        yield 'response without data' => ['{"response":{"msg":{"err_code":0}}}'];
    }

    public function test_a_success_status_with_an_error_marker_is_an_api_error(): void
    {
        $this->expectException(ApiException::class);
        Decoder::decode(
            200,
            '{"response":{"data":[]},"error":{"code":1}}',
            ['content-type' => ['application/json']],
            false,
            false,
        );
    }

    public function test_204_is_empty_only_when_documented(): void
    {
        $response = Decoder::decode(204, '', [], true, false);
        $this->assertNull($response->data);
        $this->assertSame(204, $response->status);

        $this->expectException(InvalidResponse::class);
        Decoder::decode(204, '', [], false, false);
    }

    public function test_delete_acknowledgements_are_checked(): void
    {
        $response = self::json(['response' => ['data' => ['deleted_members' => 'empty']]]);
        $this->assertSame(200, Decoder::decode(200, json_encode($response->raw), [], true, false)->status);

        $this->expectException(InvalidResponse::class);
        Decoder::decode(200, '{"response":{"data":{"deleted":false}}}', [], true, false);
    }

    public function test_binary_image_response_is_returned_verbatim(): void
    {
        $response = Decoder::decode(
            200,
            "\x89PNG\r\n",
            ['content-type' => ['Image/PNG; charset=binary']],
            false,
            true,
        );

        $this->assertSame("\x89PNG\r\n", $response->data);
        $this->assertSame('image/png', $response->contentType);
    }

    public function test_csv_export_from_site_endpoints_is_returned_verbatim(): void
    {
        $response = Decoder::decode(
            200,
            "id,email\n1,reader@example.org\n",
            ['content-type' => ['text/csv; charset=utf-8']],
            false,
            false,
        );

        $this->assertSame("id,email\n1,reader@example.org\n", $response->data);
        $this->assertSame('text/csv', $response->contentType);
        $this->assertSame(200, $response->status);
    }

    public function test_empty_or_non_image_binary_response_is_rejected(): void
    {
        try {
            Decoder::decode(200, '', ['content-type' => ['image/png']], false, true);
            $this->fail('An empty image response was accepted.');
        } catch (InvalidResponse) {
        }

        $this->expectException(InvalidResponse::class);
        Decoder::decode(200, '{"response":{"data":[]}}', ['content-type' => ['application/json']], false, true);
    }

    public function test_binary_errors_are_not_masked_by_binary_mode(): void
    {
        $this->expectException(ApiException::class);
        Decoder::decode(422, '{"error":{"code":5}}', ['content-type' => ['application/json']], false, true);
    }
}
