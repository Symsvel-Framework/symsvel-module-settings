<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Connection;
use SymSvel\Module\Settings\Service\CommittedWriteIncomplete;
use SymSvel\Module\Settings\Service\SettingWriteParticipant;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Psr\Log\NullLogger;
use SymSvel\Module\Settings\Http\FunctionalMaintenanceSubscriber;
use SymSvel\Module\Acls\Access\BoAccessDecision;
use SymSvel\Module\Acls\Access\BoAccessGate;
use SymSvel\Module\Settings\Controller\BoSettingsController;
use SymSvel\Module\Settings\Entity\Setting;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\SettingDefinition;
use SymSvel\Module\Settings\Service\SettingDefinitionProviderInterface;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\NativeSettingsProvider;
use SymSvel\Module\Settings\Service\FunctionalMaintenance;
use SymSvel\Module\Settings\Service\SettingPresentation;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class BoSettingsControllerTest extends TestCase
{
    /** @return array{BoSettingsController, EntityManager, FunctionalMaintenance} */
    private function fixture(int $status = 200,iterable $participants=[]): array
    {
        if (!extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('pdo_sqlite required.');
        }
        $config = ORMSetup::createAttributeMetadataConfiguration(
            paths: [dirname(__DIR__, 2).'/src/Entity'], isDevMode: true,
        );
        $config->enableNativeLazyObjects(true);
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(Setting::class)]);
        $managerRegistry = $this->createMock(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->with(Setting::class)->willReturn($em);
        $provider = new class implements SettingDefinitionProviderInterface {
            public function definitions(): iterable
            {
                yield new SettingDefinition('mails.sender_email', 'Sender', group: 'mail', type: 'email');
                yield new SettingDefinition('mails.api_key', 'API key', group: 'mail', secret: true);
                yield new SettingDefinition('example.locked', 'Locked', type: 'boolean', editable: false, forcedValue: '1');
                yield new SettingDefinition('example.enabled', 'Enabled', type: 'boolean', required: true, defaultValue: '1');
                yield new SettingDefinition('example.policy', 'Policy', required: true, editable: false, defaultValue: 'internal-policy', moduleManaged: true);
            }
        };
        $registry = new SettingRegistry([$provider, new NativeSettingsProvider()]);
        $settings = new SettingManager(
            $registry, new SettingRepository($managerRegistry), $em,
            new SettingSecretCipher('settings-test-secret-for-bo'),$participants,
        );
        $gate = new class($status) implements BoAccessGate {
            public function __construct(private int $status) {}
            public function check(Request $request, string $resource, string $action): BoAccessDecision
            {
                if ($resource !== 'settings' || !in_array($action, ['list', 'update'], true)) {
                    throw new \LogicException('Unexpected permission');
                }
                return $this->status === 200
                    ? new BoAccessDecision(200, 1, 'ROLE_DEV')
                    : new BoAccessDecision($this->status);
            }
        };
        return [new BoSettingsController($gate, $settings, $registry, new SettingPresentation()), $em, new FunctionalMaintenance($settings)];
    }

    public function testReportsCommittedWriteWithoutReplayingOrLeakingCause(): void
    {
        $participant=new class implements SettingWriteParticipant {
            public int $calls=0;
            public function supports(array $keys): bool {return in_array('example.enabled',$keys,true);}
            public function write(Connection $connection,array $keys,callable $write): void
            {
                ++$this->calls;
                $connection->transactional($write);
                throw new CommittedWriteIncomplete(new \RuntimeException('private storage path'));
            }
        };
        [$controller,$em]=$this->fixture(200,[$participant]);
        try {
            $response=$controller->update(self::jsonRequest('/apibo/settings/example.enabled',['value'=>false]),'example.enabled');
            self::assertSame(503,$response->getStatusCode());
            self::assertSame(['error'=>['code'=>CommittedWriteIncomplete::CODE]],json_decode((string)$response->getContent(),true,8,JSON_THROW_ON_ERROR));
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $rows=array_column(json_decode((string)$controller->list(Request::create('/apibo/settings'))->getContent(),true,8,JSON_THROW_ON_ERROR)['data'],null,'key');
            self::assertSame('0',$rows['example.enabled']['value']);
            self::assertSame(1,$participant->calls);
        } finally {$em->getConnection()->close();}
    }

    public function testUpdatesValuesAndNeverExposesSecret(): void
    {
        [$controller, $em] = $this->fixture();
        try {
            $email = self::jsonRequest('/apibo/settings/mails.sender_email', ['value' => 'sender@example.test']);
            self::assertSame(200, $controller->update($email, 'mails.sender_email')->getStatusCode());
            $secret = self::jsonRequest('/apibo/settings/mails.api_key', ['value' => 'super-secret-token']);
            self::assertSame(200, $controller->update($secret, 'mails.api_key')->getStatusCode());
            $em->clear();
            $response = $controller->list(Request::create('/apibo/settings'));
            self::assertSame(200, $response->getStatusCode());
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            $body = (string) $response->getContent();
            self::assertStringContainsString('sender@example.test', $body);
            self::assertStringNotContainsString('super-secret-token', $body);
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR)['data'];
            self::assertTrue($data[1]['configured']);
            self::assertNull($data[1]['value']);
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testManagedValuesAreVisibleAndForcedWritesAreRefused(): void
    {
        [$controller, $em] = $this->fixture();
        try {
            $data = json_decode((string) $controller->list(Request::create('/apibo/settings'))->getContent(), true, 8, JSON_THROW_ON_ERROR)['data'];
            $indexed = array_column($data, null, 'key');
            self::assertSame('1', $indexed['example.locked']['value']);
            self::assertFalse($indexed['example.locked']['editable']);
            self::assertSame('1', $indexed['example.enabled']['value']);
            self::assertTrue($indexed['example.enabled']['editable']);
            self::assertSame(409, $controller->update(self::jsonRequest('/apibo/settings/example.locked', ['value' => false]), 'example.locked')->getStatusCode());
            self::assertSame(400, $controller->update(self::jsonRequest('/apibo/settings/example.enabled', ['value' => null]), 'example.enabled')->getStatusCode());
            self::assertSame(200, $controller->update(self::jsonRequest('/apibo/settings/example.enabled', ['value' => false]), 'example.enabled')->getStatusCode());
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testGenericApiCannotReadOrModifyModuleManagedPolicyEvenForDeveloper(): void
    {
        [$controller, $em] = $this->fixture();
        try {
            $response = $controller->list(Request::create('/apibo/settings'));
            self::assertSame(200,$response->getStatusCode());
            self::assertStringNotContainsString('example.policy',(string)$response->getContent());
            self::assertStringNotContainsString('internal-policy',(string)$response->getContent());
            $request = self::jsonRequest('/apibo/settings/example.policy',['value'=>'tampered']);
            self::assertSame(404,$controller->update($request,'example.policy')->getStatusCode());
            self::assertSame(0,(int)$em->getConnection()->fetchOne('SELECT COUNT(*) FROM symsvel_settings'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testUnauthorizedRequestsCannotReadOrModify(): void
    {
        [$controller, $em] = $this->fixture(403);
        try {
            self::assertSame(403, $controller->list(Request::create('/apibo/settings'))->getStatusCode());
            self::assertSame(403, $controller->update(
                self::jsonRequest('/apibo/settings/mails.sender_email', ['value' => 'changed@example.test']),
                'mails.sender_email',
            )->getStatusCode());
            self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM symsvel_settings'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testFunctionalMaintenanceDefaultsOffAndUsesPersistedBoolean(): void
    {
        [$controller, $em, $maintenance] = $this->fixture();
        $key = NativeSettingsProvider::MAINTENANCE_KEY;
        $path = '/apibo/settings/'.$key;
        try {
            self::assertFalse($maintenance->active());
            $indexed = array_column(json_decode((string) $controller->list(Request::create('/apibo/settings'))->getContent(), true, 8, JSON_THROW_ON_ERROR)['data'], null, 'key');
            self::assertSame('0', $indexed[$key]['value']);
            self::assertSame('boolean', $indexed[$key]['type']);
            self::assertSame('maintenance', $indexed[$key]['group']);
            self::assertFalse($indexed[$key]['public']);
            self::assertTrue($indexed[$key]['editable']);
            self::assertSame(200, $controller->update(self::jsonRequest($path, ['value' => true]), $key)->getStatusCode());
            $em->clear();
            self::assertTrue($maintenance->active());
            self::assertSame(400, $controller->update(self::jsonRequest($path, ['value' => 'invalid']), $key)->getStatusCode());
            self::assertTrue($maintenance->active());
            self::assertSame(200, $controller->update(self::jsonRequest($path, ['value' => false]), $key)->getStatusCode());
            self::assertFalse($maintenance->active());
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testUnauthorizedMaintenanceChangeIsRefused(): void
    {
        [$controller, $em, $maintenance] = $this->fixture(403);
        try {
            $key = NativeSettingsProvider::MAINTENANCE_KEY;
            self::assertSame(403, $controller->update(self::jsonRequest('/apibo/settings/'.$key, ['value' => true]), $key)->getStatusCode());
            self::assertFalse($maintenance->active());
            self::assertSame(0, (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM symsvel_settings'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testFunctionalMaintenanceBlocksBusinessButPreservesAuthenticatedRecovery(): void
    {
        [$controller, $em, $maintenance] = $this->fixture();
        $key = NativeSettingsProvider::MAINTENANCE_KEY;
        $listener = new FunctionalMaintenanceSubscriber($maintenance, new NullLogger());
        $kernel = $this->createStub(HttpKernelInterface::class);
        $dispatch = static function (string $path, string $method, string $route = '', array $attributes = []) use ($listener, $kernel): RequestEvent {
            $request = Request::create($path, $method);
            $request->attributes->add(['_route' => $route] + $attributes);
            $event = new RequestEvent($kernel, $request, HttpKernelInterface::MAIN_REQUEST);
            $listener->onRequest($event);
            return $event;
        };

        try {
            $event = $dispatch('/api/orders', 'POST');
            self::assertFalse($event->hasResponse());
            self::assertFalse($event->getRequest()->attributes->get(FunctionalMaintenanceSubscriber::STATE_ATTRIBUTE));
            $enable = self::jsonRequest('/apibo/settings/'.$key, ['value' => true]);
            self::assertSame(200, $controller->update($enable, $key)->getStatusCode());
            self::assertTrue($enable->attributes->get(FunctionalMaintenanceSubscriber::STATE_ATTRIBUTE));

            foreach ([
                ['/api/orders', 'POST', 'orders_create'],
                ['/ap%69/orders', 'POST', 'orders_create'],
                ['/apiopen/auth/browser/login', 'POST', 'app_login'],
                ['/apibo/orders', 'GET', 'orders_list'],
                ['/apibo/settings/mails.sender_email', 'PUT', 'symsvel_settings_bo_update'],
                ['/apibo/auth/browser/login', 'GET', 'symsvel_auth_browser_login'],
                ['/apibo/other', 'POST', 'symsvel_auth_browser_login'],
            ] as [$path, $method, $route]) {
                $event = $dispatch($path, $method, $route);
                self::assertTrue($event->hasResponse(), $path);
                self::assertSame(503, $event->getResponse()->getStatusCode(), $path);
                self::assertSame('true', $event->getResponse()->headers->get('X-SymSvel-Maintenance'));
                self::assertTrue($event->getResponse()->headers->hasCacheControlDirective('no-store'));
                self::assertSame(['maintenance' => true, 'maintenance_mode' => 'functional', 'error' => ['code' => 'maintenance']], json_decode((string) $event->getResponse()->getContent(), true, 8, JSON_THROW_ON_ERROR));
            }

            foreach ([
                ['/api/health', 'GET', 'symsvel_core_liveness'],
                ['/apibo/auth/me', 'GET', 'symsvel_auth_bo_me'],
                ['/apibo/auth/browser/login', 'POST', 'symsvel_auth_browser_login'],
                ['/apibo/auth/browser/second-factor', 'POST', 'symsvel_auth_browser_second_factor'],
                ['/apibo/auth/browser/refresh', 'POST', 'symsvel_auth_browser_refresh'],
                ['/apibo/auth/browser/logout', 'POST', 'symsvel_auth_browser_logout'],
                ['/apibo/settings', 'GET', 'symsvel_settings_bo_list'],
            ] as [$path, $method, $route]) {
                $event = $dispatch($path, $method, $route);
                self::assertFalse($event->hasResponse(), $path);
                self::assertTrue($event->getRequest()->attributes->get(FunctionalMaintenanceSubscriber::STATE_ATTRIBUTE));
            }
            $list = $dispatch('/apibo/settings', 'GET', 'symsvel_settings_bo_list');
            $data = json_decode((string) $controller->list($list->getRequest())->getContent(), true, 8, JSON_THROW_ON_ERROR)['data'];
            self::assertSame([$key], array_column($data, 'key'));
            self::assertSame('1', $data[0]['value']);
            self::assertSame('maintenance', $data[0]['group']);
            $event = $dispatch('/apibo/settings/'.$key, 'PUT', 'symsvel_settings_bo_update', ['key' => $key]);
            self::assertFalse($event->hasResponse());
            // The endpoint itself still owns authentication and ACL.
            $disable = self::jsonRequest('/apibo/settings/'.$key, ['value' => false]);
            self::assertSame(200, $controller->update($disable, $key)->getStatusCode());
            self::assertFalse($disable->attributes->get(FunctionalMaintenanceSubscriber::STATE_ATTRIBUTE));
            self::assertFalse($dispatch('/api/orders', 'POST')->hasResponse());
            $list = $dispatch('/apibo/settings', 'GET', 'symsvel_settings_bo_list');
            $data = json_decode((string) $controller->list($list->getRequest())->getContent(), true, 8, JSON_THROW_ON_ERROR)['data'];
            self::assertCount(5, $data);
            self::assertContains('mails.sender_email', array_column($data, 'key'));
        } finally {
            $em->getConnection()->close();
        }
    }

    public function testUnknownKeyAndMalformedValuesAreRejected(): void
    {
        [$controller, $em] = $this->fixture();
        try {
            self::assertSame(404, $controller->update(self::jsonRequest('/apibo/settings/unknown.key', ['value' => 'x']), 'unknown.key')->getStatusCode());
            self::assertSame(400, $controller->update(self::jsonRequest('/apibo/settings/mails.sender_email', ['value' => ['bad']]), 'mails.sender_email')->getStatusCode());
            self::assertSame(400, $controller->update(self::jsonRequest('/apibo/settings/mails.sender_email', ['value' => 'not-an-email']), 'mails.sender_email')->getStatusCode());
        } finally {
            $em->getConnection()->close();
        }
    }

    /** @param array<string, mixed> $payload */
    private static function jsonRequest(string $path, array $payload): Request
    {
        return Request::create($path, 'PUT', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
