<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller\Api\V1\Onboarding;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;
use Akeeba\Panopticon\Library\Onboarding\Engine;

/**
 * Rooms v21.53: index.php?view=api&handler=V1\Onboarding\Template
 * GET  → {template, credential}. Scope sites:read.
 * POST {template} → saves (super user, scope tasks:write (the Rooms write token)), same shape back.
 */
class Template extends AbstractApiHandler
{
    public function handle(): void
    {
        $engine = new Engine($this->container);

        if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            $this->requireScope(ApiScope::TasksWrite);
            if (!$this->container->userManager->getUser()->getPrivilege('panopticon.super')) {
                $this->sendJsonError(403, 'Saving the onboarding template needs a super user token.', 'onboarding.not_super');
            }
            [$clean, $errors] = Engine::validate($this->getJsonBody()['template'] ?? null);
            if ($clean === null) {
                $this->sendJsonError(400, implode('; ', array_slice($errors, 0, 10)), 'onboarding.invalid');
            }
            $tpl = $engine->saveTemplate($clean);
            $this->container->logger->notice(sprintf('Onboarding template saved (v%d) by user %d', $tpl['version'], $this->container->userManager->getUser()->getId()));
            $this->sendJsonResponse(['template' => $tpl, 'credential' => $engine->credentialInfo($tpl)]);
        }

        $this->requireScope(ApiScope::SitesRead);
        $tpl = $engine->template();
        $this->sendJsonResponse(['template' => $tpl, 'credential' => $engine->credentialInfo($tpl)]);
    }
}
