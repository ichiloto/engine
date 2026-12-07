<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Scenes\Arena;

use Ichiloto\Engine\Core\SystemData;
use Ichiloto\Engine\Util\Stores\ActorStore;
use Ichiloto\Engine\Util\Stores\ItemStore;
use InvalidArgumentException;
use Ichiloto\Engine\Battle\EncounterAdvantage;

/**
 * The battle test a project keeps in its system data, as RPG Maker keeps its
 * Battle Test troop and party: an optional `battleTest` entry in
 * Data/system.php naming the troop to preselect, the party
 * ({@see BattleTestSetup}), its arena and its items. These are test
 * settings: normal play never reads them and saves never hold them. With no
 * party the test uses the starting party with this preset's arena, terrain, items,
 * opening and frontline limit. A malformed member list is refused.
 */
final readonly class ProjectBattleTest
{
  /** The entry's key in Data/system.php. */
  public const string SYSTEM_KEY = 'battleTest';

  /**
   * @param string|null $troop The troop the arena preselects, by name; null for none.
   * @param BattleTestSetup|null $setup The party and arena; null for the starting party.
   * @param string|null $arena The arena when no party is set (a setup carries its own).
   * @param list<BattleTestItem>|null $inventory The items when no party is set (a setup carries its own); null for the default stock.
   * @param string|null $terrain The terrain when no party is set (a setup carries its own).
   */
  public function __construct(
    public ?string $troop = null,
    public ?BattleTestSetup $setup = null,
    public ?string $arena = null,
    public ?array $inventory = null,
    public ?EncounterAdvantage $firstStrike = null,
    public ?int $configuredBattleSize = null,
    public ?string $terrain = null,
  ) {
    if ($troop !== null && trim($troop) === '') {
      throw new InvalidArgumentException('A battle test troop is named, or left out.');
    }
    if ($setup !== null && ($arena !== null || $inventory !== null || $firstStrike !== null || $configuredBattleSize !== null
      || $terrain !== null)) {
      throw new InvalidArgumentException('A battle test party carries its own arena, terrain, items, opening and frontline limit.');
    }
    BattleTestSetup::validateConfiguredBattleSize($configuredBattleSize);
    BattleTestSetup::validateTerrain($terrain);
    if ($inventory !== null) {
      BattleTestItem::requireUnique($inventory);
    }
  }

  /**
   * The entry as Data/system.php writes it: optional `troop`, `members` (as
   * {@see BattleTestSetup::fromArray()}), `arena`, `terrain`, `battleSize`, `inventory` and
   * `firstStrike`. Anything
   * else is refused, never ignored.
   *
   * @param array<string, mixed> $data
   * @throws InvalidArgumentException When the entry is malformed.
   */
  public static function fromArray(array $data): self
  {
    $unknown = array_diff(array_keys($data), ['troop', ...BattleTestSetup::KEYS]);
    if ($unknown !== []) {
      throw new InvalidArgumentException('A project battle test has no ' . implode(', ', $unknown) . '.');
    }
    $troop = $data['troop'] ?? null;
    if ($troop !== null && !is_string($troop)) {
      throw new InvalidArgumentException('A project battle test\'s troop is a troop name.');
    }
    if (array_key_exists('members', $data)) {
      // Every key a setup writes is the setup's, validated and forwarded together.
      return new self($troop, BattleTestSetup::fromArray(array_intersect_key($data, array_flip(BattleTestSetup::KEYS))));
    }
    $arena = $data['arena'] ?? null;
    if ($arena !== null && (!is_string($arena) || trim($arena) === '')) {
      throw new InvalidArgumentException('A project battle test\'s arena is an arena key.');
    }

    return new self($troop, null, $arena,
      array_key_exists('inventory', $data) ? BattleTestItem::listFromArray($data['inventory']) : null,
      array_key_exists('firstStrike', $data) ? EncounterAdvantage::fromSetting($data['firstStrike']) : null,
      BattleTestSetup::validateConfiguredBattleSize($data['battleSize'] ?? null),
      BattleTestSetup::validateTerrain($data['terrain'] ?? null));
  }

  /**
   * The project's battle test, read from Data/system.php; an empty test when
   * the project keeps none.
   *
   * @throws InvalidArgumentException When the entry is malformed.
   */
  public static function loadFromProject(): self
  {
    $system = asset('Data/system.php', true);
    return self::fromSystemData(is_array($system) ? $system : []);
  }

  public static function fromSystemData(array $system): self
  {
    $data = $system[self::SYSTEM_KEY] ?? [];
    if (!is_array($data)) {
      throw new InvalidArgumentException(sprintf('Data/system.php\'s %s is not a battle test entry.', self::SYSTEM_KEY));
    }

    return self::fromArray($data);
  }

  /**
   * The entry as Data/system.php writes it, leaving out what is unset.
   *
   * @return array<string, mixed>
   */
  public function toArray(): array
  {
    return [
      ...($this->troop === null ? [] : ['troop' => $this->troop]),
      ...($this->setup?->toArray() ?? []),
      ...($this->configuredBattleSize === null ? [] : ['battleSize' => $this->configuredBattleSize]),
      ...($this->firstStrike === null ? [] : ['firstStrike' => $this->firstStrike->value]),
      ...($this->arena === null ? [] : ['arena' => $this->arena]),
      ...($this->terrain === null ? [] : ['terrain' => $this->terrain]),
      ...($this->inventory === null ? [] : ['inventory' => array_map(static fn(BattleTestItem $item): array => $item->toArray(), $this->inventory)]),
    ];
  }

  /** Resolve the preset's frontline against the supplied draft or saved project settings. */
  public function getBattleSize(?int $projectBattleSize = null): int
  {
    return $this->setup?->configuredBattleSize ?? $this->configuredBattleSize ?? $projectBattleSize ?? self::readProjectBattleSize();
  }

  private static function readProjectBattleSize(): int
  {
    $system = is_file('assets/Data/system.php') ? asset('Data/system.php', true) : [];
    return SystemData::getBattlePartySize(is_array($system) ? ($system['battle'] ?? null) : null);
  }

  /**
   * The setup a battle test starts from: the project's party when it keeps
   * one, else the starting party with the preset's options. An editor passes the starting party as it stands, unsaved edits included;
   * otherwise it is read from Data/system.php.
   *
   * @param list<mixed>|null $startingParty The starting party's actor references, or null to read them.
   * @param int|null $battleSize The draft project size, or null to read the saved value.
   * @throws InvalidArgumentException When no party can be set up.
   */
  public function createSetup(ActorStore $actors, ?array $startingParty = null, ?int $battleSize = null,
    ?string $assetRoot = null, ?ItemStore $items = null): BattleTestSetup
  {
    if ($this->setup !== null) {
      return $this->setup->withBattleSize($this->getBattleSize($battleSize));
    }
    return ($startingParty === null
      ? BattleTestSetup::getFromStartingParty($actors, $this->configuredBattleSize ?? $battleSize, $assetRoot, $items)
      : BattleTestSetup::getFromPartyReferences($actors, $startingParty, $this->getBattleSize($battleSize), $assetRoot, $items))
      ->withArena($this->arena)->withTerrain($this->terrain)->withInventory($this->inventory)->withFirstStrike($this->firstStrike);
  }
}
