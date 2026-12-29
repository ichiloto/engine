<?php

namespace Ichiloto\Engine\Rendering;

use Ichiloto\Engine\Rendering\Transport\RendererEvent;

/** A queued key retains its press-time context even when later events arrive in the same batch. */
final readonly class RendererKeySample
{
  /** @param list<string>|null $held */
  public function __construct(
    public RendererEvent $event,
    public ?array $held,
    public int $resetGeneration,
    public int $bytes,
  ) {}
}
