<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Webhook;

use DashaMail\SymfonyMailer\RemoteEvent\DashaMailPayloadConverter;
use Symfony\Component\HttpFoundation\ChainRequestMatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\MethodRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;
use Symfony\Component\RemoteEvent\Exception\ParseException;
use Symfony\Component\RemoteEvent\RemoteEvent;
use Symfony\Component\Webhook\Client\AbstractRequestParser;
use Symfony\Component\Webhook\Exception\RejectWebhookException;

/**
 * Parses DashaMail transactional webhooks.
 *
 * Configure in a Symfony application:
 *
 *     framework:
 *         webhook:
 *             routing:
 *                 dashamail:
 *                     service: dashamail.webhook.request_parser
 *                     secret: '%env(DASHAMAIL_WEBHOOK_SECRET)%'
 *
 * DashaMail signs a request with md5(email . message_id . webhook_key) in the
 * "secret" field. The scheme signs neither event type nor time, so consumers
 * must be idempotent, receive webhooks over HTTPS and keep the key secret.
 */
final class DashaMailRequestParser extends AbstractRequestParser
{
    public function __construct(
        private readonly DashaMailPayloadConverter $converter = new DashaMailPayloadConverter(),
    ) {
    }

    public function createSuccessfulResponse(?Request $request = null): \Symfony\Component\HttpFoundation\Response
    {
        return new \Symfony\Component\HttpFoundation\Response('', 200);
    }

    protected function getRequestMatcher(): RequestMatcherInterface
    {
        return new ChainRequestMatcher([new MethodRequestMatcher('POST')]);
    }

    protected function doParse(
        Request $request,
        #[\SensitiveParameter]
        string $secret,
    ): RemoteEvent {
        if ('' === $secret) {
            // Keep the failure visible as 500 so DashaMail retries while the routing secret is being configured.
            throw new \LogicException(
                'The DashaMail webhook signing key is not configured. Set the secret of the "dashamail" webhook route.',
            );
        }

        try {
            $payload = $request->getPayload()->all();
        } catch (\Throwable $error) {
            throw new RejectWebhookException(406, 'DashaMail webhook payload is malformed.', $error);
        }

        if ([] === $payload || array_is_list($payload)) {
            throw new RejectWebhookException(406, 'DashaMail webhook payload must be an object.');
        }

        $recipient = $payload['email'] ?? null;
        $messageId = $payload['message_id'] ?? null;
        $signature = $payload['secret'] ?? null;
        if (! \is_string($recipient) || ! \is_string($messageId) || ! \is_string($signature)) {
            throw new RejectWebhookException(403, 'DashaMail webhook signature fields are missing.');
        }
        if (! hash_equals(md5($recipient.$messageId.$secret), strtolower($signature))) {
            throw new RejectWebhookException(403, 'Invalid DashaMail webhook signature.');
        }

        unset($payload['secret']);

        try {
            return $this->converter->convert($payload);
        } catch (ParseException $error) {
            throw new RejectWebhookException(406, $error->getMessage(), $error);
        }
    }
}
