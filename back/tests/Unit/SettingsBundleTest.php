<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\NativeSettingsProvider;
use SymSvel\Module\Settings\Service\FunctionalMaintenance;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\SettingsBundle;

final class SettingsBundleTest extends TestCase
{
    public function testBundleCanBeInstantiated(): void
    {
        self::assertInstanceOf(SettingsBundle::class, new SettingsBundle());
    }
    public function testNativeProviderRespectsOwnershipAndIsRegistered(): void
    {
        $provider = new NativeSettingsProvider();
        $registry = new SettingRegistry(['native' => $provider], ['native' => 'settings']);
        $definition = $registry->get(NativeSettingsProvider::MAINTENANCE_KEY);
        self::assertNotNull($definition);
        self::assertSame('0', $definition->defaultValue);
        self::assertFalse($definition->blocking);
        self::assertFalse($definition->public);

        $builder = new ContainerBuilder();
        $configurator = (new \ReflectionClass(ContainerConfigurator::class))->newInstanceWithoutConstructor();
        (new SettingsBundle())->loadExtension([], $configurator, $builder);
        self::assertTrue($builder->getDefinition(NativeSettingsProvider::class)->hasTag('symsvel.settings.definition_provider'));
        self::assertFalse($builder->getDefinition(NativeSettingsProvider::class)->isAutoconfigured());
        self::assertTrue($builder->getDefinition(FunctionalMaintenance::class)->isAutowired());
    }

    public function testRegistersKeyQualifierForAutowiring(): void
    {
        $builder = new ContainerBuilder();
        $bundle = new SettingsBundle();
        $configurator = (new \ReflectionClass(ContainerConfigurator::class))->newInstanceWithoutConstructor();

        $bundle->loadExtension([], $configurator, $builder);

        self::assertTrue($builder->hasDefinition(SettingKeyQualifier::class));
        self::assertTrue($builder->getDefinition(SettingKeyQualifier::class)->isAutowired());
    }
}
