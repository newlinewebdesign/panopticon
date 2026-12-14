<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Plugin\J2commerceaudit;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Plugin\PanopticonPlugin;
use Awf\Container\Container;
use Awf\Document\Menu\Item;
use Awf\Event\Observable;

class Plugin extends PanopticonPlugin
{
    // Session-less views (Application NO_LOGIN_VIEWS) plus API/MCP: never touch the session there.
    private const SKIP_VIEWS = ['api', 'mcp', 'cron', 'check'];

    public function __construct(Observable &$subject, Container $container)
    {
        $this->name = 'J2commerceaudit';

        parent::__construct($subject, $container);
    }

    public function getObservableEvents(): array
    {
        return ['onBeforeDispatch', 'onGetViewTemplatePaths'];
    }

    public function onBeforeDispatch(): bool
    {
        $container = $this->getContainer();
        $view      = strtolower($container->input->getCmd('view', ''));

        if (in_array($view, self::SKIP_VIEWS, true) || $container->input->getCmd('format', 'html') !== 'html') {
            return true;
        }

        if ($container->userManager->getUser()->getId() <= 0) {
            return true;
        }

        $this->loadLanguage();

        // Core prints menu titles raw (Helper/DefaultTemplate.php), so escape here.
        $container->application->getDocument()->getMenu()->addItem(
            new Item(
                [
                    'name'   => 'j2commerceaudit',
                    'title'  => htmlspecialchars($container->language->text('PANOPTICON_PLG_J2COMMERCEAUDIT_MENU'), ENT_QUOTES, 'UTF-8'),
                    'icon'   => 'fa fa-fw fa-cart-shopping',
                    'order'  => 25,
                    'show'   => ['main'],
                    'params' => ['view' => 'j2commerceaudit'],
                ],
                $container
            )
        );

        return true;
    }

    public function onGetViewTemplatePaths(string $viewName): array
    {
        return strtolower($viewName) === 'j2commerceaudit' ? [APATH_USER_CODE . '/ViewTemplates/J2commerceaudit'] : [];
    }
}
