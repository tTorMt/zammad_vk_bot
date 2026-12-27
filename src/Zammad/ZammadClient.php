<?php

declare(strict_types=1);

namespace ZammadVkBot\Zammad;

/**
 * Мокап клиента Zammad: запросов не делает, возвращает случайные id.
 * Все ошибки клиента должны выбрасываться как ZammadException, повторы запросов будут внутри клиента.
 */
class ZammadClient
{
    /**
     * @throws ZammadException
     */
    public function createTicket(int $vkUserId): int
    {
        return random_int(1, 2000000000);
    }

    /**
     * @throws ZammadException
     */
    public function createArticle(int $ticketId, string $body): int
    {
        return random_int(1, 2000000000);
    }
}
