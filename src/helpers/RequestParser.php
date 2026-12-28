<?php

declare(strict_types=1);

namespace ZammadVkBot\helpers;

final class RequestParser
{
    private const LOGGED_HEADERS = ['User-Agent', 'Content-Type', 'X-Forwarded-For', 'X-Real-IP', 'Host', 'X-Hub-Signature', 'Authorization'];

    /** @var array<string, mixed>|null */
    private readonly ?array $payload;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        private readonly string $method,
        private readonly string $uri,
        private readonly array $headers,
        private readonly string $rawBody,
        private readonly string $ip,
    ) {
        $payload = json_decode($rawBody, true);
        $this->payload = is_array($payload) ? $payload : null;
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach (self::LOGGED_HEADERS as $name) {
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            if (isset($_SERVER[$key])) {
                $headers[$name] = (string) $_SERVER[$key];
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['Content-Type'] = (string) $_SERVER['CONTENT_TYPE'];
        }

        return new self(
            $_SERVER['REQUEST_METHOD'] ?? 'GET',
            $_SERVER['REQUEST_URI'] ?? '/',
            $headers,
            (string) file_get_contents('php://input'),
            $_SERVER['REMOTE_ADDR'] ?? '',
        );
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function getUri(): string
    {
        return $this->uri;
    }

    public function getPath(): string
    {
        return parse_url($this->uri, PHP_URL_PATH) ?: '/';
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getRawBody(): string
    {
        return $this->rawBody;
    }

    public function getIp(): string
    {
        return $this->ip;
    }

    /**
     * @return array<string, mixed>|null null, если тело запроса не JSON-объект
     */
    public function getPayload(): ?array
    {
        return $this->payload;
    }

    public function getType(): ?string
    {
        $type = $this->payload['type'] ?? null;

        return is_string($type) ? $type : null;
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }
}
