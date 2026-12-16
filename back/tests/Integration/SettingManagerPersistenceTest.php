<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\SettingWriteParticipant;
use Doctrine\DBAL\Connection;
use SymSvel\Module\Settings\Service\SettingOnboarding;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

/** Real SettingManager/Repository round-trips through Doctrine and SQLite. */
final class SettingManagerPersistenceTest extends TestCase
{
    private function services(iterable $participants=[]): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite is required for Settings integration tests.');
        }

        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__, 2).'/src/Entity'],
            isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $entityManager = new EntityManager(
            DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]),
            $config,
        );
        (new SchemaTool($entityManager))->createSchema([$entityManager->getClassMetadata(Setting::class)]);

        $doctrineRegistry = $this->createMock(ManagerRegistry::class);
        $doctrineRegistry->method('getManagerForClass')->with(Setting::class)->willReturn($entityManager);

        $provider = new class implements SettingDefinitionProviderInterface {
            public function definitions(): iterable
            {
                yield new SettingDefinition('application.name', 'Name', required: true, blocking: true);
                yield new SettingDefinition('brevo.api_key', 'API key', required: true, secret: true);
                yield new SettingDefinition('feature.enabled', 'Enabled', type: 'boolean');
                yield new SettingDefinition('example.policy','Policy',required:true,editable:false,defaultValue:'default',moduleManaged:true);
                yield new SettingDefinition('mails.transport', 'Transport', type: 'choice',
                    choices: ['mailpit' => 'Mailpit', 'smtp4dev' => 'smtp4dev']);
            }
        };

        $registry = new SettingRegistry([$provider]);
        $repository = new SettingRepository($doctrineRegistry);
        $cipher = new SettingSecretCipher('settings-test-secret');
        return [
            $entityManager,
            new SettingManager($registry, $repository, $entityManager, $cipher,$participants),
            $repository,
            $cipher,
        ];
    }

    public function testRuntimeParticipantOwnsFlushAndRollbackWithoutReplayingStagedWrites(): void
    {
        $participant = new class implements SettingWriteParticipant {
            public bool $fail=false;
            public array $calls=[];
            public function supports(array $keys): bool {return in_array('feature.enabled',$keys,true);}
            public function write(Connection $connection,array $keys,callable $write): void
            {
                $this->calls[]=$keys;
                $connection->transactional(function () use ($write): void {
                    $write();
                    if ($this->fail) throw new \DomainException('test.rollback');
                });
            }
        };
        [$em,$settings]=$this->services([$participant]);
        try {
            $settings->set('application.name','Name');
            $settings->flush();
            self::assertSame([],$participant->calls);
            $settings->set('feature.enabled',false);
            $settings->flush();
            self::assertSame([['feature.enabled']],$participant->calls);
            $participant->fail=true;
            $settings->set('feature.enabled',true);
            $settings->set('application.name','Changed');
            try {
                $settings->flush();
                self::fail('Coordinated write must roll back.');
            } catch (\DomainException $error) {
                self::assertSame('test.rollback',$error->getMessage());
            }
            self::assertSame('0',$settings->get('feature.enabled'));
            self::assertSame('Name',$settings->get('application.name'));
            self::assertSame(['application.name','feature.enabled'],$participant->calls[1]);
            $settings->flush();
            self::assertCount(2,$participant->calls);
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testPersistsAndReadsSettingsAfterClearingEntityManager(): void
    {
        [$entityManager, $settings] = $this->services();
        try {
            $settings->set('application.name', '  SymSvel  ');
            $settings->set('feature.enabled', false);
            $settings->flush();
            $entityManager->clear();

            self::assertSame('SymSvel', $settings->get('application.name'));
            self::assertSame('0', $settings->get('feature.enabled'));

            $settings->set('feature.enabled', null);
            $settings->flush();
            $entityManager->clear();
            self::assertNull($settings->get('feature.enabled'));
        } finally {
            $entityManager->getConnection()->close();
        }
    }

    public function testCurrentValuesBypassManagedEntitiesAndRequireSynchronizedRowsForLock(): void
    {
        [$entityManager, $settings] = $this->services();
        $db = $entityManager->getConnection();
        try {
            $settings->set('application.name', 'Old');
            $settings->set('feature.enabled', false);
            $settings->set('brevo.api_key', 'secret-value');
            $settings->flush();
            self::assertSame('Old', $settings->get('application.name'));
            $db->update('symsvel_settings', ['value' => 'New'], ['setting_key' => 'application.name']);
            self::assertSame(['application.name' => 'New', 'brevo.api_key' => 'secret-value', 'feature.enabled' => '0'],
                $settings->currentValues(['feature.enabled', 'application.name', 'brevo.api_key']));
            self::assertSame(['mails.transport' => null], $settings->currentValues(['mails.transport']));
            try {
                $settings->currentValues(['application.name'], true);
                self::fail('Lock must require the caller transaction.');
            } catch (\LogicException) {
                self::assertFalse($db->isTransactionActive());
            }
            $db->beginTransaction();
            self::assertSame(['application.name' => 'New'], $settings->currentValues(['application.name'], true));
            try {
                $settings->currentValues(['mails.transport'], true);
                self::fail('An unsynchronized setting must not be used as a locked policy.');
            } catch (\DomainException) {
                self::assertTrue($db->isTransactionActive());
            }
            $db->rollBack();
        } finally {
            if ($db->isTransactionActive()) $db->rollBack();
            $db->close();
        }
    }

    public function testModuleManagedReplacementUsesFreshLockedValueAndRejectsStaleRevision(): void
    {
        [$em,$settings] = $this->services();
        $key = 'example.policy';
        $db = $em->getConnection();
        try {
            $settings->set($key,'original');
            $settings->flush();
            self::assertSame('original',$settings->get($key));
            $initial = $settings->currentSnapshot([$key]);
            // Emulate another committed writer while the old entity is managed.
            $db->executeStatement('UPDATE symsvel_settings SET '.$db->quoteIdentifier('value').' = ?, value_revision = ? WHERE setting_key = ?',
                ['other',bin2hex(random_bytes(16)),$key]);
            $other = $settings->currentSnapshot([$key]);
            self::assertNotSame($initial['revision'],$other['revision']);
            try {
                $settings->replaceModuleManaged($key,'stale',$initial['revision']);
                self::fail('Stale replacement must fail.');
            } catch (\DomainException $error) {
                self::assertSame('settings.module_managed.conflict',$error->getMessage());
            }
            // Returning to the stale in-memory value must actually write it.
            $result = $settings->replaceModuleManaged($key,'original',$other['revision']);
            self::assertSame('original',$result['values'][$key]);
            self::assertNotSame($other['revision'],$result['revision']);
            self::assertSame($result,$settings->currentSnapshot([$key]));
            self::assertSame($result,$settings->replaceModuleManaged($key,'original',$result['revision']));
            try {
                $settings->replaceModuleManaged('application.name','bypass',$result['revision']);
                self::fail('Ordinary parameter cannot use module-owned replacement.');
            } catch (\InvalidArgumentException) {
                self::assertSame($result,$settings->currentSnapshot([$key]));
            }
            self::assertFalse($db->isTransactionActive());
        } finally {
            $db->close();
        }
    }

    public function testChoiceAcceptsOnlyDeclaredValuesAndPreservesStoredValueOnError(): void
    {
        [$entityManager, $settings] = $this->services();
        try {
            $settings->set('mails.transport', 'mailpit');
            $settings->flush();
            $entityManager->clear();
            self::assertSame('mailpit', $settings->get('mails.transport'));
            try {
                $settings->set('mails.transport', 'attacker-supplied');
                self::fail('Unknown transport must not be persisted.');
            } catch (\InvalidArgumentException) {
                self::assertSame('mailpit', $settings->get('mails.transport'));
            }
            $settings->set('mails.transport', 'smtp4dev');
            $settings->flush();
            $entityManager->clear();
            self::assertSame('smtp4dev', $settings->get('mails.transport'));
        } finally {
            $entityManager->getConnection()->close();
        }
    }

    public function testEncryptsSecretsAtRestAndDecryptsAfterReload(): void
    {
        [$entityManager, $settings, $repository, $cipher] = $this->services();
        try {
            $settings->set('brevo.api_key', 'token-123');
            $settings->flush();
            $entityManager->clear();

            $stored = $repository->findOneBy(['key' => 'brevo.api_key']);
            self::assertInstanceOf(Setting::class, $stored);
            self::assertNotSame('token-123', $stored->getValue());
            self::assertSame('token-123', $cipher->decrypt((string) $stored->getValue()));
            self::assertSame('token-123', $settings->get('brevo.api_key'));
        } finally {
            $entityManager->getConnection()->close();
        }
    }

    public function testOnboardingRecalculatesBlockingAndPendingFromDatabase(): void
    {
        [$entityManager, $settings] = $this->services();
        try {
            $onboarding = new SettingOnboarding($settings);
            self::assertSame([
                'complete' => false,
                'missing' => ['application.name'],
                'pending' => ['brevo.api_key'],
            ], $onboarding->status());

            $settings->set('application.name', 'SymSvel');
            $settings->flush();
            $entityManager->clear();

            self::assertSame([
                'complete' => true,
                'missing' => [],
                'pending' => ['brevo.api_key'],
            ], $onboarding->status());

            $settings->set('brevo.api_key', 'token-123');
            $settings->flush();
            $entityManager->clear();

            self::assertSame([
                'complete' => true,
                'missing' => [],
                'pending' => [],
            ], $onboarding->status());
        } finally {
            $entityManager->getConnection()->close();
        }
    }

    public function testRejectsUnknownKeyWithoutWritingToDatabase(): void
    {
        [$entityManager, $settings, $repository] = $this->services();
        try {
            try {
                $settings->set('unknown.key', 'value');
                self::fail('Unknown setting should be rejected.');
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString('unknown.key', $exception->getMessage());
            }
            self::assertSame([], $repository->findAll());
        } finally {
            $entityManager->getConnection()->close();
        }
    }
    public function testRepeatedWritesBeforeFlushReuseSingleEntity(): void
    {
        [$entityManager, $settings, $repository] = $this->services();
        try {
            $settings->set('application.name', 'First');
            $settings->set('application.name', 'Second');
            self::assertSame('Second', $settings->get('application.name'));
            $settings->flush();
            $entityManager->clear();

            self::assertCount(1, $repository->findAll());
            self::assertSame('Second', $settings->get('application.name'));

            $settings->set('application.name', 'Third');
            $settings->flush();
            $entityManager->clear();

            self::assertCount(1, $repository->findAll());
            self::assertSame('Third', $settings->get('application.name'));
        } finally {
            $entityManager->getConnection()->close();
        }
    }

    public function testRepeatedSecretWritesBeforeFlushStoreOnlyLatestEncryptedValue(): void
    {
        [$entityManager, $settings, $repository] = $this->services();
        try {
            $settings->set('brevo.api_key', 'old-token');
            $settings->set('brevo.api_key', 'new-token');
            self::assertSame('new-token', $settings->get('brevo.api_key'));
            $settings->flush();
            $entityManager->clear();

            self::assertCount(1, $repository->findAll());
            self::assertSame('new-token', $settings->get('brevo.api_key'));
            self::assertNotSame('new-token', $repository->findOneBy(['key' => 'brevo.api_key'])?->getValue());
        } finally {
            $entityManager->getConnection()->close();
        }
    }


    public function testSnapshotRejectsMissingRowsAndNeverRevivesPreviousRevision(): void
    {
        [$em, $settings] = $this->services();
        $db = $em->getConnection();
        try {
            $settings->set('feature.enabled', true);
            $settings->set('brevo.api_key', 'token-123');
            $settings->flush();
            $keys = ['feature.enabled', 'brevo.api_key'];
            $initial = $settings->currentSnapshot($keys);
            self::assertSame(['brevo.api_key' => 'token-123', 'feature.enabled' => '1'], $initial['values']);
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $initial['revision']);
            self::assertSame($initial, $settings->currentSnapshot(array_reverse($keys)));
            $settings->set('feature.enabled', false);
            // Unflushed state is not a committed snapshot.
            self::assertSame($initial, $settings->currentSnapshot($keys));
            $settings->flush();
            $disabled = $settings->currentSnapshot($keys);
            self::assertNotSame($initial['revision'], $disabled['revision']);
            $settings->set('feature.enabled', true);
            $settings->flush();
            $restored = $settings->currentSnapshot($keys);
            self::assertSame($initial['values'], $restored['values']);
            self::assertNotSame($initial['revision'], $restored['revision']);
            $settings->set('feature.enabled', true);
            $settings->flush();
            self::assertSame($restored, $settings->currentSnapshot($keys));
            $db->transactional(function () use ($settings, $keys, $restored): void {
                self::assertSame($restored, $settings->currentSnapshot($keys, true));
            });
            // A legacy row with no marker remains readable and changes on its next mutation.
            $db->update('symsvel_settings', ['value_revision' => null], ['setting_key' => 'feature.enabled']);
            $em->clear();
            $legacy = $settings->currentSnapshot($keys);
            $settings->set('feature.enabled', false);
            $settings->flush();
            self::assertNotSame($legacy['revision'], $settings->currentSnapshot($keys)['revision']);
            $this->expectException(\DomainException::class);
            $settings->currentSnapshot(['mails.transport']);
        } finally {
            $db->close();
        }
    }
}
