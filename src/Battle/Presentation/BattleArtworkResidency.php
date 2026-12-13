<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Core\Clocks\RuntimeClock;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldPreparation, AssetHoldPreparationState, AssetHoldReadiness, AssetHoldRequest, AssetHoldResource};
use Ichiloto\Engine\Rendering\Runtime\RendererRuntime;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;

/** Keep a battle presentation waiting for live renderer leases, including after a reread. */
final class BattleArtworkResidency
{
  /** @param list<string> $paths @param list<AssetHoldRequest> $shared */
  public static function prepareSkin(RendererRuntime $runtime, array $paths, array $shared): ?AssetHoldPreparation
  {
    if (!$runtime->supports(RendererSessionConfig::ASSET_HOLDS) || $paths === []) { return null; }
    $resources = [];
    foreach ($paths as $path) {
      $resource = new AssetHoldResource($path);
      $resources[$resource->getKey()] = $resource;
    }
    return new AssetHoldPreparation($runtime->assetHolds, $resources, RuntimeClock::getSeconds(), null, $shared);
  }

  public static function pollReadiness(?AssetHoldPreparation $preparation, string $owner): bool
  {
    if ($preparation === null) { return true; }
    $state = $preparation->pollAt(RuntimeClock::getSeconds());
    if ($state === AssetHoldPreparationState::READY) {
      $state = match ($preparation->scope->getReadiness()) {
        AssetHoldReadiness::READY => AssetHoldPreparationState::READY,
        AssetHoldReadiness::WAITING => AssetHoldPreparationState::WAITING,
        AssetHoldReadiness::REFUSED => AssetHoldPreparationState::REFUSED,
        AssetHoldReadiness::UNSUPPORTED => AssetHoldPreparationState::UNSUPPORTED,
      };
    }
    if ($state === AssetHoldPreparationState::READY) { return true; }
    if ($state === AssetHoldPreparationState::WAITING) { return false; }
    $detail = $preparation->describeFailure($state);
    // Keep the cancelled decision attached so a second poll cannot reveal incomplete artwork.
    $preparation->release();
    throw new RendererTransportException($owner . ' resource preparation failed: ' . $detail);
  }
}
