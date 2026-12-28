<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk\models;

final class VkMessage
{
    private int $id = 0;
    private int $conversationMessageId = 0;
    private int $peerId = 0;
    private int $fromId = 0;
    private int $date = 0;
    private string $text = '';
    private bool $out = false;

    /** @var array<string, mixed> сообщение VK как пришло из API (attachments, fwd_messages, reply_message, geo и т. д.) */
    private array $data = [];

    /**
     * @param array<string, mixed> $data сообщение из messages.getHistory или object.message события message_new
     */
    public static function fromArray(array $data): self
    {
        return (new self())
            ->setId((int) ($data['id'] ?? 0))
            ->setConversationMessageId((int) ($data['conversation_message_id'] ?? 0))
            ->setPeerId((int) ($data['peer_id'] ?? 0))
            ->setFromId((int) ($data['from_id'] ?? 0))
            ->setDate((int) ($data['date'] ?? 0))
            ->setText((string) ($data['text'] ?? ''))
            ->setOut((bool) ($data['out'] ?? false))
            ->setData($data);
    }

    /**
     * @param string|null $json сообщение VK в JSON (vk_message.body)
     */
    public static function fromJson(?string $json): ?self
    {
        if ($json === null || $json === '') {
            return null;
        }
        $data = json_decode($json, true);

        return is_array($data) && isset($data['id']) ? self::fromArray($data) : null;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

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

    public function getPeerId(): int
    {
        return $this->peerId;
    }

    public function setPeerId(int $peerId): self
    {
        $this->peerId = $peerId;

        return $this;
    }

    public function getFromId(): int
    {
        return $this->fromId;
    }

    public function setFromId(int $fromId): self
    {
        $this->fromId = $fromId;

        return $this;
    }

    public function getDate(): int
    {
        return $this->date;
    }

    public function setDate(int $date): self
    {
        $this->date = $date;

        return $this;
    }

    public function getText(): string
    {
        return $this->text;
    }

    public function setText(string $text): self
    {
        $this->text = $text;

        return $this;
    }

    public function isOut(): bool
    {
        return $this->out;
    }

    public function setOut(bool $out): self
    {
        $this->out = $out;

        return $this;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): self
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Освобождает память, занятую вложениями и пересланными сообщениями.
     */
    public function clearAttachments(): self
    {
        unset($this->data['attachments'], $this->data['fwd_messages'], $this->data['reply_message']);

        return $this;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            ...$this->data,
            'id' => $this->id,
            'conversation_message_id' => $this->conversationMessageId,
            'peer_id' => $this->peerId,
            'from_id' => $this->fromId,
            'date' => $this->date,
            'text' => $this->text,
            'out' => $this->out ? 1 : 0,
        ];
    }
}
