<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Entity;

use Doctrine\ORM\Mapping as ORM;
use SymSvel\Module\Settings\Repository\SettingRepository;

#[ORM\Entity(repositoryClass: SettingRepository::class)]
#[ORM\Table(name: 'symsvel_settings')]
#[ORM\UniqueConstraint(name: 'uniq_symsvel_settings_key', columns: ['setting_key'])]
class Setting
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(name: 'setting_key', length: 190)]
    private string $key;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $value = null;

    /** Opaque mutation marker; nullable for rows predating the additive migration. */
    #[ORM\Column(name: 'value_revision', length: 32, nullable: true)]
    private ?string $valueRevision = null;

    public function __construct(string $key)
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 190) {
            throw new \InvalidArgumentException('Invalid setting key.');
        }
        $this->key = $key;
        $this->valueRevision = bin2hex(random_bytes(16));
    }

    public function getId(): ?int { return $this->id; }
    public function getKey(): string { return $this->key; }
    public function getValue(): ?string { return $this->value; }

    public function setValue(?string $value): void
    {
        if ($this->value !== $value) {
            $this->valueRevision = bin2hex(random_bytes(16));
            $this->value = $value;
        }
    }
}
