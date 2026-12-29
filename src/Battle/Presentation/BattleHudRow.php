<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Entities\Inventory\InventoryIcon;

/** Semantic window content, without terminal padding or selection styling. */
final readonly class BattleHudRow
{
  public function __construct(
    public int $index,
    public string $label,
    public bool $selected,
    public bool $affordable = true,
    public string $description = '',
    public int $mpCost = 0,
    public ?string $iconRole = null,
    public bool $hasAlternative = false,
    public bool $tutorialTarget = false,
    public ?InventoryIcon $inventoryIcon = null,
  ) {}
}
