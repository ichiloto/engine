<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Field\Reachability;

final readonly class NpcEgressReport
{
  /** @param list<array{id: ?string, name: string, x: int, y: int}> $witness Walker locations in an obstructing arrangement. */
  public function __construct(
    public NpcEgressStatus $status,
    public int $examinedArrangements,
    public array $witness = [],
  )
  {
  }
}
