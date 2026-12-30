<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Cutscenes\Presentation;

use Ichiloto\Engine\Battle\Presentation\BattleArenaDefinition;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\PresentationLayerPolicy;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
use Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight;
use InvalidArgumentException;

/** One immutable frame transform shared by every stage image and attachment. */
final readonly class CinematicStageFrame
{
  public function __construct(public CinematicStage $stage, public bool $active, public int $contentFrame,
    public array $camera, public array $cover, public bool $drawsContent) {}

  /** Resource preparation and rendering use this same source, on the sampled stage clock. */
  public function getArenaBackdrop(?BattleArenaDefinition $arena, string $assetRoot): ?CanvasImage
  {
    if (!$this->active || !isset($this->stage->data['arenaBackdrops'])) { return null; }
    if ($arena === null) { throw new InvalidArgumentException('This cinematic stage requires a resolved battle arena.'); }
    $key = array_find(array_reverse($this->stage->data['arenaBackdrops']),
      fn(array $key): bool => $key['frame'] <= $this->contentFrame);
    if ($key === null) { throw new InvalidArgumentException('The sampled stage frame has no arena backdrop.'); }
    if ($key['source'] === CinematicArenaBackdropSource::ARENA->value) { return $arena->background; }
    $setting = $arena->setting?->value;
    if ($setting === null || !isset($key['assets'][$setting])) {
      throw new InvalidArgumentException(sprintf('Stage backdrop %s has no plate for the setting of battle arena %s.',
        $key['id'], $arena->name));
    }
    $canvas = $this->stage->data['canvas'];
    $asset = $key['assets'][$setting];
    $size = PngAssetPreflight::inspect($assetRoot, $asset);
    return new CanvasImage('cinematic-arena-backdrop', $asset,
      new CanvasRectangle(0, 0, $canvas['width'], $canvas['height']), PresentationLayerPolicy::CINEMATIC - 501,
      new SpriteSourceRect(0, 0, $size['width'], $size['height']));
  }

  /** @return array{x: int|float, y: int|float, width: int|float, height: int|float} The placed image's screen rectangle. */
  public function getImagePlacement(array $placement, array $pivot, array $offset, int $width, int $height): array
  {
    $scale = min($width / $this->stage->data['canvas']['width'], $height / $this->stage->data['canvas']['height'])
      * $this->camera['zoom'];
    $point = isset($placement['subject'])
      ? $this->stage->getSubjectPoint($placement['subject'], $placement['attachment'] ?? null) : ['x' => 0, 'y' => 0];
    $x = $point['x'] + $placement['position']['x'] + $offset['x'];
    $y = $point['y'] + $placement['position']['y'] + $offset['y'];
    return ['x' => $width / 2 + ($x - $this->camera['focus']['x'] - $placement['size']['width'] * $pivot['x']) * $scale,
      'y' => $height / 2 + ($y - $this->camera['focus']['y'] - $placement['size']['height'] * $pivot['y']) * $scale,
      'width' => $placement['size']['width'] * $scale, 'height' => $placement['size']['height'] * $scale];
  }
}
