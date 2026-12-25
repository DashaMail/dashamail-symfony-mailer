<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Api\Request;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    #[DataProvider('badRequests')]
    public function test_invalid_parameters_are_rejected(string $operation, array $ids, array $params): void
    {
        $this->expectException(InvalidArgumentException::class);
        Request::make($operation, $ids, $params);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function badRequests(): iterable
    {
        yield 'unknown operation' => ['not-an-operation', [], []];
        yield 'missing required field' => ['create-list', [], []];
        yield 'empty required array' => ['add-members-batch', ['list_id' => 1], ['batch' => []]];
        yield 'dot path parameter' => ['get-list', ['list_id' => '..'], []];
        yield 'empty path parameter' => ['get-list', ['list_id' => ''], []];
        yield 'unknown field' => ['get-lists', [], ['unused' => 1]];
        yield 'credential override' => ['get-lists', [], ['api_key' => 'fake']];
        yield 'authorization override' => ['get-lists', [], ['Authorization' => 'Bearer fake']];
        yield 'merge zero padding' => ['add-member', ['list_id' => 1], ['email' => 'one@example.org', 'merge_01' => 'bad']];
        yield 'presence flag zero' => ['get-lists', [], ['merge_json' => 0]];
        yield 'merge_0 is a presence flag' => ['add-member', ['list_id' => 1], ['email' => 'one@example.org', 'merge_0' => 0]];
        yield 'unexpected path parameter' => ['get-lists', ['list_id' => 1], []];
        yield 'mismatched transaction id' => ['check-message', ['transaction_id' => 'a'], ['transaction_id' => 'b']];
        yield 'mismatched merge id' => ['update-field', ['list_id' => 1, 'merge_id' => 2], ['merge_id' => 7]];
        yield 'missing body' => ['send-message', [], ['from_email' => 'from@example.org', 'to' => 'to@example.org']];
        yield 'missing sender' => ['send-message', [], ['plain_text' => 'Text', 'to' => 'to@example.org']];
        yield 'array query value' => ['get-lists', [], ['limit' => [35]]];
    }

    public function test_zero_and_optional_null_values_are_preserved_or_omitted(): void
    {
        $request = Request::make('get-lists', [], ['limit' => 1, 'offset' => 0, 'state' => null]);

        $this->assertSame(['limit' => 1, 'offset' => 0], $request->query);
        $this->assertNull($request->body);
        $this->assertSame('GET', $request->method);
    }

    public function test_path_values_and_ids_inside_the_body_are_encoded_consistently(): void
    {
        $email = 'name+news@example.org';
        $request = Request::make('get-member', ['list_id' => 7, 'email' => $email], []);
        $this->assertSame('/lists/7/members/'.rawurlencode($email), $request->path);

        $transactionId = 'Уведомление /?&%#';
        $status = Request::make('check-message', ['transaction_id' => $transactionId], []);
        $this->assertSame($transactionId, $status->query['transaction_id']);
        $this->assertNull($status->body);

        $member = Request::make(
            'add-member',
            ['list_id' => 7],
            ['email' => $email, 'merge_23' => 'Иван', 'update' => true],
        );
        $this->assertSame(1, $member->body['update']);
        $this->assertSame('Иван', $member->body['merge_23']);
    }

    public function test_structured_text_fields_are_json_encoded_for_the_wire(): void
    {
        $request = Request::make('send-message', [], [
            'to' => 'reader@example.org',
            'from_email' => 'sender@example.org',
            'message' => '<p>Hello</p>',
            'headers' => ['Reply-To' => 'support@example.org'],
            'attachments' => [['name' => 'file.txt', 'filebody' => 'YQ==']],
        ]);

        $this->assertSame(
            '{"Reply-To":"support@example.org"}',
            $request->body['headers'],
        );
        $this->assertSame(
            '[{"name":"file.txt","filebody":"YQ=="}]',
            $request->body['attachments'],
        );
    }

    public function test_multiple_campaign_list_ids_are_json_encoded_but_site_domains_stay_an_array(): void
    {
        $campaign = Request::make('create-campaign', [], [
            'list_id' => [128341, 128342],
            'subject' => 'News',
            'from_email' => 'sender@example.org',
            'from_name' => 'Sender',
        ]);
        $this->assertSame('[128341,128342]', $campaign->body['list_id']);

        $update = Request::make('update-campaign', ['campaign_id' => 9], [
            'list_id' => [128341, 128342],
        ]);
        $this->assertSame('[128341,128342]', $update->body['list_id']);

        $site = Request::make('site-update', ['site_id' => 1], [
            'domains' => ['one.example.org', 'two.example.org'],
        ]);
        $this->assertSame(['one.example.org', 'two.example.org'], $site->body['domains']);
    }

    public function test_ab_variants_are_json_encoded_when_arrays_are_passed(): void
    {
        $request = Request::make('create-ab', ['campaign_id' => 7], [
            'subject' => ['First', 'Second'],
            'from' => [
                ['from_name' => 'Shop', 'from_email' => 'sender@example.org'],
                ['from_name' => 'Shop', 'from_email' => 'sender2@example.org'],
            ],
            'html' => ['<p>One</p>', '<p>Two</p>'],
            'time' => [9, 18],
        ]);

        $this->assertSame('["First","Second"]', $request->body['subject']);
        $this->assertSame(
            '[{"from_name":"Shop","from_email":"sender@example.org"},{"from_name":"Shop","from_email":"sender2@example.org"}]',
            $request->body['from'],
        );
        $this->assertSame('["<p>One</p>","<p>Two</p>"]', $request->body['html']);
        $this->assertSame('[9,18]', $request->body['time']);
    }

    public function test_newly_detected_query_flags_reject_zero(): void
    {
        foreach ([['get-campaigns', 'ab_variants'], ['report-summary', 'fast']] as [$operation, $field]) {
            try {
                Request::make($operation, [], [$field => 0]);
                $this->fail("Query flag {$operation}.{$field} accepted zero.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_detailed_summary_query_is_not_a_presence_flag(): void
    {
        $request = Request::make('report-summary', ['campaign_id' => 7], ['detailed' => 0]);
        $this->assertSame(0, $request->query['detailed']);

        $request = Request::make('report-summary', ['campaign_id' => 7], ['detailed' => 2]);
        $this->assertSame(2, $request->query['detailed']);
    }

    public function test_merge_0_presence_flag_accepts_one(): void
    {
        $request = Request::make('add-member', ['list_id' => 7], ['email' => 'one@example.org', 'merge_0' => 1]);
        $this->assertSame(1, $request->body['merge_0']);
    }

    public function test_test_campaign_accepts_an_address_list_as_documented(): void
    {
        $request = Request::make('test-campaign', ['campaign_id' => 9], [
            'email' => ['one@example.org', 'two@example.org'],
        ]);

        $this->assertSame('one@example.org, two@example.org', $request->body['email']);
    }

    public function test_test_campaign_rejects_more_than_six_addresses(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Request::make('test-campaign', ['campaign_id' => 9], [
            'email' => [
                'one@example.org',
                'two@example.org',
                'three@example.org',
                'four@example.org',
                'five@example.org',
                'six@example.org',
                'seven@example.org',
            ],
        ]);
    }

    public function test_a_send_message_can_use_plain_text_only(): void
    {
        $request = Request::make('send-message', [], [
            'to' => 'reader@example.org',
            'from_email' => 'sender@example.org',
            'plain_text' => 'Plain body',
        ]);

        $this->assertSame('Plain body', $request->body['plain_text']);
        $this->assertArrayNotHasKey('message', $request->body);
    }

    public function test_delete_operations_are_marked_as_empty(): void
    {
        $this->assertTrue(Request::make('delete-list', ['list_id' => 42], [])->empty);
        $this->assertFalse(Request::make('get-list', ['list_id' => 42], [])->empty);
    }
}
