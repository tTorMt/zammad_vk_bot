<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk\models;

final class VkSentMessage
{
    private int $peerId = 0;
    private int $messageId = 0;
    private int $conversationMessageId = 0;
    private int $randomId = 0;

    /**
     * @param array<string, mixed> $data элемент ответа messages.send с peer_ids
     */
    public static function fromArray(array $data): self
    {
        return (new self())
            ->setPeerId((int) ($data['peer_id'] ?? 0))
            ->setMessageId((int) ($data['message_id'] ?? 0))
            ->setConversationMessageId((int) ($data['conversation_message_id'] ?? 0));
    }

    public function getPeerId(): int
    {
        return $this->peerId;
    }

    public function setPeerId(int $peerId): self
    {
        $this->peerId = $peerId;

        return $this;
    }

    public function getMessageId(): int
    {
        return $this->messageId;
    }

    public function setMessageId(int $messageId): self
    {
        $this->messageId = $messageId;

        return $this;
    }

    public function getConversationMessageId(): int
    {
        return $this->conversationMessageId;
    }

    public function setConversationMessageId(int $conversationMessageId): self
    {
        $this->conversationMessageId = $conversationMessageId;

        return $this;
    }

    public function getRandomId(): int
    {
        return $this->randomId;
    }

    public function setRandomId(int $randomId): self
    {
        $this->randomId = $randomId;

        return $this;
    }
}
