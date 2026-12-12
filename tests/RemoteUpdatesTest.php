<?php

declare(strict_types=1);

namespace Tests\Services\RemoteUpdates;

use Osmium\Core\Library\McpToolException;
use Osmium\Core\Library\ServiceInstaller;
use Osmium\Core\Library\ServiceManifest;
use Osmium\Core\Library\ServiceRegistry;
use Osmium\Core\Models\ServiceModel;
use Osmium\Modules\Admin\Models\Changelog;
use Osmium\Services\RemoteUpdates\Models\RemoteUpdatesMcp;
use Osmium\Services\RemoteUpdates\Models\RemoteUpdatesSettings;
use PHPUnit\Framework\TestCase;

// Core classes its bootstrap doesn't load
require_once \dirname(__DIR__, 3) . '/core/library/ServiceInstaller.php';
require_once \dirname(__DIR__, 3) . '/core/library/ServiceRegistry.php';

require_once __DIR__ . '/../models/RemoteUpdatesSettings.php';
require_once __DIR__ . '/../models/RemoteUpdatesMcp.php';

class RemoteUpdatesTest extends TestCase
{
    private const INSTALLED = ['id' => 4, 'service_id' => 'osmium-shop', 'name' => 'Osmium Shop', 'version' => '1.0.0', 'github_repo' => 'Osmium-Services/osmium-shop'];
    private const RELEASE = ['serviceId' => 'osmium-shop', 'version' => '1.1.0', 'tag' => 'v1.1.0', 'commitSha' => 'abc123', 'repo' => 'Osmium-Services/osmium-shop', 'surface' => []];

    public function test_the_tool_is_a_destructive_write(): void
    {
        $tool = RemoteUpdatesMcp::tools([])[0];

        $this->assertSame('service_update', $tool['name']);
        $this->assertTrue($tool['write']);
        $this->assertTrue($tool['destructive']);
    }

    public function test_it_is_inactive_until_activated(): void
    {
        $path = \sys_get_temp_dir() . '/remote-updates-' . \uniqid() . '.json.php';

        $this->assertFalse(RemoteUpdatesSettings::isActive($path));
        RemoteUpdatesSettings::save(true, $path);
        $this->assertTrue(RemoteUpdatesSettings::isActive($path));
        RemoteUpdatesSettings::save(false, $path);
        $this->assertFalse(RemoteUpdatesSettings::isActive($path));

        \unlink($path);
    }

    public function test_an_inactive_service_refuses_the_call(): void
    {
        $this->assertFalse(RemoteUpdatesSettings::isActive(), 'run these tests with the service inactive');
        $this->expectExceptionMessage('inactive');

        RemoteUpdatesMcp::update(['arguments' => []]);
    }

    public function test_only_the_site_admins_approval_counts(): void
    {
        RemoteUpdatesMcp::assertSiteAdmin('Owner@Example.com', 'owner@example.com');

        foreach ([['other@example.com', 'owner@example.com'], ['', 'owner@example.com'], ['', '']] as [$approver, $siteAdmin]) {
            try {
                RemoteUpdatesMcp::assertSiteAdmin($approver, $siteAdmin);
                $this->fail("accepted '{$approver}' for '{$siteAdmin}'");
            } catch (McpToolException $e) {
                $this->assertStringContainsString('site admin', $e->getMessage());
            }
        }
    }

    public function test_a_second_update_is_refused_while_one_runs(): void
    {
        $path = \sys_get_temp_dir() . '/remote-updates-' . \uniqid() . '.lock';
        $this->expectExceptionMessage('Another update is running');

        RemoteUpdatesMcp::locked($path, fn(): array => RemoteUpdatesMcp::locked($path, fn(): array => []));
    }

    public function test_an_update_installs_the_listed_release_and_is_logged(): void
    {
        $services = $this->services(self::INSTALLED);
        $manifest = $this->createStub(ServiceManifest::class);
        $manifest->method('version')->willReturn('1.1.0');
        $installer = $this->createMock(ServiceInstaller::class);
        $installer->expects($this->once())->method('updateFromGithub')
            ->with('osmium-shop', 'v1.1.0', 'abc123', 'Osmium-Services/osmium-shop')->willReturn($manifest);
        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->once())->method('log')->with('Updated to v1.1.0: Osmium Shop', 'service', 4);

        $out = RemoteUpdatesMcp::apply(['service' => 'osmium-shop', 'version' => 'v1.1.0'], $services, $this->registry([self::RELEASE]), $installer, $changelog);

        $this->assertSame(['1.0.0', '1.1.0'], [$out['from'], $out['to']]);
    }

    public function test_it_can_update_itself(): void
    {
        $installed = ['service_id' => 'osmium-remote-updates', 'name' => 'Osmium Remote Updates', 'version' => '0.1.2'] + self::INSTALLED;
        $release = ['serviceId' => 'osmium-remote-updates', 'version' => '0.1.3', 'tag' => 'v0.1.3', 'repo' => 'Osmium-Services/osmium-remote-updates'] + self::RELEASE;
        $manifest = $this->createStub(ServiceManifest::class);
        $manifest->method('version')->willReturn('0.1.3');
        $installer = $this->createMock(ServiceInstaller::class);
        $installer->expects($this->once())->method('updateFromGithub')
            ->with('osmium-remote-updates', 'v0.1.3', 'abc123', 'Osmium-Services/osmium-remote-updates')->willReturn($manifest);
        $changelog = $this->createMock(Changelog::class);

        $out = RemoteUpdatesMcp::apply(['service' => 'osmium-remote-updates', 'version' => '0.1.3'], $this->services($installed), $this->registry([$release]), $installer, $changelog);

        $this->assertSame('0.1.3', $out['to']);
    }

    /** @return array<string, array<int, mixed>> */
    public static function refusals(): array
    {
        $asked = ['service' => 'osmium-shop', 'version' => '1.1.0'];

        return [
            'no version' => [['service' => 'osmium-shop'], self::INSTALLED, [self::RELEASE], 'Give both'],
            'not installed' => [$asked, null, [self::RELEASE], 'not installed'],
            'local copy' => [$asked, ['github_repo' => null] + self::INSTALLED, [self::RELEASE], 'not installed from the Store'],
            'not newer' => [['service' => 'osmium-shop', 'version' => '1.0.0'], self::INSTALLED, [self::RELEASE], "isn't newer"],
            'not listed' => [$asked, self::INSTALLED, [], 'no release'],
            'another version listed' => [['service' => 'osmium-shop', 'version' => '1.2.0'], self::INSTALLED, [self::RELEASE], 'lists v1.1.0'],
            'new requirement' => [$asked, self::INSTALLED, [['surface' => ['Requires services: Cookie Consent']] + self::RELEASE], 'Cookie Consent'],
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<string, mixed>|null $installed
     * @param list<array<string, mixed>> $listing
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_refusals_never_reach_the_installer(array $arguments, ?array $installed, array $listing, string $message): void
    {
        $installer = $this->createMock(ServiceInstaller::class);
        $installer->expects($this->never())->method('updateFromGithub');
        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->never())->method('log');
        $this->expectException(McpToolException::class);
        $this->expectExceptionMessage($message);

        RemoteUpdatesMcp::apply($arguments, $this->services($installed), $this->registry($listing), $installer, $changelog);
    }

    public function test_a_failed_update_says_why_and_logs_nothing(): void
    {
        $installer = $this->createStub(ServiceInstaller::class);
        $installer->method('updateFromGithub')->willThrowException(new \RuntimeException('Migration failed: nope'));
        $changelog = $this->createMock(Changelog::class);
        $changelog->expects($this->never())->method('log');
        $this->expectExceptionMessage('Update failed: Migration failed: nope');

        RemoteUpdatesMcp::apply(['service' => 'osmium-shop', 'version' => '1.1.0'], $this->services(self::INSTALLED), $this->registry([self::RELEASE]), $installer, $changelog);
    }

    /** @param array<string, mixed>|null $installed */
    private function services(?array $installed): ServiceModel
    {
        $services = $this->createStub(ServiceModel::class);
        $services->method('findByServiceId')->willReturn($installed);
        $services->method('list')->willReturn($installed === null ? [] : [$installed]);

        return $services;
    }

    /** @param list<array<string, mixed>> $listing */
    private function registry(array $listing): ServiceRegistry
    {
        $registry = $this->createStub(ServiceRegistry::class);
        $registry->method('discover')->willReturn($listing);
        $registry->method('cacheAgeSeconds')->willReturn(0);

        return $registry;
    }
}
