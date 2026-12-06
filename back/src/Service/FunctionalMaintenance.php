<?php

declare(strict_types=1);

namespace SymSvel\Module\Settings\Service;

/** Read the persisted functional maintenance switch, never a deployment file. */
final readonly class FunctionalMaintenance
{
    public function __construct(private SettingManager $settings)
    {
    }

    public function active(): bool
    {
        $value = $this->settings->currentValues([NativeSettingsProvider::MAINTENANCE_KEY])[NativeSettingsProvider::MAINTENANCE_KEY];

        return match ($value) {
            '0' => false,
            '1' => true,
            default => throw new \RuntimeException('Invalid persisted functional maintenance setting.'),
        };
    }
}
