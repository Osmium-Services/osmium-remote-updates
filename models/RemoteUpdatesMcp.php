<?php

declare(strict_types=1);

namespace Osmium\Services\RemoteUpdates\Models;

use Osmium\Core\Library\McpAuth;
use Osmium\Core\Library\McpToolException;
use Osmium\Core\Library\OAuthRequest;
use Osmium\Core\Library\ServiceInstaller;
use Osmium\Core\Library\ServiceRegistry;
use Osmium\Core\Models\OAuthToken;
use Osmium\Core\Models\ServiceModel;
use Osmium\Modules\Admin\Models\Changelog;
use Osmium\Modules\Admin\Models\User;

/**
 * The write tool for the /mcp endpoint, offered through core's `mcp.tools` hook: update one installed service to
 * the release the Store lists. It does what the admin Store's Update button does, with the same limit to the site
 * admin. It never installs or removes a service. It may update itself: the running request keeps the old code in memory, and core's updater puts the old files back if the new release fails.
 */
class RemoteUpdatesMcp
{
    public const SERVICE_ID = 'osmium-remote-updates';
    private const LOCK_PATH = 'app/cache/osmium-remote-updates.lock';
    private const LIVE_CHECK_COOLDOWN_SECONDS = 60;
    private const REQUIRES_PREFIX = 'Requires services: ';

    /**
     * @param array<string, mixed> $payload
     * @return array<int, array<string, mixed>> tool descriptors
     */
    public static function tools(array $payload): array
    {
        return [
            [
                'name' => 'service_update',
                'description' => 'Update one installed service to the release the Osmium Store lists, as the Store\'s Update button does: new files, new settings files if any, and database migrations. Give the service id and the exact version expected (see services_status). Refused unless Remote Updates is active and the app was approved by the site admin. It cannot install or remove a service. Check with the user before every call.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'service' => ['type' => 'string', 'description' => 'Installed service id, for example osmium-shop'],
                        'version' => ['type' => 'string', 'description' => 'Version to update to, for example 1.2.3'],
                    ],
                    'required' => ['service', 'version'],
                ],
                'write' => true,
                'destructive' => true,
                'handler' => self::class . '::update',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $call
     * @return array<string, mixed>
     */
    public static function update(array $call): array
    {
        if (!RemoteUpdatesSettings::isActive()) {
            throw new McpToolException('Remote Updates is inactive. The site admin can activate it under Services > Remote Updates.');
        }
        self::assertSiteAdmin(
            approverEmail: self::approverEmail($call),
            siteAdminEmail: (string) ($call['osmium']->config->site->adminEmail ?? ''),
        );

        $database = $call['dataSource'];
        $services = new ServiceModel($database);
        $changelog = new Changelog($database, 'changelog');
        $changelog->setGetUser(fn(): array => ['username' => $call['actor']]);

        return self::locked(self::LOCK_PATH, fn(): array => self::apply(
            arguments: $call['arguments'],
            services: $services,
            registry: new ServiceRegistry(),
            installer: new ServiceInstaller($services, $database),
            changelog: $changelog,
        ));
    }

    /**
     * The email of the admin who approved the app making this call, or '' when it can't be told.
     * @param array<string, mixed> $call
     */
    private static function approverEmail(array $call): string
    {
        $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        $token = (new OAuthToken($call['dataSource']))->findActiveByAccessHash(
            OAuthRequest::hashSecret(McpAuth::bearerToken($authorization)),
        );
        if ($token === null) return '';

        $user = (new User($call['dataSource'], 'users'))->getById((int) $token['user_id']);

        return $user ? (string) $user['email'] : '';
    }

    public static function assertSiteAdmin(string $approverEmail, string $siteAdminEmail): void
    {
        $expected = \strtolower(\trim($siteAdminEmail));
        $isSiteAdmin = $expected !== '' && \strtolower(\trim($approverEmail)) === $expected;
        if (!$isSiteAdmin) {
            throw new McpToolException('Only an app approved by the site admin may update services.');
        }
    }

    /**
     * Runs $work while holding an exclusive lock, so two calls can't move the same files at once.
     *
     * @param \Closure(): array<string, mixed> $work
     * @return array<string, mixed>
     */
    public static function locked(string $path, \Closure $work): array
    {
        $handle = \fopen($path, 'c');
        if ($handle === false) throw new McpToolException('Could not create the update lock file.');

        try {
            if (!\flock($handle, LOCK_EX | LOCK_NB)) {
                throw new McpToolException('Another update is running. Try again when it has finished.');
            }

            return $work();
        } finally {
            \fclose($handle);
        }
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public static function apply(
        array $arguments,
        ServiceModel $services,
        ServiceRegistry $registry,
        ServiceInstaller $installer,
        Changelog $changelog,
    ): array {
        $serviceId = \is_string($arguments['service'] ?? null) ? \trim($arguments['service']) : '';
        $version = \is_string($arguments['version'] ?? null) ? \ltrim(\trim($arguments['version']), 'v') : '';
        if ($serviceId === '' || $version === '') throw new McpToolException('Give both service and version.');

        $installed = $services->findByServiceId($serviceId);
        if ($installed === null) throw new McpToolException('That service is not installed.');
        if (empty($installed['github_repo'])) {
            throw new McpToolException('That service was not installed from the Store, so it can\'t be updated here.');
        }
        if (\version_compare($version, (string) $installed['version'], '<=')) {
            throw new McpToolException("v{$version} isn't newer than the installed v{$installed['version']}.");
        }

        $release = self::release($registry, $serviceId, $version);
        $missing = self::missingRequirements($release, $services->list());
        if ($missing !== []) {
            throw new McpToolException(
                'This release needs services that are not installed (' . \implode(', ', $missing) . '). Use the admin Store.',
            );
        }

        try {
            $manifest = $installer->updateFromGithub(
                $serviceId,
                tag: $release['tag'],
                commitSha: $release['commitSha'],
                adoptRepo: $release['repo'],
            );
        } catch (\Exception $e) {
            throw new McpToolException("Update failed: {$e->getMessage()}");
        }

        $updated = $services->findByServiceId($serviceId);
        $updatedMissing = $updated === null;
        if ($updatedMissing) throw new McpToolException("Updated {$serviceId}, but its record could not be read back.");

        $changelog->log(
            description: "Updated to v{$manifest->version()}: {$updated['name']}",
            recordType: 'service',
            recordId: (int) $updated['id'],
        );

        return [
            'service' => $serviceId,
            'from' => (string) $installed['version'],
            'to' => $manifest->version(),
            'commit' => $release['commitSha'],
            'note' => $manifest->setupPostInstallNote(),
        ];
    }

    /**
     * The Store's release of this service, only if it is the version asked for. A listing that doesn't show it yet
     * is checked live once, no more often than the admin Store allows.
     *
     * @return array<string, mixed>
     */
    private static function release(ServiceRegistry $registry, string $serviceId, string $version): array
    {
        $find = function (array $listing) use ($serviceId): ?array {
            foreach ($listing as $row) {
                if ($row['serviceId'] === $serviceId && $row['tag'] !== null) return $row;
            }

            return null;
        };

        try {
            $release = $find($registry->discover());
            $age = $registry->cacheAgeSeconds();
            $mayCheckLive = $age === null || $age >= self::LIVE_CHECK_COOLDOWN_SECONDS;
            if (($release['version'] ?? null) !== $version && $mayCheckLive) {
                $release = $find($registry->discover(forceRefresh: true));
            }
        } catch (\RuntimeException $e) {
            throw new McpToolException("The Store listing could not be read: {$e->getMessage()}");
        }

        if ($release === null) throw new McpToolException('The Store lists no release of that service.');
        if ($release['version'] !== $version) {
            throw new McpToolException("The Store lists v{$release['version']}, not v{$version}.");
        }

        return $release;
    }

    /**
     * Core's updater installs any newly required service by itself, so such a release is left to the admin Store.
     * The listing names requirements by service name, or by id when it doesn't know the name.
     *
     * @param array<string, mixed> $release
     * @param array<int, array<string, mixed>> $installed
     * @return array<int, string>
     */
    public static function missingRequirements(array $release, array $installed): array
    {
        $known = [...\array_column($installed, 'service_id'), ...\array_column($installed, 'name')];
        $missing = [];
        foreach ($release['surface'] ?? [] as $line) {
            if (!\str_starts_with($line, self::REQUIRES_PREFIX)) continue;

            $required = \explode(', ', \substr($line, \strlen(self::REQUIRES_PREFIX)));
            \array_push($missing, ...\array_values(\array_diff($required, $known)));
        }

        return $missing;
    }
}
