<?php

use Ichiloto\Engine\Animations\Timelines\{CompiledEffectTimeline, EffectPresentation};
use Ichiloto\Engine\Audio\AudioManager;
use Ichiloto\Engine\Battle\Actions\{AttackAction, ExecutionEligibility};
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext;
use Ichiloto\Engine\Battle\Presentation\{BattleCommandResourceStream, BattleCommandRunner};
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\Rendering\Assets\{AssetHoldLeases, AssetHoldPrefetch};
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use Tests\Support\ManualRuntimeClock;
use function Tests\Support\Battle\createTargetExecutionFixture;

require_once __DIR__ . '/../Support/Battle/QueuedCommandFixture.php';
require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';
require_once __DIR__ . '/../Support/Rendering/AssetWindowFeedback.php';
require_once __DIR__ . '/../Support/ManualRuntimeClock.php';

beforeEach(function () {
  $this->windowHostConsole = new ReflectionClass(Console::class)->getStaticProperties();
  foreach (['overlays' => [], 'terminalHandedBack' => false, 'terminalOutputEnabled' => true,
    'usingAlternateScreen' => false, 'terminalOutputStream' => null, 'output' => null,
    'frameDepth' => 0, 'frameRows' => [], 'isRecomposing' => false] as $key => $value) {
    new ReflectionProperty(Console::class, $key)->setValue(null, $value);
  }
  ob_start(); Console::syncDimensions(40, 8); Console::clear();
});
afterEach(function () {
  ob_end_clean();
  foreach ($this->windowHostConsole as $key => $value) { new ReflectionProperty(Console::class, $key)->setValue(null, $value); }
});

function createWindowHostEffect(string $root, string $asset, int $impact): CompiledEffectTimeline
{
  \Tests\Support\Rendering\writeTestPng($root . '/' . $asset, 32, 8);
  return new CompiledEffectTimeline($asset, '', fps: 12,
    playbackSegments: array_map(static fn(int $frame): array => ['startFrame' => $frame, 'endFrame' => $frame,
      'layer' => 'image', 'drawCommands' => [['trackId' => 'paint', 'assetId' => $asset,
        'position' => ['x' => 0, 'y' => 0], 'payload' => ['columns' => 4, 'rows' => 1, 'sourceFrame' => $frame]]]], range(0, 3)),
    cueSchedule: [['type' => 'applyEffect', 'frame' => $impact]], defaults: ['lengthFrames' => 4]);
}

it('gates actual runner outcomes and freshly known result pictures, resumes without catch-up, and releases the host stream', function () {
  $clock = new ManualRuntimeClock(); $clockLease = \Tests\Support\DeclaredRuntimeClock::lease($clock); $runner = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $root = createTestDirectory('runner-window-host');
    $effect = createWindowHostEffect($root, 'action.png', 3);
    $tail = createWindowHostEffect($root, 'outcome.png', 0);
    $leases = new AssetHoldLeases(); $leases->startSession(true); $stream = null;
    $context->ui->createResources = static function ($playback, float $start) use ($root, $leases, &$stream) {
      return $stream = new BattleCommandResourceStream($playback, $leases, $root,
        static fn(): array => [], static fn(): array => [], static fn(): bool => false, new AssetHoldPrefetch($leases), $start);
    };
    $resolved = 0;
    $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [$context->partyRoster->battlers[0]], null, '',
      new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
      function () use (&$runner, &$resolved, $tail): void {
        $resolved++;
        $runner->playback->startResultEffect($runner->playback->actor, $runner->playback->plan->impactFrame, $tail, EffectPresentation::GRAPHICAL);
      }, static fn(): array => [], static function (): void {});
    $runner->begin();
    expect($context->ui->canPresentCommandFrame())->toBeFalse()->and($resolved)->toBe(0);
    $seen = []; $sawOutcomeWait = false;
    for ($tick = 0; $tick < 120 && !$runner->playback->isCompleted; $tick++) {
      $clock->seconds += 1;
      $before = [$runner->playback->elapsedSeconds, $runner->playback->session->currentFrame, $resolved];
      $ready = $context->ui->canPresentCommandFrame();
      $runner->update($ready ? 1 / 60 : 1000);
      if (!$ready) {
        expect([$runner->playback->elapsedSeconds, $runner->playback->session->currentFrame, $resolved])->toBe($before);
      }
      $afterReady = $context->ui->canPresentCommandFrame();
      if (!$afterReady && $resolved === 1) { $sawOutcomeWait = true; }
      foreach ($stream->getCurrentRequests() as $r) { $seen[$r->resource->asset][$r->resource->sourceRect->x] = true; }
      if ($stream->getPendingRequests() !== []) { replyAssetWindow($leases, $stream->getPendingRequests()); }
    }
    foreach (['action.png', 'outcome.png'] as $asset) { ksort($seen[$asset]); expect(array_keys($seen[$asset]))->toBe([0, 8, 16, 24]); }
    $this->assertTrue($sawOutcomeWait, 'Newly resolved outcome images must enter their readiness barrier.');
    $this->assertSame(1, $resolved);
    $this->assertTrue($runner->playback->isCompleted, json_encode([
      'elapsed' => $runner->playback->elapsedSeconds, 'frame' => $runner->playback->session->currentFrame,
      'duration' => $runner->playback->getDurationSeconds(), 'sessionCompleted' => $runner->playback->session->isCompleted,
      'current' => array_map(fn($r) => [$r->resource->asset, $r->resource->sourceRect?->x], $stream->getCurrentRequests()),
      'pending' => array_map(fn($r) => [$r->resource->asset, $r->resource->sourceRect?->x], $stream->getPendingRequests())]));
    expect($clock->sleeps)->toBe(0);
    $runner->dispose(); expect($context->ui->canPresentCommandFrame())->toBeTrue()->and($leases->getDesiredRequests())->toBe([]);
  } finally { $runner?->dispose(); $clockLease->close(); }
});

it('releases pending artwork if command eligibility expires before playback', function () {
  $clock = new ManualRuntimeClock();
  $clockLease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  $runner = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $root = createTestDirectory('runner-window-eligibility');
    $effect = createWindowHostEffect($root, 'action.png', 3);
    $leases = new AssetHoldLeases();
    $leases->startSession(true);
    $context->ui->createResources = static fn($playback, float $start) => new BattleCommandResourceStream(
      $playback, $leases, $root, static fn(): array => [], static fn(): array => [],
      static fn(): bool => false, new AssetHoldPrefetch($leases), $start
    );
    $action = new class('Test command') extends AttackAction implements ExecutionEligibility {
      public bool $available = true;

      public function getExecutionRefusal(CharacterInterface $actor): ?string
      {
        return $this->available ? null : 'Test command is unavailable.';
      }
    };
    $resolved = 0;
    $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], $action, '',
      new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
      function () use (&$resolved): void { $resolved++; }, static fn(): array => [], static function (): void {});
    $runner->begin();
    $originalPlayback = $runner->playback;
    $pending = $leases->getDesiredRequests();
    expect($pending)->not->toBeEmpty()
      ->and($context->ui->canPresentCommandFrame())->toBeFalse();

    $action->available = false;
    $runner->update(1 / 60);

    expect($leases->getDesiredRequests())->toBe([])
      ->and($runner->playback)->not->toBe($originalPlayback)
      ->and($originalPlayback->isCancelled)->toBeTrue()
      ->and($context->ui->canPresentCommandFrame())->toBeTrue()
      ->and($context->ui->announcement)->toBe('Test command is unavailable.');

    replyAssetWindow($leases, $pending);
    $runner->update(1);
    expect($leases->getDesiredRequests())->toBe([])->and($resolved)->toBe(0);
  } finally {
    $runner?->dispose();
    $clockLease->close();
  }
});

it('keeps a refused runner window fatal until cancellation instead of painting or advancing through it', function () {
  $clock = new ManualRuntimeClock(); $clockLease = \Tests\Support\DeclaredRuntimeClock::lease($clock); $runner = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $root = createTestDirectory('runner-window-refusal'); $effect = createWindowHostEffect($root, 'action.png', 3);
    $leases = new AssetHoldLeases(); $leases->startSession(true); $stream = null;
    $context->ui->createResources = static function ($playback, float $start) use ($root, $leases, &$stream) {
      return $stream = new BattleCommandResourceStream($playback, $leases, $root,
        static fn(): array => [], static fn(): array => [], static fn(): bool => false, new AssetHoldPrefetch($leases), $start);
    };
    $resolved = 0;
    $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], null, '',
      new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
      function () use (&$resolved): void { $resolved++; }, static fn(): array => [], static function (): void {});
    $runner->begin(); replyAssetWindow($leases, $stream->getPendingRequests(), 'refused');
    $diagnostic = 'refused: action.png (0,0 8x8) [over_budget] (base 0 bytes, region 4096 bytes)';
    expect(fn() => $context->ui->canPresentCommandFrame())->toThrow(RendererTransportException::class, $diagnostic)
      ->and(fn() => $runner->update(1000))->toThrow(RendererTransportException::class, $diagnostic)
      ->and($resolved)->toBe(0)->and($runner->playback->session->currentFrame)->toBe(0);
    $runner->dispose(); expect($leases->getDesiredRequests())->toBe([])->and($context->ui->canPresentCommandFrame())->toBeTrue();
  } finally { $runner?->dispose(); $clockLease->close(); }
});


it('preserves the existing warm command clock across resource decisions and large updates', function (float $delta) {
  $clock = new ManualRuntimeClock(); $clockLease = \Tests\Support\DeclaredRuntimeClock::lease($clock); $runner = null; $scene = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $root = createTestDirectory('warm-runner-clock'); $effect = createWindowHostEffect($root, 'action.png', 3);
    $leases = new AssetHoldLeases(); $leases->startSession(true);
    $scene = new \Ichiloto\Engine\Rendering\Assets\AssetHoldScope($leases,
      \Ichiloto\Engine\Battle\Presentation\BattleEffectResources::collectTimelineResources($effect, $root));
    replyAssetWindow($leases, $scene->getRequests());
    $context->ui->createResources = static fn($playback, float $start) => new BattleCommandResourceStream($playback, $leases, $root,
      static fn(): array => [], fn(): array => $scene->getRequests(), static fn(): bool => false, new AssetHoldPrefetch($leases), $start);
    $actualResolved = $expectedResolved = 0;
    $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], null, '',
      new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
      function () use (&$actualResolved): void { $actualResolved++; }, static fn(): array => [], static function (): void {});
    $reference = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($runner->playback->plan, $runner->playback->actor, [], $runner->playback->pose,
      function () use (&$expectedResolved): void { $expectedResolved++; }, static function (): void {});
    $runner->begin(); $reference->begin();
    for ($tick = 0; $tick < 100 && !$reference->isCompleted; $tick++) {
      $clock->seconds += $delta;
      $runner->update($delta); $reference->update($delta);
      expect($runner->playback->session->currentFrame)->toBe($reference->session->currentFrame)
        ->and($actualResolved)->toBe($expectedResolved)
        ->and($runner->playback->isCompleted)->toBe($reference->isCompleted);
      $this->assertEqualsWithDelta($reference->elapsedSeconds, $runner->playback->elapsedSeconds, 1e-12);
    }
  } finally { $runner?->dispose(); $scene?->release(); $clockLease->close(); }
})->with([1 / 60, .37, 30.0]);

it('presents the resolved hit while the following drawing waits and promotes it only on clock advance', function () {
  $clock = new ManualRuntimeClock();
  $lease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  $runner = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $root = createTestDirectory('contact-before-wait');
    $effect = createWindowHostEffect($root, 'burst.png', 1);
    $leases = new AssetHoldLeases();
    $leases->startSession(true);
    $stream = null;
    $context->ui->createResources = static function ($playback, float $start) use ($root, $leases, &$stream) {
      return $stream = new BattleCommandResourceStream($playback, $leases, $root,
        static fn(): array => [], static fn(): array => [], static fn(): bool => false, new AssetHoldPrefetch($leases), $start);
    };
    $resolved = 0;
    $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], null, '',
      new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
      function () use (&$resolved): void { $resolved++; }, static fn(): array => [], static function (): void {});
    $runner->begin();
    replyAssetWindow($leases, $stream->getPendingRequests());
    $runner->update(0);
    $playback = $runner->playback;
    $afterHit = $playback->plan->getCommandFrameForAuthoredFrame('target', 2);
    replyAssetWindow($leases, $stream->getPendingRequests());
    $clock->seconds = $playback->getElapsedSecondsAtFrame($afterHit + 1);
    $runner->update($clock->seconds);
    $contact = $stream->getCurrentRequests();
    $incoming = $stream->getPendingRequests();
    expect($resolved)->toBe(1)->and($contact[0]->resource->sourceRect->x)->toBe(8)
      ->and($incoming[0]->resource->sourceRect->x)->toBe(16)
      ->and($playback->session->currentFrame)->toBe($afterHit - 1)
      ->and($context->ui->canPresentCommandFrame())->toBeTrue();
    replyAssetWindow($leases, $incoming);
    expect($context->ui->canPresentCommandFrame())->toBeTrue()
      ->and($stream->getCurrentRequests())->toBe($contact)
      ->and($stream->getPendingRequests())->toBe($incoming);
    $clock->seconds += 1;
    $runner->update(1);
    expect($stream->getCurrentRequests())->toBe($incoming)
      ->and($playback->session->currentFrame)->toBe($afterHit)->and($resolved)->toBe(1);
  } finally {
    $runner?->dispose();
    $lease->close();
  }
  expect($leases->getDesiredRequests())->toBeEmpty();
});

function createStageReturnHost(TurnStateExecutionContext $context, string $lane, bool $palette, int &$resolved, int $tailFrames = 0): array
{
  $root = createTestDirectory('stage-boundaries');
  $effect = createWindowHostEffect($root, 'cut.png', 3);
  $effect->defaults['stage'] = ['canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 1, 'restoreFrame' => 3,
    'restFrame' => 1, 'camera' => [['id' => 'initial', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]]];
  if ($tailFrames > 0) {
    $effect->fps = 24;
    $effect->defaults['lengthFrames'] += $tailFrames;
    for ($frame = 4; $frame < $effect->defaults['lengthFrames']; ++$frame) {
      $segment = $effect->playbackSegments[$frame % 4];
      $segment['startFrame'] = $segment['endFrame'] = $frame;
      $effect->playbackSegments[] = $segment;
    }
  }
  if ($palette) {
    unset($effect->defaults['stage']);
    foreach ([[1, 2], [3, 3]] as [$from, $to]) {
      $effect->playbackSegments[] = ['layer' => 'field-color', 'startFrame' => $from, 'endFrame' => $to,
        'drawCommands' => [['trackId' => 'treatment', 'payload' => ['field' => null, 'battlers' => null, 'effects' => []]]]];
    }
  }
  if ($lane === 'source') { $effect->cueSchedule = []; }
  $leases = new AssetHoldLeases();
  $leases->startSession(true);
  $scene = new \Ichiloto\Engine\Rendering\Assets\AssetHoldScope($leases,
    \Ichiloto\Engine\Battle\Presentation\BattleEffectResources::collectTimelineResources($effect, $root));
  replyAssetWindow($leases, $scene->getRequests());
  $context->ui->createResources = static fn($playback, float $start) => new BattleCommandResourceStream($playback, $leases, $root,
    static fn(): array => [], fn(): array => $scene->getRequests(), static fn(): bool => false, new AssetHoldPrefetch($leases), $start);
  $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], null, '',
    new BattleTurnTimings(.1, .1, .1, .1, .4, .4, .4), $lane === 'source' ? $effect : null, $lane === 'target' ? $effect : null,
    function () use (&$resolved): void { $resolved++; }, static fn(): array => [], static function (): void {});
  $runner->begin();
  return [$runner, $leases, $scene];
}

it('shows stage transitions crossed by a slow update and spends the remaining active time on the next update', function (string $lane, bool $palette) {
  $clock = new ManualRuntimeClock();
  $lease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  $runner = $scene = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $resolved = 0;
    [$runner, $leases, $scene] = createStageReturnHost($context, $lane, $palette, $resolved);
    $playback = $runner->playback;
    $plan = $playback->plan;
    $jump = $playback->getElapsedSecondsAtFrame($plan->getCommandFrameForAuthoredFrame($lane, 3) + 11);
    $clock->seconds += $jump;
    $runner->update($jump);
    foreach ([1, 2, 3] as $sample) {
      expect($plan->getAuthoredFrameAtCommandFrame($lane, $playback->session->currentFrame))->toBe($sample)
        ->and($context->ui->canPresentCommandFrame())->toBeTrue()
        ->and($resolved)->toBe((int)($lane === 'target' && $sample === 3));
      $runner->update(0);
      expect($plan->getAuthoredFrameAtCommandFrame($lane, $playback->session->currentFrame))->toBe($sample);
      $clock->seconds += .01;
      $runner->update(.01);
    }
    $this->assertEqualsWithDelta($jump + .03, $playback->elapsedSeconds, 1e-12);
    $clock->seconds += 2;
    $runner->update(2);
    expect($resolved)->toBe(1)->and($playback->isCompleted)->toBeTrue();
  } finally {
    $runner?->dispose();
    $scene?->release();
    $lease->close();
  }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with(['source stage' => ['source', false], 'target stage' => ['target', false], 'field palette' => ['target', true]]);

it('reads a consistent picture during one command update and checks the next update afresh', function () {
  [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
  $root = createTestDirectory('command-picture-revision');
  $effect = createWindowHostEffect($root, 'action.png', 3);
  $leases = new AssetHoldLeases();
  $leases->startSession(true);
  $reading = false;
  $widths = [];
  $share = static function () use ($root, &$reading, &$widths): array {
    if ($reading) {
      $widths[] = \Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight::inspect($root, 'action.png')['width'];
      if (count($widths) === 1) { \Tests\Support\Rendering\writeTestPng($root . '/action.png', 64, 8); }
    }
    return [];
  };
  $context->ui->createResources = static fn($playback, float $start) => new BattleCommandResourceStream(
    $playback, $leases, $root, static fn(): array => [], $share, static fn(): bool => false,
    new AssetHoldPrefetch($leases), $start);
  $runner = new BattleCommandRunner($context, $context->partyRoster->battlers[0], [], null, '',
    new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
    static function (): void {}, static fn(): array => [], static function (): void {});
  try {
    $runner->begin();
    replyAssetWindow($leases, $leases->getDesiredRequests());
    $reading = true;
    $runner->update(1 / 60);
    expect(count($widths))->toBeGreaterThan(1)->and(array_unique($widths))->toBe([32]);
    $runner->update(1 / 60);
    expect(end($widths))->toBe(64);
  } finally { $runner->dispose(); }
});

it('only charges active time after the first ready arena return submission', function (string $lane, bool $submit, bool $delayed) {
  $clock = new ManualRuntimeClock();
  $lease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  $runner = $scene = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $resolved = 0;
    [$runner, $leases, $scene] = createStageReturnHost($context, $lane, false, $resolved);
    $playback = $runner->playback;
    $return = $playback->plan->getCinematicReturnFrames()[0];
    $overrun = .035;
    foreach ([1, 2, 3] as $sample) {
      $at = $playback->getElapsedSecondsAtFrame($playback->plan->getCommandFrameForAuthoredFrame($lane, $sample));
      $step = $at - $playback->elapsedSeconds + ($sample === 3 ? $overrun : 0);
      $clock->seconds += $step;
      $runner->update($step);
    }
    expect($playback->session->currentFrame)->toBe($return)
      ->and($resolved)->toBe((int)($lane === 'target'));
    $arrival = $playback->getElapsedSecondsAtFrame($return);
    $this->assertEqualsWithDelta($arrival, $playback->elapsedSeconds, 1e-9);
    if ($delayed) {
      expect($playback->requestArenaSubmission()?->queuedAt)->toBeNull();
      foreach ([.04, .07] as $delay) {
        $clock->seconds += $delay;
        $runner->update($delay);
        $this->assertEqualsWithDelta($arrival, $playback->elapsedSeconds, 1e-9);
        expect($resolved)->toBe((int)($lane === 'target'));
      }
    }
    $clock->seconds += .11;
    if ($submit) { $playback->requestArenaSubmission()->markQueued(); }
    $runner->update(0);
    $clock->seconds += .01;
    if ($submit) { $playback->requestArenaSubmission()->markQueued(); }
    $runner->update(.12);
    $this->assertEqualsWithDelta($arrival + ($submit ? .01 : $overrun + .12), $playback->elapsedSeconds, 1e-9);
    if ($submit) {
      expect($playback->plan->getAuthoredFrameAtCommandFrame($lane, $playback->session->currentFrame))->toBe(3);
    }
    $playback->pause();
    $clock->seconds += 2;
    $runner->update(2);
    $playback->resume();
    $clock->seconds += .02;
    $runner->update(.02);
    $this->assertEqualsWithDelta($arrival + ($submit ? .03 : $overrun + .14), $playback->elapsedSeconds, 1e-9);
    $clock->seconds += 2;
    $runner->update(2);
    expect($resolved)->toBe(1)->and($playback->isCompleted)->toBeTrue();
  } finally {
    $runner?->dispose();
    $scene?->release();
    $lease->close();
  }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with(['source', 'target'])->with([
  'submitted' => [true, false],
  'staged before submission' => [true, true],
  'no host submission' => [false, false],
]);

it('protects the last arena drawing of each visible track on its own motion clock', function (string $lane) {
  $effect = createWindowHostEffect(createTestDirectory('arena-exits'), 'return.png', 3);
  $effect->defaults['lengthFrames'] = 10;
  $effect->defaults['stage'] = ['canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 0, 'restoreFrame' => 3,
    'restFrame' => 1, 'camera' => [['id' => 'initial', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]]];
  $effect->defaults['reducedMotionSamples'] = [
    ['frame' => 0, 'duration' => 3, 'sourceFrame' => 1],
    ['frame' => 3, 'duration' => 5, 'sourceFrame' => 4],
    ['frame' => 8, 'duration' => 2, 'sourceFrame' => null],
  ];
  foreach ([[4, 'paint', true], [5, 'ring', true], [6, 'paint', true], [8, 'ring', false]] as [$frame, $id, $visible]) {
    $segment = $effect->playbackSegments[3];
    $segment['startFrame'] = $segment['endFrame'] = $frame;
    $segment['drawCommands'][0]['trackId'] = $id;
    $segment['drawCommands'][0]['visible'] = $visible;
    $effect->playbackSegments[] = $segment;
  }
  if ($lane === 'source') { $effect->cueSchedule = []; }
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new BattleTurnTimings(.1, .1, .1, .1, .4, .4, .4),
    source: $lane === 'source' ? $effect : null, target: $lane === 'target' ? $effect : null);
  $pictures = static fn(bool $reduced): array => array_map(
    fn(int $start) => $plan->getAuthoredFrameAtCommandFrame($lane, $start),
    array_keys($plan->getCinematicTransitionExposures($reduced)));
  expect($pictures(false))->toBe([0, 1, 2, 3, 4, 5, 6])
    ->and($pictures(true))->toBe([0, 2, 3, 7]);
})->with(['source', 'target']);

it('presents resident drawings in order across a long update after the arena returns', function (string $lane) {
  $clock = new ManualRuntimeClock();
  $lease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  $runner = $scene = null;
  try {
    [, $context] = createTargetExecutionFixture(false, true, $this->createStub(AudioManager::class));
    $resolved = 0;
    [$runner, $leases, $scene] = createStageReturnHost($context, $lane, false, $resolved, tailFrames: 8);
    $playback = $runner->playback;
    $plan = $playback->plan;
    $elapsed = 0.0;
    $advance = static function (float $seconds) use ($clock, $runner, &$elapsed): void {
      $elapsed += $seconds;
      $clock->seconds += $seconds;
      $runner->update($seconds);
    };
    $read = static fn(): ?int => $plan->getAuthoredFrameAtCommandFrame($lane, $playback->session->currentFrame);
    foreach (range(1, 5) as $picture) {
      $start = $plan->getCommandFrameForAuthoredFrame($lane, $picture);
      $advance($playback->getElapsedSecondsAtFrame($start) - $playback->elapsedSeconds);
      expect($read())->toBe($picture);
    }
    $advance(.110);
    expect($read())->toBe(6)->and($context->ui->canPresentCommandFrame())->toBeTrue();
    $playback->pause();
    $runner->update(1);
    $playback->resume();
    $advance(0);
    expect($read())->toBe(6);
    $advance(.005);
    expect($read())->toBe(7);
    $this->assertEqualsWithDelta($elapsed, $playback->elapsedSeconds, 1e-9);
    foreach (range(8, 11) as $picture) {
      $advance(.1);
      expect($read())->toBe($picture);
    }
    $advance(2);
    expect($playback->isCompleted)->toBeTrue()->and($resolved)->toBe(1);
  } finally {
    $runner?->dispose();
    $scene?->release();
    $lease->close();
  }
  expect($leases->getDesiredRequests())->toBeEmpty();
})->with(['source', 'target']);

it('uses selected picture changes without expanding holds or protecting hidden drawings', function () {
  $effect = createWindowHostEffect(createTestDirectory('picture-selection'), 'held.png', 3);
  $effect->defaults['lengthFrames'] = 15;
  $effect->defaults['stage'] = ['canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 1, 'restoreFrame' => 3,
    'restFrame' => 1, 'camera' => [['id' => 'initial', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]]];
  $effect->defaults['reducedMotionSamples'] = [
    ['frame' => 0, 'duration' => 3, 'sourceFrame' => 1],
    ['frame' => 3, 'duration' => 4, 'sourceFrame' => 3],
    ['frame' => 7, 'duration' => 3, 'sourceFrame' => 8],
    ['frame' => 10, 'duration' => 5, 'sourceFrame' => 12],
  ];
  foreach ([[4, 6, 'normal', 'all'], [7, 7, 'all', 'terminal'], [8, 9, 'reduced', 'all'], [11, 14, 'all', 'all']] as
    [$start, $end, $motion, $presentation]) {
    $segment = $effect->playbackSegments[3];
    $segment['startFrame'] = $start;
    $segment['endFrame'] = $end;
    $segment['motion'] = $motion;
    $segment['presentation'] = $presentation;
    $effect->playbackSegments[] = $segment;
  }
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new BattleTurnTimings(.1, .1, .1, .1, .4, .4, .4), target: $effect);
  $pictures = static fn(bool $reduced): array => array_map(
    fn(int $start) => $plan->getAuthoredFrameAtCommandFrame('target', $start),
    array_keys($plan->getCinematicTransitionExposures($reduced)));
  expect($pictures(false))->toBe([1, 2, 3, 4, 11, 14])
    ->and($pictures(true))->toBe([1, 2, 3, 7, 10, 14]);
});
