<?php

declare(strict_types=1);

namespace DashaMail\SymfonyMailer;

use DashaMail\SymfonyMailer\Api\Decoder;
use DashaMail\SymfonyMailer\Api\Operations;
use DashaMail\SymfonyMailer\Api\Request;
use DashaMail\SymfonyMailer\Api\Response;
use DashaMail\SymfonyMailer\Exception\ApiException;
use DashaMail\SymfonyMailer\Exception\ConnectionException;
use DashaMail\SymfonyMailer\Exception\InvalidResponse;
use InvalidArgumentException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Typed access to the DashaMail REST API v2.
 *
 * The generated resource methods are provided by the Operations trait. This
 * class owns authentication, request serialization, error decoding and safe
 * read-only retries.
 */
class DashaMailClient implements DashaMailClientInterface
{
    use Operations;

    public const BASE_URI = 'https://api.dashamail.com/v2';
    public const USER_AGENT = 'dashamail-symfony-mailer/1.0.0';

    private readonly HttpClientInterface $httpClient;
    private readonly string $baseUri;
    private readonly int $timeout;
    private readonly int $connectTimeout;
    private readonly int $readRetries;

    /** @var \Closure(): string */
    private \Closure $apiKey;

    public function __construct(
        #[\SensitiveParameter]
        string $apiKey,
        ?HttpClientInterface $httpClient = null,
        string $baseUri = self::BASE_URI,
        int $timeout = 30,
        int $connectTimeout = 8,
        int $readRetries = 0,
    ) {
        self::assertKey($apiKey);
        $this->apiKey = static fn (): string => $apiKey;

        if ($timeout < 1 || $connectTimeout < 1 || $readRetries < 0 || $readRetries > 3) {
            throw new InvalidArgumentException('Timeouts must be positive and read_retries must be between 0 and 3.');
        }

        $this->httpClient = $httpClient ?? HttpClient::create();
        $this->baseUri = self::normalizeBaseUri($baseUri);
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
        $this->readRetries = $readRetries;
    }

    /**
     * @return array{endpoint: string, key: string}
     */
    public function __debugInfo(): array
    {
        return ['endpoint' => $this->baseUri, 'key' => '[redacted]'];
    }

    /**
     * @return array<never, never>
     */
    public function __serialize(): array
    {
        throw new \LogicException('Resolve DashaMailClient inside the consumer, not in serialized data.');
    }

    public function withKey(#[\SensitiveParameter] string $apiKey): static
    {
        self::assertKey($apiKey);
        $copy = clone $this;
        $copy->apiKey = static fn (): string => $apiKey;

        return $copy;
    }

    public function getBaseUri(): string
    {
        return $this->baseUri;
    }

    /**
     * @param array<string, mixed> $message
     */
    public function send(array $message): Response
    {
        return $this->sendMessage($message);
    }

    /**
     * @param array<string, int|string> $path
     * @param array<array-key, mixed>   $params
     */
    public function invoke(string $operation, array $path = [], array $params = []): Response
    {
        $request = Request::make($operation, $path, $params);
        $response = $this->execute($request);
        if ('send-message' === $operation) {
            $response->transactionId();
        }

        return $response;
    }

    /**
     * Upload original bytes as multipart; pass `response=binary` for an image
     * response. The response data then contains the raw image bytes.
     *
     * @param array<string, mixed> $params
     */
    public function optimizeFile(
        string $bytes,
        string $filename,
        array $params = [],
    ): Response {
        if (
            '' === $bytes
            || '' === $filename
            || 1 === preg_match('/[\r\n\x00]/', $filename)
            || \array_key_exists('image', $params)
        ) {
            throw new InvalidArgumentException('Invalid image upload.');
        }

        return $this->execute(Request::make('optimize-image', [], $params), [$filename, $bytes]);
    }

    /**
     * Upload a CSV, TXT, XLS, XLSX or ZIP file as the documented multipart
     * field. Parameters use the ordinary import-members names (`email` and
     * `type` are required; `merge_1`…`merge_N` map extra columns).
     *
     * @param array<string, mixed> $params
     */
    public function importMembersFile(
        int|string $listId,
        string $bytes,
        string $filename,
        array $params = [],
    ): Response {
        if (
            '' === $bytes
            || '' === $filename
            || 1 === preg_match('/[\r\n\x00]/', $filename)
            || \array_key_exists('file', $params)
            || \array_key_exists('content', $params)
            || \array_key_exists('import-file', $params)
        ) {
            throw new InvalidArgumentException('Invalid subscriber import upload.');
        }

        $request = Request::make('import-members', ['list_id' => $listId], $params);

        return $this->execute($request, [$filename, $bytes], 'import-file');
    }

    /**
     * Each message performs its own request. The returned array preserves the
     * input keys and contains either a Response or the exception for that
     * message; one rejected message does not discard the other results.
     *
     * @param array<array-key, array<string, mixed>> $messages
     *
     * @return array<array-key, Response|\Throwable>
     */
    public function sendBatch(array $messages): array
    {
        $results = [];
        foreach ($messages as $index => $message) {
            try {
                $results[$index] = $this->send($message);
            } catch (ApiException|ConnectionException|InvalidResponse|InvalidArgumentException|\JsonException $error) {
                $results[$index] = $error;
            }
        }

        return $results;
    }

    /**
     * Load an HTML template, replace simple `{{name}}` variables in text
     * nodes, and send the resulting HTML. Tag attributes, comments and
     * script/style contents are left untouched intentionally: substitute
     * those only through a context-aware template engine.
     *
     * @param array<array-key, scalar|null> $variables
     * @param array<string, mixed>          $message
     */
    public function sendWithTemplate(int $id, array $variables, array $message): Response
    {
        $templates = $this->getTemplate($id)->data;
        $template = \is_array($templates) ? ($templates[0] ?? null) : null;
        if (
            ! \is_array($template)
            || ! \is_string($template['html'] ?? null)
            || (int) ($template['id'] ?? 0) !== $id
            || $id <= 0
        ) {
            throw new InvalidResponse('No matching template with HTML.');
        }

        $replace = [];
        foreach ($variables as $name => $value) {
            if (! \is_scalar($value) || ! \is_string($name) || 1 !== preg_match('/^[a-zA-Z0-9_]+$/D', $name)) {
                throw new InvalidArgumentException('Invalid template variable.');
            }
            $replace['{{'.$name.'}}'] = htmlspecialchars(
                (string) $value,
                \ENT_QUOTES | \ENT_SUBSTITUTE,
                'UTF-8',
            );
        }
        $message['message'] = self::replaceInTextNodes($template['html'], $replace);

        return $this->send($message);
    }

    /**
     * Replace placeholders only outside HTML tags, comments and raw-text
     * script/style elements. This prevents variable values from creating new
     * attributes or executable markup. It is not a general HTML template
     * engine.
     *
     * @param array<string, string> $replace
     */
    private static function replaceInTextNodes(string $html, array $replace): string
    {
        $length = \strlen($html);
        $offset = 0;
        $output = '';
        $rawElement = null;

        while ($offset < $length) {
            if (null !== $rawElement) {
                $closing = stripos($html, '</'.$rawElement, $offset);
                if (false === $closing) {
                    $output .= substr($html, $offset);
                    break;
                }
                $output .= substr($html, $offset, $closing - $offset);
                $offset = $closing;
                $rawElement = null;
                continue;
            }

            $tagStart = strpos($html, '<', $offset);
            if (false === $tagStart) {
                $output .= strtr(substr($html, $offset), $replace);
                break;
            }
            $output .= strtr(substr($html, $offset, $tagStart - $offset), $replace);

            if (0 === substr_compare($html, '<!--', $tagStart, 4)) {
                $commentEnd = strpos($html, '-->', $tagStart + 4);
                if (false === $commentEnd) {
                    $output .= substr($html, $tagStart);
                    break;
                }
                $commentEnd += 3;
                $output .= substr($html, $tagStart, $commentEnd - $tagStart);
                $offset = $commentEnd;
                continue;
            }
            if (0 === substr_compare($html, '<![CDATA[', $tagStart, 9)) {
                $cdataEnd = strpos($html, ']]>', $tagStart + 9);
                if (false === $cdataEnd) {
                    $output .= substr($html, $tagStart);
                    break;
                }
                $cdataEnd += 3;
                $output .= substr($html, $tagStart, $cdataEnd - $tagStart);
                $offset = $cdataEnd;
                continue;
            }

            $cursor = $tagStart + 1;
            $quote = null;
            while ($cursor < $length) {
                $character = $html[$cursor];
                if (null !== $quote) {
                    if ($character === $quote) {
                        $quote = null;
                    }
                } elseif ('"' === $character || "'" === $character) {
                    $quote = $character;
                } elseif ('>' === $character) {
                    break;
                }
                ++$cursor;
            }
            if ($cursor >= $length) {
                $output .= substr($html, $tagStart);
                break;
            }

            $tag = substr($html, $tagStart, $cursor - $tagStart + 1);
            $output .= $tag;
            if (
                1 === preg_match('~^<\s*(script|style)\b~i', $tag, $match)
                && 1 !== preg_match('~/\s*>$~', $tag)
            ) {
                $rawElement = strtolower($match[1]);
            }
            $offset = $cursor + 1;
        }

        return $output;
    }

    /**
     * @param null|array{string, string} $file filename and bytes for multipart upload
     */
    protected function execute(Request $request, ?array $file = null, string $uploadField = 'file'): Response
    {
        $binary = 'binary' === ($request->query['response'] ?? null);
        $reads = 'GET' === $request->method ? $this->readRetries : 0;

        for ($attempt = 0; ; ++$attempt) {
            try {
                return $this->sendOnce($request, $file, $binary, $uploadField);
            } catch (ConnectionException $error) {
                if ($attempt >= $reads) {
                    throw $error;
                }
                $delay = 0.1 * (2 ** $attempt);
            } catch (ApiException $error) {
                if (
                    $attempt >= $reads
                    || ! $this->isRetryableReadStatus($error->status)
                    || (null !== $error->retryAfter && $error->retryAfter > 5)
                ) {
                    throw $error;
                }
                $delay = $error->retryAfter ?? 0.1 * (2 ** $attempt);
            }

            usleep((int) ($delay * 1_000_000));
        }
    }

    /**
     * @param null|array{string, string} $file
     */
    private function sendOnce(Request $request, ?array $file, bool $binary, string $uploadField): Response
    {
        $url = $this->baseUri.$request->path;
        if ([] !== $request->query) {
            $url .= '?'.http_build_query($request->query, '', '&', \PHP_QUERY_RFC3986);
        }

        $options = [
            'auth_bearer' => ($this->apiKey)(),
            'headers' => [
                'Accept' => $binary
                    ? 'image/*'
                    : ('csv' === strtolower((string) ($request->query['format'] ?? ''))
                        ? 'text/csv'
                        : 'application/json'),
                'User-Agent' => self::USER_AGENT,
            ],
            'timeout' => $this->timeout,
            'max_duration' => $this->timeout,
            'max_redirects' => 0,
        ];
        if (self::supportsConnectDuration()) {
            $options['max_connect_duration'] = $this->connectTimeout;
        }

        if (null !== $file) {
            [$body, $contentType] = self::multipartBody(
                $file[0],
                $file[1],
                $request->body ?? [],
                $uploadField,
            );
            $options['headers']['Content-Type'] = $contentType;
            $options['body'] = $body;
        } elseif (null !== $request->body) {
            $options['headers']['Content-Type'] = 'application/json';
            $options['body'] = json_encode(
                (object) $request->body,
                \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES,
            );
        }

        try {
            $response = $this->httpClient->request($request->method, $url, $options);
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $error) {
            throw new ConnectionException(
                'DashaMail connection failed. Check the original message ID before resending.',
                0,
                $error,
            );
        }

        return Decoder::decode($status, $body, $headers, $request->empty, $binary);
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @return array{string, string} request body and Content-Type header
     */
    private static function multipartBody(
        string $filename,
        string $bytes,
        array $fields,
        string $uploadField = 'file',
    ): array
    {
        if (1 === preg_match('/[\r\n"\\\\]/', $uploadField)) {
            throw new InvalidArgumentException('Invalid multipart field name.');
        }
        $boundary = '----DashaMail'.bin2hex(random_bytes(16));
        while (str_contains($bytes, $boundary) || str_contains($filename, $boundary)) {
            $boundary = '----DashaMail'.bin2hex(random_bytes(16));
        }

        $body = '';
        foreach ($fields as $name => $value) {
            if (
                ! \is_string($name)
                || 1 === preg_match('/[\r\n"\\\\]/', $name)
                || (! \is_scalar($value) && null !== $value)
            ) {
                throw new InvalidArgumentException('Invalid multipart field.');
            }
            if (null === $value) {
                continue;
            }
            if (\is_bool($value)) {
                $value = (int) $value;
            }
            $body .= "--{$boundary}\r\n"
                ."Content-Disposition: form-data; name=\"{$name}\"\r\n\r\n"
                .(string) $value."\r\n";
        }

        $safeFilename = str_replace(['\\', '"'], ['\\\\', '\\"'], $filename);
        $body .= "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"{$uploadField}\"; filename=\"{$safeFilename}\"\r\n"
            ."Content-Type: application/octet-stream\r\n\r\n"
            .$bytes."\r\n"
            ."--{$boundary}--\r\n";

        return [$body, 'multipart/form-data; boundary='.$boundary];
    }

    private function isRetryableReadStatus(int $status): bool
    {
        return 408 === $status || 429 === $status || $status >= 500;
    }

    /**
     * The option was added in symfony/http-client 8.1. The contracts package
     * can be newer than the installed client, so checking OPTIONS_DEFAULTS
     * alone would produce a false positive on Symfony 6.4 and 7.x.
     */
    private static function supportsConnectDuration(): bool
    {
        if (! class_exists(\Composer\InstalledVersions::class)) {
            return false;
        }

        try {
            $version = \Composer\InstalledVersions::getVersion('symfony/http-client');
        } catch (\Throwable) {
            return false;
        }

        return null !== $version && version_compare($version, '8.1.0.0', '>=');
    }

    private static function assertKey(#[\SensitiveParameter] string $apiKey): void
    {
        if ('' === $apiKey || 1 === preg_match('/[\x00-\x20\x7F]/', $apiKey)) {
            throw new InvalidArgumentException('Set a valid DashaMail API key.');
        }
    }

    private static function normalizeBaseUri(string $baseUri): string
    {
        $baseUri = rtrim(trim($baseUri), '/');
        $parts = parse_url($baseUri);
        if (
            false === $parts
            || ! isset($parts['scheme'], $parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException('The DashaMail base URI must be an absolute URL without credentials, query or fragment.');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $loopback = 'localhost' === $host || '127.0.0.1' === $host || '::1' === $host || '[::1]' === $host;
        if ('https' !== $scheme && ! ('http' === $scheme && $loopback)) {
            throw new InvalidArgumentException('The DashaMail base URI must use HTTPS (HTTP is allowed only for loopback tests).');
        }

        return $baseUri;
    }
}
