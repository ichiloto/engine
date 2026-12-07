<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Cutscenes\Presentation;

use Ichiloto\Engine\Battle\Presentation\BattleArenaDefinition;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasComposite;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasCompositeOperation;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasGroup;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImageFit;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Rendering\Presentation\PresentationLayerPolicy;
use InvalidArgumentException;

/** Seekable retained composition, with no audio, combat or world-camera mutation. */
final class CinematicStagePresentation
{
  /** @param ?\Closure(object, ?string): void $recordSource */
  public static function compose(CinematicStageFrame $frame, array $segments, string $assetRoot,
    int $width, int $height, bool $imageFlips = true, bool $compositing = true, ?\Closure $recordSource = null,
    bool $retainSourceAtViewport = true, ?BattleArenaDefinition $arena = null): PresentationCanvas
  {
    $images = $composites = $groups = $paintedBounds = [];
    $backdrop = $frame->getArenaBackdrop($arena, $assetRoot);
    $isLiveBackdrop = $backdrop !== null && $backdrop === $arena?->background;
    $hasBackground = $frame->active && $frame->stage->data['background'] !== null && !$isLiveBackdrop;
    if (!$compositing && ($hasBackground || $frame->cover['opacity'] > 0)) {
      throw new InvalidArgumentException('Renderer cannot draw the cinematic stage cover/background.');
    }
    if ($hasBackground) {
      $composites[] = self::createFill('cinematic-stage-background', $width, $height,
        $frame->stage->data['background'], PresentationLayerPolicy::CINEMATIC - ($backdrop === null ? 501 : 502), 1);
      $recordSource?->__invoke($composites[array_key_last($composites)], null);
    }
    if ($backdrop !== null) {
      $image = $isLiveBackdrop ? $backdrop : self::placeFamilyBackdrop($backdrop, $frame, $width, $height, $retainSourceAtViewport);
      if ($image !== null) {
        $images[] = $image;
        $paintedBounds[] = $image->getPaintBounds();
        $recordSource?->__invoke($image, null);
      }
    }
    if ($frame->drawsContent) {
      $litTracks = $frame->stage->data['arenaLightingTracks'] ?? [];
      $light = $litTracks === [] ? null : ($arena?->lighting
        ?? throw new InvalidArgumentException('The resolved battle arena requires authored scene lighting for this stage.'))->getActorColorTransform();
      if ($light !== null && !$compositing) {
        throw new InvalidArgumentException('Renderer cannot compose the stage lighting groups.');
      }
      foreach ($segments as $segment) {
        if ($segment['layer'] !== 'image' || $segment['startFrame'] > $frame->contentFrame
          || $segment['endFrame'] < $frame->contentFrame) { continue; }
        foreach ($segment['drawCommands'] as $command) {
          $data = $command['payload'] ?? [];
          if (($data['anchor'] ?? null) !== 'stage' || !($command['visible'] ?? true)) { continue; }
          $flipX = $data['flipX'] ?? false;
          $flipY = $data['flipY'] ?? false;
          if (!$imageFlips && ($flipX || $flipY)) { throw new InvalidArgumentException('Renderer cannot mirror a cinematic stage image.'); }
          $asset = $command['assetId'];
          $crop = \Ichiloto\Engine\Animations\Timelines\EffectImageSource::fromCommand($command)->getSourceRect($assetRoot);
          $frameWidth = $crop->width;
          $frameHeight = $crop->height;
          $placement = $data['placement'];
          $placement['size'] = CanvasImageFit::parse($data['fit'] ?? 'stretch')->getSize($frameWidth, $frameHeight,
            $placement['size']['width'], $placement['size']['height']);
          $pivot = $data['pivot'] ?? ['x' => .5, 'y' => .5];
          if ($flipX) { $pivot['x'] = 1 - $pivot['x']; }
          if ($flipY) { $pivot['y'] = 1 - $pivot['y']; }
          $rectangle = $frame->getImagePlacement($placement, $pivot, $command['position'], $width, $height);
          $id = 'cinematic-stage-' . $command['trackId'];
          $layer = PresentationLayerPolicy::CINEMATIC + $data['zIndex'];
          if ($retainSourceAtViewport) {
            // The command holds the authored cell. Camera motion changes only placement and viewport coverage.
            $destination = new CanvasRectangle(...$rectangle, allowOutsideCanvas: true);
            $image = new CanvasImage($id, $asset, $destination, $layer, $crop, $data['opacity'],
              flipX: $flipX, flipY: $flipY)->clipToViewport($width, $height);
          } else {
            $image = CanvasImage::createClipped($id, $asset, $rectangle['x'], $rectangle['y'],
              $rectangle['width'], $rectangle['height'], $width, $height, $layer, $crop, $flipX, $flipY, $data['opacity']);
          }
          if ($image !== null) {
            $paintedBounds[] = $image->getPaintBounds();
            if ($light !== null) {
              // Keep equally layered images in the authored order, whether they receive light or not.
              $group = new CanvasGroup($id . '-arena-light', 0, 0, new PresentationCanvas($width, $height, [$image]),
                $layer, colorTransform: in_array($command['trackId'], $litTracks, true) ? $light : null);
              $groups[] = $group;
              $recordSource?->__invoke($group, $command['trackId']);
            } else {
              $images[] = $image;
              $recordSource?->__invoke($image, $command['trackId']);
            }
          }
        }
      }
    }
    if ($frame->cover['opacity'] > 0) {
      $composites[] = self::createFill('cinematic-stage-cover', $width, $height, $frame->cover['color'],
        PresentationLayerPolicy::TRANSITION, $frame->cover['opacity']);
      $recordSource?->__invoke($composites[array_key_last($composites)], null);
    }
    return new PresentationCanvas($width, $height, $images, composites: $composites,
      protectedAreas: $hasBackground || $frame->cover['opacity'] > 0
        ? [new CanvasRectangle(0, 0, $width, $height)]
        // An image protects what it paints: a source retained behind the viewport clip paints only its visible part.
        : $paintedBounds, groups: $groups);
  }

  /** Family scenery shares the stage camera and its authored canvas coordinates. */
  private static function placeFamilyBackdrop(CanvasImage $source, CinematicStageFrame $frame,
    int $width, int $height, bool $retainSourceAtViewport): ?CanvasImage
  {
    $stageWidth = $source->destination->width;
    $stageHeight = $source->destination->height;
    $rectangle = $frame->getImagePlacement([
      'position' => ['x' => $stageWidth / 2, 'y' => $stageHeight / 2],
      'size' => ['width' => $stageWidth, 'height' => $stageHeight],
    ], ['x' => .5, 'y' => .5], ['x' => 0, 'y' => 0], $width, $height);
    if (!$retainSourceAtViewport) {
      return CanvasImage::createClipped($source->id, $source->asset, $rectangle['x'], $rectangle['y'],
        $rectangle['width'], $rectangle['height'], $width, $height, $source->layer, $source->sourceRect);
    }
    return new CanvasImage($source->id, $source->asset, new CanvasRectangle(...$rectangle, allowOutsideCanvas: true),
      $source->layer, $source->sourceRect)->clipToViewport($width, $height);
  }

  /** A one-pixel solid surface avoids allocating a viewport-sized temporary raster. */
  private static function createFill(string $id, int $width, int $height, string $color, int $layer, float $opacity): CanvasComposite
  {
    $hex = match ($color) { 'black' => '000000', 'white' => 'ffffff', default => substr($color, 1) };
    $rgb = ['kind' => 'rgb', 'r' => hexdec(substr($hex, 0, 2)), 'g' => hexdec(substr($hex, 2, 2)),
      'b' => hexdec(substr($hex, 4, 2))];
    return new CanvasComposite($id, 1, 1, new CanvasRectangle(0, 0, $width, $height), [
      new CanvasCompositeOperation(['type' => 'fill', 'destination' => ['x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
        'brush' => ['type' => 'solid', 'color' => $rgb]]),
    ], $layer, $opacity);
  }
}
