<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Field\Reachability;

use Closure;
use Ichiloto\Engine\Field\Npc;
use InvalidArgumentException;

/**
 * Explores legal autonomous NPC steps with the player at one fixed origin.
 * The caller owns map passability and what counts as an exit. This search uses
 * the scene's present cast and the runtime's wandering bounds.
 */
final readonly class NpcEgressSearch
{
  /** @param Closure(int, int, array<string, true>): bool $canStandOn */
  public function __construct(
    private Closure $canStandOn,
    /** @var Closure(array<string, true>): bool */
    private Closure $canWalkOut,
    /** @var array{int, int} */
    private array $origin,
  )
  {
  }

  /** @param iterable<Npc> $presentNpcs */
  public function search(iterable $presentNpcs, int $limit): NpcEgressReport
  {
    if ($limit < 1) {
      throw new InvalidArgumentException('The NPC egress search needs a positive limit.');
    }

    $fixed = $starts = $walkers = [];
    foreach ($presentNpcs as $npc) {
      $cell = [(int) $npc->position->x, (int) $npc->position->y];
      if (! $npc->wanders || $npc->bed?->isOccupied) {
        $fixed[self::getKey($cell)] = true;
      } else {
        $starts[] = $cell;
        $walkers[] = $npc;
      }
    }
    if (! ($this->canWalkOut)($fixed + self::getOccupiedCells($starts))) {
      return new NpcEgressReport(NpcEgressStatus::NO_INITIAL_EXIT, 1);
    }

    // If a route avoids every possible walker destination, it is available
    // in all arrangements. The starting cells must also be kept occupied.
    $possible = $fixed;
    $player = $fixed + [self::getKey($this->origin) => true];
    foreach ($walkers as $index => $walker) {
      $possible += $this->getWanderDomain($walker, $starts[$index], $player);
    }
    if (($this->canWalkOut)($possible)) {
      return new NpcEgressReport(NpcEgressStatus::CLEAR, 1);
    }

    $queue = [$starts];
    $seen = [serialize($starts) => true];
    $budgetExhausted = false;

    for ($head = 0; $head < count($queue); $head++) {
      $arrangement = $queue[$head];
      $occupied = $fixed + self::getOccupiedCells($arrangement);
      if ($head > 0 && ! ($this->canWalkOut)($occupied)) {
        $witness = [];
        foreach ($arrangement as $index => [$x, $y]) {
          $npc = $walkers[$index];
          $witness[] = ['id' => $npc->id, 'name' => $npc->name, 'x' => $x, 'y' => $y];
        }

        return new NpcEgressReport(NpcEgressStatus::CAN_BLOCK_EXIT, $head + 1, $witness);
      }

      // Already queued arrangements can still prove that the exit is blocked.
      if ($budgetExhausted) {
        continue;
      }

      $blocked = $occupied + $player;
      foreach ($arrangement as $index => $cell) {
        foreach ($this->getSteps($walkers[$index], $cell, $blocked) as $next) {
          $moved = $arrangement;
          $moved[$index] = $next;
          $key = serialize($moved);
          if (isset($seen[$key])) {
            continue;
          }
          if (count($queue) >= $limit) {
            $budgetExhausted = true;
            break 2;
          }
          $seen[$key] = true;
          $queue[] = $moved;
        }
      }
    }

    return new NpcEgressReport($budgetExhausted ? NpcEgressStatus::SEARCH_LIMIT : NpcEgressStatus::CLEAR, count($queue));
  }

  /** @param array{int, int} $start
   * @param array<string, true> $blocked
   * @return array<string, true>
   */
  private function getWanderDomain(Npc $npc, array $start, array $blocked): array
  {
    $queue = [$start];
    $visited = [self::getKey($start) => true];
    for ($head = 0; $head < count($queue); $head++) {
      foreach ($this->getSteps($npc, $queue[$head], $blocked + $visited) as $next) {
        $visited[self::getKey($next)] = true;
        $queue[] = $next;
      }
    }

    return $visited;
  }

  /** @param array{int, int} $cell
   * @param array<string, true> $blocked
   * @return iterable<array{int, int}>
   */
  private function getSteps(Npc $npc, array $cell, array $blocked): iterable
  {
    [$x, $y] = $cell;
    foreach ([[$x, $y - 1], [$x + 1, $y], [$x, $y + 1], [$x - 1, $y]] as [$nx, $ny]) {
      if ($npc->allowsWanderTo($nx, $ny) && ($this->canStandOn)($nx, $ny, $blocked)) {
        yield [$nx, $ny];
      }
    }
  }

  /** @param list<array{int, int}> $positions
   * @return array<string, true>
   */
  private static function getOccupiedCells(array $positions): array
  {
    return array_fill_keys(array_map(self::getKey(...), $positions), true);
  }

  /** @param array{int, int} $cell */
  private static function getKey(array $cell): string
  {
    return "{$cell[0]},{$cell[1]}";
  }
}
