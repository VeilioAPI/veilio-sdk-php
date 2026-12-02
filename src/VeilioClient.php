<?php

declare(strict_types=1);

namespace Veilio\Sdk;

use Veilio\Sdk\Exception\AuthenticationException;
use Veilio\Sdk\Exception\PlanLimitException;
use Veilio\Sdk\Exception\RateLimitException;
use Veilio\Sdk\Exception\TokenShreddedException;
use Veilio\Sdk\Exception\VeilioException;

/**
 * Official Veilio API client for PHP.
 *
 * Parity with @veilio/sdk (JS) and veilio-sdk (Python), plus lookup / shredBulk.
 */
class VeilioClient
{
    private string $apiKey;
    private string $baseUrl;
    private int $timeout;
    private int $maxRetries;

    public function __construct(
        string $apiKey,
        string $baseUrl = 'https://app.veilio.fr/api',
        int $timeout = 30,
        int $maxRetries = 3,
    ) {
        if ($apiKey === '') {
            throw new \InvalidArgumentException('API key is required');
        }

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->maxRetries = $maxRetries;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{status: int, data: array<string, mixed>, retryAfter: int|null}
     */
    private function requestOnce(string $endpoint, string $method = 'GET', ?array $body = null): array
    {
        $url = $this->baseUrl . $endpoint;
        $retryAfterHeader = null;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new VeilioException('Failed to init curl', 'CONNECTION_ERROR', 0);
        }

        $headers = [
            'X-API-Key: ' . $this->apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => strtoupper($method),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfterHeader): int {
                if (stripos($line, 'Retry-After:') === 0) {
                    $retryAfterHeader = (int) trim(substr($line, strlen('Retry-After:')));
                }

                return strlen($line);
            },
        ];

        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode(
                $body,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        curl_setopt_array($ch, $opts);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            throw new VeilioException('Connection error: ' . $error, 'CONNECTION_ERROR', 0);
        }

        if ($raw === false || $raw === '') {
            $data = ['message' => 'Empty response'];
        } else {
            $decoded = json_decode($raw, true);
            $data = is_array($decoded) ? $decoded : ['message' => $raw];
        }

        return [
            'status' => $status,
            'data' => $data,
            'retryAfter' => $retryAfterHeader,
        ];
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function request(string $endpoint, string $method = 'GET', ?array $body = null): array
    {
        $lastError = null;

        for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
            try {
                $meta = $this->requestOnce($endpoint, $method, $body);
                $status = $meta['status'];
                $data = $meta['data'];

                if ($status >= 200 && $status < 300) {
                    return $data;
                }

                if ($status === 429) {
                    $retryAfter = $meta['retryAfter'] ?? 60;
                    if ($attempt < $this->maxRetries) {
                        sleep(max(1, $retryAfter));
                        continue;
                    }
                    throw new RateLimitException(
                        is_string($data['message'] ?? null)
                            ? $data['message']
                            : 'Rate limit exceeded',
                        $retryAfter
                    );
                }

                if ($status === 401) {
                    throw new AuthenticationException(
                        is_string($data['message'] ?? null)
                            ? $data['message']
                            : 'Invalid or missing API key'
                    );
                }

                if ($status === 403 && ($data['error'] ?? null) === 'PLAN_LIMIT') {
                    throw new PlanLimitException(
                        is_string($data['message'] ?? null)
                            ? $data['message']
                            : 'Plan limit exceeded',
                        $data['details'] ?? null
                    );
                }

                if ($status === 410 && ($data['error'] ?? null) === 'TOKEN_SHREDDED') {
                    throw new TokenShreddedException(
                        is_string($data['message'] ?? null)
                            ? $data['message']
                            : 'Token has been cryptographically shredded',
                        $data['details'] ?? null
                    );
                }

                $code = is_string($data['error'] ?? null) ? $data['error'] : 'API_ERROR';
                $message = is_string($data['message'] ?? null)
                    ? $data['message']
                    : 'HTTP ' . $status;
                $ex = new VeilioException($message, $code, $status, $data['details'] ?? null);

                if ($status >= 500 && $attempt < $this->maxRetries) {
                    usleep((int) (pow(2, $attempt) * 1_000_000));
                    $lastError = $ex;
                    continue;
                }

                throw $ex;
            } catch (AuthenticationException | PlanLimitException | TokenShreddedException | RateLimitException $e) {
                throw $e;
            } catch (VeilioException $e) {
                if ($e->statusCode === 0 && $attempt < $this->maxRetries) {
                    usleep((int) (pow(2, $attempt) * 1_000_000));
                    $lastError = $e;
                    continue;
                }
                if ($e->statusCode > 0 && $e->statusCode < 500) {
                    throw $e;
                }
                if ($attempt < $this->maxRetries) {
                    usleep((int) (pow(2, $attempt) * 1_000_000));
                    $lastError = $e;
                    continue;
                }
                throw $e;
            }
        }

        throw $lastError ?? new VeilioException(
            'Request failed after retries',
            'RETRY_EXHAUSTED',
            0
        );
    }

    /** @param mixed $file base64 string or raw binary string */
    private function fileToBase64(mixed $file): string
    {
        if (!is_string($file)) {
            throw new \InvalidArgumentException('file must be a base64 or binary string');
        }
        if (preg_match('/^[A-Za-z0-9+\/]+=*$/', $file) === 1 && strlen($file) % 4 === 0) {
            $decoded = base64_decode($file, true);
            if ($decoded !== false && base64_encode($decoded) === $file) {
                return $file;
            }
        }

        return base64_encode($file);
    }

    /**
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed>|null $retention
     * @return array<string, mixed>
     */
    public function tokenize(
        string $data,
        ?string $type = null,
        ?array $metadata = null,
        ?array $retention = null,
        ?string $mode = null,
        ?string $entityId = null,
    ): array {
        $payload = ['data' => $data];
        if ($type !== null && $type !== '') {
            $payload['type'] = $type;
        }
        if ($mode !== null && $mode !== '') {
            $payload['mode'] = $mode;
        }
        if ($entityId !== null && $entityId !== '') {
            $payload['entityId'] = $entityId;
        }
        if ($metadata !== null) {
            $payload['metadata'] = $metadata;
        }
        if ($retention !== null) {
            $payload['retention'] = $retention;
        }

        return $this->request('/tokenize', 'POST', $payload);
    }

    /**
     * @param list<array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    public function tokenizeBulk(array $fields, ?string $entityId = null): array
    {
        $payload = ['fields' => $fields];
        if ($entityId !== null && $entityId !== '') {
            $payload['entityId'] = $entityId;
        }

        return $this->request('/tokenize/bulk', 'POST', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function detokenize(
        string $token,
        ?string $reason = null,
        ?string $username = null,
        ?string $entityId = null,
        ?string $type = null,
    ): array {
        $payload = ['token' => $token];
        if ($entityId !== null && $entityId !== '') {
            $payload['entityId'] = $entityId;
        }
        if ($type !== null && $type !== '') {
            $payload['type'] = $type;
        }
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }
        if ($username !== null && $username !== '') {
            $payload['username'] = $username;
        }

        return $this->request('/detokenize', 'POST', $payload);
    }

    /**
     * @param list<array<string, mixed>> $tokens
     * @return array<string, mixed>
     */
    public function detokenizeBulk(
        array $tokens,
        ?string $reason = null,
        ?string $username = null,
        ?string $entityId = null,
    ): array {
        $payload = ['tokens' => $tokens];
        if ($entityId !== null && $entityId !== '') {
            $payload['entityId'] = $entityId;
        }
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }
        if ($username !== null && $username !== '') {
            $payload['username'] = $username;
        }

        return $this->request('/detokenize/bulk', 'POST', $payload);
    }

    /**
     * @param array<string, mixed>|null $options
     * @return array<string, mixed>
     */
    public function tokenizeFormat(
        string $data,
        ?string $format = null,
        ?array $options = null,
    ): array {
        $payload = ['data' => $data];
        if ($format !== null && $format !== '') {
            $payload['format'] = $format;
        }
        if ($options !== null) {
            $payload['options'] = $options;
        }

        return $this->request('/tokenize/format', 'POST', $payload);
    }

    /**
     * @param list<array{path: string, token: string}> $tokens
     * @return array<string, mixed>
     */
    public function detokenizeFormat(
        string $tokenizedData,
        string $format,
        array $tokens,
        ?string $reason = null,
        ?string $username = null,
    ): array {
        $payload = [
            'tokenizedData' => $tokenizedData,
            'format' => $format,
            'tokens' => $tokens,
        ];
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }
        if ($username !== null && $username !== '') {
            $payload['username'] = $username;
        }

        return $this->request('/detokenize/format', 'POST', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function shredToken(string $token, ?string $reason = null): array
    {
        $payload = ['token' => $token];
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }

        return $this->request('/tokens/shred', 'POST', $payload);
    }

    /**
     * @param list<string>|null $ids
     * @return array<string, mixed>
     */
    public function shredBulk(
        ?array $ids = null,
        ?string $entityId = null,
        ?string $reason = null,
    ): array {
        $payload = [];
        if ($ids !== null) {
            $payload['ids'] = $ids;
        }
        if ($entityId !== null && $entityId !== '') {
            $payload['entityId'] = $entityId;
        }
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }
        if ($payload === []) {
            throw new \InvalidArgumentException('ids or entityId is required');
        }

        return $this->request('/tokens/shred-bulk', 'POST', $payload);
    }

    /**
     * Blind-index lookup: returns tokens for an exact value (never the clear).
     *
     * @return array<string, mixed>
     */
    public function lookup(string $value, ?string $type = null): array
    {
        $payload = ['value' => $value];
        if ($type !== null && $type !== '') {
            $payload['type'] = $type;
        }

        return $this->request('/lookup', 'POST', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function previewDocument(string $file, ?string $kind = null): array
    {
        $payload = ['fileBase64' => $this->fileToBase64($file)];
        if ($kind !== null && $kind !== '') {
            $payload['kind'] = $kind;
        }

        return $this->request('/documents/preview', 'POST', $payload);
    }

    /**
     * @param array<string, mixed>|null $spanSelection
     * @return array<string, mixed>
     */
    public function tokenizeDocument(
        string $entityId,
        string $file,
        ?string $kind = null,
        ?array $spanSelection = null,
    ): array {
        $payload = [
            'entityId' => $entityId,
            'fileBase64' => $this->fileToBase64($file),
        ];
        if ($kind !== null && $kind !== '') {
            $payload['kind'] = $kind;
        }
        if ($spanSelection !== null) {
            $payload['spanSelection'] = $spanSelection;
        }

        return $this->request('/tokenize/document', 'POST', $payload);
    }

    /**
     * @param list<array<string, mixed>> $spans
     * @return array<string, mixed>
     */
    public function detokenizeDocument(
        string $file,
        array $spans,
        ?string $kind = null,
        ?string $reason = null,
    ): array {
        $payload = [
            'fileBase64' => $this->fileToBase64($file),
            'spans' => $spans,
        ];
        if ($kind !== null && $kind !== '') {
            $payload['kind'] = $kind;
        }
        if ($reason !== null && $reason !== '') {
            $payload['reason'] = $reason;
        }

        return $this->request('/detokenize/document', 'POST', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function listDocuments(): array
    {
        return $this->request('/documents', 'GET');
    }

    /**
     * @param array<string, mixed>|null $spanSelection
     * @return array<string, mixed>
     */
    public function storeDocument(
        string $entityId,
        string $file,
        ?string $kind = null,
        ?string $fileName = null,
        ?array $spanSelection = null,
    ): array {
        $payload = [
            'entityId' => $entityId,
            'fileBase64' => $this->fileToBase64($file),
        ];
        if ($kind !== null && $kind !== '') {
            $payload['kind'] = $kind;
        }
        if ($fileName !== null && $fileName !== '') {
            $payload['fileName'] = $fileName;
        }
        if ($spanSelection !== null) {
            $payload['spanSelection'] = $spanSelection;
        }

        return $this->request('/documents', 'POST', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getDocument(string $id, bool $reveal = false): array
    {
        $q = $reveal ? '?reveal=1' : '';

        return $this->request('/documents/' . rawurlencode($id) . $q, 'GET');
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDocument(string $id): array
    {
        return $this->request('/documents/' . rawurlencode($id), 'DELETE');
    }
}
