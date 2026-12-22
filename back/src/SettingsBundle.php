<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use SymSvel\Module\Settings\Permission\SettingsPermissionProvider;
use SymSvel\Module\Settings\DependencyInjection\SettingProviderOwnershipPass;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;
use SymSvel\Module\Settings\Controller\PublicSettingsController;
use SymSvel\Module\Settings\Controller\BoSettingsController;
use SymSvel\Module\Settings\Repository\SettingRepository;
use SymSvel\Module\Settings\Service\PublicSettingFilter;
use SymSvel\Module\Settings\Service\SettingManager;
use SymSvel\Module\Settings\Service\NativeSettingsProvider;
use SymSvel\Module\Settings\Service\FunctionalMaintenance;
use SymSvel\Module\Settings\Http\FunctionalMaintenanceSubscriber;
use SymSvel\Module\Settings\Service\SettingInventory;
use SymSvel\Module\Settings\Service\SettingInventoryDiff;
use SymSvel\Module\Settings\Service\SettingInventoryStore;
use SymSvel\Module\Settings\Service\SettingInventorySynchronizer;
use SymSvel\Module\Settings\Command\SyncSettingsInventoryCommand;
use SymSvel\Module\Settings\Service\SettingKeyQualifier;
use SymSvel\Module\Settings\Service\SettingOnboarding;
use SymSvel\Module\Settings\Service\SettingPresentation;
use SymSvel\Module\Settings\Service\SettingRegistry;
use SymSvel\Module\Settings\Service\SettingSecretCipher;

final class SettingsBundle extends AbstractBundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new SettingProviderOwnershipPass(), PassConfig::TYPE_BEFORE_REMOVING);
    }

    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        foreach ([FunctionalMaintenance::class, FunctionalMaintenanceSubscriber::class, SettingRepository::class, SettingRegistry::class, SettingKeyQualifier::class, SettingManager::class, SettingInventory::class, SettingInventoryDiff::class, SettingInventoryStore::class, SettingInventorySynchronizer::class, SyncSettingsInventoryCommand::class, SettingSecretCipher::class, SettingOnboarding::class, SettingPresentation::class, PublicSettingFilter::class, PublicSettingsController::class, BoSettingsController::class] as $service) {
            $builder->register($service, $service)->setAutowired(true)->setAutoconfigured(true);
        }
        $builder->getDefinition(SettingManager::class)
            ->setArgument('$writeParticipants',new TaggedIteratorArgument('symsvel.settings.write_participant'));
        // Bundle-owned providers use the same explicit tag as other native
        // modules. Do not rely on interface attribute discovery for this
        // required setting, or add a second tag through autoconfiguration.
        $builder->register(NativeSettingsProvider::class, NativeSettingsProvider::class)
            ->addTag('symsvel.settings.definition_provider');
        $builder->getDefinition(PublicSettingsController::class)->addTag('controller.service_arguments');
        $builder->getDefinition(BoSettingsController::class)->addTag('controller.service_arguments');
        $builder->register(SettingsPermissionProvider::class, SettingsPermissionProvider::class)
            ->addTag('symsvel.acls.permission_provider');
    }

    public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        $container->extension('doctrine', [
            'orm' => [
                'mappings' => [
                    'SymSvelSettings' => [
                        'type' => 'attribute',
                        'is_bundle' => false,
                        'dir' => __DIR__.'/Entity',
                        'prefix' => 'SymSvel\\Module\\Settings\\Entity',
                        'alias' => 'SymSvelSettings',
                    ],
                ],
            ],
        ]);
    }
}
