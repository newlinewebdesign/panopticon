<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller\Api\V1\Site;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;

/**
 * Rooms v20.9: GET index.php?view=api&handler=V1\Site\RoomsBackupProfiles&id=<siteId>
 *
 * A user_code handler (core routes.php is not edited): the query-string form reaches the core Api controller, which
 * authenticates the token first. Returns the site's Akeeba Backup profiles (id + name only) and the profile the site's
 * pre-update backup uses, so Rooms can ask which profile Back Up Now should run. Scope Sites Read, site privilege view.
 */
class RoomsBackupProfiles extends AbstractApiHandler
{
    public function handle(): void
    {
        $this->requireScope(ApiScope::SitesRead);
        $site = $this->getSiteWithPermission($this->input->getInt('id', 0), 'view');

        if (!$site->hasAkeebaBackup(true)) {
            $this->sendJsonError(409, 'Akeeba Backup Pro is not linked to this site.', 'akeebabackup.not_linked');
        }

        try {
            $raw = $site->akeebaBackupGetProfiles(true);
        } catch (\Throwable) {
            $this->sendJsonError(502, 'The site did not return its backup profiles.', 'akeebabackup.unreachable');
        }

        $profiles = [];

        foreach ((array) $raw as $p) {
            $id = (int) ($p->id ?? 0);

            if ($id > 0) {
                $profiles[] = ['id' => $id, 'name' => mb_substr(trim((string) ($p->name ?? '')), 0, 200)];
            }
        }

        $default = (int) $site->getConfig()->get('config.core_update.backup_profile', 1);

        $this->sendJsonResponse(['profiles' => $profiles, 'defaultProfile' => $default > 0 ? $default : 1]);
    }
}
