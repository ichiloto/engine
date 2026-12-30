<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Closure;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldLeases, AssetHoldLimitException, AssetHoldPrefetch, AssetHoldPreparation, AssetHoldPreparationState, AssetHoldWindow};
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use InvalidArgumentException;

/** A command's rolling image residency. Playback owns time and cues; this owner only approves resource-safe advances. */
final class BattleCommandResourceStream
{
  public readonly AssetHoldPreparation $initialPreparation;
  private readonly AssetHoldWindow $window;
  private array $returns;
  private array $scaledField = [];
  private readonly BattleScaledFieldPrefetch $fieldPrefetch;
  private ?int $firstScaledFrame = null;
  private ?int $lastScaledFrame = null;
  private array $firstImages = [];
  private float $firstImageSeconds = 0;
  private ?float $waitingAt = null;
  private readonly AssetHoldPrefetch $following;
  private ?float $followingAt = null;
  private BattlePictureLookahead $depth = BattlePictureLookahead::NEXT;
  private ?float $lookaheadAt = null;
  private ?float $scanAgainAfter = null;
  private bool $initialReady = false;
  public private(set) bool $didResumeWait = false;
  private bool $reducedMotion;

  /** @param Closure(): array $collectReturns @param Closure(): array $sharedRequests @param Closure(): bool $prefersReducedMotion */
  public function __construct(private readonly BattleCommandPlayback $playback, AssetHoldLeases $leases,
    private readonly string $assetRoot, private readonly Closure $collectReturns,
    private readonly Closure $sharedRequests, private readonly Closure $prefersReducedMotion,
    AssetHoldPrefetch $prefetch, float $startedAt, private readonly ?Closure $collectScaledField = null,
    private readonly ?BattleArenaDefinition $arena = null)
  {
    $this->following = new AssetHoldPrefetch($leases);
    $this->fieldPrefetch = new BattleScaledFieldPrefetch($leases);
    $this->reducedMotion = $prefersReducedMotion();
    $this->returns = $collectReturns();
    $this->refreshScaledField();
    $this->findFirstImages();
    $this->initialPreparation = $prefetch->prepareResources(
      $this->resourcesAt(0), $startedAt, null, $sharedRequests());
    $this->window = new AssetHoldWindow($leases, $this->initialPreparation);
  }

  /** The first painted cohort is ready before entry cues, even when the command opens with a blank prelude. */
  public function prepareInitialAt(float $now): AssetHoldPreparationState
  {
    $this->syncMotionMode();
    $state = $this->selectRequiredResourcesAt(0, $now);
    if ($state === AssetHoldPreparationState::READY) { $this->initialReady = true; }
    return $state;
  }

  /** Return only elapsed time whose crossed image cohorts are ready. Wait time never becomes catch-up time. */
  public function approveElapsedSeconds(float $seconds, float $now, array $decisionTimes = []): float
  {
    $this->didResumeWait = false;
    if (!is_finite($seconds) || !is_finite($this->playback->elapsedSeconds + max(0, $seconds))) {
      throw new InvalidArgumentException('Resource-safe command advancement requires finite elapsed seconds.');
    }
    if ($this->playback->isPaused || $this->playback->isCompleted || !$this->initialReady) { return 0; }
    $this->syncMotionMode();
    $current = $this->playback->elapsedSeconds;
    if ($this->waitingAt !== null) {
      $at = $this->waitingAt;
      $state = $this->selectRequiredResourcesAt($at, $now);
      if ($state !== AssetHoldPreparationState::READY) { return 0; }
      $this->waitingAt = null;
      $this->didResumeWait = true;
      $this->lookaheadAt = null;
      $this->scanAgainAfter = null;
      return max(0, $at - $current);
    }
    $safe = $current;
    $until = $current + max(0, $seconds);
    $extra = array_values(array_filter($decisionTimes, static fn(float $at): bool => $at > $current && $at <= $until));
    foreach ($this->playback->iterateResourceSampleTimes($until, $extra) as $at) {
      $state = $this->selectRequiredResourcesAt($at, $now);
      if ($state !== AssetHoldPreparationState::READY) {
        // A previously requested drawing missed its deadline. Give the worker one
        // more exposure of lead for the rest of this command, without skipping cues.
        if ($this->depth === BattlePictureLookahead::OUTSTANDING && $this->lookaheadAt !== null && $at >= $this->lookaheadAt) {
          $this->depth = BattlePictureLookahead::NEXT_TWO;
        }
        $this->waitingAt = $at;
        return max(0, $safe - $current);
      }
      if ($this->lookaheadAt !== null && $at >= $this->lookaheadAt) {
        $this->lookaheadAt = null;
        $this->scanAgainAfter = null;
      }
      $safe = $at;
      if ($this->playback->requiresResourceDecisionAt($at) || in_array($at, $extra, true)) {
        // Let the owning cue/result path commit before sampling its newly known presentation state.
        return max(0, $at - $current);
      }
    }
    return max(0, $seconds);
  }

  /** A long update may enter a new picture before stopping at the next unready one.
   * Painting must keep the picture at the playback clock, even if later feedback has arrived.
   */
  public function canPresentAt(float $now): bool
  {
    if (!$this->initialReady) { return $this->prepareInitialAt($now) === AssetHoldPreparationState::READY; }
    $this->syncMotionMode();
    return $this->selectRequiredResourcesAt($this->playback->elapsedSeconds, $now) === AssetHoldPreparationState::READY;
  }

  /** Observe the pending boundary without promoting it ahead of the command clock. */
  public function canAdvanceAt(float $now): bool
  {
    $this->syncMotionMode();
    if ($this->waitingAt === null) { return $this->canPresentAt($now); }
    return $this->selectRequiredResourcesAt($this->waitingAt, $now, activateWhenReady: false)
      === AssetHoldPreparationState::READY;
  }

  /** Actual resolution can change return roles or begin result effects. No outcome is predicted for preparation. */
  public function refreshReturnsAt(float $now): void
  {
    $this->returns = ($this->collectReturns)();
    $this->refreshScaledField();
    $this->lookaheadAt = $this->scanAgainAfter = null;
    $this->clearFollowing();
    $this->window->clearPending();
    $state = $this->selectRequiredResourcesAt($this->playback->elapsedSeconds, $now);
    $this->waitingAt = $state === AssetHoldPreparationState::READY ? null : $this->playback->elapsedSeconds;
  }

  /** Prepare upcoming pictures independently from the current drawing. */
  public function afterAdvanceAt(float $now): void
  {
    if (!$this->initialReady || $this->waitingAt !== null || $this->playback->isPaused || $this->playback->isCompleted) { return; }
    $this->syncMotionMode();
    if ($this->waitingAt !== null) { return; }
    $current = $this->playback->elapsedSeconds;
    $this->prefetchNextPicture($current, $now);
    if (!$this->window->prefetchOverBudget && $current > 0 && $this->firstScaledFrame !== null
      && ($this->lookaheadAt ?? $current) < $this->playback->getElapsedSecondsAtFrame($this->firstScaledFrame)) {
      // The next picture goes first on the shared worker.
      $this->fieldPrefetch->advance(fn(): array => [...($this->sharedRequests)(), ...$this->window->getCurrentRequests()]);
    }
  }

  private function prefetchNextPicture(float $current, float $now): void
  {
    $this->pollFollowing();
    if ($this->lookaheadAt !== null) {
      $state = $this->window->prefetchResources($this->resourcesAt($this->lookaheadAt), $now, $this->shareAt($this->lookaheadAt));
      // A single large jump can exhaust the current picture in one update. Only
      // classify a late reply if this request was pending across updates.
      if ($this->depth === BattlePictureLookahead::NEXT && $state === AssetHoldPreparationState::WAITING) {
        $this->depth = BattlePictureLookahead::OUTSTANDING;
      }
      return;
    }
    if ($this->scanAgainAfter !== null && $current < $this->scanAgainAfter) { return; }
    $resources = $this->resourcesAt($current);
    $until = max($current, $this->playback->getDurationSeconds());
    foreach ($this->playback->iterateResourceSampleTimes($until) as $at) {
      if ($at <= $this->firstImageSeconds) { continue; }
      $incoming = $this->resourcesAt($at);
      if ($incoming != $resources) {
        if ($this->lookaheadAt !== null) {
          // Stop before the first zoom. Its separate owner already streams the field.
          if ($this->hasReachedScale($at) && !$this->hasReachedScale($this->lookaheadAt)) { return; }
          if ($incoming === []) { return; }
          $this->followingAt = $at;
          $this->following->selectResources('following', static fn(): array => $incoming,
            [...($this->sharedRequests)(), ...$this->window->getCurrentRequests(), ...$this->window->getPendingRequests()]);
          return;
        }
        if ($this->depth === BattlePictureLookahead::OUTSTANDING) { $this->depth = BattlePictureLookahead::NEXT; }
        $this->lookaheadAt = $at;
        $this->window->prefetchResources($incoming, $now, $this->shareAt($at));
        $this->clearFollowing();
        if ($this->depth !== BattlePictureLookahead::NEXT_TWO || $this->window->getPendingRequests() === []) { return; }
        $resources = $incoming;
      }
      if ($this->playback->requiresResourceDecisionAt($at)) { $this->scanAgainAfter = $at; return; }
    }
    $this->scanAgainAfter = $until;
  }

  private function pollFollowing(): void
  {
    if ($this->followingAt === null) { return; }
    $this->following->poll();
    if ($this->following->getRequests() === []) {
      // A refusal must relieve pressure. Do not speculate again for this motion mode.
      $this->depth = BattlePictureLookahead::LIMITED;
      $this->clearFollowing();
    }
  }

  private function clearFollowing(): void
  {
    if ($this->followingAt === null) { return; }
    $this->following->clear();
    $this->followingAt = null;
  }

  private function selectRequiredResourcesAt(float $seconds, float $now, bool $activateWhenReady = true): AssetHoldPreparationState
  {
    $resources = $this->resourcesAt($seconds);
    if ($this->waitingAt === null && $this->lookaheadAt !== null && $seconds >= $this->lookaheadAt
      && $this->window->isPendingOverBudget($resources)) {
      // Give the first required attempt the space that speculation lacked.
      $this->releaseFutureWork($seconds);
    }
    if ($this->followingAt !== null && $this->lookaheadAt !== null && $seconds >= $this->lookaheadAt) {
      $state = $this->window->prefetchResources($resources, $now, $this->shareAt($seconds));
      if ($state !== AssetHoldPreparationState::READY && $state !== AssetHoldPreparationState::WAITING
        && $this->window->getPendingRequests() === []) {
        // Retire later work before retrying a declined immediate picture at demand.
        $this->depth = BattlePictureLookahead::LIMITED;
        $this->clearFollowing();
      }
    }
    try {
      $state = $this->window->selectResources($resources, $now, $this->shareAt($seconds), $activateWhenReady);
      $retry = $state === AssetHoldPreparationState::REFUSED && $this->window->isPendingOverBudget($resources)
        && $this->releaseFutureWork($seconds);
    } catch (AssetHoldLimitException $failure) {
      // Local admission can fail before there is a request for the renderer to refuse.
      if (!$this->releaseFutureWork($seconds)) { throw $failure; }
      $retry = true;
    }
    if ($retry) {
      // Retry once with the displayed picture intact and a fresh list of shared requests.
      $this->window->clearPending();
      $state = $this->window->selectResources($resources, $now, $this->shareAt($seconds), $activateWhenReady);
    }
    if ($this->followingAt !== null && $seconds >= $this->followingAt) { $this->clearFollowing(); }
    if ($this->hasReachedScale($seconds)) { $this->fieldPrefetch->release(); }
    if ($state === AssetHoldPreparationState::READY || $state === AssetHoldPreparationState::WAITING) { return $state; }
    throw new RendererTransportException('Battle command image window at playback ' . $seconds . 's '
      . $this->window->describeSelectionFailure($resources, $state) . '; playback remains held.');
  }

  private function releaseFutureWork(float $seconds): bool
  {
    $laterField = !$this->hasReachedScale($seconds) && $this->fieldPrefetch->yieldToRequiredPicture();
    $laterPicture = $this->followingAt !== null && $this->followingAt > $seconds;
    if (!$laterField && !$laterPicture) { return false; }
    // Retiring a whole zoom changes the working set. Resume one picture
    // ahead and let a new missed deadline justify two. A refusal without
    // that extra field leaves no such headroom for this motion mode.
    if ($this->depth !== BattlePictureLookahead::LIMITED) {
      $this->depth = $laterField ? BattlePictureLookahead::NEXT : BattlePictureLookahead::LIMITED;
    }
    if ($laterPicture) { $this->clearFollowing(); }
    return true;
  }

  private function syncMotionMode(): void
  {
    $mode = ($this->prefersReducedMotion)();
    if ($mode === $this->reducedMotion) { return; }
    $this->reducedMotion = $mode;
    $this->depth = BattlePictureLookahead::NEXT;
    $this->lookaheadAt = $this->scanAgainAfter = null;
    $this->clearFollowing();
    $this->window->clearPending();
    $this->returns = ($this->collectReturns)();
    $this->refreshScaledField();
    $this->findFirstImages();
    if ($this->initialReady) { $this->waitingAt = $this->playback->elapsedSeconds; }
  }

  private function findFirstImages(): void
  {
    $this->firstImages = [];
    $this->firstImageSeconds = 0;
    for ($frame = 0; $frame < $this->playback->session->totalFrames; $frame++) {
      $images = BattleEffectResources::collectCommandFrameResources($this->playback, $this->assetRoot, $frame,
        $this->reducedMotion, $this->arena);
      if ($images !== []) {
        $this->firstImages = $images;
        $this->firstImageSeconds = $this->playback->getElapsedSecondsAtFrame($frame);
        break;
      }
    }
  }

  private function refreshScaledField(): void
  {
    if ($this->collectScaledField === null) { return; }
    $scales = array_filter(BattleFieldMotion::getScaledFrames($this->playback, $this->reducedMotion),
      fn(int $frame): bool => $frame >= $this->playback->session->currentFrame, ARRAY_FILTER_USE_KEY);
    $this->firstScaledFrame = array_key_first($scales);
    $this->lastScaledFrame = array_key_last($scales);
    $this->scaledField = $scales === [] ? [] : ($this->collectScaledField)($scales);
    $this->fieldPrefetch->replaceResources($this->scaledField);
  }

  private function hasReachedScale(float $seconds): bool
  {
    return $this->firstScaledFrame !== null && $seconds >= $this->playback->getElapsedSecondsAtFrame($this->firstScaledFrame);
  }

  private function shareAt(float $seconds): array
  {
    $shared = ($this->sharedRequests)();
    if ($this->followingAt !== null && $seconds >= $this->followingAt) {
      $this->pollFollowing();
      array_push($shared, ...$this->following->getRequests());
    }
    return $this->hasReachedScale($seconds) ? [...$shared, ...$this->fieldPrefetch->getRequests()] : $shared;
  }

  private function resourcesAt(float $seconds): array
  {
    $sampleAt = $seconds < $this->firstImageSeconds ? $this->firstImageSeconds : $seconds;
    $scaledField = $this->hasReachedScale($seconds)
      && $seconds < $this->playback->getElapsedSecondsAtFrame($this->lastScaledFrame + 1) ? $this->scaledField : [];
    return array_replace($this->returns, $scaledField,
      BattleEffectResources::collectCommandResourcesAt($this->playback, $this->assetRoot, $sampleAt, $this->reducedMotion, $this->arena));
  }

  public function release(): void { $this->clearFollowing(); $this->window->release(); $this->fieldPrefetch->release(); }
  public function getCurrentRequests(): array { return $this->window->getCurrentRequests(); }
  public function getPendingRequests(): array { return $this->window->getPendingRequests(); }
}
