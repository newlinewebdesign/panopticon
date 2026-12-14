<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Library\Onboarding;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Container;
use Akeeba\Panopticon\Model\Site;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Onboarding template (Rooms v21.53). One template for every site: managed site settings, a Backblaze Akeeba profile
 * and a nightly backup task. State lives in #__akeeba_common under onboarding.* keys, never in site config, so a site
 * form save cannot drop it. Requests (Apply) and results (sweep) use separate keys so neither clobbers the other.
 */
final class Engine
{
    public const KEY_TEMPLATE = 'onboarding.template';
    public const KEY_META     = 'onboarding.meta';
    public const KEY_SITE     = 'onboarding.site.';
    public const KEY_REQ      = 'onboarding.req.';
    public const TASK_TYPE    = 'onboardingsweep';
    private const TZ          = 'America/Chicago';

    /** @var array<string, array{ok: bool, bb: ?array, info: array}> */
    private array $credCache = [];

    public function __construct(private Container $c, private LoggerInterface $log = new NullLogger()) {}

    // ---------------------------------------------------------------- storage

    public function get(string $key): ?array
    {
        $db = $this->c->db;
        $v  = $db->setQuery(
            $db->getQuery(true)->select($db->quoteName('value'))->from($db->quoteName('#__akeeba_common'))
                ->where($db->quoteName('key') . ' = ' . $db->quote($key))
        )->loadResult();

        if (!is_string($v) || $v === '') {
            return null;
        }

        $d = json_decode($v, true);

        return is_array($d) ? $d : null;
    }

    /**
     * Panopticon's SaveSiteTrait (run inside akeebaBackupGetProfiles on a failed connection) leaves the connection at
     * autocommit = 0, so any later write would be rolled back at exit. Restore it before every write.
     */
    private function autocommit(): void
    {
        $this->c->db->setQuery('SET autocommit = 1')->execute();
    }

    public function put(string $key, array $value): void
    {
        $this->autocommit();
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $db   = $this->c->db;
        $db->setQuery(
            'INSERT INTO ' . $db->quoteName('#__akeeba_common') . ' (' . $db->quoteName('key') . ', ' . $db->quoteName('value') . ') VALUES ('
            . $db->quote($key) . ', ' . $db->quote($json) . ') ON DUPLICATE KEY UPDATE ' . $db->quoteName('value') . ' = VALUES(' . $db->quoteName('value') . ')'
        )->execute();
    }

    public function delete(string $key): void
    {
        $this->autocommit();
        $db = $this->c->db;
        $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__akeeba_common'))->where($db->quoteName('key') . ' = ' . $db->quote($key)))->execute();
    }

    public function template(): ?array
    {
        return $this->get(self::KEY_TEMPLATE);
    }

    // ---------------------------------------------------------------- template validation

    /** @return array{0: ?array, 1: string[]} [clean input, errors] */
    public static function validate(mixed $in): array
    {
        $e = [];

        if (!is_array($in)) {
            return [null, ['template must be an object']];
        }

        $b = static fn ($v) => is_bool($v) ? $v : null;
        $i = static function ($v, int $lo, int $hi, string $n) use (&$e) {
            if (!is_int($v) && !(is_string($v) && ctype_digit($v))) { $e[] = "$n must be a whole number"; return $lo; }
            $v = (int) $v;
            if ($v < $lo || $v > $hi) { $e[] = "$n must be between $lo and $hi"; }
            return $v;
        };
        $hm = static function ($v, string $n) use (&$e) {
            if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) { $e[] = "$n must be HH:MM"; return '00:00'; }
            return $v;
        };
        $bw = static function ($v, string $n) use (&$e) {
            if ($v === null || $v === '') { return null; }
            if (!is_string($v) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $v)) { $e[] = "$n must be a Bitwarden entry ID"; return null; }
            return $v;
        };

        $s = (array) ($in['site'] ?? []);
        $p = (array) ($in['profile'] ?? []);
        $t = (array) ($in['task'] ?? []);
        $w = (array) ($in['bitwarden'] ?? []);
        $cs = (array) ($p['credentialSource'] ?? []);

        $out = [
            'autoApplyNew' => $b($in['autoApplyNew'] ?? null) ?? ($e[] = 'autoApplyNew must be true or false') && false,
            'site' => [
                'backupOnUpdate'       => $b($s['backupOnUpdate'] ?? null) ?? ($e[] = 'site.backupOnUpdate must be true or false') && false,
                'updateBackupProfile'  => in_array($s['updateBackupProfile'] ?? null, ['backblaze', 'keep'], true) ? $s['updateBackupProfile'] : ($e[] = 'site.updateBackupProfile is invalid') && false,
                'coreUpdateInstall'    => in_array($s['coreUpdateInstall'] ?? null, ['', 'none', 'patch', 'minor', 'major'], true) ? $s['coreUpdateInstall'] : ($e[] = 'site.coreUpdateInstall is invalid') && false,
                'coreUpdateWhen'       => in_array($s['coreUpdateWhen'] ?? null, ['immediately', 'time'], true) ? $s['coreUpdateWhen'] : ($e[] = 'site.coreUpdateWhen is invalid') && false,
                'extensionsUpdateWhen' => in_array($s['extensionsUpdateWhen'] ?? null, ['immediately', 'time'], true) ? $s['extensionsUpdateWhen'] : ($e[] = 'site.extensionsUpdateWhen is invalid') && false,
                'emailOnError'         => $b($s['emailOnError'] ?? null) ?? ($e[] = 'site.emailOnError must be true or false') && false,
                'emailAfter'           => $b($s['emailAfter'] ?? null) ?? ($e[] = 'site.emailAfter must be true or false') && false,
                'emailCc'              => '',
                'sslWarnDays'          => $i($s['sslWarnDays'] ?? null, 1, 365, 'site.sslWarnDays'),
                'domainWarnDays'       => $i($s['domainWarnDays'] ?? null, 1, 730, 'site.domainWarnDays'),
                'backupMaxAgeHours'    => $i($s['backupMaxAgeHours'] ?? null, 1, 2160, 'site.backupMaxAgeHours'),
            ],
            'profile' => [
                'name'             => '',
                'bucket'           => '',
                'directoryPattern' => '',
                'remoteKeep'       => $i($p['remoteKeep'] ?? null, 1, 60, 'profile.remoteKeep'),
                'localKeep'        => $i($p['localKeep'] ?? null, 1, 60, 'profile.localKeep'),
                'chunkMb'          => $i($p['chunkMb'] ?? null, 5, 500, 'profile.chunkMb'),
                'baseProfileId'    => $i($p['baseProfileId'] ?? null, 1, 100000, 'profile.baseProfileId'),
                'credentialSource' => [
                    'siteId'    => $i($cs['siteId'] ?? null, 1, 10000000, 'profile.credentialSource.siteId'),
                    'profileId' => $i($cs['profileId'] ?? null, 1, 100000, 'profile.credentialSource.profileId'),
                ],
            ],
            'task' => [
                'windowStart'    => $hm($t['windowStart'] ?? null, 'task.windowStart'),
                'windowEnd'      => $hm($t['windowEnd'] ?? null, 'task.windowEnd'),
                'stepMinutes'    => $i($t['stepMinutes'] ?? null, 5, 60, 'task.stepMinutes'),
                'emailOnFail'    => $b($t['emailOnFail'] ?? null) ?? ($e[] = 'task.emailOnFail must be true or false') && false,
                'emailOnSuccess' => $b($t['emailOnSuccess'] ?? null) ?? ($e[] = 'task.emailOnSuccess must be true or false') && false,
            ],
            'bitwarden' => [
                'keyIdEntry'  => $bw($w['keyIdEntry'] ?? null, 'bitwarden.keyIdEntry'),
                'appKeyEntry' => $bw($w['appKeyEntry'] ?? null, 'bitwarden.appKeyEntry'),
            ],
            'exceptions' => [],
        ];

        $cc = $s['emailCc'] ?? '';
        if (!is_string($cc) || strlen($cc) > 500) { $e[] = 'site.emailCc is invalid'; }
        else {
            $cc = trim($cc);
            foreach ($cc === '' ? [] : array_map('trim', explode(',', $cc)) as $addr) {
                if (filter_var($addr, FILTER_VALIDATE_EMAIL) === false) { $e[] = 'site.emailCc has an invalid address'; break; }
            }
            $out['site']['emailCc'] = $cc;
        }

        $name = $p['name'] ?? null;
        if (!is_string($name) || ($name = trim($name)) === '' || mb_strlen($name) > 100 || preg_match('/[\x00-\x1F<>]/', $name)) { $e[] = 'profile.name must be 1 to 100 plain characters'; }
        else { $out['profile']['name'] = $name; }

        $bucket = $p['bucket'] ?? null;
        if (!is_string($bucket) || !preg_match('/^[a-z0-9-]{6,63}$/', $bucket)) { $e[] = 'profile.bucket must be 6 to 63 lowercase letters, digits or dashes'; }
        else { $out['profile']['bucket'] = $bucket; }

        $dir = $p['directoryPattern'] ?? null;
        if (!is_string($dir) || !str_starts_with($dir, '/') || !str_contains($dir, '{slug}') || strlen($dir) > 200 || !preg_match('#^[A-Za-z0-9/_\-.{}]+$#', $dir) || str_contains($dir, '..')) { $e[] = 'profile.directoryPattern must start with / and contain {slug}'; }
        else { $out['profile']['directoryPattern'] = $dir; }

        $ex = $in['exceptions'] ?? [];
        if (!is_array($ex) || count($ex) > 1000) { $e[] = 'exceptions must be a list of site ids'; }
        else {
            foreach ($ex as $x) {
                if (!is_int($x) || $x < 1) { $e[] = 'exceptions must be a list of site ids'; break; }
            }
            $out['exceptions'] = array_values(array_unique(array_filter($ex, 'is_int')));
        }

        return [$e === [] ? $out : null, $e];
    }

    /** Saves a validated template; bumps the version only when the content changed. */
    public function saveTemplate(array $clean): array
    {
        $old = $this->template();
        $now = gmdate('Y-m-d\TH:i:s\Z');

        if ($old !== null) {
            $prev = $old;
            unset($prev['version'], $prev['updatedAt'], $prev['adoptAfterSiteId']);
            if (json_encode($prev) === json_encode($clean)) {
                return $old;
            }
        }

        $tpl = $clean + [
            'version'          => (int) ($old['version'] ?? 0) + 1,
            'updatedAt'        => $now,
            'adoptAfterSiteId' => (int) ($old['adoptAfterSiteId'] ?? $this->maxSiteId()),
        ];
        $this->put(self::KEY_TEMPLATE, $tpl);

        return $tpl;
    }

    private function maxSiteId(): int
    {
        $db = $this->c->db;

        return (int) $db->setQuery($db->getQuery(true)->select('MAX(' . $db->quoteName('id') . ')')->from($db->quoteName('#__sites')))->loadResult();
    }

    // ---------------------------------------------------------------- requests

    /** @param int[]|string $siteIds */
    public function request(array|string $siteIds, string $mode): int
    {
        $tpl = $this->template();
        $ids = $siteIds === 'all' ? $this->enabledSiteIds() : array_map('intval', $siteIds);
        $ex  = array_map('intval', (array) ($tpl['exceptions'] ?? []));
        $n   = 0;

        foreach ($ids as $id) {
            if ($id < 1 || ($siteIds === 'all' && in_array($id, $ex, true))) {
                continue;
            }
            $this->put(self::KEY_REQ . $id, ['mode' => $mode === 'apply' ? 'apply' : 'dry', 'at' => gmdate('Y-m-d\TH:i:s\Z')]);
            $n++;
        }

        return $n;
    }

    /** @return int[] */
    public function enabledSiteIds(): array
    {
        $db = $this->c->db;

        return array_map('intval', $db->setQuery(
            $db->getQuery(true)->select($db->quoteName('id'))->from($db->quoteName('#__sites'))->where($db->quoteName('enabled') . ' = 1')->order($db->quoteName('id'))
        )->loadColumn());
    }

    // ---------------------------------------------------------------- status

    public function status(): array
    {
        $tpl  = $this->template();
        $meta = $this->get(self::KEY_META) ?? [];
        $db   = $this->c->db;
        $rows = $db->setQuery(
            $db->getQuery(true)->select([$db->quoteName('id'), $db->quoteName('name'), $db->quoteName('url'), $db->quoteName('enabled')])
                ->from($db->quoteName('#__sites'))->order($db->quoteName('id'))
        )->loadAssocList();
        $ex   = array_map('intval', (array) ($tpl['exceptions'] ?? []));
        $out  = [];

        foreach ($rows as $r) {
            $id  = (int) $r['id'];
            $st  = $this->get(self::KEY_SITE . $id) ?? [];
            $req = $this->get(self::KEY_REQ . $id);
            $applied = isset($st['appliedVersion']) ? (int) $st['appliedVersion'] : null;

            $state = match (true) {
                in_array($id, $ex, true)                 => 'excluded',
                $req !== null                            => 'pending',
                ($st['state'] ?? '') === 'waiting_akeeba' => 'waiting_akeeba',
                ($st['state'] ?? '') === 'error'          => 'error',
                $applied !== null && $tpl !== null && $applied < (int) $tpl['version'] => 'behind',
                $applied !== null                        => 'applied',
                $tpl !== null && !empty($tpl['autoApplyNew']) && $id > (int) ($tpl['adoptAfterSiteId'] ?? PHP_INT_MAX) && (int) $r['enabled'] === 1 => 'pending',
                default                                  => 'not_adopted',
            };

            $out[] = [
                'id'             => $id,
                'name'           => (string) $r['name'],
                'url'            => preg_replace('#/api/?$#', '', (string) $r['url']),
                'state'          => $state,
                'appliedVersion' => $applied,
                'profileId'      => isset($st['profileId']) ? (int) $st['profileId'] : null,
                'taskId'         => isset($st['taskId']) ? (int) $st['taskId'] : null,
                'slot'           => $st['slot'] ?? null,
                'message'        => $st['message'] ?? null,
                'at'             => $st['at'] ?? null,
                'plan'           => $st['plan'] ?? null,
                'planAt'         => $st['planAt'] ?? null,
            ];
        }

        return [
            'version'            => $tpl === null ? null : (int) $tpl['version'],
            'lastSweepAt'        => $meta['lastSweepAt'] ?? null,
            'sweepTaskInstalled' => $this->sweepTaskInstalled(),
            'sites'              => $out,
        ];
    }

    public function sweepTaskInstalled(): bool
    {
        $db = $this->c->db;

        return (int) $db->setQuery(
            $db->getQuery(true)->select('COUNT(*)')->from($db->quoteName('#__tasks'))
                ->where($db->quoteName('type') . ' = ' . $db->quote(self::TASK_TYPE))->where($db->quoteName('enabled') . ' = 1')
        )->loadResult() > 0;
    }

    // ---------------------------------------------------------------- credentials

    public function credentialInfo(?array $tpl = null): array
    {
        $tpl ??= $this->template();
        if ($tpl === null) {
            return ['ok' => false, 'siteName' => null, 'profileName' => null, 'keyIdFingerprint' => null, 'appKeyFingerprint' => null, 'error' => 'No template saved yet.'];
        }

        return $this->credentials((int) $tpl['profile']['credentialSource']['siteId'], (int) $tpl['profile']['credentialSource']['profileId'])['info'];
    }

    /** @return array{ok: bool, bb: ?array, info: array} */
    private function credentials(int $siteId, int $profileId): array
    {
        $k = "$siteId/$profileId";
        if (isset($this->credCache[$k])) {
            return $this->credCache[$k];
        }

        $info = ['ok' => false, 'siteName' => null, 'profileName' => null, 'keyIdFingerprint' => null, 'appKeyFingerprint' => null, 'error' => null];
        $bb   = null;

        try {
            $site = $this->site($siteId);
            $info['siteName'] = (string) $site->getFieldValue('name');
            foreach ($site->akeebaBackupGetProfiles(true) as $p) {
                if ((int) ($p->id ?? 0) === $profileId) { $info['profileName'] = (string) ($p->name ?? ''); }
            }
            $cfg = json_decode((string) $this->connector($site)->exportConfiguration($profileId)->configuration, true) ?: [];
            $b   = $cfg['engine']['postproc']['backblaze'] ?? null;
            if (($cfg['akeeba']['advanced']['postproc_engine'] ?? '') !== 'backblaze' || !is_array($b) || ($b['accountId'] ?? '') === '' || ($b['applicationKey'] ?? '') === '') {
                $info['error'] = 'The source profile is not a Backblaze profile with keys.';
            } else {
                $bb = $b;
                $info['ok'] = true;
                $info['keyIdFingerprint']  = substr(hash('sha256', (string) $b['accountId']), 0, 8);
                $info['appKeyFingerprint'] = substr(hash('sha256', (string) $b['applicationKey']), 0, 8);
            }
        } catch (\Throwable $e) {
            $this->log->warning('Onboarding: credential source unreadable: ' . get_class($e));
            $info['error'] = 'The source site or profile could not be read.';
        }

        return $this->credCache[$k] = ['ok' => $info['ok'], 'bb' => $bb, 'info' => $info];
    }

    // ---------------------------------------------------------------- sweep

    /** Processes pending sites until the time budget runs out. Returns the number of sites processed. */
    public function sweep(float $budgetSeconds = 100.0): int
    {
        $start = microtime(true);
        $tpl   = $this->template();
        $this->put(self::KEY_META, ['lastSweepAt' => gmdate('Y-m-d\TH:i:s\Z')]);

        if ($tpl === null) {
            return 0;
        }

        // Panopticon runs several task workers: only one sweep at a time (2026-12-01: two overlapping sweeps turned
        // queued previews into applies). The lock is per connection and released at the end or on exit.
        $db = $this->c->db;
        if ((int) $db->setQuery("SELECT GET_LOCK('panopticon_onboarding_sweep', 0)")->loadResult() !== 1) {
            $this->log->info('Onboarding: another sweep is running');
            return 0;
        }

        try {
            return $this->sweepLocked($tpl, $start, $budgetSeconds);
        } finally {
            $db->setQuery("SELECT RELEASE_LOCK('panopticon_onboarding_sweep')")->execute();
        }
    }

    private function sweepLocked(array $tpl, float $start, float $budgetSeconds): int
    {
        $n   = 0;
        $ex  = array_map('intval', (array) ($tpl['exceptions'] ?? []));
        $new = !empty($tpl['autoApplyNew']) ? (int) ($tpl['adoptAfterSiteId'] ?? PHP_INT_MAX) : PHP_INT_MAX;

        foreach ($this->enabledSiteIds() as $id) {
            if (microtime(true) - $start > $budgetSeconds) {
                break;
            }

            // Mode comes ONLY from a request this sweep claimed, or from facts stored for the site — never from a
            // computed status, which can be stale by the time the loop reaches the site.
            $mode = $this->claimRequest($id);
            $st   = $this->get(self::KEY_SITE . $id);

            if ($mode === null && $st === null && $id > $new) {
                $mode = 'apply';   // a site added after the template: auto-apply
            }
            if ($mode === null && ($st['state'] ?? '') === 'waiting_akeeba' && !empty($st['autoRetry'])) {
                $mode = 'apply';   // an apply that is waiting for Akeeba to link
            }
            if ($mode === null || in_array($id, $ex, true)) {
                continue;
            }
            $row = ['id' => $id];

            try {
                $this->applyToSite((int) $row['id'], $tpl, $mode === 'dry');
            } catch (\Throwable $e) {
                $this->log->error(sprintf('Onboarding: site %d failed: %s', $row['id'], get_class($e) . ' ' . preg_replace('/_akeebaAuth=[^&\s]+/', 'X', $e->getMessage())));
                $st = $this->get(self::KEY_SITE . $row['id']) ?? [];
                $st['state']   = $mode === 'dry' ? ($st['state'] ?? 'not_adopted') : 'error';
                $st['message'] = 'The change could not be completed. Details are in the Panopticon log (onboardingsweep).';
                $st['at']      = gmdate('Y-m-d\TH:i:s\Z');
                if ($mode === 'dry') { $st['plan'] = ['Preview failed: the site could not be read.']; $st['planAt'] = $st['at']; }
                $this->put(self::KEY_SITE . $row['id'], $st);
            }
            $n++;
        }

        return $n;
    }

    /** Atomically takes a queued request: only the sweep whose DELETE removes the row acts on it. */
    private function claimRequest(int $id): ?string
    {
        $req = $this->get(self::KEY_REQ . $id);
        if ($req === null) {
            return null;
        }
        $this->autocommit();
        $db = $this->c->db;
        $db->setQuery($db->getQuery(true)->delete($db->quoteName('#__akeeba_common'))->where($db->quoteName('key') . ' = ' . $db->quote(self::KEY_REQ . $id)))->execute();

        return $db->getAffectedRows() === 1 ? (($req['mode'] ?? '') === 'apply' ? 'apply' : 'dry') : null;
    }

    /** One site. $dry = compute the plan only. Every step is idempotent. */
    public function applyToSite(int $id, array $tpl, bool $dry): array
    {
        $site  = $this->site($id);
        $st    = $this->get(self::KEY_SITE . $id) ?? [];
        $plan  = [];
        $now   = gmdate('Y-m-d\TH:i:s\Z');
        $cfg   = $site->getConfig();

        // 1. managed site settings (backup_profile comes after the profile is known)
        $want = $this->siteSettings($tpl);
        $plan = array_merge($plan, $this->settingsPlan($cfg, $want));

        // 2. Akeeba Backup reachable?
        $profiles = null;
        try {
            $profiles = $site->akeebaBackupGetProfiles(false);
        } catch (\Throwable $e) {
            $this->log->info(sprintf('Onboarding: site %d Akeeba not reachable (%s)', $id, get_class($e)));
        }

        if ($profiles === null) {
            if ($dry) {
                $plan[] = 'Akeeba Backup is not connected yet: the profile and nightly backup wait until it is.';
                return $this->finishDry($id, $st, $plan, $now);
            }
            $this->writeSettings($id, $want);
            $st = array_merge($st, ['state' => 'waiting_akeeba', 'autoRetry' => true, 'message' => 'Akeeba Backup is not connected to this site yet. Retrying every 5 minutes.', 'at' => $now]);
            $this->put(self::KEY_SITE . $id, $st);
            return $st;
        }

        // 3. credentials + profile
        $cs   = $tpl['profile']['credentialSource'];
        $cred = $this->credentials((int) $cs['siteId'], (int) $cs['profileId']);
        if (!$cred['ok']) {
            throw new \RuntimeException('Credential source not usable: ' . ($cred['info']['error'] ?? ''));
        }
        $hash = $this->profileHash($tpl, $cred['info']);
        $ids  = [];
        foreach ($profiles as $p) { $ids[(int) ($p->id ?? 0)] = (string) ($p->name ?? ''); }

        $profileId = null;
        $stamped   = (int) ($st['profileId'] ?? 0);

        if ($stamped > 0 && isset($ids[$stamped]) && ($st['profileHash'] ?? '') === $hash) {
            $profileId = $stamped;
        } elseif ($stamped === 0 || !isset($ids[$stamped])) {
            $profileId = $this->findReusable($site, $ids, $tpl, $cred['info']);
            if ($profileId !== null) {
                $plan[] = sprintf('Use the existing profile #%d "%s" for the template.', $profileId, $ids[$profileId]);
            }
        }

        $created = false;
        if ($profileId === null) {
            $name = $stamped > 0 ? sprintf('%s v%d', $tpl['profile']['name'], (int) $tpl['version']) : $tpl['profile']['name'];
            $plan[] = sprintf('Create the Akeeba profile "%s": a copy of profile #%d with its filters, Backblaze %s%s, keep %d remote and %d local.',
                $name, $tpl['profile']['baseProfileId'], $tpl['profile']['bucket'], $this->directory($tpl, $site), $tpl['profile']['remoteKeep'], $tpl['profile']['localKeep']);
            if (!$dry) {
                $profileId = $this->createProfile($site, $tpl, $cred['bb'], $name, array_keys($ids));
                $created   = true;
            }
        }

        if ($tpl['site']['updateBackupProfile'] === 'backblaze') {
            $want['config.core_update.backup_profile'] = $profileId === null ? '(new profile)' : (string) $profileId;
            $cur = (string) $cfg->get('config.core_update.backup_profile', '');
            if ($cur !== $want['config.core_update.backup_profile']) {
                $plan[] = sprintf('Pre-update backup profile: %s → %s.', $cur === '' ? 'Akeeba default' : '#' . $cur, $profileId === null ? 'the new profile' : '#' . $profileId);
            }
        }

        // 4. nightly task
        [$taskPlan, $taskId, $slot] = $this->ensureTask($site, $tpl, $profileId, (int) ($st['taskId'] ?? 0), $dry);
        $plan = array_merge($plan, $taskPlan);

        if ($dry) {
            return $this->finishDry($id, $st, $plan, $now);
        }

        if ($profileId !== null && $tpl['site']['updateBackupProfile'] === 'backblaze') {
            $want['config.core_update.backup_profile'] = (string) $profileId;
        } else {
            unset($want['config.core_update.backup_profile']);
        }
        $this->writeSettings($id, $want);

        $st = [
            'state' => 'applied', 'appliedVersion' => (int) $tpl['version'], 'profileId' => $profileId, 'profileHash' => $hash,
            'taskId' => $taskId, 'slot' => $slot, 'message' => $created ? 'Profile created.' : null, 'at' => $now,
            'plan' => $plan, 'planAt' => $now, 'applied' => $plan,
        ];
        $this->put(self::KEY_SITE . $id, $st);
        $this->log->notice(sprintf('Onboarding: site %d applied template v%d (%d changes)', $id, $tpl['version'], count($plan)));

        return $st;
    }

    private function finishDry(int $id, array $st, array $plan, string $now): array
    {
        $st['plan']   = $plan;
        $st['planAt'] = $now;
        $this->put(self::KEY_SITE . $id, $st);

        return $st;
    }

    // ---------------------------------------------------------------- settings

    /** @return array<string, mixed> config path => value, typed like Panopticon's own form writes them */
    private function siteSettings(array $tpl): array
    {
        $s = $tpl['site'];

        // A blank CC means "leave each site's own CC alone" (site 1 and 15 carry their own).
        return array_filter([
            'config.core_update.backup_on_update' => $s['backupOnUpdate'] ? '1' : '0',
            'config.core_update.install'          => $s['coreUpdateInstall'],
            'config.core_update.when'             => $s['coreUpdateWhen'],
            'config.core_update.email_error'      => $s['emailOnError'],
            'config.core_update.email_after'      => $s['emailAfter'],
            'config.core_update.email.cc'         => $s['emailCc'],
            'config.extensions_update.when'       => $s['extensionsUpdateWhen'],
            'config.ssl.warning'                  => (string) $s['sslWarnDays'],
            'config.domain.warning'               => (string) $s['domainWarnDays'],
            'config.backup.max_age'               => (string) $s['backupMaxAgeHours'],
        ], fn ($v, $k) => !($k === 'config.core_update.email.cc' && $v === ''), ARRAY_FILTER_USE_BOTH);
    }

    private const LABELS = [
        'config.core_update.backup_on_update' => 'Backup before updates',
        'config.core_update.install'          => 'Core updates install',
        'config.core_update.when'             => 'Core updates when',
        'config.core_update.email_error'      => 'Email on update error',
        'config.core_update.email_after'      => 'Email after update',
        'config.core_update.email.cc'         => 'Update email CC',
        'config.extensions_update.when'       => 'Extension updates when',
        'config.ssl.warning'                  => 'SSL warning days',
        'config.domain.warning'               => 'Domain warning days',
        'config.backup.max_age'               => 'Backup max age hours',
    ];

    private function settingsPlan($cfg, array $want): array
    {
        $plan = [];
        foreach ($want as $path => $v) {
            $cur = $cfg->get($path, null);
            if (!$this->same($cur, $v)) {
                $plan[] = sprintf('%s: %s → %s.', self::LABELS[$path] ?? $path, $this->word($cur, $path), $this->word($v, $path));
            }
        }
        return $plan;
    }

    private function same(mixed $a, mixed $b): bool
    {
        if ($b === '') { return $a === null || $a === ''; }   // Registry::get() returns the default for ''
        if (is_bool($b)) { return $a !== null && (bool) $a === $b && $a !== '0' && $a !== 'false'; }
        return $a !== null && (string) (is_bool($a) ? (int) $a : $a) === (string) $b;
    }

    private function word(mixed $v, string $path): string
    {
        if ($v === null) { return 'not set'; }
        if (is_bool($v)) { return $v ? 'on' : 'off'; }
        if ($path === 'config.core_update.backup_on_update') { return in_array((string) $v, ['1', 'true'], true) ? 'on' : 'off'; }
        if ($path === 'config.core_update.install' && $v === '') { return 'Panopticon default'; }
        return $v === '' ? 'blank' : (string) $v;
    }

    /**
     * Read-modify-write with compare-and-swap: the UPDATE lands only if config is still the value read, so a concurrent
     * site-info refresh is never clobbered (5 tries). Plain SQL, so MySQL and MariaDB behave the same.
     */
    private function writeSettings(int $id, array $want): void
    {
        $this->autocommit();
        $db   = $this->c->db;
        $want = array_filter($want, fn ($p) => (bool) preg_match('/^config(\.[a-z_]+)+$/', $p), ARRAY_FILTER_USE_KEY);

        for ($try = 0; $try < 5; $try++) {
            $raw  = (string) $db->setQuery($db->getQuery(true)->select($db->quoteName('config'))->from($db->quoteName('#__sites'))->where($db->quoteName('id') . ' = ' . (int) $id))->loadResult();
            $reg  = new \Awf\Registry\Registry($raw);
            $miss = array_filter($want, fn ($v, $p) => !$this->same($reg->get($p, null), $v), ARRAY_FILTER_USE_BOTH);
            if ($miss === []) {
                return;
            }
            foreach ($miss as $p => $v) { $reg->set($p, $v); }
            $new = $reg->toString();
            if ($new === '' || json_decode($new) === null) { throw new \RuntimeException('Config encode failed'); }
            $db->setQuery(
                'UPDATE ' . $db->quoteName('#__sites') . ' SET ' . $db->quoteName('config') . ' = ' . $db->quote($new)
                . ' WHERE ' . $db->quoteName('id') . ' = ' . (int) $id . ' AND MD5(' . $db->quoteName('config') . ') = ' . $db->quote(md5($raw))
            )->execute();
            if ($db->getAffectedRows() === 1) {
                return;
            }
            usleep(200000);
        }

        throw new \RuntimeException('Site config kept changing; settings not written');
    }

    // ---------------------------------------------------------------- profile

    private function profileHash(array $tpl, array $credInfo): string
    {
        $p = $tpl['profile'];
        unset($p['credentialSource']);

        return substr(hash('sha256', json_encode([$p, $credInfo['keyIdFingerprint'], $credInfo['appKeyFingerprint']])), 0, 16);
    }

    public function slug(Site $site): string
    {
        $host = strtolower((string) parse_url(preg_replace('#/api/?$#', '', (string) $site->getFieldValue('url')), PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        $parts = explode('.', $host);
        if (count($parts) > 1) { array_pop($parts); }
        $slug = preg_replace('/[^a-z0-9-]+/', '-', implode('-', $parts));

        return trim($slug, '-') ?: 'site-' . (int) $site->getId();
    }

    private function directory(array $tpl, Site $site): string
    {
        return str_replace('{slug}', $this->slug($site), $tpl['profile']['directoryPattern']);
    }

    /** Adopts an existing profile that already matches the template's offsite settings and keys. */
    private function findReusable(Site $site, array $ids, array $tpl, array $credInfo): ?int
    {
        $order = array_keys($ids);
        usort($order, fn ($a, $b) => (int) ($ids[$b] === $tpl['profile']['name']) <=> (int) ($ids[$a] === $tpl['profile']['name'])
            ?: (int) (bool) preg_match('/blaze|b2/i', $ids[$b]) <=> (int) (bool) preg_match('/blaze|b2/i', $ids[$a]));
        $api = $this->connector($site);

        foreach ($order as $pid) {
            try {   // every profile is checked (Kelly Fisk's offsite profile is "Default Backup Profile"); names only set the order
                $cfg = json_decode((string) $api->exportConfiguration((int) $pid)->configuration, true) ?: [];
            } catch (\Throwable) { continue; }
            $bb = $cfg['engine']['postproc']['backblaze'] ?? [];
            if (($cfg['akeeba']['advanced']['postproc_engine'] ?? '') === 'backblaze'
                && ($cfg['akeeba']['basic']['backup_type'] ?? '') === 'full'
                && ($bb['bucket'] ?? '') === $tpl['profile']['bucket']
                && substr(hash('sha256', (string) ($bb['accountId'] ?? '')), 0, 8) === $credInfo['keyIdFingerprint']
                && substr(hash('sha256', (string) ($bb['applicationKey'] ?? '')), 0, 8) === $credInfo['appKeyFingerprint']
                && (int) ($cfg['akeeba']['quota']['remotely']['enable_count_quota'] ?? 0) === 1
                && (int) ($cfg['akeeba']['quota']['remotely']['count_quota'] ?? 0) === (int) $tpl['profile']['remoteKeep']) {
                return (int) $pid;
            }
        }

        return null;
    }

    private function createProfile(Site $site, array $tpl, array $srcBb, string $name, array $before): int
    {
        $api  = $this->connector($site);
        $base = $api->exportConfiguration((int) $tpl['profile']['baseProfileId']);
        $cfg  = json_decode((string) $base->configuration, true);
        if (!is_array($cfg)) { throw new \RuntimeException('Base profile export unreadable'); }

        $cfg['engine']['postproc']['backblaze'] = array_merge((array) ($cfg['engine']['postproc']['backblaze'] ?? []), [
            'accountId'         => $srcBb['accountId'],
            'applicationKey'    => $srcBb['applicationKey'],
            'bucket'            => $tpl['profile']['bucket'],
            'directory'         => $this->directory($tpl, $site),
            'disableMultipart'  => 0,
            'chunk_upload_size' => (int) $tpl['profile']['chunkMb'],
        ]);
        $cfg['engine']['postproc']['common']['delete_after']           = 1;
        $cfg['akeeba']['advanced']['postproc_engine']                  = 'backblaze';
        $cfg['akeeba']['basic']['backup_type']                         = 'full';
        $cfg['akeeba']['quota']['remotely']['enable_count_quota']      = 1;
        $cfg['akeeba']['quota']['remotely']['count_quota']             = (int) $tpl['profile']['remoteKeep'];
        $cfg['akeeba']['quota']['enable_count_quota']                  = 1;
        $cfg['akeeba']['quota']['count_quota']                         = (int) $tpl['profile']['localKeep'];

        try {
            $api->importConfiguration(json_encode(['description' => $name, 'configuration' => json_encode($cfg), 'filters' => $base->filters]));
        } catch (\TypeError) {
            // json-backup-api ImportConfiguration throws a TypeError after a successful import (seen 2026-11-26): check the list.
        }

        foreach ($site->akeebaBackupGetProfiles(false) as $p) {
            $pid = (int) ($p->id ?? 0);
            if ($pid > 0 && !in_array($pid, $before, true)) {
                return $pid;
            }
        }

        throw new \RuntimeException('Profile import did not produce a new profile');
    }

    // ---------------------------------------------------------------- nightly task

    /** @return array{0: string[], 1: ?int, 2: ?string} */
    private function ensureTask(Site $site, array $tpl, ?int $profileId, int $stampedTask, bool $dry): array
    {
        $db    = $this->c->db;
        $rows  = $db->setQuery(
            $db->getQuery(true)->select([$db->quoteName('id'), $db->quoteName('site_id'), $db->quoteName('enabled'), $db->quoteName('cron_expression'), $db->quoteName('params')])
                ->from($db->quoteName('#__tasks'))->where($db->quoteName('type') . ' = ' . $db->quote('akeebabackup'))
        )->loadAssocList();
        $used  = [];
        $mine  = [];

        foreach ($rows as $r) {
            $p = json_decode((string) $r['params'], true) ?: [];
            if (!empty($p['run_once']) || !empty($p['enqueued_backup']) || !preg_match('/^(\d{1,2}) (\d{1,2}) \* \* \*$/', trim((string) $r['cron_expression']), $m)) {
                continue;   // one-off rows
            }
            if ((int) $r['enabled'] === 1) { $used[(int) $m[2] * 60 + (int) $m[1]] = true; }
            if ((int) $r['site_id'] === (int) $site->getId()) { $mine[] = ['id' => (int) $r['id'], 'enabled' => (int) $r['enabled'], 'profile' => (int) ($p['profile_id'] ?? 0), 'p' => $p, 'm' => sprintf('%02d:%02d', $m[2], $m[1])]; }
        }

        $emailFail = $tpl['task']['emailOnFail'] ? 1 : 0;
        $emailOk   = $tpl['task']['emailOnSuccess'] ? 1 : 0;

        // a) an enabled nightly task already runs the template profile
        foreach ($mine as $t) {
            if ($profileId !== null && $t['enabled'] === 1 && $t['profile'] === $profileId) {
                $plan = [];
                if ((int) ($t['p']['email_fail'] ?? 0) !== $emailFail || (int) ($t['p']['email_success'] ?? 0) !== $emailOk) {
                    $plan[] = sprintf('Nightly backup task #%d: email on failure %s, on success %s.', $t['id'], $emailFail ? 'on' : 'off', $emailOk ? 'on' : 'off');
                    if (!$dry) { $this->saveTaskParams($t['id'], array_merge($t['p'], ['email_fail' => $emailFail, 'email_success' => $emailOk])); }
                }
                return [$plan, $t['id'], $t['m']];
            }
        }

        // b) the template's own task exists but points at an older profile: repoint it
        foreach ($mine as $t) {
            if ($t['id'] === $stampedTask) {
                $plan = [sprintf('Nightly backup task #%d (%s): run profile %s instead of #%d.', $t['id'], $t['m'], $profileId === null ? 'the new profile' : '#' . $profileId, $t['profile'])];
                if (!$dry) {
                    $this->saveTaskParams($t['id'], array_merge($t['p'], ['profile_id' => (string) $profileId, 'email_fail' => $emailFail, 'email_success' => $emailOk]));
                    $db->setQuery($db->getQuery(true)->update($db->quoteName('#__tasks'))->set($db->quoteName('enabled') . ' = 1')->where($db->quoteName('id') . ' = ' . $t['id']))->execute();
                }
                return [$plan, $t['id'], $t['m']];
            }
        }

        // c) create one at the first free slot
        $slot = $this->freeSlot($tpl, $used);
        [$h, $mi] = array_map('intval', explode(':', $slot));
        $plan = [sprintf('Add a nightly backup at %s (Chicago time) running %s; email on failure %s.', date('g:i A', mktime($h, $mi)), $profileId === null ? 'the new profile' : 'profile #' . $profileId, $emailFail ? 'on' : 'off')];

        if ($dry) {
            return [$plan, null, $slot];
        }

        $this->autocommit();
        $task = $this->c->mvcFactory->makeTempModel('Task');
        $task->save([
            'site_id'         => (int) $site->getId(),
            'type'            => 'akeebabackup',
            'params'          => json_encode(['profile_id' => (string) $profileId, 'description' => 'Scheduled remote backup with Panopticon taken on {DATE_FORMAT_LC7}', 'email_success' => $emailOk, 'email_fail' => $emailFail]),
            'cron_expression' => sprintf('%d %d * * *', $mi, $h),
            'enabled'         => 1,
        ]);
        $newId = (int) $task->getId();
        if ($newId <= 0) { throw new \RuntimeException('Task save returned no id'); }

        // Verify params survived (the API path drops them; observation 0584).
        $raw = json_decode((string) $db->setQuery($db->getQuery(true)->select($db->quoteName('params'))->from($db->quoteName('#__tasks'))->where($db->quoteName('id') . ' = ' . $newId))->loadResult(), true) ?: [];
        if ((string) ($raw['profile_id'] ?? '') !== (string) $profileId) {
            $this->saveTaskParams($newId, ['profile_id' => (string) $profileId, 'description' => 'Scheduled remote backup with Panopticon taken on {DATE_FORMAT_LC7}', 'email_success' => $emailOk, 'email_fail' => $emailFail]);
        }

        return [$plan, $newId, $slot];
    }

    private function saveTaskParams(int $taskId, array $params): void
    {
        $this->autocommit();
        $db = $this->c->db;
        $db->setQuery($db->getQuery(true)->update($db->quoteName('#__tasks'))->set($db->quoteName('params') . ' = ' . $db->quote(json_encode($params)))->where($db->quoteName('id') . ' = ' . $taskId))->execute();
    }

    private function freeSlot(array $tpl, array $used): string
    {
        $s = array_map('intval', explode(':', $tpl['task']['windowStart']));
        $e = array_map('intval', explode(':', $tpl['task']['windowEnd']));
        $a = $s[0] * 60 + $s[1];
        $b = $e[0] * 60 + $e[1];
        if ($b < $a) { $b += 1440; }
        $step = max(5, (int) $tpl['task']['stepMinutes']);

        foreach ([0, intdiv($step, 2)] as $offset) {
            for ($m = $a + $offset; $m <= $b; $m += $step) {
                if (!isset($used[$m % 1440])) {
                    return sprintf('%02d:%02d', intdiv($m % 1440, 60), $m % 60);
                }
            }
        }

        return sprintf('%02d:%02d', $s[0], $s[1]);
    }

    // ---------------------------------------------------------------- helpers

    private function site(int $id): Site
    {
        /** @var Site $s */
        $s = $this->c->mvcFactory->makeTempModel('Site');
        $s->findOrFail($id);

        return $s;
    }

    private function connector(Site $site): object
    {
        $m = new \ReflectionMethod($site, 'getAkeebaBackupAPIConnector');

        return $m->invoke($site);
    }
}
