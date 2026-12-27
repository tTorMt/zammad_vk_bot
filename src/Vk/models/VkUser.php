<?php

declare(strict_types=1);

namespace ZammadVkBot\Vk\models;

final class VkUser
{
    private int $id = 0;
    private string $firstName = '';
    private string $lastName = '';

    /**
     * @param array<string, mixed> $data элемент ответа users.get
     */
    public static function fromArray(array $data): self
    {
        return (new self())
            ->setId((int) ($data['id'] ?? 0))
            ->setFirstName((string) ($data['first_name'] ?? ''))
            ->setLastName((string) ($data['last_name'] ?? ''));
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

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): self
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): self
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function getFullName(): string
    {
        return trim($this->firstName . ' ' . $this->lastName);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
        ];
    }
}
