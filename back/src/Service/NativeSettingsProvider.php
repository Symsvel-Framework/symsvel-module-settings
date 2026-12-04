<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Service;

/** Settings owns the functional switch; technical delivery state is separate. */
final class NativeSettingsProvider implements SettingDefinitionProviderInterface
{
    public const MAINTENANCE_KEY = 'settings.maintenance';

    public function definitions(): iterable
    {
        yield new SettingDefinition(
            key: self::MAINTENANCE_KEY,
            label: 'Maintenance mode',
            group: 'maintenance',
            type: 'boolean',
            required: true,
            description: 'Temporarily restrict application access without changing technical deployment maintenance.',
            defaultValue: '0',
        );
    }
}
