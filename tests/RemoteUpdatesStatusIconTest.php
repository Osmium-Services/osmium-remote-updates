<?php

declare(strict_types=1);

namespace Tests\Services\RemoteUpdates;

use Osmium\Services\RemoteUpdates\Models\RemoteUpdatesSettings;
use Osmium\Services\RemoteUpdates\Models\RemoteUpdatesStatusIcon;
use PHPUnit\Framework\TestCase;

require_once \dirname(__DIR__, 3) . '/core/library/McpSettings.php';
require_once __DIR__ . '/../models/RemoteUpdatesSettings.php';
require_once __DIR__ . '/../models/RemoteUpdatesStatusIcon.php';

class RemoteUpdatesStatusIconTest extends TestCase
{
    public function test_it_is_green_when_writes_are_on(): void
    {
        $icon = RemoteUpdatesStatusIcon::icon(writesEnabled: true);

        $this->assertSame('remote-updates', $icon['id']);
        $this->assertSame('bx bx-broadcast', $icon['icon']);
        $this->assertSame('remote-updates', $icon['path']);
        $this->assertSame('success', $icon['color']);
        $this->assertFalse($icon['crossed']);
    }

    public function test_it_is_amber_and_crossed_when_writes_are_off(): void
    {
        $icon = RemoteUpdatesStatusIcon::icon(writesEnabled: false);

        $this->assertSame('warning', $icon['color']);
        $this->assertTrue($icon['crossed']);
    }

    public function test_no_icon_while_the_service_is_not_activated(): void
    {
        $this->assertFalse(RemoteUpdatesSettings::isActive(), 'run these tests with the service inactive');

        $this->assertSame([], RemoteUpdatesStatusIcon::icons([]));
    }
}
