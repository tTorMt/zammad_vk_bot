<?php

declare(strict_types=1);

namespace ZammadVkBot;

use ZammadVkBot\helpers\RequestParser;
use ZammadVkBot\Vk\VkWebhookHandler;
use ZammadVkBot\Vk\WebhookLog;
use ZammadVkBot\Zammad\ZammadWebhookHandler;

final class App
{
    public function __construct(
        private readonly RequestParser $request,
    ) {
    }

    public function run(): void
    {
        switch ($this->request->getPath()) {
            case '/webhook/vk':
                $this->handleVkWebhook();
                break;

            case '/webhook/zammad':
                $this->handleZammadWebhook();
                break;

            default:
                $this->respond(404, 'not found');
        }
    }

    private function handleVkWebhook(): void
    {
        $status = 200;
        $body = 'ok';

        try {
            $payload = $this->request->getPayload();
            $type = $this->request->getType();

            if (!$this->request->isPost() || $payload === null || $type === null) {
                $status = 400;
                $body = 'fail';
            } else {
                $handler = new VkWebhookHandler();

                if ($type === 'confirmation') {
                    $body = $handler->handleConfirmation();
                } elseif (!$handler->verifySecret($payload)) {
                    $status = 403;
                    $body = 'fail';
                } elseif ($type === 'message_new') {
                    $handler->handleMessageNew($payload);
                }
            }
        } catch (\Throwable $e) {
            $status = 500;
            $body = 'fail';
            $this->logError($e);
        }

        $this->logWebhookRequest($status, $body);
        $this->respond($status, $body);
    }

    private function handleZammadWebhook(): void
    {
        $status = 200;
        $body = 'ok';

        try {
            $payload = $this->request->getPayload();

            if (!$this->request->isPost() || $payload === null) {
                $status = 400;
                $body = 'fail';
            } else {
                $handler = new ZammadWebhookHandler();

                if (!$handler->verifyToken($this->request->getHeaders()['Authorization'] ?? null)
                    || !$handler->verifySignature($this->request->getRawBody(), $this->request->getHeaders()['X-Hub-Signature'] ?? null)
                ) {
                    $status = 403;
                    $body = 'fail';
                } else {
                    $handler->handle($payload);
                }
            }
        } catch (\Throwable $e) {
            $status = 500;
            $body = 'fail';
            $this->logError($e, WebhookLog::ZAMMAD_ERROR_FILE);
        }

        $this->logWebhookRequest($status, $body, WebhookLog::ZAMMAD_FILE);
        $this->respond($status, $body);
    }

    private function respond(int $status, string $body): void
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $body;
    }

    /**
     * @param string $logFile журнал запросов источника (VK или Zammad)
     */
    private function logWebhookRequest(int $status, string $body, string $logFile = WebhookLog::FILE): void
    {
        $context = [
            'ip' => $this->request->getIp(),
            'method' => $this->request->getMethod(),
            'uri' => $this->request->getUri(),
            'headers' => $this->request->getHeaders(),
        ];

        if ($logFile === WebhookLog::FILE) {
            $context['type'] = $this->request->getType();
        }

        $context += [
            'body' => $this->request->getPayload() ?? $this->request->getRawBody(),
            'response_status' => $status,
            'response_body' => $body,
        ];

        WebhookLog::write('request', $context, $logFile);
    }

    /**
     * @param string $logFile журнал ошибок источника (VK или Zammad)
     */
    private function logError(\Throwable $e, string $logFile = WebhookLog::ERROR_FILE): void
    {
        WebhookLog::writeError($e, [
            'method' => $this->request->getMethod(),
            'uri' => $this->request->getUri(),
            'ip' => $this->request->getIp(),
        ], $logFile);
    }
}
