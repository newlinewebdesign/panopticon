<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller\Api\V1\Site;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;

/**
 * Rooms v21.2: GET index.php?view=api&handler=V1\Site\RoomsBackupSummary&id=<siteId>
 *
 * A user_code handler, same form and auth as RoomsBackupProfiles (scope Sites Read, site privilege view). Answers whether
 * the site has an offsite (remote storage) copy, which the status route cannot: it only carries the latest record's
 * `meta`, and a latest local-only backup (a Back Up Now with a local profile) hides older scheduled offsite backups.
 *
 *   latest        the record Panopticon's status reads (akeebabackup.latest): start, profile, meta, offsite
 *   lastOffsite   the newest record that reached remote storage (meta 'remote' or a remote_filename), or null
 *   checked       how many records were read (the newest RECORDS_MAX); listError = the site's list could not be read
 *   maxAge        config.backup.max_age in hours (default 168), as the status route reports it
 *
 * Only these fields leave the handler: never archive names, paths, comments or descriptions.
 */
class RoomsBackupSummary extends AbstractApiHandler
{
    public const RECORDS_MAX = 100;

    public function handle(): void
    {
        $this->requireScope(ApiScope::SitesRead);
        $site = $this->getSiteWithPermission($this->input->getInt('id', 0), 'view');

        if (!$site->hasAkeebaBackup(true)) {
            $this->sendJsonError(409, 'Akeeba Backup Pro is not linked to this site.', 'akeebabackup.not_linked');
        }

        $config    = $site->getConfig();
        $latest    = $config->get('akeebabackup.latest');
        $records   = [];
        $listError = false;

        try {
            // Panopticon's own cache of the list (the site is asked only when it has expired).
            $records = (array) $site->akeebaBackupGetBackups(true, 0, self::RECORDS_MAX);
        } catch (\Throwable) {
            $listError = true;
        }

        $this->sendJsonResponse(
            self::summarize(\is_object($latest) ? $latest : null, $records, (int) $config->get('config.backup.max_age', 168), $listError)
        );
    }

    /** Pure, so tools/test-rooms-summary.php can check it with sample records. */
    public static function summarize(?object $latest, array $records, int $maxAge, bool $listError = false): array
    {
        $offsite = static fn(object $r): bool => ($r->meta ?? null) === 'remote' || trim((string) ($r->remote_filename ?? '')) !== '';
        $failed  = static fn(object $r): bool => \in_array((string) ($r->status ?? ''), ['fail', 'run'], true);
        $pick    = static fn(?object $r): ?array => $r === null ? null : [
            'start'     => isset($r->backupstart) ? (string) $r->backupstart : null,
            'profileId' => isset($r->profile_id) ? (int) $r->profile_id : null,
            'meta'      => isset($r->meta) ? (string) $r->meta : null,
            'offsite'   => $offsite($r),
        ];

        $newest = null;

        foreach ($records as $r) {
            if (!\is_object($r) || $failed($r) || !$offsite($r) || empty($r->backupstart)) {
                continue;
            }

            if ($newest === null || strcmp((string) $r->backupstart, (string) $newest->backupstart) > 0) {
                $newest = $r;
            }
        }

        // The latest record itself may be the offsite copy (and may be newer than the cached list).
        if ($latest !== null && !$failed($latest) && $offsite($latest) && !empty($latest->backupstart)
            && ($newest === null || strcmp((string) $latest->backupstart, (string) $newest->backupstart) > 0)) {
            $newest = $latest;
        }

        $last = $pick($newest);

        return [
            'latest'      => $pick($latest),
            'lastOffsite' => $last === null ? null : ['start' => $last['start'], 'profileId' => $last['profileId']],
            'checked'     => \count($records),
            'listError'   => $listError,
            'maxAge'      => $maxAge > 0 ? $maxAge : 168,
        ];
    }
}
