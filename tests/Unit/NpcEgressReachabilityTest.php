<?php

declare(strict_types=1);

use Ichiloto\Engine\Core\CellArea;
use Ichiloto\Engine\Core\Enumerations\MovementHeading;
use Ichiloto\Engine\Core\Rect;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Events\Enumerations\CollisionType;
use Ichiloto\Engine\Events\Enumerations\EventEngagement;
use Ichiloto\Engine\Events\Triggers\TransferPlayerTrigger;
use Ichiloto\Engine\Field\MapTrigger;
use Ichiloto\Engine\Field\Npc;
use Ichiloto\Engine\Field\Reachability\MapReachability;
use Ichiloto\Engine\Field\Reachability\NpcEgressStatus;
use Ichiloto\Engine\Field\Reachability\ReachabilityEvent;

/** @param list<string> $rows */
function npcEgressTestMap(array $rows, int $exitX, int $exitY): MapReachability
{
  $grid = array_map(static fn(string $row): array => array_map(
    static fn(string $tile): int => ($tile === '#' ? CollisionType::SOLID : CollisionType::NONE)->value,
    str_split($row),
  ), $rows);

  return new MapReachability('room', $grid,
    edgeTriggers: [new MapTrigger('outside', new Rect($exitX, $exitY, 1, 1), new Vector2(1, 1))]);
}

/** @param array{x: int, y: int, width: int, height: int} $area */
function npcEgressTestWalker(string $name, int $x, int $y, array $area): Npc
{
  return new Npc(name: $name, sprite: '@', position: new Vector2($x, $y), wanders: true, wanderArea: $area, id: $name);
}

it('finds the walking cell that can cut off an exit without moving the live NPC', function () {
  $map = npcEgressTestMap(['##..#', '#...#', '##.##', '#...#', '#####'], 1, 1);
  $server = npcEgressTestWalker('Server', 3, 1, ['x' => 2, 'y' => 1, 'width' => 2, 'height' => 2]);
  $position = [$server->position->x, $server->position->y];
  $result = $map->analyzeNpcEgress([1, 3], [$server]);
  $fixed = new Npc(name: 'Fixed', sprite: '@', position: new Vector2(2, 2));
  $side = npcEgressTestWalker('Side', 3, 1, ['x' => 3, 'y' => 0, 'width' => 1, 'height' => 2]);

  expect($result->status)->toBe(NpcEgressStatus::CAN_BLOCK_EXIT)
    ->and($result->witness[0]['x'])->toBe(2)
    ->and([$server->position->x, $server->position->y])->toBe($position)
    ->and($map->analyzeNpcEgress([1, 3], [$side])->status)->toBe(NpcEgressStatus::CLEAR)
    ->and($map->analyzeNpcEgress([1, 3], [$server], 1)->status)->toBe(NpcEgressStatus::SEARCH_LIMIT)
    ->and($map->analyzeNpcEgress([1, 3], [$fixed])->status)->toBe(NpcEgressStatus::NO_INITIAL_EXIT);
});

it('can find a closed route that neither wanderer can cut off alone', function () {
  $map = npcEgressTestMap(['####.##', '#.....#', '#.###.#', '#.....#', '####.##'], 5, 2);
  $north = npcEgressTestWalker('North', 4, 0, ['x' => 4, 'y' => 0, 'width' => 1, 'height' => 2]);
  $south = npcEgressTestWalker('South', 4, 4, ['x' => 4, 'y' => 3, 'width' => 1, 'height' => 2]);

  expect($map->analyzeNpcEgress([1, 2], [$north])->status)->toBe(NpcEgressStatus::CLEAR)
    ->and($map->analyzeNpcEgress([1, 2], [$south])->status)->toBe(NpcEgressStatus::CLEAR)
    ->and($map->analyzeNpcEgress([1, 2], [$north, $south])->status)->toBe(NpcEgressStatus::CAN_BLOCK_EXIT);
});

it('keeps the saved player cell outside the NPC walking domain and can step off and back onto an exit', function () {
  $map = npcEgressTestMap(['....'], 3, 0);
  $behind = npcEgressTestWalker('Behind', 0, 0, ['x' => 0, 'y' => 0, 'width' => 4, 'height' => 1]);

  expect($map->analyzeNpcEgress([1, 0], [$behind])->status)->toBe(NpcEgressStatus::CLEAR)
    ->and($map->analyzeNpcEgress([3, 0], [])->status)->toBe(NpcEgressStatus::CLEAR)
    ->and(npcEgressTestMap(['.'], 0, 0)->analyzeNpcEgress([0, 0], [])->status)->toBe(NpcEgressStatus::NO_INITIAL_EXIT);
});

it('recognises an exit operated from a legal facing cell', function () {
  $exit = new ReachabilityEvent(CellArea::fromCells([[0, 0]]), TransferPlayerTrigger::class,
    engagement: EventEngagement::FACING, facing: [MovementHeading::WEST]);
  $map = new MapReachability('room', [[CollisionType::SOLID->value, CollisionType::NONE->value]], events: [$exit]);

  expect($map->analyzeNpcEgress([1, 0], [])->status)->toBe(NpcEgressStatus::CLEAR);
});
