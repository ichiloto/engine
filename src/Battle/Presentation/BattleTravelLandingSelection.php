<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasValidation;
use InvalidArgumentException;

/** Selects a visible held-pose anchor, with traversal owned by the continuous ground router. */
final readonly class BattleTravelLandingSelection
{
  /**
   * @param array<int, array{int, int}> $poseRows
   * @param list<array<int, array{int, int}>> $battlerRows
   */
  public function __construct(public array $poseRows, public array $battlerRows, public BattleGroundBand $ground,
    public CanvasRectangle $heldBounds, public ?CanvasRectangle $returnBounds = null,
    public ?CanvasRectangle $targetBounds = null) {}

  /** @param list<array<int, array{int, int}>> $frames */
  public static function getRowEnvelope(array $frames): ?CanvasRectangle
  {
    $left = $top = INF;
    $right = $bottom = -INF;
    foreach ($frames as $rows) {
      foreach ($rows as $y => [$from, $through]) {
        $left = min($left, $from);
        $top = min($top, $y);
        $right = max($right, $through + 1);
        $bottom = max($bottom, $y + 1);
      }
    }
    return $left >= $right ? null
      : new CanvasRectangle($left, $top, $right - $left, $bottom - $top, allowOutsideCanvas: true);
  }

  /**
   * Visual spans cover inclusive logical pixels at the final pose only.
   * Occupied ground rectangles are continuous open interiors for the entire route.
   *
   * @param array{float, float} $start
   * @param array{float, float, float, float} $allowed Left, top, right and bottom legal anchor limits.
   * @param list<array{float, float, float, float}> $groundObstacles Ground obstacles expanded by the moving footing.
   * @param array<int, array{int, int}> $poseRows Inclusive horizontal spans relative to the moving foot.
   * @param list<array<int, array{int, int}>> $battlerRows Inclusive spans for the standing battlers' resting cells.
   * @param array{float, float, float, float}|null $landingArea Additional anchor limits for the held pose.
   * @return list<array{float|int, float|int}>|null
   */
  public static function findRoute(array $start, array $allowed, array $groundObstacles,
    Vector2 $preferred, float $targetX, int $direction, array $poseRows, array $battlerRows, ?array $landingArea = null): ?array
  {
    if (!in_array($direction, [-1, 1], true) || !is_finite($targetX)
      || !is_finite($preferred->x) || !is_finite($preferred->y)
      || array_any($allowed, static fn(int|float $edge): bool => !is_finite($edge) || abs($edge) > CanvasValidation::MAX_EXTENT)) {
      throw new InvalidArgumentException('Battle landing requires bounded anchor limits and a finite direction and target.');
    }
    [$left, $top, $right, $bottom] = $landingArea ?? $allowed;
    $minX = (int)ceil($direction > 0 ? max($left, floor($targetX) + 1) : $left);
    $maxX = (int)floor($direction < 0 ? min($right, ceil($targetX) - 1) : $right);
    if ($minX > $maxX || $top > $bottom || count($groundObstacles) > BattleRectangleRoute::MAX_OBSTACLES) {
      return null;
    }

    $candidates = [];
    $standingByRow = [];
    foreach ($battlerRows as $rows) {
      foreach ($rows as $row => $span) { $standingByRow[$row][] = $span; }
    }
    foreach ($standingByRow as $row => $spans) {
      // Adjacent inclusive spans occupy one interval, even when they came
      // from different idle cells. Keep separate intervals across real gaps.
      usort($spans, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
      $merged = [];
      foreach ($spans as [$from, $through]) {
        $last = array_key_last($merged);
        if ($last !== null && $from <= $merged[$last][1] + 1) {
          $merged[$last][1] = max($merged[$last][1], $through);
        } else {
          $merged[] = [$from, $through];
        }
      }
      $standingByRow[$row] = $merged;
    }
    // Choose the smaller coordinate on a half-pixel tie, as the final ordering does.
    $preferredX = (int)ceil(max($minX, min($maxX, $preferred->x)) - .5);
    $maxY = (int)floor($bottom);
    for ($y = (int)ceil($top); $y <= $maxY; $y++) {
      $blockedOnGround = [];
      foreach ($groundObstacles as [$from, $above, $to, $below]) {
        if ($y > $above && $y < $below) { $blockedOnGround[] = [$from, $to]; }
      }
      $blockedInView = [];
      foreach ($poseRows as $dy => [$poseLeft, $poseRight]) {
        foreach ($standingByRow[$y + $dy] ?? [] as [$standingLeft, $standingRight]) {
          $from = $standingLeft - $poseRight;
          $through = $standingRight - $poseLeft;
          if ($from <= $maxX && $through >= $minX) {
            // Open half-pixel boundaries exclude both edge pixels of the span.
            $blockedInView[] = [$from - .5, $through + .5];
          }
        }
      }
      usort($blockedOnGround, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
      usort($blockedInView, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

      // Partition at the continuous ground barriers before sampling integer anchors.
      // An obstacle between adjacent integers can disconnect their reachable paths.
      foreach (self::subtractOpenIntervals($minX, $maxX, $blockedOnGround) as [$openLeft, $openRight]) {
        $from = (int)ceil($openLeft);
        $to = (int)floor($openRight);
        if ($from > $to) { continue; }
        foreach (self::subtractOpenIntervals($from, $to, $blockedInView) as [$visibleLeft, $visibleRight]) {
          $sampleLeft = (int)ceil($visibleLeft);
          $sampleRight = (int)floor($visibleRight);
          if ($sampleLeft > $sampleRight) { continue; }
          // Every candidate in this interval can reach this sample along the ground.
          $x = max($sampleLeft, min($sampleRight, $preferredX));
          $candidates[] = ['point' => [$x, $y], 'rank' => hypot($x - $preferred->x, $y - $preferred->y)];
        }
      }
    }
    usort($candidates, static fn(array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: ($a['point'] <=> $b['point']));
    return BattleRectangleRoute::findPreferredRoute($start, array_column($candidates, 'point'), $allowed, $groundObstacles);
  }

  /**
   * @param list<array{float|int, float|int}> $blocked Ascending by left edge.
   * @return iterable<array{float|int, float|int}>
   */
  private static function subtractOpenIntervals(float|int $left, float|int $right, array $blocked): iterable
  {
    foreach ($blocked as [$from, $through]) {
      if ($from > $right) { break; }
      if ($through <= $left) { continue; }
      if ($from >= $left) { yield [$left, $from]; }
      $left = $through;
      if ($left > $right) { return; }
    }
    yield [$left, $right];
  }
}
