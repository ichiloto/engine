<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Rendering\Presentation;

/** A ready picture may still be staged or coalesced. Queuing does not require a display acknowledgement. */
interface SceneFrameSubmissionInterface
{
    public function requestFrameSubmission(): ?FrameSubmission;
}
