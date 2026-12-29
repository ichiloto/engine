<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Battle\BattleCommandType;
use Ichiloto\Engine\Entities\Inventory\InventoryIcon;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\PresentationColor;
use Ichiloto\Engine\UI\Presentation\MenuDirection;
use Ichiloto\Engine\UI\Presentation\MenuIconRegistry;
use InvalidArgumentException;

/** Optional project-owned battle artwork and palette, never saved gameplay state. */
final readonly class BattleUiSkin
{
  /** @var array<string, CanvasNineSlice> */
  public array $textures;
  /** @var array<string, PresentationColor> */
  public array $colors;

  public function __construct(array $textures, array $colors, public ?BattleTargetCursor $targetCursor = null,
    public ?MenuIconRegistry $icons = null,
    public BattleConditionBadgeStyle $conditionBadges = new BattleConditionBadgeStyle())
  {
    $this->textures = self::roles($textures, CanvasNineSlice::class,
      ['panel', 'quiet', 'track', 'hp', 'mp', 'atb', 'selector', 'target', 'queued']);
    $this->colors = self::roles($colors, PresentationColor::class,
      ['text', 'muted', 'selected', 'focus', 'disabled', 'damage', 'healing', 'mp', 'ink']);
  }

  private static function roles(array $entries, string $type, array $roles): array
  {
    if (count($entries) !== count($roles)) {
      throw new InvalidArgumentException('Battle UI skin must declare exactly its supported roles.');
    }
    $copy = [];
    foreach ($roles as $role) {
      if (!($entries[$role] ?? null) instanceof $type) {
        throw new InvalidArgumentException("Battle UI skin requires a typed {$role} entry.");
      }
      $copy[$role] = $entries[$role];
    }
    return $copy;
  }

  /** @return list<string> */
  private function getFrameAssetPaths(): array
  {
    $assets = array_map(static fn(CanvasNineSlice $art): string => $art->asset, $this->textures);
    foreach ($this->targetCursor?->textures ?? [] as $art) { $assets[] = $art->asset; }
    return array_values($assets);
  }

  /** The battle can change its command, inventory and conditions after entry.
   * @return list<string> HUD resources for the whole fight, independent of the initial selection.
   */
  public function getHudAssetPaths(): array
  {
    $assets = $this->getFrameAssetPaths();
    $roles = [MenuDirection::RIGHT->getIconRole(chevron: true), BattlerConditions::CRISIS_ICON_ROLE];
    foreach (BattleCommandType::cases() as $type) { $roles[] = $type->getIconRole(); }
    foreach ($this->icons?->icons ?? [] as $role => $asset) {
      if (in_array($role, $roles, true) || str_starts_with($role, BattlerConditions::STATE_ICON_ROLE_PREFIX)
        || str_starts_with($role, BattlerConditions::STAT_ICON_ROLE_PREFIX)
        || str_starts_with($role, InventoryIcon::ITEM_ROLE_PREFIX)) {
        $assets[] = $asset;
      }
    }
    return array_values(array_unique($assets));
  }

  /** @return list<string> All skin assets, including the complete shared menu registry. */
  public function getAssetPaths(): array
  {
    $assets = $this->getFrameAssetPaths();
    array_push($assets, ...array_values($this->icons?->icons ?? []));
    if ($this->icons?->cursor !== null) { $assets[] = $this->icons->cursor; }
    return array_values(array_unique($assets));
  }

}
