<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Closure;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldLeases, AssetHoldReadiness, AssetHoldReason, AssetHoldRequest, AssetHoldResource, AssetHoldState};
use Ichiloto\Engine\Util\Debug;
use InvalidArgumentException;
use RuntimeException;

/** The field's future density changes share the renderer worker with the next film image.
 * Admit at most one new preparation between feedback rounds. The playback window still
 * requires the complete set at the first scaled exposure.
 */
final class BattleScaledFieldPrefetch
{
  /** @var array<string, AssetHoldResource> */
  private array $remaining = [];
  /** @var array<string, AssetHoldResource> */
  private array $submitted = [];
  private bool $hasYielded = false;

  public function __construct(private readonly AssetHoldLeases $leases) {}

  /** Reuse matching work when the impact changes the field's participants.
   * @param array<string, AssetHoldResource> $resources
   */
  public function replaceResources(array $resources): void
  {
    $next = [];
    foreach ($resources as $resource) { $next[$resource->getKey()] = $resource; }
    $retain = array_intersect_key($this->submitted, $next);
    if ($retain !== $this->submitted) {
      $this->leases->replaceResources($this, $retain);
      $this->submitted = $retain;
    }
    $this->remaining = array_diff_key($next, $this->submitted);
  }

  /** @param Closure(): list<AssetHoldRequest> $share */
  public function advance(Closure $share): void
  {
    if ($this->submitted !== []) {
      $state = $this->leases->getReadiness($this);
      if ($state === AssetHoldReadiness::WAITING) { return; }
      if ($state !== AssetHoldReadiness::READY) {
        Debug::warn('Scaled field prefetch ' . strtolower($state->name) . '.');
        $this->release();
        return;
      }
    }
    $key = array_key_first($this->remaining);
    if ($key === null) { return; }
    $this->submitted[$key] = $this->remaining[$key];
    unset($this->remaining[$key]);
    try { $this->leases->replaceResources($this, $this->submitted, $share()); }
    catch (InvalidArgumentException|RuntimeException $failure) {
      $this->release();
      Debug::warn('Scaled field prefetch unavailable: ' . $failure->getMessage());
    }
  }

  /** @return list<AssetHoldRequest> */
  public function getRequests(): array
  {
    if ($this->submitted === []) { return []; }
    if ($this->leases->getReadiness($this) === AssetHoldReadiness::REFUSED) {
      // Give actual demand its own attempt, as the ordinary rolling window does.
      $this->release();
      return [];
    }
    return $this->leases->getOwnedRequests($this);
  }

  /** The next advance runs only once the mandatory picture is ready. Give
   * displaced work one more turn on the worker. Repeated pressure leaves
   * it to the demand window, without cycling the same requests forever.
   */
  public function yieldToRequiredPicture(): bool
  {
    if ($this->submitted === []) { return false; }
    if ($this->leases->getReadiness($this) === AssetHoldReadiness::REFUSED) {
      // A single reply can refuse the required picture and a later zoom layer.
      // Earlier layers still pin memory. Only budget pressure warrants rescheduling.
      $held = $permanent = false;
      foreach ($this->leases->getStatuses($this) as $status) {
        if ($status->state === AssetHoldState::HELD) { $held = true; }
        if ($status->state === AssetHoldState::REFUSED && $status->reason !== AssetHoldReason::OVER_BUDGET) {
          $permanent = true;
        }
      }
      if (!$held || $permanent) {
        $this->release();
        return $held;
      }
    }
    $displaced = $this->submitted + $this->remaining;
    $this->release();
    if (!$this->hasYielded) {
      $this->remaining = $displaced;
      $this->hasYielded = true;
    }
    return true;
  }

  public function release(): void
  {
    if ($this->submitted !== []) { $this->leases->releaseOwner($this); }
    $this->submitted = $this->remaining = [];
  }
}
