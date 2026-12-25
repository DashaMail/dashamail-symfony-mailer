<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Api\Response;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function test_transaction_id_accepts_strings_and_integers_but_not_empty_values(): void
    {
        $this->assertSame('tx-42', (new Response(['transaction_id' => 'tx-42']))->transactionId());
        $this->assertSame('42', (new Response(['transaction_id' => 42], 201))->transactionId());

        foreach ([[], ['transaction_id' => ''], ['transaction_id' => "bad\nid"], ['transaction_id' => []]] as $data) {
            try {
                (new Response($data))->transactionId();
                $this->fail('Invalid transaction identifier accepted.');
            } catch (InvalidResponse) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_batch_helpers_preserve_partial_success_information(): void
    {
        $response = new Response([
            'members' => '[{"id":"7","email":"a@example.org"},{"id":8,"email":"b@example.org"}]',
            'fake_count' => '1',
            'updated' => 0,
        ]);

        $this->assertCount(2, $response->acceptedMembers());
        $this->assertSame(['fake_count' => 1], $response->rejectionCounts());

        $this->expectException(InvalidResponse::class);
        (new Response(['members' => '{invalid']))->acceptedMembers();
    }

    public function test_members_may_already_be_an_array(): void
    {
        $members = [['id' => '7', 'email' => 'a@example.org']];

        $this->assertSame($members, (new Response(['members' => $members]))->acceptedMembers());
    }
}
