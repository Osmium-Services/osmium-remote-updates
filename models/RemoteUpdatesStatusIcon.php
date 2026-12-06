<?php

declare(strict_types=1);

namespace Osmium\Services\RemoteUpdates\Models;

use Osmium\Core\Library\McpSettings;

/**
 * admin.status_icons: a radio-waves icon in the admin navbar while Remote Updates is activated. Green when an
 * assistant can actually update (MCP changes are on), amber and crossed through when they are off. Reads only
 * local config (no network).
 */
class RemoteUpdatesStatusIcon
{
    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>>
     */
    public static function icons(array $payload): array
    {
        $notActive = !RemoteUpdatesSettings::isActive();
        if ($notActive) return [];

        $mcp = isset($payload['osmium']) ? ($payload['osmium']->config->mcp ?? null) : null;

        return [self::icon(writesEnabled: McpSettings::writesEnabled($mcp))];
    }

    /** @return array<string, mixed> */
    public static function icon(bool $writesEnabled): array
    {
        return [
            'id' => 'remote-updates',
            'title' => $writesEnabled
                ? 'Remote updates are active'
                : 'Remote updates are active, but MCP changes are off so nothing can update',
            'icon' => 'bx bx-broadcast',
            'path' => 'remote-updates',
            'color' => $writesEnabled ? 'success' : 'warning',
            'crossed' => !$writesEnabled,
        ];
    }
}
