<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use ZammadVkBot\helpers\RequestParser;
use ZammadVkBot\Vk\VkWebhookHandler;
use ZammadVkBot\Vk\WebhookLog;
use ZammadVkBot\Zammad\ZammadWebhookHandler;

function respond(int $status, string $body): void
{
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    echo $body;
}

$request = RequestParser::fromGlobals();

switch ($request->getPath()) {
    case '/webhook/vk':
        $status = 200;
        $body = 'ok';

        try {
            $payload = $request->getPayload();
            $type = $request->getType();

            if (!$request->isPost() || $payload === null || $type === null) {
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
            WebhookLog::writeError($e, [
                'method' => $request->getMethod(),
                'uri' => $request->getUri(),
                'ip' => $request->getIp(),
            ]);
        }

        WebhookLog::write('request', [
            'ip' => $request->getIp(),
            'method' => $request->getMethod(),
            'uri' => $request->getUri(),
            'headers' => $request->getHeaders(),
            'type' => $request->getType(),
            'body' => $request->getPayload() ?? $request->getRawBody(),
            'response_status' => $status,
            'response_body' => $body,
        ]);

        respond($status, $body);
        break;

    case '/webhook/zammad':
        $status = 200;
        $body = 'ok';

        try {
            $payload = $request->getPayload();

            if (!$request->isPost() || $payload === null) {
                $status = 400;
                $body = 'fail';
            } else {
                $handler = new ZammadWebhookHandler();

                if (!$handler->verifyToken($request->getHeaders()['Authorization'] ?? null)
                    || !$handler->verifySignature($request->getRawBody(), $request->getHeaders()['X-Hub-Signature'] ?? null)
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
            WebhookLog::writeError($e, [
                'method' => $request->getMethod(),
                'uri' => $request->getUri(),
                'ip' => $request->getIp(),
            ], WebhookLog::ZAMMAD_ERROR_FILE);
        }

        WebhookLog::write('request', [
            'ip' => $request->getIp(),
            'method' => $request->getMethod(),
            'uri' => $request->getUri(),
            'headers' => $request->getHeaders(),
            'body' => $request->getPayload() ?? $request->getRawBody(),
            'response_status' => $status,
            'response_body' => $body,
        ], WebhookLog::ZAMMAD_FILE);

        respond($status, $body);
        break;

    default:
        respond(404, 'not found');
}
