<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk;

final class VkApiException extends \RuntimeException
{
    /** Коды VK, означающие, что получатель не найден / удалён. */
    private const USER_NOT_FOUND_CODES = [18, 104, 936];

    public function isUserNotFound(): bool
    {
        if (in_array($this->getCode(), self::USER_NOT_FOUND_CODES, true)) {
            return true;
        }

        return (bool) preg_match(
            '/user\s+(?:not\s+found|was\s+deleted|deleted)|contact\s+not\s+found|пользователь.*(?:не\s+найден|удал[её]н)/iu',
            $this->getMessage(),
        );
    }
}
