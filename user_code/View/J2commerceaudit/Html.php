<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\View\J2commerceaudit;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Model\J2commerceaudit;
use Akeeba\Panopticon\View\Trait\CrudTasksTrait;
use Awf\Mvc\DataView\Html as BaseHtmlView;

class Html extends BaseHtmlView
{
    use CrudTasksTrait;

    public array $rows = [];

    public ?string $latest = null;

    public ?\Akeeba\Panopticon\Model\Site $site = null;

    public array $extensions = [];

    public bool $showAll = false;

    public bool $hasRemover = false;

    public ?object $backupGate = null;

    public array $results = [];

    protected function onBeforeSite(): bool
    {
        $lang = $this->getLanguage();
        /** @var J2commerceaudit $model */
        $model      = $this->getModel();
        $this->site = $model->getJoomlaSite($this->container->input->getInt('id', 0));

        if ($this->site === null) {
            throw new \RuntimeException($lang->text('AWF_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 403);
        }

        $this->showAll    = $this->container->input->getBool('all', false);
        $this->extensions = $model->getSiteExtensions($this->site, $this->showAll);
        $this->hasRemover = $model->hasRemover($this->site);
        $this->backupGate = $model->getBackupGate($this->site);
        $this->results    = (array) ($this->container->segment->getFlash('j2commerceaudit.results') ?? []);

        // Core prints the toolbar title raw; site names are user-editable.
        $this->setTitle($lang->sprintf('PANOPTICON_PLG_J2COMMERCEAUDIT_SITE_TITLE', $this->escape((string) $this->site->getFieldValue('name'))));

        $this->addButton('back', ['url' => $this->container->router->route('index.php?view=j2commerceaudit')]);

        if ($this->hasRemover && ($this->backupGate->ok || !$this->backupGate->akeeba)) {
            $confirm = json_encode($lang->text('PANOPTICON_PLG_J2COMMERCEAUDIT_CONFIRM_UNINSTALL'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
            $this->addButtonFromDefinition([
                'id'      => 'uninstallSelected',
                'title'   => $lang->text('PANOPTICON_PLG_J2COMMERCEAUDIT_BTN_UNINSTALL'),
                'class'   => 'btn btn-danger',
                // Core prints onClick into a double-quoted attribute without escaping.
                'onClick' => htmlspecialchars('if (confirm(' . $confirm . ')) akeeba.System.submitForm(\'uninstall\')', ENT_QUOTES, 'UTF-8'),
                'icon'    => 'fa fa-trash-can',
            ]);
        }

        return true;
    }

    protected function onBeforeMain(): bool
    {
        $this->setTitle($this->getLanguage()->text('PANOPTICON_PLG_J2COMMERCEAUDIT_TITLE'));

        /** @var J2commerceaudit $model */
        $model        = $this->getModel();
        $this->latest = $model->getLatestRelease();
        $this->rows   = $model->getRows($this->latest);

        return true;
    }
}
