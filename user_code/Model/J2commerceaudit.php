<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Model;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Enumerations\CMSType;
use Akeeba\Panopticon\Library\User\User;
use Akeeba\Panopticon\Task\Trait\ApiRequestTrait;
use Awf\Mvc\Model;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use Throwable;

class J2commerceaudit extends Model
{
    use ApiRequestTrait;

    public const BACKUP_MAX_AGE = 86400;

    // Removed in this order so plugins/modules go before the component or package they belong to.
    private const REMOVE_ORDER = ['plugin' => 0, 'module' => 1, 'template' => 2, 'library' => 3, 'file' => 4, 'language' => 5, 'component' => 6, 'package' => 7];

    private const FEED = 'https://updates.j2commerce.com/pkg_j2commerce.xml';

    // Lower = more urgent; the page sorts on it.
    public const SEVERITY = ['j2store' => 0, 'migrating' => 1, 'outdated' => 2, 'orphans' => 3, 'current' => 4];

    public function getLatestRelease(): ?string
    {
        try {
            // Greedy cache: the feed is fetched at most every 6 hours, whatever its headers say.
            $client  = $this->getContainer()->httpFactory->makeClient(cache: true, cacheTTL: 21600);
            $options = $this->getContainer()->httpFactory->getDefaultRequestOptions();
            $options[RequestOptions::TIMEOUT]         = 10;
            $options[RequestOptions::CONNECT_TIMEOUT] = 5;

            $xml = simplexml_load_string((string) $client->get(self::FEED, $options)->getBody());
        } catch (Throwable $e) {
            $this->getContainer()->logger->warning('J2Commerce audit: update feed unreadable: ' . $e::class);

            return null;
        }

        $latest = null;

        foreach ($xml->update ?? [] as $update) {
            $version = (string) $update->version;
            $stable  = in_array('stable', array_map('strval', iterator_to_array($update->tags->tag ?? [], false)), true);

            if ($stable && $version !== '' && ($latest === null || version_compare($version, $latest, '>'))) {
                $latest = $version;
            }
        }

        return $latest;
    }

    public function getRows(?string $latest): array
    {
        $user  = $this->getContainer()->userManager->getUser();
        $sites = $this->getContainer()->mvcFactory->makeTempModel('Site')->get(true);
        $rows  = [];

        /** @var Site $site */
        foreach ($sites as $site) {
            if (!$site->enabled || $site->cmsType() !== CMSType::JOOMLA || !self::canView($user, $site)) {
                continue;
            }

            $row = $this->auditSite((array) $site->getConfig()->get('extensions.list', []), $latest);

            if ($row === null) {
                continue;
            }

            $row->id   = (int) $site->getId();
            // Not $site->name: inside an Awf\Mvc\Model subclass that reads the protected model name ("Site").
            $row->name = (string) $site->getFieldValue('name');
            $row->url  = $site->getBaseUrl();
            $rows[]    = $row;
        }

        usort($rows, fn($a, $b) => [self::SEVERITY[$a->status], $a->name] <=> [self::SEVERITY[$b->status], $b->name]);

        return $rows;
    }

    public const BUCKETS = ['j2storeCount', 'disabled', 'updates'];

    /** The extensions behind one count on one site, or null when the user may not view that site. */
    public function getExport(int $siteId, string $bucket): ?object
    {
        /** @var Site $site */
        $site = $this->getContainer()->mvcFactory->makeTempModel('Site');

        try {
            $site->findOrFail($siteId);
        } catch (Throwable) {
            return null;
        }

        if (!in_array($bucket, self::BUCKETS, true) || !$site->enabled || $site->cmsType() !== CMSType::JOOMLA
            || !self::canView($this->getContainer()->userManager->getUser(), $site)) {
            return null;
        }

        $row  = $this->auditSite((array) $site->getConfig()->get('extensions.list', []), $this->getLatestRelease());
        $when = (int) $site->getConfig()->get('extensions.lastAttempt', 0);

        return (object) [
            'id'         => (int) $site->getId(),
            'name'       => (string) $site->getFieldValue('name'),
            'url'        => $site->getBaseUrl(),
            'status'     => $row?->status ?? 'current',
            'dataDate'   => $when > 0 ? gmdate('Y-m-d H:i', $when) . ' UTC' : '',
            'extensions' => $row?->lists[$bucket] ?? [],
        ];
    }

    /** An enabled Joomla site, or null. Callers restrict this to super users. */
    public function getJoomlaSite(int $siteId): ?Site
    {
        /** @var Site $site */
        $site = $this->getContainer()->mvcFactory->makeTempModel('Site');

        try {
            $site->findOrFail($siteId);
        } catch (Throwable) {
            return null;
        }

        return $site->enabled && $site->cmsType() === CMSType::JOOMLA ? $site : null;
    }

    /** J2-related extensions, or every listed extension with $all. */
    public function getSiteExtensions(Site $site, bool $all): array
    {
        $extensions = (array) $site->getConfig()->get('extensions.list', []);
        $items      = $all
            ? array_map(fn($e) => self::item((object) $e), array_values($extensions))
            : ($this->auditSite($extensions, null)?->lists['related'] ?? []);

        usort($items, fn($a, $b) => strcasecmp($a['name'], $b['name']));

        return $items;
    }

    public function hasRemover(Site $site): bool
    {
        foreach ((array) $site->getConfig()->get('extensions.list', []) as $ext) {
            $ext = (object) $ext;

            if (($ext->type ?? '') === 'package' && ($ext->element ?? '') === 'pkg_extremover') {
                return true;
            }
        }

        return false;
    }

    /**
     * akeeba: site has Akeeba Backup Pro linked; ok: a successful backup started within BACKUP_MAX_AGE; when: its UTC start.
     * Without Akeeba Backup the caller falls back to an explicit confirmation.
     */
    public function getBackupGate(Site $site): object
    {
        $gate = (object) ['akeeba' => false, 'ok' => false, 'when' => null, 'error' => false];

        if (!$site->hasAkeebaBackup(true)) {
            return $gate;
        }

        $gate->akeeba = true;

        try {
            $records = $site->akeebaBackupGetBackups(false, 0, 20);
        } catch (Throwable $e) {
            $this->getContainer()->logger->warning('J2Commerce audit: backup list unreadable for site ' . $site->getId() . ': ' . $e::class);
            $gate->error = true;

            return $gate;
        }

        foreach ($records as $record) {
            $start = strtotime(($record->backupstart ?? '') . ' UTC');

            // Only a full-site backup makes an uninstall recoverable; database-only and file-only runs don't count.
            $full = !isset($record->type) || strtolower((string) $record->type) === 'full';

            if ($full && in_array(strtolower((string) ($record->meta ?? '')), ['ok', 'complete'], true) && $start && $start >= time() - self::BACKUP_MAX_AGE) {
                $gate->ok   = true;
                $gate->when = gmdate('Y-m-d H:i', $start);

                break;
            }
        }

        return $gate;
    }

    /**
     * Uninstalls the given extension IDs through the site's Extension Remover API.
     * Only IDs present in the site's last extension refresh are sent. Returns one result per ID.
     */
    public function uninstall(Site $site, array $ids): array
    {
        $known = [];

        foreach ((array) $site->getConfig()->get('extensions.list', []) as $ext) {
            $item                     = self::item((object) $ext);
            $known[$item['id']] = $item;
        }

        $targets = array_values(array_intersect_key($known, array_flip($ids)));
        usort($targets, fn($a, $b) => (self::REMOVE_ORDER[$a['type']] ?? 9) <=> (self::REMOVE_ORDER[$b['type']] ?? 9));

        $client  = $this->getContainer()->httpFactory->makeClient(cache: false);
        $user    = $this->getContainer()->userManager->getUser();
        $results = [];

        foreach ($targets as $item) {
            // The site refuses the call unless the row with this ID is still the extension the operator selected.
            [$url, $options] = $this->getRequestOptions($site, '/index.php/v1/extremover/extension/' . $item['id'] . '?'
                . http_build_query(['type' => $item['type'], 'element' => $item['element'], 'folder' => $item['folder']]));

            try {
                $body    = json_decode((string) $client->delete($url, $options)->getBody());
                $removed = (bool) ($body->data->attributes->removed ?? false);
                $message = implode(' ', (array) ($body->data->attributes->messages ?? []));
            } catch (RequestException $e) {
                // Guzzle 8 (Panopticon 2.6.0) keeps getResponse() only on exceptions which carry a response.
                // DELETE WHEN: the live Panopticon is >= 2.6.0; then catch ResponseException instead.
                $response = method_exists($e, 'getResponse') ? $e->getResponse() : null;
                $body    = json_decode((string) $response?->getBody());
                $removed = false;
                $message = (string) ($body->errors[0]->title ?? ('HTTP ' . ($response?->getStatusCode() ?? 'error')));
            } catch (Throwable $e) {
                $removed = false;
                $message = 'Connection failed: ' . $e::class;
            }

            // Warning level so this audit trail survives Panopticon's default log_level.
            $this->getContainer()->logger->warning(sprintf(
                'J2Commerce audit: user %d uninstall of extension %d (%s %s) on site %d: %s',
                $user->getId(), $item['id'], $item['type'], $item['element'], $site->getId(), $removed ? 'removed' : 'failed - ' . $message
            ));

            $results[] = ['name' => $item['name'], 'type' => $item['type'], 'removed' => $removed, 'message' => $message];
        }

        return $results;
    }

    // Panopticon 2.6.0 removed User::authorise() and the panopticon.view privilege; canViewSite() replaces both.
    // DELETE WHEN: the live Panopticon is >= 2.6.0; then call canViewSite() directly.
    private static function canView(User $user, Site $site): bool
    {
        return method_exists($user, 'canViewSite') ? $user->canViewSite($site) : $user->authorise('panopticon.view', $site);
    }

    private static function item(object $ext): array
    {
        return [
            'id'        => (int) ($ext->extension_id ?? 0),
            'name'      => (string) ($ext->name ?? ''),
            'version'   => (string) ($ext->version->current ?? ''),
            'new'       => (string) ($ext->version->new ?? ''),
            'type'      => (string) ($ext->type ?? ''),
            'element'   => (string) ($ext->element ?? ''),
            'folder'    => (string) ($ext->folder ?? ''),
            'client'    => (string) ($ext->client_s ?? ''),
            'enabled'   => (string) ($ext->enabled ?? '1') !== '0',
            'locked'    => (bool) ($ext->locked ?? false) || (bool) ($ext->protected ?? false),
        ];
    }

    /** Null when the site has nothing J2Commerce- or J2Store-related. */
    private function auditSite(array $extensions, ?string $latest): ?object
    {
        $j2c = $j2store = null;
        $lists = array_fill_keys([...self::BUCKETS, 'related'], []);
        $related = false;

        foreach ($extensions as $ext) {
            $ext     = (object) $ext;
            $element = strtolower((string) ($ext->element ?? ''));
            $folder  = strtolower((string) ($ext->folder ?? ''));
            $type    = (string) ($ext->type ?? '');
            $current = (string) ($ext->version->current ?? '');
            $new     = (string) ($ext->version->new ?? '');
            // The migrator's j2store3 adapter is J2Commerce code, not a J2Store leftover.
            $isStore = $folder === 'j2store' || (str_contains($element, 'j2store') && $folder !== 'j2commercemigrator');

            if (!$isStore && !str_contains($element, 'j2commerce') && $folder !== 'j2commerce') {
                continue;
            }

            $related = true;

            // Match on type too: OSMap ships a plugin whose element is also com_j2store.
            match (true) {
                $type === 'package' && $element === 'pkg_j2commerce'                    => $j2c = $current,
                $type === 'component' && $element === 'com_j2commerce' && $j2c === null => $j2c = $current,
                $type === 'component' && $element === 'com_j2store'                     => $j2store = $current,
                default                                                                 => null,
            };

            $item = self::item($ext);
            $lists['related'][] = $item;

            if ($isStore) {
                $lists['j2storeCount'][] = $item;
            }

            if (!$item['enabled']) {
                $lists['disabled'][] = $item;
            }

            if ($new !== '' && $current !== '' && version_compare($new, $current, '>')) {
                $lists['updates'][] = $item;
            }
        }

        if (!$related) {
            return null;
        }

        $status = match (true) {
            $j2c === null && $j2store !== null => 'j2store',
            $j2c !== null && $j2store !== null => 'migrating',
            $j2c !== null && $latest !== null && version_compare($j2c, $latest, '<') => 'outdated',
            $j2c === null                      => 'orphans',
            default                            => 'current',
        };

        return (object) [
            'status'       => $status,
            'j2c'          => $j2c,
            'j2store'      => $j2store,
            'j2storeCount' => count($lists['j2storeCount']),
            'disabled'     => count($lists['disabled']),
            'updates'      => count($lists['updates']),
            'lists'        => $lists,
        ];
    }
}
