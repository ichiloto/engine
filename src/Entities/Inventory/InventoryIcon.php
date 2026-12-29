<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Entities\Inventory;

use Ichiloto\Engine\Entities\Enumerations\WeaponType;
use Ichiloto\Engine\IO\Console\TerminalText;

/** The shared icon identity of an inventory entry, with its text representation. */
final readonly class InventoryIcon
{
  public const string ITEM_ROLE_PREFIX = 'inventory.';
  private const int GLYPH_CELLS = 2;
  private const string UNBOUND_SYMBOL = '◇';

  /** The graphical grid allocates one cell per Unicode scalar. Keep terminal graphemes intact. */
  public string $gridGlyph;

  private function __construct(public string $role, public string $glyph)
  {
    $this->gridGlyph = mb_strlen($glyph, 'UTF-8') <= self::GLYPH_CELLS ? $glyph : self::UNBOUND_SYMBOL;
  }

  public static function fromItem(InventoryItem $item): self
  {
    if ($item instanceof Equipment) {
      $type = EquipmentIcon::getType($item);
      return new self(EquipmentIcon::getRole($type), EquipmentIcon::getTerminalGlyph($type));
    }

    $glyph = trim(TerminalText::stripAnsi($item->icon));
    $width = TerminalText::displayWidth($glyph);
    if ($width < 1 || $width > self::GLYPH_CELLS || preg_match('/\p{Cc}/u', $glyph) !== 0) {
      $glyph = self::UNBOUND_SYMBOL;
    }

    return new self(self::getItemRole($item->id), $glyph);
  }

  /**
   * The artwork roles a theme can bind for its inventory definitions.
   *
   * @param list<string> $itemIds Stable ids of non-equipment items.
   * @return list<string>
   */
  public static function listRoles(array $itemIds): array
  {
    return [
      ...array_map(self::getItemRole(...), $itemIds),
      ...array_map(EquipmentIcon::getRole(...), [...WeaponType::cases(), ...EquipmentSlotType::cases()]),
    ];
  }

  private static function getItemRole(string $itemId): string
  {
    return self::ITEM_ROLE_PREFIX . $itemId;
  }

  public function formatLabel(string $label): string
  {
    return TerminalText::padRight($this->glyph, self::GLYPH_CELLS) . ' ' . $label;
  }
}
