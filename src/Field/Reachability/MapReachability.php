<?php

namespace Ichiloto\Engine\Field\Reachability;

use Ichiloto\Engine\Progression\WorldAbilityCatalog;
use Ichiloto\Engine\Core\CellArea;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Core\WorldConditionExclusion;
use Ichiloto\Engine\Events\Enumerations\CollisionType;
use Ichiloto\Engine\Events\Enumerations\EventEngagement;
use Ichiloto\Engine\Events\Triggers\EventTrigger;
use Ichiloto\Engine\Events\Triggers\TransferPlayerTrigger;
use Ichiloto\Engine\Field\InteractionReach;
use Ichiloto\Engine\Field\MapTrigger;
use Ichiloto\Engine\Field\NpcPlacement;

/**
 * Where the player can walk on one map, under the field's own movement
 * rules, and what that leaves out of reach.
 *
 * The player moves one cell at a time in the four headings onto any cell
 * whose collision is not solid and that no NPC stands on
 * (MapManager::canMoveTo). Fixed NPCs block their cell; wanderers move, so
 * they never permanently block one. Stepping onto a transfer or edge trigger
 * takes the player off the map, so those cells are reached but not walked
 * through. An event needs a reachable standing cell inside its area or facing
 * an adjacent object cell, according to its engagement; a talkable NPC needs a cell that
 * reaches it, beside it or across one counter cell (InteractionReach, as the
 * field talks).
 *
 * Story conditions are not evaluated. An NPC that only appears under
 * conditions is a story gate, like a conditional event: gates are assumed
 * open, so only an NPC present in every story state blocks its cell. A
 * conditional NPC is still spoken to while present, so it still needs a
 * reachable cell beside it or across one counter cell.
 *
 * @package Ichiloto\Engine\Field\Reachability
 */
final readonly class MapReachability
{
  private const array WALK_DIRECTIONS = [[0, -1], [1, 0], [0, 1], [-1, 0]];

  /**
   * Steps a player may walk on from first reaching an interaction's subject
   * to where it answers before the approach counts as walking round it.
   */
  public const int APPROACH_DETOUR_TOLERANCE = 1;

  /**
   * @param int[][] $collisions The map's collision grid, CollisionType values.
   * @param ReachabilityEvent[] $events The map's events, with resolved areas.
   * @param MapTrigger[] $edgeTriggers The map's edge triggers.
   * @param NpcPlacement[] $npcs The map's NPCs.
   */
  public function __construct(
    public string $mapId,
    private array $collisions,
    private array $events = [],
    private array $edgeTriggers = [],
    private array $npcs = [],
    private ?WorldAbilityCatalog $worldAbilities = null,
  )
  {
  }

  /**
   * The player's movement on a map as its source declares it: its events
   * with their resolved areas, its edge triggers and its NPCs, over the
   * collision grid the map resolves to.
   *
   * @param array<string, mixed> $data The map's data with resolved events ({@see \Ichiloto\Engine\Field\MapSourceReader}).
   * @param int[][] $collisions The map's collision grid, CollisionType values.
   */
  public static function readMap(string $mapId, array $data, array $collisions, ?WorldAbilityCatalog $worldAbilities = null): self
  {
    return new self(
      $mapId,
      $collisions,
      array_map(ReachabilityEvent::fromDefinition(...), (array) ($data['events'] ?? [])),
      array_map(MapTrigger::tryFromArray(...), array_values(array_filter((array) ($data['triggers'] ?? []), is_array(...)))),
      array_values(array_filter(array_map(NpcPlacement::fromArray(...), (array) ($data['npcs'] ?? [])))),
      $worldAbilities,
    );
  }

  /**
   * A shortest walk between two cells under the field's movement rules,
   * every cell from the first to the last, or null when the player cannot
   * walk there. Of the equally short walks it keeps going the way it was
   * going wherever it can, so it turns as seldom as a player holding a
   * direction would. A walk never passes through a cell that takes the
   * player off the map, though it may begin or end on one.
   *
   * @param array{int, int} $from
   * @param array{int, int} $to
   * @return list<array{int, int}>|null
   */
  public function findRoute(array $from, array $to): ?array
  {
    [$fromX, $fromY] = $from;
    [$toX, $toY] = $to;
    if (! isset($this->collisions[$fromY][$fromX])) {
      return null;
    }
    $steps = $this->measureWalks([[$fromX, $fromY]], $this->getFixedNpcCells());
    if (! isset($steps[self::key($toX, $toY)])) {
      return null;
    }
    $exits = $this->getExitCells();
    $route = [[$toX, $toY]];
    [$x, $y] = [$toX, $toY];
    $heading = null;
    while ($steps[self::key($x, $y)] > 0) {
      $remaining = $steps[self::key($x, $y)];
      $back = null;
      // Walking back, the previous step's heading comes first, then the fixed order.
      $headings = self::WALK_DIRECTIONS;
      if ($heading !== null) {
        array_unshift($headings, $heading);
      }
      foreach ($headings as [$dx, $dy]) {
        $px = $x - $dx;
        $py = $y - $dy;
        $key = self::key($px, $py);
        // A cell that takes the player off the map is only ever walked from when it is where the walk began.
        if (($steps[$key] ?? null) === $remaining - 1 && (! isset($exits[$key]) || ($px === $fromX && $py === $fromY))) {
          $back = [$px, $py];
          $heading = [$dx, $dy];
          break;
        }
      }
      [$x, $y] = $back;
      $route[] = $back;
    }

    return array_reverse($route);
  }

  /** Why the player cannot stand on a cell, or null when they can. */
  public function describeStandingProblem(int $x, int $y): ?string
  {
    $blocked = $this->getFixedNpcCells();

    return $this->canStandOn($x, $y, $blocked) ? null : $this->describeBlockedCell($x, $y, $blocked);
  }

  /**
   * Checks whether wanderers can close every authored route out from one position
   * in a resolved campaign preview. The caller supplies the visible cast for that
   * specific scene. Exit geometry assumes authored transfers are available, as
   * in the rest of this class.
   *
   * @param array{int, int} $origin
   * @param iterable<\Ichiloto\Engine\Field\Npc> $presentNpcs
   */
  public function analyzeNpcEgress(array $origin, iterable $presentNpcs, int $arrangementLimit = 10_000): NpcEgressReport
  {
    return $this->searchNpcEgress($origin, $presentNpcs, $this->events, [], $arrangementLimit);
  }

  /**
   * Checks authored exits and entry gates in the loaded campaign state.
   * The supplied triggers have already been bound and restored by the map loader.
   *
   * @param array{int, int} $origin
   * @param iterable<\Ichiloto\Engine\Field\Npc> $presentNpcs
   * @param iterable<EventTrigger> $boundEvents
   */
  public function analyzeSavedNpcEgress(array $origin, iterable $presentNpcs, iterable $boundEvents,
    int $arrangementLimit = 10_000): NpcEgressReport
  {
    $transfers = [];
    $refusedSteps = [];
    foreach ($boundEvents as $event) {
      if ($event instanceof TransferPlayerTrigger && !$event->isComplete && $event->isAvailable()) {
        $transfers[] = new ReachabilityEvent($event->area, $event::class, $event->marker, $event->engagement, $event->facing);
      }
      foreach ($event->area->cells as [$x, $y]) {
        $destination = new Vector2($x, $y);
        $destinationKey = self::key($x, $y);
        foreach (self::WALK_DIRECTIONS as [$dx, $dy]) {
          $from = new Vector2($x - $dx, $y - $dy);
          if ($event->getEntryRefusal($from, $destination) !== null) {
            $refusedSteps[self::key($x - $dx, $y - $dy)][$destinationKey] = true;
          }
        }
      }
    }

    return $this->searchNpcEgress($origin, $presentNpcs, $transfers, $refusedSteps, $arrangementLimit);
  }

  /**
   * @param array{int, int} $origin
   * @param iterable<\Ichiloto\Engine\Field\Npc> $presentNpcs
   * @param ReachabilityEvent[] $events
   * @param array<string, array<string, true>> $refusedSteps
   */
  private function searchNpcEgress(array $origin, iterable $presentNpcs, array $events, array $refusedSteps,
    int $arrangementLimit): NpcEgressReport
  {
    [$x, $y] = $origin;
    if (! $this->canStandOn($x, $y, [])) {
      return new NpcEgressReport(NpcEgressStatus::NO_INITIAL_EXIT, 0);
    }

    $exits = $this->getExitCells($events);
    $actionExits = [];
    foreach ($events as $event) {
      if ($event->isExit && $event->engagement === EventEngagement::FACING) {
        foreach ($event->getStandingArea()->cells as [$approachX, $approachY]) {
          $actionExits[self::key($approachX, $approachY)] = true;
        }
      }
    }
    $originKey = self::key(...$origin);
    $canWalkOut = function (array $occupied) use ($origin, $originKey, $exits, $actionExits, $refusedSteps): bool {
      if ($exits === [] && $actionExits === []) {
        return false;
      }

      $distances = $this->measureWalks([$origin], $occupied, $exits, $refusedSteps);
      if (array_intersect_key($distances, $actionExits) !== []) {
        return true;
      }
      $reachedExits = array_intersect_key($distances, $exits);
      unset($reachedExits[$originKey]);
      if ($reachedExits !== []) {
        return true;
      }
      // On an exit at load, walking off and back counts as using it.
      if (!isset($exits[$originKey]) || isset($occupied[$originKey])) {
        return false;
      }
      foreach (self::WALK_DIRECTIONS as [$dx, $dy]) {
        $neighbor = self::key($origin[0] + $dx, $origin[1] + $dy);
        if (isset($distances[$neighbor]) && !isset($refusedSteps[$neighbor][$originKey])) {
          return true;
        }
      }

      return false;
    };

    return new NpcEgressSearch($this->canStandOn(...), $canWalkOut, $origin)->search($presentNpcs, $arrangementLimit);
  }

  /** Whether stepping onto a cell takes the player off the map: a transfer, exit event or edge trigger is there. */
  public function isLeavingMapAt(int $x, int $y): bool
  {
    return isset($this->getExitCells()[self::key($x, $y)]);
  }

  /**
   * Floods the map from its entrances and reports what the player cannot
   * reach.
   *
   * @param ReachabilityEntrance[] $entrances Where the player arrives.
   */
  public function analyze(array $entrances): MapReachabilityReport
  {
    $blocked = $this->getFixedNpcCells();
    $problems = [];
    $starts = [];

    if ($entrances === []) {
      $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::NO_ENTRANCE,
        'Nothing the player can reach from the start brings them onto it yet.');
    }

    foreach ($entrances as $entrance) {
      if (! $this->canStandOn($entrance->x, $entrance->y, $blocked)) {
        $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::BLOCKED_ENTRANCE,
          sprintf('The player arrives at (%d, %d) from %s, %s.', $entrance->x, $entrance->y, $entrance->source,
            $this->describeBlockedCell($entrance->x, $entrance->y, $blocked)),
          $entrance->x, $entrance->y);
      }

      // Movement checks only the destination, so a player placed on a
      // blocked cell can still step off it; one outside the map cannot.
      if (isset($this->collisions[$entrance->y][$entrance->x])) {
        $starts[] = [$entrance->x, $entrance->y];
      }
    }

    $reachable = array_map(static fn(): bool => true, $this->measureWalks($starts, $blocked));
    $spokenTo = [];

    foreach ($this->npcs as $npc) {
      foreach ($npc->getStandingCells() as [$x, $y]) {
        if (array_any($this->getTalkCellsAt($npc, $x, $y), static fn(array $cell): bool => isset($reachable[self::key(...$cell)]))) {
          $spokenTo[self::key($x, $y)] = true;
        }
      }
    }

    $report = new MapReachabilityReport($this->mapId, $reachable, $problems, $spokenTo);

    return $entrances === [] ? $report : $report->withProblems($this->findUnreachableTargets($report));
  }

  /**
   * Finds interactions the player meets from a side where they do not answer.
   *
   * From each arrival, the player walks the fewest steps to the event's
   * subject: onto or beside its cells from any side, or to a cell where they
   * can speak to one of its speakers. If the nearest cell where the event
   * answers (its engagement and facing) is more than
   * {@see self::APPROACH_DETOUR_TOLERANCE} steps further, the player has
   * reached the subject behind or beside it and must walk round to use it.
   * Arrivals whose conditions exclude the event's are skipped, and the
   * speakers present while the event can run block their cells. One problem
   * is reported per event, naming the arrival with the longest walk round.
   *
   * @param ReachabilityEntrance[] $entrances Where the player arrives.
   * @return ReachabilityProblem[]
   */
  public function findDetouredApproaches(array $entrances): array
  {
    $problems = [];

    foreach ($this->events as $event) {
      if (! $event->isInteraction) {
        continue;
      }

      $blocked = $this->getFixedNpcCells();
      $speakers = [];
      $contact = [];

      foreach ($event->getContactArea()->cells as [$x, $y]) {
        $contact[self::key($x, $y)] = null;
      }

      foreach ($this->npcs as $npc) {
        if ($npc->id === null || $npc->wanders || ! in_array($npc->id, $event->speakers, true)
          || WorldConditionExclusion::proveExclusive($event->conditions, $npc->conditions, $this->worldAbilities)) {
          continue;
        }

        $blocked[self::key($npc->x, $npc->y)] = true;

        foreach ($this->getTalkCells($npc) as [$x, $y]) {
          if (! array_key_exists(self::key($x, $y), $contact)) {
            $contact[self::key($x, $y)] = $npc->name;
          }
        }
      }

      $uses = array_map(static fn(array $cell): string => self::key(...$cell), $event->getStandingArea()->cells);
      $worst = null;
      $detoured = 0;

      foreach ($entrances as $entrance) {
        if (! isset($this->collisions[$entrance->y][$entrance->x])
          || WorldConditionExclusion::proveExclusive($event->conditions, $entrance->conditions, $this->worldAbilities)) {
          continue;
        }

        $steps = $this->measureWalks([[$entrance->x, $entrance->y]], $blocked);
        $use = self::findNearest($uses, $steps);
        $natural = self::findNearest(array_keys($contact), $steps);

        if ($use === null || $natural === null || $steps[$use] - $steps[$natural] <= self::APPROACH_DETOUR_TOLERANCE) {
          continue;
        }

        $detoured++;
        $detour = $steps[$use] - $steps[$natural];

        if ($worst === null || $detour > $worst['detour']) {
          $worst = ['entrance' => $entrance, 'detour' => $detour, 'natural' => $natural, 'use' => $use];
        }
      }

      if ($worst === null) {
        continue;
      }

      $at = $event->area->firstCell;
      [$naturalX, $naturalY] = array_map(intval(...), explode(',', $worst['natural']));
      [$useX, $useY] = array_map(intval(...), explode(',', $worst['use']));
      $speaker = $contact[$worst['natural']];
      $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::DETOURED_APPROACH,
        sprintf('Arriving from %s, the player first reaches event %s (%s) at (%d, %d) on (%d, %d)%s, where it does not answer, and walks %d more %s round to (%d, %d) to use it%s.',
          $worst['entrance']->source, $event->marker ?? '?', basename(str_replace('\\', '/', $event->class)), $at->x, $at->y,
          $naturalX, $naturalY, $speaker === null ? '' : ", beside its speaker {$speaker}",
          $worst['detour'], $worst['detour'] === 1 ? 'step' : 'steps', $useX, $useY,
          $detoured > 1 ? sprintf(' (%d arrivals meet it this way)', $detoured) : ''),
        (int) $at->x, (int) $at->y);
    }

    return $problems;
  }

  /**
   * Counts the fewest steps from the starting cells to every cell the player
   * can walk to, under the field's movement rules.
   *
   * @param list<array{int, int}> $starts Cells on the map where the player arrives.
   * @param array<string, true> $blocked Cells NPCs stand on.
   * @param array<string, true>|null $exits Cells that end the walk.
   * @param array<string, array<string, true>> $refusedSteps Entry refusals keyed by origin and destination.
   * @return array<string, int> Steps keyed "x,y".
   */
  private function measureWalks(array $starts, array $blocked, ?array $exits = null, array $refusedSteps = []): array
  {
    $exits ??= $this->getExitCells();

    $steps = [];
    $queue = [];
    $arrivals = [];

    foreach ($starts as [$x, $y]) {
      $key = self::key($x, $y);
      $arrivals[$key] = true;

      if (! isset($steps[$key])) {
        $steps[$key] = 0;
        $queue[] = [$x, $y];
      }
    }

    for ($index = 0; $index < count($queue); $index++) {
      [$x, $y] = $queue[$index];
      $current = self::key($x, $y);

      // Arriving on an exit is allowed; stepping onto one leaves the map.
      if (isset($exits[$current]) && ! isset($arrivals[$current])) {
        continue;
      }

      foreach (self::WALK_DIRECTIONS as [$dx, $dy]) {
        $nx = $x + $dx;
        $ny = $y + $dy;
        $key = self::key($nx, $ny);

        if (! isset($steps[$key]) && ! isset($refusedSteps[$current][$key]) && $this->canStandOn($nx, $ny, $blocked)) {
          $steps[$key] = $steps[$current] + 1;
          $queue[] = [$nx, $ny];
        }
      }
    }

    return $steps;
  }

  /**
   * @param list<string> $cells Candidate cells keyed "x,y", in a stable order.
   * @param array<string, int> $steps
   * @return string|null The first of the cells the fewest steps away, or null when none is reached.
   */
  private static function findNearest(array $cells, array $steps): ?string
  {
    $nearest = null;

    foreach ($cells as $cell) {
      if (isset($steps[$cell]) && ($nearest === null || $steps[$cell] < $steps[$nearest])) {
        $nearest = $cell;
      }
    }

    return $nearest;
  }

  /** @return array<string, true> Cells fixed NPCs present in every story state stand on. */
  private function getFixedNpcCells(): array
  {
    $blocked = [];

    foreach ($this->npcs as $npc) {
      if (! $npc->wanders && ! $npc->isConditional) {
        $blocked[self::key($npc->x, $npc->y)] = true;
      }
    }

    return $blocked;
  }

  /**
   * @param ReachabilityEvent[]|null $events
   * @return array<string, true> Cells that take the player off the map, keyed "x,y".
   */
  private function getExitCells(?array $events = null): array
  {
    $exits = [];

    foreach ($this->getExitAreas($events ?? $this->events) as $area) {
      foreach ($area->cells as [$x, $y]) {
        $exits[self::key($x, $y)] = true;
      }
    }

    return $exits;
  }

  /**
   * @param ReachabilityEvent[] $events
   * @return CellArea[] Areas that take the player off the map.
   */
  private function getExitAreas(array $events): array
  {
    $areas = array_map(static fn(MapTrigger $trigger): CellArea => CellArea::fromRect($trigger->area), $this->edgeTriggers);

    foreach ($events as $event) {
      // Standing on any walkable cell of an exit leaves the map, a faced object's included;
      // a solid object cell is never reached, so including it changes nothing.
      if ($event->isExit) {
        $areas[] = $event->area;
      }
    }

    return $areas;
  }

  /**
   * Events, edge triggers and talkable NPCs the report says the player cannot
   * use, asked through the report's own predicates so every consumer reads
   * reachability the way this analysis does.
   *
   * @return ReachabilityProblem[]
   */
  private function findUnreachableTargets(MapReachabilityReport $report): array
  {
    $problems = [];

    foreach ($this->events as $event) {
      if (! $report->canEngage($event)) {
        $at = $event->area->firstCell;
        $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::UNREACHABLE_EVENT,
          sprintf('No %s of event %s (%s) at (%d, %d) can be reached, so it never fires.',
            $event->engagement === EventEngagement::FACING ? 'allowed approach cell' : 'cell',
            $event->marker ?? '?', basename(str_replace('\\', '/', $event->class)), $at->x, $at->y),
          (int) $at->x, (int) $at->y);
      }
    }

    foreach ($this->edgeTriggers as $trigger) {
      if (! $report->isAnyReachable($trigger->area)) {
        $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::UNREACHABLE_EVENT,
          sprintf('No cell of the edge trigger to %s at (%d, %d) can be reached.',
            $trigger->destinationMap, $trigger->area->getX(), $trigger->area->getY()),
          $trigger->area->getX(), $trigger->area->getY());
      }
    }

    foreach ($this->npcs as $npc) {
      if ($npc->wanders || ! $npc->isTalkable) {
        continue;
      }

      foreach ($npc->getStandingCells() as [$x, $y]) {
        if (! $report->canSpeakTo($x, $y)) {
          $problems[] = new ReachabilityProblem($this->mapId, ReachabilityProblemKind::UNREACHABLE_NPC,
            sprintf('NPC %s at (%d, %d) can never be spoken to: no reachable cell is beside it or directly across one counter cell from it.',
              $npc->name, $x, $y), $x, $y);
        }
      }
    }

    return $problems;
  }

  /**
   * Whether a bounded candidate standing cell reaches this NPC under the
   * field's own predicate. The shared bound and predicate also govern the
   * authoring boundary; no reverse unbounded counter traversal is allowed.
   *
   * @param array<string, true> $reachable
   */
  private function isSpokenToFrom(NpcPlacement $npc, array $reachable): bool
  {
    return array_any($this->getTalkCells($npc), static fn(array $cell): bool => isset($reachable[self::key(...$cell)]));
  }

  /** @return list<array{int, int}> Cells from which the player speaks to this NPC, beside it or across one counter cell. */
  private function getTalkCells(NpcPlacement $npc): array
  {
    return $this->getTalkCellsAt($npc, $npc->x, $npc->y);
  }

  private function getTalkCellsAt(NpcPlacement $npc, int $targetX, int $targetY): array
  {
    $occupied = [self::key($targetX, $targetY) => true];

    foreach ($this->npcs as $other) {
      if ($other !== $npc && $other->placements === null) { $occupied[self::key($other->x, $other->y)] = true; }
    }

    return InteractionReach::findTalkCells($targetX, $targetY,
      fn(int $x, int $y): bool => ($this->collisions[$y][$x] ?? null) === CollisionType::COUNTER->value,
      static fn(int $x, int $y): bool => isset($occupied[self::key($x, $y)]));
  }

  /** @param array<string, true> $blocked */
  private function canStandOn(int $x, int $y, array $blocked): bool
  {
    $collision = $this->collisions[$y][$x] ?? null;
    // Map loading validates cells; direct analysis retains its tolerance of unknown non-null values.
    $collisionType = is_int($collision) ? CollisionType::tryFrom($collision) : null;

    return $collision !== null
      && $collisionType?->blocksMovement() !== true
      && ! isset($blocked[self::key($x, $y)]);
  }

  /** @param array<string, true> $blocked */
  private function describeBlockedCell(int $x, int $y, array $blocked): string
  {
    return match (true) {
      ! isset($this->collisions[$y][$x]) => 'outside the map',
      isset($blocked[self::key($x, $y)]) => 'where an NPC stands',
      default => 'on a cell the player cannot stand on',
    };
  }

  private static function key(int $x, int $y): string
  {
    return "{$x},{$y}";
  }
}
