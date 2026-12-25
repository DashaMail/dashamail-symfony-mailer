<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer\Transport;

use DashaMail\SymfonyMailer\DashaMailClient;
use Symfony\Component\Mailer\Exception\IncompleteDsnException;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\UnsupportedSchemeException;
use Symfony\Component\Mailer\Transport\AbstractTransportFactory;
use Symfony\Component\Mailer\Transport\Dsn;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Builds a DashaMail transport from:
 *
 *     dashamail+api://API_KEY@default
 *     dashamail://API_KEY@default
 *
 * Optional DSN parameters: timeout, connect_timeout, read_retries and
 * base_uri. The API key may be URL-encoded when it contains DSN delimiters.
 */
final class DashaMailTransportFactory extends AbstractTransportFactory
{
    private const DEFAULT_SCHEME = 'dashamail';
    private const API_SCHEME = 'dashamail+api';

    public function create(Dsn $dsn): TransportInterface
    {
        if (! $this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, 'dashamail', $this->getSupportedSchemes());
        }
        if (null !== $dsn->getPassword()) {
            throw new InvalidArgumentException(
                'The DashaMail DSN takes the API key as its user name and must not contain a password.',
            );
        }

        $apiKey = $this->getUser($dsn);
        if ('' === $apiKey) {
            throw new IncompleteDsnException('The DashaMail API key is missing from the DSN.');
        }

        $timeout = self::integerOption($dsn, 'timeout', 30, 1);
        $connectTimeout = self::integerOption($dsn, 'connect_timeout', 8, 1);
        $readRetries = self::integerOption($dsn, 'read_retries', 0, 0, 3);

        $baseUri = self::stringOption($dsn, 'base_uri');
        if (null === $baseUri) {
            $host = $dsn->getHost();
            if ('default' === $host) {
                $port = $dsn->getPort();
                $baseUri = null === $port
                    ? DashaMailClient::BASE_URI
                    : 'https://api.dashamail.com:'.$port.'/v2';
            } else {
                $port = $dsn->getPort();
                $baseUri = 'https://'.$host.(null === $port ? '' : ':'.$port).'/v2';
            }
        }

        try {
            $client = new DashaMailClient(
                $apiKey,
                $this->client,
                $baseUri,
                $timeout,
                $connectTimeout,
                $readRetries,
            );
        } catch (\InvalidArgumentException $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }

        return new DashaMailTransport($client, $this->dispatcher, $this->logger);
    }

    /**
     * @return list<string>
     */
    protected function getSupportedSchemes(): array
    {
        return [self::DEFAULT_SCHEME, self::API_SCHEME];
    }

    private static function stringOption(Dsn $dsn, string $name): ?string
    {
        $value = $dsn->getOption($name);
        if (null === $value) {
            return null;
        }
        if (! \is_string($value) || '' === trim($value)) {
            throw new InvalidArgumentException("The \"{$name}\" DSN option must be a non-empty string.");
        }

        return $value;
    }

    private static function integerOption(
        Dsn $dsn,
        string $name,
        int $default,
        int $minimum,
        ?int $maximum = null,
    ): int {
        $value = $dsn->getOption($name);
        if (null === $value) {
            return $default;
        }
        $integer = \is_string($value)
            ? filter_var($value, \FILTER_VALIDATE_INT)
            : false;
        if (false === $integer || $integer < $minimum || (null !== $maximum && $integer > $maximum)) {
            $range = null === $maximum ? "at least {$minimum}" : "between {$minimum} and {$maximum}";
            throw new InvalidArgumentException("The \"{$name}\" DSN option must be an integer {$range}.");
        }

        return $integer;
    }
}
