<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Controller\Api\V1\Onboarding;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Controller\Api\AbstractApiHandler;
use Akeeba\Panopticon\Library\Enumerations\ApiScope;
use Akeeba\Panopticon\Library\Onboarding\Engine;

/** Rooms v21.53: GET index.php?view=api&handler=V1\Onboarding\Status → per-site template state. Scope sites:read. */
class Status extends AbstractApiHandler
{
    public function handle(): void
    {
        $this->requireScope(ApiScope::SitesRead);
        $this->sendJsonResponse((new Engine($this->container))->status());
    }
}
