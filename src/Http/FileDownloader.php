<?php

declare(strict_types=1);

namespace ZammadVkBot\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

/**
 * Скачивание файлов по URL во временные файлы.
 *
 * Клиент Guzzle не знает ни о каких токенах: токен VK к скачиванию не подмешивается.
 * Для защищённых файлов Zammad вызывающий код может передать заголовки явно.
 * Тело ответа пишется на диск (sink), размер проверяется по Content-Length до начала
 * загрузки и по ходу скачивания (в обёртке sink).
 */
final class FileDownloader
{
    public const TIMEOUT = 600;
    public const CONNECT_TIMEOUT = 30;
    public const MAX_REDIRECTS = 5;

    private const FILENAME_LENGTH = 150;

    private Client $http;

    public function __construct(?Client $http = null, private readonly ?string $tempDir = null)
    {
        $this->http = $http ?? new Client();
    }

    /**
     * Проверяет доступность файла по ссылке запросом HEAD (редиректы отслеживаются).
     *
     * @param array<string, string> $headers дополнительные заголовки (например, авторизация Zammad)
     */
    public function isAvailable(string $url, array $headers = []): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        try {
            $response = $this->http->request('HEAD', $url, $this->baseOptions($headers) + ['http_errors' => false]);
        } catch (GuzzleException) {
            return false;
        }

        $status = $response->getStatusCode();
        if ($status === 200) {
            return true;
        }
        if (!in_array($status, [405, 418, 501], true)) {
            return false;
        }

        // Некоторые CDN (например, стикеры VK) отвечают на HEAD 418, но отдают файл по GET
        try {
            $response = $this->http->request('GET', $url, $this->baseOptions() + [
                'http_errors' => false,
                'stream' => true,
                'headers' => $headers + ['Range' => 'bytes=0-0'],
            ]);
            $status = $response->getStatusCode();
            $response->getBody()->close();
        } catch (GuzzleException) {
            return false;
        }

        return $status >= 200 && $status < 300;
    }

    /**
     * Размер файла по Content-Length ответа на HEAD; null, если сервер его не сообщил.
     *
     * @param array<string, string> $headers дополнительные заголовки
     */
    public function probeSize(string $url, array $headers = []): ?int
    {
        try {
            $response = $this->http->request('HEAD', $url, $this->baseOptions($headers) + ['http_errors' => false]);
        } catch (GuzzleException) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            return null;
        }

        return self::contentLength($response);
    }

    /**
     * @param int $maxBytes максимальный размер файла в байтах
     * @param array<string, string> $headers дополнительные заголовки (например, авторизация Zammad)
     * @throws FileDownloadException если не удалось скачать или файл больше $maxBytes; временный файл при этом удаляется
     */
    public function download(string $url, int $maxBytes, string $filename, ?string $mimeHint = null, array $headers = []): DownloadedFile
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new FileDownloadException('Недопустимый адрес файла');
        }

        $path = tempnam($this->tempDir ?? sys_get_temp_dir(), 'vkfile_');
        if ($path === false) {
            throw new FileDownloadException('Не удалось создать временный файл');
        }

        $target = null;
        try {
            $handle = Utils::tryFopen($path, 'w+b');
            $target = Utils::streamFor($handle);
            $written = 0;
            $sink = FnStream::decorate($target, [
                'write' => static function (string $chunk) use ($target, &$written, $maxBytes): int {
                    $written += strlen($chunk);
                    if ($written > $maxBytes) {
                        throw new FileTooLargeException(sprintf('Файл больше лимита %d байт', $maxBytes));
                    }

                    return $target->write($chunk);
                },
            ]);

            $response = $this->http->request('GET', $url, $this->baseOptions($headers) + [
                'sink' => $sink,
                'http_errors' => false,
                'on_headers' => static function (ResponseInterface $response) use ($handle, &$written, $maxBytes): void {
                    // вызывается и для редиректов: тело промежуточного ответа в файле остаться не должно
                    ftruncate($handle, 0);
                    rewind($handle);
                    $written = 0;

                    $status = $response->getStatusCode();
                    if ($status >= 300 && $status < 400) {
                        return;
                    }
                    if ($status !== 200) {
                        throw new FileDownloadException('HTTP ' . $status);
                    }
                    $length = self::contentLength($response);
                    if ($length !== null && $length > $maxBytes) {
                        throw new FileTooLargeException(sprintf('Размер файла %d байт больше лимита %d байт', $length, $maxBytes), $length);
                    }
                },
            ]);
            $target->close();

            clearstatcache(true, $path);
            $size = (int) filesize($path);
            if ($size === 0) {
                throw new FileDownloadException('Получен пустой файл');
            }

            return new DownloadedFile($path, self::safeFilename($filename), $this->detectMime($response, $path, $mimeHint), $size);
        } catch (\Throwable $e) {
            $target?->close();
            @unlink($path);

            throw self::unwrap($e);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function baseOptions(array $headers = []): array
    {
        $options = [
            'connect_timeout' => self::CONNECT_TIMEOUT,
            'timeout' => self::TIMEOUT,
            'decode_content' => false,
            'allow_redirects' => ['max' => self::MAX_REDIRECTS, 'protocols' => ['http', 'https']],
        ];
        if ($headers !== []) {
            $options['headers'] = $headers;
        }

        return $options;
    }

    private static function contentLength(ResponseInterface $response): ?int
    {
        $value = $response->getHeaderLine('Content-Length');

        return ctype_digit($value) ? (int) $value : null;
    }

    private function detectMime(ResponseInterface $response, string $path, ?string $hint): string
    {
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        if ($type !== '' && $type !== 'application/octet-stream' && $type !== 'binary/octet-stream') {
            return $type;
        }
        if ($hint !== null && $hint !== '') {
            return $hint;
        }

        return (string) (@mime_content_type($path) ?: 'application/octet-stream');
    }

    private static function safeFilename(string $filename): string
    {
        $filename = trim((string) preg_replace('/[\x00-\x1f\x7f\\\\\/:*?"<>|]+/u', '_', $filename));

        return $filename === '' ? 'file' : mb_substr($filename, 0, self::FILENAME_LENGTH);
    }

    private static function unwrap(\Throwable $e): FileDownloadException
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof FileDownloadException) {
                return $current;
            }
        }

        return new FileDownloadException('Ошибка скачивания: ' . $e->getMessage(), 0, $e);
    }
}
