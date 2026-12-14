<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller\Api\V1\Onboarding;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;
use Akeeba\Panopticon\Library\Onboarding\Engine;

/**
 * Rooms v21.53: POST index.php?view=api&handler=V1\Onboarding\Apply {siteIds: int[]|"all", mode: "dry"|"apply"}
 * Queues sites for the onboardingsweep task; returns {queued}. Super user, scope tasks:write (the Rooms write token).
 */
class Apply extends AbstractApiHandler
{
    public function handle(): void
    {
        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            $this->sendJsonError(405, 'Use POST.', 'onboarding.invalid');
        }
        $this->requireScope(ApiScope::TasksWrite);
        if (!$this->container->userManager->getUser()->getPrivilege('panopticon.super')) {
            $this->sendJsonError(403, 'Applying the onboarding template needs a super user token.', 'onboarding.not_super');
        }

        $engine = new Engine($this->container);
        if ($engine->template() === null) {
            $this->sendJsonError(404, 'Save a template first.', 'onboarding.no_template');
        }

        $body = $this->getJsonBody();
        $mode = $body['mode'] ?? null;
        $ids  = $body['siteIds'] ?? null;

        if (!in_array($mode, ['dry', 'apply'], true)) {
            $this->sendJsonError(400, 'mode must be dry or apply.', 'onboarding.invalid');
        }
        if ($ids !== 'all') {
            if (!is_array($ids) || $ids === [] || count($ids) > 1000) {
                $this->sendJsonError(400, 'siteIds must be "all" or a list of site ids.', 'onboarding.invalid');
            }
            $known = $engine->enabledSiteIds();
            foreach ($ids as $id) {
                if (!is_int($id) || !in_array($id, $known, true)) {
                    $this->sendJsonError(400, 'siteIds contains an unknown or disabled site.', 'onboarding.invalid');
                }
            }
        }

        $n = $engine->request($ids, $mode);
        $this->container->logger->notice(sprintf('Onboarding %s queued for %d site(s) by user %d', $mode, $n, $this->container->userManager->getUser()->getId()));
        $this->sendJsonResponse(['queued' => $n]);
    }
}
