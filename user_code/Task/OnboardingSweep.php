<?php
declare(strict_types=1);

namespace Akeeba\Panopticon\Task;

defined('AKEEBA') || die;

use Akeeba\Panopticon\Library\Onboarding\Engine;
use Akeeba\Panopticon\Library\Task\AbstractCallback;
use Akeeba\Panopticon\Library\Task\Attribute\AsTask;
use Akeeba\Panopticon\Library\Task\Status;
use Awf\Registry\Registry;

/** Rooms v21.53: applies the onboarding template to new and requested sites. Global task, every 5 minutes. */
#[AsTask(name: 'onboardingsweep', description: 'Onboarding Template Sweep')]
class OnboardingSweep extends AbstractCallback
{
    public function __invoke(object $task, Registry $storage): int
    {
        $n = (new Engine($this->container, $this->logger))->sweep(100.0);
        $this->logger->info(sprintf('Onboarding sweep processed %d site(s)', $n));

        return Status::OK->value;
    }
}
