<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Trait\ACLTrait;
use Awf\Container\Container;
use Awf\Mvc\Controller;
use RuntimeException;

class J2commerceaudit extends Controller
{
    use ACLTrait;

    public function __construct(?Container $container = null)
    {
        // Any logged-in user; the model lists only sites they may view. Everything else is denied.
        $this->aclChecks['j2commerceaudit'] = [
            'default' => ['*'],
            'main'    => ['*'],
            'export'  => ['*'],
            // Remote uninstall is super users only.
            'site'      => ['super'],
            'uninstall' => ['super'],
            '*'         => ['ø'],
        ];

        parent::__construct($container);
    }

    public function site(): void
    {
        $this->layout = 'site';
        $this->display();
    }

    public function uninstall(): void
    {
        $this->csrfProtection();

        $siteId = $this->input->post->getInt('id', 0);
        $back   = $this->getContainer()->router->route('index.php?view=j2commerceaudit&task=site&id=' . $siteId);
        $lang   = $this->getLanguage();
        /** @var \Akeeba\Panopticon\Model\J2commerceaudit $model */
        $model  = $this->getModel();
        $site   = $model->getJoomlaSite($siteId);
        $ids    = array_slice(array_unique(array_filter(array_map('intval', (array) $this->input->post->get('eid', [], 'array')))), 0, 200);

        if ($site === null) {
            throw new RuntimeException($lang->text('AWF_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
        }

        $gate = $model->getBackupGate($site);
        $msg  = match (true) {
            $ids === []                                                   => 'PANOPTICON_PLG_J2COMMERCEAUDIT_ERR_NONE_SELECTED',
            !$model->hasRemover($site)                                    => 'PANOPTICON_PLG_J2COMMERCEAUDIT_ERR_NO_REMOVER',
            $gate->akeeba && !$gate->ok                                   => 'PANOPTICON_PLG_J2COMMERCEAUDIT_ERR_NO_BACKUP',
            !$gate->akeeba && !$this->input->post->getBool('confirm_backup', false) => 'PANOPTICON_PLG_J2COMMERCEAUDIT_ERR_CONFIRM_BACKUP',
            default                                                       => null,
        };

        if ($msg !== null) {
            $this->setRedirect($back, $lang->text($msg), 'error');

            return;
        }

        $results = $model->uninstall($site, $ids);

        try {
            $site->doRefreshExtensionsInformation();
        } catch (\Throwable $e) {
            $this->getContainer()->logger->warning('J2Commerce audit: extensions refresh failed for site ' . $siteId . ': ' . $e::class);
        }

        $this->getContainer()->segment->setFlash('j2commerceaudit.results', $results);
        $ok = count(array_filter($results, fn($r) => $r['removed']));
        $this->setRedirect($back, $lang->sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_UNINSTALL_SUMMARY', $ok, count($results)), $ok === count($results) ? 'success' : 'warning');
    }

    public function execute($task)
    {
        $this->aclCheck($task);

        return parent::execute($task);
    }

    /** CSV of the extensions behind one count on one site. Read-only; the model enforces view access to the site. */
    public function export(): void
    {
        $bucket = $this->input->getCmd('bucket', '');
        /** @var \Akeeba\Panopticon\Model\J2commerceaudit $model */
        $model  = $this->getModel();
        $export = $model->getExport($this->input->getInt('id', 0), $bucket);

        if ($export === null) {
            throw new RuntimeException($this->getLanguage()->text('AWF_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
        }

        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($export->name)), '-') ?: 'site';
        $file = sprintf('%s-%s-%s.csv', $slug, strtolower($bucket), date('Y-m-d'));

        while (@ob_end_clean()) {
        }

        header('Cache-Control: no-store, max-age=0, must-revalidate, no-transform', true);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $file . '"');
        header('X-Content-Type-Options: nosniff');

        $out = fopen('php://output', 'w');
        fputcsv($out, ['Site', 'Site ID', 'Site URL', 'Site Status', 'Extension ID', 'Extension', 'Version', 'New Version', 'Type', 'Element', 'Folder', 'Client', 'Enabled', 'Locked', 'Suggested Action', 'Data Date'], ',', '"', '');

        $status = $this->getLanguage()->text('PANOPTICON_PLG_J2COMMERCEAUDIT_STATUS_' . strtoupper($export->status));

        foreach ($export->extensions as $e) {
            $cells = [
                $export->name, (string) $export->id, $export->url, $status, (string) $e['id'], $e['name'], $e['version'], $e['new'],
                $e['type'], $e['element'], $e['folder'], $e['client'], $e['enabled'] ? 'Yes' : 'No', $e['locked'] ? 'Yes' : 'No',
                self::suggest($bucket, $export->status, $e), $export->dataDate,
            ];
            // Names come from the remote sites: neutralise spreadsheet formulas.
            fputcsv($out, array_map(fn($c) => preg_match('/^[=+\-@\t\r]/', $c) ? "'" . $c : $c, $cells), ',', '"', '');
        }

        fclose($out);
        $this->getContainer()->application->close();
    }

    // Plain English on purpose: the CSV is a hand-off to another agent or person, not UI.
    private static function suggest(string $bucket, string $status, array $e): string
    {
        return match (true) {
            $e['locked']                                  => 'Leave: locked or protected; it goes when its parent package is removed.',
            $bucket === 'updates'                         => 'Update to ' . $e['new'] . '.',
            $bucket === 'disabled'                        => 'Review: uninstall if no longer used, otherwise enable it.',
            $status === 'j2store'                         => 'Keep: the site still runs J2Store. Migrate to J2Commerce first.',
            $status === 'migrating'                       => 'Uninstall once the J2Commerce migration is confirmed complete.',
            default                                       => 'Uninstall: J2Store leftover.',
        };
    }
}
