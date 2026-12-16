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

    /** @var array<string,true> Keys staged through set(), including existing rows. */
    private array $stagedKeys = [];

    public function __construct(
        private SettingRegistry $registry,
        private SettingRepository $repository,
        private EntityManagerInterface $entityManager,
        private SettingSecretCipher $cipher,
        /** @var iterable<SettingWriteParticipant> */
        private iterable $writeParticipants = [],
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
        return $this->readCurrent($keys, $lock, false)['values'];
    }

    /**
     * Atomic persisted snapshot for revocable security decisions. The revision
     * changes on a committed value mutation, even when an old value is restored.
     * Every requested row must exist. No secret or setting value in the revision.
     *
     * @param list<string> $keys
     * @return array{values: array<string, ?string>, revision: string}
     */
    public function currentSnapshot(array $keys, bool $lock = false): array
    {
        return $this->readCurrent($keys, $lock, true);
    }

    /** @return array{values: array<string, ?string>, revision: string} */
    private function readCurrent(array $keys, bool $lock, bool $withRevision): array
    {
        $definitions = [];
        foreach ($keys as $key) {
            if (!is_string($key) || ($definition = $this->registry->get($key)) === null) {
                throw new \InvalidArgumentException('Unknown setting in current-values request.');
            }
            $definitions[$key] = $definition;
        }
        if ($definitions === []) {
            return ['values' => [], 'revision' => hash('sha256', '[]')];
        }
        ksort($definitions, SORT_STRING);
        $keys = array_keys($definitions);
        $db = $this->entityManager->getConnection();
        if ($lock && !$db->isTransactionActive()) {
            throw new \LogicException('Locking current settings requires an existing transaction.');
        }
        $types = [\Doctrine\DBAL\ArrayParameterType::STRING];
        $sql = 'SELECT setting_key, '.$db->quoteIdentifier('value').' AS stored_value'
            .($withRevision ? ', id, value_revision' : '').' FROM symsvel_settings WHERE setting_key IN (?) ORDER BY setting_key';
        if ($lock) {
            if ($db->getDatabasePlatform() instanceof \Doctrine\DBAL\Platforms\SQLitePlatform) {
                $db->executeStatement('UPDATE symsvel_settings SET setting_key = setting_key WHERE setting_key IN (?)', [$keys], $types);
            } else {
                $sql .= ' FOR UPDATE';
            }
        }
        $rows = [];
        foreach ($db->fetchAllAssociative($sql, [$keys], $types) as $row) {
            $rows[$row['setting_key']] = $row;
        }
        $values = [];
        $revisions = [];
        foreach ($definitions as $key => $definition) {
            if (($lock || $withRevision) && !array_key_exists($key, $rows)) {
                throw new \DomainException('Setting is not synchronized: '.$key);
            }
            $row = $rows[$key] ?? [];
            $value = $definition->forcedValue ?? $row['stored_value'] ?? $definition->defaultValue;
            $values[$key] = $value !== null && $definition->secret ? $this->cipher->decrypt($value) : $value;
            if ($withRevision) {
                $revision = $row['value_revision'];
                if ($revision !== null && (!is_string($revision) || !preg_match('/^[a-f0-9]{32}$/D', $revision))) {
                    throw new \DomainException('Invalid persisted setting revision: '.$key);
                }
                $revisions[$key] = [(string) $row['id'], $revision];
            }
        }
        return ['values' => $values, 'revision' => hash('sha256', json_encode($revisions, JSON_THROW_ON_ERROR))];
    }

    /**
     * Replace one synchronized module-managed parameter using its persisted revision.
     * The owner authorizes and validates the domain value before calling.
     * Independent operation: never use with staged SettingManager writes.
     *
     * @return array{values: array<string, ?string>, revision: string}
     */
    public function replaceModuleManaged(string $key, mixed $value, string $expectedRevision): array
    {
        $definition = $this->registry->get($key);
        if ($definition === null || !$definition->moduleManaged || $definition->forcedValue !== null
            || !preg_match('/\A[a-f0-9]{64}\z/D', $expectedRevision)) {
            throw new \InvalidArgumentException('Invalid module-managed setting replacement.');
        }
        $normalized = $this->normalize($definition, $value);
        $db = $this->entityManager->getConnection();
        if ($db->isTransactionActive() || !$db->isAutoCommit() || $this->pending !== [] || $this->stagedKeys !== []) {
            throw new \LogicException('Module-managed settings require an independent write.');
        }
        return $db->transactional(function () use ($key, $normalized, $definition, $expectedRevision, $db): array {
            $snapshot = $this->currentSnapshot([$key], true);
            if (!hash_equals($snapshot['revision'], $expectedRevision)) {
                throw new \DomainException('settings.module_managed.conflict');
            }
            // Refresh even a previously managed entity after acquiring the
            // persisted lock. Do not rely on an earlier ORM identity-map value.
            $setting = $this->repository->findOneBy(['key' => $key]);
            if ($setting === null) {
                throw new \DomainException('settings.module_managed.conflict');
            }
            $this->entityManager->refresh($setting);
            $stored = $normalized !== null && $definition->secret ? $this->cipher->encrypt($normalized) : $normalized;
            $setting->setValue($stored);
            $this->entityManager->flush();
            return $this->currentSnapshot([$key]);
        });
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
        $this->stagedKeys[$key] = true;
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
        $keys = array_keys($this->stagedKeys);
        sort($keys,SORT_STRING);
        $participant = null;
        try {
            foreach ($this->writeParticipants as $candidate) {
                if ($keys===[] || !$candidate->supports($keys)) continue;
                if ($participant!==null) throw new \LogicException('settings.write.conflicting_participants');
                $participant=$candidate;
            }
            if ($participant===null) {
                $this->entityManager->flush();
            } else {
                $called=false;
                $participant->write($this->entityManager->getConnection(),$keys,function () use (&$called): void {
                    if ($called) throw new \LogicException('settings.write.replayed');
                    $called=true;
                    $this->entityManager->flush();
                });
                if (!$called) throw new \LogicException('settings.write.not_executed');
            }
        } catch (\Throwable $error) {
            // A coordinated write may have rolled back after ORM flush, or
            // committed before a physical failure. Never retain stale entities
            // or silently replay the staged settings in a subsequent flush.
            $this->entityManager->clear();
            throw $error;
        } finally {
            $this->pending=[];
            $this->stagedKeys=[];
        }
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
