<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Closure;
use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Battle\BattleAction;
use Ichiloto\Engine\Battle\Actions\ExecutionEligibility;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext;
use Ichiloto\Engine\Battle\Resolution\CombatResolver;
use Ichiloto\Engine\Battle\Resolution\CombatActionResult;
use Ichiloto\Engine\Battle\Resolution\CombatTargetResult;
use Ichiloto\Engine\Battle\Resolution\CombatHitResult;
use Ichiloto\Engine\Battle\Resolution\CombatResourceChange;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\UI\Accessibility;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use Ichiloto\Engine\Util\Debug;
use Ichiloto\Engine\Core\Clocks\RuntimeClock;
use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldPreparation, AssetHoldPreparationState};
use Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;

/** Owns one action's presentation lifetime, not its combat rules or the battle clock. */
final class BattleCommandRunner
{
  /** Optional return-only retention keeps its finite policy; required image sources wait for readiness. */
  public const float RESOURCE_PREPARATION_TIMEOUT_SECONDS = \Ichiloto\Engine\Battle\UI\BattleScreen::RESOURCE_PREPARATION_TIMEOUT_SECONDS;
  public private(set) BattleCommandPlayback $playback;
  private Closure $formatResult;
  private Closure $presentCue;
  private array $previousVitals = [];
  private ?CombatActionResult $commandResult = null;
  public ?CombatActionResult $result { get => $this->commandResult; }
  private bool $reportedFailure = false;
  private bool $hidControls = false;
  private bool $begun = false;
  private bool $disposed = false;
  private ?string $executionRefusal = null;
  private bool $resultsPresented = false;
  private bool $resultsPending = false;
  /** @var list<array{target: CharacterInterface, frame: int, clear: bool, result?: CombatTargetResult, hit?: CombatHitResult}> */
  private array $scheduledResults = [];
  private bool $announcementVisible = false;
  private ?AssetHoldPreparation $resourcePreparation = null;
  private ?BattleCommandResourceStream $resourceStream = null;
  private bool $playbackStarted = false;
  private float $deferredStageSeconds = 0;
  /** @var list<int> */
  private array $arenaReturns = [];
  /** @var array<int, int> */
  private array $stageExposures = [];
  private ?bool $reducedExposures = null;
  private bool $resourceRefreshPending = false;

  /** @param list<CharacterInterface> $targets */
  public function __construct(
    private readonly TurnStateExecutionContext $context,
    CharacterInterface $actor,
    array $targets,
    private readonly ?BattleAction $action,
    private readonly string $announcement,
    BattleTurnTimings $timings,
    ?CompiledEffectTimeline $source,
    ?CompiledEffectTimeline $target,
    callable $resolve,
    callable $formatResult,
    callable $presentCue,
    ?CompiledEffectTimeline $terminalTarget = null,
    bool $resultsOnly = false,
    float $targetScale = \Ichiloto\Engine\Animations\EffectScale::DEFAULT,
    \Ichiloto\Engine\Animations\SourceEffectAnchor $sourceEffectAnchor = \Ichiloto\Engine\Animations\SourceEffectAnchor::SOURCE,
    \Ichiloto\Engine\Animations\ActionMovement $movement = \Ichiloto\Engine\Animations\ActionMovement::STEP,
    ?int $animationId = null,
    ?\Ichiloto\Engine\Animations\FlashStepTiming $flashStep = null,
    ?float $targetImpactSeconds = null,
  ) {
    $this->formatResult = Closure::fromCallable($formatResult);
    $this->presentCue = Closure::fromCallable($presentCue);
    foreach ([$actor, ...$targets] as $battler) {
      $this->previousVitals[spl_object_id($battler)] = [$battler->stats->currentHp, $battler->stats->currentMp];
    }
    $pose = $resultsOnly ? BattlePoseRole::getRestingRole($actor) : BattlePoseRole::getForAction($action);
    $travel = null;
    $travelFailure = null;
    if (!$resultsOnly && !Accessibility::prefersReducedMotion() && $this->context->ui->usesGraphicalField()
      && $movement->usesTargetRoute() && $action !== null) {
      try { $travel = $this->context->ui->planActionTravel($actor, $targets, $action, $animationId, $movement); }
      catch (\InvalidArgumentException|\RuntimeException $error) {
        $travelFailure = $error;
        $travel = new BattleTravelPlan([], 0, 0, 1, 600, 900, BattleTravelFailure::PRESENTATION_UNAVAILABLE);
      }
      if ($travel !== null && !$travel->isPossible) {
        $travelFailure ??= new \RuntimeException('Battle target travel could not reach contact: ' . $travel->failure->value);
      }
    }
    $actionPoseOverride = $resultsOnly || $animationId === null || !$this->context->ui->usesGraphicalField()
      ? null : $this->context->ui->getActionPose($actor, $pose, $animationId);
    $targetClockFlashStep = $flashStep?->useTargetTimelineClock ? $flashStep : null;
    $flashStep = $travel?->isPossible ? $flashStep : null;
    if ($flashStep !== null && !$flashStep->supportsPose($actionPoseOverride)) {
      $travelFailure = new \RuntimeException('Flash step requires action transit cells and a planted first frame.');
      $flashStep = $travel = null;
    }
    $moveRole = BattlePoseRole::getForMovement($movement, $travel);
    $returnRole = BattlePoseRole::getForMovement($movement, $travel, returning: true);
    $movePose = $moveRole === null ? null : $this->context->ui->getActionPose($actor, $moveRole);
    $returnPose = $returnRole === null ? null : $this->context->ui->getActionPose($actor, $returnRole);
    $movementPoses = !$resultsOnly && !Accessibility::prefersReducedMotion() && ($movePose !== null || $returnPose !== null);
    $this->playback = new BattleCommandPlayback(new BattleCommandTimeline($timings, $source, $target, $terminalTarget, $resultsOnly,
      showAnnouncement: $announcement !== '', targetScale: $targetScale, sourceEffectAnchor: $sourceEffectAnchor,
      actionPose: $resultsOnly ? null : $this->context->ui->getActionPose($actor, $pose),
      movementPoses: $movementPoses, travel: $travel,
      movePose: $movementPoses ? $movePose : null, returnPose: $movementPoses ? $returnPose : null,
      projectedRange: isset($target->defaults['rangeTiming']) ? $this->context->ui->measureActionRange($actor, $targets) : null,
      actionPoseOverride: $actionPoseOverride, flashStep: $flashStep, targetCount: count($targets),
      targetImpactSeconds: $targetImpactSeconds, movement: $movement, targetClockFlashStep: $targetClockFlashStep),
      $actor, $targets, $pose,
      function () use ($resolve): void {
        if (($refusal = $this->getExecutionRefusal()) !== null) {
          $this->executionRefusal = $refusal;
          $this->playback->cancel();
          return;
        }
        // Reusable actions retain history; only a result produced by this resolution belongs to this command.
        $previousResult = $this->action?->lastResult;
        $resolve();
        $result = $this->action?->lastResult;
        $this->commandResult = $result !== $previousResult ? $result : null;
        $this->resourceRefreshPending = $this->resourcePreparation !== null;
      }, $this->handleCue(...), EnemyDefeatStyle::createFromConfig(ProjectConfig::findForGame($context->game)));
    if ($travelFailure !== null) { $this->playback->recordPresentationFailure($travelFailure); }
  }

  public function begin(): void
  {
    if ($this->begun || $this->disposed) { return; }
    $this->begun = true;
    if (($refusal = $this->getExecutionRefusal()) !== null) {
      $this->beginRefusal($refusal);
      return;
    }
    try {
      $this->resourceStream = $this->context->ui->createCommandResourceStream($this->playback, RuntimeClock::getSeconds());
      if ($this->resourceStream !== null) {
        $this->context->ui->setCommandResourceStream($this->resourceStream);
        $this->arenaReturns = $this->playback->plan->getCinematicReturnFrames();
      }
      $this->resourcePreparation = $this->resourceStream?->initialPreparation
        ?? $this->context->ui->prepareCommandResources($this->playback,
          RuntimeClock::getSeconds(), self::RESOURCE_PREPARATION_TIMEOUT_SECONDS);
    } catch (\InvalidArgumentException|\RuntimeException $failure) {
      if ($this->context->ui->usesGraphicalField() && ($this->playback->plan->requiresImagePreparation()
        || ($this->context->game->getRendererRuntime()?->supports(RendererSessionConfig::ASSET_HOLDS) ?? false))) {
        throw new \Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException(
          'Battle effect resource preparation failed: ' . $failure->getMessage(), previous: $failure);
      }
      $this->playback->recordPresentationFailure($failure);
    }
    $this->beginPreparedPlayback();
  }

  /** Entry cues and the command clock start together, after the owning resource decision. */
  private function beginPreparedPlayback(): bool
  {
    if ($this->playbackStarted) { return true; }
    $state = $this->resourceStream?->prepareInitialAt(RuntimeClock::getSeconds())
      ?? $this->resourcePreparation?->pollAt(RuntimeClock::getSeconds());
    if ($state === AssetHoldPreparationState::WAITING) { return false; }
    if ($state !== null && $state !== AssetHoldPreparationState::READY) {
      if ($this->resourcePreparation->deadline === null) {
        throw new \Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException(
          'Battle effect resource preparation ' . $state->value . '; command has not started.');
      }
      $this->playback->recordPresentationFailure(new \RuntimeException(
        'Battle return-resource preparation ' . $state->value . '; continuing with foreground preparation.'));
    }
    $this->playbackStarted = true;
    if ($this->announcement === '') { $this->context->ui->hideMessage(); }
    $this->context->ui->bindCommandPosePoints($this->playback);
    $this->context->ui->fieldWindow->setCommandPlayback($this->playback);
    if ($this->action !== null) {
      LatencyTrace::record('battle.command.playback_started',
        ['battle' => $this->context->ui->getBattleConfig()?->entryExecutionId,
          'actor' => $this->playback->actor->name, 'action' => $this->action->name]);
    }
    $this->playback->begin();
    $this->resourceStream?->afterAdvanceAt(RuntimeClock::getSeconds());
    return true;
  }

  public function update(float $seconds): void
  {
    if (!is_finite($seconds)) { throw new \InvalidArgumentException('Battle elapsed time must be finite.'); }
    if ($this->disposed) { return; }
    // The current picture, its lookahead and any result layers must agree on
    // sheet dimensions throughout this update, including split cue advances.
    PngAssetPreflight::runWithSnapshot(fn() => $this->advancePlayback($seconds));
  }

  private function advancePlayback(float $seconds): void
  {
    if ($this->resourcePreparation !== null && !$this->playbackStarted) {
      if (($refusal = $this->getExecutionRefusal()) !== null) {
        $this->beginRefusal($refusal);
        return;
      }
      if (!$this->beginPreparedPlayback()) { return; }
      // This update includes time spent waiting. It cannot be charged to the command's first frame.
      $seconds = 0;
    }
    $previousFrame = $this->playback->session->currentFrame;
    $active = max(0, $seconds);
    if ($active > 0 && !$this->playback->isPaused) {
      $active += $this->deferredStageSeconds;
      $this->deferredStageSeconds = 0;
    }
    $active = $this->playback->consumeArenaReturnTime($active);
    $remaining = $this->limitStageAdvance($active);
    $defer = $active - $remaining;
    do {
      $advance = $this->resourceStream?->approveElapsedSeconds($remaining, RuntimeClock::getSeconds(),
        array_map(fn(array $result): float => $this->playback->getElapsedSecondsAtFrame($result['frame']), $this->scheduledResults)) ?? $remaining;
      $this->playback->update($advance);
      $this->showScheduledResults($this->playback->session->currentFrame);
      $formationReady = $this->context->ui->pollFormationArtwork();
      if ($this->resourceRefreshPending && $this->resourcePreparation !== null) {
        // Actual results have committed. Newly known artwork is qualified before any further clock traversal.
        $this->resourceRefreshPending = false;
        if ($this->resourceStream !== null) { $this->resourceStream->refreshReturnsAt(RuntimeClock::getSeconds()); }
        else {
          try { $this->context->ui->refreshCommandResources($this->resourcePreparation->scope, $this->playback); }
          catch (\InvalidArgumentException|\RuntimeException $failure) { $this->playback->recordPresentationFailure($failure); }
        }
      }
      if (!$formationReady) { break; }
      $this->resourceStream?->afterAdvanceAt(RuntimeClock::getSeconds());
      $remaining = max(0, $remaining - $advance);
      if ($this->resourceStream === null || $advance <= 0 || $this->resourceStream->didResumeWait
        || $this->playback->isCompleted || !$this->resourceStream->canAdvanceAt(RuntimeClock::getSeconds())) { break; }
      // Carry only active time split at a visible boundary. A readiness wait
      // breaks above and discards any remainder, including the deferred part.
      if ($remaining <= 0 && $defer > 0) { $this->deferredStageSeconds = $defer; }
    } while ($remaining > 0);
    foreach ($this->arenaReturns as $frame) {
      if ($previousFrame < $frame && $this->playback->session->currentFrame >= $frame) {
        $this->playback->beginArenaReturn();
        break;
      }
    }
    if ($this->executionRefusal !== null && $this->playback->isCancelled) {
      $this->beginRefusal($this->executionRefusal);
    }
    if (!$this->reportedFailure && $this->playback->presentationFailure !== null) {
      Debug::warn('Battle command presentation failed: ' . $this->playback->presentationFailure->getMessage());
      $this->reportedFailure = true;
    }
  }

  /** Give the returned field a full first exposure. Other transition drawings only need a guard against skipping. */
  private function limitStageAdvance(float $seconds): float
  {
    if ($seconds <= 0 || $this->resourceStream === null) { return $seconds; }
    $reduced = Accessibility::prefersReducedMotion();
    if ($this->reducedExposures !== $reduced) {
      // Playback moves forward. Consume each boundary once, even on long films.
      $this->stageExposures = array_reverse($this->playback->plan->getCinematicTransitionExposures($reduced), true);
      $this->reducedExposures = $reduced;
    }
    $now = $this->playback->elapsedSeconds;
    while (($start = array_key_last($this->stageExposures)) !== null) {
      if ($start <= $this->playback->session->currentFrame) {
        array_pop($this->stageExposures);
        continue;
      }
      $end = $this->stageExposures[$start];
      if (in_array($start, $this->arenaReturns, true)) {
        return min($seconds, max(0.0, $this->playback->getElapsedSecondsAtFrame($start) - $now));
      }
      if ($now + $seconds < $this->playback->getElapsedSecondsAtFrame($end)) { break; }
      return max(0.0, $this->playback->getElapsedSecondsAtFrame($end - 1) - $now);
    }
    return $seconds;
  }

  public function dispose(): void
  {
    $this->disposed = true;
    $this->stageExposures = [];
    $this->deferredStageSeconds = 0;
    if ($this->resourceStream !== null) {
      $this->resourceStream->release();
      $this->context->ui->releaseCommandResourceStream($this->resourceStream);
      $this->resourceStream = null;
    }
    $this->resourcePreparation?->release();
    $this->resourcePreparation = null;
    $this->playbackStarted = false;
    $this->resourceRefreshPending = false;
    $this->scheduledResults = [];
    $this->announcementVisible = false;
    $this->playback->cancel(preserveCompletedSoundTails: true);
    $field = $this->context->ui->fieldWindow;
    if ($field->getCommandPlayback() === $this->playback) {
      foreach ([fn() => $field->setCommandPlayback(null), $field->clearBattleFlash(...), $field->clearSummonShake(...),
        $field->clearMagicCastEffects(...), $field->clearStatChangePopups(...),
        $field->clearTargetIndicators(...), $this->context->ui->hideMessage(...)] as $cleanup) {
        try { $cleanup(); }
        catch (\Throwable $error) { Debug::warn('Battle command cleanup failed: ' . $error->getMessage()); }
      }
      if ($this->hidControls) {
        $this->hidControls = false;
        try { $this->context->ui->showControls(); }
        catch (\Throwable $error) { Debug::warn('Battle command control cleanup failed: ' . $error->getMessage()); }
      }
    }
  }

  private function getExecutionRefusal(): ?string
  {
    return $this->action instanceof ExecutionEligibility
      ? $this->action->getExecutionRefusal($this->playback->actor) : null;
  }

  private function beginRefusal(string $refusal): void
  {
    $this->dispose();
    $this->disposed = false;
    $this->executionRefusal = $refusal;
    $this->resultsPresented = $this->resultsPending = false;
    $timings = new BattleTurnTimings(0, 0, 0, 0, 0, $this->context->ui->getPacing()->getMessageDurationSeconds(), 0);
    $this->playback = new BattleCommandPlayback(new BattleCommandTimeline($timings, resultsOnly: true),
      $this->playback->actor, $this->playback->targets, BattlePoseRole::getRestingRole($this->playback->actor),
      static function (): void {}, $this->handleCue(...));
    $this->context->ui->fieldWindow->setCommandPlayback($this->playback);
    $this->playback->begin();
    $this->playbackStarted = true;
  }

  private function handleCue(array $cue): void
  {
    if ($this->playback->isCancelled) { return; }
    $this->showScheduledResults($cue['frame']);
    if ($cue['type'] === 'enemyDefeated') {
      if ($this->playback->defeatStyle->audio) {
        $this->context->game->audioManager->playSystemSound(\Ichiloto\Engine\Audio\Enumerations\SystemSound::ENEMY_COLLAPSE);
      }
      return;
    }
    if ($cue['type'] === 'commandResolved') {
      $scheduled = $this->playback->getResultPresentationFrames() !== [];
      if ($this->executionRefusal !== null) { $this->context->ui->alert($this->executionRefusal); }
      elseif ($this->context->ui->usesGraphicalField() && $this->playback->plan->cinematicStage !== null
        && !$this->playback->plan->usesArenaImpact && !$scheduled
        && $this->playback->plan->hitFeedbackFrames === []) {
        foreach ($this->playback->targets as $target) {
          $this->playback->deferResultUntilReaction($target, $this->previousVitals[spl_object_id($target)][0]);
        }
        $this->resultsPending = true;
      } else {
        $authoredImpact = $this->playback->plan->usesArenaImpact || $scheduled
          || $this->playback->plan->hitFeedbackFrames !== [];
        $this->showResults($authoredImpact ? $cue['frame'] : null);
      }
      return;
    }
    if ($cue['type'] === 'commandArenaRestored') {
      if ($this->hidControls) { $this->context->ui->showControls(); $this->hidControls = false; }
      return;
    }
    if ($cue['type'] === 'commandAnnouncementEnd') {
      if ($this->announcementVisible) { $this->context->ui->hideMessage(); }
      $this->announcementVisible = false;
      return;
    }
    if ($cue['type'] !== 'commandPhase') {
      // An authored message replaces the callout and owns its own lifetime.
      if (strtolower($cue['type']) === 'showmessage'
        && trim(strval($cue['payload']['text'] ?? $cue['payload']['message'] ?? '')) !== '') {
        $this->announcementVisible = false;
      }
      $data = $cue['payload'] ?? [];
      $type = strtolower($cue['type']);
      if (in_array($type, ['playsound', 'sound'], true)) {
        $path = trim(strval($data['soundEffect'] ?? $data['sound'] ?? $data['assetId'] ?? ''));
        if ($path !== '' && ($sound = $this->context->game->audioManager->startSoundEffect($path)) !== null) {
          $this->playback->retainAuthoredSound($sound);
        }
        return;
      }
      if ($this->playback->getFallbackHitFrames() !== [] && $cue['frame'] >= $this->playback->plan->impactFrame
        && in_array($type, ['flash', 'shake'], true)
        && ($data['anchor'] ?? null) === 'target' && ($data['scope'] ?? null) === 'target') {
        return; // The individually timed target segments own these graphical effects.
      }
      ($this->presentCue)($cue);
      return;
    }
    switch ($cue['payload']['phase']) {
      case 'source':
        if ($this->playback->plan->summon === null && !$this->playback->plan->hasCinematicStages()) {
          $this->context->ui->hideMessage();
        }
        if ($this->playback->plan->hasCinematicStage('source') && $this->context->ui->usesGraphicalField()) {
          $this->hidControls = true;
          $this->context->ui->hideControls();
        }
        break;
      case 'target':
        if (!$this->playback->plan->hasCinematicStage('target')) {
          if ($this->hidControls && $this->playback->plan->hasCinematicStage('source')) {
            $this->context->ui->showControls();
            $this->hidControls = false;
          }
          break;
        }
      case 'summon-in':
        if ($this->context->ui->usesGraphicalField() && !$this->hidControls) {
          $this->hidControls = true;
          $this->context->ui->hideControls();
        }
        break;
      case 'announce':
        $this->announcementVisible = true;
        $this->context->ui->showMessage($this->announcement);
        break;
      case 'reaction':
        if ($this->resultsPending) { $this->showResults($cue['frame']); }
        break;
      case 'return':
        if ($this->hidControls) { $this->context->ui->showControls(); $this->hidControls = false; }
        $this->context->ui->fieldWindow->clearStatChangePopups();
        $this->context->ui->fieldWindow->clearMagicCastEffects();
        break;
      case 'finish':
        $this->context->ui->hideMessage();
        break;
    }
    ($this->presentCue)($cue);
  }

  private function showResults(?int $startFrame = null): void
  {
    if ($this->resultsPresented) { return; }
    $this->resultsPresented = true;
    $this->resultsPending = false;
    $this->context->ui->characterStatusWindow->setCharacters($this->context->partyRoster->battlers);
    $targets = $this->playback->targets;
    $actor = $this->playback->actor;
    $actorId = CombatResolver::identity($actor);
    $actorResult = array_find($this->commandResult?->targets ?? [],
      static fn(CombatTargetResult $result): bool => $result->targetId === $actorId);
    if (!in_array($actor, $targets, true) && ($actorResult?->resourceChange?->hasChanges
      || $actor->stats->currentHp !== $this->previousVitals[spl_object_id($actor)][0])) {
      $targets[] = $actor;
    }
    if ($this->context->ui->usesGraphicalField() && $this->playback->plan->hitFeedbackFrames !== []
      && $this->commandResult !== null && $this->scheduleRecordedHitResults($targets, $startFrame)) { return; }
    $frames = $this->playback->getResultPresentationFrames();
    if ($frames !== []) {
      $frame = $startFrame ?? $this->playback->session->currentFrame;
      $this->scheduledResults = array_map(static fn(CharacterInterface $target): array =>
        ['target' => $target, 'frame' => $frames[spl_object_id($target)] ?? $frame, 'clear' => false], $targets);
      usort($this->scheduledResults, static fn(array $a, array $b): int => $a['frame'] <=> $b['frame']);
      $this->scheduledResults[0]['clear'] = true;
      $this->showScheduledResults($frame);
      return;
    }
    foreach ($targets as $index => $target) {
      $this->showResult($target, $index === 0, $startFrame);
    }
  }

  /** Project the one resolved result onto authored beats; gameplay values remain final and untouched. */
  private function scheduleRecordedHitResults(array $targets, ?int $startFrame): bool
  {
    $frames = $this->playback->plan->hitFeedbackFrames;
    $byId = [];
    foreach ($this->commandResult->targets as $result) { $byId[$result->targetId] = $result; }
    foreach ($targets as $target) {
      $result = $byId[CombatResolver::identity($target)] ?? null;
      if (count($result?->hits ?? []) > count($frames)) {
        $this->playback->recordPresentationFailure(new \InvalidArgumentException(
          'Hit feedback has fewer beats than recorded hits; retaining the complete aggregate result.'));
        return false;
      }
    }
    $scheduled = [];
    $fallback = $this->playback->getFallbackHitFrames();
    foreach ($targets as $target) {
      $result = $byId[CombatResolver::identity($target)] ?? null;
      $delay = ($fallback[spl_object_id($target)] ?? $this->playback->plan->impactFrame) - $this->playback->plan->impactFrame;
      if (($result?->hits ?? []) === []) {
        $scheduled[] = ['target' => $target, 'frame' => $frames[0] + $delay, 'clear' => false];
        continue;
      }
      $hitFrames = array_map(static fn(int $frame): int => $frame + $delay, array_slice($frames, 0, count($result->hits)));
      $this->playback->bindRecordedHits($target, new BattleRecordedHitTimeline($hitFrames, $result->hits));
      foreach ($result->hits as $index => $hit) {
        $fragment = new CombatTargetResult($result->targetId, [$hit],
          $index === 0 ? $result->secondaryOutcomes : [],
          $index === 0 ? $result->resourceChange : new CombatResourceChange(),
          $index === 0 ? $result->interceptingStateId : null);
        $scheduled[] = ['target' => $target, 'frame' => $hitFrames[$index], 'clear' => false,
          'result' => $fragment, 'hit' => $hit];
      }
    }
    usort($scheduled, static fn(array $a, array $b): int => $a['frame'] <=> $b['frame']);
    if ($scheduled !== []) { $scheduled[0]['clear'] = true; }
    $this->scheduledResults = $scheduled;
    $this->showScheduledResults($startFrame ?? $this->playback->session->currentFrame);
    return true;
  }

  private function showScheduledResults(int $frame): void
  {
    if ($this->playback->isCancelled) { return; }
    while ($this->scheduledResults !== [] && $this->scheduledResults[0]['frame'] <= $frame) {
      $result = array_shift($this->scheduledResults);
      $this->showResult($result['target'], $result['clear'], $result['frame'], $result['result'] ?? null, $result['hit'] ?? null);
    }
  }

  private function showResult(CharacterInterface $target, bool $clear, ?int $startFrame,
    ?CombatTargetResult $recordedResult = null, ?CombatHitResult $recordedHit = null): void
  {
    $duration = max(0, ($this->playback->plan->phases['return']['start'] - $this->playback->session->currentFrame)
      / BattleCommandTimeline::FPS);
    [$hp, $mp] = $this->previousVitals[spl_object_id($target)];
    $hp = $recordedHit?->preEffectHp ?? $hp;
    $identity = CombatResolver::identity($target);
    $result = $recordedResult ?? array_find($this->commandResult?->targets ?? [],
      static fn(CombatTargetResult $result): bool => $result->targetId === $identity);
    $lost = $result?->actualHpLost() ?? max(0, $hp - $target->stats->currentHp);
    $restored = $result?->actualHpRestored() ?? max(0, $target->stats->currentHp - $hp);
    $role = match (true) {
      ($recordedHit === null ? $target->isKnockedOut : $recordedHit->postEffectHp <= 0) => BattlePoseRole::KNOCKOUT,
      $lost > 0 => BattlePoseRole::DAMAGE,
      $restored > 0 => BattlePoseRole::HEAL,
      ($result?->resourceChange?->mpLost ?? max(0, $mp - $target->stats->currentMp)) > 0 => BattlePoseRole::DAMAGE,
      ($result?->resourceChange?->mpRestored ?? max(0, $target->stats->currentMp - $mp)) > 0 => BattlePoseRole::HEAL,
      default => BattlePoseRole::getRestingRole($target),
    };
    $this->playback->setReaction($target, $role, $startFrame);
    $this->resourceRefreshPending = $this->resourcePreparation !== null;
    if ($result?->interceptingStateId !== null) {
      $effects = $this->context->ui->fieldWindow->getConditionEffects();
      $frame = $startFrame ?? $this->playback->session->currentFrame;
      $presentation = $this->context->ui->usesGraphicalField()
        ? EffectPresentation::GRAPHICAL : EffectPresentation::TERMINAL;
      $effect = $effects?->getInterceptionTimeline($result->interceptingStateId, $presentation);
      if ($effect !== null && $effect->playbackSegments !== []) {
        $this->playback->startResultEffect($target, $frame, $effect, $presentation);
      }
    }
    if ($target instanceof \Ichiloto\Engine\Entities\Enemies\Enemy && $hp > 0
      && ($recordedHit === null ? $target->isKnockedOut : $recordedHit->postEffectHp <= 0)) {
      $this->playback->beginEnemyDefeat($target);
    }
    try {
      if (!$this->action instanceof \Ichiloto\Engine\Battle\Actions\GuardAction) {
        $this->context->ui->fieldWindow->showStatChangePopup($target,
          ($this->formatResult)($target, $hp, $mp, $result, $recordedHit), clearExisting: $clear, durationSeconds: $duration);
      }
      ($this->presentCue)(['type' => 'commandResult', 'frame' => $startFrame ?? $this->playback->session->currentFrame,
        'payload' => ['target' => $target, 'previousHp' => $hp, 'result' => $result, 'hit' => $recordedHit]]);
    } catch (\Throwable $error) { $this->playback->recordPresentationFailure($error); }
  }
}
