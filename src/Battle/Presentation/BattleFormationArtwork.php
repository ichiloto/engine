<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Core\Clocks\RuntimeClock;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldLeases, AssetHoldPreparationState, AssetHoldRequest, AssetHoldResource, AssetHoldWindow};
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;

/** Keep the last drawable formation resident while an actual replacement is prepared. */
final class BattleFormationArtwork
{
  private readonly AssetHoldWindow $window;
  private ?array $formationKey = null;
  private ?BattleArtworkPreparation $geometry = null;
  /** @var array<string, AssetHoldResource> */
  private array $resources = [];

  public function __construct(private readonly GraphicalBattlePresentation $presentation, AssetHoldLeases $leases)
  {
    $this->window = new AssetHoldWindow($leases);
  }

  /** @param list<AssetHoldRequest> $shared */
  public function pollReadiness(array $shared, ?BattleCommandPlayback $playback = null): bool
  {
    $key = $this->presentation->getFormationResourceKey($playback);
    if ($key !== $this->formationKey) {
      $this->geometry?->cancel();
      $this->geometry = $this->presentation->prepareFormationArtwork($playback);
      $this->resources = $this->presentation->collectFormationResources($playback);
      $this->formationKey = $key;
      $this->window->clearPending();
    }
    $geometryReady = $this->geometry?->poll() ?? true;
    if ($geometryReady) { $this->geometry = null; }
    $state = $this->window->selectResources($this->resources, RuntimeClock::getSeconds(), $shared,
      activateWhenReady: $geometryReady);
    if ($state !== AssetHoldPreparationState::READY && $state !== AssetHoldPreparationState::WAITING) {
      throw new RendererTransportException('Battle formation resource preparation failed: '
        . $this->window->describeSelectionFailure($this->resources, $state));
    }
    return $geometryReady && $state === AssetHoldPreparationState::READY;
  }

  /** @return list<AssetHoldRequest> Live requests available to frame and command owners. */
  public function getRequests(): array
  {
    return array_values(array_column([
      ...$this->window->getCurrentRequests(), ...$this->window->getPendingRequests(),
    ], null, 'id'));
  }

  public function release(): void
  {
    $this->geometry?->cancel();
    $this->geometry = null;
    $this->window->release();
  }
}
