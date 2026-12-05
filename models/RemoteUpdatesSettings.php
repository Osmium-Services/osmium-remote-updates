<?php

declare(strict_types=1);

namespace Osmium\Services\RemoteUpdates\Models;

/** The service's one setting, kept in app/config/services/osmium-remote-updates.json.php: whether it is active. */
class RemoteUpdatesSettings
{
    public const PATH = 'app/config/services/osmium-remote-updates.json.php';

    public static function isActive(string $path = self::PATH): bool
    {
        if (!\file_exists($path)) return false;

        $content = (string) \file_get_contents($path);
        $jsonStart = \strpos(haystack: $content, needle: '{');
        if ($jsonStart === false) return false;

        $decoded = \json_decode(\substr(string: $content, offset: $jsonStart), associative: true);

        return \is_array($decoded) && ($decoded['remoteUpdates']['active'] ?? false) === true;
    }

    public static function save(bool $active, string $path = self::PATH): void
    {
        $dir = \dirname($path);
        if (!\is_dir($dir)) \mkdir(directory: $dir, permissions: 0755, recursive: true);

        $json = \json_encode(value: ['remoteUpdates' => ['active' => $active]], flags: JSON_PRETTY_PRINT);
        \file_put_contents($path, "<?php exit(); ?>\n" . $json . "\n");
    }
}
