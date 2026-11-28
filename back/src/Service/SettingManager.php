<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Service;

use Doctrine\ORM\EntityManagerInterface;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;

final class SettingManager
{
    /** @var array<string, Setting> New entities awaiting their first flush. */
    private array $pending = [];

    public function __construct(
        private SettingRegistry $registry,
        private SettingRepository $repository,
        private EntityManagerInterface $entityManager,
        private SettingSecretCipher $cipher,
    ) {}

    public function get(string $key): ?string
    {
        $definition = $this->registry->get($key);
        if ($definition === null) {
            throw new \InvalidArgumentException(sprintf('Unknown setting "%s".', $key));
        }
        if ($definition->forcedValue !== null) {
            return $definition->forcedValue;
        }
        $value = ($this->pending[$key] ?? $this->repository->findOneBy(['key' => $key]))?->getValue();
        return $value !== null && $definition->secret ? $this->cipher->decrypt($value) : ($value ?? $definition->defaultValue);
    }

    /**
     * Read persisted values directly, without ORM identity-map or pending writes.
     * The optional lock is for a caller's existing transaction: synchronized
     * rows are mandatory so the same rows can fence concurrent BO updates.
     *
     * @param list<string> $keys
     * @return array<string, ?string>
     */
    public function currentValues(array $keys, bool $lock = false): array
    {
        $definitions = [];
        foreach ($keys as $key) {
            if (!is_string($key) || ($definition = $this->registry->get($key)) === null) {
                throw new \InvalidArgumentException('Unknown setting in current-values request.');
            }
            $definitions[$key] = $definition;
        }
        if ($definitions === []) {
            return [];
        }
        ksort($definitions, SORT_STRING);
        $keys = array_keys($definitions);
        $db = $this->entityManager->getConnection();
        if ($lock && !$db->isTransactionActive()) {
            throw new \LogicException('Locking current settings requires an existing transaction.');
        }
        $types = [\Doctrine\DBAL\ArrayParameterType::STRING];
        $sql = 'SELECT setting_key, '.$db->quoteIdentifier('value').' FROM symsvel_settings WHERE setting_key IN (?) ORDER BY setting_key';
        if ($lock) {
            if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                $db->executeStatement('UPDATE symsvel_settings SET setting_key = setting_key WHERE setting_key IN (?)', [$keys], $types);
            } else {
                $sql .= ' FOR UPDATE';
            }
        }
        $rows = $db->fetchAllKeyValue($sql, [$keys], $types);
        $values = [];
        foreach ($definitions as $key => $definition) {
            if ($lock && !array_key_exists($key, $rows)) {
                throw new \DomainException('Setting is not synchronized: '.$key);
            }
            $value = $definition->forcedValue ?? $rows[$key] ?? $definition->defaultValue;
            $values[$key] = $value !== null && $definition->secret ? $this->cipher->decrypt($value) : $value;
        }
        return $values;
    }

    public function set(string $key, mixed $value): void
    {
        $definition = $this->registry->get($key);
        if ($definition === null) {
            throw new \InvalidArgumentException(sprintf('Unknown setting "%s".', $key));
        }
        $normalized = $this->normalize($definition, $value);
        if ($definition->forcedValue !== null && $normalized !== $definition->forcedValue) {
            throw new \InvalidArgumentException('Setting value is enforced by its module.');
        }
        $setting = $this->pending[$key] ?? $this->repository->findOneBy(['key' => $key]);
        if ($setting === null) {
            $setting = new Setting($key);
            $this->pending[$key] = $setting;
        }
        $setting->setValue($normalized !== null && $definition->secret ? $this->cipher->encrypt($normalized) : $normalized);
        $this->entityManager->persist($setting);
    }

    /** @return list<SettingDefinition> */
    public function missingRequired(): array
    {
        $stored = $this->repository->indexed();
        return array_values(array_filter(
            $this->registry->all(),
            static fn (SettingDefinition $definition): bool => $definition->required
                && trim((string) ($definition->forcedValue ?? ($stored[$definition->key] ?? null)?->getValue() ?? $definition->defaultValue ?? '')) === '',
        ));
    }

    /** @return list<SettingDefinition> */
    public function missingBlocking(): array
    {
        return array_values(array_filter($this->missingRequired(), static fn (SettingDefinition $definition): bool => $definition->blocking));
    }

    /** @return list<SettingDefinition> */
    public function missingNonBlocking(): array
    {
        return array_values(array_filter($this->missingRequired(), static fn (SettingDefinition $definition): bool => !$definition->blocking));
    }

    public function isComplete(): bool { return $this->missingBlocking() === []; }
    public function flush(): void
    {
        $this->entityManager->flush();
        $this->pending = [];
    }

    private function normalize(SettingDefinition $definition, mixed $value): ?string
    {
        if ($value !== null && !is_scalar($value)) {
            throw new \InvalidArgumentException('Invalid setting value.');
        }
        $value = is_bool($value) ? ($value ? '1' : '0') : ($value === null ? '' : trim((string) $value));
        if ($definition->required && $value === '') {
            throw new \InvalidArgumentException(sprintf('%s is required.', $definition->label));
        }
        if ($definition->type === 'boolean' && $value !== '' && !in_array($value, ['0', '1'], true)) {
            throw new \InvalidArgumentException('Boolean settings accept only 0 or 1.');
        }
        if ($definition->type === 'email' && $value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            throw new \InvalidArgumentException(sprintf('%s must be a valid email.', $definition->label));
        }
        if ($definition->type === 'choice' && $value !== '' && !array_key_exists($value, $definition->choices)) {
            throw new \InvalidArgumentException('Unknown setting choice.');
        }
        if ($definition->type === 'url' && $value !== '' && filter_var($value, FILTER_VALIDATE_URL) === false) {
            throw new \InvalidArgumentException(sprintf('%s must be a valid URL.', $definition->label));
        }
        return $value === '' ? null : $value;
    }
}
