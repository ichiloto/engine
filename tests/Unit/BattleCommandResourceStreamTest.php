<?php

use Ichiloto\Engine\Animations\Timelines\{CompiledEffectTimeline, EffectPresentation};
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Presentation\{BattleCommandPlayback, BattleCommandResourceStream, BattleCommandTimeline, BattlePoseRole};
use Ichiloto\Engine\Entities\{Character, Stats};
use Ichiloto\Engine\Rendering\Assets\{AssetHoldLeases, AssetHoldPrefetch, AssetHoldPreparationState, AssetHoldResource, AssetHoldScope, AssetHoldValidation};
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;

require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';
require_once __DIR__ . '/../Support/Rendering/AssetWindowFeedback.php';

function createCommandStreamFixture(?Closure $resolve = null, bool $zoom = false, int $lastFrame = 3): array
{
  $root = createTestDirectory('streamed-command');
  \Tests\Support\Rendering\writeTestPng($root . '/film.png', 8 * ($lastFrame + 1), 8);
  $timeline = new CompiledEffectTimeline('film', '', fps: 12,
    playbackSegments: [...array_map(static fn(int $frame): array => [
      'startFrame' => $frame, 'endFrame' => $frame, 'layer' => 'image',
      'drawCommands' => [['trackId' => 'paint', 'assetId' => 'film.png', 'position' => ['x' => 0, 'y' => 0],
        'payload' => ['columns' => $lastFrame + 1, 'rows' => 1, 'sourceFrame' => $frame]]]], range(0, $lastFrame)), ...($zoom ? [[
        'startFrame' => $lastFrame, 'endFrame' => $lastFrame, 'layer' => 'field-motion', 'presentation' => 'graphical',
        'drawCommands' => [['trackId' => 'zoom', 'visible' => true, 'payload' => ['x' => 0, 'y' => 0, 'scale' => 1.25]]],
      ]] : [])],
    cueSchedule: [['type' => 'applyEffect', 'frame' => $lastFrame]], defaults: ['lengthFrames' => $lastFrame + 1, 'restFrame' => $lastFrame - 1]);
  $actor = new Character('Synthetic', 1, new Stats(currentHp: 100, totalHp: 100));
  $resolved = new ArrayObject(['count' => 0, 'cues' => []]);
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $timeline),
    $actor, [$actor], BattlePoseRole::ATTACK,
    function () use ($resolved, $resolve): void { $resolved['count']++; $resolve?->__invoke(); },
    function ($cue) use ($resolved): void { $resolved['cues'] = [...$resolved['cues'], $cue]; });
  $leases = new AssetHoldLeases(); $leases->startSession(true);
  $scene = new AssetHoldScope($leases, [new AssetHoldResource('synthetic/scene.png')]);
  replyAssetWindow($leases, $scene->getRequests());
  $mode = new ArrayObject(['reduced' => false]);
  $stream = new BattleCommandResourceStream($playback, $leases, $root,
    fn(): array => [$scene->getRequests()[0]->resource], fn(): array => $scene->getRequests(),
    fn(): bool => $mode['reduced'], new AssetHoldPrefetch($leases), 0,
    $zoom ? static fn(array $scales): array => [
      'sky' => new AssetHoldResource('scaled/sky.png'), 'actor' => new AssetHoldResource('scaled/actor.png'),
    ] : null);
  return [$stream, $playback, $leases, $scene, $resolved, $mode, $root];
}

it('walks every film cel with a bounded current/incoming cohort and holds clock and cues until each incoming cel is ready', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture();
  try {
    expect($stream->prepareInitialAt(0))->toBe(AssetHoldPreparationState::WAITING);
    expect($stream->initialPreparation->requests)->toHaveCount(2); // Scene + first cel, not the film.
    replyAssetWindow($leases, $stream->getPendingRequests());
    expect($stream->prepareInitialAt(1))->toBe(AssetHoldPreparationState::READY);
    $playback->begin(); $stream->afterAdvanceAt(1); $seen = []; $peak = 0;
    for ($tick = 2; $tick < 40 && !$playback->isCompleted; $tick++) {
      $advance = $stream->approveElapsedSeconds(30, $tick);
      $playback->update($advance);
      $stream->afterAdvanceAt($tick);
      $peak = max($peak, count($leases->getDesiredRequests()));
      foreach ($stream->getCurrentRequests() as $r) {
        if ($r->resource->asset === 'film.png') { $seen[$r->resource->sourceRect->x] = true; }
      }
      if (!$stream->canAdvanceAt($tick + .05)) {
        $before = [$playback->elapsedSeconds, $playback->session->currentFrame, $result['count'], $result['cues']];
        expect($stream->approveElapsedSeconds(1000, $tick + .1))->toBe(0.0)
          ->and($stream->canAdvanceAt($tick + .2))->toBeFalse();
        expect([$playback->elapsedSeconds, $playback->session->currentFrame, $result['count'], $result['cues']])->toBe($before);
      }
      if ($stream->getPendingRequests() !== []) { replyAssetWindow($leases, $stream->getPendingRequests()); }
    }
    ksort($seen);
    expect(array_keys($seen))->toBe([0, 8, 16, 24])->and($peak)->toBeLessThanOrEqual(3)
      ->and($playback->isCompleted)->toBeTrue()->and($result['count'])->toBe(1);
    $stream->release(); expect($leases->getDesiredRequests())->toBe($scene->getRequests());
  } finally { $stream->release(); $scene->release(); }
});

it('honours explicit refusal and motion-mode changes without advancing outcomes or silently using an unprepared picture', function () {
  [$stream, $playback, $leases, $scene, $result, $mode] = createCommandStreamFixture();
  try {
    replyAssetWindow($leases, $stream->getPendingRequests()); $stream->prepareInitialAt(0); $playback->begin();
    $before = [$playback->elapsedSeconds, $playback->session->currentFrame, $result['cues']];
    $playback->pause(); $mode['reduced'] = true;
    expect($stream->approveElapsedSeconds(30, 1))->toBe(0.0);
    $playback->resume();
    expect($stream->approveElapsedSeconds(30, 2))->toBe(0.0);
    $incoming = array_filter($stream->getPendingRequests(), fn($r) => $r->resource->asset === 'film.png');
    expect(array_values($incoming)[0]->resource->sourceRect->x)->toBe(16);
    replyAssetWindow($leases, array_values($incoming), 'refused');
    expect(fn() => $stream->canAdvanceAt(3))->toThrow(RendererTransportException::class, 'refused')
      ->and([$playback->elapsedSeconds, $playback->session->currentFrame, $result['cues']])->toBe($before)
      ->and($result['count'])->toBe(0);
  } finally { $stream->release(); $scene->release(); }
});

it('samples known result tails beyond the command timeline without firing cues or changing live state', function () {
  [$stream, $playback, $leases, $scene, $result, , $root] = createCommandStreamFixture();
  try {
    $tail = new CompiledEffectTimeline('result', '', fps: 12,
      playbackSegments: array_map(static fn(int $frame): array => [
        'startFrame' => $frame, 'endFrame' => $frame, 'layer' => 'image',
        'drawCommands' => [['trackId' => 'result', 'assetId' => 'film.png',
          'payload' => ['columns' => 4, 'rows' => 1, 'sourceFrame' => $frame]]]], range(0, 3)),
      defaults: ['lengthFrames' => 4]);
    $last = $playback->session->totalFrames - 1;
    $playback->startResultEffect($playback->actor, $last, $tail, EffectPresentation::GRAPHICAL);
    $start = $playback->getElapsedSecondsAtFrame($last);
    $sample = $playback->createPresentationSampleAt($start + .2);
    expect($sample->session->isCompleted)->toBeTrue()
      ->and(array_column(array_merge(...array_column($sample->getActiveSegments(), 'drawCommands')), 'assetId'))->toContain('film.png')
      ->and($playback->session->currentFrame)->toBe(0)->and($result['count'])->toBe(0)->and($result['cues'])->toBe([]);
    $times = $playback->getResourceSampleTimes($start + .4);
    expect($times)->toContain($start + 4 / 12); // The tail's final boundary.
  } finally { $stream->release(); $scene->release(); }
});


it('loads the next drawing while a resident drawing plays and crosses a warmed boundary without a readiness stall', function () {
  [$stream, $playback, $leases, $scene] = createCommandStreamFixture();
  try {
    replyAssetWindow($leases, $stream->getPendingRequests()); $stream->prepareInitialAt(0); $playback->begin();
    $stream->afterAdvanceAt(1);
    $current = $stream->getCurrentRequests(); $next = $stream->getPendingRequests();
    expect(array_values(array_filter($next, fn($r) => $r->resource->asset === 'film.png'))[0]->resource->sourceRect->x)->toBe(8)
      ->and($stream->canPresentAt(1))->toBeTrue()->and($stream->getCurrentRequests())->toBe($current);
    replyAssetWindow($leases, $next);
    $at = $playback->plan->getCommandFrameForAuthoredFrame('target', 1) / BattleCommandTimeline::FPS;
    $approved = $stream->approveElapsedSeconds($at, 2);
    expect($approved)->toBe($at); // The warm cel is ready at its authored boundary.
    $playback->update($approved);
    expect($playback->session->currentFrame)->toBe($playback->plan->getCommandFrameForAuthoredFrame('target', 1))
      ->and($stream->getPendingRequests())->toBe([]);
  } finally { $stream->release(); $scene->release(); }
});

it('prepares no command resources for a battle whose Game runs no renderer', function () {
  $game = new class extends \Ichiloto\Engine\Core\Game { public function __construct() {} public function __destruct() {} };
  $scene = new class($game) extends \Ichiloto\Engine\Scenes\Battle\BattleScene {
    public function __construct(private \Ichiloto\Engine\Core\Game $fixtureGame) {}
    public function getGame(): \Ichiloto\Engine\Core\Game { return $this->fixtureGame; }
  };
  $screen = new class($scene) extends \Ichiloto\Engine\Battle\UI\BattleScreen {
    public function __construct(\Ichiloto\Engine\Scenes\Battle\BattleScene $scene) { $this->battleScene = $scene; }
    public function usesGraphicalField(): bool { return true; }
  };
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1)),
    new Character('Hero', 1, new Stats()), [], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);

  expect($game->getRendererRuntime())->toBeNull()
    ->and($screen->createCommandResourceStream($playback, 0.0))->toBeNull();
});

it('streams a later zoom between pictures and preserves prepared leases across an outcome refresh', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true);
  $scaled = static fn(): array => array_values(array_filter($leases->getDesiredRequests(),
    static fn($r): bool => str_starts_with($r->resource->asset, 'scaled/')));
  try {
    expect($scaled())->toBeEmpty();
    replyAssetWindow($leases, $stream->getPendingRequests());
    expect($stream->prepareInitialAt(0))->toBe(AssetHoldPreparationState::READY);
    $playback->begin();
    $stream->afterAdvanceAt(0);
    expect($scaled())->toBeEmpty();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $first = $scaled();
    expect($first)->toHaveCount(1);
    $stream->afterAdvanceAt(2);
    expect($scaled())->toBe($first)->and($stream->canPresentAt(2))->toBeTrue()
      ->and($stream->approveElapsedSeconds(1 / 120, 2))->toBe(1 / 120);
    replyAssetWindow($leases, $first);
    $stream->afterAdvanceAt(3);
    $prepared = $scaled();
    expect($prepared)->toHaveCount(2)->and($prepared[0])->toBe($first[0]);
    replyAssetWindow($leases, [$prepared[1]]);
    $stream->refreshReturnsAt(4);
    expect($scaled())->toBe($prepared);
    for ($tick = 5; $tick < 24 && !$playback->isCompleted; $tick++) {
      if ($stream->getPendingRequests()) { replyAssetWindow($leases, $stream->getPendingRequests()); }
      $playback->update($stream->approveElapsedSeconds(2, $tick));
      $stream->afterAdvanceAt($tick);
      if ($playback->session->currentFrame === $playback->plan->impactFrame) {
        expect($scaled())->toHaveCount(2)->toContain($prepared[0], $prepared[1]);
      }
    }
    expect($result['count'])->toBe(1)->and($playback->isCompleted)->toBeTrue()->and($scaled())->toBeEmpty();
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

it('holds the impact without charging the wait if a scale is still pending at its first exposure', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true);
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    for ($tick = 1; $tick < 12; $tick++) {
      $playback->update($stream->approveElapsedSeconds(1, $tick));
      $stream->afterAdvanceAt($tick);
      $current = array_filter($stream->getPendingRequests(), static fn($r): bool => $r->resource->asset === 'film.png');
      if ($current !== []) { replyAssetWindow($leases, array_values($current)); }
    }
    expect($result['count'])->toBe(0)->and($playback->session->currentFrame)->toBe($playback->plan->impactFrame - 1)
      ->and($stream->canAdvanceAt(12))->toBeFalse();
    replyAssetWindow($leases, $stream->getPendingRequests());
    $playback->update($stream->approveElapsedSeconds(3, 13));
    expect($stream->didResumeWait)->toBeTrue()->and($result['count'])->toBe(1)
      ->and($playback->session->currentFrame)->toBe($playback->plan->impactFrame);
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

it('retires pending field preparation when the player switches to reduced motion or cancels', function (bool $cancel) {
  [$stream, $playback, $leases, $scene, , $mode] = createCommandStreamFixture(zoom: true);
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $assets = static fn(): array => array_map(static fn($r) => $r->resource->asset, $leases->getDesiredRequests());
    expect($assets())->toContain('scaled/sky.png');
    if ($cancel) { $playback->cancel(); $stream->release(); }
    else { $mode['reduced'] = true; $stream->canPresentAt(2); }
    expect($assets())->not->toContain('scaled/sky.png');
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with([false, true]);

it('retries refused speculation at demand and reports a real refusal before the impact cue', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true);
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $early = array_find($leases->getDesiredRequests(), static fn($r) => $r->resource->asset === 'scaled/sky.png');
    expect($early)->not->toBeNull();
    replyAssetWindow($leases, [$early], 'refused');
    $stream->afterAdvanceAt(2);
    expect($stream->canPresentAt(2))->toBeTrue()->and($leases->getDesiredRequests())->not->toContain($early);
    for ($tick = 3; $tick < 16; $tick++) {
      $playback->update($stream->approveElapsedSeconds(1, $tick));
      $demand = array_find($stream->getPendingRequests(), static fn($r) => $r->resource->asset === 'scaled/sky.png');
      if ($demand) { break; }
      if ($stream->getPendingRequests()) { replyAssetWindow($leases, $stream->getPendingRequests()); }
    }
    expect($demand)->not->toBeNull()->and($demand->id)->not->toBe($early->id);
    replyAssetWindow($leases, [$demand], 'refused');
    expect(fn() => $stream->canAdvanceAt(17))->toThrow(RendererTransportException::class, 'refused')
      ->and($result['count'])->toBe(0);
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

function startDelayedPictureStream(): array
{
  [$stream, $playback, $leases, $scene, $result, $mode] = createCommandStreamFixture();
  replyAssetWindow($leases, $stream->getPendingRequests());
  $stream->prepareInitialAt(0);
  $playback->begin();
  $stream->afterAdvanceAt(0);
  $playback->update($stream->approveElapsedSeconds(1 / 60, .1));
  $stream->afterAdvanceAt(.1);
  $playback->update($stream->approveElapsedSeconds(2, 1));
  expect($stream->canAdvanceAt(1))->toBeFalse();
  replyAssetWindow($leases, $stream->getPendingRequests());
  $playback->update($stream->approveElapsedSeconds(2, 2));
  expect($stream->didResumeWait)->toBeTrue();
  $stream->afterAdvanceAt(2);
  $cells = [];
  foreach ($leases->getDesiredRequests() as $request) {
    if ($request->resource->asset === 'film.png') { $cells[$request->resource->sourceRect->x] = $request; }
  }
  expect(array_keys($cells))->toEqualCanonicalizing([8, 16, 24])->and($result['count'])->toBe(0);
  return [$stream, $playback, $leases, $scene, $result, $mode, $cells];
}

it('uses an early following picture only at its own boundary after a missed deadline', function () {
  [$stream, $playback, $leases, $scene, $result, , $cells] = startDelayedPictureStream();
  try {
    replyAssetWindow($leases, [$cells[24]]);
    $playback->update($stream->approveElapsedSeconds(2, 3));
    expect($stream->canAdvanceAt(3))->toBeFalse()->and($result['count'])->toBe(0);
    replyAssetWindow($leases, [$cells[16]]);
    $playback->update($stream->approveElapsedSeconds(2, 4));
    $stream->afterAdvanceAt(4);
    expect($stream->getCurrentRequests())->toContain($cells[16])
      ->and($stream->getPendingRequests())->toContain($cells[24])
      ->and($result['count'])->toBe(0);
    $playback->update($stream->approveElapsedSeconds(2, 5));
    expect($result['count'])->toBe(1)->and($stream->getCurrentRequests())->toContain($cells[24]);
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

it('retires later artwork on refusal, motion change or outcome refresh', function (string $change) {
  [$stream, $playback, $leases, $scene, $result, $mode, $cells] = startDelayedPictureStream();
  try {
    if ($change === 'motion') { $mode['reduced'] = true; $stream->canPresentAt(3); }
    if ($change === 'refresh') { $stream->refreshReturnsAt(3); }
    if ($change === 'refused') { replyAssetWindow($leases, [$cells[24]], 'refused'); $stream->afterAdvanceAt(3); }
    if ($change === 'immediate') {
      replyAssetWindow($leases, [$cells[16]], 'refused');
      $playback->update($stream->approveElapsedSeconds(2, 3));
      expect($stream->getPendingRequests())->not->toContain($cells[16]);
    }
    expect($leases->getDesiredRequests())->not->toContain($cells[24])->and($result['count'])->toBe(0);
    if ($change === 'refused') {
      replyAssetWindow($leases, [$cells[16]]);
      $at = $playback->plan->getCommandFrameForAuthoredFrame('target', 2) / BattleCommandTimeline::FPS;
      $playback->update($stream->approveElapsedSeconds($at - $playback->elapsedSeconds, 4));
      $stream->afterAdvanceAt(4);
      $retry = array_find($stream->getPendingRequests(), fn($r) => $r->resource == $cells[24]->resource);
      expect($retry)->not->toBeNull()->not->toBe($cells[24]);
      $playback->update($stream->approveElapsedSeconds(1, 5));
      expect($result['count'])->toBe(0);
      replyAssetWindow($leases, [$retry]);
      $playback->update($stream->approveElapsedSeconds(1, 6));
      expect($result['count'])->toBe(1);
    }
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with(['motion', 'refresh', 'refused', 'immediate']);

it('gives a required drawing priority over a future zoom when feedback arrives after demand', function (string $response) {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true);
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $early = array_find($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/sky.png');
    expect($early)->not->toBeNull();
    $declined = [];
    if ($response === 'no zoom residency') {
      $declined[] = $early;
    } else {
      replyAssetWindow($leases, [$early]);
      if (in_array($response, ['partially held zoom', 'missing zoom layer'], true)) {
        $stream->afterAdvanceAt(1.5);
        $actor = array_find($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/actor.png');
        expect($actor)->not->toBeNull();
        $declined[] = $actor;
      }
    }
    $playback->update($stream->approveElapsedSeconds(1, 2));
    $current = $stream->getCurrentRequests();
    $required = array_find($stream->getPendingRequests(), fn($r) => $r->resource->asset === 'film.png');
    expect($required)->not->toBeNull()->and($result['count'])->toBe(0);
    if ($response === 'missing') {
      $leases->applyFeedback(\Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback::fromArray([
        'holds' => [['id' => $required->id, 'revision' => $required->revision, 'attempt' => 1,
          'state' => 'refused', 'reason' => 'missing']],
        'holdCapacity' => createTestAssetHoldCapacity(0, 0),
      ]));
      expect(fn() => $stream->canAdvanceAt(3))->toThrow(RendererTransportException::class, 'missing');
      return;
    }
    if ($response === 'missing zoom layer') {
      $failed = array_pop($declined);
      $leases->applyFeedback(\Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback::fromArray([
        'holds' => [['id' => $failed->id, 'revision' => $failed->revision, 'attempt' => 1,
          'state' => 'refused', 'reason' => 'missing']],
        'holdCapacity' => createTestAssetHoldCapacity(0, 0),
      ]));
    }
    replyAssetWindow($leases, [...$declined, $required], 'refused');
    if ($response === 'no zoom residency') {
      expect(fn() => $stream->canAdvanceAt(3))->toThrow(RendererTransportException::class, 'over_budget');
      return;
    }
    expect($stream->canAdvanceAt(3))->toBeFalse()
      ->and($stream->getCurrentRequests())->toBe($current)
      ->and($leases->getDesiredRequests())->not->toContain($early, $required, ...$declined)
      ->and($result['count'])->toBe(0);
    $retry = array_find($stream->getPendingRequests(), fn($r) => $r->resource == $required->resource);
    expect($retry)->not->toBeNull()->not->toBe($required);
    if ($response === 'still over budget') {
      replyAssetWindow($leases, [$retry], 'refused');
      expect(fn() => $stream->canAdvanceAt(4))->toThrow(RendererTransportException::class, 'over_budget');
      return;
    }
    if (in_array($response, ['partially held zoom', 'missing zoom layer'], true)) {
      replyAssetWindow($leases, [$retry]);
      $playback->update($stream->approveElapsedSeconds(1, 3.5));
      $stream->afterAdvanceAt(3.5);
      expect(array_any($leases->getDesiredRequests(), fn($r) => $r->resource == $early->resource))
        ->toBe($response === 'partially held zoom');
    }
    $sawZoom = false;
    for ($tick = 4; $tick < 20 && !$playback->isCompleted; $tick++) {
      $pending = $stream->getPendingRequests();
      if (array_any($pending, fn($r) => $r->resource == $early->resource)) { $sawZoom = true; }
      if ($pending !== []) { replyAssetWindow($leases, $pending); }
      $playback->update($stream->approveElapsedSeconds(1, $tick));
      $stream->afterAdvanceAt($tick);
    }
    expect($sawZoom)->toBeTrue()->and($playback->isCompleted)->toBeTrue()->and($result['count'])->toBe(1);
  } finally {
    $stream->release();
    $scene->release();
    expect($leases->getDesiredRequests())->toBeEmpty();
  }
})->with(['available', 'still over budget', 'missing', 'partially held zoom', 'no zoom residency', 'missing zoom layer']);


it('retires a second future drawing if the first is refused after its deadline', function () {
  [$stream, $playback, $leases, $scene, $result, , $cells] = startDelayedPictureStream();
  try {
    $playback->update($stream->approveElapsedSeconds(2, 3));
    expect($stream->canAdvanceAt(3))->toBeFalse();
    replyAssetWindow($leases, [$cells[24]]);
    replyAssetWindow($leases, [$cells[16]], 'refused');
    expect($stream->canAdvanceAt(4))->toBeFalse()
      ->and($leases->getDesiredRequests())->not->toContain($cells[16], $cells[24])
      ->and($stream->getCurrentRequests())->toContain($cells[8])
      ->and($result['count'])->toBe(0);
    $retry = array_find($stream->getPendingRequests(), fn($r) => $r->resource == $cells[16]->resource);
    expect($retry)->not->toBeNull()->not->toBe($cells[16]);
    replyAssetWindow($leases, [$retry]);
    $playback->update($stream->approveElapsedSeconds(1, 5));
    $stream->afterAdvanceAt(5);
    expect($stream->getCurrentRequests())->toContain($retry)->and($result['count'])->toBe(0);
    replyAssetWindow($leases, $stream->getPendingRequests());
    $playback->update($stream->approveElapsedSeconds(1, 6));
    expect($result['count'])->toBe(1);
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

it('resumes a displaced zoom after the required picture is ready and yields permanently on repeated pressure', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true, lastFrame: 5);
  $findSky = fn() => array_find($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/sky.png');
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    foreach ([2, 5] as $tick) {
      $sky = $findSky();
      expect($sky)->not->toBeNull();
      replyAssetWindow($leases, [$sky]);
      $playback->update($stream->approveElapsedSeconds(1, $tick));
      $required = array_find($stream->getPendingRequests(), fn($r) => $r->resource->asset === 'film.png');
      expect($required)->not->toBeNull();
      replyAssetWindow($leases, [$required], 'refused');
      expect($stream->canAdvanceAt($tick + 1))->toBeFalse();
      $stream->afterAdvanceAt($tick + 1);
      expect($findSky())->toBeNull()->and($result['count'])->toBe(0);
      replyAssetWindow($leases, $stream->getPendingRequests());
      $playback->update($stream->approveElapsedSeconds(1, $tick + 2));
      $stream->afterAdvanceAt($tick + 2);
      expect($result['count'])->toBe(0);
    }
    expect($findSky())->toBeNull();
  } finally {
    $stream->release();
    $scene->release();
    expect($leases->getDesiredRequests())->toBeEmpty();
  }
});

it('streams overlapping command and result samples in order until the consumer has enough', function () {
  [$stream, $playback, , $scene, $result] = createCommandStreamFixture();
  try {
    $end = $playback->session->totalFrames;
    $until = $playback->getElapsedSecondsAtFrame($end) + 1;
    $decision = $until - .001;
    $expected = [$decision, $until];
    for ($frame = 1; $frame <= $end; ++$frame) {
      $expected[] = $playback->getElapsedSecondsAtFrame($frame);
    }
    foreach ([12, 17, 12] as $fps) {
      $effect = new CompiledEffectTimeline('tail', '', fps: $fps, defaults: ['lengthFrames' => 5]);
      $playback->startResultEffect($playback->actor, $end - 3, $effect, EffectPresentation::GRAPHICAL);
      for ($frame = 0; $frame <= 5; ++$frame) {
        $expected[] = $playback->getElapsedSecondsAtFrame($end - 3) + $frame * (1 / $fps);
      }
    }
    sort($expected, SORT_NUMERIC);
    $expected = array_values(array_unique($expected, SORT_REGULAR));
    $samples = $playback->iterateResourceSampleTimes($until, [$until + 1, $decision, 0., $decision, $until]);
    expect($samples->current())->toBe($expected[0])
      ->and(iterator_to_array($samples, false))->toBe($expected)
      ->and($playback->session->currentFrame)->toBe(0)->and($result['count'])->toBe(0);
    $playback->begin();
    $playback->update(.016);
    $later = array_values(array_filter($expected, fn(float $at): bool => $at > $playback->elapsedSeconds && $at !== $decision));
    expect($playback->getResourceSampleTimes($until))->toBe($later)
      ->and($playback->getResourceSampleTimes($playback->elapsedSeconds))->toBe([])
      ->and(fn() => $playback->getResourceSampleTimes(INF))->toThrow(InvalidArgumentException::class);
  } finally { $stream->release(); $scene->release(); }
});

it('gives the next film exposure the final lease held by a later zoom', function (bool $prefetch) {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true, lastFrame: 5);
  $pressure = null;
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $zoom = array_find($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/sky.png');
    expect($zoom)->not->toBeNull();
    replyAssetWindow($leases, $stream->getPendingRequests());
    $playback->update($stream->approveElapsedSeconds(1, 2));
    replyAssetWindow($leases, $stream->getPendingRequests());
    $playback->update($stream->approveElapsedSeconds(1, 2.5));
    expect($stream->getPendingRequests())->toBeEmpty();
    $current = $stream->getCurrentRequests();
    $pressure = new AssetHoldScope($leases, array_fill(0,
      AssetHoldValidation::MAX_LEASES - count($leases->getDesiredRequests()),
      new AssetHoldResource('synthetic/unrelated.png')));
    if ($prefetch) {
      $stream->afterAdvanceAt(3);
      expect($stream->getPendingRequests())->toBeEmpty();
    }
    $playback->update($stream->approveElapsedSeconds(1, 4));
    $incoming = array_find($stream->getPendingRequests(), fn($r) => $r->resource->asset === 'film.png');
    expect($leases->getDesiredRequests())->not->toContain($zoom)
      ->and($stream->getCurrentRequests())->toBe($current)
      ->and($incoming?->resource->sourceRect->x)->toBe(8 + array_find($current, fn($r) => $r->resource->asset === 'film.png')->resource->sourceRect->x)
      ->and($result['count'])->toBe(0);
    $pressure->release();
    for ($tick = 5; $tick < 30 && !$playback->isCompleted; $tick++) {
      if ($stream->getPendingRequests() !== []) { replyAssetWindow($leases, $stream->getPendingRequests()); }
      $playback->update($stream->approveElapsedSeconds(1, $tick));
      $stream->afterAdvanceAt($tick);
    }
    expect($playback->isCompleted)->toBeTrue()->and($result['count'])->toBe(1);
  } finally {
    $pressure?->release();
    $stream->release();
    $scene->release();
    expect($leases->getDesiredRequests())->toBeEmpty();
  }
})->with(['direct demand' => false, 'prefetch before demand' => true]);

it('keeps the displayed film and reports hard saturation without expendable work', function () {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture();
  $pressure = null;
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $current = $stream->getCurrentRequests();
    $pressure = new AssetHoldScope($leases, array_fill(0,
      AssetHoldValidation::MAX_LEASES - count($leases->getDesiredRequests()), new AssetHoldResource('synthetic/other.png')));
    $stream->afterAdvanceAt(1);
    expect(fn() => $stream->approveElapsedSeconds(1, 2))->toThrow(InvalidArgumentException::class, 'asset_hold lease_limit')
      ->and($stream->getCurrentRequests())->toBe($current)
      ->and($stream->getPendingRequests())->toBeEmpty()
      ->and($result['count'])->toBe(0);
  } finally {
    $pressure?->release();
    $stream->release();
    $scene->release();
    expect($leases->getDesiredRequests())->toBeEmpty();
  }
});

it('makes room before the first required attempt when a speculative drawing was refused for capacity', function (string $observed) {
  [$stream, $playback, $leases, $scene, $result] = createCommandStreamFixture(zoom: true);
  try {
    replyAssetWindow($leases, $stream->getPendingRequests());
    $stream->prepareInitialAt(0);
    $playback->begin();
    $playback->update($stream->approveElapsedSeconds(1 / 120, 1));
    $stream->afterAdvanceAt(1);
    $current = $stream->getCurrentRequests();
    $sky = array_find($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/sky.png');
    $incoming = array_find($stream->getPendingRequests(), fn($r) => $r->resource->asset === 'film.png');
    expect($sky)->not->toBeNull()->and($incoming)->not->toBeNull();
    replyAssetWindow($leases, [$sky]);
    replyAssetWindow($leases, [$incoming], 'refused');
    if ($observed === 'repaint') { expect($stream->canPresentAt(2))->toBeTrue(); }
    if ($observed === 'lookahead') {
      $stream->afterAdvanceAt(2);
      expect(array_any($leases->getDesiredRequests(), fn($r) => $r->resource->asset === 'scaled/actor.png'))->toBeFalse();
    }
    $playback->update($stream->approveElapsedSeconds(1, 3));
    $retry = array_find($stream->getPendingRequests(), fn($r) => $r->resource == $incoming->resource);
    expect($retry)->not->toBeNull()->and($retry->id)->not->toBe($incoming->id)
      ->and($leases->getDesiredRequests())->not->toContain($sky)
      ->and($stream->canAdvanceAt(4))->toBeFalse()
      ->and($stream->getCurrentRequests())->toBe($current)
      ->and($result['count'])->toBe(0);
    replyAssetWindow($leases, [$retry]);
    $playback->update($stream->approveElapsedSeconds(1, 5));
    $stream->afterAdvanceAt(5);
    expect($stream->getCurrentRequests())->toContain($retry)
      ->and(array_any($leases->getDesiredRequests(), fn($r) => $r->resource == $sky->resource))->toBeTrue();
  } finally { $stream->release(); $scene->release(); }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with(['lookahead', 'repaint', 'demand']);
