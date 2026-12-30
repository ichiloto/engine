<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Rendering\Presentation;

use Ichiloto\Engine\Core\Clocks\RuntimeClock;

/** One exposure can appear in several compositions. Only its first complete upload starts the clock. */
final class FrameSubmission
{
    public private(set) ?float $queuedAt = null;

    public function markQueued(): void
    {
        $this->queuedAt ??= RuntimeClock::getSeconds();
    }
}
