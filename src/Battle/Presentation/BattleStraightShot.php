<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Animations\Timelines\EffectFlightContact;
use Ichiloto\Engine\Animations\Timelines\EffectHorizontalFacing;
use Ichiloto\Engine\Animations\Timelines\EffectStraightFlightFallback;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Sprites\PngAssetBounds;
use Ichiloto\Engine\Rendering\Sprites\PngAssetRayContact;
use RuntimeException;

/** Find a common ray through the presented targets in selection order. */
final class BattleStraightShot
{
  private const int MAX_PIXEL_READS = 2_000_000;

  /** Leave the arena at the captured height, independently of recipient art and hit order. */
  public static function planHorizontalExit(Vector2 $origin, float $arenaWidth, EffectHorizontalFacing $facing): BattlePresentationPath
  {
    return new BattlePresentationPath([
      [$origin->x, $origin->y],
      [$facing === EffectHorizontalFacing::WEST ? -1.0 : $arenaWidth + 1.0, $origin->y],
    ]);
  }

  /**
   * Resolve the same route for gameplay presentation and authoring diagnostics.
   *
   * @param non-empty-list<CanvasImage> $targets
   * @return array{path: BattlePresentationPath, fallback: ?EffectStraightFlightFallback, targetOrder: list<int>}|null
   */
  public static function planRoute(Vector2 $origin, array $targets, string $assetRoot, float $arenaWidth,
    EffectHorizontalFacing $exitFacing, EffectFlightContact $contactMode, ?EffectStraightFlightFallback $fallback): ?array
  {
    $bounds = self::getVisibleTargetBounds($targets, $assetRoot);
    $path = self::planThroughVisibleBounds($origin, $targets, $bounds, $assetRoot, $contactMode);
    if ($path !== null) { return ['path' => $path, 'fallback' => null, 'targetOrder' => array_keys($targets)]; }
    if ($fallback === null) { return null; }

    $path = match ($fallback) {
      EffectStraightFlightFallback::HORIZONTAL_EXIT => self::planHorizontalExit($origin, $arenaWidth, $exitFacing),
    };
    $distance = array_map(static fn(CanvasRectangle $body): float => hypot(
      $body->x + $body->width / 2 - $origin->x,
      $body->y + $body->height / 2 - $origin->y,
    ), $bounds);
    // Stable sort keeps the command's resolved order for equal distances.
    asort($distance, SORT_NUMERIC);
    return ['path' => $path, 'fallback' => $fallback, 'targetOrder' => array_keys($distance)];
  }

  /** @param non-empty-list<CanvasImage> $targets */
  public static function planVisible(Vector2 $origin, array $targets, string $assetRoot,
    EffectFlightContact $contactMode = EffectFlightContact::EDGE): ?BattlePresentationPath
  {
    return self::planThroughVisibleBounds($origin, $targets, self::getVisibleTargetBounds($targets, $assetRoot),
      $assetRoot, $contactMode);
  }

  /** @param non-empty-list<CanvasImage> $targets @return non-empty-list<CanvasRectangle> */
  private static function getVisibleTargetBounds(array $targets, string $assetRoot): array
  {
    $bounds = [];
    foreach ($targets as $target) {
      $visible = PngAssetBounds::getVisibleBounds($assetRoot, $target);
      $bounds[] = $visible['bounds']
        ?? throw new RuntimeException($visible['diagnostic'] ?? 'Battle flight requires visible target artwork.');
    }
    return $bounds;
  }

  /** @param non-empty-list<CanvasImage> $targets @param non-empty-list<CanvasRectangle> $bounds */
  private static function planThroughVisibleBounds(Vector2 $origin, array $targets, array $bounds, string $assetRoot,
    EffectFlightContact $contactMode): ?BattlePresentationPath
  {
    $heading = self::plan($origin, $bounds)?->getSampleAtProgress(1)['direction'] ?? null;
    if ($heading === null) { return null; }
    $preferred = (int)round(rad2deg(atan2($heading->y, $heading->x)));

    // Canvas rotation is in whole degrees. Test exactly those drawable rays
    // in order of proximity to the original rectangular aim.
    $rays = [];
    for ($offset = 0; $offset <= 180; $offset++) {
      foreach ([$preferred - $offset, $preferred + $offset] as $degrees) {
        $angle = ($degrees % 360 + 360) % 360;
        $rays[$angle] ??= ['direction' => new Vector2(cos(deg2rad($angle)), sin(deg2rad($angle))), 'distance' => 0.0];
      }
    }
    $remainingReads = self::MAX_PIXEL_READS;
    foreach ($targets as $index => $target) {
      $rays = PngAssetRayContact::trace($assetRoot, $target, $bounds[$index], $origin, $rays, $remainingReads,
        preferInterior: $contactMode === EffectFlightContact::INTERIOR && $index === array_key_last($targets));
      if ($rays === []) { return null; }
    }
    // Earlier bodies constrain the ordered ray. At the last body prefer the
    // most interior painted contact, keeping the original heading order on ties.
    $contact = reset($rays);
    if ($contactMode === EffectFlightContact::INTERIOR) {
      foreach ($rays as $ray) {
        if ($ray['depth'] > $contact['depth'] + 1e-6) { $contact = $ray; }
      }
    }
    return new BattlePresentationPath([[$origin->x, $origin->y],
      [$origin->x + $contact['direction']->x * $contact['distance'], $origin->y + $contact['direction']->y * $contact['distance']]]);
  }

  /** @param non-empty-list<CanvasRectangle> $targets */
  public static function plan(Vector2 $origin, array $targets): ?BattlePresentationPath
  {
    $last = $targets[array_key_last($targets)];
    $dx = $last->x + $last->width / 2 - $origin->x;
    $dy = $last->y + $last->height / 2 - $origin->y;
    $swap = abs($dy) > abs($dx);
    $sign = ($swap ? $dy : $dx) < 0 ? -1 : 1;
    $axes = array_map(static function (CanvasRectangle $rect) use ($origin, $swap, $sign): array {
      $forward = $swap ? $rect->y - $origin->y : $rect->x - $origin->x;
      $depth = $swap ? $rect->height : $rect->width;
      $across = $swap ? $rect->x - $origin->x : $rect->y - $origin->y;
      $breadth = $swap ? $rect->width : $rect->height;
      return $sign > 0 ? [$forward, $forward + $depth, $across, $across + $breadth]
        : [-$forward - $depth, -$forward, $across, $across + $breadth];
    }, $targets);
    $forward = abs($swap ? $dy : $dx);
    $preferred = $forward > 0 ? ($swap ? $dx : $dy) / $forward : 0.0;
    $candidates = [];
    foreach ([1, -1] as $side) {
      $interval = self::getSlopeInterval($axes, $side);
      if ($interval === null) { continue; }
      [$min, $max] = $interval;
      $preferredSide = $preferred * $side;
      $slope = $preferredSide >= $min && $preferredSide <= $max ? $preferredSide
        : tan((atan($min) + atan($max)) / 2);
      $candidates[] = [$slope * $side, abs(atan($slope * $side) - atan($preferred))];
    }
    if ($candidates === []) { return null; }
    usort($candidates, static fn(array $a, array $b): int => $a[1] <=> $b[1]);
    $slope = $candidates[0][0];
    $contact = 0.0;
    foreach ($axes as [$near, , $bottom, $top]) {
      $crossing = $slope > 0 ? $bottom / $slope : ($slope < 0 ? $top / $slope : 0.0);
      $contact = max($contact, $near, $crossing);
    }
    if ($contact === 0.0) {
      // The release is already inside the final body. Keep a direction for a
      // single ray instead of inventing an exit that falls outside that body.
      $contact = min($forward, $axes[array_key_last($axes)][1]);
    }
    $along = $contact * $sign;
    $across = $contact * $slope;
    return new BattlePresentationPath([[$origin->x, $origin->y],
      [$origin->x + ($swap ? $across : $along), $origin->y + ($swap ? $along : $across)]]);
  }

  /**
   * For nonnegative slope, a box occupies [nearX, farX] ∩ [nearY/s, farY/s]
   * along the forward axis. The greatest earlier entry must fit inside
   * every later exit. Comparing the two intervals yields bounds on s.
   *
   * @param list<array{float, float, float, float}> $axes
   * @return ?array{float, float}
   */
  private static function getSlopeInterval(array $axes, int $side): ?array
  {
    $min = $entryX = 0.0;
    $max = INF;
    $entryY = -INF;
    foreach ($axes as [$nearX, $farX, $nearY, $farY]) {
      if ($side < 0) { [$nearY, $farY] = [-$farY, -$nearY]; }
      if ($farX <= 0.0) { return null; }
      $entryX = max($entryX, $nearX);
      $entryY = max($entryY, $nearY);
      if ($entryX > $farX) { return null; }
      if ($entryY > $farY) { return null; }
      if ($entryX > 0) { $max = min($max, $farY / $entryX); }
      elseif ($farY < 0) { return null; }
      $min = max($min, $entryY / $farX);
      if ($min > $max) { return null; }
    }
    return [$min, $max];
  }
}
