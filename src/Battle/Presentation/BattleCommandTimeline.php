<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Animations\EffectScale;
use Ichiloto\Engine\Animations\Animation;
use Ichiloto\Engine\Animations\SourceEffectAnchor;
use Ichiloto\Engine\Animations\Timelines\BattleEffectRangeTiming;
use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\EffectMotionScope;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectSegmentIndex;
use Ichiloto\Engine\Animations\Timelines\EffectTrackType;
use Ichiloto\Engine\Animations\Timelines\EffectAnchorLifetime;
use Ichiloto\Engine\Animations\Timelines\EffectFlightRoute;
use Ichiloto\Engine\Animations\Timelines\EffectImpactTimingMode;
use Ichiloto\Engine\Animations\Timelines\EffectPlaybackTiming;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use InvalidArgumentException;
use Ichiloto\Engine\Cutscenes\Summons\SummonCompiledCutscene;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicStage;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicStageFrame;

/** One cue lane owns command stages; authored effects keep their original cadence. */
final readonly class BattleCommandTimeline
{
  public const int FPS = 120;
  /** Command-clock frame for the action pose's authored synchronization entry. */
  public ?int $actionPoseAnchorFrame;
  /** Target-clock poses begin with the effect instead of during the announcement. */
  public ?int $actionPoseStartFrame;
  /** Exclusive completion boundary for the selected impact-anchored action pose. */
  public ?int $actionPoseEndFrame;
  public CompiledEffectTimeline $timeline;
  /** Announcement is a visibility interval that overlaps summon source/cutscene phases. */
  public array $phases;
  /** @var array<string, array{start: int, length: int}> Actor windows on a staged target's clock. */
  public array $targetClockFlashWindows;
  /** @var array<string, int> Reduced-motion inspection frames on the command lane. */
  public array $restFrames;
  /** @var array<string, list<array>> Original rest art, even when pacing skips that frame. */
  public array $restSegments;
  public ?SummonCompiledCutscene $summon;
  /** Legacy target-stage access; source stages use the same lane-owned inspection methods below. */
  public ?CinematicStage $cinematicStage;
  public bool $usesArenaImpact;
  /** Frame interval for hit presentation when the selected straight flight exits horizontally. */
  public int $fallbackHitSpacing;
  public int $impactFrame;
  public ?string $fallbackHitTrack;
  public ?BattleTargetContactSequence $targetContactSequence;
  public ?TerminalBattleContacts $terminalContacts;
  /** @var list<int> Authored per-hit feedback on the command clock. */
  public array $hitFeedbackFrames;
  /** @var array<string, CinematicStage> Each effect lane owns its own stage and authored clock. */
  private array $cinematicStages;
  /** @var array<string, EffectSegmentIndex> Unshifted authored segments for each stage. */
  private array $cinematicSegments;
  /** @var array<string, list<array{frame: int, duration: int, sourceFrame: ?int}>> */
  private array $reducedSamples;
  /** The same lane-owned drawing commands with their original authored intervals. */
  private array $reducedSegments;
  public ?CompiledEffectTimeline $terminalTarget;
  public array $terminalSegments;
  public ?EffectPlaybackTiming $terminalTiming;
  private ?EffectPlaybackTiming $sourceTiming;
  private ?EffectPlaybackTiming $targetTiming;
  private ?BattleEffectRangeTiming $rangeTiming;
  /** @var array{track: string, release: int, arrival: int, speed: float}|null */
  public ?array $flightTiming;

  public function requiresImagePreparation(): bool
  {
    return $this->actionPoseOverride !== null || $this->timeline->getImageSources() !== []
      || array_any($this->cinematicStages, static fn(CinematicStage $stage): bool => isset($stage->data['arenaBackdrops']));
  }

  public function requiresGraphicalAnchorCapture(): bool
  {
    return array_any($this->timeline->cueSchedule, static fn(array $cue): bool =>
      $cue['type'] === 'commandCapturePosePoint' || in_array($cue['type'], ['commandCaptureTargetGroup', 'commandCaptureTargetContacts', 'commandCaptureTargetSnapshot'], true));
  }

  /**
   * @param float $targetScale The action binding's size for the target effect's images
   *   ({@see \Ichiloto\Engine\Animations\EffectScale}); the source effect and terminal glyphs keep their authored size.
   */
  public function __construct(BattleTurnTimings $timings, ?CompiledEffectTimeline $source = null,
    ?CompiledEffectTimeline $target = null, ?CompiledEffectTimeline $terminalTarget = null,
    public bool $resultsOnly = false, bool $showAnnouncement = true, float $targetScale = EffectScale::DEFAULT,
    public SourceEffectAnchor $sourceEffectAnchor = SourceEffectAnchor::SOURCE, ?BattlerPose $actionPose = null,
    public bool $movementPoses = false, public ?BattleTravelPlan $travel = null,
    ?BattlerPose $movePose = null, ?BattlerPose $returnPose = null, ?float $projectedRange = null,
    public ?BattlerPose $actionPoseOverride = null,
    public ?\Ichiloto\Engine\Animations\FlashStepTiming $flashStep = null, int $targetCount = 1,
    ?float $targetImpactSeconds = null,
    public ActionMovement $movement = ActionMovement::STEP,
    ?\Ichiloto\Engine\Animations\FlashStepTiming $targetClockFlashStep = null)
  {
    $targetScale = EffectScale::readValue($targetScale, 'Battle target effect scale');
    $targetImpactSeconds = Animation::readTargetImpactSeconds($targetImpactSeconds);
    $targetClockFlashStep ??= $flashStep?->useTargetTimelineClock ? $flashStep : null;
    if ($targetClockFlashStep !== null && (!$targetClockFlashStep->useTargetTimelineClock
      || $target === null || $resultsOnly || ($source !== null && $sourceEffectAnchor !== SourceEffectAnchor::TARGET))) {
      throw new InvalidArgumentException('A target-clock flash step requires a target effect and shared source and target timing.');
    }
    if ($targetImpactSeconds !== null) {
      if ($resultsOnly) { throw new InvalidArgumentException('A result-only command cannot have a target impact delay.'); }
      self::assertSharedTargetImpactOwner($target);
      self::assertSharedTargetImpactOwner($terminalTarget);
    }
    if (array_any($source?->playbackSegments ?? [], static fn(array $segment): bool => $segment['layer'] === 'field-color')) {
      throw new InvalidArgumentException('Field colour is owned by the target effect timeline.');
    }
    if ($actionPoseOverride !== null && $actionPoseOverride->impactFrame === null) {
      throw new InvalidArgumentException('A bound action pose requires an impact entry.');
    }
    if ($flashStep !== null && ($resultsOnly || !$travel?->isPossible || !$flashStep->supportsPose($actionPoseOverride)
      || ($source !== null && $sourceEffectAnchor !== SourceEffectAnchor::TARGET))) {
      throw new InvalidArgumentException('Flash step requires a resolved route, action transit cells and a planted first frame.');
    }
    $actionPose = $actionPoseOverride ?? $actionPose;
    $this->fallbackHitTrack = $fallbackHitTrack = !$resultsOnly && isset($target->defaults['fallbackHitTrack'])
      ? 'target-' . $target->defaults['fallbackHitTrack'] : null;
    $targetContacts = null;
    if (isset($source->defaults['hitFeedbackFrames'])) {
      throw new InvalidArgumentException('Recorded hit feedback belongs to the target effect lane.');
    }
    if (isset($source->defaults['targetCaptureFrame']) || isset($source->defaults['terminalLaneCaptureFrame'])) {
      throw new InvalidArgumentException('Target capture belongs to the target effect lane.');
    }
    if (isset($source->defaults['targetContactSequence']) || isset($source->defaults[TerminalBattleContacts::FIELD])) {
      throw new InvalidArgumentException('Target contact sequencing belongs to the target effect lane.');
    }
    $this->usesArenaImpact = !$resultsOnly && ($target?->defaults['effectTiming']['mode'] ?? null) === EffectImpactTimingMode::ARENA->value;
    if (($source?->defaults['effectTiming']['mode'] ?? null) === EffectImpactTimingMode::ARENA->value) {
      throw new InvalidArgumentException('Arena impact belongs to the target effect lane.');
    }
    $targetPoseClock = ($target?->defaults['poseClock'] ?? null)
      === \Ichiloto\Engine\Animations\Timelines\EffectPoseClock::TARGET->value;
    if (isset($source->defaults['poseClock'])) {
      throw new InvalidArgumentException('A target pose clock belongs to the target effect lane.');
    }
    if (isset($source->defaults['rangeTiming']) || isset($source->defaults['flightTiming'])) {
      throw new InvalidArgumentException('Battle range and flight timing belong to the target effect lane.');
    }
    $rangeTiming = !$resultsOnly && $projectedRange !== null && isset($target->defaults['rangeTiming'])
      ? BattleEffectRangeTiming::fromArray($target->defaults['rangeTiming'], $target->defaults['lengthFrames'],
        $target->defaults['rangeTimingFixedFrames'])
      : null;
    $this->rangeTiming = $rangeTiming !== null && $projectedRange >= $rangeTiming->minDistance ? $rangeTiming : null;
    if ($resultsOnly) {
      $this->targetClockFlashWindows = [];
      $this->flightTiming = null;
      $this->targetContactSequence = $this->terminalContacts = null;
      $this->hitFeedbackFrames = [];
      $this->fallbackHitSpacing = $this->impactFrame = 0;
      $this->actionPoseAnchorFrame = null;
      $this->actionPoseStartFrame = null;
      $this->actionPoseEndFrame = null;
      if (!is_finite($timings->statChanges) || $timings->statChanges < 0) {
        throw new InvalidArgumentException('Battle result duration must be finite and non-negative.');
      }
      $length = max(1, (int)ceil($timings->statChanges * self::FPS));
      $this->summon = $this->terminalTarget = $this->terminalTiming = null;
      $this->cinematicStage = null;
      $this->cinematicStages = $this->cinematicSegments = $this->reducedSamples = $this->reducedSegments = [];
      $this->sourceTiming = $this->targetTiming = null;
      $this->terminalSegments = [];
      $this->restFrames = $this->restSegments = [];
      $this->phases = ['reaction' => ['start' => 0, 'length' => $length],
        'return' => ['start' => $length, 'length' => 1], 'finish' => ['start' => $length + 1, 'length' => 1]];
      $this->timeline = new CompiledEffectTimeline('battle-result', '', fps: self::FPS, cueSchedule: [
        ['id' => 'result-impact', 'type' => 'commandImpact', 'frame' => 0, 'payload' => []],
        ...array_map(static fn(string $phase, array $timing): array => [
          'id' => 'result-' . $phase, 'type' => 'commandPhase', 'frame' => $timing['start'],
          'payload' => ['phase' => $phase]], array_keys($this->phases), array_values($this->phases)),
      ], defaults: ['lengthFrames' => $length + 2, 'restFrame' => 0]);
      return;
    }
    $cursor = 0;
    $this->summon = $target instanceof SummonCompiledCutscene ? $target : null;
    $stages = $stageSegments = [];
    foreach (['source' => $source, 'target' => $target] as $lane => $effect) {
      if (!is_array($effect?->defaults['stage'] ?? null)) { continue; }
      $stages[$lane] = CinematicStage::fromArray($effect->defaults['stage'], $effect->defaults['lengthFrames'],
        $effect->defaults['restFrame'] ?? 0);
      // Validate both variants up front, including drawings outside the first sample.
      foreach ($effect->playbackSegments as $segment) { EffectMotionScope::parse($segment['motion'] ?? 'all'); }
      $stageSegments[$lane] = new EffectSegmentIndex($effect->playbackSegments);
    }
    if ($sourceEffectAnchor === SourceEffectAnchor::TARGET && isset($stages['source'])) {
      throw new InvalidArgumentException('A target-anchored source effect must use battlefield tracks, not a source cinematic stage.');
    }
    $this->cinematicStages = $stages;
    $this->cinematicSegments = $stageSegments;
    $this->cinematicStage = $stages['target'] ?? null;
    $this->terminalTarget = $target?->hasTerminalContent ? null : $terminalTarget;
    $this->terminalSegments = array_map(
      static fn(array $segment): array => self::getAnchoredSegment($segment, $terminalTarget, 'target'),
      self::withoutTerminalContactTracks($this->terminalTarget));
    $sourceTiming = $this->sourceTiming = $source === null ? null
      : EffectPlaybackTiming::createForBattlePhase($source, $timings->actionAnimation);
    $targetTiming = $this->targetTiming = $target === null ? null
      : EffectPlaybackTiming::createForBattlePhase($target, $timings->effectAnimation);
    $this->fallbackHitSpacing = $fallbackHitTrack === null ? 0
      : $targetTiming->getFrameBoundary($target->defaults['fallbackHitSpacingFrames'], self::FPS);
    $fallbackHitTail = max(0, $targetCount - 1) * $this->fallbackHitSpacing;
    $this->terminalTiming = $this->terminalTarget === null ? null
      : EffectPlaybackTiming::createForBattlePhase($this->terminalTarget, $timings->effectAnimation);
    $onTargetClock = $targetClockFlashStep !== null;
    $this->targetClockFlashWindows = $onTargetClock
      ? $this->getTargetClockFlashWindows($targetClockFlashStep, $target, $targetTiming) : [];
    $terminalContactEffect = isset($target->defaults[TerminalBattleContacts::FIELD]) ? $target : $this->terminalTarget;
    $terminalContactClock = $terminalContactEffect === $target ? $targetTiming : $this->terminalTiming;
    $this->terminalContacts = isset($terminalContactEffect->defaults[TerminalBattleContacts::FIELD])
      ? new TerminalBattleContacts($terminalContactEffect, $terminalContactClock) : null;
    $phases = $cues = $segments = $restFrames = $restSegments = $reducedSamples = $reducedSegments = [];
    $detachments = $targetGroupCaptures = [];
    $impact = 0;
    $effectEnd = 0;
    $overlapEffectTail = $flashStep->overlapEffectTail ?? false;
    $poseAnchor = null;
    $poseEnd = null;
    $holdEnd = null;
    $usesTravelClips = $movementPoses && $movement === ActionMovement::RUN_TO_TARGET && $travel?->isPossible;
    $transition = static fn(?BattlerPose $pose, BattlePoseSequence $sequence, string $phase): array =>
      $usesTravelClips && $pose !== null && $pose->getSequenceSeconds($sequence) > 0
        ? [$phase => $pose->getSequenceSeconds($sequence)] : [];
    $phaseDurations = $onTargetClock
      ? ['announce' => $timings->announcement, 'advance' => 0, 'source' => 0,
        'target' => $targetTiming->durationSeconds, 'return' => 0, 'finish' => 0]
      : [...($flashStep === null ? [] : [
        'announce' => $flashStep->guardFrames / $flashStep->fps, 'guard' => $flashStep->guardFrames / $flashStep->fps]),
      ...$transition($movePose, BattlePoseSequence::ENTRY, 'enter-advance'),
      'advance' => $flashStep !== null ? $flashStep->advanceFrames / $flashStep->fps
        : ($travel === null ? $timings->stepForward : ($travel->isPossible ? $travel->advanceSeconds : 0)),
      ...$transition($movePose, BattlePoseSequence::EXIT, 'exit-advance'),
      ...($flashStep === null ? ['announce' => $timings->announcement] : []),
      'source' => $flashStep !== null ? 0 : ($sourceEffectAnchor === SourceEffectAnchor::TARGET ? $timings->actionAnimation
        : ($sourceTiming?->durationSeconds ?? $timings->actionAnimation)),
      ...($this->summon === null || $this->cinematicStage !== null ? [] : [
        'summon-in' => max(0, (int)($this->summon->transitionCache['in']['durationMs'] ?? 0)) / 1000,
        'summon-title' => trim(strval($this->summon->defaults['name'] ?? '')) === '' ? 0 : .8,
      ]),
      'target' => max($targetTiming?->durationSeconds ?? ($flashStep === null ? $timings->effectAnimation : 0),
        $this->terminalTiming?->durationSeconds ?? 0),
      ...($this->summon === null || $this->cinematicStage !== null ? [] : [
        'summon-out' => max(0, (int)($this->summon->transitionCache['out']['durationMs'] ?? 0)) / 1000,
      ]),
      'reaction' => $flashStep === null ? $timings->statChanges : 0,
      ...($movementPoses || $travel !== null ? ['recovery' => 0] : []),
      ...$transition($returnPose, BattlePoseSequence::ENTRY, 'enter-return'),
      'return' => $flashStep !== null ? $flashStep->returnFrames / $flashStep->fps
        : ($travel === null ? $timings->stepBack : ($travel->isPossible ? $travel->returnSeconds : 0)),
      ...$transition($returnPose, BattlePoseSequence::EXIT, 'exit-return'),
      'finish' => $flashStep !== null ? $flashStep->settleFrames / $flashStep->fps : $timings->turnOver,
      ...($overlapEffectTail ? ['effect-tail' => 0] : [])];
    foreach ($phaseDurations as $phase => $seconds) {
      if (!is_finite($seconds) || $seconds < 0) {
        throw new InvalidArgumentException('Battle command durations must be finite and non-negative.');
      }
      $clock = match ($phase) {
        'source' => $sourceEffectAnchor === SourceEffectAnchor::TARGET ? null : $sourceTiming,
        'target' => $targetTiming, default => null };
      $length = $phase === 'announce' && !$showAnnouncement ? 0
        : max(1, $clock?->getFrameBoundary($clock->totalFrames, self::FPS) ?? (int)ceil($seconds * self::FPS));
      if ($flashStep !== null && in_array($phase, ['source', 'reaction'], true)) { $length = 0; }
      if ($onTargetClock && !in_array($phase, ['announce', 'target'], true)) { $length = 0; }
      if ($phase === 'reaction') { $length += $fallbackHitTail; }
      if ($phase === 'target') {
        $terminalLength = $this->terminalTiming?->getFrameBoundary($this->terminalTiming->totalFrames, self::FPS) ?? 0;
        $length = max($length, $terminalLength);
        if ($targetImpactSeconds === null) {
          $impactOffset = self::getTargetImpactOffset($target, $targetTiming, $length);
        } else {
          $ticks = $targetImpactSeconds * self::FPS;
          $impactOffset = (int)ceil($ticks - PHP_FLOAT_EPSILON * max(1, $ticks) * 4);
          $length = max($length, $impactOffset);
        }
        $impact = $cursor + $impactOffset;
        if ($sourceEffectAnchor === SourceEffectAnchor::TARGET && $sourceTiming !== null) {
          $length = max($length, $sourceTiming->getFrameBoundary($sourceTiming->totalFrames, self::FPS));
        }
        if ($this->terminalContacts !== null) {
          $terminalLength = max($terminalLength, $this->terminalContacts->getEndTick($targetCount));
          $length = max($length, $terminalLength);
          $cues[] = ['id' => 'capture-terminal-lane', 'type' => 'commandCaptureTerminalLane',
            'frame' => $cursor + $this->terminalContacts->getCaptureTick(), 'payload' => []];
        } elseif (isset($this->terminalTarget?->defaults['terminalLaneCaptureFrame'])) {
          $cues[] = ['id' => 'capture-terminal-lane', 'type' => 'commandCaptureTerminalLane',
            'frame' => $cursor + $this->terminalTiming->getFrameBoundary($this->terminalTarget->defaults['terminalLaneCaptureFrame'], self::FPS), 'payload' => []];
        }
        $effectEnd = $cursor + $length;
        $syncFrame = $target?->defaults['poseSyncFrame'] ?? null;
        if ($syncFrame !== null && (!is_int($syncFrame) || $syncFrame < 0 || $syncFrame >= $targetTiming->totalFrames)) {
          throw new InvalidArgumentException('Battle action pose synchronization requires a valid target effect frame.');
        }
        $poseAnchor = $cursor + ($syncFrame === null ? 0 : $targetTiming->getFrameBoundary($syncFrame, self::FPS));
        if ($flashStep !== null && !$onTargetClock) {
          $poseAnchor = $cursor;
          // A late impact still gets one authored frame on the planted pose.
          // Return can overlap the effect tail after that exposure.
          $holdLength = max(
            (int)ceil($flashStep->holdFrames * self::FPS / $flashStep->fps),
            $impactOffset + (int)ceil(self::FPS / $flashStep->fps));
          $holdEnd = $cursor + $holdLength;
          // Preserve the Terminal presentation before letting effects run through the return.
          if ($overlapEffectTail) {
            $length = min($length, max($holdLength, $terminalLength));
          }
        }
        if ($actionPose?->impactFrame !== null) {
          $recovery = $actionPose->getRecoverySeconds($travel?->usesFarPose ?? false, $travel?->arrivalPose);
          $poseEnd = $poseAnchor + (int)ceil($recovery * self::FPS);
          if ($this->rangeTiming !== null) {
            $authoredEnd = ($poseEnd - $cursor) / self::FPS / $targetTiming->secondsPerFrame;
            $poseEnd = $cursor + $targetTiming->getFrameBoundary(
              $this->rangeTiming->getPresentationFrame($authoredEnd), self::FPS);
          }
        }
      }
      // An authored walk home starts after anchored action recovery, preserving all impact/effect cues.
      if ($phase === 'recovery') { $length = max(0, ($poseEnd ?? $cursor) - $cursor, ($holdEnd ?? $cursor) - $cursor); }
      if ($phase === 'return' && $flashStep !== null) { $poseEnd = $cursor; }
      // Without movement artwork, retain the existing overlapping return/completion timing.
      if ($phase === 'finish' && $poseEnd !== null && !$onTargetClock) { $length = max($length, $poseEnd - $cursor); }
      if ($phase === 'effect-tail') { $length = max(0, $effectEnd - $cursor); }
      $phases[$phase] = ['start' => $cursor, 'length' => $length];
      if ($length > 0 || ($flashStep !== null && !$onTargetClock && $phase === 'source')) {
        $cues[] = ['id' => 'command-' . $phase, 'type' => 'commandPhase', 'frame' => $cursor,
          'payload' => ['phase' => $phase]];
      }
      $effects = match ($phase) {
        'source' => $sourceEffectAnchor === SourceEffectAnchor::SOURCE ? [['source', $source, $sourceTiming]] : [],
        'target' => [...($sourceEffectAnchor === SourceEffectAnchor::TARGET ? [['source', $source, $sourceTiming]] : []),
          ['target', $target, $targetTiming]],
        default => [],
      };
      foreach ($effects as [$lane, $effect, $clock]) {
        if ($effect === null || $clock === null) { continue; }
        if (isset($effect->defaults['reducedMotionSamples'])) { $reducedSamples[$lane] = $effect->defaults['reducedMotionSamples']; }
        $rest = clamp((int)($effect->defaults['restFrame'] ?? $clock->totalFrames - 1), 0, $clock->totalFrames - 1);
        $range = $lane === 'target' ? $this->rangeTiming : null;
        if ($lane === 'target' && isset($effect->defaults['terminalLaneCaptureFrame'])) {
          $cues[] = ['id' => 'capture-terminal-lane', 'type' => 'commandCaptureTerminalLane',
            'frame' => $cursor + $clock->getFrameBoundary($effect->defaults['terminalLaneCaptureFrame'], self::FPS), 'payload' => []];
        }
        if ($lane === 'target' && isset($effect->defaults['targetCaptureFrame'])) {
          $cues[] = ['id' => 'capture-target-snapshot', 'type' => 'commandCaptureTargetSnapshot',
            'frame' => $cursor + $clock->getFrameBoundary($effect->defaults['targetCaptureFrame'], self::FPS), 'payload' => []];
        }
        if ($lane === 'target' && isset($effect->defaults['targetContactSequence'])) {
          $contact = $effect->defaults['targetContactSequence'];
          $targetContacts = new BattleTargetContactSequence(
            $contact['firstFrame'], $contact['lastFrame'],
            isset($contact['direction']) ? BattleContactDirection::from($contact['direction']) : null,
            array_map(static fn(string $track): string => 'target-' . $track, $contact['tracks']),
            $contact['intervalFrames'] ?? null, $contact[BattleTargetContactSequence::RESULT_FIELD] ?? false,
            isset($contact[BattleTargetContactSequence::PREVIEW_REACTION_FIELD])
              ? BattlePoseRole::from($contact[BattleTargetContactSequence::PREVIEW_REACTION_FIELD]) : null);
          $firstContact = $cursor + $clock->getFrameBoundary($targetContacts->firstFrame, self::FPS);
          if ($targetContacts->presentsResults && ($firstContact !== $impact || $fallbackHitTrack !== null
            || isset($target->defaults['hitFeedbackFrames']))) {
            throw new InvalidArgumentException('Contact results must start at the command impact and own the only result schedule.');
          }
          $usesReveal = array_any($effect->playbackSegments, static fn(array $segment): bool =>
            array_any($segment['drawCommands'], static fn(array $command): bool => isset($command['payload']['groundSpan']['reveal'])));
          // Only an approaching span needs the recipient schedule before the first contact.
          $collectAt = $usesReveal ? $effect->defaults['targetCaptureFrame'] : $targetContacts->firstFrame;
          $cues[] = ['id' => 'capture-target-contacts', 'type' => 'commandCaptureTargetContacts',
            'frame' => $cursor + $clock->getFrameBoundary($collectAt, self::FPS), 'payload' => []];
        }
        $restFrames[$lane] = $cursor + $clock->getFrameBoundary($range?->getPresentationFrame($rest) ?? $rest, self::FPS);
        $restSegments[$phase] ??= [];
        foreach (self::withoutTerminalContactTracks($effect) as $segment) {
          $copy = self::getAnchoredSegment($segment, $effect, $lane, $lane === 'target' ? $targetScale : EffectScale::DEFAULT);
          $visualClock = EffectPresentation::TERMINAL->acceptsSegment($segment) ? null : $range;
          $boundary = static fn(int $frame): int => $clock->getFrameBoundary(
            $visualClock?->getPresentationFrame($frame) ?? $frame, self::FPS);
          foreach ($copy['drawCommands'] as &$command) {
            if (($command['payload']['anchorLifetime'] ?? null)
              === EffectAnchorLifetime::EFFECT_START->value) {
              $command['payload']['capturedTargetGroup'] = $lane;
              $targetGroupCaptures[$lane] ??= ['id' => 'capture-target-group-' . $lane,
                'type' => 'commandCaptureTargetGroup', 'frame' => $cursor, 'payload' => ['lane' => $lane]];
            }
            if (($command['payload']['anchorLifetime'] ?? null) === EffectAnchorLifetime::TARGET_CAPTURE->value) {
              $command['payload']['capturedTargetGroup'] = 'snapshot';
            }
            if (!isset($command['payload']['detachFrame'])) { continue; }
            $detach = $cursor + $boundary($command['payload']['detachFrame']);
            $command['payload']['detachFrame'] = $detach;
            $flight = $command['payload']['flight'] ?? null;
            if ($flight !== null) {
              foreach (['arrivalFrame', 'holdFrame'] as $field) {
                if (!isset($flight[$field])) { continue; }
                $command['payload']['flight'][$field] = $cursor + $boundary($flight[$field]);
              }
            }
            if ($copy['layer'] === 'trail') {
              $command['payload']['fadeEndFrame'] = $cursor + $boundary($command['payload']['fadeEndFrame']);
              $command['payload']['restSampleFrame'] = $restFrames[$lane];
            }
            $trackId = $command['trackId'];
            $detachments[$trackId] ??= ['id' => 'capture-' . $trackId, 'type' => 'commandCapturePosePoint', 'frame' => $detach,
              'payload' => ['trackId' => $trackId, 'anchor' => $command['payload']['anchor'],
                'attachmentPoint' => $command['payload']['attachmentPoint'],
                'route' => $flight === null ? null : ($flight['route'] ?? EffectFlightRoute::WAYPOINTS->value),
                ...(isset($flight['contact']) ? ['contact' => $flight['contact']] : []),
                ...(isset($flight['fallback']) ? ['fallback' => $flight['fallback'],
                  'arrival' => $cursor + $boundary($flight['arrivalFrame'])] : []),
                'curve' => $visualClock !== null ? ($flight['farCurve'] ?? $flight['curve'] ?? null) : ($flight['curve'] ?? null),
                ...(!isset($flight['bystanderClearance']) ? [] : ['clearance' => (float)$flight['bystanderClearance']
                  + max($command['payload']['profile']['startRadius'], $command['payload']['profile']['endRadius'])])]];
          }
          unset($command);
          $copy['startFrame'] = $cursor + $boundary($segment['startFrame']);
          $copy['endFrame'] = $cursor + $boundary($segment['endFrame'] + 1) - 1;
          if ($copy['layer'] === 'tether') {
            // Reduced motion can hold this sample beyond its ordinary interval.
            foreach ($copy['drawCommands'] as &$command) {
              $command['payload']['contactWindow'] = [$copy['startFrame'], $copy['endFrame']];
            }
            unset($command);
          }
          if (isset($reducedSamples[$lane])) {
            $reducedSegments[$lane][] = ['startFrame' => $segment['startFrame'], 'endFrame' => $segment['endFrame'], 'segment' => $copy];
          }
          if (!isset($reducedSamples[$lane]) && $segment['startFrame'] <= $rest && $rest <= $segment['endFrame']) {
            $restSegments[$phase][] = [...$copy, 'startFrame' => $cursor, 'endFrame' => $cursor + $length - 1];
          }
          if ($copy['startFrame'] <= $copy['endFrame']) { $segments[] = $copy; }
        }
        foreach ($effect->cueSchedule as $cue) {
          $sourceFrame = $cue['frame'];
          $start = $clock->getFrameBoundary($sourceFrame, self::FPS);
          $cue['frame'] = $cursor + $start;
          $cue['payload']['anchor'] ??= $lane === 'source' ? 'caster' : 'target';
          if (isset($cue['payload']['durationFrames'])) {
            $cue['payload']['durationFrames'] = max(1,
              $clock->getFrameBoundary($sourceFrame + $cue['payload']['durationFrames'], self::FPS) - $start);
          }
          if (in_array(strtolower($cue['type']), ['flash', 'shake'], true)) {
            $duration = $cue['payload']['durationFrames'] ?? max(1,
              $clock->getFrameBoundary($sourceFrame + ($cue['payload']['duration'] ?? 1), self::FPS) - $start);
            $laneEnd = $phase === 'target' ? $effectEnd : $cursor + $length;
            $segments[] = ['startFrame' => $cue['frame'], 'endFrame' => min($laneEnd, $cue['frame'] + $duration) - 1,
              'layer' => strtolower($cue['type']), 'drawCommands' => [['trackId' => $lane . '-cue-' . $cue['id'],
                'payload' => $cue['payload']]]];
          }
          $cues[] = $cue;
        }
      }
      // Staged actions and summons start as their callout appears. Reading time
      // owns visibility while each authored lane keeps its own clock.
      if ($phase !== 'announce' || (!$onTargetClock && $flashStep === null && $this->summon === null && $stages === [])) {
        $cursor += $length;
      }
    }
    if (($onTargetClock || $flashStep !== null || $this->summon !== null || $stages !== []) && $showAnnouncement) {
      $cues[] = ['id' => 'command-announcement-end', 'type' => 'commandAnnouncementEnd',
        'frame' => min($phases['announce']['start'] + $phases['announce']['length'], $phases['finish']['start']),
        'payload' => []];
    }
    $this->targetContactSequence = $targetContacts;
    $returnStart = $this->targetClockFlashWindows['return']['start'] ?? $phases['return']['start'];
    if ($targetContacts?->presentsResults && $phases['target']['start']
      + $targetTiming->getFrameBoundary($targetContacts->lastFrame, self::FPS) >= $returnStart) {
      throw new InvalidArgumentException('Contact results must fit before the command return.');
    }
    $flightTiming = $target?->defaults['flightTiming'] ?? null;
    $release = $flightTiming === null ? null
      : $phases['target']['start'] + $targetTiming->getFrameBoundary($flightTiming['release'], self::FPS);
    if ($release !== null && $release >= $impact) {
      throw new InvalidArgumentException('Battle flight needs separate release and impact ticks.');
    }
    $this->flightTiming = $flightTiming === null ? null : [
      'track' => 'target-' . $flightTiming['track'],
      'release' => $release,
      'arrival' => $impact,
      'speed' => $flightTiming['speed'],
    ];
    if ($this->usesArenaImpact && $this->cinematicStage !== null) {
      $cues[] = ['id' => 'command-arena-restored', 'type' => 'commandArenaRestored',
        'frame' => $phases['target']['start'] + $targetTiming->getFrameBoundary($this->cinematicStage->data['restoreFrame'], self::FPS),
        'payload' => []];
    }
    if ($onTargetClock) {
      $windows = $this->targetClockFlashWindows;
      $oneExposure = $targetTiming->getFrameBoundary($target->defaults['effectTiming']['frame'] + 1, self::FPS) - $impact;
      if ($oneExposure < 1 || $impact < $windows['target']['start'] || $impact + $oneExposure > $windows['return']['start']
        || $cursor !== $windows['idle']['start'] + $windows['idle']['length']) {
        throw new InvalidArgumentException('Staged flash step must be planted through the impact exposure and fit the film clock.');
      }
    }
    if ($fallbackHitTrack !== null && ($detachments[$fallbackHitTrack]['payload']['arrival'] ?? null) !== $impact) {
      throw new InvalidArgumentException('The horizontal exit arrival must own the spaced battle impact.');
    }
    $this->impactFrame = $impact;
    $cues[] = ['id' => 'command-impact', 'type' => 'commandImpact', 'frame' => $impact, 'payload' => []];
    $cues = [...$cues, ...array_values($detachments), ...array_values($targetGroupCaptures)];
    $order = static fn(array $cue): int => match ($cue['type']) {
      'commandCapturePosePoint', 'commandCaptureTargetGroup', 'commandCaptureTargetContacts', 'commandCaptureTargetSnapshot', 'commandCaptureTerminalLane', 'commandArenaRestored' => 0, 'commandImpact' => 1, default => 2,
    };
    usort($cues, static fn(array $a, array $b): int => [$a['frame'], $order($a)] <=> [$b['frame'], $order($b)]);
    $this->actionPoseAnchorFrame = $poseAnchor;
    $this->actionPoseStartFrame = $targetPoseClock ? $phases['target']['start'] : null;
    $this->actionPoseEndFrame = $poseEnd;
    $this->phases = $phases;
    $this->restFrames = $restFrames;
    $this->restSegments = $restSegments;
    $this->reducedSamples = $reducedSamples;
    $this->reducedSegments = $reducedSegments;
    $hitFeedback = isset($target->defaults['hitFeedbackFrames'])
      ? BattleRecordedHitTimeline::readFrames($target->defaults['hitFeedbackFrames'], $targetTiming->totalFrames) : [];
    $this->hitFeedbackFrames = array_map(fn(int $frame): int =>
      $this->getCommandFrameForAuthoredFrame('target', $frame)
        ?? throw new InvalidArgumentException('Hit feedback must fit the target effect clock.'), $hitFeedback);
    if ($this->hitFeedbackFrames !== [] && ($this->hitFeedbackFrames[0] !== $impact
      || $this->hitFeedbackFrames[array_key_last($this->hitFeedbackFrames)] >= $returnStart)) {
      throw new InvalidArgumentException('Hit feedback must begin at the single impact and finish before return.');
    }
    if ($this->hitFeedbackFrames !== []) {
      BattleRecordedHitTimeline::readFrames($this->hitFeedbackFrames, $returnStart);
    }
    $this->timeline = new CompiledEffectTimeline('battle-command', '', fps: self::FPS,
      playbackSegments: $segments, cueSchedule: $cues,
      defaults: ['lengthFrames' => $cursor, 'restFrame' => $cursor - 1]);
  }

  /** @return array<string, array{start:int, length:int}> */
  private function getTargetClockFlashWindows(\Ichiloto\Engine\Animations\FlashStepTiming $step,
    CompiledEffectTimeline $target, EffectPlaybackTiming $timing): array
  {
    $durations = ['guard' => $step->guardFrames, 'advance' => $step->advanceFrames,
      'target' => $step->holdFrames, 'return' => $step->returnFrames, 'idle' => $step->settleFrames];
    if (!$this->usesArenaImpact || $this->summon !== null || $step->fps !== $target->fps
      || $target->cadence !== \Ichiloto\Engine\Animations\Timelines\EffectCadence::FIXED
      || array_sum($durations) !== $timing->totalFrames
      || isset($target->defaults['rangeTiming']) || isset($target->defaults['flightTiming'])) {
      throw new InvalidArgumentException('Staged flash step requires one fixed target clock with an arena impact and matching movement frames.');
    }
    $windows = [];
    $frame = 0;
    foreach ($durations as $name => $length) {
      $start = $timing->getFrameBoundary($frame, self::FPS);
      $frame += $length;
      $windows[$name] = ['start' => $start, 'length' => $timing->getFrameBoundary($frame, self::FPS) - $start];
    }
    return $windows;
  }

  /** Validate one presentation before assigning resolution to its animation binding. */
  public static function assertSharedTargetImpactOwner(?CompiledEffectTimeline $effect): void
  {
    if ($effect instanceof SummonCompiledCutscene || isset($effect->defaults['effectTiming'])
      || array_any($effect?->cueSchedule ?? [], static fn(array $cue): bool => $cue['type'] === 'applyEffect')) {
      throw new InvalidArgumentException('Clear the target effect impact timing or leave the animation impact delay blank.');
    }
  }

  /** Summons retain their explicit cue/frame/end policy; ordinary effects may author an impact cue. */
  private static function getTargetImpactOffset(?CompiledEffectTimeline $target, ?EffectPlaybackTiming $clock, int $length): int
  {
    $timing = $target?->defaults['effectTiming'] ?? null;
    $mode = $timing['mode'] ?? null;
    if ($mode === 'explicit_frame' || (is_string($mode) && EffectImpactTimingMode::tryFrom($mode)?->usesFrame())) {
      return min($length, $clock->getFrameBoundary((int)($timing['frame'] ?? 0), self::FPS));
    }
    if (!is_array($timing) || ($timing['mode'] ?? 'end') === 'cue') {
      $cueId = $timing['cueId'] ?? null;
      $cue = array_find($target?->cueSchedule ?? [], static fn(array $cue): bool => $cueId === null
        ? $cue['type'] === 'applyEffect' : $cue['id'] === $cueId);
      if ($cue !== null) { return min($length, $clock->getFrameBoundary($cue['frame'], self::FPS)); }
    }
    return $length;
  }

  /** The caster uses the same presentation clock as its detached flight tracks. */
  public function getActionPoseClockFrame(int $frame): float
  {
    if ($this->rangeTiming === null) { return $frame; }
    $start = $this->phases['target']['start'];
    $framesPerSecond = $this->targetTiming->fps * $this->targetTiming->effectiveSpeed;
    $authored = $this->rangeTiming->getAuthoredFrame(($frame - $start) * $framesPerSecond / self::FPS);
    return $start + $authored * self::FPS / $framesPerSecond;
  }

  /** Inspection uses the same authored clock as stage images and combat cues. */
  public function getCinematicStageFrame(int $frame, bool $reducedMotion = false): ?CinematicStageFrame
  {
    $lane = $this->getActiveCinematicLane($frame);
    if ($lane === null) { return null; }
    $authored = $this->getAuthoredFrameAtCommandFrame($lane, $frame);
    return $this->cinematicStages[$lane]->getFrame($authored, $reducedMotion, $this->reducedSamples[$lane] ?? null);
  }

  /** Staged images retain authored render IDs; palette ownership uses the command lane's identity. */
  public function getCinematicTrackIdAtFrame(int $frame, string $trackId): string
  {
    $lane = $this->getActiveCinematicLane($frame)
      ?? throw new \LogicException('A cinematic track needs an active authored command lane.');
    return self::getPrefixedTrackId($lane, $trackId);
  }

  private static function getDrawingTrackId(string $lane, array $command): string
  {
    return self::getPrefixedTrackId($lane, $command['trackId'] ?? 'track');
  }

  private static function getPrefixedTrackId(string $lane, string $trackId): string
  {
    return $lane . '-' . $trackId;
  }

  /** @return list<array> Use the stage's sampled content frame for playback, or the entire lane for inspection. */
  public function getCinematicStageSegments(int $frame, bool $reducedMotion = false, ?int $contentFrame = null): array
  {
    $lane = $this->getActiveCinematicLane($frame);
    if ($lane === null) { return []; }
    $index = $this->cinematicSegments[$lane];
    return EffectMotionScope::filterSegments(
      $contentFrame === null ? $index->segments : $index->getActiveSegmentsAt($contentFrame), $reducedMotion);
  }

  public function hasReducedMotionSamples(string $lane): bool
  {
    return isset($this->reducedSamples[$lane]);
  }

  /** Select held drawings without changing command time, cue dispatch or captured geometry. */
  public function getReducedMotionSegments(int $frame, string $phase): ?array
  {
    $segments = $this->restSegments[$phase] ?? null;
    foreach ($this->reducedSamples as $lane => $samples) {
      $authored = $this->getAuthoredFrameAtCommandFrame($lane, $frame);
      if ($authored === null) { continue; }
      $segments ??= [];
      $sample = \Ichiloto\Engine\Animations\Timelines\EffectReducedMotionSamples::getSampleFrame($samples, $authored);
      if ($sample === null) { continue; }
      foreach ($this->reducedSegments[$lane] ?? [] as $entry) {
        if ($entry['startFrame'] > $sample || $sample > $entry['endFrame']) { continue; }
        $held = $entry['segment'];
        if ($held['layer'] === 'trail') {
          $sampleTick = $this->getCommandFrameForAuthoredFrame($lane, $sample);
          if ($sampleTick !== null) {
            foreach ($held['drawCommands'] as &$command) { $command['payload']['restSampleFrame'] = $sampleTick; }
            unset($command);
          }
        }
        $segments[] = $held;
      }
    }
    return $segments;
  }

  public function hasCinematicStage(string $lane): bool
  {
    return isset($this->cinematicStages[$lane]);
  }

  public function hasCinematicStages(): bool
  {
    return $this->cinematicStages !== [];
  }

  /** Visible transitions and drawings as half-open command tick intervals, in playback order.
   * @return array<int, int> First tick => exclusive end tick.
   */
  public function getCinematicTransitionExposures(bool $reducedMotion): array
  {
    $exposures = [];
    foreach ($this->cinematicStages as $lane => $stage) {
      $restore = $stage->data['restoreFrame'];
      $drawings = $this->getCinematicDrawingBoundaries($lane, $stage, $reducedMotion);
      foreach ([$stage->data['startFrame'], $restore - 1, $restore, ...$drawings] as $sample) {
        $this->recordExposure($exposures, $lane, $sample);
      }
    }

    // Colour may cover several drawings. Keep its entrance, final drawing and
    // return to the field, leaving the intervening motion on its usual clock.
    foreach ($this->timeline->playbackSegments as $segment) {
      if ($segment['layer'] !== 'field-color' || !EffectPresentation::GRAPHICAL->acceptsSegment($segment)
        || EffectMotionScope::filterSegments([$segment], $reducedMotion) === []
        || !array_any($segment['drawCommands'], static fn(array $draw): bool => $draw['visible'] ?? true)) {
        continue;
      }
      $first = $this->getAuthoredFrameAtCommandFrame('target', $segment['startFrame']);
      $last = $this->getAuthoredFrameAtCommandFrame('target', $segment['endFrame']);
      if ($first === null || $last === null) { continue; }
      foreach ([$first, $last, $last + 1] as $sample) {
        $this->recordExposure($exposures, 'target', $sample);
      }
    }
    ksort($exposures);
    return $exposures;
  }

  /** Protect each visible key once, including the final sample of tracks that finish in the arena.
   * @return list<int>
   */
  private function getCinematicDrawingBoundaries(string $lane, CinematicStage $stage, bool $reducedMotion): array
  {
    $index = $this->cinematicSegments[$lane];
    $first = $stage->data['startFrame'];
    $restore = $stage->data['restoreFrame'];
    $keys = $last = [];
    $record = static function (array $segment, int $start, int $end) use (&$keys, &$last, $first, $restore, $reducedMotion, $lane): void {
      if ($end < $first || $segment['layer'] !== 'image' || !EffectPresentation::GRAPHICAL->acceptsSegment($segment)
        || EffectMotionScope::filterSegments([$segment], $reducedMotion) === []) { return; }
      foreach ($segment['drawCommands'] as $draw) {
        if (!($draw['visible'] ?? true)) { continue; }
        $keys[max($start, $first)] = true;
        if ($end >= $restore) {
          $id = self::getDrawingTrackId($lane, $draw);
          $last[$id] = max($last[$id] ?? $end, $end);
        }
      }
    };
    if ($reducedMotion) {
      // Only the selected holds are visible. A rest pose has no key changes.
      foreach ($this->reducedSamples[$lane] ?? [] as $hold) {
        if ($hold['sourceFrame'] === null) { continue; }
        foreach ($index->getActiveSegmentsAt($hold['sourceFrame']) as $segment) {
          $record($segment, $hold['frame'], $hold['frame'] + $hold['duration'] - 1);
        }
      }
    } else {
      foreach ($index->getLayerSegments(EffectTrackType::IMAGE) as $segment) {
        $record($segment, $segment['startFrame'], $segment['endFrame']);
      }
    }
    foreach ($last as $end) { $keys[$end] = true; }
    return array_keys($keys);
  }

  /** @param array<int, int> $exposures */
  private function recordExposure(array &$exposures, string $lane, int $sample): void
  {
    $start = $this->getCommandFrameForAuthoredFrame($lane, $sample);
    if ($start === null) { return; }
    $phase = $this->phases[$this->getPhaseForAuthoredLane($lane)];
    $end = $this->getCommandFrameForAuthoredFrame($lane, $sample + 1) ?? $phase['start'] + $phase['length'];
    if ($end > $start) { $exposures[$start] = $end; }
  }

  /** First battlefield samples after each exclusive stage, on the existing command clock.
   * @return list<int>
   */
  public function getCinematicReturnFrames(): array
  {
    $frames = [];
    foreach ($this->cinematicStages as $lane => $stage) {
      $phase = $this->phases[$this->getPhaseForAuthoredLane($lane)];
      $frame = $this->getCommandFrameForAuthoredFrame($lane, $stage->data['restoreFrame'])
        ?? $phase['start'] + $phase['length'];
      if ($frame < $this->timeline->defaults['lengthFrames']) { $frames[$frame] = $frame; }
    }
    sort($frames);
    return array_values($frames);
  }

  private function getActiveCinematicLane(int $frame): ?string
  {
    foreach ($this->cinematicStages as $lane => $stage) {
      if ($this->getAuthoredFrameAtCommandFrame($lane, $frame) !== null) { return $lane; }
    }
    return null;
  }

  /** Boundaries never preview a cue early; fast authored frames may share a command tick. */
  public function getCommandFrameForAuthoredFrame(string $lane, int $frame): ?int
  {
    $clock = $this->getTimingForAuthoredLane($lane);
    if ($clock === null || $frame < 0 || $frame >= $clock->totalFrames) { return null; }
    $sample = $lane === 'target' ? ($this->rangeTiming?->getPresentationFrame($frame) ?? $frame) : $frame;
    $offset = $clock->getFrameBoundary($sample, self::FPS);
    if ($offset >= $clock->getFrameBoundary($clock->totalFrames, self::FPS)) { return null; }
    return $this->phases[$this->getPhaseForAuthoredLane($lane)]['start'] + $offset;
  }

  /** Null means this authored lane is inactive, even if paired fallback art is held. */
  public function getAuthoredFrameAtCommandFrame(string $lane, int $frame): ?int
  {
    $clock = $this->getTimingForAuthoredLane($lane);
    if ($clock === null) { return null; }
    $phase = $this->phases[$this->getPhaseForAuthoredLane($lane)];
    $offset = $frame - $phase['start'];
    if ($offset < 0 || $offset >= $phase['length']
      || $offset >= $clock->getFrameBoundary($clock->totalFrames, self::FPS)) { return null; }
    $seconds = $offset / self::FPS;
    if ($lane === 'target' && $this->rangeTiming !== null) {
      $seconds = $this->rangeTiming->getAuthoredFrame($seconds / $clock->secondsPerFrame) * $clock->secondsPerFrame;
    }
    return min($clock->totalFrames - 1, $clock->getFrameCountAt($seconds));
  }

  /** @return array{source: ?int, target: ?int, 'terminal-target': ?int} */
  public function getAuthoredFramesAtCommandFrame(int $frame): array
  {
    return ['source' => $this->getAuthoredFrameAtCommandFrame('source', $frame),
      'target' => $this->getAuthoredFrameAtCommandFrame('target', $frame),
      'terminal-target' => $this->getAuthoredFrameAtCommandFrame('terminal-target', $frame)];
  }

  private function getPhaseForAuthoredLane(string $lane): string
  {
    return $lane === 'terminal-target' || ($lane === 'source' && $this->sourceEffectAnchor === SourceEffectAnchor::TARGET)
      ? 'target' : $lane;
  }

  private function getTimingForAuthoredLane(string $lane): ?EffectPlaybackTiming
  {
    return match ($lane) {
      'source' => $this->sourceTiming,
      'target' => $this->targetTiming,
      'terminal-target' => $this->terminalTiming,
      default => throw new InvalidArgumentException('An authored battle lane must be source, target or terminal-target.'),
    };
  }

  /** Primary and companion Terminal presentations own the same renderer-specific capture lifetime. */
  public function requiresTerminalLaneCapture(): bool
  {
    return $this->terminalContacts !== null || array_any([...$this->timeline->playbackSegments, ...$this->terminalSegments],
      static fn(array $segment): bool => $segment['layer'] === 'glyph-lane');
  }

  private static function withoutTerminalContactTracks(?CompiledEffectTimeline $effect): array
  {
    $segments = $effect?->playbackSegments ?? [];
    $contacts = $effect?->defaults[TerminalBattleContacts::FIELD]['tracks'] ?? [];
    return $contacts === [] ? $segments : array_values(array_filter($segments, static fn(array $segment): bool =>
      !in_array($segment['drawCommands'][0]['trackId'], $contacts, true)));
  }

  /** A scaled lane stamps its image commands; glyphs and text keep their cells, which cannot resize without distortion. */
  private static function getAnchoredSegment(array $segment, CompiledEffectTimeline $effect, string $phase,
    float $scale = EffectScale::DEFAULT): array
  {
    foreach ($segment['drawCommands'] as &$command) {
      $command['trackId'] = self::getDrawingTrackId($phase, $command);
      if (!in_array($segment['layer'], ['field-motion', 'field-color'], true)) {
        $command['payload']['anchor'] ??= $effect instanceof SummonCompiledCutscene && $segment['layer'] !== 'image'
          ? 'legacy-screen' : ($phase === 'source' ? 'caster' : 'target');
      }
      if ($segment['layer'] === 'field-color') {
        foreach ($command['payload']['effects'] as &$selection) { $selection['track'] = self::getPrefixedTrackId($phase, $selection['track']); }
        unset($selection);
      }
      if ($segment['layer'] === 'image' && !EffectScale::playsAuthoredSize($scale)) {
        $command['payload']['scale'] = $scale;
      }
    }
    unset($command);
    return $segment;
  }
}
