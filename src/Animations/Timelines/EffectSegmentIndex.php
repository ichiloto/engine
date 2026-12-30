<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Animations\Timelines;

/**
 * Sparse, reversible interval lookup. Live playback, lookahead and inspection
 * may query the same immutable drawings in different orders. Only crossed
 * boundaries change membership. The lookup never advances the playhead.
 */
final class EffectSegmentIndex
{
  /** @var array<int, array<int, bool>> Frame => (authored position => entering). */
  private array $changes = [];
  /** @var list<int> */
  private array $boundaries;
  private int $cursor = 0;
  /** @var array<int, array> */
  private array $active = [];
  /** @var list<array> */
  private array $ordered;
  /** @var array<string, list<array>> Authored order, independent of the current frame. */
  private array $layers = [];

  /** @param array<int, array> $segments */
  public function __construct(public readonly array $segments)
  {
    $this->ordered = array_values($segments);
    foreach ($this->ordered as $position => $segment) {
      if (isset($segment['layer'])) { $this->layers[$segment['layer']][] = $segment; }
      $start = (int)($segment['startFrame'] ?? -1);
      $end = (int)($segment['endFrame'] ?? -1);
      if ($end < $start) { continue; }
      $this->changes[$start][$position] = true;
      if ($end < PHP_INT_MAX) { $this->changes[$end + 1][$position] = false; }
    }
    $this->boundaries = array_keys($this->changes);
    sort($this->boundaries);
  }

  /** @return list<array> */
  public function getLayerSegments(EffectTrackType $type): array
  {
    return $this->layers[$type->value] ?? [];
  }

  /** @return list<array> Authored order determines equal-depth and clear operations. */
  public function getActiveSegmentsAt(int $frame): array
  {
    $previous = $this->cursor;
    while ($this->cursor > 0 && $this->boundaries[$this->cursor - 1] > $frame) {
      $this->applyBoundary($this->boundaries[--$this->cursor], false);
    }
    while (isset($this->boundaries[$this->cursor]) && $this->boundaries[$this->cursor] <= $frame) {
      $this->applyBoundary($this->boundaries[$this->cursor++], true);
    }
    if ($this->cursor !== $previous) { ksort($this->active); }
    return array_values($this->active);
  }

  private function applyBoundary(int $boundary, bool $forward): void
  {
    foreach ($this->changes[$boundary] as $position => $entering) {
      if ($entering === $forward) {
        $this->active[$position] = $this->ordered[$position];
      } else {
        unset($this->active[$position]);
      }
    }
  }
}
