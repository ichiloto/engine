<?php

use Ichiloto\Engine\Animations\Animation;
use Ichiloto\Engine\Animations\AnimationCell;
use Ichiloto\Engine\Animations\AnimationCue;
use Ichiloto\Engine\Animations\AnimationFrame;
use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\LegacyAnimationTimeline;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneCompiler;
use Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneDefinition;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Stats;

function commandPlaybackFixture(?CompiledEffectTimeline $source = null, ?CompiledEffectTimeline $target = null,
  ?callable $resolve = null, ?callable $present = null): BattleCommandPlayback
{
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  return new BattleCommandPlayback(new BattleCommandTimeline(
    new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), $source, $target),
    $actor, [$actor], BattlePoseRole::ATTACK, $resolve ?? static fn() => null, $present ?? static fn() => null);
}

it('holds a flash step on its authored clock at either distance and owns its echoes', function (int $distance) {
  $timing = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('fixture.png', columns: 3, frames: [1],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0], exitFrames: [2]);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[0, 0], [$distance, 0]], $distance, 0, 1, 600, 900);
  $effect = new CompiledEffectTimeline('flash', '', fps: 24,
    cueSchedule: [['id' => 'contact', 'type' => 'applyEffect', 'frame' => 1, 'payload' => []]],
    defaults: ['lengthFrames' => 3]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .5, .1, .1),
    target: $effect, travel: $travel, actionPoseOverride: $pose, flashStep: $timing);
  expect($plan->phases['advance'])->toBe(['start' => 100, 'length' => 15])
    ->and($plan->phases['target']['start'])->toBe(115)
    ->and($plan->phases['return'])->toBe(['start' => 165, 'length' => 15])
    ->and($plan->phases['finish'])->toBe(['start' => 180, 'length' => 35]);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [], BattlePoseRole::ATTACK,
    function () use (&$hits): void { $hits++; }, static fn() => null);
  $playback->begin();
  expect($playback->getBoundActionPose($actor, BattlePoseRole::ATTACK))->toBeNull();
  $playback->update(110 / 120);
  expect($playback->getFlashStepEchoes())->toHaveCount(2)
    ->and($playback->getTravelOffset()->x)->toEqualWithDelta($distance * 2 / 3, .001)
    ->and($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('entry')
    ->and($hits)->toBe(0);
  $playback->update(5 / 120);
  expect($playback->getFlashStepEchoes())->toBe([])
    ->and($playback->getTravelOffset()->x)->toEqual($distance)
    ->and($playback->getBoundActionPose($actor, BattlePoseRole::ATTACK))->toBe($pose)
    ->and($hits)->toBe(0);
  $playback->update(55 / 120);
  expect($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('exit')
    ->and($playback->getFlashStepEchoes())->toHaveCount(1)
    ->and($hits)->toBe(1);
  $playback->cancel();
  expect($playback->getFlashStepEchoes())->toBe([])
    ->and($playback->getTravelOffset()->x)->toEqual(0)
    ->and($hits)->toBe(1);
})->with([90, 480]);

it('plays a target effect across flash-step return and settle without extending the movement', function () {
  $timing = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2, overlapEffectTail: true);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('fixture.png', columns: 4, frames: [1],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0], exitFrames: [2], guardFrame: 3);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[0, 0], [300, 0]], 300, 0, 1, 600, 900);
  $effect = new CompiledEffectTimeline('flash', '', fps: 24, cueSchedule: [
    ['id' => 'contact', 'type' => 'applyEffect', 'frame' => 0, 'payload' => []],
    ['id' => 'flash', 'type' => 'flash', 'frame' => 0, 'payload' => ['durationFrames' => 24]],
  ], defaults: ['lengthFrames' => 24]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .5, .1, .1),
    target: $effect, travel: $travel, actionPoseOverride: $pose, flashStep: $timing);
  expect($plan->phases['return'])->toBe(['start' => 165, 'length' => 15])
    ->and($plan->phases['finish'])->toBe(['start' => 180, 'length' => 35])
    ->and($plan->phases['effect-tail'])->toBe(['start' => 215, 'length' => 20]);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [], BattlePoseRole::ATTACK,
    function () use (&$hits): void { $hits++; }, static fn() => null);
  $playback->begin();
  $playback->update(115 / 120);
  expect($hits)->toBe(1)->and(array_column($playback->getActiveSegments(), 'layer'))->toBe(['flash']);
  $playback->update(55 / 120);
  expect($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('exit')
    ->and($playback->getTravelOffset()->x)->toEqualWithDelta(200.0, .001)
    ->and(array_column($playback->getActiveSegments(), 'layer'))->toBe(['flash']);
  $playback->update(45 / 120);
  expect($playback->getTravelOffset()->x)->toBe(0.0)
    ->and($playback->getBoundActionPose($actor, BattlePoseRole::ATTACK))->toBeNull()
    ->and(array_column($playback->getActiveSegments(), 'layer'))->toBe(['flash']);
  $playback->update(21 / 120);
  expect($playback->isCompleted)->toBeTrue()->and($hits)->toBe(1)
    ->and($playback->getActiveSegments())->toBe([]);
});

it('holds the planted flash-step pose for its authored frame at a late impact', function (bool $overlapEffectTail) {
  $timing = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2,
    overlapEffectTail: $overlapEffectTail, placeTransitOnPoseKeys: true);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('fixture.png', columns: 3, frames: [1],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0], exitFrames: [2]);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[0, 0], [300, 0]], 300, 0, 1, 600, 900);
  $effect = new CompiledEffectTimeline('flash', '', fps: 24,
    cueSchedule: $overlapEffectTail ? [['id' => 'contact', 'type' => 'applyEffect', 'frame' => 16, 'payload' => []]] : [],
    defaults: ['lengthFrames' => $overlapEffectTail ? 24 : 16]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .5, .1, .1),
    target: $effect, travel: $travel, actionPoseOverride: $pose, flashStep: $timing,
    targetImpactSeconds: $overlapEffectTail ? null : 16 / 24);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [], BattlePoseRole::ATTACK,
    function () use (&$hits): void { $hits++; }, static fn() => null);

  $playback->begin();
  $playback->update(194 / 120);
  expect($hits)->toBe(0);
  $playback->update(1 / 120);
  expect($plan->impactFrame)->toBe(195)
    ->and($hits)->toBe(1)
    ->and($playback->getTravelOffset()->x)->toEqual(300.0)
    ->and($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('main');
  $playback->update(4 / 120);
  expect($playback->getTravelOffset()->x)->toEqual(300.0)
    ->and($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('main');
  $playback->update(1 / 120);
  expect($plan->phases['return']['start'])->toBe(200)
    ->and($playback->getPoseSequence($actor, BattlePoseRole::ATTACK)->value)->toBe('exit');
  $playback->update(1);
  expect($playback->getTravelOffset()->x)->toEqual(0.0)->and($hits)->toBe(1);
})->with(['overlapping effect tail' => [true], 'impact at effect end' => [false]]);

it('holds each flash-step transit key at an interior route sample in both directions', function () {
  $timing = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2, placeTransitOnPoseKeys: true);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('fixture.png', columns: 4, frames: [3],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0, 1, 2], exitFrames: [2, 1, 0]);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[0, 0], [400, 0]], 400, 0, 1, 600, 900);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .5, .1, .1),
    travel: $travel, actionPoseOverride: $pose, flashStep: $timing);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $playback = new BattleCommandPlayback($plan, $actor, [], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $playback->begin();
  $previous = 0;
  foreach ([99 => 0, 100 => 100, 104 => 100, 105 => 200, 109 => 200, 110 => 300, 114 => 300, 115 => 400,
    164 => 400, 165 => 300, 169 => 300, 170 => 200, 174 => 200, 175 => 100, 179 => 100, 180 => 0] as $tick => $x) {
    $playback->update(($tick - $previous) / 120);
    expect($playback->getTravelOffset()->x)->toEqualWithDelta($x, .001);
    $previous = $tick;
  }
});

it('resolves once between target effects and reaction even when updates cross every stage', function () {
  $events = [];
  $playback = commandPlaybackFixture(resolve: function () use (&$events) { $events[] = 'impact'; },
    present: function (array $cue) use (&$events) {
      if ($cue['type'] === 'commandPhase') { $events[] = $cue['payload']['phase']; }
    });
  $playback->begin();
  $playback->begin();
  $playback->update(5);
  $playback->update(5);
  expect($events)->toBe(['advance', 'announce', 'source', 'target', 'impact', 'reaction', 'return', 'finish'])
    ->and($playback->isCompleted)->toBeTrue()->and($playback->getAdvanceFraction())->toBe(0.0);
});

it('captures once at release and resolves a timed flight at the path distance boundary', function (float $distance) {
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary(__DIR__ . '/../Fixtures/Renderer'))->compile('timed-flight', [
    'fps' => 120, 'lengthFrames' => 100, 'restFrame' => 82, 'flightTiming' => ['track' => 'arrow', 'speed' => 1],
    'tracks' => [['id' => 'arrow', 'type' => 'image', 'asset' => 'graphical-canvas/synthetic-320x180.png', 'anchor' => 'caster',
      'attachmentPoint' => 'launch', 'detachFrame' => 10, 'flight' => ['route' => 'straight', 'arrivalFrame' => 82],
      'keyframes' => [['frame' => 10, 'duration' => 85]]]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 82],
      ['id' => 'strike', 'type' => 'playSound', 'frame' => 82, 'payload' => ['asset' => 'strike.wav']]],
  ], true);
  $trace = [];
  $resolve = static function () use (&$trace): void { $trace[] = 'impact'; };
  $present = static function (array $cue) use (&$trace): void {
    if ($cue['id'] === 'strike') { $trace[] = 'strike'; }
  };
  $playback = commandPlaybackFixture(target: $effect, resolve: $resolve, present: $present);
  $playback->bindPosePointCapture(static function ($sample) use ($playback, $distance, &$trace): array {
    $trace[] = $sample->session->currentFrame;
    return [spl_object_id($playback->actor) => [
      'path' => new \Ichiloto\Engine\Battle\Presentation\BattlePresentationPath([[0, 0], [$distance, 0]]),
    ]];
  }, arenaWidth: 1000);
  $playback->begin();
  $release = $playback->plan->flightTiming['release'];
  $elapsedAtImpact = $release / BattleCommandTimeline::FPS + $distance / 1000;
  $playback->update($elapsedAtImpact - .001);
  expect($trace)->toBe([$release]);
  $playback->update(.001);
  expect($trace)->toBe([$release, 'impact', 'strike'])
    ->and($playback->session->currentFrame)->toBe($playback->plan->flightTiming['arrival']);
  $playback->update(5);
  expect($trace)->toBe([$release, 'impact', 'strike'])->and($playback->isCompleted)->toBeTrue();

  $fallback = commandPlaybackFixture(target: $effect);
  $fallback->bindPosePointCapture(static fn(): array => [], arenaWidth: 1000);
  $fallback->begin();
  $fallback->update(5);
  expect($fallback->presentationFailure?->getMessage())->toBe('The timed battle flight has no captured path.')
    ->and($fallback->isCompleted)->toBeTrue()
    ->and($fallback->getDurationSeconds())->toBe($fallback->session->timing->durationSeconds);
})->with([100.0, 350.0, 1300.0]);

it('keeps a shortened flight from starting the return route during the caster recovery', function () {
  $path = new \Ichiloto\Engine\Battle\Presentation\BattlePresentationPath([[0, 0], [100, 0]]);
  $clock = new \Ichiloto\Engine\Battle\Presentation\BattleFlightClock(30, 150, $path, 1000, 1,
    returnFrame: 180, poseEndFrame: 144);
  expect($clock->getElapsedSeconds(150 / 120))->toEqualWithDelta(.35, 1e-12)
    ->and($clock->getElapsedSeconds(180 / 120))->toEqualWithDelta(1.2, 1e-12)
    ->and($clock->getAuthoredSeconds(1.19))->toEqualWithDelta(179 / 120, 1e-12)
    ->and($clock->getAuthoredSeconds(1.2))->toEqualWithDelta(180 / 120, 1e-12)
    ->and($clock->getElapsedSeconds(192 / 120))->toEqualWithDelta(1.3, 1e-12);
});

it('preserves authored effect cadence and target cue impact instead of the source cue', function () {
  $effect = new CompiledEffectTimeline('test', '', fps: 5, playbackSegments: [[
    'startFrame' => 0, 'endFrame' => 1, 'layer' => 'image',
    'drawCommands' => [['trackId' => 'spark', 'assetId' => 'spark.png', 'payload' => []]],
  ]], cueSchedule: [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 2, 'payload' => []]],
    defaults: ['lengthFrames' => 4]);
  $plan = commandPlaybackFixture($effect, $effect)->plan;
  expect($plan->phases['source']['length'])->toBe(96)->and($plan->phases['target']['length'])->toBe(96)
    ->and($plan->timeline->playbackSegments[0]['endFrame'])->toBe($plan->phases['source']['start'] + 47)
    ->and(array_find($plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'])
    ->toBe($plan->phases['target']['start'] + 48);
});

it('spreads paced source and target tracks over their owning phase and resolves only once', function (float $speed, bool $reduced) {
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary(''))->compile('phase-cadence', [
    'lengthFrames' => 5, 'restFrame' => 2, 'cadence' => 'battle_phase',
    'tracks' => [['id' => 'stroke', 'type' => 'glyph', 'anchor' => 'target',
      'keyframes' => array_map(static fn(int $frame): array => ['frame' => $frame, 'content' => (string)$frame], range(0, 4))]],
    'cues' => [['id' => 'sound', 'frame' => 2, 'type' => 'playSound', 'payload' => ['sound' => 'test']],
      ['id' => 'hit', 'frame' => 3, 'type' => 'applyEffect']],
    'effectTiming' => ['mode' => 'cue', 'cueId' => 'hit'],
  ], true, \Ichiloto\Engine\Animations\Timelines\EffectPresentation::TERMINAL);
  $timings = new BattleTurnTimings(.1, .1, .173 / $speed, .72 / $speed, .1, .1, .1);
  $plan = new BattleCommandTimeline($timings, $effect, $effect);
  foreach (['source' => $timings->actionAnimation, 'target' => $timings->effectAnimation] as $phase => $duration) {
    $start = $plan->phases[$phase]['start'];
    expect($plan->phases[$phase]['length'])->toBe((int)ceil($duration * 120 - 1e-9))
      ->and($plan->restFrames[$phase])->toBe($start + (int)ceil($duration * 2 / 5 * 120 - 1e-9));
    for ($tick = 0; $tick < $plan->phases[$phase]['length']; $tick++) {
      $segments = array_filter($plan->timeline->playbackSegments, static fn(array $segment): bool =>
        $segment['startFrame'] <= $start + $tick && $start + $tick <= $segment['endFrame']);
      expect($segments)->toHaveCount(1);
    }
  }
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = $sounds = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    static function () use (&$hits): void { $hits++; },
    static function (array $cue) use (&$sounds): void { if ($cue['type'] === 'playSound') { $sounds++; } });
  $impact = $plan->phases['target']['start'] + (int)ceil($timings->effectAnimation * 3 / 5 * 120 - 1e-9);
  $playback->update(($impact - 1) / 120);
  expect($hits)->toBe(0);
  $active = $playback->getActiveSegments($reduced);
  expect($active)->not->toBeEmpty();
  if ($reduced) { expect($active[0]['drawCommands'][0]['content'])->toBe('2'); }
  $playback->update(1 / 120);
  expect($hits)->toBe(1);
  $playback->update(10);
  $playback->update(10);
  expect($hits)->toBe(1)->and($sounds)->toBe(2)->and($playback->isCompleted)->toBeTrue();
})->with([.5, 1.0, 4.0])->with([false, true]);

it('keeps adjacent effect frames exclusive at every supported cadence', function (int $fps) {
  $effect = new CompiledEffectTimeline('cadence', '', fps: $fps, playbackSegments: array_map(
    static fn(int $frame): array => ['startFrame' => $frame, 'endFrame' => $frame, 'layer' => 'image',
      'drawCommands' => [['trackId' => 'art', 'payload' => ['sourceFrame' => $frame]]]], range(0, 6)),
    defaults: ['lengthFrames' => 7, 'restFrame' => 3]);
  $playback = commandPlaybackFixture($effect, $effect);
  foreach (['source', 'target'] as $phase) {
    $start = $playback->plan->phases[$phase]['start'];
    $length = $playback->plan->phases[$phase]['length'];
    for ($tick = 0; $tick < $length; $tick++) {
      $segments = $playback->session->getActiveSegments($start + $tick);
      expect($segments)->toHaveCount(1)
        ->and($segments[0]['drawCommands'][0]['payload']['sourceFrame'])
        ->toBe(min(6, intdiv($tick * $fps, BattleCommandTimeline::FPS)));
    }
    $rest = $playback->session->getActiveSegments($playback->plan->restFrames[$phase]);
    expect($rest)->toHaveCount(1)->and($rest[0]['drawCommands'][0]['payload']['sourceFrame'])->toBe(3);
  }
})->with(range(1, 120));

it('never fires non-divisor cadence impact or sound cues before their authored boundary', function (bool $explicitFrame) {
  $effect = new CompiledEffectTimeline('cadence-cues', '', fps: 48,
    cueSchedule: [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 1, 'payload' => []],
      ['id' => 'sound', 'type' => 'playSound', 'frame' => 1, 'payload' => []]],
    defaults: ['lengthFrames' => 7, 'effectTiming' => $explicitFrame
      ? ['mode' => 'frame', 'frame' => 1] : ['mode' => 'cue', 'cueId' => 'hit']]);
  $hits = 0;
  $cues = [];
  $playback = commandPlaybackFixture(target: $effect, resolve: function () use (&$hits) { $hits++; },
    present: function (array $cue) use (&$cues) {
      if ($cue['type'] === 'playSound') { $cues[] = $cue; }
    });
  $start = $playback->plan->phases['target']['start'];
  $playback->update(($start + 2) / BattleCommandTimeline::FPS);
  expect($hits)->toBe(0)->and($cues)->toBeEmpty();
  $playback->update(1 / BattleCommandTimeline::FPS);
  expect($hits)->toBe(1)->and($cues)->toHaveCount(1)->and($cues[0]['frame'])->toBe($start + 3);
  $playback->update(10);
  expect($hits)->toBe(1)->and($cues)->toHaveCount(1)->and($playback->isCompleted)->toBeTrue();
})->with([false, true]);

it('plays a staged flash step entirely on the target clock with shared release and impact boundaries', function (string $mode) {
  $terminal = $mode === 'terminal';
  $moving = $mode === 'graphical';
  $step = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 77, 7, 63, 8, 13, 2, useTargetTimelineClock: true);
  $effect = new CompiledEffectTimeline('staged-step', '', fps: 24, defaults: [
    'lengthFrames' => 168, 'effectTiming' => ['mode' => 'arena', 'frame' => 129],
    ...($terminal ? [] : ['stage' => [
      'canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 0, 'restoreFrame' => 118,
      'camera' => [['id' => 'wide', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]],
    ]]),
  ]);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('fixture.png', columns: 4, frames: [1],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0], exitFrames: [2], guardFrame: 3);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[0, 0], [300, 0]], 200, 0, 1, 600, 900);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.2, .3, .4, .5, .6, .7, .8), target: $effect,
    travel: $moving ? $travel : null, actionPoseOverride: $terminal ? null : $pose, flashStep: $moving ? $step : null,
    targetClockFlashStep: $step);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $role = BattlePoseRole::ATTACK;
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [], $role,
    function () use (&$hits): void { $hits++; }, static fn() => null);
  expect($plan->timeline->defaults['lengthFrames'])->toBe(840)
    ->and($plan->getCommandFrameForAuthoredFrame('target', 129))->toBe(645)
    ->and($plan->getAuthoredFrameAtCommandFrame('target', 839))->toBe(167)
    ->and($plan->getCinematicReturnFrames())->toBe($terminal ? [] : [590]);
  foreach ([0 => 'guard', 385 => 'advance', 420 => 'target', 590 => 'target',
    645 => 'target', 734 => 'target', 735 => 'return', 775 => 'idle', 839 => 'idle'] as $frame => $phase) {
    $sample = $playback->createPresentationSample($frame);
    expect($sample->getFlashStepPhase())->toBe($phase);
    if (!$moving) { expect($sample->getAdvanceFraction())->toBe(0.0); }
  }
  if ($moving) {
    expect($playback->createPresentationSample(590)->getTravelOffset()->x)->toEqual(300.0)
      ->and($playback->createPresentationSample(645)->getPoseSequence($actor, $role)->value)->toBe('main')
      ->and($playback->createPresentationSample(735)->getPoseSequence($actor, $role)->value)->toBe('exit')
      ->and($playback->createPresentationSample(775)->getTravelOffset()->x)->toEqual(0.0)
      ->and($playback->createPresentationSample(775)->getPoseRole($actor))->toBe(BattlePoseRole::IDLE);
  }
  $playback->begin();
  $playback->update(644 / 120);
  expect($hits)->toBe(0);
  $playback->update(1 / 120);
  expect($hits)->toBe(1)->and($playback->isCompleted)->toBeFalse();
  $playback->update(195 / 120);
  expect($hits)->toBe(1)->and($playback->isCompleted)->toBeTrue();
})->with(['graphical', 'reduced', 'terminal']);

it('checks recorded hit feedback against the staged actor return boundary', function (int $lastFrame) {
  $step = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 77, 7, 63, 8, 13, 0,
    useTargetTimelineClock: true);
  $effect = new CompiledEffectTimeline('staged-hit-feedback', '', fps: 24, defaults: [
    'lengthFrames' => 168, 'effectTiming' => ['mode' => 'arena', 'frame' => 129],
    'hitFeedbackFrames' => [129, $lastFrame],
  ]);
  $build = static fn() => new BattleCommandTimeline(new BattleTurnTimings(.2, .3, .4, .5, .6, .7, .8),
    target: $effect, targetClockFlashStep: $step);
  if ($lastFrame === 146) {
    expect($build()->hitFeedbackFrames)->toBe([645, 730]);
  } else {
    expect($build)->toThrow(InvalidArgumentException::class, 'finish before return');
  }
})->with([146, 147]);

it('honors authored speed for exclusive effect frames and preserves skipped rest art', function (int $fps, float $speed) {
  $effect = new CompiledEffectTimeline('speed', '', fps: $fps, playbackSegments: array_map(
    static fn(int $frame): array => ['startFrame' => $frame, 'endFrame' => $frame, 'layer' => 'image',
      'drawCommands' => [['trackId' => 'art', 'payload' => ['sourceFrame' => $frame]]]], range(0, 6)),
    defaults: ['lengthFrames' => 7, 'restFrame' => 3, 'playback' => ['defaultSpeed' => $speed, 'loop' => true]]);
  $playback = commandPlaybackFixture($effect, $effect);
  $previous = 0;
  foreach (['source', 'target'] as $phase) {
    $start = $playback->plan->phases[$phase]['start'];
    $length = (int)ceil(7 / ($fps * $speed) * BattleCommandTimeline::FPS);
    expect($playback->plan->phases[$phase]['length'])->toBe($length);
    for ($tick = 0; $tick < $length; $tick++) {
      $at = $start + $tick;
      $playback->update(($at - $previous) / BattleCommandTimeline::FPS);
      $previous = $at;
      $normal = $playback->getActiveSegments();
      $frame = (int)floor($tick * $fps * $speed / BattleCommandTimeline::FPS + 1e-12);
      expect($playback->phase)->toBe($phase)->and($normal)->toHaveCount(1)
        ->and($normal[0]['drawCommands'][0]['payload']['sourceFrame'])->toBe($frame);
      $calm = $playback->getActiveSegments(true);
      expect($calm)->toHaveCount(1)->and($calm[0]['drawCommands'][0]['payload']['sourceFrame'])->toBe(3)
        ->and($calm[0]['drawCommands'][0]['trackId'])->toBe($phase . '-art')
        ->and($calm[0]['drawCommands'][0]['payload']['anchor'])->toBe($phase === 'source' ? 'caster' : 'target')
        ->and($playback->session->currentFrame)->toBe($at);
    }
  }
  $playback->update(10);
  expect($playback->isCompleted)->toBeTrue()->and($playback->getActiveSegments(true))->toBeEmpty();
})->with([[48, .5], [48, 1.25], [120, 4.0], [7, 1.4], [24, 1.0]]);

it('scales impact and cue durations together without letting source cues resolve gameplay', function (bool $explicitFrame) {
  $effect = new CompiledEffectTimeline('speed-cues', '', fps: 48, cueSchedule: [
    ['id' => 'hit', 'type' => 'applyEffect', 'frame' => 1, 'payload' => []],
    ['id' => 'sound', 'type' => 'playSound', 'frame' => 1, 'payload' => []],
    ['id' => 'flash', 'type' => 'flash', 'frame' => 1, 'payload' => ['durationFrames' => 1]],
    ['id' => 'shake', 'type' => 'shake', 'frame' => 3, 'payload' => ['duration' => 1]],
  ], defaults: ['lengthFrames' => 7, 'playback' => ['defaultSpeed' => 2.0],
    'effectTiming' => $explicitFrame ? ['mode' => 'frame', 'frame' => 1] : ['mode' => 'cue', 'cueId' => 'hit']]);
  $hits = 0;
  $cues = [];
  $playback = commandPlaybackFixture($effect, $effect, resolve: function () use (&$hits) { $hits++; },
    present: function (array $cue) use (&$cues) { if ($cue['type'] === 'playSound') { $cues[] = $cue; } });
  $start = $playback->plan->phases['target']['start'];
  $playback->update(($start + 1) / BattleCommandTimeline::FPS);
  expect($hits)->toBe(0)->and($cues)->toHaveCount(1);
  $playback->update(1 / BattleCommandTimeline::FPS);
  expect($hits)->toBe(1)->and($cues)->toHaveCount(2)->and($cues[1]['frame'])->toBe($start + 2);
  $segments = array_values(array_filter($playback->plan->timeline->playbackSegments,
    static fn(array $segment): bool => $segment['startFrame'] >= $start));
  expect(array_column($segments, 'startFrame'))->toBe([$start + 2, $start + 4])
    ->and(array_column($segments, 'endFrame'))->toBe([$start + 2, $start + 4]);
  $playback->pause();
  $playback->update(5);
  expect($hits)->toBe(1)->and($cues)->toHaveCount(2);
  $playback->resume();
  $playback->update(10);
  expect($hits)->toBe(1)->and($cues)->toHaveCount(2)->and($playback->isCompleted)->toBeTrue();
})->with([false, true]);

it('samples terminal fallback at its own authored speed while target graphics finish earlier', function () {
  $image = new CompiledEffectTimeline('fast-image', '', fps: 12, playbackSegments: [[
    'startFrame' => 0, 'endFrame' => 1, 'layer' => 'image', 'drawCommands' => [],
  ]], defaults: ['lengthFrames' => 2, 'playback' => ['defaultSpeed' => 2.0]]);
  $terminal = new CompiledEffectTimeline('slow-terminal', '', fps: 12, playbackSegments: array_map(
    static fn(int $frame): array => ['startFrame' => $frame, 'endFrame' => $frame, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'glyph', 'content' => strval($frame)]]], range(0, 3)),
    defaults: ['lengthFrames' => 4, 'restFrame' => 2, 'playback' => ['defaultSpeed' => .5]]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $image, terminalTarget: $terminal);
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    function () use (&$hits) { $hits++; }, static fn() => null);
  expect($plan->phases['target']['length'])->toBe(80);
  $previous = 0;
  foreach ([0 => '0', 19 => '0', 20 => '1', 59 => '2', 60 => '3', 79 => '3'] as $tick => $glyph) {
    $at = $plan->phases['target']['start'] + $tick;
    $playback->update(($at - $previous) / BattleCommandTimeline::FPS);
    $previous = $at;
    $normal = array_values(array_filter($playback->getActiveSegments(false, true),
      static fn(array $segment): bool => $segment['layer'] === 'glyph'));
    $calm = array_values(array_filter($playback->getActiveSegments(true, true),
      static fn(array $segment): bool => $segment['layer'] === 'glyph'));
    expect($normal)->toHaveCount(1)->and($normal[0]['drawCommands'][0]['content'])->toBe($glyph)
      ->and($calm)->toHaveCount(1)->and($calm[0]['drawCommands'][0]['content'])->toBe('2')->and($hits)->toBe(0);
  }
  $playback->update(10);
  expect($hits)->toBe(1)->and($playback->isCompleted)->toBeTrue();
});

it('keeps a reduced-motion Terminal impact glyph within its authored visibility window', function (bool $fallback) {
  $impact = ['mode' => 'frame', 'frame' => 4];
  $terminal = new CompiledEffectTimeline('terminal-impact', '', fps: 12, playbackSegments: [
    ['startFrame' => 0, 'endFrame' => 0, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'charge', 'content' => ',']]],
    ['startFrame' => 1, 'endFrame' => 2, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'charge', 'content' => '.']]],
    ['startFrame' => 3, 'endFrame' => 3, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'charge', 'content' => ':', 'visible' => false]]],
    ['startFrame' => 4, 'endFrame' => 5, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'contact', 'content' => '*']]],
  ], defaults: ['lengthFrames' => 8, 'restFrame' => 4, 'effectTiming' => $impact]);
  $target = $fallback
    ? new CompiledEffectTimeline('graphical-impact', '', fps: 12,
      defaults: ['lengthFrames' => 8, 'effectTiming' => $impact])
    : $terminal;
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $target, terminalTarget: $fallback ? $terminal : null);
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    function () use (&$hits) { $hits++; }, static fn() => null);
  $last = 0;
  foreach ([0 => [['.'], 0], 19 => [['.'], 0], 29 => [['.'], 0], 30 => [[], 0],
    39 => [[], 0], 40 => [['*'], 1], 59 => [['*'], 1], 60 => [[], 1]] as $tick => [$glyphs, $outcomes]) {
    $at = $plan->phases['target']['start'] + $tick;
    $playback->update(($at - $last) / BattleCommandTimeline::FPS);
    $last = $at;
    $content = array_map(static fn(array $segment): string => $segment['drawCommands'][0]['content'],
      $playback->getActiveSegments(true, true));
    expect($content)->toBe($glyphs)->and($hits)->toBe($outcomes);
  }
})->with([false, true]);

it('dispatches every fast authored cue once even when multiple frames collapse onto one command tick', function () {
  $effect = new CompiledEffectTimeline('fast-cues', '', fps: 120,
    cueSchedule: array_map(static fn(int $frame): array => ['id' => 'sound-' . $frame,
      'type' => 'playSound', 'frame' => $frame, 'payload' => []], range(0, 6)),
    defaults: ['lengthFrames' => 7, 'playback' => ['defaultSpeed' => 10.0],
      'effectTiming' => ['mode' => 'frame', 'frame' => 3]]);
  $hits = 0;
  $cues = [];
  $playback = commandPlaybackFixture($effect, $effect, resolve: function () use (&$hits) { $hits++; },
    present: function (array $cue) use (&$cues) { if ($cue['type'] === 'playSound') { $cues[] = $cue['id']; } });
  expect($playback->plan->phases['source']['length'])->toBe(1)
    ->and($playback->plan->phases['target']['length'])->toBe(1);
  $playback->update(10);
  $playback->update(10);
  expect($cues)->toBe([...array_map(static fn(int $frame): string => 'sound-' . $frame, range(0, 6)),
    ...array_map(static fn(int $frame): string => 'sound-' . $frame, range(0, 6))])
    ->and($hits)->toBe(1)->and($playback->isCompleted)->toBeTrue();
});

it('rejects an invalid authored source or target speed before gameplay starts', function (bool $source) {
  $effect = new CompiledEffectTimeline('invalid-speed', '', defaults: ['playback' => ['defaultSpeed' => INF]]);
  expect(fn() => commandPlaybackFixture($source ? $effect : null, $source ? null : $effect))
    ->toThrow(InvalidArgumentException::class, 'Effect playback speed must be finite.');
})->with([false, true]);

it('preserves real authored summon speed without scaling its independently timed title and transitions', function () {
  $definition = SummonCutsceneDefinition::fromArrays([
    'id' => 'paced-summon', 'name' => 'Paced summon', 'playback' => ['defaultSpeed' => 2.0],
    'transitionIn' => ['type' => 'fadeToBlack', 'durationMs' => 600],
    'transitionOut' => ['type' => 'fadeFromBlack', 'durationMs' => 300],
    'effectTiming' => ['mode' => 'frame', 'frame' => 2],
  ], ['fps' => 48, 'lengthFrames' => 7, 'tracks' => [], 'cues' => []]);
  $effect = new SummonCutsceneCompiler()->compile($definition);
  $plan = commandPlaybackFixture(target: $effect)->plan;
  expect($plan->summon)->toBe($effect)->and($plan->phases['target']['length'])->toBe(9)
    ->and($plan->phases['summon-in']['length'])->toBe(72)
    ->and($plan->phases['summon-title']['length'])->toBe(96)
    ->and($plan->phases['summon-out']['length'])->toBe(36)
    ->and(array_find($plan->timeline->cueSchedule, fn(array $cue): bool => $cue['type'] === 'commandImpact')['frame'])
    ->toBe($plan->phases['target']['start'] + 3);
});

it('retimes cue durations by their absolute boundaries rather than adding rounded durations', function () {
  $effect = new CompiledEffectTimeline('cadence-cue-duration', '', fps: 48, cueSchedule: [
    ['id' => 'flash', 'type' => 'flash', 'frame' => 1, 'payload' => ['durationFrames' => 1]],
    ['id' => 'shake', 'type' => 'shake', 'frame' => 3, 'payload' => ['duration' => 1]],
  ], defaults: ['lengthFrames' => 7]);
  $plan = commandPlaybackFixture(target: $effect)->plan;
  $start = $plan->phases['target']['start'];
  expect(array_column($plan->timeline->playbackSegments, 'startFrame'))->toBe([$start + 3, $start + 8])
    ->and(array_column($plan->timeline->playbackSegments, 'endFrame'))->toBe([$start + 4, $start + 9]);
  $flash = array_find($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['id'] === 'flash');
  expect($flash['payload']['durationFrames'])->toBe(2);
});

it('finishes longer terminal target playback without duplicating resolution or changing explicit impact cues', function (bool $reduced, bool $explicitImpact) {
  $target = new CompiledEffectTimeline('short-image', '', fps: 12, playbackSegments: [[
    'startFrame' => 0, 'endFrame' => 7, 'layer' => 'image',
    'drawCommands' => [['trackId' => 'art', 'assetId' => 'art.png', 'payload' => []]],
  ]], cueSchedule: $explicitImpact ? [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 3, 'payload' => []]] : [],
    defaults: ['lengthFrames' => 8, 'restFrame' => 3]);
  $terminal = LegacyAnimationTimeline::compile(new Animation(7, 'Long terminal treatment', maxFrames: 16,
    frames: [new AnimationFrame(1, [new AnimationCell('/', 0, 0)]),
      new AnimationFrame(9, [new AnimationCell('\\', 0, 0)]),
      new AnimationFrame(16, [new AnimationCell('\\', 0, 0)])]), 10);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $target, terminalTarget: $terminal);
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  $resolved = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    function () use (&$resolved) { $resolved++; }, static fn() => null);
  expect($plan->phases['target']['length'])->toBe(192)
    ->and(array_find($plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'])
    ->toBe($plan->phases['target']['start'] + ($explicitImpact ? 30 : 192));
  $previous = 0;
  foreach ([0 => '/', 8 => '\\', 15 => '\\'] as $frame => $symbol) {
    $wanted = $plan->phases['target']['start'] + $frame * 12;
    $playback->update(($wanted - $previous) / 120);
    $previous = $wanted;
    $glyphs = array_values(array_filter($playback->getActiveSegments($reduced, true),
      static fn(array $segment): bool => $segment['layer'] === 'glyph'));
    expect($playback->phase)->toBe('target')->and($glyphs)->toHaveCount(1)
      ->and($glyphs[0]['drawCommands'][0]['content'])->toBe($reduced ? '\\' : $symbol)
      ->and(array_column($playback->getActiveSegments($reduced), 'layer'))->not->toContain('glyph')
      ->and($resolved)->toBe($explicitImpact && $frame > 0 ? 1 : 0);
  }
  $playback->update(10);
  $playback->update(10);
  expect($resolved)->toBe(1)->and($playback->isCompleted)->toBeTrue();
})->with([false, true])->with([false, true]);

it('does not extend target pacing for a superseded legacy terminal treatment', function () {
  $target = new CompiledEffectTimeline('shared-glyph', '', fps: 12, playbackSegments: [[
    'startFrame' => 0, 'endFrame' => 7, 'layer' => 'glyph',
    'drawCommands' => [['trackId' => 'shared', 'content' => '*', 'payload' => []]],
  ]], defaults: ['lengthFrames' => 8]);
  $terminal = LegacyAnimationTimeline::compile(new Animation(7, 'Unused legacy', maxFrames: 16));
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $target, terminalTarget: $terminal);
  expect($plan->terminalTarget)->toBeNull()->and($plan->phases['target']['length'])->toBe(80);
});

it('honors explicit summon frame and end policies without letting applyEffect override them', function (array $timing, int $offset) {
  $effect = new CompiledEffectTimeline('summon', '', fps: 10,
    cueSchedule: [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 0, 'payload' => []]],
    defaults: ['lengthFrames' => 4, 'effectTiming' => $timing]);
  $plan = commandPlaybackFixture(target: $effect)->plan;
  expect(array_find($plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'])
    ->toBe($plan->phases['target']['start'] + $offset);
})->with([[['mode' => 'frame', 'frame' => 2], 24], [['mode' => 'end'], 48], [['mode' => 'cue', 'cueId' => 'hit'], 0]]);

it('pauses the playhead and abandons pre-impact commands without executing gameplay', function () {
  $resolved = 0;
  $playback = commandPlaybackFixture(resolve: function () use (&$resolved) { $resolved++; });
  $playback->begin();
  $playback->update(.05);
  $frame = $playback->session->currentFrame;
  $playback->pause();
  $playback->update(10);
  expect($playback->session->currentFrame)->toBe($frame)->and($resolved)->toBe(0);
  $playback->resume();
  $playback->update(.05);
  expect($playback->session->currentFrame)->toBeGreaterThan($frame);
  $playback->cancel();
  $playback->update(10);
  expect($resolved)->toBe(0)->and($playback->getAdvanceFraction())->toBe(0.0);
});

it('does not lose gameplay resolution or later cues when a presentation callback fails', function () {
  $resolved = 0;
  $events = [];
  $playback = commandPlaybackFixture(resolve: function () use (&$resolved) { $resolved++; },
    present: function (array $cue) use (&$events) {
      if ($cue['type'] !== 'commandPhase') { return; }
      $events[] = $cue['payload']['phase'];
      if ($cue['payload']['phase'] === 'source') { throw new RuntimeException('Image unavailable'); }
    });
  $playback->update(5);
  expect($resolved)->toBe(1)->and($events)->toContain('reaction', 'return', 'finish')
    ->and($playback->presentationFailure?->getMessage())->toBe('Image unavailable');
});

it('propagates gameplay failures without retrying the outcome', function () {
  $resolved = 0;
  $playback = commandPlaybackFixture(resolve: function () use (&$resolved) {
    $resolved++; throw new RuntimeException('Gameplay failed');
  });
  expect(fn() => $playback->update(5))->toThrow(RuntimeException::class, 'Gameplay failed');
  $playback->update(5);
  expect($resolved)->toBe(1);
});

it('imports legacy cells, blank frames, sound and flash duration into the shared session', function () {
  $animation = new Animation(1, 'Spark', maxFrames: 2,
    frames: [new AnimationFrame(1, [new AnimationCell('*', -1, 0, 'red')])],
    cues: [1 => new AnimationCue(soundEffect: 'hit', flashColor: 'red', flashDurationFrames: 4)]);
  $timeline = LegacyAnimationTimeline::compile($animation, 10);
  expect($timeline->fps)->toBe(10)->and($timeline->defaults['lengthFrames'])->toBe(4)
    ->and($timeline->playbackSegments[0]['drawCommands'][0]['position'])->toBe(['x' => -1, 'y' => 0])
    ->and($timeline->cueSchedule[0]['payload']['sound'])->toBe('hit');
  expect(LegacyAnimationTimeline::compile(new Animation(2, 'Empty'))->defaults['lengthFrames'])->toBe(1);
});

it('rejects invalid pacing before starting a battle command', function () {
  expect(fn() => new BattleCommandTimeline(new BattleTurnTimings(INF, 0, 0, 0, 0, 0, 0)))
    ->toThrow(InvalidArgumentException::class);
});

it('imports paced legacy frames without rounding their cadence and retains blank slots and flash tails', function (float $seconds) {
  $animation = new Animation(1, 'Paced cells', maxFrames: 5,
    frames: [new AnimationFrame(1, [new AnimationCell('a', 0, 0, 'red')]),
      new AnimationFrame(3, [new AnimationCell('b', 0, 0, 'blue')])],
    cues: [3 => new AnimationCue(soundEffect: 'hit', flashColor: 'red', flashDurationFrames: 4)]);
  $timeline = LegacyAnimationTimeline::compile($animation, BattleCommandTimeline::FPS, secondsPerFrame: $seconds);
  $boundary = static fn(int $frame): int => (int)ceil($frame * $seconds * BattleCommandTimeline::FPS - 1e-9);
  expect($timeline->defaults['lengthFrames'])->toBe($boundary(6))
    ->and($timeline->playbackSegments[0]['startFrame'])->toBe(0)
    ->and($timeline->playbackSegments[0]['endFrame'])->toBe($boundary(1) - 1)
    ->and($timeline->playbackSegments[1]['startFrame'])->toBe($boundary(2))
    ->and($timeline->playbackSegments[1]['endFrame'])->toBe($boundary(3) - 1)
    ->and($timeline->playbackSegments[2]['endFrame'])->toBe($boundary(6) - 1)
    ->and($timeline->cueSchedule[0]['frame'])->toBe($boundary(2));
  $playback = commandPlaybackFixture(target: $timeline);
  $start = $playback->plan->phases['target']['start'];
  expect($playback->plan->phases['target']['length'])->toBe($boundary(6))
    ->and($playback->session->getActiveSegments($start + $boundary(1)))->toBeEmpty()
    ->and($playback->session->getActiveSegments($start + $boundary(2)))->toHaveCount(2);
})->with([.13, .173, 300.0]);

it('keeps cues but drops collapsed legacy art when importing faster than the output lane', function () {
  $animation = new Animation(1, 'Fast cells', maxFrames: 3,
    frames: [new AnimationFrame(1, [new AnimationCell('a', 0, 0)]),
      new AnimationFrame(2, [new AnimationCell('b', 0, 0)])],
    cues: [2 => new AnimationCue(soundEffect: 'hit')]);
  $timeline = LegacyAnimationTimeline::compile($animation, 120, secondsPerFrame: .001);
  expect($timeline->playbackSegments)->toHaveCount(1)->and($timeline->defaults['lengthFrames'])->toBe(1)
    ->and($timeline->cueSchedule[0]['frame'])->toBe(1);
});

it('refuses invalid consumer cadence when importing legacy effects', function (float $seconds) {
  expect(fn() => LegacyAnimationTimeline::compile(new Animation(1, 'Invalid'), 120, secondsPerFrame: $seconds))
    ->toThrow(InvalidArgumentException::class);
})->with([0.0, -1.0, INF, -INF, NAN]);

it('crosses exact high-rate clock boundaries without delaying frame cues', function () {
  $timeline = new CompiledEffectTimeline('clock', '', fps: 120,
    cueSchedule: [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 96]], defaults: ['lengthFrames' => 120]);
  $session = new \Ichiloto\Engine\Animations\Timelines\EffectPlaybackSession($timeline);
  $session->update(.2);
  expect($session->currentFrame)->toBe(24);
  $session->update(.4);
  expect($session->currentFrame)->toBe(72);
  expect(array_column($session->update(.2)->crossedCues, 'id'))->toBe(['hit'])
    ->and($session->currentFrame)->toBe(96);
  $session->update(.2);
  expect($session->isCompleted)->toBeTrue();
});


it('aligns entered cue frames with elapsed result time despite binary64 update subtraction', function () {
  $effect = new CompiledEffectTimeline('resolution-clock', '', fps: 12,
    cueSchedule: [['type' => 'applyEffect', 'frame' => 3]], defaults: ['lengthFrames' => 4]);
  $result = new CompiledEffectTimeline('resolved-picture', '', fps: 12,
    playbackSegments: [['layer' => 'image', 'startFrame' => 0, 'endFrame' => 0,
      'drawCommands' => [['trackId' => 'first', 'assetId' => 'synthetic/result.png', 'payload' => []]]]],
    defaults: ['lengthFrames' => 1]);
  $playback = null; $resolved = 0;
  $playback = commandPlaybackFixture(target: $effect, resolve: function () use (&$playback, &$resolved, $result): void {
    $resolved++;
    expect($playback->elapsedSeconds)->toBeGreaterThanOrEqual($playback->getElapsedSecondsAtFrame($playback->plan->impactFrame));
    $playback->startResultEffect($playback->actor, $playback->plan->impactFrame, $result, \Ichiloto\Engine\Animations\Timelines\EffectPresentation::GRAPHICAL);
  });
  $playback->begin();
  for ($tick = 0; $tick < 100 && $resolved === 0; $tick++) { $playback->update(1 / 60); }
  $pictures = array_merge(...array_column($playback->getActiveSegments(), 'drawCommands'));
  expect($resolved)->toBe(1)->and(array_column($pictures, 'assetId'))->toContain('synthetic/result.png');
});

it('inspects command frames with the authored defeat timing without advancing or sharing live callbacks', function () {
  $actor = new Character('Actor', 1, new Stats(currentHp: 100, totalHp: 100));
  $style = new \Ichiloto\Engine\Battle\Presentation\EnemyDefeatStyle(pulses: 5, pulseSeconds: .3, fadeSeconds: .75, audio: false);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1));
  $effects = new ArrayObject(['resolve' => 0, 'present' => 0, 'capture' => 0]);
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    function () use ($effects): void { $effects['resolve']++; },
    function (array $cue) use ($effects): void { $effects['present']++; }, $style);
  $playback->bindPosePointCapture(function () use ($effects): array { $effects['capture']++; return []; });
  $playback->pause();

  $position = $plan->phases['target']['start'];
  $sample = $playback->createPresentationSample($position);
  expect($sample->defeatStyle)->toBe($style)
    ->and($sample->session)->not->toBe($playback->session)
    ->and($sample->session->timing)->toBe($playback->session->timing)
    ->and($sample->session->currentFrame)->toBe($position)
    ->and($sample->phase)->toBe('target')
    ->and($sample->session->takeCurrentFrameCues())->toBe([])
    ->and($sample->isPaused)->toBeFalse();

  $sample->update($sample->getDurationSeconds());
  expect($effects->getArrayCopy())->toBe(['resolve' => 0, 'present' => 0, 'capture' => 0])
    ->and($playback->isPaused)->toBeTrue()
    ->and($playback->elapsedSeconds)->toBe(0.0)
    ->and($playback->session->currentFrame)->toBe(0)
    ->and($playback->isCompleted)->toBeFalse();
  $playback->resume();
  $playback->begin();
  $playback->update($playback->getDurationSeconds());
  expect($effects['resolve'])->toBe(1)->and($effects['present'])->toBeGreaterThan(0);
});
