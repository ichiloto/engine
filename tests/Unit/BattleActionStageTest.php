<?php

use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Presentation\BattleArenaDefinition;
use Ichiloto\Engine\Battle\Presentation\BattleArenaLighting;
use Ichiloto\Engine\Battle\Presentation\BattleArenaSetting;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Battle\Presentation\BattleEffectResources;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation;
use Ichiloto\Engine\Battle\UI\BattleFieldWindow;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicStagePresentation;
use Ichiloto\Engine\Cutscenes\Presentation\CinematicStageSession;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Stats;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\PresentationSession;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
use Ichiloto\Engine\Scenes\Battle\BattleConfig;
use function Tests\Support\Rendering\writeTestPng;

require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';

function makeBattleActionStageSource(string $asset): array
{
  return ['fps' => 20, 'lengthFrames' => 8, 'restFrame' => 3,
    'stage' => ['canvas' => ['width' => 320, 'height' => 180], 'startFrame' => 1, 'restoreFrame' => 6,
      'camera' => [['id' => 'wide', 'frame' => 0, 'focus' => ['x' => 160, 'y' => 90], 'zoom' => 1]],
      'covers' => [['id' => 'clear', 'frame' => 0, 'color' => 'black', 'opacity' => 0],
        ['id' => 'entry', 'frame' => 1, 'color' => 'black', 'opacity' => 1],
        ['id' => 'restore', 'frame' => 6, 'color' => 'white', 'opacity' => 1],
        ['id' => 'exit', 'frame' => 7, 'color' => 'white', 'opacity' => 0]]],
    'tracks' => [['id' => 'body', 'type' => 'image', 'asset' => $asset, 'anchor' => 'stage',
      'placement' => ['position' => ['x' => 160, 'y' => 160], 'size' => ['width' => 80, 'height' => 80]],
      'pivot' => ['x' => .5, 'y' => 1], 'keyframes' => [['frame' => 1, 'duration' => 5]]]],
    'cues' => []];
}

beforeEach(function () {
  $this->root = createTestDirectory('battle-action-stage-');
  writeTestPng($this->root . '/source.png', 16, 16);
  writeTestPng($this->root . '/target.png', 16, 16);
  $this->validator = new EffectTimelineValidator($this->root);
  $this->source = $this->validator->compile('source-stage', makeBattleActionStageSource('source.png'), forBattle: true);
});

it('admits an ordinary source cut-in through the battle effect profile with independent terminal content', function () {
  $paired = ['presentations' => ['graphical' => makeBattleActionStageSource('source.png'),
    'terminal' => ['fps' => 10, 'lengthFrames' => 6, 'restFrame' => 0,
      'tracks' => [['id' => 'text', 'type' => 'glyph', 'keyframes' => [['frame' => 0, 'duration' => 6, 'content' => '*']]]]]]];
  $graphical = $this->validator->compile('ordinary-cut-in', $paired, true);
  $terminal = $this->validator->compile('ordinary-cut-in', $paired, true, EffectPresentation::TERMINAL);
  expect($graphical)->toBeInstanceOf(CompiledEffectTimeline::class)
    ->and($graphical->defaults)->toHaveKey('stage')->and($terminal->defaults)->not->toHaveKey('stage')
    ->and($terminal->hasTerminalContent)->toBeTrue();
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, 1, .1, .1, .1, .1, .1), source: $graphical);
  expect($plan->summon)->toBeNull()->and($plan->hasCinematicStage('source'))->toBeTrue()
    ->and($plan->hasCinematicStage('target'))->toBeFalse()
    ->and($plan->phases['source']['start'])->toBe($plan->phases['announce']['start'])
    ->and($plan->phases)->not->toHaveKeys(['summon-in', 'summon-title', 'summon-out']);
});

it('maps source and target stages to their own clocks, art and reduced-motion frame', function (bool $reduced) {
  $targetSource = makeBattleActionStageSource('target.png');
  $targetSource['cues'] = [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 4, 'payload' => []]];
  $target = $this->validator->compile('target-stage', $targetSource, forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1), $this->source, $target);
  foreach (['source' => 'source.png', 'target' => 'target.png'] as $lane => $asset) {
    $tick = $plan->getCommandFrameForAuthoredFrame($lane, 2);
    $frame = $plan->getCinematicStageFrame($tick, $reduced);
    expect($frame->contentFrame)->toBe($reduced ? 3 : 2);
    $canvas = CinematicStagePresentation::compose($frame, $plan->getCinematicStageSegments($tick), $this->root, 640, 360);
    expect(array_column($canvas->images, 'asset'))->toBe([$asset]);
  }
  expect($plan->getCinematicStageFrame($plan->phases['reaction']['start']))->toBeNull()
    ->and($plan->getCinematicStageSegments($plan->phases['reaction']['start']))->toBe([]);
})->with([false, true]);

it('uses the resolved arena for stage art, holds and lighting with its original crop and restoration', function () {
  writeTestPng($this->root . '/arena.png', 16, 16);
  writeTestPng($this->root . '/woodland.png', 16, 16);
  $data = makeBattleActionStageSource('source.png');
  $data['stage']['arenaBackdrops'] = [
    ['id' => 'opening', 'frame' => 1, 'source' => 'arena'],
    ['id' => 'scenery', 'frame' => 4, 'source' => 'setting', 'assets' => ['outdoor' => 'woodland.png']],
  ];
  $data['stage']['arenaLightingTracks'] = ['body'];
  $data['tracks'][] = [...$data['tracks'][0], 'id' => 'effect', 'asset' => 'target.png'];
  $stage = $this->validator->compile('environment-stage', $data, forBattle: true);
  $crop = new SpriteSourceRect(1, 2, 12, 13);
  $width = 1350;
  $height = 720;
  $arena = new BattleArenaDefinition('Synthetic arena',
    new CanvasImage('battle-arena', 'arena.png', new CanvasRectangle(0, 0, $width, $height), sourceRect: $crop),
    setting: BattleArenaSetting::OUTDOOR, lighting: BattleArenaLighting::fromArray([
      'ambient' => ['tint' => '#ffffff', 'intensity' => .6],
      'key' => ['direction' => 225, 'color' => '#ff8040', 'strength' => .9],
    ]));
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1), source: $stage);
  $actor = new Character('Synthetic actor', 1, new Stats());
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    static fn() => null, static fn() => null);
  $party = new Party();
  $party->addMember($actor);
  $battle = new BattleConfig($party, new Troop('Synthetic', []));
  $catalog = new BattlePresentationCatalog(['scene' => $arena], [], [],
    ui: new BattleCanvasLayout($width, $height), defaultArena: 'scene');
  $live = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = new class extends BattleFieldWindow {
    public function __construct() {}
    public function getSelectedBattlers(): array { return []; }
    public function getFocusedBattlers(): array { return []; }
    public function getQueuedBattlers(): array { return []; }
  };
  foreach ([1 => 'arena.png', 3 => 'arena.png', 4 => 'woodland.png', 6 => null] as $authored => $asset) {
    $tick = $plan->getCommandFrameForAuthoredFrame('source', $authored);
    $frame = $plan->getCinematicStageFrame($tick);
    $segments = $plan->getCinematicStageSegments($tick);
    $canvas = CinematicStagePresentation::compose($frame, $segments, $this->root, $width, $height, arena: $arena);
    $resources = BattleEffectResources::collectCommandFrameResources($playback, $this->root, $tick, false, $arena);
    $field->setCommandPlayback($playback->createPresentationSample($tick));
    $liveCanvas = PresentationSession::runForSession(static fn(string $capability): bool => true,
      fn() => $live->frame($field, reducedMotion: false));
    if ($asset === null) {
      expect($frame->active)->toBeFalse()->and($canvas->images)->toBeEmpty()->and($resources)->toBeEmpty();
      expect($liveCanvas->images[0])->toBe($arena->background);
      continue;
    }
    $held = array_find($resources, static fn($resource) => $resource->asset === $asset);
    expect($canvas->images[0]->asset)->toBe($asset)
      ->and($liveCanvas->images[0])->toEqual($canvas->images[0])
      ->and($liveCanvas->groups)->toEqual($canvas->groups)
      ->and($held->sourceRect)->toEqual($canvas->images[0]->sourceRect)
      ->and(array_map(static fn($group) => $group->canvas->images[0]->asset, $canvas->groups))->toBe(['source.png', 'target.png'])
      ->and($canvas->groups[1]->colorTransform)->toBeNull();
    [$red, $green, $blue] = $canvas->groups[0]->colorTransform->transformRgb(1, 1, 1);
    expect($red)->toEqualWithDelta(1.0, 1e-10)->and($green)->toBeLessThan($red)->and($blue)->toBeLessThan($green);
    if ($authored < 4) { expect($canvas->images[0])->toBe($arena->background); }
  }
  $tick = $plan->getCommandFrameForAuthoredFrame('source', 4);
  $reduced = $plan->getCinematicStageFrame($tick, true);
  expect($reduced->getArenaBackdrop($arena, $this->root))->toBe($arena->background)
    ->and(array_column(BattleEffectResources::collectCommandFrameResources($playback, $this->root, $tick, true, $arena), 'asset'))
    ->toContain('arena.png')->not->toContain('woodland.png');
});

it('rejects arena-bound stages with bad family or track input and reports missing runtime arena data', function () {
  $data = makeBattleActionStageSource('source.png');
  $data['stage']['arenaBackdrops'] = [['id' => 'first', 'frame' => 1, 'source' => 'setting',
    'assets' => ['desert' => 'target.png']]];
  expect(fn() => $this->validator->compile('bad-family', $data, forBattle: true))
    ->toThrow(InvalidArgumentException::class, 'outdoor, indoor or underground');
  $data['stage']['arenaBackdrops'][0]['assets'] = ['outdoor' => 'target.png'];
  $data['stage']['arenaLightingTracks'] = ['typo'];
  expect(fn() => $this->validator->compile('bad-track', $data, forBattle: true))
    ->toThrow(InvalidArgumentException::class, 'requires a stage image track');
  $data['stage']['arenaLightingTracks'] = ['body'];
  $stage = $this->validator->compile('needs-arena', $data, forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1), source: $stage);
  $tick = $plan->getCommandFrameForAuthoredFrame('source', 1);
  $frame = $plan->getCinematicStageFrame($tick);
  expect(fn() => CinematicStagePresentation::compose($frame, [], $this->root, 640, 360))
    ->toThrow(InvalidArgumentException::class, 'requires a resolved battle arena');
});

it('uses the same authored graphical stage-track rule for lighting references and compilation', function (
  array $changes, bool $eligible
) {
  $data = makeBattleActionStageSource('source.png');
  $data['tracks'][] = array_replace($data['tracks'][0], ['id' => 'candidate'], $changes);
  if (($changes['anchor'] ?? null) === 'caster') { unset($data['tracks'][1]['placement']); }
  $data['stage']['arenaLightingTracks'] = ['candidate'];
  expect(EffectTimelineValidator::isStageImageTrack($data['tracks'][1]))->toBe($eligible);
  $compile = fn() => $this->validator->compile('light-track', $data, forBattle: true);
  if ($eligible) {
    expect($compile()->defaults['stage']['arenaLightingTracks'])->toBe(['candidate']);
  } else {
    expect($compile)->toThrow(InvalidArgumentException::class, 'requires a stage image track: candidate');
  }
})->with([
  'implicit presentation' => [[], true],
  'explicit graphical' => [['presentation' => 'graphical'], true],
  'explicit terminal' => [['presentation' => 'terminal'], false],
  'attached caster' => [['anchor' => 'caster'], false],
]);

it('refuses arena-owned data at standalone stage admission before opening a session', function (array $arenaData) {
  $data = makeBattleActionStageSource('source.png');
  $standalone = $this->validator->compile('standalone', $data, forStage: true);
  $session = new CinematicStageSession($standalone, $this->root, 1);
  $session->advanceTo(.3);
  expect(array_column($session->getCanvas(640, 360)->images, 'asset'))->toBe(['source.png']);

  $data['stage'] += $arenaData;
  $battle = $this->validator->compile('battle-bound', $data, forBattle: true, forSummon: true);
  expect(fn() => $this->validator->compile('standalone', $data, forStage: true))
    ->toThrow(InvalidArgumentException::class, 'require a battle stage')
    ->and(fn() => new CinematicStageSession($battle, $this->root, 1))
    ->toThrow(InvalidArgumentException::class, 'require a battle stage');
})->with([
  'live arena backdrop' => [['arenaBackdrops' => [['id' => 'opening', 'frame' => 1, 'source' => 'arena']]]],
  'lighting only' => [['arenaLightingTracks' => ['body']]],
]);

it('refuses spaced results hidden by a stage with frame or cue impact timing', function (array $timing) {
  $data = makeBattleActionStageSource('source.png');
  $data['effectTiming'] = $timing;
  $data['fallbackHitSpacingFrames'] = 1;
  $data['cues'] = [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 5]];
  $data['tracks'][] = ['id' => 'ray', 'type' => 'image', 'asset' => 'target.png', 'anchor' => 'caster',
    'attachmentPoint' => 'release', 'detachFrame' => 2,
    'flight' => ['route' => 'straight', 'fallback' => 'horizontal-exit', 'arrivalFrame' => 5],
    'keyframes' => [['frame' => 2, 'duration' => 4]]];
  expect(fn() => $this->validator->compile('hidden-spaced-impact', $data, forBattle: true))
    ->toThrow(InvalidArgumentException::class, 'after battlefield restoration');
})->with([
  'frame' => [['mode' => 'frame', 'frame' => 5]],
  'cue' => [['mode' => 'cue', 'cueId' => 'hit']],
]);

it('keeps cut-in inspection pure, resolves at the target once, and cancels before impact without an outcome', function (bool $cancel) {
  $target = new CompiledEffectTimeline('impact', '', fps: 10,
    cueSchedule: [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 1, 'payload' => []]], defaults: ['lengthFrames' => 2]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1), $this->source, $target);
  $actor = new Character('Synthetic actor', 1, new Stats());
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, [$actor], BattlePoseRole::ATTACK,
    static function () use (&$hits): void { $hits++; }, static fn() => null);
  $playback->begin();
  $tick = $plan->getCommandFrameForAuthoredFrame('source', 2);
  $playback->update($tick / BattleCommandTimeline::FPS);
  for ($i = 0; $i < 3; $i++) {
    $plan->getCinematicStageFrame($tick);
    $plan->getCinematicStageSegments($tick);
  }
  expect($hits)->toBe(0);
  if ($cancel) { $playback->cancel(); }
  $playback->update(10); $playback->update(10);
  expect($hits)->toBe($cancel ? 0 : 1)->and($playback->isCompleted)->toBeTrue();
})->with([false, true]);

it('retains stage validation and keeps ordinary field effects out of the battle stage profile', function () {
  expect(fn() => $this->validator->compile('field', makeBattleActionStageSource('source.png')))->toThrow(InvalidArgumentException::class);
  $source = makeBattleActionStageSource('source.png');
  $source['cadence'] = 'battle_phase'; unset($source['fps']);
  expect(fn() => $this->validator->compile('paced', $source, forBattle: true))->toThrow(InvalidArgumentException::class);
});


it('keeps the command announcement over the source cut-in and restores controls on completion or disposal', function (bool $cancel, bool $dual) {
  require_once __DIR__ . '/../Support/Battle/QueuedCommandFixture.php';
  [, $context, $screen] = \Tests\Support\Battle\createTargetExecutionFixture(false, true,
    $this->createStub(\Ichiloto\Engine\Audio\AudioManager::class));
  $actor = $context->party->members->toArray()[0];
  $hits = 0;
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $actor, [], null,
    'Synthetic move', new BattleTurnTimings(.1, 1, .1, .1, .1, .1, .1), $this->source, $dual ? $this->source : null,
    static function () use (&$hits): void { $hits++; }, static fn() => [], static fn() => null);
  $runner->begin();
  $tick = $runner->playback->plan->getCommandFrameForAuthoredFrame('source', 2);
  $runner->update($tick / BattleCommandTimeline::FPS);
  expect($screen->announcement)->toBe('Synthetic move')->and($screen->controlsHidden)->toBe(1)
    ->and($screen->controlsRestored)->toBe(0)->and($hits)->toBe(0);
  if ($cancel) { $runner->dispose(); }
  else { $runner->update(10); }
  expect($screen->controlsRestored)->toBe(1)->and($hits)->toBe($cancel ? 0 : 1)->and($screen->controlsHidden)->toBe(1);
  $runner->dispose();
  expect($screen->controlsRestored)->toBe(1)->and($screen->announcement)->toBeNull();
})->with([false, true])->with([false, true]);

it('restores the arena and publishes the real targets at the authored impact for both cinematic consumers', function (bool $summon) {
  require_once __DIR__ . '/../Support/Battle/QueuedCommandFixture.php';
  [, $context, $screen] = \Tests\Support\Battle\createTargetExecutionFixture(false, true,
    $this->createStub(\Ichiloto\Engine\Audio\AudioManager::class));
  $actor = $context->party->members->toArray()[0];
  $data = makeBattleActionStageSource('source.png');
  $timing = ['mode' => 'arena', 'frame' => 7];
  $stage = $summon
    ? (new \Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneCompiler(assetRoot: $this->root))->compile(
      \Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneDefinition::fromArrays([
        'id' => 'summon-stage', 'name' => 'Synthetic summon', 'effectTiming' => $timing,
      ], $data))
    : $this->validator->compile('move-stage', [...$data, 'effectTiming' => $timing], forBattle: true);
  $hits = 0;
  $presented = [];
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $actor, [$actor], null,
    'Synthetic move', new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $stage,
    static function () use (&$hits): void { $hits++; }, static fn() => [],
    static function (array $cue) use (&$presented): void {
      if ($cue['type'] === 'commandResult') { $presented[] = $cue; }
    });
  $runner->begin();
  $plan = $runner->playback->plan;
  $beforeRestore = $plan->getCommandFrameForAuthoredFrame('target', 5);
  $restore = $plan->getCommandFrameForAuthoredFrame('target', 6);
  $impact = $plan->getCommandFrameForAuthoredFrame('target', 7);
  $runner->update($beforeRestore / BattleCommandTimeline::FPS);
  expect($plan->getCinematicStageFrame($beforeRestore, true)->active)->toBeTrue()
    ->and($screen->controlsHidden)->toBe(1)->and($hits)->toBe(0);
  $runner->update(($restore - $beforeRestore) / BattleCommandTimeline::FPS);
  expect($plan->getCinematicStageFrame($restore, true)->active)->toBeFalse()
    ->and($screen->controlsRestored)->toBe(1)->and($hits)->toBe(0);
  $runner->update(($impact - $restore) / BattleCommandTimeline::FPS);
  expect($hits)->toBe(1)
    ->and(array_column($presented, 'frame'))->toBe([$impact])
    ->and($presented[0]['payload']['target'])->toBe($actor);
  $runner->update(10);
  expect($hits)->toBe(1)->and($screen->controlsRestored)->toBe(1);
})->with([false, true]);

it('rejects an arena impact hidden by the stage and accepts independent terminal timing', function () {
  $data = [...makeBattleActionStageSource('source.png'), 'effectTiming' => ['mode' => 'arena', 'frame' => 5]];
  expect(fn() => $this->validator->compile('hidden-impact', $data, forBattle: true))
    ->toThrow(InvalidArgumentException::class, 'after battlefield restoration');

  $terminal = $this->validator->compile('terminal-impact', [
    'fps' => 20, 'lengthFrames' => 4, 'effectTiming' => ['mode' => 'arena', 'frame' => 1],
    'tracks' => [['id' => 'hit', 'type' => 'glyph', 'keyframes' => [['frame' => 1, 'duration' => 1, 'content' => '*']]]],
  ], forBattle: true, presentation: EffectPresentation::TERMINAL);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $terminal);
  $cue = array_find($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['type'] === 'commandImpact');
  expect($cue['frame'])->toBe($plan->getCommandFrameForAuthoredFrame('target', 1))
    ->and($plan->getCinematicStageFrame($cue['frame']))->toBeNull();
});

it('presents fallback results and reactions in captured order while resolving combat once', function () {
  require_once __DIR__ . '/../Support/Battle/QueuedCommandFixture.php';
  [, $context, $screen, $actor, $bystander, $targets] = \Tests\Support\Battle\createTargetExecutionFixture(false, false,
    $this->createStub(\Ichiloto\Engine\Audio\AudioManager::class));
  [$far, $near] = $targets;
  $target = $this->validator->compile('horizontal-impact', ['fps' => 20, 'lengthFrames' => 8, 'restFrame' => 5,
    'fallbackHitSpacingFrames' => 2,
    'tracks' => [['id' => 'ray', 'type' => 'image', 'asset' => 'target.png', 'anchor' => 'caster',
      'attachmentPoint' => 'release', 'detachFrame' => 1,
      'flight' => ['route' => 'straight', 'fallback' => 'horizontal-exit', 'arrivalFrame' => 5],
      'keyframes' => [['frame' => 1, 'duration' => 5]]]],
    'cues' => [['id' => 'impact', 'type' => 'applyEffect', 'frame' => 5]]], forBattle: true);
  $resolved = [];
  $results = [];
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $actor, $targets, null,
    'Synthetic impact', new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $target,
    static function () use (&$resolved, $targets): void {
      foreach ($targets as $recipient) { $resolved[] = $recipient; $recipient->stats->currentHp -= 10; }
    }, static fn() => [],
    static function (array $cue) use (&$results): void {
      if ($cue['type'] === 'commandResult') { $results[] = [$cue['payload']['target'], $cue['frame']]; }
    });
  $runner->begin();
  $runner->playback->bindPosePointCapture(static fn(): array => [spl_object_id($actor) => [
    'point' => new \Ichiloto\Engine\Core\Vector2(100, 50), 'casterX' => 100, 'recipientX' => 50, 'party' => true,
    'path' => new \Ichiloto\Engine\Battle\Presentation\BattlePresentationPath([[100, 50], [-1, 50]]),
    'fallback' => \Ichiloto\Engine\Animations\Timelines\EffectStraightFlightFallback::HORIZONTAL_EXIT,
    'targetOrder' => [spl_object_id($near), spl_object_id($far)],
  ]]);
  $impact = $runner->playback->plan->impactFrame;
  $runner->update($impact / BattleCommandTimeline::FPS);
  expect($resolved)->toBe([$far, $near])->and($results)->toBe([[$near, $impact]])
    ->and($runner->playback->getPoseRole($near))->toBe(BattlePoseRole::DAMAGE)
    ->and($runner->playback->getPoseRole($far))->toBe(BattlePoseRole::IDLE)
    ->and($bystander->stats->currentHp)->toBe(0);
  $runner->update(12 / BattleCommandTimeline::FPS);
  expect($results)->toBe([[$near, $impact], [$far, $impact + 12]])
    ->and($runner->playback->getPoseRole($far))->toBe(BattlePoseRole::DAMAGE);
  $runner->update(10);
  expect($resolved)->toBe([$far, $near])->and($results)->toHaveCount(2);
});

it('captures concealed flight and starts nearest-first results when the arena returns', function (bool $cancel, bool $activeTime) {
  require_once __DIR__ . '/../Support/Battle/QueuedCommandFixture.php';
  [, $context, $screen, $actor, $bystander, $targets] = \Tests\Support\Battle\createTargetExecutionFixture($activeTime, true,
    $this->createStub(\Ichiloto\Engine\Audio\AudioManager::class));
  // The isolated screen has no native host; the release geometry is supplied below.
  $scene = new ReflectionClass(\Ichiloto\Engine\Scenes\Battle\BattleScene::class)->newInstanceWithoutConstructor();
  new ReflectionProperty(\Ichiloto\Engine\Battle\UI\BattleScreen::class, 'battleScene')->setValue($screen, $scene);
  [$far, $near] = $targets;
  $data = makeBattleActionStageSource('source.png');
  $data['lengthFrames'] = 10;
  $data['stage']['covers'] = [];
  $data['effectTiming'] = ['mode' => 'arena', 'frame' => 6];
  $data['fallbackHitSpacingFrames'] = 1;
  $data['tracks'][] = ['id' => 'ray', 'type' => 'image', 'asset' => 'target.png', 'anchor' => 'caster',
    'attachmentPoint' => 'release', 'detachFrame' => 2,
    'flight' => ['route' => 'straight', 'fallback' => 'horizontal-exit', 'arrivalFrame' => 6],
    'keyframes' => [['frame' => 2, 'duration' => 5]]];
  $target = $this->validator->compile('concealed-flight', $data, forBattle: true);
  $hits = $captures = 0;
  $results = [];
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $actor, $targets, null,
    'Synthetic impact', new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $target,
    static function () use (&$hits): void { $hits++; }, static fn() => [],
    static function (array $cue) use (&$results): void {
      if ($cue['type'] === 'commandResult') { $results[] = [$cue['payload']['target'], $cue['frame']]; }
    });
  $runner->begin();
  $runner->playback->bindPosePointCapture(static function () use (&$captures, $actor, $near, $far): array {
    $captures++;
    return [spl_object_id($actor) => [
      'point' => new \Ichiloto\Engine\Core\Vector2(100, 50), 'casterX' => 100, 'recipientX' => 50, 'party' => true,
      'path' => new \Ichiloto\Engine\Battle\Presentation\BattlePresentationPath([[100, 50], [-1, 50]]),
      'fallback' => \Ichiloto\Engine\Animations\Timelines\EffectStraightFlightFallback::HORIZONTAL_EXIT,
      'targetOrder' => [spl_object_id($near), spl_object_id($far)],
    ]];
  });
  $plan = $runner->playback->plan;
  $before = $plan->getCommandFrameForAuthoredFrame('target', 5);
  $impact = $plan->getCommandFrameForAuthoredFrame('target', 6);
  $runner->update($before / BattleCommandTimeline::FPS);
  expect($captures)->toBe(1)->and($hits)->toBe(0)->and($results)->toBe([])
    ->and($plan->getCinematicStageFrame($before)->active)->toBeTrue()
    ->and($screen->controlsRestored)->toBe(0);
  if ($cancel) {
    $runner->dispose();
    $runner->update(10);
    expect($hits)->toBe(0)->and($results)->toBe([])->and($screen->controlsRestored)->toBe(1);
    return;
  }
  $runner->update(($impact - $before) / BattleCommandTimeline::FPS);
  expect($hits)->toBe(1)->and($plan->getCinematicStageFrame($impact)->active)->toBeFalse()
    ->and($results)->toBe([[$near, $impact]])->and($screen->controlsRestored)->toBe(1);
  $second = $plan->getCommandFrameForAuthoredFrame('target', 7);
  $runner->update(($second - $impact) / BattleCommandTimeline::FPS);
  expect($results)->toBe([[$near, $impact], [$far, $second]]);
  $runner->update(10);
  expect($hits)->toBe(1)->and($captures)->toBe(1)->and($results)->toHaveCount(2)
    ->and($bystander->stats->currentHp)->toBe(0);
})->with([false, true])->with([false, true]);

it('protects what a stage image paints when its retained source crosses the canvas edge', function (bool $retained) {
  $source = makeBattleActionStageSource('source.png');
  // No background or cover: the stage protects its images, one of which rises past the top of the canvas.
  $source['stage']['background'] = null;
  $source['stage']['covers'] = [['id' => 'clear', 'frame' => 0, 'color' => 'black', 'opacity' => 0],
    ['id' => 'exit', 'frame' => 7, 'color' => 'black', 'opacity' => 0]];
  $source['tracks'][0]['placement'] = ['position' => ['x' => 160, 'y' => 40], 'size' => ['width' => 80, 'height' => 80]];
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1),
    $this->validator->compile('edge-stage', $source, forBattle: true));
  $tick = $plan->getCommandFrameForAuthoredFrame('source', 2);
  $canvas = CinematicStagePresentation::compose($plan->getCinematicStageFrame($tick), $plan->getCinematicStageSegments($tick),
    $this->root, 640, 360, retainSourceAtViewport: $retained);
  [$image] = $canvas->images;

  expect($image->destination->y < 0)->toBe($retained)
    ->and($canvas->getOverlayProtection())->toEqual([$image->getPaintBounds()]);
  foreach ($canvas->getOverlayProtection() as $area) { $area->assertWithin(640, 360); }
})->with(['retained behind the viewport clip' => true, 'cropped at the edge' => false]);

it('samples stage drawings on the content clock and preserves full-lane inspection', function () {
  $data = makeBattleActionStageSource('source.png');
  $data['tracks'][0]['keyframes'] = [['frame' => 1, 'duration' => 2], ['frame' => 3, 'duration' => 3]];
  $effect = $this->validator->compile('stage-clock', $data, forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .2, .1, .1, .1, .1, .1), source: $effect);
  $tick = $plan->getCommandFrameForAuthoredFrame('source', 2);
  foreach ([false, true, false] as $reduced) {
    $stage = $plan->getCinematicStageFrame($tick, $reduced);
    $all = $plan->getCinematicStageSegments($tick, $reduced);
    $sample = $plan->getCinematicStageSegments($tick, $reduced, $stage->contentFrame);
    expect(array_column($all, 'startFrame'))->toBe([1, 3])
      ->and(array_column($sample, 'startFrame'))->toBe([$reduced ? 3 : 1])
      ->and($plan->getCinematicStageSegments($tick, $reduced))->toBe($all);
  }
});
