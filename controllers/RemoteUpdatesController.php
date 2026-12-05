<?php

declare(strict_types=1);

namespace Osmium\Services\RemoteUpdates\Controllers;

use Osmium\Core\Library\McpSettings;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Services\RemoteUpdates\Models\RemoteUpdatesSettings;

/**
 * Remote Updates: one switch and a status line, for the site admin only.
 *
 * Routes:
 *   - index() → /admin/remote-updates/  (GET shows the page; POST activates or deactivates)
 */
class RemoteUpdatesController extends AdminController
{
    public function index(): void
    {
        $isSiteAdmin = $this->admin->auth->isSiteAdmin($this->osmium->config->site->adminEmail ?? '');
        if (!$isSiteAdmin) {
            $this->redirect('');
            exit;
        }

        $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
        if ($isPost) $this->handlePost();

        $this->data['admin']['isActive'] = RemoteUpdatesSettings::isActive();
        $this->data['admin']['writesEnabled'] = McpSettings::writesEnabled($this->osmium->config->mcp ?? null);
        $this->data['admin']['message'] = $_SESSION['remote_updates_message'] ?? null;
        $this->data['admin']['error'] = $_SESSION['remote_updates_error'] ?? null;
        unset($_SESSION['remote_updates_message'], $_SESSION['remote_updates_error']);

        $this->setView('remote-updates/index.phtml');
    }

    private function handlePost(): void
    {
        $csrfValid = $this->admin->auth->validateCsrf();
        if (!$csrfValid) $this->finish(error: 'Invalid form submission. Please try again.');

        $intent = (string) ($_POST['intent'] ?? '');
        if (!\in_array($intent, ['activate', 'deactivate'], true)) $this->finish(error: 'Unknown action.');

        $active = $intent === 'activate';
        RemoteUpdatesSettings::save($active);
        $done = $active ? 'activated' : 'deactivated';
        $this->admin->model->changelog->log(description: "Remote Updates {$done}", recordType: 'settings');

        $this->finish(message: "Remote Updates {$done}.");
    }

    private function finish(?string $message = null, ?string $error = null): never
    {
        if ($message !== null) $_SESSION['remote_updates_message'] = $message;
        if ($error !== null) $_SESSION['remote_updates_error'] = $error;

        $this->redirect('remote-updates/');
        exit;
    }
}
