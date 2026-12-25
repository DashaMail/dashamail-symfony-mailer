<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Tests\Unit;

use DashaMail\SymfonyMailer\Mime\PayloadFactory;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\TextPart;

final class PayloadFactoryTest extends TestCase
{
    private PayloadFactory $factory;

    protected function setUp(): void
    {
        $this->factory = new PayloadFactory();
    }

    public function test_full_message_maps_recipients_body_headers_attachments_and_inline_images(): void
    {
        $email = (new Email())
            ->from(new Address('sender@example.org', 'Сервис'))
            ->to(new Address('one@example.org', 'One'))
            ->cc(new Address('copy@example.org', 'Copy'))
            ->bcc('hidden@example.org')
            ->replyTo('support@example.org')
            ->subject('Чек')
            ->text('plain')
            ->html('<p>Hello</p><img src="cid:logo">')
            ->attach('pdf', 'чек.pdf', 'application/pdf');
        $email->embed('LOGO', 'logo', 'image/png');
        $email->getHeaders()->addTextHeader('X-Project', 'demo');
        $email->getHeaders()->addTextHeader('X-Dashamail-Unsub-Ignore', '1');
        $email->getHeaders()->addIdHeader('Message-ID', 'custom@example.org');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('sender@example.org', $payload['from_email']);
        $this->assertSame('Сервис', $payload['from_name']);
        $this->assertSame('One <one@example.org>', $payload['to']);
        $this->assertSame('Copy <copy@example.org>', $payload['cc']);
        $this->assertSame('hidden@example.org', $payload['bcc']);
        $this->assertSame('plain', $payload['plain_text']);
        $this->assertSame('Чек', $payload['subject']);
        $this->assertSame('support@example.org', $payload['headers']['Reply-To']);
        $this->assertSame('demo', $payload['headers']['X-Project']);
        $this->assertSame('1', $payload['headers']['X-Dashamail-Unsub-Ignore']);
        $this->assertArrayNotHasKey('Bcc', $payload['headers']);
        $this->assertSame('custom@example.org', $payload['message_id']);
        $this->assertSame('pdf', base64_decode($payload['attachments'][0]['filebody'], true));
        $this->assertSame('чек.pdf', $payload['attachments'][0]['name']);

        $inline = $payload['inline'][0];
        $this->assertSame('image/png', $inline['mime_type']);
        $this->assertSame('LOGO', base64_decode($inline['body'], true));
        $this->assertSame(
            '<p>Hello</p><img src="cid:'.$inline['cid'].'">',
            $payload['message'],
        );
    }

    public function test_an_explicit_envelope_is_authoritative(): void
    {
        $email = (new Email())->from('sender@example.org')->to('original@example.org')->text('body');
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('override@example.org')]);

        $payload = $this->factory->make($email, $envelope);

        $this->assertSame('override@example.org', $payload['to']);
        $this->assertStringNotContainsString('original', $payload['to']);
    }

    public function test_cc_and_bcc_not_present_in_the_envelope_are_not_submitted(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('visible@example.org')
            ->cc('cc@example.org')
            ->bcc('bcc@example.org')
            ->text('body');
        $envelope = new Envelope(
            new Address('sender@example.org'),
            [new Address('visible@example.org'), new Address('cc@example.org')],
        );

        $payload = $this->factory->make($email, $envelope);

        $this->assertSame('visible@example.org', $payload['to']);
        $this->assertSame('cc@example.org', $payload['cc']);
        $this->assertArrayNotHasKey('bcc', $payload);
    }

    public function test_envelope_sender_is_used_when_from_is_absent(): void
    {
        $email = (new Email())->to('reader@example.org')->text('body');
        $envelope = new Envelope(new Address('envelope@example.org', 'Envelope'), [new Address('reader@example.org')]);

        $payload = $this->factory->make($email, $envelope);

        $this->assertSame('envelope@example.org', $payload['from_email']);
        $this->assertSame('Envelope', $payload['from_name']);
    }

    public function test_dashamail_option_headers_map_to_send_message_fields(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text('body');
        $headers = $email->getHeaders();
        $headers->addTextHeader('X-Dashamail-Campaign-Id', 'order-paid');
        $headers->addTextHeader('X-Dashamail-Delivery-Time', '1790000000');
        $headers->addTextHeader('X-Dashamail-Domain', 'mail.example.org');
        $headers->addTextHeader('X-Dashamail-Stat-Domain', 'links.example.org');
        $headers->addTextHeader('X-Dashamail-Max-Delivery-Time', '2026-12-31 23:59:59');
        $headers->addTextHeader('X-Dashamail-Max-Attempts', '5');
        $headers->addTextHeader('X-Dashamail-Ignore-Delivery-Policy', '1');
        $headers->addTextHeader('X-Dashamail-Smart-Host', 'smtp.example.org');
        $headers->addTextHeader('X-Dashamail-Debug', '2');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('order-paid', $payload['campaign_id']);
        $this->assertSame(1790000000, $payload['delivery_time']);
        $this->assertSame('mail.example.org', $payload['domain']);
        $this->assertSame('links.example.org', $payload['stat_domain']);
        $this->assertSame('2026-12-31 23:59:59', $payload['maxdelivertime']);
        $this->assertSame(5, $payload['maxattempts']);
        $this->assertSame(1, $payload['ignore_delivery_policy']);
        $this->assertSame('smtp.example.org', $payload['smarthost']);
        $this->assertSame(2, $payload['debug']);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function test_an_explicit_false_presence_flag_is_omitted(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text('body');
        $email->getHeaders()->addTextHeader('X-Dashamail-Ignore-Delivery-Policy', 'false');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertArrayNotHasKey('ignore_delivery_policy', $payload);
        $this->assertArrayNotHasKey('headers', $payload);
    }

    public function test_body_charset_is_converted_to_utf8(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text(mb_convert_encoding('Привет', 'Windows-1251', 'UTF-8'), 'Windows-1251');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('Привет', $payload['plain_text']);
    }

    public function test_stream_body_is_read_rewound_and_restored(): void
    {
        $stream = fopen('php://temp', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, 'stream body');
        rewind($stream);
        fseek($stream, 2);
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text($stream);

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('stream body', $payload['plain_text']);
        $this->assertSame(2, ftell($stream));
    }

    public function test_stream_body_position_is_restored_when_attachments_force_mime_conversion(): void
    {
        $stream = fopen('php://temp', 'r+');
        $this->assertIsResource($stream);
        fwrite($stream, 'stream body');
        fseek($stream, 2);
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text($stream)
            ->attach('attachment', 'note.txt', 'text/plain');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('stream body', $payload['plain_text']);
        $this->assertSame(2, ftell($stream));
    }

    public function test_a_mime_body_set_through_set_body_is_supported(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->setBody(new TextPart('Hello from a MIME part'));

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('Hello from a MIME part', $payload['plain_text']);
    }

    public function test_an_attachment_only_email_is_rejected_as_having_no_body(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->attach('attachment', 'note.txt', 'text/plain');

        try {
            $this->factory->make($email, Envelope::create($email));
            $this->fail('An attachment-only email was accepted.');
        } catch (InvalidArgumentException $error) {
            $this->assertSame('Set an HTML or text body.', $error->getMessage());
        }
    }

    public function test_a_text_plain_attachment_is_not_mistaken_for_the_message_body(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text('The actual message body')
            ->attach('Attachment contents', 'note.txt', 'text/plain');

        $payload = $this->factory->make($email, Envelope::create($email));

        $this->assertSame('The actual message body', $payload['plain_text']);
        $this->assertCount(1, $payload['attachments']);
        $this->assertSame('Attachment contents', base64_decode($payload['attachments'][0]['filebody'], true));
    }

    public function test_multiple_from_addresses_are_rejected(): void
    {
        $email = (new Email())
            ->from('one@example.org')
            ->addFrom('two@example.org')
            ->to('reader@example.org')
            ->text('body');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, new Envelope(new Address('one@example.org'), [new Address('reader@example.org')]));
    }

    public function test_an_empty_body_is_rejected(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_a_bcc_only_envelope_is_rejected_instead_of_leaking_the_recipient(): void
    {
        $email = (new Email())->from('sender@example.org')->bcc('hidden@example.org')->text('body');
        $envelope = new Envelope(new Address('sender@example.org'), [new Address('hidden@example.org')]);

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, $envelope);
    }

    public function test_duplicate_custom_headers_are_rejected(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text('body');
        $email->getHeaders()->addTextHeader('X-Project', 'one');
        $email->getHeaders()->addTextHeader('X-Project', 'two');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_prohibited_attachment_filename_is_rejected(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text('body')
            ->attach('<?php echo 1;', 'payload.php', 'text/plain');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_inline_attachment_must_be_a_supported_image(): void
    {
        $part = (new DataPart('data', 'notes.txt', 'text/plain'))->asInline()->setContentId('notes@example.org');
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text('body')
            ->addPart($part);

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_combined_attachments_over_five_mebibytes_are_rejected(): void
    {
        $email = (new Email())
            ->from('sender@example.org')
            ->to('reader@example.org')
            ->text('body')
            ->attach(str_repeat('a', 3 * 1024 * 1024), 'one.bin', 'application/octet-stream')
            ->attach(str_repeat('b', 3 * 1024 * 1024), 'two.bin', 'application/octet-stream');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_invalid_option_header_value_is_rejected(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text('body');
        $email->getHeaders()->addTextHeader('X-Dashamail-Max-Attempts', 'many');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }

    public function test_invalid_delivery_deadline_is_rejected(): void
    {
        $email = (new Email())->from('sender@example.org')->to('reader@example.org')->text('body');
        $email->getHeaders()->addTextHeader('X-Dashamail-Max-Delivery-Time', '2026-02-30 10:00:00');

        $this->expectException(InvalidArgumentException::class);
        $this->factory->make($email, Envelope::create($email));
    }
}
