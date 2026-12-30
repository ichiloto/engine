<?php

use Ichiloto\Engine\Battle\Actions\AttackAction;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary;
use Ichiloto\Engine\Battle\BattleTurnTimings;
use Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline;
use Ichiloto\Engine\Battle\Presentation\BattleArenaDefinition;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasUiAdapter;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattlerArtwork;
use Ichiloto\Engine\Battle\Presentation\BattlerSlot;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Battle\Presentation\BattlePoseSet;
use Ichiloto\Engine\Battle\Presentation\BattlerPose;
use Ichiloto\Engine\Battle\Presentation\BattleScale;
use Ichiloto\Engine\Battle\Presentation\BattlerScale;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation;
use Ichiloto\Engine\Battle\Presentation\BattleHudSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleUiSkin;
use Ichiloto\Engine\Battle\Presentation\BattleTargetCursor;
use Ichiloto\Engine\Battle\BattleResult;
use Ichiloto\Engine\Battle\Presentation\BattleRewards;
use Ichiloto\Engine\Battle\Presentation\BattleResultsSkin;
use Ichiloto\Engine\Progression\ExperienceAwarder;
use Ichiloto\Engine\Battle\Resolution\CombatRandomSource;
use Ichiloto\Engine\Battle\Resolution\CombatResolver;
use Ichiloto\Engine\Battle\Resolution\SeededCombatRandomSource;
use Ichiloto\Engine\Battle\UI\BattleScreen;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Enemies\Enemy;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Stats;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\IO\Enumerations\Color;
use Ichiloto\Engine\Rendering\Camera;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImagePreflight;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Rendering\Presentation\PresentationColor;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
use Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight;
use Ichiloto\Engine\Scenes\AbstractScene;
use Ichiloto\Engine\Scenes\Battle\BattleConfig;
use Ichiloto\Engine\Scenes\Battle\BattleScene;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Config\PlaySettings;
use Ichiloto\Engine\Util\Debug;
use Ichiloto\Engine\IO\InputManager;
use Ichiloto\Engine\Rendering\Runtime\RendererRuntime;
use Ichiloto\Engine\Rendering\Runtime\RendererRuntimeConfig;
use Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback;
use Ichiloto\Engine\Rendering\Transport\RendererEvent;
use Ichiloto\Engine\Rendering\Transport\RendererProcessConfig;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;
use Tests\Support\Input\FakeRendererTransport;
use Tests\Support\Rendering\RetainedFrameState;

require_once __DIR__ . '/../Support/Input/FakeRendererTransport.php';
require_once __DIR__ . '/../Support/DeclaredRuntimeClock.php';
require_once __DIR__ . '/../Support/Rendering/RetainedFrameState.php';
require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';

/** A battler's own image in a frame, wherever depth ordering put it. */
function graphicalCombatantImage(\Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas $frame, object $battler): ?CanvasImage
{
  return array_find($frame->images, static fn($image): bool => $image->id === 'combatant-' . spl_object_id($battler));
}

/** A writable copy for tests that add or replace battle artwork. */
function createBattleArtworkRoot(string $sourceRoot): string
{
  $root = createTestDirectory('battle-artwork');
  mkdir($root . '/graphical-canvas', recursive: true);
  foreach (['synthetic-143x181.png', 'synthetic-320x180.png'] as $file) {
    copy($sourceRoot . '/graphical-canvas/' . $file, $root . '/graphical-canvas/' . $file);
  }
  return $root;
}

function graphicalBattleFixture(bool $skinned = false, bool $directionalCursor = false, float $partyDepth = 1.0): array
{
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100, attack: 32));
  $party->addMember($hero);
  $enemies = [];
  foreach ([0, 1] as $index) {
    $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
    foreach (['name' => 'Twin', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
      'position' => new Vector2($index * 10 + 1, 1), 'image' => ['ASCII MUST NOT DRAW'], 'imagePath' => '', 'rewards' => new \Ichiloto\Engine\Battle\BattleRewards(0, 0, [])] as $key => $value) {
      new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
    }
    $enemies[] = $enemy;
  }
  $battle = new BattleConfig($party, new Troop('Twins', $enemies, graphicalFormation:
    [getStageSlot(375, 467, 173, 197), getStageSlot(497, 233, 197, 119)]), entryExecutionId: 'fixture-entry');
  $art = new BattlerArtwork('graphical-canvas/synthetic-143x181.png', 143, 181, 71.5, 181);
  $skin = null;
  if ($skinned) {
    $textures = array_fill_keys(['panel', 'quiet', 'track', 'hp', 'mp', 'atb', 'selector', 'target', 'queued'],
      new CanvasNineSlice('test-sprite.png', new SpriteSourceRect(0, 0, 32, 48)));
    $colors = array_fill_keys(['text', 'muted', 'selected', 'focus', 'disabled', 'damage', 'healing', 'mp', 'ink'],
      PresentationColor::rgb(200, 200, 200));
    $skin = new BattleUiSkin($textures, $colors, $directionalCursor
      ? new BattleTargetCursor(array_fill_keys(['above', 'left', 'right'],
        new CanvasNineSlice('test-sprite.png', new SpriteSourceRect(0, 0, 32, 32)))) : null);
  }
  $arena = new BattleArenaDefinition('Test scene',
    new CanvasImage('arena', 'graphical-canvas/synthetic-320x180.png', new CanvasRectangle(0, 0, 1350, 720)));
  $layout = new BattleCanvasLayout(1350, 720, skin: $skin,
    feedbackArea: new CanvasRectangle(0, 80, 1350, 452),
    partySlots: [getStageSlot(969, 265, 143, 181, $partyDepth), getStageSlot(1137, 383, 137, 179, $partyDepth),
      getStageSlot(969, 501, 151, 183, $partyDepth)]);
  return [$battle, new BattlePresentationCatalog(['arena.test' => $arena], ['Hero' => $art], ['Twin' => $art],
    ui: $layout, defaultArena: 'arena.test'), $hero, $enemies];
}

it('declares arena and current projected return resources without advancing the command or resolving combat', function (bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = new \Ichiloto\Engine\Cutscenes\Summons\SummonCompiledCutscene('synthetic-stage', '', fps: 24,
    defaults: ['lengthFrames' => 12, 'stage' => [
      'canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 0, 'restoreFrame' => 8,
      'camera' => [['id' => 'initial', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]],
    ]]);
  $resolved = $cues = 0;
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1), null, $effect),
    $hero, [$enemies[0]], BattlePoseRole::MAGIC,
    static function () use (&$resolved) { $resolved++; }, static function () use (&$cues) { $cues++; });
  $before = array_map(static fn($b) => $b->stats->currentHp, [$hero, ...$enemies]);
  $resources = $presentation->collectReturnResources($playback, 0, $reduced, true, false);
  $frame = $presentation->frame();
  $canvas = \Ichiloto\Engine\Rendering\Assets\AssetHoldCanvas::fromCanvas($frame);
  $expected = array_map(static fn($image) => \Ichiloto\Engine\Rendering\Assets\AssetHoldResource::fromCanvasImage($image, $canvas),
    $frame->images);
  foreach ($expected as $resource) { expect(array_values($resources))->toContainEqual($resource); }
  foreach ($resources as $resource) { expect($resource->drawSize)->not->toBeNull()->and($resource->canvas)->toEqual($canvas); }
  // Ordinary return pictures reuse the scene's display preparations instead of pinning their masters again.
  $sceneResources = $presentation->collectBattleResources();
  foreach ($expected as $resource) { expect($sceneResources)->toHaveKey($resource->getKey()); }
  $restore = $playback->plan->getCommandFrameForAuthoredFrame('target', 8);
  expect($playback->plan->getCinematicReturnFrames())->toBe([$restore])
    ->and($playback->session->currentFrame)->toBe(0)->and($resolved)->toBe(0)->and($cues)->toBe(0)
    ->and(array_map(static fn($b) => $b->stats->currentHp, [$hero, ...$enemies]))->toBe($before)
    ->and($presentation->collectReturnResources($playback, 0, $reduced, true, false))->toEqual($resources);
})->with([false, true]);

it('holds a bounded sampling size for every idle cell that can draw during field zoom', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('test-sprite.png', columns: 2, frames: [0, 1], restFrame: 1);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    actorPoses: ['Hero' => new BattlePoseSet(['idle' => $pose])], ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1)),
    $hero, [$enemies[0]], BattlePoseRole::IDLE, static fn() => null, static fn() => null);
  $unscaled = $presentation->collectReturnResources($playback, 0, false, true, false);
  $prepared = $presentation->collectScaledFieldResources($playback, [1 => 1.12, 2 => 1.25], 0, true, false);
  $normal = array_values(array_filter($unscaled, static fn($item) => $item->asset === 'test-sprite.png'));
  $scaled = array_values(array_filter($prepared, static fn($item) => $item->asset === 'test-sprite.png'));
  expect(count($normal))->toBe(2)->and(count($scaled))->toBe(2);
  foreach ($normal as $cell) {
    $copy = array_values(array_filter($scaled, static fn($item) => $item->sourceRect == $cell->sourceRect))[0];
    expect($copy->drawSize->width)->toBe(ceil($cell->drawSize->width * 1.25))
      ->and($copy->drawSize->height)->toBe(ceil($cell->drawSize->height * 1.25))
      ->and($copy->canvas)->toEqual($cell->canvas);
  }
  expect($playback->elapsedSeconds)->toBe(0.0)
    ->and($presentation->collectScaledFieldResources($playback, [], 0, true, false))->toBe([]);
});

it('prepares every idle cell for each distinct light treatment across repeated zoom samples', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('test-sprite.png', columns: 2, frames: [0, 1], restFrame: 1);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    actorPoses: ['Hero' => new BattlePoseSet(['idle' => $pose])], ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = new \Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline('light', '', fps: 24,
    playbackSegments: [['startFrame' => 2, 'endFrame' => 3, 'layer' => 'tone', 'presentation' => 'graphical',
      'drawCommands' => [['trackId' => 'shade', 'payload' => ['anchor' => 'caster', 'brightness' => .5]]]]],
    defaults: ['lengthFrames' => 5, 'restFrame' => 0]);
  $plan = new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1), target: $effect);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::IDLE,
    static fn() => null, static fn() => null);
  $scales = [];
  foreach (range(0, 4) as $frame) { $scales[$plan->getCommandFrameForAuthoredFrame('target', $frame)] = 1.25; }
  $cells = [];
  foreach ($presentation->collectScaledFieldResources($playback, $scales, 0, true, false) as $resource) {
    if ($resource->asset === 'test-sprite.png') { $cells[$resource->sourceRect->x][] = $resource->base->brightness; }
  }
  expect($cells)->toHaveCount(2);
  foreach ($cells as $brightness) { expect($brightness)->toEqualCanonicalizing([1.0, .5]); }
  expect($playback->elapsedSeconds)->toBe(0.0);
});

it('prepares a reaction when the target enters the zoom and keeps all its visible cells', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $reaction = new BattlerPose('test-sprite.png', columns: 2, frames: [0, 1]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    enemyPoses: ['Twin' => new BattlePoseSet(['damage' => $reaction])], ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('return',
    ['fps' => 24, 'lengthFrames' => 8, 'tracks' => [
      ['id' => 'reaction', 'type' => 'battler-reaction', 'role' => 'damage',
        'keyframes' => [['frame' => 2, 'duration' => 4]]],
      ['id' => 'motion', 'type' => 'battler-motion', 'anchor' => 'target',
        'keyframes' => [['frame' => 2, 'duration' => 2, 'payload' => ['x' => -1000, 'y' => 0]]]],
    ]], forBattle: true);
  $plan = new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1), target: $effect);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::IDLE,
    static fn() => null, static fn() => null);
  $collect = static fn(array $scales): array => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => true,
    static fn(): array => $presentation->collectScaledFieldResources($playback, $scales, 0, true, true));
  $scales = $expected = [];
  foreach (range(0, 7) as $frame) {
    $tick = $plan->getCommandFrameForAuthoredFrame('target', $frame);
    $scales[$tick] = 1.25;
    $single = $collect([$tick => 1.25]);
    $cells = array_filter($single, static fn($resource) => $resource->asset === 'test-sprite.png');
    expect($cells)->toHaveCount(in_array($frame, [4, 5], true) ? 2 : 0);
    $expected += $single;
  }
  expect($collect($scales))->toEqual($expected)->and($playback->elapsedSeconds)->toBe(0.0);
});

it('declares the selected animated pose cells rather than retaining only its current picture', function (bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('test-sprite.png', columns: 2, frames: [0, 1, 0], restFrame: 1);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    actorPoses: ['Hero' => new BattlePoseSet(['idle' => $pose])], ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1)),
    $hero, [$enemies[0]], BattlePoseRole::MAGIC, static fn() => null, static fn() => null);
  $resources = array_values(array_filter($presentation->collectReturnResources($playback, 0, $reduced, true, false),
    static fn($resource) => $resource->asset === 'test-sprite.png'));
  expect(count($resources))->toBe($reduced ? 1 : 2);
  $cells = $reduced ? [1] : [0, 1];
  foreach ($cells as $cell) {
    $art = $pose->getArtworkForCell($this->root, $cell);
    expect(array_column($resources, 'sourceRect'))->toContainEqual($art->sourceRect);
  }
  expect(fn() => $pose->getArtworkForCell($this->root, 2))->toThrow(InvalidArgumentException::class);
})->with([false, true]);

it('connects the real battle screen resource host to the shared retained client without launching a renderer', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $sourceRoot = $this->root;
  $this->root = createTestDirectory('ichiloto-outcome-host-');
  foreach (['test-sprite.png', 'graphical-canvas/synthetic-320x180.png'] as $asset) {
    $parent = dirname($this->root . '/' . $asset);
    if (!is_dir($parent)) { mkdir($parent, recursive: true); }
    copy($sourceRoot . '/' . $asset, $this->root . '/' . $asset);
  }
  \Tests\Support\Rendering\writeTestPng($this->root . '/synthetic-knockout.png', 32, 16);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    enemyPoses: ['Twin' => new BattlePoseSet(['knockout' => new BattlerPose('synthetic-knockout.png', columns: 2, frames: [0, 1])])],
    ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $transport = new FakeRendererTransport();
  $transport->acknowledgeFrames = true;
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    cellWidth: 10, cellHeight: 20, requiredCapabilities: [RendererSessionConfig::ASSET_HOLDS]), $transport);
  $scene->getGame()->useRendererRuntime($runtime);
  $transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"ready","capabilities":["asset_holds","graphical_canvas","sprite_source_rect","canvas_clip_opacity","canvas_image_flip","canvas_region_budget"]}')];
  $preparation = null;
  try {
    $runtime->start('Synthetic resource host', 135, 36);
    $effect = new \Ichiloto\Engine\Cutscenes\Summons\SummonCompiledCutscene('synthetic-stage', '', fps: 24,
      defaults: ['lengthFrames' => 12, 'stage' => [
        'canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 0, 'restoreFrame' => 8,
        'camera' => [['id' => 'initial', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]],
      ]]);
    $playback = new BattleCommandPlayback(new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1), null, $effect),
      $hero, [$enemies[0]], BattlePoseRole::MAGIC, static fn() => null, static fn() => null);
    $preparation = $scene->ui->prepareCommandResources($playback, 0, 2);
    expect($preparation)->not->toBeNull()
      ->and($preparation->pollAt(0))->toBe(\Ichiloto\Engine\Rendering\Assets\AssetHoldPreparationState::WAITING);
    $runtime->present($scene);
    $wire = [];
    foreach ($transport->sent as $message) {
      foreach ($message->payload['operations'] ?? [] as $operation) {
        if (($operation['kind'] ?? null) === 'asset_hold' && $operation['op'] === 'put') { $wire[$operation['id']] = $operation; }
      }
    }
    expect(array_values($wire))->toBe(array_map(static fn($r) => $r->createPutOperation(), $preparation->requests));
    $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'asset_holds',
      'holds' => array_map(static fn($r) => ['id' => $r->id, 'revision' => $r->revision, 'attempt' => 1,
        'state' => 'held', 'regionBytes' => 4096, 'baseBytes' => 0], $preparation->requests),
      'holdCapacity' => createTestAssetHoldCapacity(4096, 1),
    ], JSON_THROW_ON_ERROR))];
    $runtime->pump();
    expect($preparation->pollAt(1))->toBe(\Ichiloto\Engine\Rendering\Assets\AssetHoldPreparationState::READY)
      ->and($playback->session->currentFrame)->toBe(0);
    $initial = $preparation->requests;
    expect(array_map(static fn($r) => $r->resource->asset, $initial))->not->toContain('synthetic-knockout.png');
    $enemies[0]->stats->currentHp = 0;
    $scene->ui->refreshCommandResources($preparation->scope, $playback);
    $outcomes = array_values(array_filter($preparation->scope->getRequests(),
      static fn($r) => $r->resource->asset === 'synthetic-knockout.png'));
    expect($outcomes)->toHaveCount(2)->and($preparation->requests)->toBe($initial)
      ->and($playback->session->currentFrame)->toBe(0)->and($preparation->pollAt(1.5))
      ->toBe(\Ichiloto\Engine\Rendering\Assets\AssetHoldPreparationState::READY);
    foreach ($initial as $request) { expect($preparation->scope->getRequests())->toContain($request); }
    $runtime->present($scene);
    $published = [];
    foreach ($transport->sent as $message) {
      foreach ($message->payload['operations'] ?? [] as $operation) {
        if (($operation['kind'] ?? null) === 'asset_hold' && $operation['op'] === 'put') { $published[] = $operation['value']['asset']; }
      }
    }
    expect($published)->toContain('synthetic-knockout.png');
  } finally { $preparation?->release(); $runtime->shutdown(); }
  expect($runtime->assetHolds->getDesiredRequests())->toBe([]);
});

it('lies a contact shadow under every battler\'s feet, under a hovering flier\'s risen body, and none without compositing', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  new ReflectionProperty(Enemy::class, 'habitat')->setValue($enemies[0], \Ichiloto\Engine\Entities\Enemies\EnemyHabitat::AIR);
  $layout = $catalog->ui;
  $shaded = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: new BattleCanvasLayout(1350, 720, feedbackArea: $layout->feedbackArea, partySlots: $layout->partySlots,
      shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(PresentationColor::rgb(0, 0, 0)), airElevation: .5),
    defaultArena: 'arena.test');
  $plain = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $presentation = GraphicalBattlePresentation::prepare($battle, $shaded, $this->root);
  $frame = $presentation->frame();
  $shadows = array_column(array_filter($frame->composites, static fn($composite) => str_starts_with($composite->id, 'contact-')), null, 'id');
  $image = static fn($frame, $battler) => array_column($frame->images, null, 'id')['combatant-' . spl_object_id($battler)];

  expect(array_keys($shadows))->toEqualCanonicalizing(array_map(static fn($battler) => 'contact-' . spl_object_id($battler), [$hero, ...$enemies]));
  foreach ([$hero, ...$enemies] as $battler) {
    $slot = $presentation->getSlot($battler);
    $shadow = $shadows['contact-' . spl_object_id($battler)];
    // On the ground at the feet, under the bodies.
    expect($shadow->destination->x + $shadow->destination->width / 2)->toEqualWithDelta($slot->x, .5)
      ->and($shadow->destination->y + $shadow->destination->height / 2)->toEqualWithDelta($slot->y, .5)
      ->and($shadow->layer)->toBeLessThan($image($frame, $battler)->layer);
  }
  // The flier's body rises by half its slot height; the grounded twin's does not move.
  $flier = $presentation->getSlot($enemies[0]);
  expect($image($plain->frame(), $enemies[0])->destination->y - $image($frame, $enemies[0])->destination->y)
    ->toEqualWithDelta(min($image($plain->frame(), $enemies[0])->destination->y, .5 * $flier->height * $flier->displayScale), .000001)
    ->and($image($frame, $enemies[1])->destination)->toEqual($image($plain->frame(), $enemies[1])->destination)
    ->and($plain->frame()->composites)->toBeEmpty()
    ->and(array_filter($presentation->frame(compositing: false)->composites, static fn($composite) => str_starts_with($composite->id, 'contact-')))
    ->toBeEmpty();
});

it('sinks a water creature below the surface line, hiding the art beneath it, and ripples the water at its feet', function () {
  [$battle, $catalog, , $enemies] = graphicalBattleFixture();
  foreach ($enemies as $enemy) {
    new ReflectionProperty(Enemy::class, 'habitat')->setValue($enemy, \Ichiloto\Engine\Entities\Enemies\EnemyHabitat::WATER);
  }
  $sunk = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: 'arena.test',
    enemyGrounding: ['Twin' => new \Ichiloto\Engine\Battle\Presentation\BattlerGrounding(elevation: -.25)]);
  $plain = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $presentation = GraphicalBattlePresentation::prepare($battle, $sunk, $this->root);
  $frame = $presentation->frame();
  $softFrame = $presentation->frame(bottomFade: true);
  expect(array_column($softFrame->images, 'id'))->toBe(array_column($frame->images, 'id'));
  foreach ($enemies as $enemy) {
    $slot = $presentation->getSlot($enemy);
    $id = 'combatant-' . spl_object_id($enemy);
    $image = array_column($frame->images, null, 'id')[$id];
    $soft = array_column($softFrame->images, null, 'id')[$id];
    $ripple = array_column($frame->composites, null, 'id')['contact-' . spl_object_id($enemy) . '-front'];
    // Sunk a quarter of its slot's height, only the art above the surface line shows; the ripple's lip lies over it there.
    expect($image->destination->y - array_column($plain->images, null, 'id')[$id]->destination->y)
      ->toEqualWithDelta(.25 * $slot->height * $slot->displayScale, .000001)
      ->and($image->clipRect->y + $image->clipRect->height)->toEqualWithDelta($slot->y, .000001)
      ->and($soft->destination)->toEqual($image->destination)
      ->and($soft->layer)->toBe($image->layer)
      ->and($soft->clipRect)->toBeNull()
      ->and($soft->bottomFade)->not->toBeNull()
      ->and(count(array_unique($soft->bottomFade->line)))->toBeGreaterThan(1)
      ->and($ripple->layer)->toBeGreaterThan($image->layer)
      ->and($ripple->destination->y + $ripple->destination->height / 2)->toEqualWithDelta($slot->y, .5);
  }
});

it('retains enemy artwork through feedback then pulses or fades and clears without render side effects', function (bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $enemy = $enemies[0];
  $events = [];
  $playback = null;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1)),
    $hero, [$enemy], BattlePoseRole::ATTACK, function () use ($enemy): void { $enemy->stats->currentHp = 0; },
    function ($cue) use (&$playback, $enemy, &$events): void {
      if ($cue['type'] === 'commandResolved') { $playback->beginEnemyDefeat($enemy); }
      if ($cue['type'] === 'enemyDefeated') { $events[] = $enemy; }
    });
  $field = new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback);
  $start = $playback->plan->phases['return']['start'] / 120;
  $playback->update($start + .01);
  $id = 'combatant-' . spl_object_id($enemy);
  $frame = $presentation->frame($field, reducedMotion: $reduced);
  $image = array_find($frame->images, static fn($image) => $image->id === $id);
  expect($image)->not->toBeNull()->and($events)->toBeEmpty();
  $tints = array_filter($frame->composites, static fn($tint) => str_starts_with($tint->id, 'enemy-defeat-'));
  expect($tints)->toHaveCount($reduced ? 0 : 1);
  if ($reduced) { expect($image->opacity)->toBeLessThan(1.0); }
  else {
    expect($image->opacity)->toBe(1.0);
    $tint = array_values($tints)[0];
    expect($tint->operations[0]->data['masks'][0]['type'])->toBe('image_alpha')
      ->and($tint->operations[0]->data['masks'][0]['asset'])->toBe($image->asset);
  }
  expect($presentation->frame($field, reducedMotion: $reduced)->toArray())->toBe($frame->toArray())
    ->and($events)->toBeEmpty();
  $style = $playback->defeatStyle;
  $playback->update($style->pulses * $style->pulseSeconds + $style->fadeSeconds / 2 - .01);
  $fading = array_find($presentation->frame($field, reducedMotion: $reduced)->images, static fn($image) => $image->id === $id);
  expect($fading->opacity)->toBeLessThan(1.0)->toBeGreaterThan(0.0)->and($playback->isCompleted)->toBeFalse();
  $playback->update(10);
  expect(array_find($presentation->frame($field, reducedMotion: $reduced)->images, static fn($image) => $image->id === $id))
    ->toBeNull()->and($events)->toBe([$enemy])->and($playback->isCompleted)->toBeTrue();
})->with([false, true]);

it('samples bound condition art from the actual field clock and freezes its reduced-motion rest', function (bool $reduced) {
  $root = createTestDirectory('live-graphical-condition');
  mkdir($root . '/graphical-canvas');
  \Tests\Support\Rendering\writeTestPng($root . '/graphical-canvas/synthetic-320x180.png', 320, 180);
  \Tests\Support\Rendering\writeTestPng($root . '/graphical-canvas/synthetic-143x181.png', 143, 181);
  \Tests\Support\Rendering\writeTestPng($root . '/condition.png', 8, 4);
  mkdir($root . '/Animations/condition-loop', 0777, true);
  file_put_contents($root . '/Animations/condition-loop/condition-loop.timeline.php', '<?php return ' . var_export([
    'fps' => 10, 'lengthFrames' => 2, 'restFrame' => 1, 'playback' => 'loop', 'tracks' => [[
      'id' => 'aura', 'type' => 'image', 'anchor' => 'target', 'attachment' => 'head',
      'asset' => 'condition.png', 'sheet' => ['columns' => 2, 'rows' => 1],
      'keyframes' => [['frame' => 0, 'sourceFrame' => 0], ['frame' => 1, 'sourceFrame' => 1]],
    ]]], true) . ';');
  ConfigStore::put(\Ichiloto\Engine\Util\Config\ProjectConfig::class, new PlaySettings([
    'ui' => ['battle' => ['conditions' => ['states' => ['synthetic' => 'condition-loop']]]]]));
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $hero->addState(new \Ichiloto\Engine\Entities\States\State('synthetic', 'State', 'S'));
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $getImage = fn() => array_find($presentation->frame($field, reducedMotion: $reduced)->images,
    static fn($image) => str_starts_with($image->id, 'command-effect-condition-'));
  expect($getImage()->sourceRect->x)->toBe($reduced ? 4 : 0);
  $field->advancePoseTime(.1);
  expect($getImage()->sourceRect->x)->toBe(4);
  $field->pauseTiming();
  $field->advancePoseTime(100);
  expect($getImage()->sourceRect->x)->toBe(4);
  $field->resumeTiming();
  $field->advancePoseTime(.1);
  expect($getImage()->sourceRect->x)->toBe($reduced ? 4 : 0);
  $hero->removeState('synthetic');
  expect($getImage())->toBeNull();
})->with([false, true]);

it('projects live condition field fallbacks without adding HUD icons or retaining cured states', function (bool $reduced) {
  [$battle, $catalog, $hero] = graphicalBattleFixture(true);
  $hero->addState(new \Ichiloto\Engine\Entities\States\State('synthetic', 'Synthetic state', 'STATE', 'Explain this state.'));
  $hero->setStatStage('speed', -1);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $frame = $presentation->frame(reducedMotion: $reduced);
  $conditions = array_filter($frame->textLayers, static fn($layer) => str_starts_with($layer->id, 'status-badge-')
    && str_ends_with($layer->id, '-label'));
  $conditionLabels = array_merge(...array_map(static fn($layer) => array_column($layer->runs, 'text'), array_values($conditions)));
  expect($conditionLabels)->toBe(['SYN', '-1'])
    ->and(array_filter($frame->textLayers, static fn($layer) => str_starts_with($layer->id, 'command-effect-condition-')))->toBeEmpty()
    ->and($hero->hasState('synthetic'))->toBeTrue();
  $hero->removeState('synthetic');
  $hero->resetStatStages();
  expect(array_filter($presentation->frame(reducedMotion: $reduced)->textLayers,
    static fn($layer) => str_starts_with($layer->id, 'status-badge')))->toBeEmpty();
})->with([false, true]);

it('protects the actual battlers and not the full decorative arena for shared notification placement', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  expect($canvas->protectedAreas)->not->toBeNull()
    ->and(\Ichiloto\Engine\Messaging\Notifications\Presentation\NotificationPlacement::isClear(
      new CanvasRectangle(20, 20, 100, 80), $canvas->getOverlayProtection()))->toBeTrue();
  foreach ($canvas->images as $image) {
    if ($image->id === 'arena') { continue; }
    expect(\Ichiloto\Engine\Messaging\Notifications\Presentation\NotificationPlacement::isClear(
      $image->destination, $canvas->getOverlayProtection()))->toBeFalse();
  }
});

it('keeps battle artwork attached to explicit actor identity after an authored display rename', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $data = (require dirname(__DIR__) . '/Fixtures/Actors/FoundationHero.php')['data'];
  $data['id'] = 'Hero';
  $definition = \Ichiloto\Engine\Entities\Actors\ActorDefinition::fromArray($data);
  $saved = $definition->createCharacter()->toArray();
  $data['name'] = 'Hero Renamed';
  $battle->party->members[0] = \Ichiloto\Engine\Entities\Actors\ActorDefinition::fromArray($data)->createCharacter($saved);
  $frame = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $identity = 'combatant-' . spl_object_id($battle->party->members[0]);
  $party = array_values(array_filter($frame->images, static fn($image) => $image->id === $identity));
  expect($battle->party->members[0]->actorId)->toBe('Hero')->and($battle->party->members[0]->name)->toBe('Hero Renamed')
    ->and($party)->not->toBeEmpty()->and($party[0]->asset)->toBe($catalog->actors['Hero']->asset);
});

function graphicalBattleScene(BattleConfig $battle, ?GraphicalBattlePresentation $presentation,
  ?BattleCanvasLayout $ui = null, ?Ichiloto\Engine\Core\Game $game = null): BattleScene
{
  $scene = new ReflectionClass(BattleScene::class)->newInstanceWithoutConstructor();
  $game ??= graphicalBattleConfigurationScene(null)->getGame();
  new ReflectionProperty(Ichiloto\Engine\Scenes\SceneManager::class, 'game')->setValue($game->sceneManager, $game);
  new ReflectionProperty(AbstractScene::class, 'sceneManager')->setValue($scene, $game->sceneManager);
  new ReflectionProperty(BattleScene::class, 'config')->setValue($scene, $battle);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, $presentation);
  new ReflectionProperty(BattleScene::class, 'battleUiLayout')->setValue($scene, $ui);
  new ReflectionProperty(AbstractScene::class, 'camera')->setValue($scene, new Camera($scene, 135, 36));
  $scene->ui = new BattleScreen($scene);
  return $scene;
}

function graphicalResultsFixtureSkin(): BattleResultsSkin
{
  return new BattleResultsSkin(array_fill_keys(['panel', 'quiet', 'track', 'selector', 'portrait', 'exp', 'divider', 'button'],
    new CanvasNineSlice('test-sprite.png', new SpriteSourceRect(0, 0, 32, 48))),
    array_fill_keys(['text', 'muted', 'accent', 'positive', 'negative', 'ink'], PresentationColor::rgb(220, 220, 220)));
}

function graphicalBattleConfigurationScene(?RendererRuntime $runtime): BattleScene
{
  $game = new class extends Ichiloto\Engine\Core\Game {
    public function __construct() {
      $this->sceneManager = new class extends Ichiloto\Engine\Scenes\SceneManager {
        public function __construct() { $this->scenes = new Assegai\Collections\ItemList(Ichiloto\Engine\Scenes\Interfaces\SceneInterface::class); }
      };
    }
    public function __destruct() {}
  };
  if ($runtime !== null) { $game->useRendererRuntime($runtime); }
  return new class($game) extends BattleScene {
    public function __construct(private Ichiloto\Engine\Core\Game $testGame) {}
    public function getGame(): Ichiloto\Engine\Core\Game { return $this->testGame; }
    public int $composedCanvases = 0;
    public function getPresentationCanvas(): ?PresentationCanvas
    {
      $this->composedCanvases++;
      return parent::getPresentationCanvas();
    }

    // Configuration is under test, not the timed/input-driven transition.
    public function setState(Ichiloto\Engine\Scenes\Battle\States\BattleSceneState $state): void { $this->state = $state; }
  };
}

beforeEach(function () {
  $this->statics = [];
  foreach ([Console::class, ConfigStore::class, InputManager::class, Debug::class, Ichiloto\Engine\Core\Time::class,
    \Ichiloto\Engine\Battle\BattleCommandCatalog::class] as $class) { $this->statics[$class] = new ReflectionClass($class)->getStaticProperties(); }
  $this->logRoot = \getTestTemporaryDirectory() . '/ichiloto-battle-logs-' . bin2hex(random_bytes(5));
  Debug::configure(['log_directory' => $this->logRoot]);
  new ReflectionProperty(Console::class, 'terminalHandedBack')->setValue(null, false);
  Console::setTerminalOutputEnabled(false);
  Console::syncDimensions(135, 36);
  Console::setLayerTracking(true);
  ConfigStore::put(PlaySettings::class, new PlaySettings(['width' => 135, 'height' => 36]));
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class, new PlaySettings([]));
  $this->root = __DIR__ . '/../Fixtures/Renderer';
});

it('samples one sheet geometry per pose batch and picks up replacements in the next batch', function () {
  $name = 'batch-' . bin2hex(random_bytes(6)) . '.png';
  $path = $this->root . '/' . $name;
  $pose = new BattlerPose($name, columns: 2, frames: [0, 1]);
  try {
    \Tests\Support\Rendering\writeTestPng($path, 32, 16);
    $batch = $pose->getArtworkForCells($this->root, [1, 0, 1]);
    expect($batch->current()->sourceRect->x)->toBe(16);
    \Tests\Support\Rendering\writeTestPng($path, 48, 16);
    $batch->next();
    expect($batch->current()->width)->toBe(16)->and($batch->current()->sourceRect->x)->toBe(0);
    $batch->next();
    expect($batch->current()->sourceRect->x)->toBe(16)
      ->and($pose->getArtworkForCells($this->root, [1])->current()->sourceRect->x)->toBe(24)
      ->and($pose->getArtworkForCell($this->root, 1)->width)->toBe(24);
    \Tests\Support\Rendering\writeTestPng($path, 49, 16);
    expect(fn() => $pose->getArtworkForCells($this->root, [0])->current())->toThrow(InvalidArgumentException::class);
  } finally {
    if (is_file($path)) { unlink($path); }
  }
  expect(iterator_to_array($pose->getArtworkForCells($this->root, [])))->toBe([])
    ->and(iterator_to_array($pose->getArtworkForCells($this->root, [0, 1])))->toBe([null, null])
    ->and(fn() => $pose->getArtworkForCells($this->root, [2])->current())->toThrow(InvalidArgumentException::class);
});

final class GraphicalCommandFixtureAction extends \Ichiloto\Engine\Battle\BattleAction
{
  public int $executions = 0;
  public int $hpChange = -7;
  public function execute(\Ichiloto\Engine\Entities\Interfaces\CharacterInterface $actor, array $targets): void
  {
    $this->executions++;
    foreach ($targets as $target) { $target->stats->currentHp += $this->hpChange; }
  }
}

function graphicalCommandRuntime(bool $atb, bool $reduced = false, bool $enemyActs = false, ?BattlePoseSet $poses = null,
  ?string $root = null, bool $warmCommands = true): array
{
  $root ??= __DIR__ . '/../Fixtures/Renderer';
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('test-sprite.png', columns: 2, frames: [0, 1], fps: 8);
  $poses ??= new \Ichiloto\Engine\Battle\Presentation\BattlePoseSet(array_fill_keys(['idle', 'skill', 'damage', 'heal', 'knockout'], $pose));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => $poses], enemyPoses: ['Twin' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
  if ($warmCommands) {
    // Pose and clock assertions below start at a ready command. Cold handoff is exercised separately.
    $facts = new \Ichiloto\Engine\Battle\Presentation\BattleArtworkFacts($root);
    foreach ($poses->getDeclaredPoses() as $declared) { $facts->addPose($declared); }
    $facts->prepare();
  }
  $scene = graphicalBattleScene($battle, $presentation);
  $scene->ui = new class($scene) extends BattleScreen {
    public bool $failRedraw = false;
    public function refreshField(): void {
      if ($this->failRedraw) { throw new RuntimeException('effect redraw offline'); }
      parent::refreshField();
    }
  };
  $game = $scene->getGame();
  $engine = $atb ? new \Ichiloto\Engine\Battle\Engines\ActiveTime\ActiveTimeBattleEngine($game)
    : new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\TraditionalTurnBasedBattleEngine($game);
  $config = $atb ? new \Ichiloto\Engine\Battle\Engines\ActiveTime\ActiveTimeBattleConfig($battle->party, $battle->troop, $scene->ui)
    : new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedBattleConfig($battle->party, $battle->troop, $scene->ui);
  $engine->configure($config);
  $game->setBattleEngine($engine);
  $context = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext(
    $game, $battle->party, $battle->troop, $scene->ui, []);
  new ReflectionProperty(\Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedEngine::class, 'turnStateExecutionContext')->setValue($engine, $context);
  $action = new GraphicalCommandFixtureAction('Fixture');
  $turn = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Turn($enemyActs ? $enemies[0] : $hero);
  $turn->action = $action;
  $turn->targets = [$enemyActs ? $hero : $enemies[0]];
  $context->setTurns([$turn]);
  $engine->setState($engine->actionExecutionState);
  return [$engine, new \Ichiloto\Engine\Battle\Engines\BattleEngineContext($game, $battle->party, $battle->troop, $scene->ui),
    $scene, $presentation, $action, $turn, $context];
}

it('holds a cold ordinary command before its first frame and resolves it once when its source geometry arrives',
  function (bool $atb, bool $enemyActs): void {
    if (!function_exists('imagecreatefrompng') || !function_exists('proc_open')) {
      $this->markTestSkipped('The fixture needs PNG decoding and the PHP worker.');
    }
    $root = createTestDirectory('cold-ordinary-command');
    foreach (['graphical-canvas/synthetic-320x180.png' => [320, 180],
      'graphical-canvas/synthetic-143x181.png' => [143, 181], 'command.png' => [16, 8],
      'transit.png' => [16, 8]] as $asset => [$width, $height]) {
      \Tests\Support\Rendering\writeTestPng($root . '/' . $asset, $width, $height);
    }
    $actionPose = new BattlerPose('command.png', columns: 2, frames: [0, 1], loop: false);
    $move = new BattlerPose('transit.png', columns: 2, frames: [0, 1]);
    [$engine, $context, $scene, , $action, $turn] = graphicalCommandRuntime($atb, enemyActs: $enemyActs,
      poses: new BattlePoseSet(['skill' => $actionPose, 'move' => $move]), root: $root, warmCommands: false);
    $delta = new ReflectionProperty(\Ichiloto\Engine\Core\Time::class, 'deltaTime');
    $stages = [];
    \Ichiloto\Engine\Diagnostics\LatencyTrace::configure(static function (array $record) use (&$stages): void {
      if (str_starts_with($record['stage'], 'battle.command.')) { $stages[] = $record['stage']; }
    });
    try {
      $delta->setValue(null, 2);
      $engine->run($context);
      $field = $scene->ui->fieldWindow;
      expect($field->getCommandPlayback())->toBeNull()->and($action->executions)->toBe(0)
        ->and($stages)->toBe(['battle.command.committed']);
      $deadline = hrtime(true) + 5_000_000_000;
      do {
        usleep(2_000);
        $engine->run($context);
        $playback = $field->getCommandPlayback();
      } while ($playback === null && hrtime(true) < $deadline);
      expect($playback)->not->toBeNull()->and($playback->session->currentFrame)->toBe(0)
        ->and($action->executions)->toBe(0)->and($turn->targets[0]->stats->currentHp)->toBe(100)
        ->and($stages)->toBe(['battle.command.committed', 'battle.command.playback_started']);
      $delta->setValue(null, 10);
      $engine->run($context);
      expect($action->executions)->toBe(1)->and($turn->targets[0]->stats->currentHp)->toBe(93);
    } finally {
      $engine->stop();
      \Ichiloto\Engine\Diagnostics\LatencyTrace::configure();
    }
  })->with([false, true])->with([false, true]);

function graphicalCompletePoseSet(): BattlePoseSet
{
  $roles = [];
  foreach (['idle', 'attack', 'skill', 'magic', 'item', 'guard', 'afflicted', 'enhanced', 'knockout', 'summon', 'damage', 'heal'] as $index => $role) {
    $roles[$role] = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 3,
      frames: [$index], restFrame: $index, pivotY: .9);
  }
  return new BattlePoseSet($roles, displayWidth: 143);
}

it('removes acting markers and labels while preserving command advance and return', function (bool $skinned, bool $party, bool $reduced, float $partyDepth) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(skinned: $skinned, partyDepth: $partyDepth);
  $poses = new BattlePoseSet([
    'idle' => new BattlerPose('graphical-canvas/synthetic-143x181.png', pivotX: .3, pivotY: .75),
    'attack' => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 2, frames: [0, 1], pivotX: .8, pivotY: .65),
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => $poses], enemyPoses: ['Twin' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $actor = $party ? $hero : $enemies[0];
  $slot = $presentation->getSlot($actor);
  $reference = $party ? $catalog->actors['Hero'] : $catalog->enemies['Twin'];
  $base = $slot->place($reference);
  $id = 'combatant-' . spl_object_id($actor);
  $resting = array_find($presentation->frame($field)->images, static fn($image) => $image->id === $id)->destination;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
      new \Ichiloto\Engine\Battle\BattleTurnTimings(.2, .3, .3, .3, .3, .3, .3)),
    $actor, [], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $field->setCommandPlayback($playback);
  $assertFrame = function () use ($field, $presentation, $actor, $slot, $base, $reference, $poses, $party, $reduced, $playback, $id): void {
    $canvas = $presentation->frame($field);
    expect(array_filter([...$canvas->images, ...$canvas->indicators],
      static fn($layer) => str_starts_with($layer->id, 'acting-')))->toBe([]);
    foreach ($canvas->textLayers as $layer) {
      expect(array_column($layer->runs, 'text'))->not->toContain('Acting');
    }
    $bounds = array_find($canvas->images, static fn($image) => $image->id === $id)->destination;
    $role = $playback->getPoseRole($actor);
    $pose = $poses->getPose($role)->getArtwork($this->root,
      $role === BattlePoseRole::IDLE ? 0 : $playback->getPoseElapsedSeconds($actor), $reduced);
    $posed = $slot->placeAtScale($pose, $base->width / $reference->width / $slot->displayScale);
    $advance = $reduced ? 0 : ($party ? -1 : 1) * $slot->width * .25 * $playback->getAdvanceFraction();
    expect($bounds->x)->toEqualWithDelta($posed->x + $advance, .000001)
      ->and($bounds->y)->toEqualWithDelta($posed->y, .000001)
      ->and($bounds->width)->toEqualWithDelta($posed->width, .000001)
      ->and($bounds->height)->toEqualWithDelta($posed->height, .000001);
  };
  $assertFrame();
  foreach ([.1, .15, .4, .4, .3, .25, .5] as $delta) {
    $playback->update($delta);
    $assertFrame();
  }
  expect($playback->isCompleted)->toBeTrue();
  $field->setCommandPlayback(null);
  $canvas = $presentation->frame($field);
  expect(array_find($canvas->images, static fn($image) => $image->id === $id)->destination)->toEqual($resting)
    ->and($actor->stats->currentHp)->toBe(100);
})->with([false, true])->with([false, true])->with([false, true])->with([1.0, 1.05]);

it('draws only command-owned flash-step echoes and seeks the same atlas cells out of order', function (bool $targetClock,
  \Ichiloto\Engine\Animations\ActionMovement $movement) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 2, frames: [2],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0, 1], exitFrames: [3], guardFrame: 4);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[969, 265], [700, 265]], 700, 265, -1, 600, 900);
  $effect = $targetClock ? new \Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline('flash', '',
    fps: 24, defaults: ['lengthFrames' => 1, 'poseClock' => 'target']) : null;
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $effect, travel: $travel, actionPoseOverride: $pose, flashStep: new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2));
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $echoes = static fn($frame): array => array_values(array_filter($frame->canvas->images,
    static fn(CanvasImage $image): bool => str_starts_with($image->id, 'command-echo-')));
  foreach ([0, 99, 180, 214] as $frame) {
    expect(graphicalCombatantImage($preview->getFrameAtIndex($frame)->canvas, $hero)->sourceRect?->y)->toBe(90);
  }
  $transit = $preview->getFrameAtIndex(110);
  expect(graphicalCombatantImage($preview->getFrameAtIndex(107)->canvas, $hero)->sourceRect->x)->toBe(0)
    ->and(graphicalCombatantImage($preview->getFrameAtIndex(108)->canvas, $hero)->sourceRect->x)->toBe(80)
    ->and($echoes($transit))->toHaveCount(2)
    ->and(graphicalCombatantImage($transit->canvas, $hero)->sourceRect->x)->toBe(80)
    ->and($echoes($preview->getFrameAtIndex(115)))->toBe([])
    ->and(graphicalCombatantImage($preview->getFrameAtIndex(115)->canvas, $hero)->sourceRect->x)->toBe(160)
    ->and($echoes($preview->getFrameAtIndex(110, true)))->toBe([])
    ->and($echoes($preview->getFrameAtIndex(110)))->toEqual($echoes($transit));

  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => false]]));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => new BattlePoseSet([], actionPoses: [1 => $pose])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $context = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext(
    $scene->getGame(), $battle->party, $battle->troop, $scene->ui, []);
  $impacts = 0;
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $hero, [$enemies[0]],
    new \Ichiloto\Engine\Battle\Actions\AttackAction('Attack'), '',
    new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), null, $effect,
    function () use (&$impacts): void { $impacts++; }, static fn() => [], static fn() => null,
    movement: $movement, animationId: 1, flashStep: $plan->flashStep);
  $runner->begin();
  expect(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $hero)->sourceRect?->y)->toBe(90);
  $runner->update(110 / 120);
  expect($runner->playback->presentationFailure)->toBeNull()
    ->and($runner->playback->plan->travel?->isPossible)->toBeTrue()
    ->and($runner->playback->getFlashStepEchoes())->toHaveCount(2)
    ->and(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $hero)->sourceRect?->x)->toBe(80)
    ->and($impacts)->toBe(0);
  $routed = $runner->playback->plan->travel;
  $arrival = $routed->getPositionAtProgress(1);
  $targetGround = $presentation->getSlot($enemies[0]);
  $past = ($arrival->x - $targetGround->x) * $routed->facingSign > 0;
  $pastTarget = $movement === \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP_PAST_TARGET;
  expect($past)->toBe($pastTarget);
  if ($pastTarget) {
    $ground = $presentation->layout->getGround($presentation->arena);
    expect($arrival->y)->toBeGreaterThanOrEqual($ground->top)->toBeLessThanOrEqual($ground->bottom);
    $film = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $runner->playback->plan, $hero,
      [$enemies[0]], BattlePoseRole::ATTACK, $catalog, $this->root);
    $held = graphicalCombatantImage($film->getFrameAtIndex($runner->playback->plan->phases['target']['start'])->canvas, $hero);
    $standing = $presentation->frame();
    $rows = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getSolidRowsForImages($this->root,
      [$held, ...array_map(static fn($battler) => graphicalCombatantImage($standing, $battler), $enemies)]);
    expect($rows[0]['rows'])->not->toBeEmpty();
    foreach (array_slice($rows, 1) as $other) {
      foreach (array_intersect_key($rows[0]['rows'], $other['rows']) as $y => [$left, $right]) {
        expect($other['rows'][$y][1] < $left || $other['rows'][$y][0] > $right)->toBeTrue();
      }
    }
  }
  $runner->update(2);
  expect($impacts)->toBe(1)->and($runner->playback->getFlashStepEchoes())->toBe([]);
  $runner->dispose();
  expect($scene->ui->fieldWindow->getCommandPlayback())->toBeNull();
})->with([false, true])->with([
  \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP,
  \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP_PAST_TARGET,
]);

it('draws authored wake only during transit behind the moving actor with reversed return art', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, columns: 4, rows: 2, frames: [2],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0, 1, 2], exitFrames: [3, 2, 1], guardFrame: 4);
  $travel = new \Ichiloto\Engine\Battle\Presentation\BattleTravelPlan([[969, 265], [700, 265]], 700, 265, -1, 600, 900);
  $crop = new SpriteSourceRect(20, 20, 100, 25);
  $wake = new \Ichiloto\Engine\Animations\FlashStepWake($asset, $crop, .3, .6, .08, -.4, .02, .2, [25, 34, 25]);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    travel: $travel, actionPoseOverride: $pose,
    flashStep: new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2,
      placeTransitOnPoseKeys: true, wake: $wake));
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $unit = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->getSlot($hero)->height;
  $read = static fn($frame, bool $reduced = false) => array_find($preview->getFrameAtIndex($frame, $reduced)->canvas->images,
    static fn(CanvasImage $image): bool => $image->id === 'command-transit-wake');
  foreach ([99, 115, 164, 180, 214] as $frame) { expect($read($frame))->toBeNull(); }
  foreach ([100 => .25, 105 => .34, 114 => .25, 165 => .25, 170 => .34, 179 => .25] as $frame => $opacity) {
    $image = $read($frame);
    $body = graphicalCombatantImage($preview->getFrameAtIndex($frame)->canvas, $hero);
    $pivotX = $body->destination->x + $body->destination->width * $pose->pivotX;
    $pivotY = $body->destination->y + $body->destination->height * $pose->pivotY;
    $returning = $frame >= 165;
    $width = round(min(.6 * $unit, .3 * $unit + 269 * .2));
    $x = $returning ? $pivotX - $width : $pivotX + .02 * $unit;
    expect($image->flipX)->toBe($returning)->and($image->opacity)->toBe($opacity)
      ->and($image->layer)->toBeLessThan($body->layer)->and($image->sourceRect)->toEqual($crop)
      ->and($image->destination->width)->toBe($width)->and($image->destination->height)->toBe(round(.08 * $unit))
      ->and($image->destination->x)->toBe(round($x))->and($image->destination->y)->toBe(round($pivotY - .4 * $unit))
      ->and($read($frame, true))->toBeNull();
  }
});

it('keeps the held landing clear when the target advances to a wider resting cell', function () {
  if (!function_exists('imagecreatetruecolor')) { $this->markTestSkipped('Requires GD for the synthetic battle atlas.'); }
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $this->root = createBattleArtworkRoot($this->root);
  $asset = 'graphical-canvas/landing-idle-atlas.png';
  $atlas = imagecreatetruecolor(400, 181);
  imagealphablending($atlas, false);
  imagesavealpha($atlas, true);
  imagefill($atlas, 0, 0, imagecolorallocatealpha($atlas, 0, 0, 0, 127));
  $solid = imagecolorallocatealpha($atlas, 210, 110, 65, 0);
  imagefilledrectangle($atlas, 150, 35, 179, 180, $solid);
  imagefilledrectangle($atlas, 350, 35, 379, 180, $solid);
  imagefilledrectangle($atlas, 200, 35, 349, 120, $solid);
  expect(imagepng($atlas, $this->root . '/' . $asset))->toBeTrue();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 2, frames: [2],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0, 1], exitFrames: [3], guardFrame: 4);
  $createCatalog = static fn(array $frames): BattlePresentationCatalog => new BattlePresentationCatalog(
    $catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => new BattlePoseSet([], actionPoses: [1 => $pose])],
    enemyPoses: ['Twin' => new BattlePoseSet(['idle' => new BattlerPose($asset, columns: 2, frames: $frames, fps: 2)])]);
  $fixed = $createCatalog([0]);
  $animated = $createCatalog([0, 1]);
  $target = [$enemies[0]];
  $movement = \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP_PAST_TARGET;
  $plan = fn(BattlePresentationCatalog $candidate) => GraphicalBattlePresentation::prepare($battle, $candidate, $this->root)
    ->planActionTravel($hero, $target, new AttackAction('Attack'), animationId: 1, movement: $movement);
  $unsafe = $plan($fixed);
  $safe = $plan($animated);
  expect($unsafe->isPossible)->toBeTrue()->and($safe->isPossible)->toBeTrue();
  $flash = new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 0);
  $overlapsAtArrival = function ($route) use ($flash, $pose, $battle, $hero, $target, $animated): bool {
    $timeline = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
      travel: $route, actionPoseOverride: $pose, flashStep: $flash);
    $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $timeline, $hero,
      $target, BattlePoseRole::ATTACK, $animated, $this->root);
    $frame = $preview->getFrameAtIndex($timeline->phases['target']['start'])->canvas;
    $standing = graphicalCombatantImage($frame, $target[0]);
    expect($standing->sourceRect?->x)->toBe(200);
    [$held, $enemy] = array_column(\Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getSolidRowsForImages(
      $this->root, [graphicalCombatantImage($frame, $hero), $standing]), 'rows');
    foreach (array_intersect_key($held, $enemy) as $row => [$left, $right]) {
      if ($right >= $enemy[$row][0] && $left <= $enemy[$row][1]) { return true; }
    }
    return false;
  };
  expect($overlapsAtArrival($unsafe))->toBeTrue()->and($overlapsAtArrival($safe))->toBeFalse();
});

it('uses the same ranged action variant for the landing reach and the drawn atlas cell', function (bool $far) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $baseline = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $ranges = array_map(static fn($enemy) => $baseline->measureActionRange($hero, [$enemy]), $enemies);
  asort($ranges, SORT_NUMERIC);
  [$nearIndex, $farIndex] = array_keys($ranges);
  expect($ranges[$farIndex])->toBeGreaterThan($ranges[$nearIndex]);
  $minDistance = ($ranges[$nearIndex] + $ranges[$farIndex]) / 2;
  $target = $enemies[$far ? $farIndex : $nearIndex];
  $reach = new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(.5, -.1);
  $farReach = new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(.7, -.2);
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 2, frames: [2],
    fps: 24, loop: false, impactFrame: 0, reach: $reach, entryFrames: [0, 1], exitFrames: [3], guardFrame: 4,
    farPose: new \Ichiloto\Engine\Battle\Presentation\BattlePoseRangeVariant($minDistance, [5], $farReach,
      new \Ichiloto\Engine\Rendering\Presentation\PresentationSpritePivot(.45, .95)));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => new BattlePoseSet([], actionPoses: [1 => $pose])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $travel = $presentation->planActionTravel($hero, [$target], new AttackAction('Contact'), animationId: 1,
    movement: \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP);
  expect($travel->isPossible)->toBeTrue()->and($travel->usesFarPose)->toBe($far);
  $base = graphicalCombatantImage($presentation->frame(), $hero);
  $unit = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, $base)['bounds']->height;
  $offset = ($far ? $farReach : $reach)->getCanvasOffset($unit);
  $end = $travel->getPositionAtProgress(1);
  expect($end->x - $travel->contactX)->toEqualWithDelta($offset->x, .00001)
    ->and($travel->contactY - $end->y)->toEqualWithDelta($offset->y, .00001);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    travel: $travel, actionPoseOverride: $pose, flashStep: new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2));
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$target],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $arrival = graphicalCombatantImage($preview->getFrameAtIndex(115)->canvas, $hero)->destination;
  expect($arrival->x + $arrival->width * ($far ? .45 : .5))->toEqualWithDelta($end->x, .00001)
    ->and($arrival->y + $arrival->height * ($far ? .95 : 1))->toEqualWithDelta($end->y, .00001);
  $read = static fn(int $frame) => graphicalCombatantImage($preview->getFrameAtIndex($frame)->canvas, $hero)->sourceRect;
  expect([$read(115)->x, $read(115)->y])->toBe($far ? [80, 90] : [160, 0])
    ->and([$read(110)->x, $read(110)->y])->toBe([80, 0])
    ->and([$read(170)->x, $read(170)->y])->toBe([240, 0])
    ->and([$read(180)->x, $read(180)->y])->toBe([0, 90]);
})->with([false, true]);

it('selects an arrival pose before travel from guard to the exact visible aim point', function (bool $higher) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $target = $enemies[$higher ? 1 : 0];
  $up = new \Ichiloto\Engine\Battle\Presentation\BattlePoseAngleVariant(-180, 0, [5, 6],
    new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(.85, -.33),
    new \Ichiloto\Engine\Rendering\Presentation\PresentationSpritePivot(.45, .95));
  $down = new \Ichiloto\Engine\Battle\Presentation\BattlePoseAngleVariant(0, 180, [2],
    new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(.7, -.2));
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 2, frames: [3],
    fps: 24, loop: false, impactFrame: 0, entryFrames: [0, 1], exitFrames: [3], guardFrame: 4, arrivalPoses: [$up, $down]);
  $aim = new \Ichiloto\Engine\Battle\Presentation\BattlerStrikePoint(.8, .8);
  $layout = new BattleCanvasLayout(1350, 720, partySlots: [getStageSlot(969, 275, 143, 181)]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet([], actionPoses: [1 => $pose])],
    enemyStrikePoints: ['Twin' => $aim]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $action = new AttackAction('Contact');
  $travel = $presentation->planActionTravel($hero, [$target], $action, animationId: 1,
    movement: \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP);
  $selected = $higher ? $up : $down;
  expect($travel->isPossible)->toBeTrue()->and($travel->arrivalPose)->toBe($selected);
  $frame = $presentation->frame();
  $visible = fn($canvas, $battler) => \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds(
    $this->root, graphicalCombatantImage($canvas, $battler))['bounds'];
  $expectedAim = $aim->getCanvasPosition($visible($frame, $target));
  $source = $visible($frame, $hero);
  $reach = $selected->reach->getCanvasOffset($source->height);
  $end = $travel->getPositionAtProgress(1);
  expect($travel->contactX)->toBe($expectedAim->x)->and($travel->contactY)->toBe($expectedAim->y)
    ->and($end->x + $travel->facingSign * $reach->x)->toEqualWithDelta($expectedAim->x, .00001)
    ->and($end->y + $reach->y)->toEqualWithDelta($expectedAim->y, .00001);

  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    travel: $travel, actionPoseOverride: $pose, flashStep: new \Ichiloto\Engine\Animations\FlashStepTiming(24, 20, 3, 10, 3, 7, 2));
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$target],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $guard = $visible($preview->getFrameAtIndex(90)->canvas, $hero);
  expect($expectedAim->y < $guard->y + $guard->height / 2)->toBe($higher);
  // The higher target still lies below the home centre. Using Idle here selects the other band.
  expect($expectedAim->y)->toBeGreaterThan($source->y + $source->height / 2);
  $arrival = graphicalCombatantImage($preview->getFrameAtIndex(115)->canvas, $hero);
  expect([$arrival->sourceRect->x, $arrival->sourceRect->y])->toBe($higher ? [80, 90] : [160, 0])
    ->and($arrival->destination->x + $arrival->destination->width * ($selected->pivot?->x ?? .5))->toEqualWithDelta($end->x, .00001)
    ->and($arrival->destination->y + $arrival->destination->height * ($selected->pivot?->y ?? 1))->toEqualWithDelta($end->y, .00001)
    ->and($pose->getRecoverySeconds(arrivalPose: $selected))->toEqualWithDelta(count($selected->frames) / 24, .00001);
  $atRest = graphicalCombatantImage($preview->getFrameAtIndex(115, true)->canvas, $hero);
  expect([$atRest->sourceRect->x, $atRest->sourceRect->y])->toBe([0, 0]);

  // With no authored contact, an arrival angle still uses visual aim, while landing uses ground-relative reach.
  $unmarkedCatalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet([], actionPoses: [1 => $pose])]);
  $unmarked = GraphicalBattlePresentation::prepare($battle, $unmarkedCatalog, $this->root);
  $unmarkedTravel = $unmarked->planActionTravel($hero, [$target], $action, animationId: 1,
    movement: \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP);
  $targetBody = $visible($unmarked->frame(), $target);
  $targetFoot = $unmarked->getSlot($target);
  $expectedArrival = $targetBody->y + $targetBody->height / 2 < $guard->y + $guard->height / 2 ? $up : $down;
  $unmarkedReach = $expectedArrival->reach->getCanvasOffset($source->height);
  expect($unmarkedTravel->isPossible)->toBeTrue()
    ->and($unmarkedTravel->arrivalPose)->toBe($expectedArrival)
    ->and($unmarkedTravel->getPositionAtProgress(1)->y)->toEqualWithDelta($targetFoot->y, .00001)
    ->and($unmarkedTravel->contactY)->toEqualWithDelta($targetFoot->y + $unmarkedReach->y, .00001);
})->with([false, true]);

it('holds a stationary action rest cell through a later impact under reduced motion', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, columns: 2, frames: [0], fps: 24,
    loop: false, restFrame: 1, impactFrame: 0);
  $effect = new \Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline('held-strike', '', fps: 24,
    cueSchedule: [['id' => 'contact', 'type' => 'applyEffect', 'frame' => 4, 'payload' => []]],
    defaults: ['lengthFrames' => 8, 'poseClock' => 'target']);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $effect, actionPoseOverride: $pose);
  $impact = array_find($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['type'] === 'commandImpact')['frame'];
  expect($impact)->toBeGreaterThan($plan->actionPoseEndFrame);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $getImage = static fn(int $frame, bool $reduced): CanvasImage =>
    graphicalCombatantImage($preview->getFrameAtIndex($frame, $reduced)->canvas, $hero);
  expect($getImage($impact - 1, true)->sourceRect?->x)->toBe(160)
    ->and($getImage($impact, true)->sourceRect?->x)->toBe(160)
    ->and($getImage($impact + 1, true)->asset)->not->toBe($asset)
    ->and($getImage($impact, false)->asset)->not->toBe($asset);
});

it('does not replace removed acting markers with text when battler artwork is unavailable', function (bool $skinned) {
  [$battle, $catalog, $hero] = graphicalBattleFixture(skinned: $skinned);
  $catalog = new BattlePresentationCatalog($catalog->arenas, [], $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->stepPartyBattlerForward($hero, 0);
  $canvas = $presentation->frame($field);
  $labels = array_merge(...array_map(static fn($layer) => array_column($layer->runs, 'text'), $canvas->textLayers));
  expect($labels)->toContain('Hero')->not->toContain('Acting')
    ->and(array_filter([...$canvas->images, ...$canvas->indicators],
      static fn($layer) => str_starts_with($layer->id, 'acting-')))->toBe([]);
})->with([false, true]);

it('draws an attached effect from the current pose cell and the reduced-motion rest cell', function (bool $reduced) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $points = [
    ['cell' => 0, 'name' => 'charge', 'point' => ['x' => .2, 'y' => .35]],
    ['cell' => 1, 'name' => 'charge', 'point' => ['x' => .7, 'y' => .6]],
  ];
  $pose = new BattlerPose($asset, columns: 2, frames: [0, 1], fps: 4, loop: false,
    restFrame: 1, attachmentPoints: $points);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $effect = (new EffectTimelineLibrary($this->root))->compile('pose-charge',
    ['fps' => 10, 'lengthFrames' => 6, 'restFrame' => 0, 'tracks' => [[
      'id' => 'charge', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster',
      'attachmentPoint' => 'charge', 'keyframes' => [['frame' => 0, 'duration' => 6]],
    ]]], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect);
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    function () use (&$hits): void { ++$hits; }, static fn() => null);
  $field->setCommandPlayback($playback);
  $playback->update($plan->phases['target']['start'] / 120);
  $assertProjection = function () use ($presentation, $field, $hero, $points): int {
    $frame = $presentation->frame($field);
    $body = graphicalCombatantImage($frame, $hero);
    $effect = array_find($frame->images, static fn($image) => str_contains($image->id, 'charge'));
    expect($body)->not->toBeNull()->and($effect)->not->toBeNull();
    $cell = intdiv($body->sourceRect->x, $body->sourceRect->width);
    $point = $points[$cell]['point'];
    expect($effect->destination->x + $effect->destination->width / 2)
      ->toEqualWithDelta($body->destination->x + $body->destination->width * ($body->flipX ? 1 - $point['x'] : $point['x']), .000001)
      ->and($effect->destination->y + $effect->destination->height / 2)
      ->toEqualWithDelta($body->destination->y + $body->destination->height * ($body->flipY ? 1 - $point['y'] : $point['y']), .000001);
    return $cell;
  };
  expect($assertProjection())->toBe($reduced ? 1 : 0);
  $playback->update(.2);
  expect($assertProjection())->toBe(1)->and($playback->presentationFailure)->toBeNull()->and($hits)->toBe(0);
  $playback->update(10);
  expect($hits)->toBe(1);
})->with([false, true]);

it('holds a detached effect at the exact release position across skipped draws and later poses', function (bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, columns: 4, frames: [0, 1, 2], fps: 4, loop: false,
    restFrame: 3, impactFrame: 1, attachmentPoints: [
      ['cell' => 0, 'name' => 'release', 'point' => ['x' => .2, 'y' => .25]],
      ['cell' => 1, 'name' => 'release', 'point' => ['x' => .7, 'y' => .5]],
      ['cell' => 3, 'name' => 'release', 'point' => ['x' => .3, 'y' => .75]],
    ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $timeline = (new EffectTimelineLibrary($this->root))->compile('detach-glow', [
    'fps' => 10, 'lengthFrames' => 10, 'restFrame' => 1, 'poseSyncFrame' => 1, 'tracks' => [[
      'id' => 'trail', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster',
      'attachmentPoint' => 'release', 'detachFrame' => 1, 'keyframes' => [['frame' => 0, 'duration' => 10]],
    ]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 1]],
  ], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $timeline, actionPose: $pose);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, $enemies,
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $release = $plan->getCommandFrameForAuthoredFrame('target', 1);
  $effectAt = static fn($frame) => array_find($frame->canvas->images, static fn($image) => str_contains($image->id, 'trail'));
  $before = $preview->getFrameAtIndex($release - 1, $reduced);
  $at = $preview->getFrameAtIndex($release, $reduced);
  $after = $preview->getFrameAtIndex($release + 36, $reduced);
  $releaseBody = graphicalCombatantImage($at->canvas, $hero);
  $afterBody = graphicalCombatantImage($after->canvas, $hero);
  expect($releaseBody->sourceRect->x)->toBe($reduced ? 240 : 80)
    ->and($afterBody->sourceRect->x)->toBe($reduced ? 240 : 160)
    ->and($effectAt($after)->destination->toArray())->toBe($effectAt($at)->destination->toArray())
    ->and($effectAt($at)->destination->x + $effectAt($at)->destination->width / 2)
    ->toEqualWithDelta($releaseBody->destination->x + $releaseBody->destination->width * ($reduced ? .3 : .7), .000001);
  if (!$reduced) { expect($effectAt($before)->destination->x)->not->toBe($effectAt($at)->destination->x); }
  expect($after->diagnostics)->toBe([]);

  // A single tick crosses release and impact before the first draw.
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function () use ($hero, &$hits): void { $hero->stats->currentHp = 0; ++$hits; }, static fn() => null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $presentation->bindCommandPosePoints($playback, $reduced, 0);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->setCommandPlayback($playback);
  $playback->begin();
  $playback->update(($release + 36) / 120);
  $canvas = $presentation->frame($field, reducedMotion: $reduced);
  $drawn = array_find($canvas->images, static fn($image) => str_contains($image->id, 'trail'));
  expect($hits)->toBe(1)->and($drawn->destination->toArray())->toBe($effectAt($at)->destination->toArray());
  $playback->cancel();
  $canvas = $presentation->frame($field, reducedMotion: $reduced);
  expect(array_find($canvas->images, static fn($image) => str_contains($image->id, 'trail')))->toBeNull()
    ->and($hits)->toBe(1);
})->with([false, true]);

it('flies from the release pose through the ordered recipients and holds the wake on its sampled path', function (bool $single) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $targets = $single ? [$enemies[1]] : [$enemies[1], $enemies[0]];
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .5]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $track = ['type' => 'image', 'asset' => $asset, 'anchor' => 'caster', 'attachmentPoint' => 'launch', 'detachFrame' => 1, 'facing' => 'east',
    'keyframes' => [['frame' => 1, 'duration' => 9]]];
  $authored = ['fps' => 10, 'lengthFrames' => 10, 'restFrame' => 8,
    'tracks' => [
      ['id' => 'projectile', ...$track, 'flight' => ['arrivalFrame' => 8]],
      ['id' => 'wake', ...$track, 'flight' => ['arrivalFrame' => 8, 'holdFrame' => 4]],
    ],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 8]]];
  $library = new EffectTimelineLibrary($this->root);
  $timeline = $library->compile('flight-effect', $authored, true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $timeline);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, $targets,
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $start = $plan->getCommandFrameForAuthoredFrame('target', 1);
  $hold = $plan->getCommandFrameForAuthoredFrame('target', 4);
  $end = $plan->getCommandFrameForAuthoredFrame('target', 8);
  $startFrame = $preview->getFrameAtIndex($start);
  $arrival = $preview->getFrameAtIndex($end);
  $held = $preview->getFrameAtIndex($hold);
  $reduced = $preview->getFrameAtIndex($start, true);
  $center = static fn(CanvasImage $image): array => [
    $image->destination->x + $image->destination->width / 2,
    $image->destination->y + $image->destination->height / 2,
  ];
  $getEffect = static fn($frame, string $id): CanvasImage =>
    array_find($frame->canvas->images, static fn($image) => str_contains($image->id, 'target-' . $id . '-'));
  $assertSample = static function ($releaseFrame, array $actual) use ($center, $hero, $targets, $start, $hold, $end): void {
    $source = $center(graphicalCombatantImage($releaseFrame->canvas, $hero));
    $first = $center(graphicalCombatantImage($releaseFrame->canvas, $targets[0]));
    $last = $center(graphicalCombatantImage($releaseFrame->canvas, $targets[array_key_last($targets)]));
    $firstLeg = hypot($first[0] - $source[0], $first[1] - $source[1]);
    $nextLeg = hypot($last[0] - $first[0], $last[1] - $first[1]);
    $sampleDistance = ($firstLeg + $nextLeg) * ($hold - $start) / ($end - $start);
    [$from, $to, $fraction] = $sampleDistance <= $firstLeg
      ? [$source, $first, $sampleDistance / $firstLeg]
      : [$first, $last, ($sampleDistance - $firstLeg) / $nextLeg];
    expect($actual[0])->toEqualWithDelta($from[0] + ($to[0] - $from[0]) * $fraction, .000001)
      ->and($actual[1])->toEqualWithDelta($from[1] + ($to[1] - $from[1]) * $fraction, .000001);
  };
  $atHold = $center($getEffect($held, 'projectile'));
  $assertSample($startFrame, $atHold);
  $assertSample($reduced, $center($getEffect($reduced, 'wake')));
  $lastTarget = $targets[array_key_last($targets)];
  expect($center($getEffect($startFrame, 'projectile')))->toBe($center(graphicalCombatantImage($startFrame->canvas, $hero)))
    ->and($center($getEffect($arrival, 'projectile')))->toBe($center(graphicalCombatantImage($startFrame->canvas, $lastTarget)))
    ->and($center($getEffect($arrival, 'wake')))->toBe($atHold)
    ->and($center($getEffect($reduced, 'projectile')))->toBe($center(graphicalCombatantImage($reduced->canvas, $lastTarget)))
    ->and($arrival->diagnostics)->toBe([])
    ->and($reduced->diagnostics)->toBe([]);

  $startRotated = $preview->getFrameAtIndex($start, imageRotation: true);
  $endRotated = $preview->getFrameAtIndex($end, imageRotation: true);
  $origin = $center(graphicalCombatantImage($startFrame->canvas, $hero));
  $first = $center(graphicalCombatantImage($startFrame->canvas, $targets[0]));
  $last = $center(graphicalCombatantImage($startFrame->canvas, $lastTarget));
  $getAngle = static function (array $from, array $to): int {
    $dx = $to[0] - $from[0];
    $degrees = (int)round(rad2deg(atan2($to[1] - $from[1], $dx))) - ($dx < 0 ? 180 : 0);
    return ($degrees % 360 + 360) % 360;
  };
  $startAngle = $getAngle($origin, $first);
  $endAngle = $single ? $startAngle : $getAngle($first, $last);
  expect($getEffect($startRotated, 'projectile')->rotation ?? 0)->toBe($startAngle)
    ->and($getEffect($endRotated, 'projectile')->rotation ?? 0)->toBe($endAngle)
    ->and($getEffect($endRotated, 'wake')->rotation ?? 0)->toBe($startAngle)
    ->and($getEffect($arrival, 'projectile')->rotation)->toBeNull()
    ->and($endRotated->diagnostics)->toBe([]);

  $authored['tracks'][0]['flight']['arrivalFrame'] = 1;
  expect(fn() => $library->compile('invalid-flight', $authored, true))->toThrow(InvalidArgumentException::class, 'flight requires');
})->with([false, true]);

it('registers the rear at release and the leading tip at the straight flight contact with selectable contact at normal and constrained distances', function (bool $constrained, bool $interior) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .5]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $timeline = (new EffectTimelineLibrary($this->root))->compile('straight-projectile', [
    'fps' => 10, 'lengthFrames' => 10, 'restFrame' => 8,
    'tracks' => [[
      'id' => 'projectile', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster', 'attachmentPoint' => 'launch',
      'detachFrame' => 1, 'facing' => 'east', 'pivot' => ['x' => .25, 'y' => .5],
      ...($constrained ? ['cells' => ['width' => 25, 'height' => 25]] : []),
      'flight' => ['route' => 'straight', 'arrivalFrame' => 8, 'tipX' => .75,
        ...($interior ? ['contact' => 'interior'] : [])],
      'keyframes' => [['frame' => 1, 'duration' => 9]],
    ]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 8]],
  ], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $timeline);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[1]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $start = $plan->getCommandFrameForAuthoredFrame('target', 1);
  $end = $plan->getCommandFrameForAuthoredFrame('target', 8);
  $launch = $preview->getFrameAtIndex($start, imageRotation: true);
  $arrival = $preview->getFrameAtIndex($end, imageRotation: true);
  $source = graphicalCombatantImage($launch->canvas, $hero)->destination;
  $target = graphicalCombatantImage($launch->canvas, $enemies[1])->destination;
  $effect = static fn($frame): CanvasImage =>
    array_find($frame->canvas->images, static fn($image) => str_contains($image->id, 'target-projectile'));
  $point = static fn(CanvasImage $image): array => [
    $image->destination->x + $image->destination->width * $image->pivot->x,
    $image->destination->y + $image->destination->height * $image->pivot->y,
  ];
  $launchArrow = $effect($launch);
  $rear = $point($launchArrow);
  $arrow = $effect($arrival);
  [$endX, $endY] = $point($arrow);
  $tipAngle = deg2rad($arrow->rotation + ($arrow->flipX ? 180 : 0));
  $tipLength = $arrow->destination->width * .5;
  $tipX = $endX + cos($tipAngle) * $tipLength;
  $tipY = $endY + sin($tipAngle) * $tipLength;
  $availableDistance = hypot($tipX - $rear[0], $tipY - $rear[1]);
  expect($arrow->destination->width)->toEqualWithDelta($constrained ? $availableDistance : 48.0, .000001)
    ->and($arrow->destination->width / $arrow->destination->height)->toEqualWithDelta(320 / 180, .000001)
    ->and($launchArrow->destination->width)->toEqualWithDelta($arrow->destination->width, .000001)
    ->and($rear[0])->toEqualWithDelta($source->x + $source->width / 2, .000001)
    ->and($rear[1])->toEqualWithDelta($source->y + $source->height / 2, .000001)
    ->and($tipX)->toBeLessThan($target->x + $target->width)
    ->and($tipY)->toBeGreaterThan($target->y)->toBeLessThan($target->y + $target->height)
    ->and($launch->diagnostics)->toBe([])->and($arrival->diagnostics)->toBe([]);
  if ($interior) {
    expect($tipX)->toBeGreaterThan($target->x + $target->width / 4)
      ->toBeLessThan($target->x + 3 * $target->width / 4);
  } else {
    expect($endX)->toBeGreaterThan($target->x + $target->width)
      ->and($tipX)->toBeGreaterThan($target->x + $target->width - 1.001);
  }
})->with([[false, false], [true, false], [false, true], [true, true]]);

it('curves from the captured pose point to the selected visible body at the authored impact', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .5]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $source = ['fps' => 10, 'lengthFrames' => 10, 'restFrame' => 8,
    'tracks' => [[
      'id' => 'projectile', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster', 'attachmentPoint' => 'launch',
      'detachFrame' => 1, 'facing' => 'east', 'cells' => ['width' => 1, 'height' => 1],
      'flight' => ['route' => 'cubic', 'arrivalFrame' => 8, 'curve' => [
        'launchProgress' => .28, 'launchOffsetY' => -.2, 'arrivalProgress' => .71, 'arrivalOffsetY' => -.1,
      ]],
      'keyframes' => [['frame' => 1, 'duration' => 9]],
    ]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 8]],
  ];
  $library = new EffectTimelineLibrary($this->root);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $library->compile('curved-projectile', $source, true));
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[1]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $start = $plan->getCommandFrameForAuthoredFrame('target', 1);
  $end = $plan->getCommandFrameForAuthoredFrame('target', 8);
  $launch = $preview->getFrameAtIndex($start, imageRotation: true);
  $middle = $preview->getFrameAtIndex(intdiv($start + $end, 2), imageRotation: true);
  $arrival = $preview->getFrameAtIndex($end, imageRotation: true);
  $rest = $preview->getFrameAtIndex($end, reducedMotion: true, imageRotation: true);
  $sourceBody = graphicalCombatantImage($launch->canvas, $hero)->destination;
  $targetImage = graphicalCombatantImage($launch->canvas, $enemies[1]);
  $targetBody = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, $targetImage)['bounds'];
  $point = static function ($frame): array {
    $image = array_find($frame->canvas->images, static fn($image) => str_contains($image->id, 'target-projectile'));
    return [$image->destination->x + $image->destination->width * $image->pivot->x,
      $image->destination->y + $image->destination->height * $image->pivot->y, $image->rotation];
  };
  [$x0, $y0, $heading0] = $point($launch);
  [$x1, $y1, $heading1] = $point($arrival);
  [$midX, $midY] = $point($middle);
  $lineY = $y0 + ($y1 - $y0) * ($midX - $x0) / ($x1 - $x0);
  expect($x0)->toEqualWithDelta($sourceBody->x + $sourceBody->width / 2, .000001)
    ->and($y0)->toEqualWithDelta($sourceBody->y + $sourceBody->height / 2, .000001)
    ->and($x1)->toEqualWithDelta($targetBody->x + $targetBody->width / 2, .000001)
    ->and($y1)->toEqualWithDelta($targetBody->y + $targetBody->height / 2, .000001)
    ->and($midY)->toBeLessThan($lineY - 20)->and($heading0)->not->toBe($heading1)
    ->and($point($rest)[0])->toEqualWithDelta($x1, .000001)
    ->and($point($rest)[1])->toEqualWithDelta($y1, .000001)
    ->and($launch->diagnostics)->toBe([])->and($arrival->diagnostics)->toBe([])
    ->and(array_column(array_filter($arrival->crossedCues,
      static fn(array $cue): bool => $cue['type'] === 'commandResolved'), 'frame'))->toBe([$end]);
  $source['tracks'][0]['flight']['curve']['arrivalProgress'] = .1;
  expect(fn() => $library->compile('invalid-curve', $source, true))
    ->toThrow(InvalidArgumentException::class, 'cubic flight requires');
});

it('captures the authored horizontal exit in command playback without changing action resolution', function (bool $reducedMotion) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .5]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $data = ['fps' => 10, 'lengthFrames' => 10, 'restFrame' => 8, 'fallbackHitSpacingFrames' => 2, 'tracks' => [[
    'id' => 'projectile', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster', 'attachmentPoint' => 'launch',
    'detachFrame' => 1, 'facing' => 'east', 'flight' => [
      'route' => 'straight', 'arrivalFrame' => 8, 'fallback' => 'horizontal-exit',
    ], 'keyframes' => [['frame' => 1, 'duration' => 9]],
  ], [
    'id' => 'hit-glow', 'type' => 'image', 'asset' => $asset, 'anchor' => 'target',
    'keyframes' => [['frame' => 8, 'duration' => 1]],
  ]], 'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 8]]];
  $library = new EffectTimelineLibrary($this->root);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $library->compile('straight-exit', $data, true), targetCount: count($enemies));
  $resolved = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function () use (&$resolved): void { $resolved++; }, static fn() => null);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $view->bindCommandPosePoints($playback, $reducedMotion, 0);
  $playback->begin();
  $playback->update(($plan->impactFrame - 1) / BattleCommandTimeline::FPS);
  $near = spl_object_id($enemies[1]);
  $far = spl_object_id($enemies[0]);
  $drawnHits = static function () use ($view, $playback, $reducedMotion): array {
    $canvas = $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),
      reducedMotion: $reducedMotion);
    return array_values(array_filter(array_column($canvas->images, 'id'),
      static fn(string $id): bool => str_contains($id, 'target-hit-glow')));
  };
  expect($drawnHits())->toBe([]);
  $playback->update(1 / BattleCommandTimeline::FPS);
  expect($playback->getFallbackHitFrames())->toBe([$near => $plan->impactFrame, $far => $plan->impactFrame + 24])
    ->and($drawnHits())->toBe(['command-effect-target-hit-glow-' . $near]);
  $playback->update(24 / BattleCommandTimeline::FPS);
  expect($drawnHits())->toBe(['command-effect-target-hit-glow-' . $far]);
  $playback->update($playback->getDurationSeconds());

  $capture = $playback->getDetachedPosePoint('target-projectile', $hero);
  expect($playback->presentationFailure)->toBeNull()
    ->and($capture['fallback']->value)->toBe('horizontal-exit')
    ->and($capture['targetOrder'])->toBe([spl_object_id($enemies[1]), spl_object_id($enemies[0])])
    ->and($playback->targets)->toBe($enemies)
    ->and($capture['path']->getPositionAtProgress(1))->toEqual(new Vector2(-1, $capture['point']->y))
    ->and($resolved)->toBe(1);

  $data['cues'][0]['frame'] = 7;
  expect(fn() => $library->compile('early-impact', $data, true))
    ->toThrow(InvalidArgumentException::class, 'with arrival at impact');
  $data['tracks'][0]['flight']['route'] = 'waypoints';
  expect(fn() => $library->compile('invalid-exit', $data, true))
    ->toThrow(InvalidArgumentException::class, 'fallback requires a straight route');
})->with([false, true]);

it('chooses one range clock for the staff pose and release while keeping contact and terminal frames fixed', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $ranges = array_map(fn($target): float => $view->measureActionRange($hero, [$target]), $enemies);
  $threshold = array_sum($ranges) / 2;
  $curve = ['launchProgress' => .28, 'launchOffsetY' => .1, 'arrivalProgress' => .71, 'arrivalOffsetY' => .05];
  $farCurve = [...$curve, 'launchOffsetY' => -.2, 'arrivalOffsetY' => -.1];
  $data = ['fps' => 120, 'lengthFrames' => 30, 'restFrame' => 23,
    'rangeTiming' => ['minDistance' => $threshold, 'keys' => [['frame' => 10, 'at' => 4], ['frame' => 16, 'at' => 10]]],
    'tracks' => [
      ['id' => 'flight', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster', 'attachmentPoint' => 'launch',
        'detachFrame' => 10, 'flight' => ['route' => 'cubic', 'arrivalFrame' => 22, 'curve' => $curve, 'farCurve' => $farCurve],
        'keyframes' => [['frame' => 10, 'duration' => 20]]],
      ['id' => 'text', 'type' => 'glyph', 'keyframes' => [['frame' => 10, 'duration' => 1, 'content' => '*']]],
    ],
    'cues' => [['id' => 'contact', 'type' => 'applyEffect', 'frame' => 22]],
  ];
  $library = new EffectTimelineLibrary($this->root);
  $effect = $library->compile('range-flight', $data, true);
  $terminal = $library->compile('range-flight', $data, true,
    \Ichiloto\Engine\Animations\Timelines\EffectPresentation::TERMINAL);
  expect($terminal->defaults)->not->toHaveKey('rangeTiming')
    ->and($view->measureActionRange($hero, $enemies))->toBeNull();
  $timings = new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1);
  foreach ($ranges as $index => $range) {
    $far = $range >= $threshold;
    $plan = new BattleCommandTimeline($timings, target: $effect, projectedRange: $range);
    $start = $plan->phases['target']['start'];
    $release = $start + ($far ? 4 : 10);
    $hit = $start + 22;
    $capture = array_find($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['type'] === 'commandCapturePosePoint');
    $impact = array_find($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['type'] === 'commandImpact');
    $glyph = array_find($plan->timeline->playbackSegments, static fn(array $segment): bool => $segment['layer'] === 'glyph');
    $image = array_find($plan->timeline->playbackSegments, static fn(array $segment): bool => $segment['layer'] === 'image');
    $count = 0;
    $sampledPoseFrame = null;
    $playback = new BattleCommandPlayback($plan, $hero, [$enemies[$index]], BattlePoseRole::ATTACK,
      static function () use (&$count): void { $count++; }, static fn() => null);
    $playback->bindPosePointCapture(static function ($sample) use ($hero, &$sampledPoseFrame): array {
      $sampledPoseFrame = (int) round($sample->getPoseElapsedSeconds($hero, BattlePoseRole::ATTACK) * BattleCommandTimeline::FPS)
        + $sample->plan->phases['announce']['start'];
      return [];
    });
    $playback->begin();
    $playback->update($hit / BattleCommandTimeline::FPS);
    expect($capture['frame'])->toBe($release)->and($capture['payload']['curve'])->toBe($far ? $farCurve : $curve)
      ->and($image['startFrame'])->toBe($release)->and($image['drawCommands'][0]['payload']['flight']['arrivalFrame'])->toBe($hit)
      ->and($impact['frame'])->toBe($hit)->and($count)->toBe(1)->and($glyph['startFrame'])->toBe($start + 10)
      ->and($sampledPoseFrame)->toBe($start + 10)->and($plan->getCommandFrameForAuthoredFrame('target', 10))->toBe($release)
      ->and($plan->getAuthoredFrameAtCommandFrame('target', $release))->toBe(10);
  }
  $data['rangeTiming']['keys'][] = ['frame' => 22, 'at' => 21];
  expect(fn() => $library->compile('moves-contact', $data, true))
    ->toThrow(InvalidArgumentException::class, 'preserve authored contacts');
  $data['rangeTiming']['keys'] = [(object)['frame' => 10, 'at' => 4]];
  expect(fn() => $library->compile('invalid-range-key', $data, true))
    ->toThrow(InvalidArgumentException::class, 'Battle range keys');
});

it('draws one bounded taper on a detached path, with fixed contact and fade on both range clocks', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .5]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $data = ['fps' => 120, 'lengthFrames' => 40, 'restFrame' => 23,
    'rangeTiming' => ['minDistance' => .3, 'keys' => [['frame' => 10, 'at' => 4]]],
    'tracks' => [
      ['id' => 'wake', 'type' => 'trail', 'attachmentPoint' => 'launch', 'detachFrame' => 10, 'fadeEndFrame' => 33,
        'flight' => ['arrivalFrame' => 22, 'route' => 'cubic', 'bystanderClearance' => 1,
          'curve' => ['launchProgress' => .28, 'launchOffsetY' => -.2, 'arrivalProgress' => .71, 'arrivalOffsetY' => -.1]],
        'profile' => ['length' => 112, 'spacing' => 1.55, 'startRadius' => 1.25, 'endRadius' => 7.8, 'radiusPower' => 1.48,
          'startOpacity' => .08, 'endOpacity' => 1, 'opacityPower' => 1.4, 'fadeLengthRatio' => .55,
          'brush' => ['falloff' => .9, 'alphaSteps' => 127, 'minimumAlpha' => 3,
            'bands' => [['until' => 1, 'color' => PresentationColor::rgb(115, 219, 255)->toArray()]]]]],
      ['id' => 'contact', 'type' => 'glyph', 'keyframes' => [['frame' => 22, 'duration' => 3, 'content' => '*']]],
    ],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 22]],
  ];
  $library = new EffectTimelineLibrary($this->root);
  $effect = $library->compile('detached-wake', $data, true);
  $terminal = $library->compile('detached-wake', $data, true,
    \Ichiloto\Engine\Animations\Timelines\EffectPresentation::TERMINAL);
  expect(array_column($terminal->playbackSegments, 'layer'))->toBe(['glyph']);
  foreach ([.2, .4] as $index => $range) {
    $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect,
      projectedRange: $range);
    $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[$index]],
      BattlePoseRole::ATTACK, $catalog, $this->root);
    $start = $plan->phases['target']['start'];
    $getTrail = static fn($frame) => array_find($frame->canvas->composites, static fn($surface) => str_contains($surface->id, 'target-wake'));
    $launch = $start + ($range < .3 ? 10 : 4);
    $hit = $preview->getFrameAtIndex($start + 22, coverageDabs: true);
    $trail = $getTrail($hit);
    expect($getTrail($preview->getFrameAtIndex($launch - 1, coverageDabs: true)))->toBeNull()
      ->and($getTrail($preview->getFrameAtIndex($launch, coverageDabs: true)))->not->toBeNull()
      ->and($hit->diagnostics)->toBe([])
      ->and($trail->operations)->toHaveCount(1);
    $paint = $trail->operations[0]->data;
    $head = $paint['dabs'][array_key_last($paint['dabs'])];
    $target = graphicalCombatantImage($hit->canvas, $enemies[$index]);
    $body = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, $target)['bounds'];
    expect($paint['type'])->toBe('coverage_dabs')->and(count($paint['dabs']))->toBeLessThanOrEqual(74)
      ->and($head['center'][0] + $trail->destination->x)->toEqualWithDelta($body->x + $body->width / 2, .000001)
      ->and($head['center'][1] + $trail->destination->y)->toEqualWithDelta($body->y + $body->height / 2, .000001)
      ->and($head['radius'])->toEqualWithDelta(7.8, .000001)
      ->and($head['opacity'])->toBe(1.0)
      ->and($getTrail($preview->getFrameAtIndex($start + 22)))->toBeNull()
      ->and($getTrail($preview->getFrameAtIndex($start + 33, coverageDabs: true)))->toBeNull();
    $fade = $getTrail($preview->getFrameAtIndex($start + 30, coverageDabs: true))->operations[0]->data['dabs'];
    $rest = $getTrail($preview->getFrameAtIndex($start + 30, reducedMotion: true, coverageDabs: true))->operations[0]->data['dabs'];
    expect(end($fade)['opacity'])->toEqualWithDelta(3 / 11, .000001)
      ->and(end($rest)['opacity'])->toEqualWithDelta(10 / 11, .000001)
      ->and(array_column(array_filter($hit->crossedCues,
        static fn(array $cue): bool => $cue['type'] === 'commandResolved'), 'frame'))->toBe([$start + 22]);
  }
  $data['tracks'][0]['profile']['spacing'] = .5;
  expect(fn() => $library->compile('unbounded-wake', $data, true))
    ->toThrow(InvalidArgumentException::class, '128-dab coverage limit');
});

it('inherits one reference body scale across every pose and sheet frame for either side', function (bool $party, bool $reduced, ?float $displayWidth, float $partyDepth, bool $referenceScale) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(partyDepth: $partyDepth);
  $roles = [];
  foreach (BattlePoseRole::cases() as $index => $role) {
    $roles[$role->value] = match ($index % 3) {
      0 => new BattlerPose('graphical-canvas/synthetic-143x181.png', loop: !$role->isStepPose(), pivotX: .4, pivotY: .9),
      1 => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 2, frames: [0, 1], restFrame: 1,
        loop: !$role->isStepPose(), pivotX: .7, pivotY: .9),
      2 => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 3, frames: [0, 1], restFrame: 1,
        loop: !$role->isStepPose(), pivotX: .6, pivotY: .75),
    };
  }
  $set = new BattlePoseSet($roles, $referenceScale ? null : $displayWidth);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => $set], enemyPoses: ['Twin' => $set],
    scale: $referenceScale ? new BattleScale('Hero', 100, ['Hero' => new BattlerScale(1, .75)],
      ['Twin' => new BattlerScale(.5, .75)]) : null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $battler = $party ? $hero : $enemies[0];
  $reference = $party ? $catalog->actors['Hero'] : $catalog->enemies['Twin'];
  $slot = $presentation->getSlot($battler);
  $baseScale = $displayWidth === null ? min($slot->width / $reference->width, $slot->height / $reference->height)
    : $displayWidth / $reference->width;
  foreach (BattlePoseRole::cases() as $role) {
    $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
      new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1));
    $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $battler, [], $role,
      static fn() => null, static fn() => null);
    $field->setCommandPlayback($playback);
    $playback->update(.11);
    $image = array_find($presentation->frame($field)->images,
      fn($image) => $image->id === 'combatant-' . spl_object_id($battler));
    $pose = $set->getPose($role);
    $art = $pose->getArtwork($this->root,
      $role === BattlePoseRole::IDLE ? $field->getPoseElapsedSeconds() : $playback->getPoseElapsedSeconds($battler), $reduced);
    $scale = ($referenceScale ? 100 * ($party ? 1 : .5) / (.75 * $art->height) : $baseScale) * $slot->displayScale;
    $advance = $reduced ? 0 : ($party ? -1 : 1) * $slot->width * .25;
    $recoil = $slot->width * $playback->getRecoilFraction($battler, $reduced);
    expect($image->asset)->toBe($art->asset)->and($image->sourceRect)->toEqual($art->sourceRect)
      ->and($image->destination->width / $art->width)->toEqualWithDelta($scale, .000001)
      ->and($image->destination->height / $art->height)->toEqualWithDelta($scale, .000001)
      ->and($image->destination->x + $art->pivotX * $scale)->toEqualWithDelta($slot->x + $advance + $recoil, .000001)
      ->and($image->destination->y + $art->pivotY * $scale)->toEqualWithDelta($slot->y, .000001)
      ->and($battler->stats->currentHp)->toBe(100);
  }
})->with([false, true])->with([false, true])->with([null, 100.0])->with([1.0, 1.05])->with([false, true]);

it('uses shared body proportions independently of formation envelopes and reference participation', function (bool $reduced, bool $referencePresent, float $partyDepth) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(partyDepth: $partyDepth);
  $actors = $catalog->actors;
  if (!$referencePresent) {
    $other = new Character('Other', 1, new Stats(currentHp: 100, totalHp: 100));
    $battle->party->members[0] = $other;
    $actors['Other'] = $actors['Hero'];
    $hero = $other;
  }
  $scale = new BattleScale('Hero', 100, actors: [
    'Hero' => new BattlerScale(1, .75), 'Other' => new BattlerScale(1.1, .75),
  ], enemies: ['Twin' => new BattlerScale(.5, .5, horizontal: true)]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, scale: $scale);
  $frame = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $image = array_find($frame->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  expect($image->destination->height * .75)->toEqualWithDelta(($referencePresent ? 100 : 110) * $partyDepth, .000001);
  foreach ($enemies as $enemy) {
    $image = array_find($frame->images, fn($image) => $image->id === 'combatant-' . spl_object_id($enemy));
    expect($image->destination->width * .5)->toEqualWithDelta(50, .000001)
      ->and($enemy->stats->currentHp)->toBe(100);
  }
})->with([false, true])->with([false, true])->with([1.0, 1.05]);

it('keeps the reference body unit across replacement resolutions and registered animated pose cells', function (bool $reduced, float $partyDepth) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero] = graphicalBattleFixture(partyDepth: $partyDepth);
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, rows: 3,
    frames: [0, 1], restFrame: 1, pivotX: .4, pivotY: .9, scaleSpan: 2.25);
  $set = new BattlePoseSet(['attack' => $pose, 'knockout' => $pose]);
  $scale = new BattleScale('Hero', 90,
    actors: ['Hero' => new BattlerScale(1, .75)],
    enemies: ['Twin' => new BattlerScale(.5, .5, horizontal: true)]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $set], scale: $scale);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
      new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1)),
    $hero, [], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $field->setCommandPlayback($playback);
  $playback->update(.11);
  foreach ([0, .1] as $delta) {
    $playback->update($delta);
    $image = array_find($presentation->frame($field)->images,
      fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
    expect($image->destination->height * 2.25)->toEqualWithDelta(90 * $partyDepth, .000001)
      ->and($image->destination->width / $image->sourceRect->width)
      ->toEqualWithDelta($image->destination->height / $image->sourceRect->height, .000001);
  }
  $field->setCommandPlayback(null);
  $hero->stats->currentHp = 0;
  $image = array_find($presentation->frame($field)->images,
    fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  expect($image->destination->height * 2.25)->toEqualWithDelta(90 * $partyDepth, .000001)
    ->and($image->opacity)->toBe(1.0);
})->with([false, true])->with([1.0, 1.05]);

it('orients source and target strokes and ground attachments independently of asymmetric pose canvas centres', function (bool $enemyActs, bool $reduced, float $pivotX, bool $referenceScale, bool $ground) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $layout = new BattleCanvasLayout(1350, 720,
    partySlots: [getStageSlot(450, 265, 143, 181)]);
  $poses = new BattlePoseSet([
    'idle' => new BattlerPose('graphical-canvas/synthetic-143x181.png'),
    'attack' => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 2, frames: [0, 1],
      fps: 10, pivotX: $pivotX, pivotY: .9),
  ], displayWidth: $referenceScale ? null : 143);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    actorPoses: ['Hero' => $poses], enemyPoses: ['Twin' => $poses], ui: $layout, defaultArena: $catalog->defaultArena,
    scale: $referenceScale ? new BattleScale('Hero', 100,
      ['Hero' => new BattlerScale(1, .75)], ['Twin' => new BattlerScale(.6, .75)]) : null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $effect = new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary($this->root)->compile('stroke',
    ['fps' => 10, 'lengthFrames' => 2, 'restFrame' => 1, 'tracks' => [[
      'id' => 'stroke', 'type' => 'image', 'asset' => 'test-sprite.png', 'facing' => 'east',
      ...($ground ? ['attachment' => 'ground', 'pivot' => ['x' => .2, 'y' => .75]] : []),
      'keyframes' => [['frame' => 0, 'position' => ['x' => 1, 'y' => 0]],
        ['frame' => 1, 'position' => ['x' => 1, 'y' => 0], 'flipX' => true, 'flipY' => $ground]],
    ]]], true);
  $actor = $enemyActs ? $enemies[0] : $hero;
  $target = $enemyActs ? $hero : $enemies[0];
  $hits = 0;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
      new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), $effect, $effect),
    $actor, [$target], BattlePoseRole::ATTACK, function () use (&$hits) { $hits++; }, static fn() => null);
  $field->setCommandPlayback($playback);
  foreach (['source' => $actor, 'target' => $target] as $stage => $recipient) {
    foreach ([0, 1] as $frame) {
      $at = $playback->plan->phases[$stage]['start'] + $frame * 12;
      $playback->update(($at - $playback->session->currentFrame) / 120);
      $canvas = $presentation->frame($field);
      $stroke = array_find($canvas->images, fn($image) => str_starts_with($image->id, 'command-effect-'));
      $recipientImage = array_find($canvas->images, fn($image) => $image->id === 'combatant-' . spl_object_id($recipient));
      $mirror = !$enemyActs;
      $authoredFlip = $reduced || $frame === 1;
      $slot = $presentation->getSlot($recipient);
      $groundX = $slot->x + ($recipient === $actor && !$reduced
        ? ($enemyActs ? 1 : -1) * $slot->width * .25 * $playback->getAdvanceFraction() : 0);
      $x = $ground ? $groundX : $recipientImage->destination->x + $recipientImage->destination->width / 2;
      $y = $ground ? $slot->y : $recipientImage->destination->y + $recipientImage->destination->height / 2;
      $imagePivotX = $ground ? ($stroke->flipX ? .8 : .2) : .5;
      $imagePivotY = $ground ? ($stroke->flipY ? .25 : .75) : .5;
      expect($stroke)->not->toBeNull()->and($stroke->flipX)->toBe($mirror !== $authoredFlip)
        ->and($stroke->destination->x)->toEqualWithDelta($x + ($mirror ? -1 : 1) * $layout->uiGrid->cellWidth
          - $stroke->destination->width * $imagePivotX, .000001)
        ->and($stroke->destination->y)->toEqualWithDelta($y - $stroke->destination->height * $imagePivotY, .000001)
        ->and($hits)->toBe(0)->and($playback->presentationFailure)->toBeNull();
    }
  }
  $playback->update(10);
  expect($hits)->toBe(1)->and($playback->isCompleted)->toBeTrue()
    ->and(array_filter($presentation->frame($field)->images,
      fn($image) => str_starts_with($image->id, 'command-effect-')))->toBeEmpty();
})->with([false, true])->with([false, true])->with([.1, .9])->with([false, true])->with([false, true]);

it('keeps a statically registered creature the same size in differently sized formation slots', function () {
  [$battle, $catalog, , $enemies] = graphicalBattleFixture();
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    enemyPoses: ['Twin' => new BattlePoseSet([], displayWidth: 90)]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  foreach ($enemies as $enemy) {
    $slot = $presentation->getSlot($enemy);
    $image = array_find($presentation->frame()->images,
      fn($image) => $image->id === 'combatant-' . spl_object_id($enemy));
    expect($image->destination->width)->toBe(90.0)
      ->and($image->destination->height)->toEqualWithDelta(181 * 90 / 143, .000001)
      ->and($image->destination->x + 45)->toEqualWithDelta($slot->x, .000001)
      ->and($image->destination->y + $image->destination->height)->toEqualWithDelta($slot->y, .000001)
      ->and($enemy->stats->currentHp)->toBe(100);
  }
});

it('selects each supplied command pose in both real battle engines and returns to the persistent state', function (bool $atb, bool $reduced, string $role) {
  $previous = getcwd();
  $root = \getTestTemporaryDirectory() . '/ichiloto-all-command-poses-' . bin2hex(random_bytes(5));
  $summonDirectory = $root . '/assets/Cutscenes/Summons/test';
  mkdir($summonDirectory, 0777, true);
  file_put_contents($summonDirectory . '/test.data.php', "<?php return ['id' => 'test', 'name' => 'Caller', 'linkedActionId' => 'Authored Call'];");
  file_put_contents($summonDirectory . '/test.timeline.php', "<?php return ['fps' => 8, 'lengthFrames' => 2, 'tracks' => [], 'cues' => []];");
  $engine = null;
  try {
    chdir($root);
    [$engine, $context, $scene, $presentation, , $turn] = graphicalCommandRuntime($atb, $reduced, poses: graphicalCompletePoseSet());
    $battler = $turn->battler;
    $battler->stats->currentMp = $battler->stats->totalMp = 10;
    $battler->addStatStage('attack', 1);
    $turn->action = match ($role) {
      'attack' => new AttackAction('Renamed strike'),
      'skill' => new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill('Technique', '', '', 3, 0)),
      'magic' => new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\MagicSkill('Spell', '', '', 3, 0)),
      'summon' => new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill('Authored Call', '', '', 3, 0)),
      'guard' => new \Ichiloto\Engine\Battle\Actions\GuardAction('Brace'),
      'item' => new \Ichiloto\Engine\Battle\Actions\ItemBattleAction(new \Ichiloto\Engine\Entities\Inventory\Items\Item(
        'Tonic', '', '', 1, effects: [new \Ichiloto\Engine\Entities\Effects\HPRecoveryEffect('Restore', '', 5, 1,
          \Ichiloto\Engine\Entities\Enumerations\ValueBasis::ACTUAL)])),
    };
    if ($role === 'guard' || $role === 'item') { $turn->targets = [$battler]; }
    $field = $scene->ui->fieldWindow;
    $identity = 'combatant-' . spl_object_id($battler);
    $baseline = array_column($presentation->frame($field)->images, null, 'id')[$identity];
    $engine->run($context);
    $playback = $field->getCommandPlayback();
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
      ($playback->plan->phases['announce']['start'] + 1) / 120);
    $engine->run($context);
    $image = array_column($presentation->frame($field)->images, null, 'id')[$identity];
    $expected = graphicalCompletePoseSet()->roles[$role]->getArtwork($this->root, 0, $reduced);
    expect($playback->getPoseRole($battler)->value)->toBe($role)
      ->and($image->asset)->toBe($expected->asset)->and($image->sourceRect)->toEqual($expected->sourceRect)
      ->and($image->destination->width)->toBe($baseline->destination->width)
      ->and($battler->stats->currentMp)->toBe(10);
    // Step past this command's own plan, whose length follows its action's pacing.
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
      $playback->plan->timeline->defaults['lengthFrames'] / 120 + 1);
    $engine->run($context);
    $rest = array_column($presentation->frame($field)->images, null, 'id')[$identity];
    $restRole = $role === 'guard' ? BattlePoseRole::GUARD : BattlePoseRole::ENHANCED;
    expect($field->getCommandPlayback())->toBeNull()
      ->and($rest->sourceRect)->toEqual(graphicalCompletePoseSet()->getPose($restRole)->getArtwork($this->root, 0)->sourceRect)
      ->and($rest->destination)->toEqual($baseline->destination)
      ->and($battler->stats->currentMp)->toBe(in_array($role, ['skill', 'magic', 'summon'], true) ? 7 : 10);
    $mp = $battler->stats->currentMp;
    $presentation->frame($field);
    expect($battler->stats->currentMp)->toBe($mp);
  } finally {
    $engine?->stop();
    chdir($previous);
    unlink($summonDirectory . '/test.data.php');
    unlink($summonDirectory . '/test.timeline.php');
    rmdir($summonDirectory);
    rmdir(dirname($summonDirectory));
    rmdir(dirname(dirname($summonDirectory)));
    rmdir($root . '/assets');
    rmdir($root);
  }
})->with([false, true])->with([false, true])->with(['attack', 'skill', 'magic', 'item', 'guard', 'summon']);

it('uses every persistent supplied pose and recovers immediately after cure revival and state cleanup', function (bool $reduced) {
  ConfigStore::put(PlaySettings::class, new PlaySettings(['reducedMotion' => $reduced]));
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $poses = graphicalCompletePoseSet();
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui,
    defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $assertRole = function (BattlePoseRole $role) use ($hero, $poses, $presentation, $field, $reduced): void {
    $image = array_find($presentation->frame($field)->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
    $art = $poses->getPose($role)->getArtwork($this->root, 0, $reduced);
    expect($image->sourceRect)->toEqual($art->sourceRect)->and($image->opacity)->toBe(1.0)
      ->and($image->destination->y + $art->pivotY * ($image->destination->width / $art->width))->toBe($presentation->getSlot($hero)->y);
  };
  $assertRole(BattlePoseRole::IDLE);
  $hero->addState(new \Ichiloto\Engine\Entities\States\State('venom', 'Venom'));
  $assertRole(BattlePoseRole::AFFLICTED);
  $hero->stats->currentHp = 0;
  $assertRole(BattlePoseRole::KNOCKOUT);
  $hero->stats->currentHp = 50;
  $assertRole(BattlePoseRole::AFFLICTED);
  $hero->removeState('venom');
  $hero->addStatStage('defence', 1);
  $assertRole(BattlePoseRole::ENHANCED);
  $hero->beginGuarding();
  $assertRole(BattlePoseRole::GUARD);
  $hero->clearBattleStates();
  $hero->resetStatStages();
  $assertRole(BattlePoseRole::IDLE);
})->with([false, true]);

it('retains registered resting scale when reaction art is absent or a command image is unusable', function (string $role, bool $reduced) {
  ConfigStore::put(PlaySettings::class, new PlaySettings(['reducedMotion' => $reduced]));
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $roles = graphicalCompletePoseSet()->roles;
  unset($roles['damage'], $roles['heal'], $roles['knockout']);
  $roles['attack'] = new BattlerPose('missing-attack.png');
  $poses = new BattlePoseSet($roles, displayWidth: 192);
  $hero->addStatStage('attack', 1);
  if ($role === 'knockout') { $hero->stats->currentHp = 0; }
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui,
    defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $resolved = 0;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1)),
    $hero, [$hero], BattlePoseRole::ATTACK, function () use (&$resolved) { $resolved++; }, static fn() => null);
  $playback->setReaction($hero, BattlePoseRole::from($role));
  $field->setCommandPlayback($playback);
  $playback->update(.11);
  $image = array_find($presentation->frame($field)->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  $fallback = $poses->getPose($role === 'knockout' ? BattlePoseRole::IDLE : BattlePoseRole::ENHANCED)->getArtwork($this->root, 0);
  expect($playback->getPoseRole($hero)->value)->toBe($role)
    ->and($image->asset)->toBe($fallback->asset)->and($image->sourceRect)->toEqual($fallback->sourceRect)
    ->and($image->destination->width / $fallback->width)->toEqualWithDelta(192 / $catalog->actors['Hero']->width, .000001)
    ->and($image->opacity)->toBe($role === 'knockout' ? .4 : 1.0)
    ->and($resolved)->toBe(0);
  $playback->update(10);
  expect($resolved)->toBe(1);
})->with(['damage', 'heal', 'attack', 'knockout'])->with([false, true]);

it('keeps registered base scale and ground anchor when every optional resting image is unavailable', function (bool $knockout, bool $reduced) {
  ConfigStore::put(PlaySettings::class, new PlaySettings(['reducedMotion' => $reduced]));
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $poses = new BattlePoseSet([
    'idle' => new BattlerPose('missing-idle.png'),
    'knockout' => new BattlerPose('missing-knockout.png'),
  ], displayWidth: 192);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  if ($knockout) { $hero->stats->currentHp = 0; }
  $image = array_find($presentation->frame()->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  $art = $catalog->actors['Hero'];
  $slot = $presentation->getSlot($hero);
  expect($image->asset)->toBe($art->asset)
    ->and($image->destination)->toEqual($slot->place($art, 192))
    ->and($image->destination->x + $image->destination->width * $art->pivotX / $art->width)->toBe($slot->x)
    ->and($image->destination->y + $image->destination->height * $art->pivotY / $art->height)->toBe($slot->y)
    ->and($image->opacity)->toBe($knockout ? .4 : 1.0)
    ->and($hero->stats->currentHp)->toBe($knockout ? 0 : 100);
})->with([false, true])->with([false, true]);

it('derives enhanced and afflicted recipient art from resolved status effects in both real engines', function (bool $atb, int $delta) {
  [$engine, $context, $scene, $presentation, , $turn] = graphicalCommandRuntime($atb, poses: graphicalCompletePoseSet());
  $turn->action = new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill(
    'Neutral label', '', '', 0, 0, effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\ModifyStatStageSkillEffect('attack', $delta)]));
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
  $engine->run($context);
  $target = $turn->targets[0];
  $role = $delta > 0 ? BattlePoseRole::ENHANCED : BattlePoseRole::AFFLICTED;
  $image = array_find($presentation->frame($scene->ui->fieldWindow)->images,
    fn($image) => $image->id === 'combatant-' . spl_object_id($target));
  expect($target->getStatStage('attack'))->toBe($delta)
    ->and($playback->getPoseRole($target))->toBe($role)
    ->and($image->sourceRect)->toEqual(graphicalCompletePoseSet()->getPose($role)->getArtwork($this->root, 0)->sourceRect)
    ->and($target->stats->currentHp)->toBe(100);
  $engine->stop();
})->with([false, true])->with([-1, 1]);

it('plays commands through both real engines with poses advance impact reaction and return', function (bool $atb, bool $enemyActs, bool $reduced) {
  [$engine, $context, $scene, $presentation, $action, $turn, $turnContext] = graphicalCommandRuntime($atb, $reduced, $enemyActs);
  $field = $scene->ui->fieldWindow;
  $baseline = array_column($presentation->frame($field)->images, null, 'id');
  $identity = 'combatant-' . spl_object_id($turn->battler);
  $target = $turn->targets[0];
  $selectionId = 'selected-' . spl_object_id($target);
  $labelId = 'feedback-' . spl_object_id($target);
  $selectTarget = $enemyActs ? $field->focusPartyBattler(...) : $field->focusOnTroopBattler(...);
  $selectTarget(0);
  $selection = $presentation->frame($field);
  expect($field->getSelectedBattlers())->toBe([$target])
    ->and(array_column($selection->indicators, 'id'))->toContain($selectionId)
    ->and(array_column($selection->textLayers, 'id'))->toContain($labelId);

  $engine->run($context);
  $execution = $presentation->frame($field);
  expect($field->getSelectedBattlers())->toBeEmpty()
    ->and(array_column($execution->indicators, 'id'))->not->toContain($selectionId)
    ->and(array_column($execution->textLayers, 'id'))->not->toContain($labelId);
  $playback = $field->getCommandPlayback();
  expect($playback)->not->toBeNull()->and($action->executions)->toBe(0)->and($turn->isCompleted)->toBeFalse();
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, .12);
  $engine->run($context);
  $advanced = array_column($presentation->frame($field)->images, null, 'id')[$identity];
  expect($advanced->asset)->toBe('test-sprite.png')->and($advanced->sourceRect)->not->toBeNull();
  if ($reduced) { expect($advanced->destination)->toEqual($baseline[$identity]->destination); }
  elseif ($enemyActs) { expect($advanced->destination->x)->toBeGreaterThan($baseline[$identity]->destination->x); }
  else { expect($advanced->destination->x)->toBeLessThan($baseline[$identity]->destination->x); }
  $field->pauseTiming();
  $frame = $playback->session->currentFrame;
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
  $engine->run($context);
  expect($playback->session->currentFrame)->toBe($frame)->and($action->executions)->toBe(0);
  $field->resumeTiming();
  $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
    ($impact - $frame + 1) / \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline::FPS);
  $engine->run($context);
  expect($action->executions)->toBe(1)->and($turn->targets[0]->stats->currentHp)->toBe(93)
    ->and($turn->isCompleted)->toBeTrue()
    ->and($playback->getPoseRole($turn->targets[0]))->toBe(\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::DAMAGE);
  $reaction = $presentation->frame($field);
  expect($field->getSelectedBattlers())->toBeEmpty()
    ->and(array_column($reaction->indicators, 'id'))->not->toContain($selectionId);
  expect($presentation->frame($field)->toArray())->toBe($reaction->toArray())->and($action->executions)->toBe(1);
  expect(array_column($reaction->composites, 'id'))->when(!$reduced,
    fn($expect) => $expect->toContain('command-tints-layer-101'));
  expect(array_column($reaction->textLayers, 'id'))->not->toContain('command-reaction-' . spl_object_id($turn->targets[0]));
  if (!$reduced) {
    $tint = array_column($reaction->composites, null, 'id')['command-tints-layer-101'];
    $recipient = array_column($reaction->images, null, 'id')['combatant-' . spl_object_id($turn->targets[0])];
    $mask = $tint->operations[0]->data['masks'][0];
    $size = PngAssetPreflight::inspect($this->root, $recipient->asset);
    expect($tint->destination)->toEqual($recipient->destination)->and($mask['asset'])->toBe($recipient->asset)
      ->and($mask['source']['x'])->toBe((float)($recipient->sourceRect->x / $size['width']))
      ->and($reaction->getOverlayProtection())->toContain($tint->destination);
  } else { expect($reaction->composites)->toBeEmpty(); }
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
  $engine->run($context);
  $rest = array_column($presentation->frame($field)->images, null, 'id')[$identity];
  expect($field->getCommandPlayback())->toBeNull()->and($field->getFeedback())->toBeEmpty()
    ->and($presentation->frame($field)->composites)->toBeEmpty()
    ->and($field->getActingBattler())->toBeNull()->and($rest->destination)->toEqual($baseline[$identity]->destination)
    ->and($turnContext->getCurrentTurn())->toBeNull()->and($action->executions)->toBe(1);
  expect($field->getSelectedBattlers())->toBeEmpty();
  $selectTarget(0);
  $selection = $presentation->frame($field);
  expect(array_column($selection->indicators, 'id'))->toContain($selectionId)
    ->and(array_column($selection->textLayers, 'id'))->toContain($labelId);
  $engine->stop();
})->with([[false, false, false], [true, false, false], [true, true, false], [false, true, true]]);

it('abandons a real in-flight command on engine stop without spending its gameplay action', function (bool $atb) {
  [$engine, $context, $scene, , $action] = graphicalCommandRuntime($atb);
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  $engine->stop();
  $playback->update(10);
  expect($action->executions)->toBe(0)->and($scene->ui->fieldWindow->getCommandPlayback())->toBeNull()
    ->and($scene->ui->fieldWindow->getFeedback())->toBeEmpty();
})->with([false, true]);

it('retains current command poses and result feedback when the renderer cannot composite tints', function (bool $atb, bool $reduced) {
  [$engine, $context, $scene, $presentation, $action, $turn] = graphicalCommandRuntime($atb, $reduced,
    poses: graphicalCompletePoseSet());
  new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'audioManager')->setValue($scene->getGame(),
    new class extends \Ichiloto\Engine\Audio\AudioManager {
      public function __construct() {}
      public function playSystemSound(\Ichiloto\Engine\Audio\Enumerations\SystemSound $sound): void {}
    });
  $capabilities = ['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity'];
  $transport = new FakeRendererTransport();
  $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready', 'capabilities' => $capabilities]))];
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: $capabilities), $transport);
  $scene->getGame()->useRendererRuntime($runtime);
  try {
    $runtime->start('Untinted command', 135, 36);
    expect(array_all($presentation->requiredCapabilities(), $runtime->supports(...)))->toBeTrue();
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 0);
    $engine->run($context);
    $field = $scene->ui->fieldWindow;
    $playback = $field->getCommandPlayback();
    $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
    $engine->run($context);
    $frame = $scene->getPresentationCanvas();
    $recipient = array_find($frame->images, fn($image) => $image->id === 'combatant-' . spl_object_id($turn->targets[0]));
    $crop = graphicalCompletePoseSet()->getPose(BattlePoseRole::DAMAGE)->getArtwork($this->root, 0, $reduced)->sourceRect;
    expect($frame->composites)->toBeEmpty()->and($recipient->sourceRect)->toEqual($crop)
      ->and($field->getFeedback())->not->toBeEmpty()->and($turn->targets[0]->stats->currentHp)->toBe(93)
      ->and($action->executions)->toBe(1)->and($runtime->present($scene))->toBeTrue();
    if ($reduced) { expect($playback->presentationFailure)->toBeNull(); }
    else { expect($playback->presentationFailure?->getMessage())->toContain('cannot composite battle tints'); }
    $failure = $playback->presentationFailure;
    expect($runtime->present($scene))->toBeFalse()->and($playback->presentationFailure)->toBe($failure)
      ->and($action->executions)->toBe(1);
    $frames = RetainedFrameState::replay($transport->sent);
    expect(end($frames)['canvas']['composites'] ?? [])->toBeEmpty()
      ->and(array_column(end($frames)['canvas']['images'], 'id'))->toContain($recipient->id);
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
    $engine->run($context);
    $runtime->present($scene);
    expect($field->getCommandPlayback())->toBeNull()->and($field->getFeedback())->toBeEmpty()
      ->and($action->executions)->toBe(1)->and($scene->getPresentationCanvas()->composites)->toBeEmpty();
  } finally { $engine->stop(); $runtime->shutdown(); }
})->with([false, true])->with([false, true]);

it('shows healing from actual combat changes rather than the selected command name', function () {
  [$engine, $context, $scene, , $action, $turn] = graphicalCommandRuntime(true);
  $action->hpChange = 5;
  $turn->targets[0]->stats->currentHp = 70;
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
  $engine->run($context);
  expect($playback->getPoseRole($turn->targets[0]))->toBe(\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::HEAL)
    ->and($turn->targets[0]->stats->currentHp)->toBe(75)->and($action->executions)->toBe(1);
  $engine->stop();
});

it('presents actual multi-hit multi-target results and misses without repeating costs or defeated hits', function (bool $atb, bool $miss) {
  [$engine, $context, $scene, $presentation, , $turn] = graphicalCommandRuntime($atb);
  $turn->targets = $scene->troop->members->toArray();
  $turn->battler->stats->currentMp = $turn->battler->stats->totalMp = 10;
  foreach ($turn->targets as $target) { $target->stats->defence = 0; $target->stats->evasion = $miss ? 100 : 0; }
  $turn->targets[0]->stats->currentHp = 15;
  $turn->action = new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill(
    'Three strikes', '', '*', 4, 0,
    scope: new \Ichiloto\Engine\Entities\ItemScope(number: \Ichiloto\Engine\Entities\Enumerations\ItemScopeNumber::ALL),
    invocation: new \Ichiloto\Engine\Entities\Skills\SkillInvocation(accuracy: $miss ? 1 : 0, repeat: 3),
    effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\HPDamageSkillEffect('10', variance: 0)]),
    random: new class implements CombatRandomSource {
      public function nextInt(int $minimum, int $maximum): int { return $maximum; }
    });
  $engine->run($context);
  $field = $scene->ui->fieldWindow;
  $playback = $field->getCommandPlayback();
  $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
  $engine->run($context);
  $result = $turn->action->lastResult;
  expect($turn->battler->stats->currentMp)->toBe(6)->and($result->targetCount())->toBe(2)
    ->and($result->hitCount())->toBe($miss ? 0 : 5)
    ->and($result->actualHpLost())->toBe($miss ? 0 : 45)
    ->and(array_map(fn($target) => $target->stats->currentHp, $turn->targets))->toBe($miss ? [15, 100] : [0, 70])
    ->and($playback->getPoseRole($turn->targets[0]))->toBe($miss
      ? \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::IDLE : \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::KNOCKOUT)
    ->and($playback->getPoseRole($turn->targets[1]))->toBe($miss
      ? \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::IDLE : \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::DAMAGE)
    ->and(array_column($field->getFeedback(), 'battler'))->toBe($turn->targets);
  $first = $presentation->frame($field)->toArray();
  expect($presentation->frame($field)->toArray())->toBe($first)->and($turn->action->lastResult)->toBe($result);
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
  $engine->run($context);
  expect($field->getCommandPlayback())->toBeNull()->and($field->getFeedback())->toBeEmpty()
    ->and($turn->battler->stats->currentMp)->toBe(6)->and($turn->action->lastResult)->toBe($result);
  $engine->stop();
})->with([[false, false], [true, false], [false, true], [true, true]]);

it('retains a self-targeted guard pose without showing a false miss', function (bool $atb) {
  [$engine, $context, $scene, , , $turn] = graphicalCommandRuntime($atb);
  $turn->targets = [$turn->battler];
  $turn->action = new \Ichiloto\Engine\Battle\Actions\GuardAction('Guard');
  $engine->run($context);
  $field = $scene->ui->fieldWindow;
  $playback = $field->getCommandPlayback();
  $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
  $engine->run($context);
  expect($turn->battler->isGuarding)->toBeTrue()->and($field->getFeedback())->toBeEmpty()
    ->and($playback->getPoseRole($turn->battler))->toBe(\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::GUARD);
  $engine->stop();
})->with([false, true]);

it('uses registered base scale for optional geometry and diagnoses unusable registration without losing artwork', function (float $width) {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $set = new \Ichiloto\Engine\Battle\Presentation\BattlePoseSet([
    'idle' => new \Ichiloto\Engine\Battle\Presentation\BattlerPose('graphical-canvas/synthetic-320x180.png', pivotY: .9),
  ], displayWidth: $width);
  $posed = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $set]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $posed, $this->root);
  $image = array_find($presentation->frame()->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  $slot = $presentation->getSlot($hero);
  // An unusable width falls back to the base art's contain fit in its slot.
  $scale = $width === 120.0 ? 120 / 143 : min($slot->width / 143, $slot->height / 181);
  expect($image->asset)->toBe('graphical-canvas/synthetic-320x180.png')
    ->and($image->destination->width / 320)->toEqualWithDelta($scale, .000001)
    ->and($image->destination->height / 180)->toEqualWithDelta($scale, .000001)
    ->and($image->destination->x + 160 * $scale)->toEqualWithDelta($slot->x, .000001)
    ->and($image->destination->y + 162 * $scale)->toEqualWithDelta($slot->y, .000001);
  if ($width === 16000.0) {
    expect(file_get_contents($this->logRoot . '/warning.log'))->toContain('Registered base battler placement unavailable');
  }
})->with([120.0, 16000.0]);

it('diagnoses combined optional effect budgets while retaining the base frame and exactly one impact', function (bool $pixelBudget) {
  $root = createTestDirectory('ichiloto-battle-budget-');
  mkdir($root . '/graphical-canvas', 0777, true);
  foreach (['synthetic-143x181.png', 'synthetic-320x180.png'] as $file) {
    copy($this->root . '/graphical-canvas/' . $file, $root . '/graphical-canvas/' . $file);
  }
  try {
    if ($pixelBudget) { \Tests\Support\Rendering\writeTestPng($root . '/oversized.png', 4096, 4096); }
    [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
    $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
      ui: $catalog->ui, defaultArena: $catalog->defaultArena,
      actorPoses: ['Hero' => new BattlePoseSet([], displayWidth: 192)]);
    $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
    $scene = graphicalBattleScene($battle, $presentation);
    $scene->ui = new BattleScreen($scene);
    $effect = new \Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline('budget', '', fps: 10,
      playbackSegments: [['startFrame' => 0, 'endFrame' => 1, 'layer' => $pixelBudget ? 'image' : 'glyph',
        'drawCommands' => [['trackId' => 'spark', 'assetId' => $pixelBudget ? 'oversized.png' : '', 'content' => '*',
          'payload' => ['columns' => 1, 'rows' => 1, 'sourceFrame' => 0]]]]], defaults: ['lengthFrames' => 2]);
    $executions = 0;
    $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
      new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
        new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect),
      $hero, [$enemies[0]], \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::ATTACK,
      function () use (&$executions) { $executions++; }, static fn() => null);
    $scene->ui->fieldWindow->setCommandPlayback($playback);
    $playback->update($playback->plan->phases['target']['start'] / 120);
    $ui = [];
    if (!$pixelBudget) {
      for ($index = 0; $index < \Ichiloto\Engine\Rendering\Presentation\StyledPresentationFrame::MAX_TEXT_LAYERS; $index++) {
        $ui[] = new \Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasTextLayer('ui-' . $index, 250, 0, 0,
          new \Ichiloto\Engine\Rendering\Transport\RendererGridConfig(1, 1),
          [new \Ichiloto\Engine\Rendering\Presentation\PresentationTextRun(0, 0, '*')]);
      }
    }
    $frame = $presentation->frame($scene->ui->fieldWindow, $ui);
    $base = array_find($frame->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
    $slot = $presentation->getSlot($hero);
    $registered = $slot->place($catalog->actors['Hero'], 192);
    $expected = new CanvasRectangle($registered->x - $slot->width * .25 * $playback->getAdvanceFraction(),
      $registered->y, $registered->width, $registered->height);
    expect($frame->images)->toHaveCount(4)->and($frame->textLayers)->toHaveCount(count($ui))
      ->and($playback->presentationFailure)->not->toBeNull()->and($executions)->toBe(0)
      ->and($base->asset)->toBe($catalog->actors['Hero']->asset)
      ->and($base->destination)->toEqual($expected);
    CanvasImagePreflight::inspect($frame->images, $root);
    $playback->update(10);
    expect($executions)->toBe(1)->and($playback->isCompleted)->toBeTrue();
    $playback->update(10);
    expect($executions)->toBe(1);
    $invalidUi = array_fill(0, 65, $ui[0] ?? new \Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasTextLayer(
      'invalid-ui', 250, 0, 0, new \Ichiloto\Engine\Rendering\Transport\RendererGridConfig(1, 1), []));
    expect(fn() => $presentation->frame($scene->ui->fieldWindow, $invalidUi))->toThrow(InvalidArgumentException::class);
  } finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
  }
})->with([false, true]);

it('continues an actual command after a presentation redraw fails', function () {
  [$engine, $context, $scene, , $action] = graphicalCommandRuntime(false);
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  $scene->ui->failRedraw = true;
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, .05);
  $engine->run($context);
  expect($playback->presentationFailure?->getMessage())->toBe('effect redraw offline')
    ->and($action->executions)->toBe(0)->and($scene->ui->fieldWindow->getCommandPlayback())->toBe($playback);
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
  $engine->run($context);
  expect($action->executions)->toBe(1)->and($scene->ui->fieldWindow->getCommandPlayback())->toBeNull();
  $engine->stop();
});

it('cancels an in-flight command when its battle scene is stopped', function (bool $atb) {
  [$engine, $context, $scene, , $action] = graphicalCommandRuntime($atb);
  $events = $this->getStubBuilder(\Ichiloto\Engine\Events\EventManager::class)->disableOriginalConstructor()
    ->onlyMethods(['removeEventListener'])->getStub();
  new ReflectionProperty(AbstractScene::class, 'eventManager')->setValue($scene, $events);
  new ReflectionProperty(AbstractScene::class, 'modalEventHandler')->setValue($scene, static fn() => null);
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  $camera = $this->getMockBuilder(Camera::class)->disableOriginalConstructor()->onlyMethods(['stop'])->getMock();
  $camera->expects($this->exactly(2))->method('stop');
  new ReflectionProperty(AbstractScene::class, 'camera')->setValue($scene, $camera);
  $scene->stop();
  $scene->stop();
  $playback->update(10);
  expect($action->executions)->toBe(0)->and($playback->isCompleted)->toBeTrue()
    ->and($scene->ui->fieldWindow->getCommandPlayback())->toBeNull()->and($engine->state)->toBeNull();
})->with([false, true]);

it('does not cancel an engine now owned by a different battle screen', function () {
  [$engine, $context, $scene, , $action] = graphicalCommandRuntime(false);
  $engine->run($context);
  $engine->stopForScreen(new BattleScreen($scene));
  expect($scene->ui->fieldWindow->getCommandPlayback())->not->toBeNull()->and($action->executions)->toBe(0);
  $engine->stop();
});

it('removes terminal command shake while retaining anchored glyph effects and the shared playhead', function () {
  [, , $scene] = graphicalCommandRuntime(false);
  $field = $scene->ui->fieldWindow;
  $effect = new \Ichiloto\Engine\Cutscenes\Summons\SummonCompiledCutscene('shake', '', fps: 10,
    playbackSegments: [['startFrame' => 0, 'endFrame' => 3, 'layer' => 'glyph',
      'drawCommands' => [['trackId' => 'body', 'content' => '*', 'position' => ['x' => 10, 'y' => 2]]]]],
    defaults: ['lengthFrames' => 4]);
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
    new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect),
    $scene->party->battlers->toArray()[0], [$scene->troop->members->toArray()[0]],
    \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::MAGIC, static fn() => null, static fn() => null);
  $field->setCommandPlayback($playback);
  $start = $playback->plan->phases['target']['start'];
  $playback->update($start / 120);
  $render = new ReflectionMethod($field, 'renderCommandEffects');
  $queued = new ReflectionProperty($field, 'magicCastEffects');
  $render->invoke($field);
  $baseX = $queued->getValue($field)[0]['x'];
  $field->beginSummonShake($start, 12, 2);
  $render->invoke($field);
  expect($queued->getValue($field)[0]['x'])->toBe($baseX);
  $playback->update(1 / 120);
  $render->invoke($field);
  expect($queued->getValue($field)[0]['x'])->toBe($baseX);
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class, new PlaySettings(['accessibility' => ['reducedMotion' => true]]));
  $render->invoke($field);
  expect($queued->getValue($field)[0]['x'])->toBe($baseX);
  $scene->getGame()->engine->stop();
});

it('keeps command visual cues owned by presenters instead of applying legacy fullscreen flashes and shake', function (bool $atb) {
  [$engine, $context, $scene, , $action, , $turnContext] = graphicalCommandRuntime($atb);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, null);
  $engine->run($context);
  $field = $scene->ui->fieldWindow;
  $handle = new ReflectionMethod($engine->actionExecutionState, 'handleSummonCue');
  foreach (['flash' => ['scope' => 'screen', 'color' => 'white', 'durationFrames' => 20],
    'shake' => ['amplitude' => 5, 'durationFrames' => 20]] as $type => $payload) {
    $handle->invoke($engine->actionExecutionState, $turnContext, $scene->troop->members[0],
      ['type' => $type, 'payload' => $payload], 0, false);
  }
  expect(new ReflectionProperty($field, 'battleFlash')->getValue($field))->toBeNull()
    ->and(new ReflectionProperty($field, 'summonShake')->getValue($field))->toBeNull()
    ->and($action->executions)->toBe(0);
  $engine->stop();
})->with([false, true]);

it('loads numeric animation source and target effects through actual command execution', function (bool $broken) {
  $cwd = getcwd();
  $root = \getTestTemporaryDirectory() . '/ichiloto-command-project-' . bin2hex(random_bytes(6));
  mkdir($root . '/assets/Data', 0777, true);
  mkdir($root . '/assets/Animations/spark', 0777, true);
  copy(__DIR__ . '/../Fixtures/Renderer/test-sprite.png', $root . '/assets/spark.png');
  $data = ['fps' => 5, 'lengthFrames' => 2, 'restFrame' => 1, 'tracks' => [[
    'id' => 'spark', 'type' => 'image', 'asset' => $broken ? 'missing.png' : 'spark.png',
    'sheet' => ['columns' => 2, 'rows' => 1],
    'keyframes' => [['frame' => 0, 'sourceFrame' => 0], ['frame' => 1, 'sourceFrame' => 1]],
  ]], 'cues' => [['id' => 'impact', 'frame' => 1, 'type' => 'applyEffect']],
    'effectTiming' => ['mode' => 'cue', 'cueId' => 'impact']];
  file_put_contents($root . '/assets/Animations/spark/spark.timeline.php', '<?php return ' . var_export($data, true) . ';');
  file_put_contents($root . '/assets/Data/animations.php', '<?php return ' . var_export([[
    'id' => 7, 'name' => 'A different animation name', 'sourceEffect' => 'spark', 'targetEffect' => 'spark',
    'frames' => [['index' => 1, 'cells' => [['symbol' => '*', 'x' => 0, 'y' => 0]]]],
  ]], true) . ';');
  try {
    chdir($root);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::beginBattle();
    [$engine, $context, $scene, , , $turn, $turnContext] = graphicalCommandRuntime(false);
    $turn->battler->stats->currentMp = $turn->battler->stats->totalMp = 10;
    $turn->targets[0]->stats->currentHp = 70;
    $turn->action = new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill(
      'Changed display name', 'Heal', '*', 2, 0,
      effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\HPRecoverSkillEffect('5')], animationId: 7),
      random: new class implements CombatRandomSource {
        public function nextInt(int $minimum, int $maximum): int { return intdiv($minimum + $maximum, 2); }
      });
    $engine->run($context);
    $playback = $scene->ui->fieldWindow->getCommandPlayback();
    expect($turnContext->getEffectTimelineLibrary())->toBe($turnContext->getEffectTimelineLibrary());
    if (!$broken) {
      // The live graphical plan no longer includes the inactive legacy Terminal companion.
      expect($playback->plan->phases['source']['length'])->toBe(48)
        ->and($playback->plan->phases['target']['length'])->toBe(48)
        ->and($playback->plan->terminalTiming)->toBeNull()
        ->and($playback->plan->terminalTarget)->toBeNull()
        ->and(array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'])
        ->toBe($playback->plan->phases['target']['start'] + 24);
    } else {
      expect(array_column($playback->plan->timeline->playbackSegments, 'layer'))->toBe(['glyph']);
    }
    $impact = array_find($playback->plan->timeline->cueSchedule, fn($cue) => $cue['type'] === 'commandImpact')['frame'];
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, ($impact + 1) / 120);
    $engine->run($context);
    expect($turn->battler->stats->currentMp)->toBe(8)->and($turn->targets[0]->stats->currentHp)->toBe(75)
      ->and($turn->isCompleted)->toBeTrue();
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
    $engine->run($context);
    expect($turn->battler->stats->currentMp)->toBe(8)->and($turn->targets[0]->stats->currentHp)->toBe(75);
    $engine->stop();
  } finally {
    chdir($cwd);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::endBattle();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
  }
})->with([false, true]);

it('keeps paced Terminal treatments and removes their inactive companion from graphical commands in both battle modes', function (bool $atb, bool $graphical, bool $reduced) {
  $cwd = getcwd();
  $root = \getTestTemporaryDirectory() . '/ichiloto-paced-command-' . bin2hex(random_bytes(6));
  mkdir($root . '/assets/Data', 0777, true);
  mkdir($root . '/assets/Animations/paced', 0777, true);
  copy(__DIR__ . '/../Fixtures/Renderer/test-sprite.png', $root . '/assets/spark.png');
  $data = ['presentations' => [
    'terminal' => ['lengthFrames' => 5, 'restFrame' => 2, 'cadence' => 'battle_phase', 'tracks' => [[
      'id' => 'terminal', 'type' => 'glyph', 'anchor' => 'target',
      'keyframes' => array_map(static fn(int $frame): array => ['frame' => $frame, 'content' => '*',
        'position' => ['x' => $frame - 2, 'y' => 0], 'color' => 'yellow'], range(0, 4)),
    ]]],
    'graphical' => ['fps' => 25, 'lengthFrames' => 2, 'restFrame' => 1, 'tracks' => [[
      'id' => 'art', 'type' => 'image', 'asset' => 'spark.png', 'keyframes' => [['frame' => 0, 'duration' => 2]],
    ]]],
  ]];
  file_put_contents($root . '/assets/Animations/paced/paced.timeline.php', '<?php return ' . var_export($data, true) . ';');
  file_put_contents($root . '/assets/Data/animations.php', '<?php return ' . var_export([[
    'id' => 7, 'name' => 'Binding without cells', 'targetEffect' => 'paced',
  ]], true) . ';');
  $engine = null;
  try {
    chdir($root);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::beginBattle();
    [$engine, $context, $scene, , , $turn] = graphicalCommandRuntime($atb, $reduced);
    if (!$graphical) { new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, null); }
    $turn->battler->stats->currentMp = $turn->battler->stats->totalMp = 10;
    $turn->targets[0]->stats->currentHp = 70;
    $turn->action = new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill(
      'Renamable command', 'Heal', '*', 2, 0,
      effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\HPRecoverSkillEffect('5')], animationId: 7),
      random: new class implements CombatRandomSource {
        public function nextInt(int $minimum, int $maximum): int { return intdiv($minimum + $maximum, 2); }
      });
    $engine->run($context);
    $playback = $scene->ui->fieldWindow->getCommandPlayback();
    $phaseLength = $graphical ? (int)ceil(2 / 25 * 120)
      : (int)ceil(max(.01, $scene->ui->getPacing()->getTurnTimings($turn->action)->effectAnimation) * 120 - 1e-9);
    expect($playback->plan->phases['target']['length'])->toBe($phaseLength)
      ->and($playback->plan->terminalTarget)->toBeNull()
      ->and($playback->presentationFailure)->toBeNull();
    $targetStart = $playback->plan->phases['target']['start'];
    $playback->update(($targetStart + (int)ceil($phaseLength * 2 / 5)) / 120);
    $segments = $playback->getActiveSegments($reduced, !$graphical);
    expect(array_column($segments, 'layer'))->toContain($graphical ? 'image' : 'glyph');
    if (!$graphical) {
      expect($segments[0]['drawCommands'][0]['payload']['anchor'])->toBe('target');
    }
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
    $engine->run($context);
    expect($turn->battler->stats->currentMp)->toBe(8)->and($turn->targets[0]->stats->currentHp)->toBe(75)
      ->and($scene->ui->fieldWindow->getCommandPlayback())->toBeNull();
    $engine->run($context);
    expect($turn->battler->stats->currentMp)->toBe(8)->and($turn->targets[0]->stats->currentHp)->toBe(75);
  } finally {
    $engine?->stop();
    chdir($cwd);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::endBattle();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
  }
})->with([false, true])->with([false, true])->with([false, true]);

it('plays two explicitly authored slash passes after caster art with one real command resolution', function (bool $atb, bool $reduced) {
  $previous = getcwd();
  $root = \getTestTemporaryDirectory() . '/ichiloto-dual-effect-' . bin2hex(random_bytes(6));
  mkdir($root . '/assets/Data', 0777, true);
  mkdir($root . '/assets/graphical-canvas', 0777, true);
  foreach (['synthetic-143x181.png', 'synthetic-320x180.png'] as $file) {
    copy($this->root . '/graphical-canvas/' . $file, $root . '/assets/graphical-canvas/' . $file);
  }
  foreach (['test-sprite.png', 'cast.png', 'slash.png'] as $file) {
    copy($this->root . '/test-sprite.png', $root . '/assets/' . $file);
  }
  foreach (['cast' => 8, 'two-slashes' => 16] as $id => $length) {
    mkdir($root . '/assets/Animations/' . $id, 0777, true);
    $effect = ['fps' => 12, 'lengthFrames' => $length, 'restFrame' => 3, 'tracks' => [[
      'id' => $id, 'type' => 'image', 'asset' => $id === 'cast' ? 'cast.png' : 'slash.png',
      'sheet' => ['columns' => 8, 'rows' => 1], 'cells' => ['width' => 4, 'height' => 4],
      'keyframes' => array_map(static fn(int $frame): array => ['frame' => $frame, 'sourceFrame' => $frame % 8], range(0, $length - 1)),
    ]]];
    if ($id === 'two-slashes') {
      $effect['cues'] = [['id' => 'impact', 'frame' => 15, 'type' => 'applyEffect']];
      $effect['effectTiming'] = ['mode' => 'cue', 'cueId' => 'impact'];
    }
    file_put_contents($root . '/assets/Animations/' . $id . '/' . $id . '.timeline.php',
      '<?php return ' . var_export($effect, true) . ';');
  }
  file_put_contents($root . '/assets/Data/animations.php', '<?php return ' . var_export([[
    'id' => 7, 'name' => 'Authored two passes', 'sourceEffect' => 'cast', 'targetEffect' => 'two-slashes',
    'maxFrames' => 16, 'frames' => [
      ['index' => 1, 'cells' => [['symbol' => '/', 'x' => 0, 'y' => 0]]],
      ['index' => 9, 'cells' => [['symbol' => '\\', 'x' => 0, 'y' => 0]]],
    ],
  ]], true) . ';');
  $engine = null;
  try {
    chdir($root);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::beginBattle();
    $poses = graphicalCompletePoseSet();
    [$engine, $context, $scene, $presentation, , $turn] = graphicalCommandRuntime($atb, $reduced,
      poses: $poses, root: $root . '/assets');
    new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'audioManager')->setValue($scene->getGame(),
      new class extends \Ichiloto\Engine\Audio\AudioManager {
        public function __construct() {}
        public function playSystemSound(\Ichiloto\Engine\Audio\Enumerations\SystemSound $sound): void {}
      });
    $turn->battler->stats->currentMp = $turn->battler->stats->totalMp = 10;
    $turn->targets[0]->stats->defence = 0;
    $turn->action = new \Ichiloto\Engine\Battle\Actions\SkillBattleAction(new \Ichiloto\Engine\Entities\Skills\SpecialSkill(
      'Renamed command', '', '*', 4, 0,
      invocation: new \Ichiloto\Engine\Entities\Skills\SkillInvocation(accuracy: 0, repeat: 2),
      effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\HPDamageSkillEffect('10', variance: 0)], animationId: 7),
      random: new class implements CombatRandomSource {
        public function nextInt(int $minimum, int $maximum): int { return $maximum; }
      });
    $engine->run($context);
    $field = $scene->ui->fieldWindow;
    $playback = $field->getCommandPlayback();
    $observed = [];
    foreach (['source' => 8, 'target' => 16] as $phase => $length) {
      foreach (range(0, $length - 1) as $frameIndex) {
        $wanted = $playback->plan->phases[$phase]['start'] + $frameIndex * 10;
        new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
          ($wanted - $playback->session->currentFrame) / 120);
        $engine->run($context);
        $canvas = $presentation->frame($field);
        $effects = array_values(array_filter($canvas->images,
          static fn(CanvasImage $image): bool => str_starts_with($image->id, 'command-effect-')));
        $subject = $phase === 'source' ? $turn->battler : $turn->targets[0];
        expect($effects)->toHaveCount(1)->and($effects[0]->id)->toEndWith('-' . spl_object_id($subject))
          ->and($effects[0]->asset)->toBe($phase === 'source' ? 'cast.png' : 'slash.png')
          ->and($effects[0]->sourceRect->x)->toBe(($reduced ? 3 : $frameIndex % 8) * 4)
          ->and($effects[0]->destination->width)->toBe(192.0)
          ->and($playback->presentationFailure)->toBeNull();
        if ($phase === 'target') { $observed[] = $effects[0]->sourceRect->x; }
        expect($turn->battler->stats->currentMp)->toBe($phase === 'target' && $frameIndex === 15 ? 6 : 10)
          ->and($turn->targets[0]->stats->currentHp)->toBe($phase === 'target' && $frameIndex === 15 ? 80 : 100);
      }
    }
    $result = $turn->action->lastResult;
    expect($observed)->toBe($reduced ? array_fill(0, 16, 12) : [...range(0, 28, 4), ...range(0, 28, 4)])
      ->and($result->hitCount())->toBe(2)->and($result->actualHpLost())->toBe(20)
      ->and($playback->getPoseRole($turn->targets[0]))->toBe(BattlePoseRole::DAMAGE);
    $presentation->frame($field);
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
    $engine->run($context);
    expect($field->getCommandPlayback())->toBeNull()->and($turn->action->lastResult)->toBe($result)
      ->and($turn->battler->stats->currentMp)->toBe(6)->and($turn->targets[0]->stats->currentHp)->toBe(80);
  } finally {
    $engine?->stop();
    chdir($previous);
    \Ichiloto\Engine\Battle\BattleCommandCatalog::endBattle();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($root);
  }
})->with([false, true])->with([false, true]);

it('keeps terminal effect and popup anchors on the presented battler position', function (bool $enemyActs, bool $reduced) {
  [$engine, $context, $scene, , , $turn] = graphicalCommandRuntime(false, $reduced, $enemyActs);
  $field = $scene->ui->fieldWindow;
  $origin = new ReflectionMethod($field, 'resolveActionAnimationOrigin');
  $baseline = $origin->invoke($field, $turn->battler, \Ichiloto\Engine\Animations\AnimationTargetPosition::CENTER);
  $engine->run($context);
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, .2);
  $engine->run($context);
  $active = $origin->invoke($field, $turn->battler, \Ichiloto\Engine\Animations\AnimationTargetPosition::CENTER);
  expect($active['y'])->toBe($baseline['y']);
  if ($reduced) { expect($active)->toBe($baseline); }
  elseif ($enemyActs) { expect($active['x'])->toBeGreaterThan($baseline['x']); }
  else { expect($active['x'])->toBeLessThan($baseline['x']); }
  $engine->stop();
})->with([[false, false], [true, false], [false, true]]);

it('holds one terminal step through source target and result stages then returns without changing outcome timing', function (bool $atb, bool $enemyActs, bool $reduced) {
  [$engine, $context, $scene, , $action, $turn] = graphicalCommandRuntime($atb, $reduced, $enemyActs);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, null);
  $field = $scene->ui->fieldWindow;
  $origin = new ReflectionMethod($field, 'resolveActionAnimationOrigin');
  $getOrigin = fn() => $origin->invoke($field, $turn->battler, \Ichiloto\Engine\Animations\AnimationTargetPosition::CENTER);
  $idle = $getOrigin();
  $engine->run($context);
  $playback = $field->getCommandPlayback();
  $advanced = $getOrigin();
  if ($reduced) { expect($advanced)->toBe($idle); }
  elseif ($enemyActs) { expect($advanced['x'])->toBeGreaterThan($idle['x']); }
  else { expect($advanced['x'])->toBeLessThan($idle['x']); }
  foreach (['announce', 'source', 'target', 'reaction', 'return', 'finish'] as $phase) {
    $frame = $playback->plan->phases[$phase]['start'];
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
      ($frame - $playback->session->currentFrame + .1) / 120);
    $engine->run($context);
    expect($playback->phase)->toBe($phase)->and($getOrigin())->toBe(in_array($phase, ['return', 'finish'], true) ? $idle : $advanced);
    expect($action->executions)->toBe(in_array($phase, ['reaction', 'return', 'finish'], true) ? 1 : 0);
    if ($phase === 'announce') {
      expect($scene->ui->messageWindow->presentationSnapshot())->toBe('Fixture');
    } elseif ($phase === 'reaction') {
      expect(array_column($field->getFeedback(), 'battler'))->toBe($turn->targets)
        ->and($turn->targets[0]->stats->currentHp)->toBe(93);
    }
  }
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10);
  $engine->run($context);
  expect($field->getCommandPlayback())->toBeNull()->and($field->getFeedback())->toBeEmpty()
    ->and($getOrigin())->toBe($idle)->and($action->executions)->toBe(1);
  $engine->stop();
})->with([[false, false, false], [true, false, false], [false, true, false], [true, true, true]]);

it('emits no terminal bytes while an actual command holds its announcement across updates', function (bool $atb) {
  [$engine, $context, $scene, , $action] = graphicalCommandRuntime($atb);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, null);
  $engine->run($context);
  $playback = $scene->ui->fieldWindow->getCommandPlayback();
  new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null,
    ($playback->plan->phases['announce']['start'] + 1) / 120);
  $engine->run($context);
  $before = Console::snapshot();
  Console::setTerminalOutputEnabled(true);
  new ReflectionProperty(Console::class, 'terminalOutputStream')->setValue(null, null);
  ob_start();
  try {
    new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 1 / 120);
    $engine->run($context);
    $scene->ui->refreshField();
    expect(ob_get_contents())->toBe('')->and(Console::snapshot())->toEqual($before)
      ->and($action->executions)->toBe(0)->and($playback->phase)->toBe('announce');
  } finally {
    ob_end_clean();
    Console::setTerminalOutputEnabled(false);
    $engine->stop();
  }
})->with([false, true]);

afterEach(function () {
  foreach (glob($this->logRoot . '/*') ?: [] as $file) { unlink($file); }
  if (is_dir($this->logRoot)) { rmdir($this->logRoot); }
  foreach ($this->statics as $class => $properties) {
    foreach ($properties as $name => $value) { new ReflectionProperty($class, $name)->setValue(null, $value); }
  }
});

it('composes Results over the frozen real battlefield without changing awarded gameplay facts', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture(true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  new ReflectionProperty(BattleScene::class, 'resultsSkin')->setValue($scene, graphicalResultsFixtureSkin());
  $scene->result = new BattleResult('Victory', rewards: new BattleRewards(10000, 42,
    [ExperienceAwarder::award($hero, 10000)]));
  $awardedExperience = $hero->currentExp;
  $scene->beginResults();
  $scene->resultsPlayback->update(3);
  $frame = $scene->getPresentationCanvas();
  expect($scene->hasGraphicalResults())->toBeTrue()
    ->and($frame->images[0])->toEqual($presentation->frame()->images[0])
    ->and(array_column($frame->textLayers, 'id'))->toContain('results-heading')
    ->and(array_column($frame->textLayers, 'id'))->not->toContain('battle-ui-0', 'battle-pause');
  expect($scene->getPresentationCanvas()->toArray())->toBe($frame->toArray());
  $scene->endResults();
  expect($scene->hasGraphicalResults())->toBeFalse()
    ->and($scene->resultsPlayback)->toBeNull()
    ->and($hero->currentExp)->toBe($awardedExperience);
  $scene->beginResults();
  expect($scene->resultsPlayback->currentStage()['kind'])->toBe('primary')
    ->and($hero->currentExp)->toBe($awardedExperience);
});

it('keeps Results out of battle entry and opens it with ready artwork for the actual award recipients', function () {
  $root = createTestDirectory('results-artwork-residency');
  $file = $root . '/' . BattlePresentationCatalog::FILE;
  mkdir(dirname($file), 0700, true);
  foreach (['skin.png', 'pause.png', 'results.png', 'hero.png', 'other.png'] as $asset) {
    \Tests\Support\Rendering\writeTestPng($root . '/' . $asset, 32, 48);
  }
  $code = <<<'PHP'
<?php
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattlePauseSkin;
use Ichiloto\Engine\Battle\Presentation\BattleResultsSkin;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
$catalog = require __FIXTURE__;
$art = static fn(string $asset) => new CanvasNineSlice($asset, new SpriteSourceRect(0, 0, 32, 48));
return new BattlePresentationCatalog([], [], [], ui: $catalog->ui, pause: new BattlePauseSkin(
  array_fill_keys(BattlePauseSkin::TEXTURES, $art('pause.png')),
  array_fill_keys(BattlePauseSkin::COLORS, $catalog->ui->skin->colors['text'])), results: new BattleResultsSkin(
  ['selector' => $art('skin.png')] + array_fill_keys(
    ['panel', 'quiet', 'track', 'selector', 'portrait', 'exp', 'divider', 'button'], $art('results.png')),
  array_fill_keys(['text', 'muted', 'accent', 'positive', 'negative', 'ink'], $catalog->ui->skin->colors['text']),
  ['Hero' => ['menu' => $art('hero.png')], 'Other' => ['menu' => $art('other.png')]]));
PHP;
  file_put_contents($file, str_replace('__FIXTURE__',
    var_export(__DIR__ . '/../Fixtures/BattlePresentation/shared-ui.php', true), $code));
  $capabilities = ['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects', 'asset_holds'];
  $transport = new FakeRendererTransport();
  $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2,
    'type' => 'ready', 'capabilities' => $capabilities], JSON_THROW_ON_ERROR))];
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $root,
    requiredCapabilities: $capabilities), $transport);
  $acknowledge = static function (array $requests) use ($runtime): void {
    $runtime->assetHolds->applyFeedback(AssetHoldFeedback::fromArray(['holds' =>
      array_map(static fn($r): array => ['id' => $r->id, 'revision' => $r->revision,
        'attempt' => 1, 'state' => 'held', 'regionBytes' => 256, 'baseBytes' => 0], $requests),
      'holdCapacity' => createTestAssetHoldCapacity(0, 0)]));
  };
  $scene = null;
  try {
    $runtime->start('Results artwork fixture', 135, 36);
    [$fixture, , $hero] = graphicalBattleFixture(true);
    $scene = graphicalBattleConfigurationScene($runtime);
    $scene->configure(new BattleConfig($fixture->party, $fixture->troop));
    new ReflectionProperty(AbstractScene::class, 'camera')->setValue($scene, new Camera($scene, 135, 36));
    $scene->ui = new BattleScreen($scene);
    $scene->prepareBattleResources();
    $entry = $scene->getBattleResourceRequests();
    expect(array_map(static fn($r) => $r->resource->asset, $entry))->toBe(['skin.png']);
    $acknowledge($entry);
    expect($scene->canPresentSceneFrame())->toBeTrue();

    $scene->result = new BattleResult('Victory', rewards: new BattleRewards(10000, 42,
      [ExperienceAwarder::award($hero, 10000)]));
    $awardedExperience = $hero->currentExp;
    $scene->beginResults();
    $victory = new \Ichiloto\Engine\Scenes\Battle\States\BattleVictoryState(
      new \Ichiloto\Engine\Scenes\SceneStateContext($scene));
    $scene->setState($victory);
    $desired = $runtime->assetHolds->getDesiredRequests();
    expect(array_map(static fn($r) => $r->resource->asset, $desired))->toBe(['skin.png', 'results.png', 'hero.png'])
      ->and($desired[0])->toBe($entry[0])
      ->and($scene->canPresentSceneFrame())->toBeFalse()
      ->and(array_column($scene->getPresentationCanvas()->textLayers, 'id'))->not->toContain('results-heading');
    new ReflectionProperty(\Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 10.0);
    $victory->execute();
    expect($scene->resultsPlayback->reveal())->toBe(0.0);
    $acknowledge($desired);
    $victory->execute();
    expect($scene->resultsPlayback->reveal())->toBe(0.0)->and($scene->canPresentSceneFrame())->toBeTrue();
    new ReflectionProperty(\Ichiloto\Engine\Core\Time::class, 'deltaTime')->setValue(null, 0.2);
    $victory->execute();
    expect($scene->resultsPlayback->reveal())->toBeGreaterThan(0)
      ->and(array_column($scene->getPresentationCanvas()->textLayers, 'id'))->toContain('results-heading');
    $scene->endResults();
    expect($runtime->assetHolds->getDesiredRequests())->toBe($entry)
      ->and($hero->currentExp)->toBe($awardedExperience);
  } finally {
    $scene?->endResults();
    $runtime->shutdown();
  }
});

it('plays the EXP tally while graphical Results count EXP, never for the terminal projection, and stops on close', function (bool $graphical) {
  [$battle, $catalog, $hero] = graphicalBattleFixture(true);
  $scene = graphicalBattleScene($battle, GraphicalBattlePresentation::prepare($battle, $catalog, $this->root));
  if ($graphical) { new ReflectionProperty(BattleScene::class, 'resultsSkin')->setValue($scene, graphicalResultsFixtureSkin()); }
  $scene->result = new BattleResult('Victory', rewards: new BattleRewards(10000, 42, [ExperienceAwarder::award($hero, 10000)]));
  $manager = makeCounterTickManager(bindsExpTally: true);
  $instance = new ReflectionProperty(Ichiloto\Engine\Audio\AudioManager::class, 'instance');
  $previous = $instance->getValue();
  $instance->setValue(null, $manager);
  try {
    $scene->beginResults();
    $scene->resultsPlayback->update(1.2);
    $manager->update();
    expect($scene->resultsPlayback->animatesCounts)->toBe($graphical)
      ->and($manager->counterSound->isPlaying)->toBe($graphical)
      ->and(listSpawnedSoundFiles($manager))->toBe($graphical ? ['tally.wav'] : []);
    $scene->endResults();
    expect($manager->counterSound->isPlaying)->toBeFalse()
      ->and(array_filter($manager->spawnedPlaybacks, static fn($player) => $player->isRunning))->toBe([]);
  } finally {
    $instance->setValue(null, $previous);
    $manager->shutdown();
  }
})->with(['graphical' => true, 'terminal' => false]);

it('sounds the EXP tally under the victory music while native Results count EXP on the macOS players', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture(true);
  $scene = graphicalBattleScene($battle, GraphicalBattlePresentation::prepare($battle, $catalog, $this->root));
  new ReflectionProperty(BattleScene::class, 'resultsSkin')->setValue($scene, graphicalResultsFixtureSkin());
  $scene->result = new BattleResult('Victory', rewards: new BattleRewards(10000, 42, [ExperienceAwarder::award($hero, 10000)]));
  $fanfare = makeAudioAssetsRoot(['fanfare.mp3']) . '/fanfare.mp3';
  // macOS: one-shot sounds play through afplay; music and loops prefer mpv, whose volume is cubic.
  $manager = makeCounterTickManager(['sfx' => true, 'music' => true, 'master_volume' => 75,
    'bgm' => ['victory' => $fanfare], 'sound_volumes' => ['exp_tally' => 30]], bindsExpTally: true,
    backends: [new Ichiloto\Engine\Audio\Backends\AfplayBackend(), new Ichiloto\Engine\Audio\Backends\MpvBackend()]);
  $instance = new ReflectionProperty(Ichiloto\Engine\Audio\AudioManager::class, 'instance');
  $previous = $instance->getValue();
  $instance->setValue(null, $manager);
  $delta = new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime');
  $oldDelta = $delta->getValue();
  $victory = new Ichiloto\Engine\Scenes\Battle\States\BattleVictoryState(new Ichiloto\Engine\Scenes\SceneStateContext($scene));
  // One game frame: the scene updates its count, then the audio manager is pumped.
  $runFrames = static function (float $seconds) use ($victory, $manager): void {
    for ($elapsed = 0.0; $elapsed < $seconds - 1e-9; $elapsed += 0.05) { $victory->execute(); $manager->update(); }
  };
  // The gain a player applies: mpv cubes its volume fraction.
  $gainOf = static fn(array $command): float => ((float)substr($command[4], strlen('--volume=')) / 100) ** 3;
  try {
    $scene->setState($victory);
    $delta->setValue(null, 0.05);
    $runFrames(0.5);
    expect($manager->counterSound->isPlaying)->toBeFalse()->and(listSpawnedSoundFiles($manager))->toBe(['fanfare.mp3']);
    $runFrames(0.6);
    [$music, $tally] = $manager->spawnedCommands;
    expect($scene->resultsPlayback->isCounting)->toBeTrue()
      ->and($manager->counterSound->isPlaying)->toBeTrue()
      ->and(listSpawnedSoundFiles($manager))->toBe(['fanfare.mp3', 'tally.wav'])
      ->and($tally[0])->toBe('mpv')->and($tally)->toContain('--loop-file=inf')
      // Master 75 under the tally's own 30: the same gain afplay would apply to a one-shot sound.
      ->and($gainOf($tally))->toEqualWithDelta(0.75 * 0.30, 0.002)
      ->and($gainOf($music))->toEqualWithDelta(0.75, 0.002)
      ->and($gainOf($tally) / $gainOf($music))->toEqualWithDelta(0.30, 0.005);
    // The count ends before Continue: the tally stops with it, without a respawn.
    $runFrames(1.5);
    expect($scene->resultsPlayback->isCounting)->toBeFalse()
      ->and($scene->resultsPlayback->isFinished())->toBeFalse()
      ->and($manager->counterSound->isPlaying)->toBeFalse()
      ->and(listSpawnedSoundFiles($manager))->toBe(['fanfare.mp3', 'tally.wav'])
      ->and($manager->spawnedPlaybacks[1]->isRunning)->toBeFalse();
    $victory->exit();
    expect($scene->resultsPlayback)->toBeNull()->and($manager->counterSound->isPlaying)->toBeFalse();
  } finally {
    $delta->setValue(null, $oldDelta);
    $instance->setValue(null, $previous);
    $manager->shutdown();
  }
});

it('keeps victory input presentation-only and finishes the exit without an extra confirmation', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture(true);
  $scene = graphicalBattleScene($battle, GraphicalBattlePresentation::prepare($battle, $catalog, $this->root));
  new ReflectionProperty(BattleScene::class, 'resultsSkin')->setValue($scene, graphicalResultsFixtureSkin());
  $scene->result = new BattleResult('Victory', rewards: new BattleRewards(1, 0, [ExperienceAwarder::award($hero, 1)]));
  $context = new Ichiloto\Engine\Scenes\SceneStateContext($scene);
  $victory = new class($context) extends Ichiloto\Engine\Scenes\Battle\States\BattleVictoryState {
    protected function playVictoryMusic(): void {}
  };
  $end = new class($context) extends Ichiloto\Engine\Scenes\Battle\States\BattleEndState {
    public bool $entered = false;
    public function enter(): void { $this->entered = true; }
  };
  new ReflectionProperty(BattleScene::class, 'endState')->setValue($scene, $end);
  $delta = new ReflectionProperty(Ichiloto\Engine\Core\Time::class, 'deltaTime');
  $oldDelta = $delta->getValue();
  new ReflectionProperty(InputManager::class, 'config')->setValue(null,
    ['action' => ['keys' => [Ichiloto\Engine\IO\Enumerations\KeyCode::ENTER]]]);
  try {
    $scene->setState($victory);
    $delta->setValue(null, 0.01);
    $victory->execute();
    new ReflectionProperty(InputManager::class, 'keyPress')->setValue(null, Ichiloto\Engine\IO\Enumerations\KeyCode::ENTER);
    new ReflectionProperty(InputManager::class, 'previousKeyPress')->setValue(null, null);
    $victory->execute();
    expect($scene->resultsPlayback->isComplete())->toBeTrue()->and($end->entered)->toBeFalse();
    $victory->execute();
    expect($end->entered)->toBeFalse();
    new ReflectionProperty(InputManager::class, 'keyPress')->setValue(null, null);
    $delta->setValue(null, 0.2);
    $victory->execute();
    new ReflectionProperty(InputManager::class, 'keyPress')->setValue(null, Ichiloto\Engine\IO\Enumerations\KeyCode::ENTER);
    $victory->execute();
    expect($scene->resultsPlayback->isExiting())->toBeTrue()->and($end->entered)->toBeFalse();
    new ReflectionProperty(InputManager::class, 'keyPress')->setValue(null, null);
    $delta->setValue(null, 30.0);
    $victory->resume();
    $victory->execute();
    expect($end->entered)->toBeFalse();
    $delta->setValue(null, 0.5);
    $victory->execute();
    expect($end->entered)->toBeTrue()->and($scene->resultsPlayback)->toBeNull()
      ->and($hero->currentExp)->toBe(2);
  } finally {
    $delta->setValue(null, $oldDelta);
  }
});

it('resolves pivots and contain sizes in independent fractional canvas units', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $canvas = $presentation->frame();
  // A party of one stands in the formation's front slot, (969, 501) containing 151x183.
  $scale = 183 / 181;
  expect(graphicalCombatantImage($canvas, $battle->party->members[0])->destination->toArray())
    ->toBe(['x' => 969 - 71.5 * $scale, 'y' => 501 - 181 * $scale, 'width' => 143 * $scale, 'height' => 183.0]);
  Console::syncDimensions(80, 24);
  expect($presentation->frame()->toArray())->toBe($canvas->toArray());
});

it('selects an explicit scene or declared default independently of troop identity', function () {
  [$fixture, $catalog] = graphicalBattleFixture();
  $base = $catalog->arenas['arena.test'];
  $yard = new BattleArenaDefinition('Yard', new CanvasImage('yard', $base->background->asset, $base->background->destination));
  $catalog = new BattlePresentationCatalog(['arena.test' => $base, 'arena.yard' => $yard],
    $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: 'arena.test');
  $battle = new BattleConfig($fixture->party, $fixture->troop, settings: ['battleArena' => 'arena.yard']);
  expect(GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->arena)->toBe($yard)
    ->and(GraphicalBattlePresentation::prepare($fixture, $catalog, $this->root)->arena)->toBe($base)
    ->and($catalog->getArenaChoices())->toBe(['arena.test' => 'Test scene', 'arena.yard' => 'Yard'])
    ->and($battle->entryRulesEvaluated())->toBeFalse();
  $restored = unserialize(serialize($battle));
  expect($catalog->getArenaFor($restored))->toBe($yard)
    ->and(GraphicalBattlePresentation::prepare($restored, $catalog, $this->root)->frame()->images)->toHaveCount(4);
  $renamed = new BattleConfig($fixture->party, new Troop('Different name', definitionId: 'different-id'));
  expect($catalog->getArenaFor($renamed))->toBe($base);
  $noDefault = new BattlePresentationCatalog(['Twins' => $base], [], []);
  expect($noDefault->getArenaFor($fixture))->toBeNull()
    ->and(fn() => new BattlePresentationCatalog([], [], [], defaultArena: 'missing'))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid explicit scene keys rather than using the default', function (mixed $key, string $error) {
  [$fixture, $catalog] = graphicalBattleFixture();
  $battle = new BattleConfig($fixture->party, $fixture->troop, settings: ['battleArena' => $key]);
  expect(fn() => GraphicalBattlePresentation::prepare($battle, $catalog, $this->root))->toThrow($error)
    ->and($battle->entryRulesEvaluated())->toBeFalse();
})->with([
  'unknown' => ['arena.missing', RuntimeException::class],
  'empty' => ['', InvalidArgumentException::class],
  'controls' => ["arena\nyard", InvalidArgumentException::class],
  'array' => [[], InvalidArgumentException::class],
  'integer' => [42, InvalidArgumentException::class],
  'null' => [null, InvalidArgumentException::class],
]);

it('keeps the same troop formation across every background and after roster reordering', function () {
  [$fixture, $catalog, , $enemies] = graphicalBattleFixture();
  $base = $catalog->arenas['arena.test'];
  $yard = new BattleArenaDefinition('Yard', new CanvasImage('yard', $base->background->asset, $base->background->destination));
  $catalog = new BattlePresentationCatalog(['arena.test' => $base, 'arena.yard' => $yard],
    $catalog->actors, $catalog->enemies, ui: $catalog->ui, defaultArena: 'arena.test');
  $before = GraphicalBattlePresentation::prepare($fixture, $catalog, $this->root)->frame();
  $battle = new BattleConfig($fixture->party, $fixture->troop, settings: ['battleArena' => 'arena.yard']);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  expect(array_slice($presentation->frame()->images, 1))->toEqual(array_slice($before->images, 1))
    ->and($presentation->layout)->toBe($catalog->ui);
  $battle->troop->members[0] = $enemies[1];
  $battle->troop->members[1] = $enemies[0];
  expect(array_slice($presentation->frame()->images, 1))->toEqual(array_slice($before->images, 1));
});

it('refuses out-of-bounds troop placements without fabricating defaults', function () {
  [$fixture, $catalog, , $enemies] = graphicalBattleFixture();
  $battle = new BattleConfig($fixture->party, new Troop('Twins', $enemies,
    graphicalFormation: [getStageSlot(1400, 400, 100, 100), getStageSlot(530, 470, 120, 100)]));
  expect(fn() => GraphicalBattlePresentation::prepare($battle, $catalog, $this->root))->toThrow(InvalidArgumentException::class)
    ->and($battle->entryRulesEvaluated())->toBeFalse();
});

it('arranges troop members nobody placed beside the placed ones, on the ground, without moving the placed', function () {
  [$fixture, $catalog, , $enemies] = graphicalBattleFixture();
  $placed = getStageSlot(200, 560, 100, 100);
  $battle = new BattleConfig($fixture->party, new Troop('Twins', $enemies, graphicalFormation: [$placed, null]));
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $ground = $presentation->getStaging()->ground;
  [$first, $second] = array_map($presentation->getSlot(...), $enemies);
  expect([$first->x, $first->y])->toBe([200.0, 560.0])
    ->and($second->y)->toBeGreaterThanOrEqual($ground->top)->toBeLessThanOrEqual($ground->bottom)
    ->and(hypot($second->x - $first->x, $second->y - $first->y))->toBeGreaterThan(1.0);
  $unplaced = new BattleConfig($fixture->party, new Troop('Twins', $enemies));
  $arranged = GraphicalBattlePresentation::prepare($unplaced, $catalog, $this->root);
  // The arranged troop faces the party: its formation centres on the middle of the theme's party formation.
  $depths = array_map(fn($place) => $place->depth, $arranged->getStaging()->enemyPlaces);
  $slots = $catalog->ui->partySlots;
  expect((min($depths) + max($depths)) / 2)->toEqualWithDelta(array_sum(array_map(fn($slot) => $slot->depth, $slots)) / count($slots), .001);
});


it('degrades an explicit arena without a catalog to the terminal presentation and never blocks combat', function (bool $native) {
  [$fixture] = graphicalBattleFixture();
  $battle = new BattleConfig($fixture->party, $fixture->troop, settings: ['battleArena' => 'arena.yard']);
  $runtime = $native ? new RendererRuntime(
    new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root), new FakeRendererTransport()) : null;
  $scene = graphicalBattleConfigurationScene($runtime);
  // Presentation must never change whether combat happens: a missing
  // catalog under an explicit arena logs and degrades, and terminal play
  // never loads the catalog at all.
  $scene->configure($battle);
  expect($scene->config)->toBe($battle)->and($battle->entryRulesEvaluated())->toBeTrue()
    ->and($scene->graphicalPresentation)->toBeNull()
    ->and($scene->battleUiLayout)->toBeNull();
})->with([true, false]);

it('keeps repeated enemy instance IDs through target reorder feedback and removal', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();

  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $field = $scene->ui->fieldWindow;
  $field->focusTroopBattlers([1, 0]);
  $field->stepPartyBattlerForward($hero, 0);
  $first = $presentation->frame($field);
  $ids = array_map(fn($image) => $image->id, $first->images);
  expect(array_unique($ids))->toHaveCount(4)
    ->and(array_column($first->indicators, 'id'))->toEqualCanonicalizing([
      'selected-' . spl_object_id($enemies[0]), 'selected-' . spl_object_id($enemies[1]),
    ]);
  $field->focusTroopBattlers([0, 1]);
  expect($presentation->frame($field)->toArray())->toBe($first->toArray());
  $enemies[0]->stats->currentHp = 0;
  $field->showStatChangePopup($enemies[0], [['text' => '100', 'color' => Color::LIGHT_RED], ['text' => 'KO']]);
  $during = $presentation->frame($field);
  expect($during->images)->toHaveCount(4)
    ->and(array_any($during->textLayers, fn($layer) => array_any($layer->runs, fn($run) => $run->text === '100')))->toBeTrue();
  $field->clearStatChangePopups();
  $field->stepPartyBattlerBack($hero, 0);
  $after = $presentation->frame($field);
  expect(array_map(fn($image) => $image->id, $after->images))->toBe([$ids[0], $ids[1], $ids[3]])
    ->and($after->images[2]->destination)->toEqual($first->images[3]->destination)
    ->and($after->indicators)->toHaveCount(1);
});

it('selects the graphical field before constructing terminal battler output and clips UI to owned windows', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  Console::clear();
  $scene->ui->renderField();
  expect(trim(implode('', Console::snapshot()->rows)))->toBe('');
  Console::write('NOT A UI WINDOW', 50, 15);
  $scene->ui->showControls();
  $scene->ui->showMessage('Target: Twin');
  $layers = BattleCanvasUiAdapter::collect($scene, $presentation->layout);
  $text = implode('', array_map(fn($layer) => implode('', array_map(fn($run) => $run->text, $layer->runs)), $layers));
  expect($text)->toContain('Target: Twin')->not->toContain('NOT A UI WINDOW')->not->toContain('ASCII MUST NOT DRAW');
  expect(array_all($layers, fn($layer) => array_all($layer->runs, fn($run) => $run->background !== null)))->toBeTrue();
  $scene->ui->hideMessage();
  $scene->ui->hideControls();
  expect(BattleCanvasUiAdapter::collect($scene, $presentation->layout))->toBe([]);
});

it('keeps terminal battlefield output when optional graphical metadata is absent', function () {
  [$battle] = graphicalBattleFixture();
  expect(BattlePresentationCatalog::load($this->root))->toBeNull()
    ->and(GraphicalBattlePresentation::prepare($battle, new BattlePresentationCatalog([], [], []), '/missing'))->toBeNull();
  $scene = graphicalBattleScene($battle, null);
  $scene->ui->renderField();
  expect(implode('', Console::snapshot()->rows))->toContain('ASCII MUST NOT DRAW')
    ->and($scene->getPresentationCanvas())->toBeNull();
});

it('uses shared native controls without requiring encounter artwork and keeps the field below them', function () {
  [$battle, $catalog] = graphicalBattleFixture(skinned: true);
  $arena = $catalog->arenas['arena.test'];
  $layout = $catalog->ui;
  $catalog = new BattlePresentationCatalog([], [], [], ui: $layout);
  expect(GraphicalBattlePresentation::prepare($battle, $catalog, '/no-artwork-required'))->toBeNull()
    ->and($catalog->requiredCapabilities())->toBe(['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects']);
  $scene = graphicalBattleScene($battle, null, $layout);
  Console::clear();
  $scene->ui->renderField();
  $scene->ui->showControls();
  $scene->ui->showMessage('Shared action banner');
  Console::write('OLD FOOTER MUST NOT DRAW', 2, 32);
  Console::withLayer('modal', fn() => Console::write('MODAL ABOVE HUD', 3, 33), 2000);
  $frame = $scene->getPresentationCanvas();
  $layers = array_column($frame->textLayers, null, 'id');
  $field = $layers['battle-field'];
  expect($scene->ui->usesGraphicalField())->toBeFalse()
    ->and(implode('', array_column($field->runs, 'text')))->toContain('ASCII MUST NOT DRAW')->not->toContain('OLD FOOTER')
    ->and($field->layer)->toBe(0)
    ->and(array_all($frame->images, fn($image) => $image->layer > $field->layer))->toBeTrue()
    ->and(array_any($frame->images, fn($image) => str_starts_with($image->id, 'hud-stats-')))->toBeTrue()
    ->and(array_any($frame->textLayers, fn($layer) => $layer->layer >= 1500
      && str_contains(implode('', array_column($layer->runs, 'text')), 'MODAL ABOVE HUD')))->toBeTrue()
    ->and(implode('', array_map(fn($layer) => implode('', array_column($layer->runs, 'text')), $frame->textLayers)))
      ->not->toContain('OLD FOOTER MUST NOT DRAW')->toContain('Shared action banner');
  $scene->ui->hideMessage();
  $scene->ui->hideControls();
  expect($scene->getPresentationCanvas()->images)->toBe([]);
});

it('shares geometry while allowing a scene skin without moving formations', function () {
  [$battle, $plain] = graphicalBattleFixture();
  [, $skinned] = graphicalBattleFixture(skinned: true);
  $layout = $skinned->ui;
  $inherited = new BattlePresentationCatalog($plain->arenas, $plain->actors, $plain->enemies,
    ui: $layout, defaultArena: $plain->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $inherited, $this->root);
  expect($presentation->layout)->toBe($layout)
    ->and($presentation->frame()->images[0])->toBe($plain->arenas['arena.test']->background);
  $scene = new BattleArenaDefinition('Distinct skin', $presentation->arena->background, $layout->skin);
  expect($plain->ui->getForArena($scene)->partySlots)->toBe($plain->ui->partySlots)
    ->and($layout->getForArena($scene))->toBe($layout)
    ->and(new BattlePresentationCatalog([], [], [], ui: new BattleCanvasLayout(1350, 720)))->toBeInstanceOf(BattlePresentationCatalog::class);
});

it('uses live skin controls without readmitting terminal cells and keeps markers independently owned', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(skinned: true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  expect($presentation->requiredCapabilities())->toBe(['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects']);
  $scene = graphicalBattleScene($battle, $presentation);
  $scene->ui->showControls();
  $scene->ui->showMessage("First\nSecond");
  $field = $scene->ui->fieldWindow;
  $field->focusTroopBattlers([1, 0]);
  $field->setTroopTargetQueue([0 => 1]);
  $field->stepPartyBattlerForward($hero, 0);
  $ui = BattleCanvasUiAdapter::collect($scene, $presentation->layout);
  expect($ui)->toBe([]);
  $hud = BattleHudSnapshot::fromScreen($scene->ui);
  expect($hud->messageRows)->toBe(2);
  $frame = $presentation->frame($field, $ui, $hud, 'target', 0);
  $images = array_column($frame->images, null, 'id');
  expect($images)->toHaveKeys(['field-cursor-1-1', 'queued-' . spl_object_id($enemies[0]) . '-1-1'])
    ->and(array_filter($frame->images, static fn($image) => str_starts_with($image->id, 'acting-')))->toBe([])
    ->and($frame->indicators)->toBe([]);
  $second = $presentation->frame($field, $ui, $hud, 'target', 0.6);
  expect(array_column($second->images, null, 'id')['field-cursor-1-1']->destination->x)
    ->toBe($images['field-cursor-1-1']->destination->x + 4);
  $field->clearTroopFocus();
  $field->clearTargetIndicators();
  $field->stepPartyBattlerBack($hero, 0);
  $scene->ui->hideMessage();
  $cleared = $presentation->frame($field, [], BattleHudSnapshot::fromScreen($scene->ui), null, 0.6);
  expect(array_filter($cleared->images, fn($image) => preg_match('/^(field-cursor|queued-|selected-|acting-|hud-message)/', $image->id)))->toBe([]);
});

it('keeps directional cursors attached to focused and queued targets without adding text layers', function ($reducedMotion) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reducedMotion]]));
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(skinned: true, directionalCursor: true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $field = $scene->ui->fieldWindow;
  $field->focusTroopBattlers([1, 0]);
  $field->setTroopTargetQueue([0 => 1]);
  $field->stepPartyBattlerForward($hero, 0);
  $first = $presentation->frame($field, focus: 'target', now: 0);
  $second = $presentation->frame($field, focus: 'target', now: 0.6);
  $images = array_column($first->images, null, 'id');
  $later = array_column($second->images, null, 'id');
  expect(array_filter($first->images, fn($image) => preg_match('/^(selected-|field-cursor)/', $image->id)))->toBe([])
    ->and($images)->toHaveKey('queued-' . spl_object_id($enemies[0]) . '-1-1')
    ->and(array_filter($first->images, static fn($image) => str_starts_with($image->id, 'acting-')))->toBe([])
    ->and($first->textLayers)->toHaveCount(2);
  foreach ($enemies as $enemy) {
    $id = spl_object_id($enemy);
    $cursor = $images['target-cursor-' . $id . '-1-1']->destination;
    $battler = $images['combatant-' . $id]->destination;
    expect($cursor->x + $cursor->width / 2)->toBe($battler->x + $battler->width / 2)
      ->and($cursor->y + $cursor->height)->toBe($battler->y - 6)
      ->and($later['target-cursor-' . $id . '-1-1']->destination->y)->toBe($cursor->y - ($reducedMotion ? 0 : 4));
  }
  $field->focusTroopBattlers([0, 1]);
  expect($presentation->frame($field, focus: 'target', now: 0)->toArray())->toBe($first->toArray());
  $field->clearTroopFocus();
  $queued = $presentation->frame($field, focus: 'target', now: 0.6);
  $queuedImages = array_column($queued->images, null, 'id');
  expect(array_filter($queued->images, fn($image) => str_starts_with($image->id, 'target-cursor-')))->toHaveCount(1)
    ->and($queuedImages['target-cursor-' . spl_object_id($enemies[0]) . '-1-1']->destination)
    ->toEqual($images['target-cursor-' . spl_object_id($enemies[0]) . '-1-1']->destination);
  $field->clearTargetIndicators();
  $field->stepPartyBattlerBack($hero, 0);
  expect(array_filter($presentation->frame($field)->images,
    fn($image) => preg_match('/^(target-cursor-|queued-|acting-)/', $image->id)))->toBe([]);
})->with([false, true]);

it('retains graphical battlers and named targetable fallbacks when another artwork binding is absent', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $missing = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, [], ui: $catalog->ui, defaultArena: $catalog->defaultArena);
  $frame = GraphicalBattlePresentation::prepare($battle, $missing, $this->root)->frame();
  expect($frame->images)->toHaveCount(2)
    ->and(implode(' ', array_merge(...array_map(fn($layer) => array_column($layer->runs, 'text'), $frame->textLayers))))
    ->toContain($battle->troop->members->toArray()[0]->name);
  expect($battle->entryRulesEvaluated())->toBeFalse()
    ->and($battle->troop->members->toArray()[0]->stats->currentHp)->toBe(100);
});

it('moves a party target cursor beside the actor when the action banner covers its head', function () {
  [$battle, $catalog] = graphicalBattleFixture(skinned: true, directionalCursor: true);
  // The formation's back slot, whose head the banner covers.
  $ui = $catalog->ui;
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: new BattleCanvasLayout($ui->width, $ui->height, $ui->uiGrid->cellWidth, $ui->uiGrid->cellHeight, $ui->skin,
      $ui->feedbackArea, [$ui->partySlots[0]], $ui->battlerArea, $ui->enemyArea, $ui->partyArea),
    defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $scene->ui->fieldWindow->focusPartyBattler(0);
  $scene->ui->showMessage('Cure');
  $frame = $presentation->frame($scene->ui->fieldWindow, [], BattleHudSnapshot::fromScreen($scene->ui), 'target', 0);
  $cursor = array_values(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'target-cursor-')))[0];
  $hero = graphicalCombatantImage($frame, $battle->party->members[0])->destination;
  expect($cursor->destination->x + $cursor->destination->width)->toBe($hero->x - 6)
    ->and($cursor->destination->y)->toBeGreaterThanOrEqual(80.0);
});

it('preflights dimensions paths and crops without a PNG decoder', function () {
  expect(PngAssetPreflight::inspect($this->root, 'test-sprite.png'))->toBe(['width' => 32, 'height' => 48]);
  expect(fn() => PngAssetPreflight::inspect($this->root, '../outside.png'))->toThrow(InvalidArgumentException::class);
  expect(fn() => PngAssetPreflight::inspect($this->root, 'absent.png'))->toThrow(RuntimeException::class);
  expect(fn() => PngAssetPreflight::inspect($this->root, 'test-sprite.png', new SpriteSourceRect(31, 47, 2, 2)))
    ->toThrow(RuntimeException::class, 'bounds');
});

it('preserves gameplay and random draws while generating and replaying graphical frames', function () {
  $outcomes = [];
  foreach ([false, true] as $graphical) {
    [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
    $presentation = $graphical ? GraphicalBattlePresentation::prepare($battle, $catalog, $this->root) : null;
    $random = new class implements CombatRandomSource {
      public array $draws = [];
      private SeededCombatRandomSource $source;
      public function __construct() { $this->source = new SeededCombatRandomSource(42); }
      public function nextInt(int $minimum, int $maximum): int {
        $value = $this->source->nextInt($minimum, $maximum);
        $this->draws[] = [$minimum, $maximum, $value];
        return $value;
      }
    };
    $action = new AttackAction('Attack', new CombatResolver(), $random);
    $hits = [];
    foreach ([$enemies[1], $enemies[0], $enemies[1], $enemies[0]] as $target) {
      $presentation?->frame();
      $action->execute($hero, [$target]);
      $hits[] = $action->lastResult->actualHpLost();
      $presentation?->frame();
      $presentation?->frame();
    }
    $outcomes[] = [$hits, $random->draws, $hero->stats->currentHp, $hero->stats->currentMp,
      array_map(fn($enemy) => $enemy->stats->currentHp, $enemies)];
  }
  expect($outcomes[0])->toBe($outcomes[1]);
});

it('removes implicit reserve fallback from rendering and only changes roster at an opted-in resolution', function (bool $replace) {
  [$battle, $catalog] = graphicalBattleFixture();
  if ($replace) {
    $battle = new BattleConfig($battle->party, $battle->troop, settings: ['reservePolicy' => 'replace_after_wipeout']);
  }
  foreach (['Second', 'Third', 'Reserve'] as $name) { $battle->party->addMember(new Character($name, 1, new Stats(currentHp: 100, totalHp: 100))); }
  $actors = $catalog->actors;
  foreach (['Second', 'Third', 'Reserve'] as $name) { $actors[$name] = $actors['Hero']; }
  $presentation = GraphicalBattlePresentation::prepare($battle, new BattlePresentationCatalog($catalog->arenas, $actors, $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena), $this->root);
  expect($presentation->frame()->images)->toHaveCount(6);
  $members = $battle->party->members->toArray();
  foreach (array_slice($members, 0, 3) as $member) { $member->stats->currentHp = 0; }
  $frame = $presentation->frame();
  expect($frame->images)->toHaveCount(6)
    ->and(array_map(static fn($member): ?string => graphicalCombatantImage($frame, $member)?->id, array_slice($members, 0, 3)))
      ->toBe(array_map(static fn($member): string => 'combatant-' . spl_object_id($member), array_slice($members, 0, 3)))
    ->and($battle->partyRoster->promoteReservesAfterWipeout())->toBe($replace);
  $frame = $presentation->frame();
  expect($frame->images)->toHaveCount($replace ? 4 : 6);
  if ($replace) { expect(graphicalCombatantImage($frame, $members[3]))->not->toBeNull(); }
})->with(['default defeat' => false, 'explicit replacement' => true]);

it('replaces a real battle canvas with the normal scene frame through the shared runtime', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $scene = graphicalBattleScene($battle, GraphicalBattlePresentation::prepare($battle, $catalog, $this->root));
  $transport = new FakeRendererTransport();
  $transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"ready","capabilities":["graphical_canvas"]}')];
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: [RendererSessionConfig::GRAPHICAL_CANVAS]), $transport);
  try {
    $runtime->start('Canvas battle', 135, 36);
    $runtime->present($scene);
    $frames = RetainedFrameState::replay($transport->sent);
    expect(end($frames)['canvas']['images'])->toHaveCount(4)
      ->and(end($frames)['textLayers'])->toBe([]);
    expect($runtime->present($scene))->toBeFalse();
    Console::write('FIELD', 1, 1);
    $runtime->present(null);
    $frames = RetainedFrameState::replay($transport->sent);
    expect(end($frames))->not->toHaveKey('canvas');
    expect(implode('', array_column(end($frames)['textLayers'][0]['runs'], 'text')))->toContain('FIELD');
    expect(array_filter(end($transport->sent)->payload['operations'],
      fn($operation) => $operation['op'] === 'remove' && $operation['kind'] === 'canvas'))->not->toBeEmpty();
  } finally { $runtime->shutdown(); }
});

it('loads current optional metadata without persisting it in battle state', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-battle-catalog-' . bin2hex(random_bytes(5));
  $file = $root . '/' . BattlePresentationCatalog::FILE;
  mkdir(dirname($file), 0777, true);
  try {
    expect(BattlePresentationCatalog::load($root))->toBeNull();
    copy(__DIR__ . '/../Fixtures/BattlePresentation/catalog.php', $file);
    $first = BattlePresentationCatalog::load($root);
    $second = BattlePresentationCatalog::load($root);
    expect($first)->toBeInstanceOf(BattlePresentationCatalog::class)->not->toBe($second)
      ->and($first->actors['Hero']->pivotX)->toBe(71.5);
    [$battle] = graphicalBattleFixture();
    expect($battle->__serialize())->not->toHaveKey('graphicalPresentation')->not->toHaveKey('canvas');
    $frame = GraphicalBattlePresentation::prepare($battle, $first, $root)->frame();
    expect($frame->images)->toBeEmpty()
      ->and($frame->textLayers)->not->toBeEmpty()
      ->and($battle->entryRulesEvaluated())->toBeFalse()
      ->and(file_get_contents($this->logRoot . '/warning.log'))->toContain('readable PNG');
  } finally { unlink($file); rmdir(dirname($file)); rmdir($root . '/Data'); rmdir($root); }
});

it('rejects malformed typed artwork and independent placement geometry', function (Closure $invalid) {
  expect($invalid)->toThrow(InvalidArgumentException::class);
})->with([
  'nonfinite pivot' => fn() => new BattlerArtwork('test.png', 32, 48, NAN, 48),
  'pivot outside crop' => fn() => new BattlerArtwork('test.png', 32, 48, 33, 48),
  'mismatched crop' => fn() => new BattlerArtwork('test.png', 32, 48, 16, 48, new SpriteSourceRect(0, 0, 31, 48)),
  'nonfinite slot' => fn() => new BattlerSlot(INF, 0, 32, 48),
  'empty slot' => fn() => new BattlerSlot(0, 0, 0, 48),
  'untyped catalog' => fn() => new BattlePresentationCatalog(['encounter' => []], [], []),
]);

it('keeps battle configuration playable when graphical capabilities are unavailable', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-battle-startup-' . bin2hex(random_bytes(5));
  $file = $root . '/' . BattlePresentationCatalog::FILE;
  mkdir(dirname($file), 0777, true);
  copy(__DIR__ . '/../Fixtures/BattlePresentation/catalog.php', $file);
  foreach (['hero', 'twin'] as $name) { copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/' . $name . '.png'); }
  copy($this->root . '/graphical-canvas/synthetic-320x180.png', $root . '/arena.png');
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $root), new FakeRendererTransport());
  $scene = graphicalBattleConfigurationScene($runtime);
  try {
    [$battle] = graphicalBattleFixture();
    $scene->configure($battle);
    expect($battle->entryRulesEvaluated())->toBeTrue()
      ->and($scene->config)->toBe($battle)->and($scene->graphicalPresentation)->toBeNull()
      ->and($scene->battleUiLayout)->toBeNull()
      ->and(file_get_contents($this->logRoot . '/error.log'))->toContain('negotiated graphical_canvas');
  } finally {
    $runtime->shutdown();
    foreach (['hero.png', 'twin.png', 'arena.png', BattlePresentationCatalog::FILE] as $asset) { unlink($root . '/' . $asset); }
    rmdir(dirname($file)); rmdir($root . '/Data'); rmdir($root);
  }
});

it('configures shared UI for consecutive encounters while terminal ignores optional assets', function (bool $native, bool $compositing, bool $results) {
  $root = \getTestTemporaryDirectory() . '/ichiloto-shared-ui-' . bin2hex(random_bytes(5));
  $file = $root . '/' . BattlePresentationCatalog::FILE;
  mkdir(dirname($file), 0777, true);
  copy(__DIR__ . '/../Fixtures/BattlePresentation/shared-ui.php', $file);
  if ($results) {
    $code = <<<'PHP'
<?php
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattleResultsSkin;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
$catalog = require __FIXTURE__;
$portraits = [];
foreach (['Hero', 'Second', 'Third', 'Fourth'] as $id) {
  $portraits[$id] = ['bust' => new CanvasNineSlice($id . '.png', new SpriteSourceRect(0, 0, 2048, 2048))];
}
return new BattlePresentationCatalog([], [], [], ui: $catalog->ui, results: new BattleResultsSkin(
  array_fill_keys(['panel', 'quiet', 'track', 'selector', 'portrait', 'exp', 'divider', 'button'], $catalog->ui->skin->textures['panel']),
  array_fill_keys(['text', 'muted', 'accent', 'positive', 'negative', 'ink'], $catalog->ui->skin->colors['text']), $portraits));
PHP;
    file_put_contents($file, str_replace('__FIXTURE__',
      var_export(__DIR__ . '/../Fixtures/BattlePresentation/shared-ui.php', true), $code));
    if ($native) {
      // The catalog exceeds 64 MiB, but each event displays only one bust. Header checks only.
      foreach (['Hero', 'Second', 'Third', 'Fourth'] as $id) {
        file_put_contents($root . '/' . $id . '.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 2048, 2048));
      }
    }
  }
  if ($native) { copy($this->root . '/test-sprite.png', $root . '/skin.png'); }
  $runtime = null;
  try {
    if ($native) {
      $transport = new FakeRendererTransport();
      $capabilities = ['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects'];
      if ($compositing) { $capabilities[] = 'canvas_compositing'; }
      $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready', 'capabilities' => $capabilities]))];
      $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $root,
        requiredCapabilities: $capabilities), $transport);
      $runtime->start('Shared UI', 135, 36);
    }
    $scene = graphicalBattleConfigurationScene($runtime);
    foreach (['Twins', 'Another encounter'] as $name) {
      [$fixture] = graphicalBattleFixture();
      $battle = new BattleConfig($fixture->party, new Troop($name, $fixture->troop->members->toArray()));
      $scene->configure($battle);
      expect($scene->config)->toBe($battle)
        ->and($battle->entryRulesEvaluated())->toBeTrue()
        ->and($scene->graphicalPresentation)->toBeNull()
        ->and($scene->battleUiLayout !== null)->toBe($native)
        ->and($scene->resultsSkin !== null)->toBe($native && $results);
      $entryState = $scene->state;
      if ($native) {
        // This configuration fixture does not enter states; prepare the screen without starting combat.
        new ReflectionProperty(AbstractScene::class, 'camera')->setValue($scene, new Camera($scene, 135, 36));
        $scene->ui = new BattleScreen($scene);
        $scene->ui->render();
      }
      $canvas = $scene->getPresentationCanvas();
      expect($scene->state)->toBe($entryState);
      if ($native) {
        expect($canvas)->toBeInstanceOf(PresentationCanvas::class)
          ->and(array_column($canvas->images, 'asset'))->toContain('skin.png')
          ->and([$canvas->width, $canvas->height])->toBe([1350, 720]);
      } else { expect($canvas)->toBeNull(); }
    }
  } finally {
    $runtime?->shutdown();
    if ($native) { unlink($root . '/skin.png'); }
    if ($native && $results) {
      foreach (['Hero', 'Second', 'Third', 'Fourth'] as $id) { unlink($root . '/' . $id . '.png'); }
    }
    unlink($file); rmdir(dirname($file)); rmdir($root . '/Data'); rmdir($root);
  }
})->with([[true, true], [true, false], [false, false]])->with([true, false]);

it('logs unusable shared UI assets or capabilities and still starts combat', function (?string $missing) {
  $root = \getTestTemporaryDirectory() . '/ichiloto-shared-ui-invalid-' . bin2hex(random_bytes(5));
  $file = $root . '/' . BattlePresentationCatalog::FILE;
  mkdir(dirname($file), 0777, true);
  copy(__DIR__ . '/../Fixtures/BattlePresentation/shared-ui.php', $file);
  if ($missing !== null) { copy($this->root . '/test-sprite.png', $root . '/skin.png'); }
  $capabilities = array_values(array_diff(['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_compositing', 'canvas_glyph_effects'], [$missing]));
  if ($missing === 'graphical_canvas') { $capabilities = ['sprite_source_rect']; }
  $transport = new FakeRendererTransport();
  $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready', 'capabilities' => $capabilities]))];
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $root,
    requiredCapabilities: $capabilities), $transport);
  try {
    $runtime->start('Invalid shared UI', 135, 36);
    $scene = graphicalBattleConfigurationScene($runtime);
    [$battle] = graphicalBattleFixture();
    $scene->configure($battle);
    expect($scene->config)->toBe($battle)
      ->and($scene->graphicalPresentation)->toBeNull()->and($battle->entryRulesEvaluated())->toBeTrue();
    if ($missing === null) {
      expect($scene->battleUiLayout)->not->toBeNull()
        ->and(file_get_contents($this->logRoot . '/warning.log'))->toContain('skin.png')
        ->and(is_file($this->logRoot . '/error.log'))->toBeFalse();
    } else {
      expect($scene->battleUiLayout)->toBeNull()
        ->and(file_get_contents($this->logRoot . '/error.log'))->toContain('Graphical battle presentation degraded', 'negotiated ' . $missing);
    }
  } finally {
    $runtime->shutdown();
    if ($missing !== null) { unlink($root . '/skin.png'); }
    unlink($file); rmdir(dirname($file)); rmdir($root . '/Data'); rmdir($root);
  }
})->with([null, 'graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects']);

it('requires crop capability and removes party KO captions without changing health or fallback art', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $art = new BattlerArtwork('graphical-canvas/synthetic-143x181.png', 143, 181, 71.5, 181, new SpriteSourceRect(0, 0, 143, 181));
  $catalog = new BattlePresentationCatalog($catalog->arenas, ['Hero' => $art], $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  expect($presentation->requiredCapabilities())->toBe(['graphical_canvas', 'sprite_source_rect', 'canvas_clip_opacity']);
  $scene = graphicalBattleScene($battle, $presentation);
  $hero->stats->currentHp = 0;
  $scene->ui->fieldWindow->focusPartyBattlers([0]);
  $frame = $presentation->frame($scene->ui->fieldWindow);
  expect(graphicalCombatantImage($frame, $hero)->opacity)->toBe(0.4)
    ->and(array_any($frame->textLayers, fn($layer) => array_any($layer->runs, fn($run) => $run->text === 'KO')))->toBeFalse()
    ->and($frame->indicators)->toHaveCount(1)
    ->and($hero->stats->currentHp)->toBe(0);
});

it('shows an enemy\'s own concede pose when it yields, and dims its resting art when it has none', function () {
  [$battle, $catalog, , $enemies] = graphicalBattleFixture();
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('graphical-canvas/synthetic-320x180.png', pivotY: .9);
  $withPose = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies, ui: $catalog->ui,
    defaultArena: $catalog->defaultArena, enemyPoses: ['Twin' => new \Ichiloto\Engine\Battle\Presentation\BattlePoseSet(['concede' => $pose])]);
  [$yielding, $other] = $enemies;
  expect($yielding->concede())->toBeTrue();
  $posed = graphicalCombatantImage(GraphicalBattlePresentation::prepare($battle, $withPose, $this->root)->frame(), $yielding);
  $dimmed = graphicalCombatantImage(GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame(), $yielding);
  expect($posed->asset)->toBe($pose->asset)->and($posed->opacity)->toBe(1.0)
    ->and($dimmed->asset)->toBe($catalog->enemies['Twin']->asset)
    ->and($dimmed->opacity)->toBe(\Ichiloto\Engine\Battle\Presentation\EnemyDefeatStyle::createFromConfig()->concededOpacity)
    ->and($dimmed->opacity)->toBeLessThan(1.0)
    // The member still fighting keeps its own art at full strength either way.
    ->and(graphicalCombatantImage(GraphicalBattlePresentation::prepare($battle, $withPose, $this->root)->frame(), $other)->opacity)->toBe(1.0);
});

it('shows registered knockout artwork without KO captions and restores idle artwork after revival', function (bool $reducedMotion, bool $skinned) {
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reducedMotion]]));
  [$battle, $catalog, $hero] = graphicalBattleFixture($skinned);
  $pose = new \Ichiloto\Engine\Battle\Presentation\BattlerPose('graphical-canvas/synthetic-320x180.png', pivotY: .9);
  $poses = new \Ichiloto\Engine\Battle\Presentation\BattlePoseSet(['knockout' => $pose], displayWidth: 200);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $hero->stats->currentHp = 0;
  $knockout = $presentation->frame($scene->ui->fieldWindow);
  $image = graphicalCombatantImage($knockout, $hero);
  $expected = $presentation->getSlot($hero)->placeAtScale($pose->getArtwork($this->root, 0, $reducedMotion),
    200 / $catalog->actors['Hero']->width);
  expect($image->asset)->toBe($pose->asset)
    ->and($image->opacity)->toBe(1.0)
    ->and($image->destination->toArray())->toBe($expected->toArray())
    ->and(array_any($knockout->textLayers, fn($layer) => array_any($layer->runs, fn($run) => $run->text === 'KO')))->toBeFalse()
    ->and($hero->stats->currentHp)->toBe(0);

  $hero->stats->currentHp = 50;
  $revived = $presentation->frame($scene->ui->fieldWindow);
  expect(graphicalCombatantImage($revived, $hero)->id)->toBe($image->id)
    ->and(graphicalCombatantImage($revived, $hero)->asset)->toBe($catalog->actors['Hero']->asset)
    ->and(graphicalCombatantImage($revived, $hero)->opacity)->toBe(1.0)
    ->and(array_any($revived->textLayers, fn($layer) => array_any($layer->runs, fn($run) => $run->text === 'KO')))->toBeFalse()
    ->and($hero->stats->currentHp)->toBe(50);
})->with([false, true])->with([false, true]);

it('removes KO popups for all graphical recipients and themes while retaining terminal feedback and damage',
  function (bool $skinned, bool $reducedMotion, bool $partyRecipient) {
    ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
      new PlaySettings(['accessibility' => ['reducedMotion' => $reducedMotion]]));
    [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture($skinned);
    $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
    $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
    $recipient = $partyRecipient ? $hero : $enemies[0];
    $recipient->stats->currentHp = 0;
    $field->showStatChangePopup($recipient, [
      ['text' => '100', 'color' => Color::LIGHT_RED, 'role' => \Ichiloto\Engine\Battle\Presentation\BattleFeedbackRole::DAMAGE],
      ['text' => 'Fallen', 'color' => Color::YELLOW, 'role' => \Ichiloto\Engine\Battle\Presentation\BattleFeedbackRole::KO],
    ], durationSeconds: 2.0);
    $original = $field->getFeedback();
    $frame = $presentation->frame($field);
    $texts = array_merge(...array_map(static fn($layer) => array_column($layer->runs, 'text'), $frame->textLayers));
    expect($texts)->toContain('100')->not->toContain('Fallen', 'KO')
      ->and($field->getFeedback())->toBe($original)
      ->and(array_column($original[0]['lines'], 'text'))->toBe(['100', 'Fallen'])
      ->and($recipient->stats->currentHp)->toBe(0);
    $field->clearStatChangePopups();
    $cleared = $presentation->frame($field);
    expect(array_any($cleared->textLayers, static fn($layer) => array_any($layer->runs,
      static fn($run) => in_array($run->text, ['Fallen', 'KO'], true))))->toBeFalse();
  })->with([false, true])->with([false, true])->with([false, true]);

it('diagnoses an unregistered knockout pose once while preserving the readable base fallback', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $hero->stats->currentHp = 0;
  foreach (range(1, 3) as $_) {
    $frame = $presentation->frame($scene->ui->fieldWindow);
    expect(graphicalCombatantImage($frame, $hero)->asset)->toBe($catalog->actors['Hero']->asset)
      ->and(graphicalCombatantImage($frame, $hero)->opacity)->toBe(0.4)
      ->and($hero->stats->currentHp)->toBe(0);
  }
  expect(substr_count(file_get_contents($this->logRoot . '/warning.log'), 'No battle pose registered for Hero: knockout'))->toBe(1);
});

it('places selected ally damage and healing feedback together clear of a visible action banner', function ($value, $color) {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $scene->ui->showMessage('An action is resolving');
  $scene->ui->showControls();
  $scene->ui->fieldWindow->focusPartyBattlers([0]);
  $scene->ui->fieldWindow->showStatChangePopup($hero, [['text' => $value, 'color' => $color], ['text' => 'RESULT']]);
  $ui = BattleCanvasUiAdapter::collect($scene, $presentation->layout);
  $frame = $presentation->frame($scene->ui->fieldWindow, $ui);
  $feedback = $frame->textLayers[0];
  expect(array_map(fn($run) => $run->text, $feedback->runs))->toBe(['Hero', $value, 'RESULT'])
    ->and($feedback->y)->toBeGreaterThanOrEqual(80)
    ->and($feedback->bounds->y + $feedback->bounds->height)->toBeLessThanOrEqual(600);
  foreach ($ui as $layer) {
    foreach ($layer->runs as $run) {
      $x = $layer->x + $run->column * $layer->grid->cellWidth;
      $y = $layer->y + $run->row * $layer->grid->cellHeight;
      $right = $x + mb_strlen($run->text, 'UTF-8') * $layer->grid->cellWidth;
      $bottom = $y + $layer->grid->cellHeight;
      expect($feedback->bounds->x >= $right || $feedback->bounds->x + $feedback->bounds->width <= $x
        || $feedback->bounds->y >= $bottom || $feedback->bounds->y + $feedback->bounds->height <= $y)->toBeTrue();
    }
  }
  $scene->ui->fieldWindow->clearStatChangePopups();
  expect(array_map(fn($run) => $run->text, $presentation->frame($scene->ui->fieldWindow, $ui)->textLayers[0]->runs))->toBe(['Hero']);
})->with([
  'damage' => ['50', Color::LIGHT_RED],
  'healing' => ['+50', Color::LIGHT_GREEN],
]);

it('reconciles authored battler metadata with the artwork on disk', function () {
  // Fits: the authored instance passes through untouched.
  $fits = new BattlerArtwork('a.png', 100, 120, 50, 120, new SpriteSourceRect(10, 10, 100, 120));
  expect($fits->clampedTo(200, 200))->toBe($fits);

  // The image shrank under the crop: crop and pivot clamp to what exists
  // now, because artwork changes throughout development and the image on
  // disk is this moment's truth.
  $clamped = $fits->clampedTo(60, 70);
  expect($clamped->sourceRect->toArray())->toBe(['x' => 10, 'y' => 10, 'width' => 50, 'height' => 60])
    ->and([$clamped->width, $clamped->height])->toBe([50, 60])
    ->and([$clamped->pivotX, $clamped->pivotY])->toBe([50.0, 60.0]);

  // The crop no longer exists at all: fall back to the whole image, so
  // the developer always sees their art.
  $fallback = $fits->clampedTo(10, 10);
  expect($fallback->sourceRect->toArray())->toBe(['x' => 0, 'y' => 0, 'width' => 10, 'height' => 10])
    ->and([$fallback->pivotX, $fallback->pivotY])->toBe([10.0, 10.0]);

  // Whole-image artwork (no authored crop) reconciles the same way.
  $whole = new BattlerArtwork('a.png', 100, 120, 50, 100);
  $shrunk = $whole->clampedTo(80, 90);
  expect($shrunk->sourceRect)->toBeNull()->and([$shrunk->width, $shrunk->height])->toBe([80, 90])
    ->and([$shrunk->pivotX, $shrunk->pivotY])->toBe([40.0, 75.0]);
});

it('prepares a best-effort graphical battle when artwork changed under its authored crop', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  // The catalog still describes a 200x260 crop, but the PNG on disk is
  // 143x181: the battle must prepare and render with the clamped crop.
  $stale = new BattlerArtwork('graphical-canvas/synthetic-143x181.png', 200, 260, 100.0, 260.0,
    new SpriteSourceRect(0, 0, 200, 260));
  $catalog = new BattlePresentationCatalog($catalog->arenas, ['Hero' => $stale], $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $hero = graphicalCombatantImage($presentation->frame(), $battle->party->members[0]);
  expect(str_starts_with($hero->id, 'combatant-'))->toBeTrue()
    ->and($hero->sourceRect->toArray())->toBe(['x' => 0, 'y' => 0, 'width' => 143, 'height' => 181]);
});

it('renders the whole image when the authored crop no longer exists in it', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $gone = new BattlerArtwork('graphical-canvas/synthetic-143x181.png', 50, 50, 25, 50,
    new SpriteSourceRect(150, 0, 50, 50));
  $catalog = new BattlePresentationCatalog($catalog->arenas, ['Hero' => $gone], $catalog->enemies, ui: $catalog->ui, defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $hero = graphicalCombatantImage($presentation->frame(), $battle->party->members[0]);
  expect($hero->sourceRect->toArray())->toBe(['x' => 0, 'y' => 0, 'width' => 143, 'height' => 181]);
});

it('accepts replacement images at the same asset path without changing character identity or catalog', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-replaceable-battler-' . bin2hex(random_bytes(5));
  mkdir($root);
  copy($this->root . '/graphical-canvas/synthetic-320x180.png', $root . '/arena.png');
  copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/twin.png');
  [$battle, , $hero] = graphicalBattleFixture();
  $catalog = require __DIR__ . '/../Fixtures/BattlePresentation/catalog.php';
  $authored = $catalog->actors['Hero'];
  $health = $hero->stats->currentHp;
  try {
    foreach (['graphical-canvas/synthetic-143x181.png', 'test-sprite.png',
      'graphical-canvas/synthetic-320x180.png'] as $replacement) {
      copy($this->root . '/' . $replacement, $root . '/hero.png');
      $frame = GraphicalBattlePresentation::prepare($battle, $catalog, $root)->frame();
      CanvasImagePreflight::inspect($frame->images, $root);
      $image = graphicalCombatantImage($frame, $hero);
      $image->destination->assertWithin($frame->width, $frame->height);
      expect($image->asset)->toBe('hero.png')
        ->and($image->id)->toBe('combatant-' . spl_object_id($hero))
        ->and($catalog->actors['Hero'])->toBe($authored)
        ->and($hero->actorId)->toBe('Hero')
        ->and($hero->stats->currentHp)->toBe($health)
        ->and($battle->entryRulesEvaluated())->toBeFalse();
    }
  } finally {
    foreach (['hero.png', 'twin.png', 'arena.png'] as $asset) { unlink($root . '/' . $asset); }
    rmdir($root);
  }
});

it('retains a prepared reference scale through live resolution replacements without changing gameplay or identity', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-live-reference-scale-' . bin2hex(random_bytes(5));
  mkdir($root);
  copy($this->root . '/graphical-canvas/synthetic-320x180.png', $root . '/arena.png');
  copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/twin.png');
  copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/hero.png');
  [$battle, , $hero] = graphicalBattleFixture();
  $legacy = require __DIR__ . '/../Fixtures/BattlePresentation/catalog.php';
  $registration = new BattleScale('Hero', 100, ['Hero' => new BattlerScale(1, .75)],
    ['Twin' => new BattlerScale(.5, .5, horizontal: true)]);
  $catalog = new BattlePresentationCatalog($legacy->arenas, $legacy->actors, $legacy->enemies,
    ui: $legacy->ui, defaultArena: $legacy->defaultArena, scale: $registration);
  $before = serialize($battle);
  try {
    $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
    foreach (['graphical-canvas/synthetic-143x181.png', 'test-sprite.png',
      'graphical-canvas/synthetic-320x180.png'] as $replacement) {
      copy($this->root . '/' . $replacement, $root . '/hero.png');
      $frame = $presentation->frame();
      CanvasImagePreflight::inspect($frame->images, $root);
      $image = graphicalCombatantImage($frame, $hero);
      $size = PngAssetPreflight::getAvailableSize($root, 'hero.png');
      expect($image->destination->height * .75)->toEqualWithDelta(100, .000001)
        ->and($image->destination->width / $size['width'])
        ->toEqualWithDelta($image->destination->height / $size['height'], .000001)
        ->and($image->id)->toBe('combatant-' . spl_object_id($hero))
        ->and($catalog->scale)->toBe($registration)
        ->and(serialize($battle))->toBe($before);
    }
  } finally {
    foreach (['hero.png', 'twin.png', 'arena.png'] as $asset) { unlink($root . '/' . $asset); }
    rmdir($root);
  }
});

it('derives whole battler dimensions and preserves normalized pivots across replacements', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-whole-battler-' . bin2hex(random_bytes(5));
  mkdir($root);
  try {
    copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/hero.png');
    $art = BattlerArtwork::getFromPng($root, 'hero.png', 0.25, 0.9);
    expect([$art->width, $art->height])->toBe([143, 181])
      ->and($art->sourceRect)->toBeNull()
      ->and($art->pivotX)->toBe(35.75)
      ->and($art->pivotY)->toBe(162.9);
    foreach ([[80, 240], [300, 100], [20, 30]] as [$width, $height]) {
      $current = $art->clampedTo($width, $height);
      expect([$current->width, $current->height])->toBe([$width, $height])
        ->and($current->sourceRect)->toBeNull()
        ->and($current->pivotX)->toBe($width * 0.25)
        ->and($current->pivotY)->toEqualWithDelta($height * 0.9, 0.000001);
    }
    foreach ([-0.1, 1.1, INF, NAN] as $pivot) {
      expect(fn() => BattlerArtwork::getFromPng($root, 'hero.png', $pivot))->toThrow(InvalidArgumentException::class);
    }
  } finally {
    unlink($root . '/hero.png');
    rmdir($root);
  }
});

it('keeps a prepared battle usable as individual background battler and target assets disappear', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-live-battle-assets-' . bin2hex(random_bytes(5));
  mkdir($root . '/graphical-canvas', 0777, true);
  $assets = ['test-sprite.png', 'graphical-canvas/synthetic-320x180.png', 'graphical-canvas/synthetic-143x181.png'];
  foreach ($assets as $asset) { copy($this->root . '/' . $asset, $root . '/' . $asset); }
  try {
    [$battle, $catalog, $hero] = graphicalBattleFixture(true);
    $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
    $scene = graphicalBattleScene($battle, $presentation);
    $scene->ui->fieldWindow->focusPartyBattlers([0]);
    unlink($root . '/test-sprite.png');
    $frame = $presentation->frame($scene->ui->fieldWindow, focus: 'target');
    expect($frame->images)->toHaveCount(4)
      ->and($frame->indicators)->toHaveCount(1)
      ->and($frame->indicators[0]->kind)->toBe(Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasIndicatorKind::OUTLINE);
    unlink($root . '/graphical-canvas/synthetic-320x180.png');
    expect($presentation->frame($scene->ui->fieldWindow)->images)->toHaveCount(3);
    unlink($root . '/graphical-canvas/synthetic-143x181.png');
    $frame = $presentation->frame($scene->ui->fieldWindow);
    expect($frame->images)->toBeEmpty()->and($frame->textLayers)->not->toBeEmpty()
      ->and($hero->stats->currentHp)->toBe(100)->and($battle->entryRulesEvaluated())->toBeFalse();
    copy($this->root . '/graphical-canvas/synthetic-143x181.png', $root . '/graphical-canvas/synthetic-143x181.png');
    expect($presentation->frame()->images)->toHaveCount(3);
  } finally {
    foreach ($assets as $asset) { if (is_file($root . '/' . $asset)) { unlink($root . '/' . $asset); } }
    rmdir($root . '/graphical-canvas');
    rmdir($root);
  }
});

/** Every glyph a canvas draws, joined, for asserting what reads on screen. */
function graphicalBattleCanvasText(PresentationCanvas $canvas): string
{
  return implode("\n", array_map(fn($layer) => implode('', array_column(array_filter($layer->runs,
    fn($run) => $run->foreground !== null), 'text')), $canvas->textLayers));
}

it('draws escape and defeat results as the themed graphical battle panel, never their Terminal window', function (string $title, array $lines, bool $keys) {
  [$battle, $catalog, $hero] = graphicalBattleFixture(skinned: true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $theme = createTestDirectory('ichiloto-battle-outcome-');
  if ($keys) {
    mkdir($theme . '/Data/Presentation', 0700, true);
    file_put_contents($theme . '/Data/Presentation/menus.php', '<?php return ' . var_export(['schema' => 'ichiloto.menu/1'], true) . ';');
  }
  new ReflectionProperty(GraphicalBattlePresentation::class, 'controls')->setValue($presentation,
    \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog::load($theme));
  new ReflectionProperty(GraphicalBattlePresentation::class, 'controlsRead')->setValue($presentation, true);
  $scene->ui->hideControls();
  $scene->result = new BattleResult($title, $lines);
  $scene->resultWindow = new \Ichiloto\Engine\Battle\UI\BattleResultWindow($scene->ui);
  $scene->resultWindow->display($scene->result);
  // The Terminal keeps its result window, help line and all.
  expect(implode('', Console::snapshot()->rows))->toContain($title)->toContain('Continue');
  $frame = $scene->getPresentationCanvas();
  $text = graphicalBattleCanvasText($frame);
  $outcome = array_values(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'hud-outcome')));
  $hero = array_find($frame->images, fn($image) => $image->id === 'combatant-' . spl_object_id($hero))->destination;
  $top = min(array_map(fn($image) => $image->destination->y, $outcome));
  $bottom = max(array_map(fn($image) => $image->destination->y + $image->destination->height, $outcome));
  $left = min(array_map(fn($image) => $image->destination->x, $outcome));
  $right = max(array_map(fn($image) => $image->destination->x + $image->destination->width, $outcome));
  expect($outcome)->not->toBeEmpty()
    ->and(array_filter($frame->textLayers, fn($layer) => str_starts_with($layer->id, 'battle-ui-')))->toBe([])
    ->and($text)->toContain($title, ...$lines)->not->toContain('Continue')->not->toContain('═')->not->toContain('║')
    ->and($keys ? $text : '')->not->toContain('[Space]')
    // The party stays in view.
    ->and($bottom <= $hero->y || $top >= $hero->y + $hero->height || $right <= $hero->x || $left >= $hero->x + $hero->width)->toBeTrue()
    ->and(count($frame->textLayers))->toBeLessThanOrEqual(\Ichiloto\Engine\Rendering\Presentation\StyledPresentationFrame::MAX_TEXT_LAYERS)
    ->and($scene->presentationFallbacks->getReportedMessages())->toBe($keys ? []
      : ['Battle result controls read as text: the project has no menu theme to draw keycaps.']);
  expect(file_exists($this->logRoot . '/warning.log') && str_contains(file_get_contents($this->logRoot . '/warning.log'), 'Battle result controls'))
    ->toBe(!$keys);
})->with([
  'escape' => ['Escaped', ['The party slipped away!'], true],
  'defeat' => ['Defeat', ['The party has been wiped out.'], true],
  'escape without a menu theme' => ['Escaped', ['The party slipped away!'], false],
]);

it('leaves themed battle modals to the frame composer and reports a modal it must draw in Terminal cells', function (bool $themed) {
  [$battle, $catalog] = graphicalBattleFixture(skinned: true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $root = createTestDirectory('ichiloto-battle-modal-');
  if ($themed) {
    mkdir($root . '/Data/Presentation', 0700, true);
    file_put_contents($root . '/Data/Presentation/dialogue.php', '<?php return ' . var_export([
      'schema' => 'ichiloto.dialogue/1', 'theme' => ['schema' => 'ichiloto.menu/1']], true) . ';');
  }
  $scene->getGame()->useRendererRuntime(new RendererRuntime(
    new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $root), new FakeRendererTransport()));
  $modal = new stdClass();
  \Ichiloto\Engine\Rendering\Presentation\PresentationLayerPolicy::ui($modal, fn() => Console::write('MODAL OVER BATTLE', 40, 15));
  $ui = BattleCanvasUiAdapter::collect($scene, $presentation->layout);
  $text = implode('', array_map(fn($layer) => implode('', array_column($layer->runs, 'text')), $ui));
  if ($themed) {
    expect($text)->not->toContain('MODAL OVER BATTLE')->and($scene->presentationFallbacks->getReportedMessages())->toBe([]);
  } else {
    expect($text)->toContain('MODAL OVER BATTLE')
      ->and($scene->presentationFallbacks->getReportedMessages())->toHaveCount(1)
      ->and(file_get_contents($this->logRoot . '/warning.log'))->toContain('Battle dialogue and modals have no graphical theme');
  }
})->with(['themed' => true, 'without a dialogue theme' => false]);


it('stacks the live action announcement above a full-screen summon and its opaque opening cover', function (bool $skinned, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture($skinned);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $summon = new \Ichiloto\Engine\Cutscenes\Summons\SummonCompiledCutscene('visitor', '', fps: 10,
    defaults: ['lengthFrames' => 100, 'restFrame' => 0, 'stage' => [
      'canvas' => ['width' => 400, 'height' => 300], 'startFrame' => 0, 'restoreFrame' => 99,
      'camera' => [['id' => 'camera', 'frame' => 0, 'focus' => ['x' => 200, 'y' => 150], 'zoom' => 1]],
      'covers' => [['id' => 'opening', 'frame' => 0, 'color' => 'black', 'opacity' => 1, 'easing' => 'hold'],
        ['id' => 'end', 'frame' => 99, 'color' => 'black', 'opacity' => 0]],
    ]]);
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, 4, .1, .1, .1, .1, .1), target: $summon);
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $hero, $enemies,
    BattlePoseRole::SUMMON, static function (): void { throw new RuntimeException('Rendering must not resolve combat.'); }, static fn() => null);
  $playback->begin();
  $playback->update(($plan->phases['target']['start'] + 1) / 120);
  $field->setCommandPlayback($playback);
  $ui = $skinned ? [] : [new \Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasTextLayer('callout', 1000, 20, 20,
    new \Ichiloto\Engine\Rendering\Transport\RendererGridConfig(20, 1, 10, 20),
    [new \Ichiloto\Engine\Rendering\Presentation\PresentationTextRun(0, 0, 'Skyfall')])];
  $canvas = $presentation->frame($field, $ui, new BattleHudSnapshot(message: 'Skyfall'), reducedMotion: $reduced);
  $cover = array_find($canvas->composites, static fn($item) => $item->id === 'cinematic-stage-cover');
  $callout = array_find($canvas->textLayers, static fn($layer) => array_any($layer->runs,
    static fn($run) => str_contains($run->text, 'Skyfall')));
  expect(array_column($canvas->composites, 'id'))->toContain('cinematic-stage-background');
  if ($reduced) { expect($cover)->toBeNull(); }
  else { expect($cover)->not->toBeNull()->and($cover->opacity)->toBe(1.0); }
  expect($callout)->not->toBeNull()->and($callout->layer)->toBeGreaterThan(max(array_column($canvas->composites, 'layer')))
    ->and(array_column($canvas->images, 'id'))->not->toContain('arena', 'combatant-' . spl_object_id($hero))
    ->and($playback->presentationFailure)->toBeNull();
  $cleared = $presentation->frame($field, [], new BattleHudSnapshot(), reducedMotion: $reduced);
  expect($cleared->textLayers)->toBeEmpty()->and($cleared->composites)->not->toBeEmpty();
})->with([false, true])->with([false, true]);


it('projects a formation permutation through actual combatant images without changing authored staging or combat state', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $before = array_map($presentation->getSlot(...), $enemies);
  $positions = array_map(static fn($enemy) => clone $enemy->position, $enemies);
  $battle->formation->shufflePositions($enemies, new class implements \Ichiloto\Engine\Battle\Resolution\CombatRandomSource {
    public function nextInt(int $minimum, int $maximum): int { return $minimum; }
  });
  $logical = array_map($battle->formation->getPosition(...), $enemies);
  $frame = $presentation->frame();
  foreach ($enemies as $index => $enemy) {
    $slot = $presentation->getSlot($enemy);
    expect([$slot->x, $slot->y])->toEqual([$before[1 - $index]->x, $before[1 - $index]->y])
      ->and([$slot->width, $slot->height])->toEqual([$before[$index]->width, $before[$index]->height])
      ->and(graphicalCombatantImage($frame, $enemy))->not->toBeNull()
      ->and($enemy->position)->toEqual($positions[$index])->and($enemy->stats->currentHp)->toBe(100);
  }
  $presentation->frame();
  expect(array_map($battle->formation->getPosition(...), $enemies))->toEqual($logical);
});

it('places a newly occupied logical front position within the themed side and arena ground', function () {
  [$source, $catalog, , $enemies] = graphicalBattleFixture();
  $troop = new Troop('Rows', $enemies, graphicalFormation: array_map($source->troop->getStagePlace(...), $enemies),
    battlePositions: [new \Ichiloto\Engine\Battle\Formation\BattlePosition(\Ichiloto\Engine\Battle\Formation\BattleRow::BACK, 0),
      new \Ichiloto\Engine\Battle\Formation\BattlePosition(\Ichiloto\Engine\Battle\Formation\BattleRow::FRONT, 0)]);
  $battle = new BattleConfig($source->party, $troop);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $before = $presentation->getSlot($enemies[0]);
  $battle->formation->moveToFront([$enemies[0]]);
  $moved = $presentation->getSlot($enemies[0]);
  expect($moved->x)->toBeGreaterThan($before->x)->toBeLessThanOrEqual($catalog->ui->width / 2)
    ->and($moved->y)->toBeGreaterThanOrEqual($presentation->getStaging()->ground->top)->toBeLessThanOrEqual($presentation->getStaging()->ground->bottom)
    ->and(graphicalCombatantImage($presentation->frame(), $enemies[0]))->not->toBeNull();
});


it('hands off a source-stage cut-in directly to the battlefield effect on the next command tick', function (bool $reduced, bool $cancel) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $source = ['fps' => 10, 'lengthFrames' => 5, 'restFrame' => 1,
    'stage' => ['canvas' => ['width' => 320, 'height' => 180], 'startFrame' => 0, 'restoreFrame' => 5,
      'camera' => [['id' => 'wide', 'frame' => 0, 'focus' => ['x' => 160, 'y' => 90], 'zoom' => 1]]],
    'tracks' => [['id' => 'portrait', 'type' => 'image', 'asset' => 'test-sprite.png', 'anchor' => 'stage',
      'placement' => ['position' => ['x' => 160, 'y' => 160], 'size' => ['width' => 32, 'height' => 48]],
      'keyframes' => [['frame' => 0, 'duration' => 5]]]]];
  $compiler = new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root);
  $compiled = $compiler->compile('ordinary-stage', $source, forBattle: true);
  $target = $compiler->compile('target-flash', ['fps' => 10, 'lengthFrames' => 5, 'restFrame' => 0, 'tracks' => [[
    'id' => 'target-flash', 'type' => 'image', 'asset' => 'test-sprite.png', 'keyframes' => [['frame' => 0, 'duration' => 5]],
  ]]], forBattle: true);
  $bound = \Ichiloto\Engine\Battle\Presentation\BattlerBindings::getFromArray(['actors' => ['Hero' => [
    'actionPoses' => [123 => ['image' => 'test-sprite.png', 'columns' => 2, 'frames' => [0, 1],
      'fps' => 10, 'restFrame' => 1, 'loop' => false, 'impactFrame' => 0]],
  ]]], $this->root);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: $bound->actorPoses);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $pose = $presentation->getAnimationPose($hero, 123);
  expect($presentation->getAnimationPose($hero, 124))->toBeNull();
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .5, .1, .1, .1, .1, .1), source: $compiled, target: $target, actionPoseOverride: $pose);
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->setCommandPlayback($playback);
  $tick = $plan->phases['target']['start'];
  $playback->update(($tick - 1) / \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline::FPS);
  $canvas = $presentation->frame($field, reducedMotion: $reduced);
  expect($plan->summon)->toBeNull()
    ->and(array_column($canvas->images, 'id'))->toContain('cinematic-stage-portrait')->not->toContain('arena')
    ->and($playback->getBoundActionPose($hero, BattlePoseRole::ATTACK))->toBeNull()
    ->and($playback->presentationFailure)->toBeNull();
  $playback->update(1 / \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline::FPS);
  $restored = $presentation->frame($field, reducedMotion: $reduced);
  expect(array_column($restored->images, 'id'))
    ->toContain('arena', 'command-effect-target-target-flash-' . spl_object_id($enemies[0]))
    ->not->toContain('cinematic-stage-portrait');
  expect(graphicalCombatantImage($restored, $hero)->asset)->toBe('test-sprite.png')
    ->and(graphicalCombatantImage($restored, $hero)->sourceRect->x)->toBe($reduced ? 16 : 0);
  if ($cancel) { $playback->cancel(); }
  else { $playback->update(.2); }
  $end = $presentation->frame($field, reducedMotion: $reduced);
  expect(graphicalCombatantImage($end, $hero)->asset)->not->toBe('test-sprite.png')
    ->and($playback->getBoundActionPose($hero, BattlePoseRole::ATTACK))->toBeNull()
    ->and(array_column($end->images, 'id'))->toContain('arena');
})->with([false, true])->with([false, true]);

it('retains current image geometry and draw order while state tones appear and disappear', function (bool $reduced) {
  $root = createTestDirectory('state-tone-frame');
  mkdir($root . '/graphical-canvas');
  \Tests\Support\Rendering\writeTestPng($root . '/graphical-canvas/synthetic-320x180.png', 320, 180);
  \Tests\Support\Rendering\writeTestPng($root . '/graphical-canvas/synthetic-143x181.png', 143, 181);
  mkdir($root . '/Animations/shade', 0777, true);
  file_put_contents($root . '/Animations/shade/shade.timeline.php', '<?php return ' . var_export([
    'fps' => 10, 'lengthFrames' => 2, 'restFrame' => 1, 'playback' => 'loop', 'tracks' => [[
      'id' => 'tone', 'type' => 'tone', 'anchor' => 'target', 'keyframes' => [
        ['frame' => 0, 'payload' => ['brightness' => .7]], ['frame' => 1, 'payload' => ['brightness' => .15]],
      ],
    ]]], true) . ';');
  ConfigStore::put(\Ichiloto\Engine\Util\Config\ProjectConfig::class, new PlaySettings([
    'ui' => ['battle' => ['conditions' => ['states' => ['prepared' => 'shade']]]]]));
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
  $base = $presentation->frame(reducedMotion: $reduced);
  $before = graphicalCombatantImage($base, $hero);
  $hero->addState(new \Ichiloto\Engine\Entities\States\State('prepared', 'Prepared', 'S'));
  $frame = $presentation->frame(reducedMotion: $reduced);
  $drawn = graphicalCombatantImage($frame, $hero);
  expect($drawn->brightness)->toBe($reduced ? .15 : .7)
    ->and($drawn->destination)->toEqual($before->destination)->and($drawn->sourceRect)->toEqual($before->sourceRect)
    ->and($drawn->layer)->toBe($before->layer)
    ->and(array_column($frame->images, 'id'))->toBe(array_column($base->images, 'id'))
    ->and(count($frame->composites))->toBe(count($base->composites));
  $limited = $presentation->frame(reducedMotion: $reduced, imageTones: false);
  expect(graphicalCombatantImage($limited, $hero)->brightness)->toBe(1.0)->and($hero->hasState('prepared'))->toBeTrue();
  $hero->removeState('prepared');
  expect(graphicalCombatantImage($presentation->frame(), $hero)->brightness)->toBe(1.0);
})->with([false, true]);

it('projects one selected-group image with the authored anchor lifetime across a formation change', function (bool $reduced, bool $fixed, bool $textureStrip) {
  [$source, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $troop = new Troop('Rows', $enemies, graphicalFormation: array_map($source->troop->getStagePlace(...), $enemies),
    battlePositions: [new \Ichiloto\Engine\Battle\Formation\BattlePosition(\Ichiloto\Engine\Battle\Formation\BattleRow::BACK, 0),
      new \Ichiloto\Engine\Battle\Formation\BattlePosition(\Ichiloto\Engine\Battle\Formation\BattleRow::FRONT, 0)]);
  $battle = new BattleConfig($source->party, $troop);
  $effect = new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary($this->root)->compile('group-ground',
    ['fps' => 24, 'lengthFrames' => 24, 'restFrame' => 0, 'effectTiming' => ['mode' => 'frame', 'frame' => 4], 'tracks' => [[
      'id' => 'plume', 'type' => 'image', 'asset' => 'test-sprite.png',
      'anchor' => 'target-group', 'attachment' => 'ground', 'fit' => 'contain', 'span' => true,
      ...($fixed ? ['anchorLifetime' => 'effect-start',
        'contactRail' => ['left' => .2, 'right' => .8, 'ridgeY' => .45, 'referenceHeight' => .5]] : []),
      'pivot' => ['x' => .5, 'y' => 1.0], 'keyframes' => [['frame' => 0, 'duration' => 24]],
    ]]], true);
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect);
  $hits = 0;
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $hero, $enemies,
    BattlePoseRole::ATTACK, function () use (&$hits, $battle, $enemies) {
      $hits++;
      $battle->formation->moveToFront($enemies);
    }, static fn() => null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->setCommandPlayback($playback);
  $presentation->bindCommandPosePoints($playback, $reduced, 0);
  $playback->begin();
  $playback->update($plan->phases['target']['start'] / 120);
  $canvas = $presentation->frame($field, reducedMotion: $reduced, textureStrip: $textureStrip);
  if ($fixed && $textureStrip) {
    $findStrip = static fn($frame) => array_find($frame->composites,
      static fn($composite): bool => $composite->operations[0]->textureStrip !== null);
    $strip = $findStrip($canvas);
    expect($strip)->not->toBeNull()
      ->and($strip->operations[0]->data['sourceRect'])->toBe(['x' => 0, 'y' => 0, 'width' => 32, 'height' => 48])
      ->and($playback->presentationFailure)->toBeNull()
      ->and($hits)->toBe(0);
    $playback->update(.25);
    $after = $findStrip($presentation->frame($field, reducedMotion: $reduced, textureStrip: true));
    expect($hits)->toBe(1)->and($after->toArray())->toEqual($strip->toArray());
    $playback->cancel();
    expect($findStrip($presentation->frame($field, reducedMotion: $reduced, textureStrip: true)))->toBeNull();
    return;
  }
  $images = array_values(array_filter($canvas->images, static fn($image): bool => str_ends_with($image->id, 'target-group')));
  $captured = $playback->getCapturedTargetGroup('target');
  $slots = array_map($presentation->getSlot(...), $enemies);
  $x = array_column($slots, 'x'); $y = array_column($slots, 'y');
  expect($images)->toHaveCount(1)
    ->and($images[0]->destination->x + $images[0]->destination->width / 2)->toEqualWithDelta((min($x) + max($x)) / 2, 1e-6)
    ->and($images[0]->destination->y + $images[0]->destination->height)->toEqualWithDelta(max($y), 1e-6)
    ->and($playback->presentationFailure)->toBeNull()->and($hits)->toBe(0);
  $playback->update(.25);
  $after = array_find($presentation->frame($field, reducedMotion: $reduced)->images,
    static fn($image): bool => str_ends_with($image->id, 'target-group'));
  expect($after)->not->toBeNull();
  if ($fixed) {
    expect($after->destination)->toEqual($images[0]->destination)
      ->and(array_keys($captured->memberBounds))->toBe(array_map(spl_object_id(...), $enemies))
      ->and($playback->getCapturedTargetGroup('target')->memberBounds)->toBe($captured->memberBounds);
  } else {
    expect($after->destination)->not->toEqual($images[0]->destination)->and($captured)->toBeNull();
  }
  $playback->cancel();
  expect($hits)->toBe(1)
    ->and($playback->getCapturedTargetGroup('target'))->toBeNull()
    ->and(array_filter($presentation->frame($field)->images, static fn($image): bool => str_ends_with($image->id, 'target-group')))->toBeEmpty();
})->with([false, true], [[false, false], [true, false], [true, true]]);


it('interleaves attached effects with their subjects in the live battler draw order', function (bool $reduced) {
  [$battle, $catalog, $hero, [$near, $far]] = graphicalBattleFixture();
  $tracks = array_map(static fn(string $depth): array => [
    'id' => $depth, 'type' => 'image', 'asset' => 'test-sprite.png', 'anchor' => 'target', 'depth' => $depth,
    'cells' => ['width' => 12, 'height' => 10], 'keyframes' => [['frame' => 0, 'duration' => 24]],
  ], ['front', 'subject-front', 'behind']);
  $effect = new EffectTimelineLibrary($this->root)->compile('ordered-impact',
    ['fps' => 24, 'lengthFrames' => 24, 'tracks' => $tracks], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect);
  $playback = new BattleCommandPlayback($plan, $hero, [$near, $far],
    BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->setCommandPlayback($playback);
  $playback->begin();
  $playback->update($plan->phases['target']['start'] / 120);
  $images = $presentation->frame($field, reducedMotion: $reduced)->images;
  $ids = array_column($images, 'id');
  $byId = array_column($images, null, 'id');
  $farId = spl_object_id($far);
  $nearId = spl_object_id($near);
  $indices = array_flip($ids);
  $farEffect = 'command-effect-target-subject-front-' . $farId;
  $nearEffect = 'command-effect-target-subject-front-' . $nearId;

  expect($indices['command-effect-target-behind-' . $farId])->toBeLessThan($indices['combatant-' . $farId])
    ->and($indices['combatant-' . $farId])->toBeLessThan($indices[$farEffect])
    ->and($indices[$farEffect])->toBeLessThan($indices['combatant-' . $nearId])
    ->and($indices['combatant-' . $nearId])->toBeLessThan($indices[$nearEffect])
    ->and($indices[$nearEffect])->toBeLessThan($indices['command-effect-target-front-' . $farId])
    ->and($byId[$farEffect]->layer)->toBe($byId['combatant-' . $farId]->layer)
    ->and($playback->presentationFailure)->toBeNull();
})->with([false, true]);

it('draws the anchored action strike on the target boundary and recovery on return', function (bool $reduced, bool $partyActor) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4,
    frames: [0,1,2,3], fps: 10, loop: false, impactFrame: 2, restFrame: 0);
  $poses = new BattlePoseSet(['attack' => $pose]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => $poses], enemyPoses: ['Twin' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  $actor = $partyActor ? $hero : $enemies[0];
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, 2, .1, .1, .1, .3, .1));
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $actor, [],
    BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $field->setCommandPlayback($playback);
  $target = $plan->phases['target']['start'];
  $playback->update(($target - 1) / 120);
  expect(graphicalCombatantImage($presentation->frame($field), $actor)->sourceRect->x)->toBe($reduced ? 0 : 80);
  $playback->update(1 / 120);
  expect(graphicalCombatantImage($presentation->frame($field), $actor)->sourceRect->x)->toBe($reduced ? 0 : 160);
  $playback->update(($plan->phases['return']['start'] - $target) / 120);
  expect(graphicalCombatantImage($presentation->frame($field), $actor)->sourceRect->x)->toBe($reduced ? 0 : 240);
  $playback->cancel();
  expect($playback->getPoseRole($actor, $poses))->toBe(BattlePoseRole::IDLE);
})->with([false, true])->with([false, true]);


it('keeps the production runner alive through the last authored recovery entry at every pace', function (
  \Ichiloto\Engine\Battle\Enumerations\BattlePace $pace, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4,
    frames: [0,1,1,...array_fill(0, 17, 2),3], fps: 20, loop: false, impactFrame: 3, restFrame: 0);
  $poses = new BattlePoseSet(['attack' => $pose]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  $context = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext(
    $scene->getGame(), $battle->party, $battle->troop, $scene->ui, []);
  $action = new AttackAction('Synthetic strike');
  $timings = new \Ichiloto\Engine\Battle\BattlePacing(animationPace: $pace)->getTurnTimings($action);
  $ordinary = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline($timings);
  $hits = 0;
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $hero, [$enemies[0]],
    $action, 'Synthetic strike', $timings, null, null,
    function () use (&$hits) { $hits++; }, static fn() => '', static fn() => null);
  $playback = $runner->playback; $plan = $playback->plan;
  $scene->ui->fieldWindow->setCommandPlayback($playback);
  expect($scene->ui->getActionPose($hero, BattlePoseRole::ATTACK))->toBe($pose)
    ->and($plan->phases['return'])->toBe($ordinary->phases['return'])
    ->and($plan->phases['finish']['start'])->toBe($ordinary->phases['finish']['start'])
    ->and($plan->timeline->defaults['lengthFrames'])->toBe(max($ordinary->timeline->defaults['lengthFrames'], $plan->actionPoseEndFrame));
  $last = $plan->actionPoseEndFrame - 1;
  $playback->update($last / 120);
  expect($playback->isCompleted)->toBeFalse()->and($hits)->toBe(1)
    ->and($playback->getPoseRole($hero, $poses))->toBe(BattlePoseRole::ATTACK)
    ->and(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $hero)->sourceRect->x)
    ->toBe($reduced ? 0 : 240);
  // Returning to the slot keeps its original speed, including when recovery extends beyond it.
  $returned = $plan->phases['return']['start'] + $plan->phases['return']['length'];
  if ($last >= $returned) { expect($playback->getAdvanceFraction())->toBe(0.0); }
  $elapsed = $playback->getPoseElapsedSeconds($hero);
  $playback->pause(); $playback->update(5);
  expect($playback->getPoseElapsedSeconds($hero))->toBe($elapsed)->and($hits)->toBe(1);
  $playback->resume(); $playback->update(5);
  expect($playback->isCompleted)->toBeTrue()->and($hits)->toBe(1)
    ->and($playback->getPoseRole($hero, $poses))->toBe(BattlePoseRole::IDLE);
})->with(\Ichiloto\Engine\Battle\Enumerations\BattlePace::cases())->with([false, true]);


it('draws only the authored step and walk back for a short command advance', function (
  bool $atb, bool $reduced, bool $separateReturn, bool $enemyActs
) {
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $roles = [
    'idle' => new BattlerPose($asset, columns: 4, frames: [3], restFrame: 3),
    'skill' => new BattlerPose($asset, columns: 4, frames: [2], restFrame: 2),
    'move' => new BattlerPose($asset, columns: 4, frames: [2, 3], entryFrames: [3], exitFrames: [3]),
    'return' => new BattlerPose($asset, columns: 4, frames: [2, 3], exitFrames: [2]),
    'walk' => new BattlerPose($asset, columns: 4, frames: [0, 1], loop: false),
  ];
  if ($separateReturn) { $roles['walk-return'] = new BattlerPose($asset, columns: 4, frames: [1, 0], loop: false); }
  [$engine, $context, $scene, $presentation, , $turn, $turnContext] = graphicalCommandRuntime(
    $atb, $reduced, $enemyActs, new BattlePoseSet($roles));
  $engine->run($context);
  $field = $scene->ui->fieldWindow;
  $playback = $field->getCommandPlayback();
  expect($playback)->not->toBeNull()->and($playback->plan->movementPoses)->toBe(!$reduced)
    ->and(array_intersect(['enter-advance', 'exit-advance', 'enter-return', 'exit-return'], array_keys($playback->plan->phases)))->toBe([])
    ->and($playback->plan->travel)->toBeNull();
  $facing = graphicalCombatantImage($presentation->frame($field), $turn->battler)->flipX;
  $assertCell = function (int $cell) use ($presentation, $field, $turn, $facing): void {
    $image = graphicalCombatantImage($presentation->frame($field), $turn->battler);
    expect($image->sourceRect->x)->toBe($cell * 80)->and($image->flipX)->toBe($facing);
  };
  $assertCell($reduced ? 3 : 0);
  $playback->update(ceil($playback->plan->phases['advance']['length'] / 2) / 120);
  $assertCell($reduced ? 3 : 1);
  $announce = $playback->plan->phases['announce']['start'];
  $playback->update(($announce - $playback->session->currentFrame) / 120);
  $assertCell(2);
  $home = $playback->plan->phases['return']['start'];
  $playback->update(($home - $playback->session->currentFrame) / 120);
  $assertCell($reduced || !$separateReturn ? 3 : 1);
  if ($separateReturn) {
    $quarter = max(1, (int)floor($playback->plan->phases['return']['length'] / 4));
    $playback->update($quarter / 120);
    $assertCell($reduced ? 3 : 1);
    $playback->update(((int)ceil($playback->plan->phases['return']['length'] / 2) - $quarter) / 120);
  } else {
    $playback->update(1 / 20);
  }
  $assertCell($reduced || !$separateReturn ? 3 : 0);
  $playback->update(10);
  $assertCell(3);
  $engine->actionExecutionState->exit($turnContext);
})->with([false, true])->with([false, true])->with([false, true])->with([false, true]);

it('runs the actual command to contact and returns on distance clocks with fixed facing', function (bool $enemyActs, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $moving = new BattlePoseSet([
    'attack' => new BattlerPose('graphical-canvas/synthetic-143x181.png', loop: false),
    'move' => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, frames: [0,1,2,3], fps: 20, entryFrames: [3,2], exitFrames: [1]),
    'return' => new BattlerPose('graphical-canvas/synthetic-320x180.png', columns: 4, frames: [0,1,2,3], fps: 20, loop: false, entryFrames: [1], exitFrames: [2,3]),
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $moving], enemyPoses: ['Twin' => $moving]);
  ConfigStore::put(Ichiloto\Engine\Util\Config\ProjectConfig::class,
    new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  $actor = $enemyActs ? $enemies[0] : $hero; $target = $enemyActs ? $hero : $enemies[0];
  $action = new AttackAction('Synthetic contact');
  $travel = $presentation->planActionTravel($actor, [$target], $action);
  expect($travel->isPossible)->toBeTrue();
  $rest = graphicalCombatantImage($presentation->frame(), $actor);
  $context = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext(
    $scene->getGame(), $battle->party, $battle->troop, $scene->ui, []);
  $hits = 0;
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $actor, [$target], $action,
    'Contact', new \Ichiloto\Engine\Battle\BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), null, null,
    function () use (&$hits) { $hits++; }, static fn() => '', static fn() => null,
    movement: \Ichiloto\Engine\Animations\ActionMovement::RUN_TO_TARGET);
  $playback = $runner->playback; $plan = $playback->plan;
  expect($plan->travel === null)->toBe($reduced);
  $runner->begin();
  if (!$reduced) {
    $entry = graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor);
    expect($playback->phase)->toBe('enter-advance')->and($entry->sourceRect->x)->toBe(240)
      ->and($playback->getTravelOffset()->x)->toBe(0.0);
  }
  $runner->update(($plan->phases['advance']['start'] + $plan->phases['advance']['length'] / 2) / 120);
  $half = graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor);
  $playback->pause(); $runner->update(10);
  expect(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor)->destination)->toEqual($half->destination);
  $playback->resume();
  $runner->update(($plan->phases['target']['start'] - $playback->session->currentFrame) / 120);
  $strike = graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor);
  if ($reduced) { expect($strike->destination)->toEqual($rest->destination); }
  else {
    $endpoint = $travel->getPositionAtProgress(1.0); $start = $travel->getPositionAtProgress(0.0);
    expect($plan->phases['advance']['length'] / 120)->toEqualWithDelta($travel->advanceSeconds, 1 / 120)
      ->and($plan->phases['return']['length'] / 120)->toEqualWithDelta($travel->returnSeconds, 1 / 120)
      ->and($strike->destination->x - $rest->destination->x)->toEqualWithDelta($endpoint->x - $start->x, 1e-6)
      ->and($strike->destination->y - $rest->destination->y)->toEqualWithDelta($endpoint->y - $start->y, 1e-6);
  }
  $runner->update(($plan->phases['return']['start'] + (int)floor($plan->phases['return']['length'] / 2) - $playback->session->currentFrame) / 120);
  $return = graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor);
  expect($return->flipX)->toBe($strike->flipX)->and($return->flipY)->toBe($strike->flipY)->and($hits)->toBe(1);
  expect($playback->getPoseRole($actor, $moving, $reduced))->toBe($reduced ? BattlePoseRole::IDLE : BattlePoseRole::RETURNING);
  if (!$reduced) { expect($return->sourceRect)->not->toBeNull(); }
  if (!$reduced) {
    $runner->update(($plan->phases['exit-return']['start'] - $playback->session->currentFrame) / 120);
    $land = graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor);
    expect($playback->phase)->toBe('exit-return')->and($land->sourceRect->x)->toBe(160)
      ->and($playback->getTravelOffset()->x)->toBe(0.0)->and($land->flipX)->toBe($strike->flipX);
  }
  $runner->update(10);
  expect($hits)->toBe(1)->and($playback->isCompleted)->toBeTrue()
    ->and(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $actor)->destination)->toEqual($rest->destination);
  $runner->dispose();
})->with([false, true])->with([false, true]);

it('moves its contact point with current replacement target art', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(); $contacts = [];
  foreach (['graphical-canvas/synthetic-143x181.png', 'graphical-canvas/synthetic-320x180.png'] as $asset) {
    $size = \Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight::getAvailableSize($this->root, $asset);
    $art = new BattlerArtwork($asset, $size['width'], $size['height'], $size['width'] / 2, $size['height']);
    $changed = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, ['Twin' => $art], ui: $catalog->ui, defaultArena: $catalog->defaultArena);
    $presentation = GraphicalBattlePresentation::prepare($battle, $changed, $this->root);
    $body = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, graphicalCombatantImage($presentation->frame(), $enemies[0]))['bounds'];
    $travel = $presentation->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
    expect($travel->isPossible)->toBeTrue()->and($travel->contactX)->toEqualWithDelta($body->x + $body->width, 1e-6);
    $contacts[] = $travel->contactX;
  }
  expect($contacts[0])->not->toBe($contacts[1]);
});

it('diagnoses an occupied exact contact and retains combat in place without a substituted step', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-143x181.png',
    reach: new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(0, 0));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $action = new AttackAction('Impossible contact');
  expect($presentation->planActionTravel($hero, [$enemies[0]], $action)->failure)
    ->toBe(\Ichiloto\Engine\Battle\Presentation\BattleTravelFailure::CONTACT_OCCUPIED);
  $scene = graphicalBattleScene($battle, $presentation);
  $rest = graphicalCombatantImage($presentation->frame(), $hero)->destination;
  $context = new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\TurnStateExecutionContext(
    $scene->getGame(), $battle->party, $battle->troop, $scene->ui, []);
  $hits = 0;
  $runner = new \Ichiloto\Engine\Battle\Presentation\BattleCommandRunner($context, $hero, [$enemies[0]], $action,
    '', new \Ichiloto\Engine\Battle\BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), null, null,
    function () use (&$hits) { $hits++; }, static fn() => '', static fn() => null,
    movement: \Ichiloto\Engine\Animations\ActionMovement::RUN_TO_TARGET);
  $runner->begin(); $playback = $runner->playback;
  $runner->update($playback->plan->phases['target']['start'] / 120);
  expect($playback->presentationFailure)->not->toBeNull()
    ->and(graphicalCombatantImage($presentation->frame($scene->ui->fieldWindow), $hero)->destination)->toEqual($rest);
  $runner->update(10);
  expect($hits)->toBe(1); $runner->dispose();
});

it('uses authored pose reach and target strike point on the same runtime impact boundary', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-143x181.png',
    reach: new \Ichiloto\Engine\Battle\Presentation\BattlePoseReach(1, -.5));
  $strikePoint = new \Ichiloto\Engine\Battle\Presentation\BattlerStrikePoint(.5, .4);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])],
    enemyStrikePoints: ['Twin' => $strikePoint]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $canvas = $presentation->frame();
  $targetBody = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, graphicalCombatantImage($canvas, $enemies[0]))['bounds'];
  $sourceBody = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root, graphicalCombatantImage($canvas, $hero))['bounds'];
  $expected = $strikePoint->getCanvasPosition($targetBody);
  $travel = $presentation->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
  expect($travel->isPossible)->toBeTrue();
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), travel: $travel);
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    static fn() => null, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $slot = $presentation->getSlot($hero); $offset = $playback->getTravelOffset();
  $reach = $pose->reach->getCanvasOffset($sourceBody->height);
  expect($slot->x + $offset->x + $travel->facingSign * $reach->x)->toEqualWithDelta($expected->x, 1e-6)
    ->and($slot->y + $offset->y + $reach->y)->toEqualWithDelta($expected->y, 1e-6)
    ->and($presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback)))->not->toBeNull();
});

it('moves the resting ground contact through a strike with low weapon overhang', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Ground contact requires optional GD PNG support.'); }
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  foreach (['rest.png' => [[85, 20, 115, 180]], 'strike.png' => [[85, 20, 115, 180], [5, 174, 84, 178]]] as $file => $parts) {
    $bitmap = imagecreatetruecolor(200, 200);
    imagesavealpha($bitmap, true);
    imagealphablending($bitmap, false);
    imagefill($bitmap, 0, 0, imagecolorallocatealpha($bitmap, 0, 0, 0, 127));
    $ink = imagecolorallocate($bitmap, 70, 80, 90);
    foreach ($parts as [$left, $top, $right, $bottom]) {
      imagefilledrectangle($bitmap, $left, $top, $right, $bottom, $ink);
    }
    imagepng($bitmap, $this->root . '/' . $file);
  }
  $layout = new BattleCanvasLayout(1350, 720, partySlots: $catalog->ui->partySlots,
    battlerArea: new CanvasRectangle(0, 80, 1350, 520),
    shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(PresentationColor::rgb(10, 10, 20)));
  $catalog = new BattlePresentationCatalog($catalog->arenas,
    ['Hero' => new BattlerArtwork('rest.png', 200, 200, 100, 181)], $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet([
      'idle' => new BattlerPose('rest.png', pivotY: .905),
      'attack' => new BattlerPose('strike.png', loop: false, pivotY: .905),
    ])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $travel = $presentation->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
  expect($travel->isPossible)->toBeTrue();
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), travel: $travel);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    static fn() => null, static fn() => null);
  $findShadow = static fn(PresentationCanvas $canvas) =>
    array_find($canvas->composites, static fn($item): bool => $item->id === 'contact-' . spl_object_id($hero));
  $rest = $findShadow($presentation->frame());
  $playback->begin();
  $playback->update($plan->phases['target']['start'] / 120);
  $strikeFrame = $presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback));
  $strike = $findShadow($strikeFrame);
  $restBrush = $rest->operations[0]->data['brush'];
  $strikeBrush = $strike->operations[0]->data['brush'];
  $offset = $playback->getTravelOffset();
  expect(graphicalCombatantImage($strikeFrame, $hero)->asset)->toBe('strike.png')
    ->and($strikeBrush['radius'][0])->toEqualWithDelta($restBrush['radius'][0], .01)
    ->and($strikeBrush['radius'][1])->toEqualWithDelta($restBrush['radius'][1], .01)
    ->and($strike->destination->x + $strikeBrush['center'][0])->toEqualWithDelta(
      $rest->destination->x + $restBrush['center'][0] + $offset->x, .01)
    ->and($strike->destination->y + $strikeBrush['center'][1])->toEqualWithDelta(
      $rest->destination->y + $restBrush['center'][1] + $offset->y, .01);
  $playback->update(10);
  $returned = $findShadow($presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback)));
  expect($returned->destination)->toEqual($rest->destination);
});

it('keeps inactive attack overhang out of the running start envelope', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $root = createTestDirectory('phase-owned-travel-envelope');
  foreach (['graphical-canvas/synthetic-320x180.png', 'graphical-canvas/synthetic-143x181.png'] as $asset) {
    \Tests\Support\Rendering\writeTestPng($root . '/' . $asset, str_contains($asset, '320x180') ? 320 : 143,
      str_contains($asset, '320x180') ? 180 : 181);
  }
  \Tests\Support\Rendering\writeTestPng($root . '/high-strike.png', 100, 440);
  $attack = new BattlerPose('high-strike.png', loop: false);
  $layout = new BattleCanvasLayout(1350, 720, partySlots: $catalog->ui->partySlots,
    battlerArea: new CanvasRectangle(0, 80, 1350, 520));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $attack])]);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $root);
  $travel = $presentation->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
  expect($travel->isPossible)->toBeTrue();
  $plan = new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(
    new \Ichiloto\Engine\Battle\BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), travel: $travel);
  $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    static fn() => null, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $image = graphicalCombatantImage($presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback)), $hero);
  expect($image->asset)->toBe('high-strike.png')->and($image->destination->y)->toBeGreaterThanOrEqual(0)
    ->toBeLessThan($layout->battlerArea->y)->and($playback->presentationFailure)->toBeNull();
});

it('keeps a graphical tether on the current grip and selected recipient without changing command cues', function (bool $override) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, columns: 2, frames: [0, 1, 1, 1], fps: 10, loop: false, restFrame: 1, impactFrame: 2,
    attachmentPoints: [
      ['cell' => 0, 'name' => 'grip', 'point' => ['x' => .7, 'y' => .3]],
      ['cell' => 1, 'name' => 'grip', 'point' => ['x' => .5, 'y' => .4]],
      ['cell' => 1, 'name' => 'guide', 'point' => ['x' => .3, 'y' => .3]],
    ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: 'arena.test', actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $data = [
    'fps' => 10, 'lengthFrames' => 4, 'restFrame' => 2, 'poseSyncFrame' => 2, 'poseClock' => 'target',
    'tracks' => [
      ['id' => 'chain', 'type' => 'tether', 'grip' => 'grip', 'guide' => 'guide', 'head' => $asset,
        'headPivot' => ['x' => .5, 'y' => .5], 'headHeight' => 18, 'links' => $asset, 'linkHeight' => 8,
        'linkSpacing' => 7, 'keyframes' => [
          ['frame' => 0, 'x' => 65, 'y' => -100, 'targetWeight' => 0, 'rotation' => 28, 'lift' => 0],
          ['frame' => 1, 'x' => 75, 'y' => -100, 'targetWeight' => 0, 'rotation' => 28, 'lift' => 0],
          ['frame' => 2, 'x' => 0, 'y' => 0, 'targetWeight' => 1, 'rotation' => 52, 'guideWeight' => 1, 'lift' => 12],
          ['frame' => 3, 'x' => 0, 'y' => 0, 'targetWeight' => 1, 'rotation' => 52, 'guideWeight' => 1, 'lift' => 12],
        ]],
      ['id' => 'stroke', 'type' => 'glyph', 'presentation' => 'terminal',
        'keyframes' => [['frame' => 1, 'content' => '*', 'position' => ['x' => 0, 'y' => 0]]]],
    ],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 2]],
  ];
  $library = new EffectTimelineLibrary($this->root);
  $timeline = $library->compile('moving-tether', $data, true);
  $terminal = $library->compile('moving-tether', $data, true, \Ichiloto\Engine\Animations\Timelines\EffectPresentation::TERMINAL);
  expect(array_column($terminal->playbackSegments, 'layer'))->toBe(['glyph'])
    ->and($terminal->cueSchedule)->toBe($timeline->cueSchedule);
  $plan = new BattleCommandTimeline(BattleTurnTimings::fromTotalDuration(1.6), target: $timeline,
    actionPose: $override ? null : $pose, actionPoseOverride: $override ? $pose : null);
  $impact = $plan->actionPoseAnchorFrame;
  $first = $plan->getCommandFrameForAuthoredFrame('target', 0);
  $impactCues = array_values(array_filter($plan->timeline->cueSchedule, static fn(array $cue): bool => $cue['type'] === 'commandImpact'));
  expect(array_column($impactCues, 'frame'))->toBe([$impact]);

  $rendered = [];
  foreach ($enemies as $selected) {
    $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview(
      $battle, $plan, $hero, [$selected], BattlePoseRole::ATTACK, $catalog, $this->root);
    $announcing = $preview->getFrameAtIndex($first - 1, imageRotation: true);
    expect(graphicalCombatantImage($announcing->canvas, $hero)->asset)->toBe('graphical-canvas/synthetic-143x181.png');
    $before = $preview->getFrameAtIndex($first, imageRotation: true);
    $second = $preview->getFrameAtIndex($plan->getCommandFrameForAuthoredFrame('target', 1), imageRotation: true);
    $contact = $preview->getFrameAtIndex($impact, imageRotation: true);
    $recovery = $preview->getFrameAtIndex($plan->getCommandFrameForAuthoredFrame('target', 3), imageRotation: true);
    $assertPoseGrip = static function ($frame, int $cel) use ($hero, $pose): array {
      $prefix = 'command-effect-target-chain-' . spl_object_id($hero);
      $weapon = array_column(array_values(array_filter($frame->canvas->images,
        static fn(CanvasImage $image): bool => str_starts_with($image->id, $prefix))), null, 'id');
      $link = $weapon[$prefix . '-link-0'];
      $poseImage = graphicalCombatantImage($frame->canvas, $hero);
      $grip = $pose->projectAttachmentPoints($poseImage)['grip'];
      expect($frame->diagnostics)->toBeEmpty()
        ->and($poseImage->sourceRect?->x)->toBe($cel * 160)
        ->and($link->destination->x + $link->destination->width / 2)->toEqualWithDelta($grip->x, .000001)
        ->and($link->destination->y + $link->destination->height / 2)->toEqualWithDelta($grip->y, .000001);
      return [$weapon, $weapon[$prefix . '-head']];
    };
    $assertPoseGrip($before, 0);
    $assertPoseGrip($second, 1);
    [$weapon, $head] = $assertPoseGrip($contact, 1);
    $reduced = $preview->getFrameAtIndex($first, reducedMotion: true, imageRotation: true);
    $assertPoseGrip($reduced, 1);
    $grip = $pose->projectAttachmentPoints(graphicalCombatantImage($contact->canvas, $hero))['guide'];
    $guideDistance = min(array_map(static fn(CanvasImage $image): float => hypot(
      $image->destination->x + $image->destination->width / 2 - $grip->x,
      $image->destination->y + $image->destination->height / 2 - $grip->y), $weapon));
    expect($guideDistance)->toBeLessThan(4);
    $target = graphicalCombatantImage($contact->canvas, $selected)->destination;
    [, $retreatingHead] = $assertPoseGrip($recovery, 1);
    expect($retreatingHead->destination->y)->toBe($head->destination->y)
      ->and($retreatingHead->layer)->toBeLessThan(BattleCanvasLayout::BATTLER_LAYER);
    $bystander = array_find($enemies, static fn($enemy): bool => $enemy !== $selected);
    $other = graphicalCombatantImage($contact->canvas, $bystander)->destination;
    expect($head->destination->x + $head->destination->width / 2)->toEqualWithDelta($target->x + $target->width / 2, 1)
      ->and($head->layer)->toBeGreaterThan(BattleCanvasLayout::BATTLER_LAYER)
      ->and(array_all($weapon, static function (CanvasImage $image) use ($other): bool {
        if ($image->layer < BattleCanvasLayout::BATTLER_LAYER) { return true; }
        $paint = $image->getPaintBounds();
        return $paint->x + $paint->width <= $other->x || $paint->x >= $other->x + $other->width
          || $paint->y + $paint->height <= $other->y || $paint->y >= $other->y + $other->height;
      }))->toBeTrue();
    $rendered[] = $head->destination->x;
  }
  expect($rendered[0])->not->toBe($rendered[1]);

  $data['tracks'][0]['keyframes'][1]['frame'] = 0;
  expect(fn() => $library->compile('invalid-tether', $data, true))->toThrow(InvalidArgumentException::class, 'nonoverlapping');
})->with([false, true]);

it('keeps the visible tether when its grip is occluded by another battler', function (?string $linkDepth, int $linkLayer) {
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $timeline = (new EffectTimelineLibrary($this->root))->compile('overlapping-grip', [
    'fps' => 10, 'lengthFrames' => 1, 'tracks' => [[
      'id' => 'chain', 'type' => 'tether', 'grip' => 'grip', 'head' => $asset, 'links' => $asset,
      'headPivot' => ['x' => .5, 'y' => .5], 'headHeight' => 18, 'linkHeight' => 8, 'linkSpacing' => 7,
      ...($linkDepth === null ? [] : ['linkDepth' => $linkDepth]),
      'keyframes' => [['frame' => 0, 'x' => 0, 'y' => 0, 'targetWeight' => 1, 'rotation' => 0, 'lift' => 0]],
    ]],
  ], true);
  $sample = $timeline->playbackSegments[0]['drawCommands'][0]['payload'];
  $images = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleTether::compose('chain', $sample,
    new BattleCanvasLayout(1350, 720), $this->root,
    [2 => new CanvasRectangle(420, 300, 80, 80), 3 => new CanvasRectangle(800, 300, 80, 80)],
    [1 => new Vector2(920, 400)], [1 => ['grip' => new Vector2(830, 340)]],
    1, 2, true, true, true);
  $layers = array_column($images, 'layer');
  expect($layers[0])->toBeLessThan(BattleCanvasLayout::BATTLER_LAYER)
    ->and($layers[count($layers) - 2])->toBe($linkLayer)
    ->and($layers[array_key_last($layers)])->toBeGreaterThan(BattleCanvasLayout::BATTLER_LAYER)
    ->and($images[array_key_last($images)]->id)->toBe('chain-head');
})->with([[null, 179], ['behind', 89]]);

it('keeps the authored head position when only transparent padding crosses the target', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Optional GD PNG inspection is unavailable.'); }
  $head = 'graphical-canvas/padded-weapon.png';
  $bitmap = imagecreatetruecolor(100, 100);
  imagealphablending($bitmap, false);
  imagesavealpha($bitmap, true);
  imagefill($bitmap, 0, 0, imagecolorallocatealpha($bitmap, 0, 0, 0, 127));
  imagefilledrectangle($bitmap, 46, 46, 54, 54, imagecolorallocate($bitmap, 200, 150, 100));
  imagepng($bitmap, $this->root . '/' . $head);
  $target = new CanvasRectangle(420, 300, 80, 80);
  $timeline = (new EffectTimelineLibrary($this->root))->compile('padded-head', [
    'fps' => 10, 'lengthFrames' => 1, 'tracks' => [[
      'id' => 'chain', 'type' => 'tether', 'grip' => 'grip', 'head' => $head,
      'links' => 'graphical-canvas/synthetic-320x180.png',
      'headPivot' => ['x' => .5, 'y' => .5], 'headHeight' => 100, 'linkHeight' => 8, 'linkSpacing' => 7,
      'keyframes' => [['frame' => 0, 'x' => 0, 'y' => 50, 'targetWeight' => 1, 'rotation' => 90, 'lift' => 0]],
    ]],
  ], true);
  $sample = $timeline->playbackSegments[0]['drawCommands'][0]['payload'];
  $images = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleTether::compose('chain', $sample,
    new BattleCanvasLayout(1350, 720), $this->root, [2 => $target],
    [1 => new Vector2(920, 400)], [1 => ['grip' => new Vector2(830, 340)]], 1, 2, false, true, true);
  $headImage = $images[array_key_last($images)];
  expect($headImage->destination->y + $headImage->destination->height / 2)->toBe(390.0)
    ->and($headImage->getPaintBounds()->y)->toBeLessThan($target->y + $target->height);
});

it('keeps the head and chain on the authored path while a bystander crosses it', function () {
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $timeline = (new EffectTimelineLibrary($this->root))->compile('tether-occlusion', [
    'fps' => 10, 'lengthFrames' => 1, 'tracks' => [[
      'id' => 'chain', 'type' => 'tether', 'grip' => 'grip', 'head' => $asset, 'links' => $asset,
      'headPivot' => ['x' => .5, 'y' => .5], 'headHeight' => 18, 'linkHeight' => 8, 'linkSpacing' => 7,
      'keyframes' => [['frame' => 0, 'x' => -180, 'y' => 0, 'targetWeight' => 1, 'rotation' => 0, 'lift' => 0]],
    ]],
  ], true);
  $sample = $timeline->playbackSegments[0]['drawCommands'][0]['payload'];
  $arena = new BattleCanvasLayout(1350, 720);
  $target = new CanvasRectangle(420, 300, 80, 80);
  $ground = [1 => new Vector2(920, 400)];
  $points = [1 => ['grip' => new Vector2(830, 340)]];
  $compose = fn(array $bodies): array => \Ichiloto\Engine\Battle\Presentation\GraphicalBattleTether::compose(
    'chain', $sample, $arena, $this->root, $bodies, $ground, $points, 1, 2, false, true, true);
  $open = $compose([2 => $target]);
  $blocked = $compose([2 => $target, 3 => new CanvasRectangle(620, 310, 80, 80)]);
  expect(array_column($open, 'id'))->toBe(array_column($blocked, 'id'));
  foreach ($open as $index => $image) {
    expect($blocked[$index]->destination)->toEqual($image->destination)
      ->and($blocked[$index]->rotation)->toBe($image->rotation);
  }
  expect($open[array_key_last($open)]->layer)->toBe(180)
    ->and($blocked[array_key_last($blocked)]->layer)->toBe(90)
    ->and($blocked[0]->layer)->toBe(179)
    ->and(array_any($blocked, static fn(CanvasImage $link): bool => $link->layer === 89))->toBeTrue();
});

it('returns from a staged film with one captured beam in runtime and reverse preview', function (bool $reduced, bool $cancel) {
  $this->root = createTestDirectory('staged-captured-beam-');
  foreach (['graphical-canvas/synthetic-320x180.png' => [320, 180],
    'graphical-canvas/synthetic-143x181.png' => [143, 181], 'beam.png' => [400, 40]] as $path => [$width, $height]) {
    \Tests\Support\Rendering\writeTestPng($this->root . '/' . $path, $width, $height);
  }
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('graphical-canvas/synthetic-320x180.png', frames: array_fill(0, 25, 0), fps: 24,
    loop: false, impactFrame: 1, attachmentPoints: [['cell' => 0, 'name' => 'release', 'point' => ['x' => .5, 'y' => .5]]]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $data = ['fps' => 24, 'lengthFrames' => 12, 'restFrame' => 6, 'targetCaptureFrame' => 5,
    'poseClock' => 'target', 'poseSyncFrame' => 6, 'effectTiming' => ['mode' => 'arena', 'frame' => 6],
    'targetContactSequence' => ['firstFrame' => 6, 'lastFrame' => 6, 'direction' => 'west', 'tracks' => ['hit']],
    'stage' => ['canvas' => ['width' => 1350, 'height' => 720], 'startFrame' => 0, 'restoreFrame' => 6, 'restFrame' => 2,
      'camera' => [['id' => 'wide', 'frame' => 0, 'focus' => ['x' => 675, 'y' => 360], 'zoom' => 1]], 'covers' => []],
    'tracks' => [
      ['id' => 'film', 'type' => 'image', 'presentation' => 'graphical', 'asset' => 'graphical-canvas/synthetic-320x180.png',
        'anchor' => 'stage', 'placement' => ['position' => ['x' => 675, 'y' => 360], 'size' => ['width' => 1350, 'height' => 720]],
        'keyframes' => [['frame' => 0, 'duration' => 6]]],
      ['id' => 'beam', 'type' => 'image', 'presentation' => 'graphical', 'asset' => 'beam.png',
        'anchor' => 'caster', 'attachmentPoint' => 'release', 'detachFrame' => 5, 'facing' => 'west', 'pivot' => ['x' => .9, 'y' => .5],
        'flight' => ['mode' => 'beam', 'route' => 'straight', 'tipX' => .1, 'arrivalFrame' => 6, 'fallback' => 'horizontal-exit'],
        'keyframes' => [['frame' => 6, 'duration' => 3]]],
      ['id' => 'hit', 'type' => 'image', 'presentation' => 'graphical', 'asset' => 'beam.png',
        'anchor' => 'target', 'keyframes' => [['frame' => 6, 'duration' => 3]]],
    ], 'cues' => []];
  $effect = (new EffectTimelineLibrary($this->root))->compile('staged-beam', $data, true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect, actionPoseOverride: $pose);
  $resolved = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function () use (&$resolved) { $resolved++; }, static fn() => null);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $view->bindCommandPosePoints($playback, $reduced, 0);
  $playback->begin();
  $at = fn(int $frame): int => $plan->getCommandFrameForAuthoredFrame('target', $frame);
  $draw = fn() => $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),
    reducedMotion: $reduced, imageRotation: true);
  $playback->update($at(5) / 120);
  expect(array_any($draw()->images, static fn($image) => str_contains($image->id, 'target-beam')))->toBeFalse()
    ->and($playback->getCapturedTargetGroup('snapshot'))->not->toBeNull()->and($resolved)->toBe(0);
  $anchors = $playback->getCapturedAnchorSnapshot('snapshot');
  expect($anchors)->not->toBeNull()->and($anchors->targets)->toBe($playback->getCapturedTargetGroup('snapshot'))
    ->and(array_keys($anchors->targets->grounds))->toEqualCanonicalizing(array_map(spl_object_id(...), $enemies))
    ->and($anchors->targets->grounds)->not->toHaveKey(spl_object_id($hero));
  $heldCasterGround = $anchors->getCasterGround();
  $borrowed = $anchors->getCasterGround(); $borrowed->x += 1000;
  expect($anchors->getCasterGround())->toEqual($heldCasterGround);
  if ($cancel) {
    $playback->cancel(); $playback->update(100);
    expect($resolved)->toBe(0)->and($playback->getDetachedPosePoint('target-beam', $hero))->toBeNull()
      ->and($playback->getCapturedAnchorSnapshot('snapshot'))->toBeNull();
    return;
  }
  $playback->update(($at(6) - $at(5)) / 120);
  $frame = $draw();
  expect($playback->getCapturedAnchorSnapshot('snapshot')->getCasterGround())->toEqual($heldCasterGround);
  $beam = array_values(array_filter($frame->images, static fn($image) => str_contains($image->id, 'target-beam')));
  expect($beam)->toHaveCount(1)->and($resolved)->toBe(1)
    ->and(array_values($playback->getTargetContactFrames()))->toBe([$at(6), $at(6)])
    ->and($playback->getFallbackHitFrames())->toBeEmpty()->and($playback->presentationFailure)->toBeNull();
  $before = array_map(static fn($target) => $target->stats->currentHp, [$hero, ...$enemies]);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, $enemies,
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $later = $preview->getFrameAtIndex($at(8), $reduced, imageRotation: true);
  $impact = $preview->getFrameAtIndex($at(6), $reduced, imageRotation: true);
  $covered = $preview->getFrameAtIndex($at(5), $reduced, imageRotation: true);
  expect(array_filter($impact->canvas->images, static fn($image) => str_contains($image->id, 'target-beam')))->toHaveCount(1)
    ->and($later->diagnostics)->toBe([])->and($impact->diagnostics)->toBe([])->and($covered->diagnostics)->toBe([])
    ->and(array_map(static fn($target) => $target->stats->currentHp, [$hero, ...$enemies]))->toBe($before)->and($resolved)->toBe(1);
  $playback->update(100); $playback->update(100);
  expect($resolved)->toBe(1)->and(array_any($draw()->images, static fn($image) => str_contains($image->id, 'target-beam')))->toBeFalse();
})->with([false, true])->with([false, true]);

it('moves the whole field atomically while skinned controls and logical battle state stay fixed', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: new BattleCanvasLayout(1350, 720, skin: $catalog->ui->skin, partySlots: $catalog->ui->partySlots, feedbackArea: $catalog->ui->feedbackArea,
      shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(PresentationColor::rgb(0, 0, 0))),
    defaultArena: $catalog->defaultArena);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('field-motion',
    ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [['id' => 'field', 'type' => 'field-motion',
      'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => ['x' => -10.25, 'y' => 3.5, 'scale' => 1.025]]]],
      ['id' => 'glow', 'type' => 'image', 'asset' => 'test-sprite.png', 'anchor' => 'target',
        'keyframes' => [['frame' => 0, 'duration' => 3]]]]], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $outcomes = 0;
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    function () use (&$outcomes) { $outcomes++; }, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $state = new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback);
  $hud = new BattleHudSnapshot(message: 'Command');
  $frame = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $capability): bool => true,
    fn() => $presentation->frame($state, hud: $hud, now: 1, reducedMotion: false));
  expect($frame->groups)->toHaveCount(1)->and($frame->groups[0]->x)->toBe(-10.25)->and($frame->groups[0]->y)->toBe(3.5)
    ->and($frame->groups[0]->scale?->factor)->toBe(1.025);
  $local = $frame->groups[0]->canvas;
  $projectedField = $frame->groups[0]->projectRectangle(new CanvasRectangle(0, 0, 1350, 720));
  foreach (['x' => -27.125, 'y' => -5.5, 'width' => 1383.75, 'height' => 738.0] as $property => $expected) {
    expect($projectedField->$property)->toEqualWithDelta($expected, 1e-9);
  }
  expect(array_column($local->images, 'id'))->toContain('arena', 'combatant-' . spl_object_id($hero),
    'combatant-' . spl_object_id($enemies[0]), 'combatant-' . spl_object_id($enemies[1]));
  expect(array_filter($local->composites, fn($item) => str_starts_with($item->id, 'contact-')))->toHaveCount(3)
    ->and(array_filter($local->images, fn($item) => str_starts_with($item->id, 'command-effect-target-glow')))->toHaveCount(1);
  $expectedHud = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleHud::compose($catalog->ui, $hud, null, 1,
    $this->root);
  foreach ($expectedHud->images as $image) {
    $fixed = array_find($frame->images, fn($candidate) => $candidate->id === $image->id);
    expect($fixed?->destination)->toEqual($image->destination)
      ->and(array_column($local->images, 'id'))->not->toContain($image->id);
  }
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  foreach ([10, 0, 5, 0] as $tick) {
    $sample = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
      static fn(string $capability): bool => true,
      fn() => $preview->getFrameAtIndex($plan->phases['target']['start'] + $tick));
    expect($sample->canvas->groups[0]->x)->toBe(-10.25)
      ->and($sample->canvas->groups[0]->y)->toBe(3.5)->and($sample->diagnostics)->toBe([]);
  }
  $reduced = $presentation->frame($state, hud: $hud, now: 1, reducedMotion: true);
  expect($reduced->groups)->toBe([])->and($outcomes)->toBe(0)->and($hero->stats->currentHp)->toBe(100);
  $playback->cancel();
  $cleared = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $capability): bool => true,
    fn() => $presentation->frame($state, hud: $hud, now: 1, reducedMotion: false));
  expect($cleared->groups)->toBe([]);
});

it('diagnoses unsupported or out-of-surface field motion while preserving controls and combat', function (bool $supported) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('field-motion',
    ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [['id' => 'field', 'type' => 'field-motion',
      'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => ['x' => $supported ? 16384 : -10, 'y' => 0]]]]]], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    function () use (&$hits) { $hits++; }, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $canvas = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $capability): bool => $capability !== RendererSessionConfig::CANVAS_GROUPS || $supported,
    fn() => $presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),
      hud: new BattleHudSnapshot(message: 'Command'), reducedMotion: false));
  expect($playback->presentationFailure)->not->toBeNull()->and($hits)->toBe(0)
    ->and($enemies[0]->stats->currentHp)->toBe(100)->and($canvas->images)->not->toBeEmpty();
  if ($supported) { expect($canvas->groups[0]->x)->toBe(0.0); }
  else { expect($canvas->groups)->toBe([]); }
})->with([false, true]);

it('moves only the selected battler by exact logical pixels and its attached effect by the same amount', function (float $amount) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('rigid',
    ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [
      ['id' => 'motion', 'type' => 'battler-motion', 'anchor' => 'target', 'keyframes' => [
        ['frame' => 0, 'payload' => ['x' => 0, 'y' => 0]],
        ['frame' => 1, 'duration' => 2, 'payload' => ['x' => $amount, 'y' => 5.5]]]],
      ['id' => 'glow', 'type' => 'image', 'asset' => 'test-sprite.png', 'anchor' => 'target',
        'attachment' => 'ground', 'keyframes' => [['frame' => 0, 'duration' => 3]]]]], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]],
    BattlePoseRole::ATTACK, $catalog, $this->root);
  $sample = fn(int $tick) => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => true, fn() => $preview->getFrameAtIndex($plan->phases['target']['start'] + $tick));
  $neutral = $sample(0); $moved = $sample(5);
  $before = graphicalCombatantImage($neutral->canvas, $enemies[0]);
  $after = graphicalCombatantImage($moved->canvas, $enemies[0]);
  expect($moved->diagnostics)->toBe([])->and($neutral->diagnostics)->toBe([])
    ->and($after->destination->x - $before->destination->x)->toEqualWithDelta($amount, .000001)
    ->and($after->destination->y - $before->destination->y)->toBe(5.5)
    ->and($after->destination->width)->toBe($before->destination->width)
    ->and($after->destination->height)->toBe($before->destination->height)->and($after->sourceRect)->toEqual($before->sourceRect);
  foreach ([$hero, $enemies[1]] as $fixed) {
    expect(graphicalCombatantImage($moved->canvas, $fixed)->destination)->toEqual(graphicalCombatantImage($neutral->canvas, $fixed)->destination);
  }
  $glow = static fn($canvas) => array_find($canvas->images, static fn($image) => str_contains($image->id, 'target-glow'));
  expect($glow($moved->canvas)->destination->x - $glow($neutral->canvas)->destination->x)->toEqualWithDelta($amount, .000001)
    ->and($glow($moved->canvas)->destination->y - $glow($neutral->canvas)->destination->y)->toBe(5.5)
    ->and($sample(0)->canvas->toArray())->toBe($neutral->canvas->toArray())
    ->and($enemies[0]->stats->currentHp)->toBe(100)->and($hero->stats->currentHp)->toBe(100);
})->with([10.0,-10.0,10.25]);

it('clips battler motion at the viewport without clamping or invalidating hit tint', function (float $dx, float $dy) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $base = graphicalCombatantImage($presentation->frame(), $enemies[0]);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('edge',
    ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [
      ['id' => 'motion', 'type' => 'battler-motion', 'anchor' => 'target',
        'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => ['x' => $dx, 'y' => $dy]]]],
      ['id' => 'flash', 'type' => 'flash', 'anchor' => 'target', 'keyframes' => [
        ['frame' => 0, 'duration' => 3, 'payload' => ['color' => 'white', 'strength' => .3]]]]]], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK, $catalog, $this->root);
  $frame = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string $cap): bool => true,
    fn() => $preview->getFrameAtIndex($plan->phases['target']['start']));
  expect($frame->diagnostics)->toBe([]);
  $body = graphicalCombatantImage($frame->canvas, $enemies[0]);
  $x = $base->destination->x + $dx; $y = $base->destination->y + $dy;
  $outside = $x >= 1350 || $y >= 720 || $x + $base->destination->width <= 0 || $y + $base->destination->height <= 0;
  if ($outside) { expect($body)->toBeNull(); }
  else {
    expect($body->destination->x)->toBe($x)->and($body->destination->y)->toBe($y)
      ->and($body->sourceRect)->toEqual($base->sourceRect)->and($body->destination->width)->toBe($base->destination->width);
    $body->assertWithin(1350,720);
  }
  expect(CanvasImagePreflight::inspect($frame->canvas->images, $this->root, $frame->canvas->composites)['sources'])->not->toBeEmpty();
})->with([[-350.0,0.0],[900.0,0.0],[0.0,-450.0],[0.0,250.0],[-1000.0,0.0],[2000.0,0.0],[0.0,-1000.0],[0.0,1000.0]]);

it('lets an authored neutral sample replace damage recoil while preserving separately authored shake', function (bool $shake) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $base = graphicalCombatantImage($presentation->frame(), $enemies[0]);
  $tracks = [['id' => 'motion', 'type' => 'battler-motion', 'anchor' => 'target', 'keyframes' => [
    ['frame' => 0, 'duration' => 6, 'payload' => ['x' => 0, 'y' => 0]]]]];
  if ($shake) { $tracks[] = ['id' => 'shake', 'type' => 'shake', 'anchor' => 'target',
    'keyframes' => [['frame' => 0, 'duration' => 6, 'payload' => ['amplitude' => 1]]]]; }
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('zero',
    ['fps' => 24, 'lengthFrames' => 6, 'tracks' => $tracks], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $playback->begin(); $playback->setReaction($enemies[0], BattlePoseRole::DAMAGE, $plan->phases['target']['start']);
  $playback->update(($plan->phases['target']['start'] + 5) / 120);
  expect(abs($playback->getRecoilFraction($enemies[0], false)))->toBeGreaterThan(.001);
  $draw = fn(bool $reduced = false) => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => true, fn() => $presentation->frame(
      new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback), reducedMotion: $reduced));
  $image = graphicalCombatantImage($draw(), $enemies[0]);
  expect($image->destination->x - $base->destination->x)->toEqualWithDelta(
    $playback->getShakeFraction($enemies[0], false) * $presentation->getSlot($enemies[0])->width, .000001);
  $frame = $playback->session->currentFrame; $playback->pause(); $playback->update(10);
  expect(graphicalCombatantImage($draw(), $enemies[0])->destination)->toEqual($image->destination)
    ->and($playback->session->currentFrame)->toBe($frame)
    ->and(graphicalCombatantImage($draw(true), $enemies[0])->destination)->toEqual($base->destination);
  $playback->resume(); $playback->cancel();
  expect(graphicalCombatantImage($draw(), $enemies[0])->destination)->toEqual($base->destination);
})->with([false,true]);

it('applies field and battler displacement once and carries shadows with their own ground points', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: new BattleCanvasLayout(1350,720,skin: $catalog->ui->skin, partySlots: $catalog->ui->partySlots,
      feedbackArea: $catalog->ui->feedbackArea, shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(PresentationColor::rgb(0,0,0))),
    defaultArena: $catalog->defaultArena);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('combined',
    ['fps' => 24,'lengthFrames' => 3,'tracks' => [
      ['id' => 'field','type' => 'field-motion','keyframes' => [['frame' => 0,'duration' => 3,'payload' => ['x' => -7,'y' => 2,'scale' => 1.02]]]],
      ['id' => 'body','type' => 'battler-motion','anchor' => 'target','keyframes' => [
        ['frame' => 0,'payload' => ['x' => 0,'y' => 0]],['frame' => 1,'duration' => 2,'payload' => ['x' => 10,'y' => 0]]]]]],forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target: $effect);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle,$plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,$catalog,$this->root);
  $get = fn(int $tick) => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string $cap): bool => true,
    fn() => $preview->getFrameAtIndex($plan->phases['target']['start']+$tick));
  $neutral=$get(0);$moved=$get(5);
  expect($moved->diagnostics)->toBe([])->and($neutral->diagnostics)->toBe([])
    ->and($moved->canvas->groups)->toHaveCount(1)->and($moved->canvas->groups[0]->x)->toBe(-7.0);
  $before=$neutral->canvas->groups[0]->canvas;$after=$moved->canvas->groups[0]->canvas;
  expect(graphicalCombatantImage($after,$enemies[0])->destination->x-graphicalCombatantImage($before,$enemies[0])->destination->x)->toBe(10.0);
  $id='contact-'.spl_object_id($enemies[0]);
  $shadow=static fn($canvas)=>array_find($canvas->composites,static fn($c)=>$c->id===$id);
  expect($shadow($after)->destination->x-$shadow($before)->destination->x)->toBe(10.0)
    ->and($shadow($after)->destination->y)->toBe($shadow($before)->destination->y);
});

it('reports unsupported authored motion explicitly and keeps the ordinary battle visible', function () {
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture();
  $effect=(new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('unsupported',
    ['fps'=>24,'lengthFrames'=>3,'tracks'=>[['id'=>'body','type'=>'battler-motion','anchor'=>'target',
      'keyframes'=>[['frame'=>0,'duration'=>3,'payload'=>['x'=>10,'y'=>0]]]]]],forBattle:true);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);
  $preview=new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle,$plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,$catalog,$this->root);
  $frame=\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap):bool=>$cap!==RendererSessionConfig::CANVAS_IMAGE_ROTATION,
    fn()=>$preview->getFrameAtIndex($plan->phases['target']['start']));
  expect(implode(' ', $frame->diagnostics))->toContain('full-source battler motion')
    ->and(graphicalCombatantImage($frame->canvas,$enemies[0]))->not->toBeNull()
    ->and($enemies[0]->stats->currentHp)->toBe(100);
});

it('retains aquatic surface treatment independently of the viewport clip during motion', function (float $elevation, bool $fade) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, enemyGrounding: ['Twin' =>
      new \Ichiloto\Engine\Battle\Presentation\BattlerGrounding(elevation: $elevation,
        contact: \Ichiloto\Engine\Battle\Presentation\BattlerContact::RIPPLE)]);
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('water',
    ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [['id' => 'body', 'type' => 'battler-motion', 'anchor' => 'target',
      'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => ['x' => -350, 'y' => 0]]]]]], forBattle: true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK, static fn() => null, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $frame = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string $cap): bool => true,
    fn() => $presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback), bottomFade: $fade));
  $image = graphicalCombatantImage($frame, $enemies[0]);
  expect($playback->presentationFailure)->toBeNull()->and($image)->not->toBeNull();
  $image->assertWithin(1350,720);
  if ($elevation < 0 && $fade) { expect($image->bottomFade)->not->toBeNull(); }
  else { expect($image->bottomFade)->toBeNull(); }
})->with([-.25, 0.0, .25])->with([false, true]);


it('owns an asset snapshot for direct battle composition and releases it after failure', function (bool $fail) {
  [$battle, $catalog] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  expect($presentation)->not->toBeNull();
  $snapshot = new ReflectionProperty(PngAssetPreflight::class, 'snapshot');
  $observed = [];
  $compose = function () use ($snapshot, &$observed, $fail, $presentation) {
    return \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static function (string $capability) use ($snapshot, &$observed, $fail): bool {
      $observed[] = $snapshot->getValue() !== null;
      if ($fail) { throw new LogicException('Composition interrupted.'); }
      return false;
    }, fn() => $presentation->frame());
  };
  if ($fail) { expect($compose)->toThrow(LogicException::class, 'Composition interrupted.'); }
  else { expect($compose())->toBeInstanceOf(PresentationCanvas::class); }
  expect($observed)->not->toBe([])->not->toContain(false)
    ->and($snapshot->getValue())->toBeNull();
})->with([false, true]);



it('renders a captured ground span through the live field and releases it without changing combat', function (bool $reduced, bool $textureStrip, bool $legacy, bool $compositing, float $bindingScale) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $effect = (new EffectTimelineLibrary($this->root))->compile('ground-span-live', [
    'fps' => 24, 'lengthFrames' => 24, 'targetCaptureFrame' => 0, 'restFrame' => 0,
    'effectTiming' => ['mode' => 'frame', 'frame' => 4],
    'tracks' => [['id' => 'ground', 'type' => 'image', 'asset' => 'test-sprite.png', 'presentation' => 'graphical',
      'anchor' => 'target-group', 'attachment' => 'ground', 'anchorLifetime' => 'target-capture', 'fit' => 'contain',
      'pivot' => ['x' => .9, 'y' => .5], 'groundSpan' => ['tip' => ['x' => .1, 'y' => .5]],
      'keyframes' => [['frame' => 0, 'duration' => 24]]]],
  ], true);
  $plan = new BattleCommandTimeline(new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect, targetScale: $bindingScale);
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    function () use (&$hits) { $hits++; }, static fn() => null);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $field = graphicalBattleScene($battle, $presentation)->ui->fieldWindow;
  $field->setCommandPlayback($playback); $presentation->bindCommandPosePoints($playback, $reduced, 0);
  if ($legacy) {
    $bounds = $grounds = [];
    foreach ($enemies as $i => $enemy) {
      $id = spl_object_id($enemy); $bounds[$id] = new \Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle(10 + $i * 40, 20, 20, 40);
      $grounds[$id] = new \Ichiloto\Engine\Core\Vector2(20 + $i * 40, 60);
    }
    $group = \Ichiloto\Engine\Battle\Presentation\BattleEffectTargetGroup::collectTargets($enemies, $bounds, $grounds);
    $playback->bindTargetGroupCapture(static fn() => $group);
  }
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $frame = $presentation->frame($field, reducedMotion: $reduced, textureStrip: $textureStrip, compositing: $compositing);
  $find = static fn($canvas) => array_find($canvas->composites, static fn($c): bool => $c->operations[0]->textureStrip !== null);
  $span = $find($frame);
  if (!$textureStrip || !$compositing || $legacy || $bindingScale !== 1.0) {
    expect($span)->toBeNull()->and($playback->presentationFailure)->not->toBeNull();
  } else {
    $snapshot = $playback->getCapturedAnchorSnapshot('snapshot');
    $start = $snapshot->getCasterGround(); $end = $snapshot->getGroundSpanEndpoint();
    expect($span)->not->toBeNull()->and($playback->presentationFailure)->toBeNull()->and($hits)->toBe(0);
    $geometry = $span->operations[0]->textureStrip;
    [$rearX, $rearY] = $geometry->getSourcePoint($start->x - $span->destination->x, $start->y - $span->destination->y);
    [$tipX, $tipY] = $geometry->getSourcePoint($end->x - $span->destination->x, $end->y - $span->destination->y);
    expect($rearX)->toEqualWithDelta(.9, 1e-9)->and($rearY)->toEqualWithDelta(.5, 1e-9)
      ->and($tipX)->toEqualWithDelta(.1, 1e-9)->and($tipY)->toEqualWithDelta(.5, 1e-9);
    $playback->pause(); $playback->update(1); $playback->resume();
    expect($find($presentation->frame($field, reducedMotion: $reduced, textureStrip: true))->toArray())->toEqual($span->toArray());
  }
  $playback->update(.25); expect($hits)->toBe(1);
  $playback->cancel();
  expect($playback->getCapturedAnchorSnapshot('snapshot'))->toBeNull()
    ->and($find($presentation->frame($field, reducedMotion: $reduced, textureStrip: true)))->toBeNull()
    ->and($hits)->toBe(1);
})->with([false, true], [[true, false, true, 1.0], [false, false, true, 1.0], [true, true, true, 1.0], [true, false, false, 1.0], [true, false, true, 2.0]]);



it('composes authored field colour by source while preserving feedback UI and command outcomes',function(bool $motion,bool $reduced){
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture(true);
  $presentation=GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);
  $black=['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[0,0,0]];
  $white=['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[1,1,1]];
  $palette=['field'=>['matrix'=>[[-1,0,0],[0,-1,0],[0,0,-1]],'offset'=>[1,1,1]],'battlers'=>$black,'effects'=>[['track'=>'chosen','transform'=>$white]]];
  $tracks=[['id'=>'palette','type'=>'field-color','motion'=>'all','keyframes'=>[
    ['frame'=>0,'duration'=>3,'payload'=>$palette],['frame'=>3,'duration'=>2,'payload'=>['field'=>null,'battlers'=>null,'effects'=>[]]],
    ['frame'=>6,'duration'=>2,'payload'=>$palette]]],
    ['id'=>'chosen','type'=>'image','presentation'=>'graphical','asset'=>'test-sprite.png','anchor'=>'target','motion'=>'all','keyframes'=>[['frame'=>0,'duration'=>12]]],
    ['id'=>'original','type'=>'image','presentation'=>'graphical','asset'=>'test-sprite.png','anchor'=>'target','motion'=>'all','keyframes'=>[['frame'=>0,'duration'=>12]]]];
  if($motion){$tracks[]=['id'=>'motion','type'=>'field-motion','motion'=>'all','keyframes'=>[['frame'=>0,'duration'=>12,'payload'=>['x'=>-7.25,'y'=>2.5,'scale'=>1.02]]]];}
  $effect=(new EffectTimelineLibrary($this->root))->compile('palette',['fps'=>24,'lengthFrames'=>12,'tracks'=>$tracks],true);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);$hits=0;
  $playback=new BattleCommandPlayback($plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,function()use(&$hits){$hits++;},static fn()=>null);
  $playback->begin();$playback->update($plan->phases['target']['start']/120);
  $state=new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback,selected:[$enemies[0]],queued:[$enemies[0]]);
  $hud=new BattleHudSnapshot(message:'Command');$draw=fn()=>\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string$cap):bool=>true,fn()=>$presentation->frame($state,hud:$hud,now:1,reducedMotion:$reduced));
  $moves=$motion&&!$reduced;
  $frame=$draw();$field=$moves?$frame->groups[0]->canvas:$frame;$byId=[];
  foreach($field->groups as$group){foreach($group->canvas->images as$image){$byId[$image->id]=[$image,$group->colorTransform];}}
  expect($playback->presentationFailure)->toBeNull()->and($byId['arena'][1]->transformRgb(.2,.3,.4))->toBe([.8,.7,.6])
    ->and($byId['combatant-'.spl_object_id($hero)][1]->transformRgb(.2,.3,.4))->toBe([0.0,0.0,0.0]);
  $chosen=array_find(array_keys($byId),fn($id)=>str_contains($id,'target-chosen'));
  $original=array_find(array_keys($byId),fn($id)=>str_contains($id,'target-original'));
  expect($byId[$chosen][1]->transformRgb(.2,.3,.4))->toBe([1.0,1.0,1.0])->and($byId[$original][1])->toBeNull()->and($hits)->toBe(0);
  $hudBefore=[];foreach(\Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasFrameBudget::getCanvases([$frame])as$node){
    foreach($node->images as$image){if(str_starts_with($image->id,'hud-')){$hudBefore[$image->id]=$image->toArray();}}
  }
  expect($hudBefore)->not->toBeEmpty();
  $playback->pause();$playback->update(1);expect($draw()->toArray())->toBe($frame->toArray());$playback->resume();
  $playback->update(15/120);$neutral=$draw();$local=$moves?$neutral->groups[0]->canvas:$neutral;
  expect($local->groups)->toBe([]);$hudAfter=[];foreach(\Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasFrameBudget::getCanvases([$neutral])as$node){
    foreach($node->images as$image){if(str_starts_with($image->id,'hud-')){$hudAfter[$image->id]=$image->toArray();}}
  }expect($hudAfter)->toBe($hudBefore);
  $playback->update(100);expect($hits)->toBe(1)->and($draw()->groups)->toBe([])->and($hero->stats->currentHp)->toBe(100);
})->with([false,true])->with([false,true]);


it('reports missing field colour capabilities while keeping the base battle and outcome',function(string$missing){
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture(true);$presentation=GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);
  $effect=(new EffectTimelineLibrary($this->root))->compile('colour',['fps'=>24,'lengthFrames'=>3,'tracks'=>[
    ['id'=>'palette','type'=>'field-color','keyframes'=>[['frame'=>0,'duration'=>3,'payload'=>[
      'field'=>['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[0,0,0]],'battlers'=>null,'effects'=>[]]]]]]],true);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);$hits=0;
  $playback=new BattleCommandPlayback($plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,function()use(&$hits){$hits++;},static fn()=>null);
  $playback->begin();$playback->update($plan->phases['target']['start']/120);
  $frame=\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(fn(string$cap):bool=>$cap!==$missing,
    fn()=>$presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),hud:new BattleHudSnapshot(message:'Command'),now:1,reducedMotion:false));
  expect($frame->groups)->toBe([])->and(array_column($frame->images,'id'))->toContain('arena','combatant-'.spl_object_id($hero))
    ->and($playback->presentationFailure?->getMessage())->toContain($missing);
  $playback->update(100);expect($hits)->toBe(1)->and($hero->stats->currentHp)->toBe(100);
})->with([RendererSessionConfig::CANVAS_GROUPS,RendererSessionConfig::CANVAS_GROUP_COLOR,RendererSessionConfig::CANVAS_REGION_BUDGET]);

it('treats only the selected cinematic-stage track while cover and live announcement keep their colours',function(bool$reduced){
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture(true);$presentation=GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);
  $white=['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[1,1,1]];
  $source=['fps'=>24,'lengthFrames'=>12,'restFrame'=>3,'stage'=>[
    'canvas'=>['width'=>1350,'height'=>720],'startFrame'=>0,'restoreFrame'=>9,
    'subjects'=>[['id'=>'visitor','position'=>['x'=>675,'y'=>500],'size'=>['width'=>120,'height'=>180],'attachments'=>[]]],
    'background'=>'#203040','camera'=>[['id'=>'initial','frame'=>0,'focus'=>['x'=>675,'y'=>360],'zoom'=>1,'easing'=>'hold']],
    'covers'=>[['id'=>'cover','frame'=>0,'color'=>'white','opacity'=>.25,'easing'=>'hold'],['id'=>'clear','frame'=>11,'color'=>'white','opacity'=>0]]],
    'tracks'=>[['id'=>'visitor','type'=>'image','asset'=>'test-sprite.png','anchor'=>'stage','placement'=>['subject'=>'visitor'],
      'keyframes'=>[['frame'=>0,'duration'=>9]]],['id'=>'palette','type'=>'field-color','motion'=>'all','keyframes'=>[
        ['frame'=>0,'duration'=>9,'payload'=>['field'=>$white,'battlers'=>$white,'effects'=>[['track'=>'visitor','transform'=>$white]]]]]]]];
  $definition=\Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneDefinition::fromArrays(['id'=>'stage-colour','name'=>'Stage'],$source);
  $compiled=(new \Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneCompiler(assetRoot:$this->root))->compile($definition);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$compiled);
  $playback=new BattleCommandPlayback($plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,static fn()=>null,static fn()=>null);
  $playback->begin();$playback->update($plan->phases['target']['start']/120);
  $frame=\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string$cap):bool=>true,
    fn()=>$presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),hud:new BattleHudSnapshot(message:'Command'),now:1,reducedMotion:$reduced));
  expect($playback->presentationFailure)->toBeNull();$seen=[];
  foreach($frame->groups as$group){foreach($group->canvas->images as$image){$seen[$image->id]=$group->colorTransform;}
    foreach($group->canvas->composites as$surface){expect($group->colorTransform)->toBeNull();}}
  expect($seen['cinematic-stage-visitor']->transformRgb(.2,.3,.4))->toBe([1.0,1.0,1.0])
    ->and(array_any($frame->textLayers,fn($t)=>array_any($t->runs,fn($r)=>str_contains($r->text,'Command'))))->toBeTrue();
})->with([false,true]);


it('diagnoses a split body-marker colour association before emitting an unsupported path',function(){
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture();$presentation=GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);
  $effect=(new EffectTimelineLibrary($this->root))->compile('colour-marker',['fps'=>24,'lengthFrames'=>3,'tracks'=>[
    ['id'=>'palette','type'=>'field-color','keyframes'=>[['frame'=>0,'duration'=>3,'payload'=>[
      'field'=>null,'battlers'=>['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[0,0,0]],'effects'=>[]]]]],
    ['id'=>'original','type'=>'image','asset'=>'test-sprite.png','anchor'=>'target','keyframes'=>[['frame'=>0,'duration'=>3]]]]],true);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);
  $playback=new BattleCommandPlayback($plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,static fn()=>null,static fn()=>null);
  $playback->begin();$playback->update($plan->phases['target']['start']/120);
  $frame=\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(fn(string$cap):bool=>$cap!==RendererSessionConfig::CANVAS_INDICATOR_IMAGE_PATH,
    fn()=>$presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback,selected:[$enemies[0]]),now:1,reducedMotion:false));
  expect($frame->groups)->toBe([])->and($frame->indicators)->toHaveCount(1)
    ->and($playback->presentationFailure?->getMessage())->toContain(RendererSessionConfig::CANVAS_INDICATOR_IMAGE_PATH);
});



it('combines upright captured geometry palette ownership field motion and pure reverse previews',function(bool$enemyCaster,bool$reduced,bool$motion){
  [$battle,$catalog,$hero,$enemies]=graphicalBattleFixture(true);
  $actor=$enemyCaster?$enemies[0]:$hero;$targets=$enemyCaster?[$hero]:$enemies;
  $white=['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[1,1,1]];
  $tracks=[['id'=>'ground','type'=>'image','asset'=>'test-sprite.png','presentation'=>'graphical',
    'anchor'=>'target-group','attachment'=>'ground','anchorLifetime'=>'target-capture','fit'=>'contain',
    'pivot'=>['x'=>.9,'y'=>.5],'groundSpan'=>['tip'=>['x'=>.1,'y'=>.5],'orientation'=>'upright'],
    'keyframes'=>[['frame'=>0,'duration'=>24]]],
    ['id'=>'palette','type'=>'field-color','motion'=>'all','keyframes'=>[['frame'=>0,'duration'=>24,'payload'=>[
      'field'=>['matrix'=>[[-1,0,0],[0,-1,0],[0,0,-1]],'offset'=>[1,1,1]],
      'battlers'=>['matrix'=>[[0,0,0],[0,0,0],[0,0,0]],'offset'=>[0,0,0]],
      'effects'=>[['track'=>'ground','transform'=>$white]]]]]]];
  if($motion){$tracks[]=['id'=>'motion','type'=>'field-motion','keyframes'=>[['frame'=>0,'duration'=>24,'payload'=>['x'=>-4.25,'y'=>1.5,'scale'=>1.01]]]];}
  $effect=(new EffectTimelineLibrary($this->root))->compile('combined-presentation',['fps'=>24,'lengthFrames'=>24,
    'targetCaptureFrame'=>0,'restFrame'=>0,'effectTiming'=>['mode'=>'frame','frame'=>4],'tracks'=>$tracks],true);
  $plan=new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);$hits=0;
  $playback=new BattleCommandPlayback($plan,$actor,$targets,BattlePoseRole::ATTACK,function()use(&$hits){$hits++;},static fn()=>null);
  $presentation=GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);$presentation->bindCommandPosePoints($playback,$reduced,0);
  $playback->begin();$playback->update($plan->phases['target']['start']/120);
  $state=new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback,selected:$targets);
  $draw=fn()=>\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string$cap):bool=>true,
    fn()=>$presentation->frame($state,hud:new BattleHudSnapshot(message:'Command'),now:1,reducedMotion:$reduced,textureStrip:true));
  $find=static function(PresentationCanvas$canvas):array{
    $found=[];foreach(\Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasFrameBudget::getCanvases([$canvas])as$node){
      foreach($node->groups as$group){foreach($group->canvas->composites as$surface){
        if($surface->operations[0]->textureStrip!==null){$found[]=[$surface,$group->colorTransform];}
      }}
    }return $found;
  };
  $frame=$draw();$found=$find($frame);expect($found)->toHaveCount(1)->and($playback->presentationFailure)->toBeNull()->and($hits)->toBe(0);
  [$span,$treatment]=$found[0];expect($treatment->transformRgb(.2,.3,.4))->toBe([1.0,1.0,1.0]);
  $operation=$span->operations[0];$snapshot=$playback->getCapturedAnchorSnapshot('snapshot');
  foreach([[$snapshot->getCasterGround(),.9],[$snapshot->getGroundSpanEndpoint(),.1]]as[$point,$expected]){
    [$u,$v]=$operation->textureStrip->getSourcePoint($point->x-$span->destination->x,$point->y-$span->destination->y);
    expect($operation->data['flipX']?1-$u:$u)->toEqualWithDelta($expected,1e-9)->and($v)->toEqualWithDelta(.5,1e-9);
  }
  expect($operation->data['flipX'])->toBe($enemyCaster)->and($operation->data['flipY'])->toBeFalse();
  if($motion&&!$reduced){expect($frame->groups[0]->id)->toBe('battlefield')->and($frame->groups[0]->x)->toBe(-4.25);}
  $playback->pause();$playback->update(1);expect($find($draw())[0][0]->toArray())->toBe($span->toArray());$playback->resume();
  $preview=new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle,$plan,$actor,$targets,BattlePoseRole::ATTACK,$catalog,$this->root);
  foreach([5,0,3,0]as$offset){$sample=\Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(static fn(string$cap):bool=>true,
    fn()=>$preview->getFrameAtIndex($plan->phases['target']['start']+$offset,$reduced,textureStrip:true,compositing:true));
    expect($sample->diagnostics)->toBe([])->and($find($sample->canvas))->toHaveCount(1)->and($hits)->toBe(0);
  }
  $playback->update(.25);expect($hits)->toBe(1);$playback->cancel();
  expect($playback->getCapturedAnchorSnapshot('snapshot'))->toBeNull()->and($find($draw()))->toBe([])
    ->and($draw()->groups)->toBe([])->and($hits)->toBe(1)->and($hero->stats->currentHp)->toBe(100);
})->with([false,true])->with([false,true])->with([false,true]);


it('honours authored flash strength and neutral holds for every graphical anchor', function (string $anchor, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $bodies = $bounds = [];
  foreach ([$hero, ...$enemies] as $subject) {
    $image = graphicalCombatantImage($presentation->frame(), $subject);
    $bodies[spl_object_id($subject)] = $image;
    $bounds[spl_object_id($subject)] = $image->destination;
  }
  // Out-of-order seeks exercise held samples without outcome dispatch or accumulated tints.
  foreach ([.35, 0, 1, null, .35] as $authored) {
    $payload = ['anchor' => $anchor, 'color' => 'white'];
    if ($authored !== null) { $payload['strength'] = $authored; }
    $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('strength',
      ['fps' => 24, 'lengthFrames' => 3, 'tracks' => [['id' => 'pulse', 'type' => 'flash', 'anchor' => $anchor,
        'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => $payload]]]]], forBattle: true);
    $outcomes = 0;
    $playback = new BattleCommandPlayback(new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect),
      $hero, [$enemies[0]], BattlePoseRole::MAGIC, function () use (&$outcomes): void { $outcomes++; }, static fn() => null);
    $playback->session->seek($playback->plan->phases['target']['start']);
    $frame = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleEffects::compose($playback, $catalog->ui,
      $bounds, $this->root, $reduced, $bodies);
    $strength = (float)($authored ?? .22);
    expect($playback->presentationFailure)->toBeNull()->and($outcomes)->toBe(0);
    if ($reduced || $strength == 0) {
      expect($frame->composites)->toBeEmpty()->and($frame->textLayers)->toBeEmpty();
      continue;
    }
    if ($anchor === 'screen') {
      expect($frame->composites)->toBeEmpty()->and($frame->textLayers)->not->toBeEmpty();
      foreach ($frame->textLayers as $wash) { expect($wash->opacity)->toBe($strength); }
    } else {
      expect($frame->textLayers)->toBeEmpty()->and($frame->composites)->toHaveCount(1);
      $subject = $anchor === 'caster' ? $hero : $enemies[0];
      $tint = $frame->composites[0];
      expect($tint->operations)->toHaveCount(1)->and($tint->operations[0]->data['opacity'])->toBe($strength)
        ->and($tint->destination)->toEqual($bodies[spl_object_id($subject)]->destination)
        ->and($tint->operations[0]->data['masks'][0]['type'])->toBe('image_alpha');
    }
  }
})->with(['caster', 'target', 'screen'])->with([false, true]);


it('owns selected reaction tint through neutral hidden and released holds without changing outcomes', function (string $anchor, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $subject = $anchor === 'caster' ? $hero : $enemies[0]; $other = $anchor === 'caster' ? $enemies[0] : $hero;
  $image = graphicalCombatantImage($presentation->frame(), $subject);
  $otherImage = graphicalCombatantImage($presentation->frame(), $other);
  $bounds = [spl_object_id($subject) => $image->destination, spl_object_id($other) => $otherImage->destination];
  $white = ['kind' => 'rgb', 'r' => 255, 'g' => 255, 'b' => 255];
  $keys = [];
  foreach ([.8,.35,0.0] as $at => $strength) { $keys[] = ['frame' => $at, 'payload' => ['color' => $white, 'strength' => $strength]]; }
  $keys[] = ['frame' => 3, 'visible' => false, 'payload' => ['color' => $white, 'strength' => 0.0]];
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('owned-tint',
    ['fps' => 24, 'lengthFrames' => 6, 'tracks' => [['id' => 'body-treatment', 'type' => 'battler-tint',
      'anchor' => $anchor, 'keyframes' => $keys]]], forBattle: true);
  $outcomes = 0;
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect),
    $hero, [$enemies[0]], BattlePoseRole::MAGIC, function () use (&$outcomes): void { $outcomes++; }, static fn() => null);
  $playback->setReaction($subject, BattlePoseRole::DAMAGE); $playback->setReaction($other, BattlePoseRole::HEAL);
  $originalFrame = $playback->session->currentFrame;
  foreach ([2,0,1,4,3,2,0] as $tick) {
    $sampleOutcomes = 0;
    $sample = new BattleCommandPlayback($playback->plan, $hero, [$enemies[0]], BattlePoseRole::MAGIC,
      function () use (&$sampleOutcomes): void { $sampleOutcomes++; }, static fn() => null);
    $sample->setReaction($subject, BattlePoseRole::DAMAGE); $sample->setReaction($other, BattlePoseRole::HEAL);
    $sample->update(($playback->plan->phases['target']['start'] + $tick * 5) / BattleCommandTimeline::FPS);
    $beforeOutcomes = $sampleOutcomes;
    $frame = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleEffects::compose($sample, $catalog->ui, $bounds,
      $this->root, $reduced, [spl_object_id($subject) => $image]);
    $expected = $reduced ? 0.0 : ([.8,.35,0.0,.16,.16][$tick]);
    expect($sample->presentationFailure)->toBeNull()->and($frame->textLayers)->toBeEmpty()
      ->and($frame->composites)->toHaveCount($expected === 0.0 ? 0 : 1)
      ->and($sample->getPoseRole($subject))->toBe(BattlePoseRole::DAMAGE);
    if ($expected > 0) { expect($frame->composites[0]->operations)->toHaveCount(1)
      ->and($frame->composites[0]->operations[0]->data['opacity'])->toBe($expected); }
    $bystander = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleEffects::compose($sample, $catalog->ui, $bounds,
      $this->root, $reduced, [spl_object_id($other) => $otherImage]);
    expect($bystander->composites)->toHaveCount($reduced ? 0 : 1);
    if (!$reduced) { expect($bystander->composites[0]->operations[0]->data['opacity'])->toBe(.16); }
    expect($sampleOutcomes)->toBe($beforeOutcomes)->toBeLessThanOrEqual(1)
      ->and($playback->session->currentFrame)->toBe($originalFrame)->and($outcomes)->toBe(0)
      ->and($hero->stats->currentHp)->toBe(100)->and($enemies[0]->stats->currentHp)->toBe(100);
  }
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $playback->plan, $hero, [$enemies[0]], BattlePoseRole::MAGIC, $catalog, $this->root);
  $inspect = fn(int $tick) => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => true, fn() => $preview->getFrameAtIndex($playback->plan->phases['target']['start'] + $tick * 5, $reduced));
  $first = $inspect(0); $inspect(2); $inspect(4);
  expect($inspect(0)->canvas->toArray())->toBe($first->canvas->toArray())->and($first->diagnostics)->toBe([])
    ->and($hero->stats->currentHp)->toBe(100)->and($enemies[0]->stats->currentHp)->toBe(100);
  $sample->cancel();
  $cancelled = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleEffects::compose($sample, $catalog->ui, $bounds,
    $this->root, false, [spl_object_id($subject) => $image]);
  expect($cancelled->composites)->toBeEmpty()->and($outcomes)->toBe(0);
})->with(['caster','target'])->with([false,true]);


it('diagnoses held tint owners whose different anchors resolve to one combatant', function () {
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $image = graphicalCombatantImage(GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame(), $hero);
  $tracks = [];
  foreach (['caster','target'] as $anchor) { $tracks[] = ['id'=>$anchor, 'type'=>'battler-tint', 'anchor'=>$anchor,
    'keyframes'=>[['frame'=>0,'duration'=>3,'payload'=>['color'=>['kind'=>'rgb','r'=>255,'g'=>255,'b'=>255],'strength'=>.5]]]]; }
  $effect = (new \Ichiloto\Engine\Animations\Timelines\EffectTimelineValidator($this->root))->compile('same-person',
    ['fps'=>24,'lengthFrames'=>3,'tracks'=>$tracks], forBattle:true);
  $playback = new BattleCommandPlayback(new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target:$effect),
    $hero, [$hero], BattlePoseRole::MAGIC, static fn()=>null,static fn()=>null);
  $playback->update($playback->plan->phases['target']['start']/BattleCommandTimeline::FPS);
  \Ichiloto\Engine\Battle\Presentation\GraphicalBattleEffects::compose($playback,$catalog->ui,
    [spl_object_id($hero)=>$image->destination],$this->root,false,[spl_object_id($hero)=>$image]);
  expect($playback->presentationFailure?->getMessage())->toContain('one authored battler tint');
});


/** Asymmetric synthetic art and a genuinely reversed formation, with no travel stand-in. */
function createGroundFacingFixture(bool $mirror): array
{
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $layout = $catalog->ui;
  if ($mirror) {
    $reflect = static fn($place) => new \Ichiloto\Engine\Battle\Presentation\BattleStageSlot(
      $layout->width - $place->x, $place->depth, $place->width, $place->height, $place->displayScale);
    $places = array_map(fn($enemy) => $reflect($battle->troop->getStagePlace($enemy)), $enemies);
    $battle = new BattleConfig($battle->party, new Troop('Reversed twins', $enemies, graphicalFormation: $places));
    $layout = new BattleCanvasLayout($layout->width, $layout->height,
      feedbackArea: $layout->feedbackArea, partySlots: array_map($reflect, $layout->partySlots));
  }
  $art = new BattlerArtwork('graphical-canvas/synthetic-143x181.png', 143, 181, 43, 181);
  $pose = new BattlerPose('test-sprite.png', frames: [0, 0, 0], fps: 10, loop: false,
    impactFrame: 1, pivotX: .3, attachmentPoints: [
      ['cell' => 0, 'name' => 'release', 'point' => ['x' => .85, 'y' => .4]],
    ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, ['Hero' => $art], ['Twin' => $art],
    ui: $layout, defaultArena: $catalog->defaultArena,
    actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])],
    enemyPoses: ['Twin' => new BattlePoseSet(['attack' => $pose])]);
  return [$battle, $catalog, $hero, $enemies, $pose];
}

it('faces stationary commands toward selected ground positions in both motion modes and release previews', function (bool $mirror, bool $reduced, bool $enemyActs) {
  [$battle, $catalog, $hero, $enemies, $pose] = createGroundFacingFixture($mirror);
  $actor = $enemyActs ? $enemies[0] : $hero;
  $targets = $enemyActs ? [$hero] : [$enemies[1], $enemies[0], $enemies[0]];
  $effect = (new EffectTimelineLibrary($this->root))->compile('stationary-release', [
    'fps' => 10, 'lengthFrames' => 10, 'restFrame' => 1, 'poseSyncFrame' => 2,
    'tracks' => [['id' => 'mark', 'type' => 'image', 'asset' => 'test-sprite.png',
      'anchor' => 'caster', 'attachmentPoint' => 'release', 'detachFrame' => 1,
      'facing' => 'west', 'toward' => 'opponents',
      'keyframes' => [['frame' => 0, 'duration' => 10]]]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 2]],
  ], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect,
    actionPoseOverride: $pose);
  expect($plan->travel)->toBeNull();
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $actor, $targets, BattlePoseRole::ATTACK,
    static function () use (&$hits) { ++$hits; }, static fn() => null);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $view->bindCommandPosePoints($playback, $reduced, 0); $playback->begin();
  $release = $plan->getCommandFrameForAuthoredFrame('target', 1);
  $playback->update($release / 120);
  $canvas = $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback), reducedMotion: $reduced);
  $image = graphicalCombatantImage($canvas, $actor);
  expect($image->flipX)->toBe($mirror)->and($hits)->toBe(0)->and($playback->presentationFailure?->getMessage())->toBeNull();
  $ward = array_find($canvas->images, static fn($drawing): bool => str_contains($drawing->id, 'target-mark'));
  expect($ward)->not->toBeNull()->and($ward->flipX)->toBe($enemyActs !== $mirror);
  $point = $pose->projectAttachmentPoints($image)['release'];
  $captured = $playback->getDetachedPosePoint('target-mark', $actor)['point'];
  expect($captured->x)->toEqualWithDelta($point->x, .000001)
    ->and($captured->y)->toEqualWithDelta($point->y, .000001)
    ->and($point->x)->toEqualWithDelta($image->destination->x + $image->destination->width * ($mirror ? .15 : .85), .000001);
  $art = $pose->getArtwork($this->root, 0, $reduced);
  $foot = $image->destination->x + $image->destination->width * ($mirror ? 1 - $art->pivotX / $art->width : $art->pivotX / $art->width);
  $sign = ($enemyActs ? 1 : -1) * ($mirror ? -1 : 1);
  $slot = $view->getSlot($actor);
  expect($foot)->toEqualWithDelta($slot->x + ($reduced ? 0 : $sign * $slot->width * .25 * $playback->getAdvanceFraction()), .000001);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $actor, $targets,
    BattlePoseRole::ATTACK, $catalog, $this->root);
  foreach ([$release + 12, $release, 0, $release] as $tick) {
    $sample = $preview->getFrameAtIndex($tick, $reduced);
    expect($sample->diagnostics)->toBe([])->and(graphicalCombatantImage($sample->canvas, $actor)->flipX)->toBe($mirror);
  }
  expect($actor->stats->currentHp)->toBe(100)->and($hits)->toBe(0);
  $playback->cancel();
  expect($playback->getDetachedPosePoint('target-mark', $actor))->toBeNull()
    ->and(graphicalCombatantImage($view->frame(), $actor)->flipX)->toBe($mirror);
})->with([false,true])->with([false,true])->with([false,true]);

it('resolves opponents-space recoil from real formation grounds without moving a bystander', function (bool $mirror, bool $reduced, string $anchor) {
  [$battle, $catalog, $hero, $enemies] = createGroundFacingFixture($mirror);
  $effect = (new EffectTimelineLibrary($this->root))->compile('relative-recoil', [
    'fps' => 24, 'lengthFrames' => 6, 'restFrame' => 0,
    'tracks' => [['id' => 'recoil', 'type' => 'battler-motion', 'anchor' => $anchor, 'space' => 'opponents',
      'keyframes' => [['frame' => 0, 'payload' => ['x' => 0, 'y' => 0]],
        ['frame' => 1, 'payload' => ['x' => -10, 'y' => 0]],
        ['frame' => 2, 'visible' => false, 'payload' => ['x' => 0, 'y' => 0]]]]],
  ], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero,
    [$enemies[0], $enemies[0]], BattlePoseRole::ATTACK, $catalog, $this->root);
  $sample = fn(int $frame) => \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => true,
    fn() => $preview->getFrameAtIndex($plan->getCommandFrameForAuthoredFrame('target', $frame), $reduced));
  $base = $sample(0); $moved = $sample(1);
  expect($base->diagnostics)->toBe([])->and($moved->diagnostics)->toBe([]);
  $subject = $anchor === 'caster' ? $hero : $enemies[0];
  $opposite = $anchor === 'caster' ? $enemies[0] : $hero;
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $sign = $view->getSlot($opposite)->x <=> $view->getSlot($subject)->x;
  $before = graphicalCombatantImage($base->canvas, $subject); $after = graphicalCombatantImage($moved->canvas, $subject);
  expect($after->destination->x - $before->destination->x)->toEqualWithDelta($reduced ? 0 : -10 * $sign, .000001)
    ->and($after->sourceRect)->toEqual($before->sourceRect)->and($after->flipX)->toBe($mirror)
    ->and($sample(0)->canvas->toArray())->toBe($base->canvas->toArray());
  foreach ([$enemies[1], $anchor === 'caster' ? $enemies[0] : $hero] as $fixed) {
    expect(graphicalCombatantImage($moved->canvas, $fixed)->destination)->toEqual(graphicalCombatantImage($base->canvas, $fixed)->destination);
  }
  expect($hero->stats->currentHp)->toBe(100)->and($enemies[0]->stats->currentHp)->toBe(100);
})->with([false,true])->with([false,true])->with(['caster','target']);


it('faces a selected ally independently of opponent direction and retains direction for self or no selection', function (bool $mirror, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = createGroundFacingFixture($mirror);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $actor = $enemies[1];
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1));
  foreach ([[$enemies[0], $enemies[0]], [$actor], []] as $targets) {
    $playback = new BattleCommandPlayback($plan, $actor, $targets, BattlePoseRole::ATTACK, static fn()=>null, static fn()=>null);
    $playback->begin();
    $image = graphicalCombatantImage($view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback), reducedMotion:$reduced), $actor);
    expect($image->flipX)->toBe($targets !== [] && $targets[0] !== $actor ? !$mirror : $mirror)
      ->and($playback->presentationFailure)->toBeNull();
    $playback->cancel();
    expect(graphicalCombatantImage($view->frame(reducedMotion:$reduced),$actor)->flipX)->toBe($mirror);
  }
})->with([false,true])->with([false,true]);

it('keeps planned travel facing in reduced motion and avoids reflecting an already mirrored body twice', function (bool $mirror, bool $reduced) {
  [$battle, $catalog, $hero, $enemies, $pose] = createGroundFacingFixture($mirror);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $route = $view->planActionTravel($hero, [$enemies[0]], new \Ichiloto\Engine\Battle\Actions\AttackAction('Contact'));
  expect($route->isPossible)->toBeTrue()->and($route->facingSign)->toBe($mirror ? 1 : -1);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), travel:$route);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle,$plan,$hero,[$enemies[0]],BattlePoseRole::ATTACK,$catalog,$this->root);
  foreach (['advance','target','return'] as $phase) {
    $tick = $plan->phases[$phase]['start'] + (int)floor($plan->phases[$phase]['length']/2);
    $sample = $preview->getFrameAtIndex($tick,$reduced);
    $body = graphicalCombatantImage($sample->canvas,$hero);
    expect($sample->diagnostics)->toBe([])->and($body->flipX)->toBe($mirror);
    if ($reduced) {
      // The action's authored pivot differs from the base drawing; compare the physical foot.
      $pivot = $body->asset === $pose->asset ? .3 : 43 / 143;
      $foot = $body->destination->x + $body->destination->width * ($mirror ? 1 - $pivot : $pivot);
      expect($foot)->toEqualWithDelta($view->getSlot($hero)->x,.000001);
    }
  }
  expect($hero->stats->currentHp)->toBe(100)->and($enemies[0]->stats->currentHp)->toBe(100);
})->with([false,true])->with([false,true]);

it('reports a formation requiring unavailable battler flips before emitting a wrong facing', function () {
  [$battle,$catalog] = createGroundFacingFixture(true);
  $view = GraphicalBattlePresentation::prepare($battle,$catalog,$this->root);
  expect(fn()=>$view->frame(imageFlips:false))->toThrow(RuntimeException::class,'cannot mirror a battler');
});


it('orients a whole target-group ward from its actual ground origin independent of selection order', function (bool $mirror, bool $reduced) {
  [$battle,$catalog,$hero,$enemies] = createGroundFacingFixture($mirror);
  $effect = (new EffectTimelineLibrary($this->root))->compile('formation-ward', [
    'fps'=>10,'lengthFrames'=>4,'restFrame'=>0,
    'tracks'=>[['id'=>'formation-ward','type'=>'image','asset'=>'test-sprite.png','anchor'=>'target-group',
      'facing'=>'west','toward'=>'opponents','keyframes'=>[['frame'=>0,'duration'=>4]]]],
  ],true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1),target:$effect);
  $previous = null;
  foreach ([[$enemies[0],$enemies[1]],[$enemies[1],$enemies[0],$enemies[1]]] as $targets) {
    $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle,$plan,$hero,$targets,BattlePoseRole::ATTACK,$catalog,$this->root);
    $sample = $preview->getFrameAtIndex($plan->phases['target']['start'],$reduced);
    $wards = array_values(array_filter($sample->canvas->images,static fn($image):bool=>str_contains($image->id,'formation-ward')));
    expect($sample->diagnostics)->toBe([])->and($wards)->toHaveCount(1)->and($wards[0]->flipX)->toBe(!$mirror);
    if ($previous !== null) { expect($wards[0]->toArray())->toBe($previous); }
    $previous = $wards[0]->toArray();
  }
})->with([false,true])->with([false,true]);


it('aims the captured horizontal exit and painted beam toward selected physical grounds in either formation', function (bool $mirror, bool $reduced) {
  [$battle, $catalog, $hero, $enemies, $pose] = createGroundFacingFixture($mirror);
  $effect = (new EffectTimelineLibrary($this->root))->compile('physical-horizontal-exit', [
    'fps' => 24, 'lengthFrames' => 10, 'restFrame' => 8, 'poseSyncFrame' => 2,
    'tracks' => [['id' => 'beam', 'type' => 'image', 'asset' => 'graphical-canvas/synthetic-320x180.png',
      'anchor' => 'caster', 'attachmentPoint' => 'release', 'detachFrame' => 1,
      'facing' => 'west', 'pivot' => ['x' => .9375, 'y' => .5],
      'flight' => ['mode' => 'beam', 'route' => 'straight', 'arrivalFrame' => 2,
        'tipX' => .0416667, 'fallback' => 'horizontal-exit'],
      'keyframes' => [['frame' => 2, 'duration' => 8]]]],
    'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 2]],
  ], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect,
    actionPoseOverride: $pose);
  $resolved = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function () use (&$resolved): void { ++$resolved; }, static fn() => null);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $view->bindCommandPosePoints($playback, $reduced, 0); $playback->begin();
  $tick = $plan->getCommandFrameForAuthoredFrame('target', 2);
  $playback->update($tick / BattleCommandTimeline::FPS);
  $draw = fn() => $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),
    reducedMotion: $reduced, imageRotation: true);
  $canvas = $draw();
  $capture = $playback->getDetachedPosePoint('target-beam', $hero);
  expect($playback->presentationFailure?->getMessage())->toBeNull()
    ->and($capture['fallback']?->value)->toBe('horizontal-exit')
    ->and($capture['path']->getPositionAtProgress(1))->toEqual(new Vector2($mirror ? 1351 : -1, $capture['point']->y))
    ->and($resolved)->toBe(1)->and($playback->targets)->toBe($enemies);
  $assertBeam = static function (PresentationCanvas $canvas) use ($capture, $mirror): void {
    $beam = array_find($canvas->images, static fn($image): bool => str_contains($image->id, 'target-beam'));
    expect($beam)->not->toBeNull()->and($beam->rotation ?? 0)->toBe(0);
    // Project original painted rear/tip through the actual clipped source rectangle and mirror.
    $project = static function (float $sourceX) use ($beam): float {
      $u = ($sourceX * 320 - $beam->sourceRect->x) / $beam->sourceRect->width;
      return $beam->destination->x + ($beam->flipX ? 1 - $u : $u) * $beam->destination->width;
    };
    $rear = $project(.9375); $tip = $project(.0416667);
    expect($rear)->toEqualWithDelta($capture['point']->x, 2.0)
      ->and($tip)->toEqualWithDelta($mirror ? 1351 : -1, 2.0)
      ->and($tip > $rear)->toBe($mirror);
  };
  $assertBeam($canvas);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, $enemies,
    BattlePoseRole::ATTACK, $catalog, $this->root);
  foreach ([$tick + 5, 0, $tick] as $frame) {
    $sample = $preview->getFrameAtIndex($frame, $reduced, imageRotation: true);
    expect($sample->diagnostics)->toBe([]);
    if ($frame >= $tick) { $assertBeam($sample->canvas); }
  }
  $playback->update(100); $playback->update(100);
  expect($resolved)->toBe(1)->and($hero->stats->currentHp)->toBe(100)
    ->and(array_map(static fn($enemy) => $enemy->stats->currentHp, $enemies))->toBe([100, 100])
    ->and(array_any($draw()->images, static fn($image) => str_contains($image->id, 'target-beam')))->toBeFalse();
})->with([false, true])->with([false, true]);


it('refuses uncovered or unsupported camera scale with a diagnostic while preserving the neutral battle and HUD', function (string $failure) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture(true);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $effect = (new EffectTimelineLibrary($this->root))->compile('camera-refusal', [
    'fps' => 24, 'lengthFrames' => 3, 'tracks' => [['id' => 'field', 'type' => 'field-motion',
      'keyframes' => [['frame' => 0, 'duration' => 3, 'payload' => ['x' => 12, 'y' => -7,
        'scale' => $failure === 'coverage' ? 1.0194 : 1.025]]]]]], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1,.1,.1,.1,.1,.1,.1), target: $effect);
  $hits = 0;
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function () use (&$hits): void { ++$hits; }, static fn() => null);
  $playback->begin(); $playback->update($plan->phases['target']['start'] / 120);
  $hud = new BattleHudSnapshot(message: 'Command');
  $frame = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => !($failure === 'capability' && $cap === RendererSessionConfig::CANVAS_GROUP_SCALE)
      && !($failure === 'budget' && $cap === RendererSessionConfig::CANVAS_REGION_BUDGET),
    fn() => $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback), hud: $hud, reducedMotion: false));
  expect($playback->presentationFailure?->getMessage())->toContain($failure === 'coverage' ? 'uncovered' : 'scale')
    ->and($hits)->toBe(0)->and($hero->stats->currentHp)->toBe(100)
    ->and($enemies[0]->stats->currentHp)->toBe(100);
  if ($failure === 'coverage') {
    expect($frame->groups[0]->x)->toBe(0.0)->and($frame->groups[0]->y)->toBe(0.0)
      ->and($frame->groups[0]->scale)->toBeNull();
  } else { expect($frame->groups)->toBe([]); }
  $expectedHud = \Ichiloto\Engine\Battle\Presentation\GraphicalBattleHud::compose($catalog->ui, $hud, null, 0, $this->root);
  foreach ($expectedHud->images as $image) {
    expect(array_find($frame->images, static fn($draw): bool => $draw->id === $image->id)?->destination)->toEqual($image->destination);
  }
})->with(['coverage', 'capability', 'budget']);


/** Replaceable synthetic painted extents: standing at contact, a high hop only after leaving contact. */
function createPhaseTravelPresentation(string $root, string $unsafe = ''): array
{
  [$original, $catalog, $hero, $enemies] = graphicalBattleFixture();
  foreach (['graphical-canvas/synthetic-320x180.png' => [320, 180], 'graphical-canvas/synthetic-143x181.png' => [143, 181]] as $asset => [$width, $height]) {
    \Tests\Support\Rendering\writeTestPng($root . '/' . $asset, $width, $height);
  }
  $atlas = imagecreatetruecolor(286, 240);
  imagealphablending($atlas, false); imagesavealpha($atlas, true);
  imagefill($atlas, 0, 0, imagecolorallocatealpha($atlas, 0, 0, 0, 127));
  $ink = imagecolorallocatealpha($atlas, 90, 120, 170, 0);
  imagefilledrectangle($atlas, 0, 60, 142, 239, $ink);
  imagefilledrectangle($atlas, 143, 0, 285, 159, $ink);
  imagepng($atlas, $root . '/return.png');
  unset($atlas);
  $standing = 'graphical-canvas/synthetic-143x181.png';
  $move = $unsafe === 'move-exit'
    ? new BattlerPose('return.png', columns: 2, frames: [0], fps: 16, exitFrames: [1])
    : new BattlerPose($standing, fps: 16, entryFrames: [0], exitFrames: [0]);
  $return = new BattlerPose('return.png', columns: 2, frames: $unsafe === 'return-first' ? [1, 0, 0] : [0, 1, 0],
    fps: 16, loop: false, entryFrames: [0], exitFrames: [0]);
  $poses = new BattlePoseSet(['attack' => new BattlerPose($standing, loop: false), 'move' => $move, 'return' => $return]);
  $battle = new BattleConfig($original->party, new Troop('Synthetic pair', [$enemies[0]],
    graphicalFormation: [getStageSlot(240, 300, 143, 181)]));
  $layout = new BattleCanvasLayout(1350, 720, partySlots: [getStageSlot(969, 390, 143, 181)],
    battlerArea: new CanvasRectangle(0, 80, 1350, 520));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => $poses]);
  return [$battle, GraphicalBattlePresentation::prepare($battle, $catalog, $root), $hero, $enemies[0], $move, $return];
}

it('admits a return hop peak only where the real command draws it and resolves once without changing combat state', function () {
  $root = createTestDirectory('phase-aware-hop');
  [$battle, $presentation, $hero, $target, $move, $return] = createPhaseTravelPresentation($root);
  $before = serialize($battle);
  $travel = $presentation->planActionTravel($hero, [$target], new AttackAction('Contact'));
  expect($travel->isPossible)->toBeTrue();
  $count = 0;
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    travel: $travel, movementPoses: true, movePose: $move, returnPose: $return,
    movement: \Ichiloto\Engine\Animations\ActionMovement::RUN_TO_TARGET);
  $playback = new BattleCommandPlayback($plan, $hero, [$target], BattlePoseRole::ATTACK,
    function () use (&$count): void { $count++; }, static function (): void {});
  $playback->begin();
  $seen = [];
  for ($tick = 0; $tick < $plan->timeline->defaults['lengthFrames']; $tick++) {
    $playback->update(max(0, ($tick - $playback->session->currentFrame) / 120));
    if (!in_array($playback->phase, ['advance', 'return', 'enter-advance', 'exit-advance', 'enter-return', 'exit-return'], true)) { continue; }
    $image = graphicalCombatantImage($presentation->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback)), $hero);
    $box = \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($root, $image)['bounds'];
    expect($box->x)->toBeGreaterThanOrEqual(0)->and($box->y)->toBeGreaterThanOrEqual(80)
      ->and($box->x + $box->width)->toBeLessThanOrEqual(1350)
      ->and($box->y + $box->height)->toBeLessThanOrEqual(600);
    $seen[$playback->phase] = true;
  }
  $playback->update(1);
  expect(array_keys($seen))->toBe(['enter-advance', 'advance', 'exit-advance', 'enter-return', 'return', 'exit-return'])
    ->and($count)->toBe(1)->and($playback->isCompleted)->toBeTrue()
    ->and($playback->getTravelOffset()->x)->toBe(0.0)->and($playback->getTravelOffset()->y)->toBe(0.0)
    ->and(serialize($battle))->toBe($before);
});

it('still refuses a genuinely out-of-arena first hop or stationary brake drawing', function (string $unsafe) {
  $root = createTestDirectory('phase-owned-invalid');
  [, $presentation, $hero, $target] = createPhaseTravelPresentation($root, $unsafe);
  $travel = $presentation->planActionTravel($hero, [$target], new AttackAction('Contact'));
  expect($travel->isPossible)->toBeFalse()
    ->and($travel->failure)->toBe(\Ichiloto\Engine\Battle\Presentation\BattleTravelFailure::OUTSIDE_ARENA)
    ->and($travel->getWaypoints())->toBe([]);
})->with(['return-first', 'move-exit']);

it('warms active roster poses at battle entry and action-only cells when the command selects them', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Optional GD PNG inspection is unavailable.'); }
  [$old, $catalog, $hero] = graphicalBattleFixture();
  $this->root = createTestDirectory('battle-entry-pose-facts');
  foreach (['graphical-canvas/synthetic-143x181.png' => [143, 181],
    'graphical-canvas/synthetic-320x180.png' => [320, 180], 'all-poses.png' => [12, 8], 'reserve.png' => [8, 4],
    'movement.png' => [8, 4], 'walk.png' => [8, 4], 'reaction.png' => [8, 4], 'ordinary.png' => [8, 4]] as $asset => [$w, $h]) {
    if (!is_dir(dirname($this->root . '/' . $asset))) { mkdir(dirname($this->root . '/' . $asset), recursive: true); }
    \Tests\Support\Rendering\writeTestPng($this->root . '/' . $asset, $w, $h);
  }
  $actors = $catalog->actors;
  foreach (['Second', 'Third', 'Reserve'] as $name) {
    $old->party->addMember(new Character($name, 1, new Stats(currentHp: 100, totalHp: 100)));
    $actors[$name] = $actors['Hero'];
  }
  $battle = new BattleConfig($old->party, $old->troop,
    settings: ['reservePolicy' => \Ichiloto\Engine\Battle\ReservePolicy::REPLACE_AFTER_WIPEOUT],
    entryExecutionId: 'entry-facts');
  $idle = new BattlerPose('all-poses.png', columns: 3, rows: 2, frames: [0, 1]);
  $action = new BattlerPose('all-poses.png', columns: 3, rows: 2, frames: [1, 2], loop: false,
    restFrame: 5, impactFrame: 0, entryFrames: [0], exitFrames: [3], guardFrame: 4);
  $reserve = new BattlerPose('reserve.png', columns: 2, frames: [0, 1]);
  $move = new BattlerPose('movement.png', columns: 2, frames: [0, 1]);
  $walk = new BattlerPose('walk.png', columns: 2, frames: [0, 1], loop: false);
  $reaction = new BattlerPose('reaction.png', columns: 2, frames: [0, 1], loop: false);
  $ordinary = new BattlerPose('ordinary.png', columns: 2, frames: [0, 1], loop: false);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $actors, $catalog->enemies,
    actorPoses: ['Hero' => new BattlePoseSet([
      'idle' => $idle, 'move' => $move, 'walk' => $walk, 'damage' => $reaction, 'magic' => $ordinary,
    ], actionPoses: [99 => $action]),
      'Reserve' => new BattlePoseSet(['idle' => $reserve])], ui: $catalog->ui, defaultArena: 'arena.test');
  $records = [];
  \Ichiloto\Engine\Diagnostics\LatencyTrace::configure(function (array $r) use (&$records): void { $records[] = $r; });
  try {
    $beforeHp = $hero->stats->currentHp;
    $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
    $decodes = array_values(array_filter($records, static fn($r) => $r['stage'] === 'png.bounds.decode'));
    expect(array_count_values(array_column($decodes, 'asset'))['all-poses.png'])->toBe(1)
      ->and(array_column($decodes, 'asset'))->toContain('reaction.png')
      ->and(array_column($decodes, 'asset'))->not->toContain('reserve.png', 'movement.png', 'walk.png', 'ordinary.png')
      ->and($action->getDeclaredSourceCells())->toBe([5, 1, 2, 0, 3, 4]);
    $entryScans = array_values(array_filter($records,
      static fn($r) => $r['stage'] === 'png.bounds.scan' && $r['asset'] === 'all-poses.png'));
    expect(array_column($entryScans, 'source'))->toBe([[0, 0, 4, 4], [4, 0, 4, 4]]);

    $records = [];
    $presentation->frame();
    expect(array_filter($records, static fn($r) => in_array($r['stage'], ['png.bounds.decode', 'png.bounds.scan'], true)))
      ->toBe([]);

    $poses = $presentation->getCommandPoses($hero, 99, BattlePoseRole::MAGIC);
    expect($poses)->toBe([$action, $ordinary, $walk])
      ->and($presentation->getCommandPoses($hero, 99, BattlePoseRole::MAGIC, reducedMotion: true))->toBe([$action, $ordinary])
      ->and($presentation->getCommandPoses($hero, 99, BattlePoseRole::ATTACK,
        \Ichiloto\Engine\Animations\ActionMovement::RUN_TO_TARGET))->toBe([$action, $move])
      ->and($presentation->getCommandPoses($hero, 99, BattlePoseRole::ATTACK,
        \Ichiloto\Engine\Animations\ActionMovement::FLASH_STEP))->toBe([$action]);
    $preparation = $presentation->prepareActionArtwork(...$poses);
    $deadline = hrtime(true) + 3_000_000_000;
    try {
      do {
        $ready = $preparation->poll();
        if (!$ready) { usleep(1_000); }
      } while (!$ready && hrtime(true) < $deadline);
      expect($ready)->toBeTrue();
    } finally { $preparation->cancel(); }

    $records = [];
    foreach ($poses as $pose) {
      foreach ($pose->getDeclaredSourceCells() as $cell) {
        $art = $pose->getArtworkForCell($this->root, $cell);
        \Ichiloto\Engine\Rendering\Sprites\PngAssetBounds::getVisibleBounds($this->root,
          new CanvasImage('probe', $art->asset, new CanvasRectangle(0, 0, $art->width, $art->height), sourceRect: $art->sourceRect));
      }
    }
    expect(array_filter($records, static fn($r) => in_array($r['stage'], ['png.bounds.decode', 'png.bounds.scan'], true)))
      ->toBe([])->and($hero->stats->currentHp)->toBe($beforeHp);
  } finally { \Ichiloto\Engine\Diagnostics\LatencyTrace::configure(); }
});

it('holds battle entry before combat until its owned sheets are ready and keeps other owners separate', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $transport = new FakeRendererTransport();
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: [RendererSessionConfig::ASSET_HOLDS]), $transport);
  $transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"ready","capabilities":["asset_holds","graphical_canvas"]}')];
  $scene = graphicalBattleConfigurationScene($runtime);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, $presentation);
  $start = new \Ichiloto\Engine\Scenes\Battle\States\BattleStartState(new \Ichiloto\Engine\Scenes\SceneStateContext($scene));
  $run = new \Ichiloto\Engine\Scenes\Battle\States\BattleRunState(new \Ichiloto\Engine\Scenes\SceneStateContext($scene));
  new ReflectionProperty(BattleScene::class, 'runState')->setValue($scene, $run);
  $scene->setState($start);
  try {
    $runtime->start('Battle entry resources', 135, 36);
    $foreignOwner = new stdClass();
    $foreign = $runtime->assetHolds->replaceResources($foreignOwner,
      ['other' => new \Ichiloto\Engine\Rendering\Assets\AssetHoldResource('other.png')])[0];
    $scene->prepareBattleResources();
    $requests = array_values(array_filter($runtime->assetHolds->getDesiredRequests(), static fn($r) => $r !== $foreign));
    expect($requests)->not->toBeEmpty()->and($scene->pollBattleResourcePreparation())->toBeFalse();
    $scene->completeGraphicalEntry();
    expect(new ReflectionProperty(BattleScene::class, 'state')->getValue($scene))->toBe($start);
    $statuses = array_map(static fn($r): array => ['id' => $r->id, 'revision' => $r->revision, 'attempt' => 1,
      'state' => 'held', 'regionBytes' => 4096, 'baseBytes' => 0], $requests);
    $runtime->assetHolds->applyFeedback(\Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback::fromArray([
      'holds' => $statuses, 'holdCapacity' => createTestAssetHoldCapacity(count($requests) * 4096, count($requests)),
    ]));
    $scene->completeGraphicalEntry();
    expect(new ReflectionProperty(BattleScene::class, 'state')->getValue($scene))->toBe($run)
      ->and($runtime->assetHolds->getDesiredRequests())->toContain(...$requests);
    $scene->prepareBattleResources(); // A new owner lifetime retires the previous battle's requests.
    foreach ($requests as $request) { expect($runtime->assetHolds->getDesiredRequests())->not->toContain($request); }
    expect($runtime->assetHolds->getDesiredRequests())->toContain($foreign);
    // Even a partially initialized scene's failing stop must release only its own battle resources.
    expect(fn() => $scene->stop())->toThrow(Error::class);
    expect($runtime->assetHolds->getDesiredRequests())->toBe([$foreign]);
  } finally { $runtime->shutdown(); }
});


it('keeps slow preparation behind the shared frame barrier without advancing combat or drawing unready assets', function () {
  $clock = new class implements \Ichiloto\Engine\Core\Clocks\MonotonicClockInterface {
    public float $now = 0;
    public function getSeconds(): float { return $this->now; }
    public function sleep(float $seconds): void { $this->now += $seconds; }
  };
  $clockLease = \Tests\Support\DeclaredRuntimeClock::lease($clock);
  [$battle, $catalog, $hero] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $transport = new FakeRendererTransport();
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: [RendererSessionConfig::ASSET_HOLDS]), $transport);
  $transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"ready","capabilities":["asset_holds","graphical_canvas"]}')];
  $scene = graphicalBattleConfigurationScene($runtime);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, $presentation);
  new ReflectionProperty(BattleScene::class, 'battleUiAssetPaths')->setValue($scene, ['declared-hud.png']);
  $start = new \Ichiloto\Engine\Scenes\Battle\States\BattleStartState(new \Ichiloto\Engine\Scenes\SceneStateContext($scene));
  $scene->setState($start);
  try {
    $runtime->start('Synthetic preparation', 135, 36);
    $hp = $hero->stats->currentHp;
    $scene->prepareBattleResources();
    $preparation = new ReflectionProperty(BattleScene::class, 'battleAssetPreparation')->getValue($scene);
    expect($preparation->deadline)->toBeNull()
      ->and(array_map(static fn($r) => $r->resource->asset, $preparation->requests))->toContain('declared-hud.png');
    $clock->now = 30;
    $scene->completeGraphicalEntry();
    $runtime->present($scene);
    expect($scene->canPresentSceneFrame())->toBeFalse()->and($scene->composedCanvases)->toBe(0)
      ->and(new ReflectionProperty(BattleScene::class, 'state')->getValue($scene))->toBe($start)
      ->and($hero->stats->currentHp)->toBe($hp)
      ->and($preparation->state)->toBe(\Ichiloto\Engine\Rendering\Assets\AssetHoldPreparationState::WAITING);
  } finally {
    new ReflectionMethod(BattleScene::class, 'releaseBattleResources')->invoke($scene);
    $runtime->shutdown(); $clockLease->close();
  }
});

it('uses the renderer-session error route for refused battle assets without starting combat or retaining its leases', function (string $reason) {
  [$battle, $catalog] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $transport = new FakeRendererTransport();
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: [RendererSessionConfig::ASSET_HOLDS]), $transport);
  $transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"ready","capabilities":["asset_holds","graphical_canvas"]}')];
  $scene = graphicalBattleConfigurationScene($runtime);
  new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($scene, $presentation);
  $start = new \Ichiloto\Engine\Scenes\Battle\States\BattleStartState(new \Ichiloto\Engine\Scenes\SceneStateContext($scene));
  $scene->setState($start);
  try {
    $runtime->start('Synthetic refusal', 135, 36);
    $foreignOwner = new stdClass();
    $foreign = $runtime->assetHolds->replaceResources($foreignOwner,
      ['other' => new \Ichiloto\Engine\Rendering\Assets\AssetHoldResource('other.png')])[0];
    $scene->prepareBattleResources();
    $requests = array_values(array_filter($runtime->assetHolds->getDesiredRequests(), static fn($r) => $r !== $foreign));
    $refused = $requests[count($requests) - 1];
    $runtime->assetHolds->applyFeedback(\Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback::fromArray([
      'holds' => [['id' => $refused->id, 'revision' => $refused->revision, 'attempt' => 1,
        'state' => 'refused', 'reason' => $reason, 'message' => 'Synthetic current-source failure',
        ...($reason === 'over_budget' ? ['regionBytes' => 4096, 'baseBytes' => 0] : [])]],
      'holdCapacity' => createTestAssetHoldCapacity(0, 0),
    ]));
    expect(fn() => $scene->completeGraphicalEntry())
      ->toThrow(\Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException::class, $refused->resource->asset);
    expect(new ReflectionProperty(BattleScene::class, 'state')->getValue($scene))->toBe($start)
      ->and($runtime->assetHolds->getDesiredRequests())->toBe([$foreign]);
    expect(fn() => $scene->canPresentSceneFrame())
      ->toThrow(\Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException::class);
  } finally { $runtime->shutdown(); }
})->with(['missing', 'invalid_png', 'over_budget']);


it('checks resting formation geometry without composing effects or admitting a whole rendered frame', function () {
  [$battle, $catalog] = graphicalBattleFixture();
  // Header-only metadata isolates Engine geometry from native decoding or allocation.
  foreach (['large-party.png', 'large-enemy.png'] as $asset) {
    file_put_contents($this->root . '/' . $asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 4096, 4096));
  }
  $layout = new BattleCanvasLayout(1350, 720, partySlots: $catalog->ui->partySlots,
    battlerArea: new CanvasRectangle(0, 0, 1350, 720));
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    actorPoses: ['Hero' => new BattlePoseSet(['idle' => new BattlerPose('large-party.png', columns: 64, rows: 64, frames: [0])])],
    enemyPoses: ['Twin' => new BattlePoseSet(['idle' => new BattlerPose('large-enemy.png', columns: 64, rows: 64, frames: [0])])],
    ui: $layout, defaultArena: $catalog->defaultArena);
  $before = serialize($battle);
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  expect($presentation)->toBeInstanceOf(GraphicalBattlePresentation::class)
    ->and(serialize($battle))->toBe($before)
    ->and($presentation->fallbacks->getReportedMessages())->toBe([]);
  // Only actual legacy drawing invokes optional-art fallback; geometry validation does not.
  $frame = $presentation->frame();
  expect($frame)->toBeInstanceOf(PresentationCanvas::class)
    ->and($presentation->fallbacks->getReportedMessages())->toHaveCount(1)
    ->and($presentation->fallbacks->getReportedMessages()[0])->toContain('legacy whole-PNG accounting');
});


it('plans travel from battler geometry independently of arena allocation admission', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $this->root = createBattleArtworkRoot($this->root);
  $baseline = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $expected = $baseline->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
  // Metadata-only synthetic arena: route planning must never decode or admit its unrelated image allocation.
  file_put_contents($this->root . '/allocation-only-arena.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 4096, 4096));
  $arena = new BattleArenaDefinition('Allocation-only arena', new CanvasImage('arena', 'allocation-only-arena.png',
    new CanvasRectangle(0, 0, 1350, 720)));
  $catalog = new BattlePresentationCatalog(['arena.test' => $arena], $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: 'arena.test');
  $view = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $capability): bool => $capability === RendererSessionConfig::ASSET_HOLDS,
    fn() => GraphicalBattlePresentation::prepare($battle, $catalog, $this->root));
  expect(PngAssetPreflight::inspect($this->root, 'allocation-only-arena.png'))->toBe(['width' => 4096, 'height' => 4096]);
  expect($view->arena->background->asset)->toBe('allocation-only-arena.png');
  $before = serialize($battle);
  expect(fn() => $view->frame())->toThrow(\Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImageBudgetExceeded::class);
  $actual = $view->planActionTravel($hero, [$enemies[0]], new AttackAction('Contact'));
  expect($actual->isPossible)->toBe($expected->isPossible)->and($actual->getWaypoints())->toEqual($expected->getWaypoints())
    ->and($actual->contactX)->toBe($expected->contactX)->and($actual->contactY)->toBe($expected->contactY)
    ->and($actual->facingSign)->toBe($expected->facingSign)->and(serialize($battle))->toBe($before);
});


it('clips an authored action pose at the viewport while preserving its full source and logical grip', function (float $x, float $y, float $pivotY, bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $this->root = createBattleArtworkRoot($this->root);
  \Tests\Support\Rendering\writeTestPng($this->root . '/overhanging-action.png', 400, 400);
  $pose = new BattlerPose('overhanging-action.png', loop: false, pivotX: .05, pivotY: $pivotY, impactFrame: 0,
    attachmentPoints: [['cell' => 0, 'name' => 'grip', 'point' => ['x' => .05, 'y' => $pivotY]]]);
  $layout = new BattleCanvasLayout(1350, 720, partySlots: [getStageSlot($x, $y, 143, 181)]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $layout, defaultArena: $catalog->defaultArena);
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $slot = $view->getSlot($hero);
  $before = serialize($battle);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), actionPoseOverride: $pose);
  $playback = new BattleCommandPlayback($plan, $hero, [$enemies[0]], BattlePoseRole::ATTACK,
    static function (): void {}, static function (): void {});
  $playback->begin(); $playback->update(($plan->phases['target']['start'] + 1) / 120);
  $canvas = \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
    static fn(string $cap): bool => in_array($cap, [RendererSessionConfig::CANVAS_IMAGE_ROTATION,
      RendererSessionConfig::CANVAS_CLIP_OPACITY], true),
    fn() => $view->frame(new \Ichiloto\Engine\Battle\Presentation\BattlePresentationSnapshot($playback),
      reducedMotion: $reduced, imageRotation: true));
  $image = graphicalCombatantImage($canvas, $hero);
  expect($image->asset)->toBe('overhanging-action.png')
    ->and($image->sourceRect)->toEqual($pose->getArtworkForCell($this->root, 0)->sourceRect)
    ->and([$image->destination->width, $image->destination->height])->toBe([400.0, 400.0])
    ->and($image->clipRect)->not->toBeNull();
  $image->clipRect->assertWithin(1350, 720);
  $point = $pose->projectAttachmentPoints($image)['grip'];
  $direction = $x < 375 ? 1 : -1;
  $advance = $reduced ? 0 : $playback->getAdvanceFraction();
  expect($point->x)->toEqualWithDelta($slot->x + $direction * $slot->width * .25 * $advance, .000001)
    ->and($point->y)->toEqualWithDelta($slot->y, .000001)
    ->and($playback->presentationFailure)->toBeNull()->and(serialize($battle))->toBe($before);
})->with(['upper left' => [200.0, 200.0, .95], 'upper right' => [1250.0, 200.0, .95],
  'lower left' => [200.0, 570.0, .05], 'lower right' => [1250.0, 570.0, .05]])->with([false, true]);

it('prepares a reserve body at its real slot after promotion', function (bool $promote) {
  [$fixture, $catalog, $hero] = graphicalBattleFixture();
  $this->root = createBattleArtworkRoot($this->root);
  $reserve = new Character('Reserve', 1, new Stats(currentHp: 100, totalHp: 100));
  $fixture->party->addMember($reserve);
  $fixture->party->setBattleSize(1);
  $policy = $promote ? \Ichiloto\Engine\Battle\ReservePolicy::REPLACE_AFTER_WIPEOUT
    : \Ichiloto\Engine\Battle\ReservePolicy::NONE;
  $battle = new BattleConfig($fixture->party, $fixture->troop, settings: ['reservePolicy' => $policy]);
  $asset = 'graphical-canvas/synthetic-reserve.png';
  \Tests\Support\Rendering\writeTestPng($this->root . '/' . $asset, 143, 181);
  $catalog = new BattlePresentationCatalog($catalog->arenas,
    [...$catalog->actors, 'Reserve' => new BattlerArtwork($asset, 143, 181, 71.5, 181)], $catalog->enemies,
    ui: $catalog->ui, defaultArena: 'arena.test');
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $resources = $presentation->collectBattleResources();
  expect(array_column($resources, 'asset'))->not->toContain($asset)
    ->and(graphicalCombatantImage($presentation->frame(), $reserve))->toBeNull();

  $hero->stats->currentHp = 0;
  expect($battle->partyRoster->promoteReservesAfterWipeout())->toBe($promote);
  if ($promote) {
    $frame = $presentation->frame();
    $image = graphicalCombatantImage($frame, $reserve);
    expect($image?->asset)->toBe($asset);
    $prepared = \Ichiloto\Engine\Rendering\Assets\AssetHoldResource::fromCanvasImage(
      $image, \Ichiloto\Engine\Rendering\Assets\AssetHoldCanvas::fromCanvas($frame));
    expect($presentation->collectBattleResources())->toHaveKey($prepared->getKey());
  }
})->with([false, true]);

it('scrubs opted-in contact poses per recipient without creating a combat result', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $pose = new BattlerPose('test-sprite.png', columns: 2, frames: [1, 0], fps: 20, loop: false);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, enemyPoses: ['Twin' => new BattlePoseSet(['damage' => $pose])]);
  $source = ['fps' => 20, 'lengthFrames' => 10, 'restFrame' => 2,
    'effectTiming' => ['mode' => 'frame', 'frame' => 2],
    'targetContactSequence' => ['firstFrame' => 2, 'lastFrame' => 4, 'intervalFrames' => 2, 'tracks' => ['mark'],
      'presentResults' => true, 'previewReaction' => 'damage'],
    'tracks' => [['id' => 'mark', 'type' => 'image', 'asset' => 'test-sprite.png', 'presentation' => 'graphical',
      'anchor' => 'target', 'keyframes' => [['frame' => 2, 'duration' => 1]]]],
  ];
  $library = new EffectTimelineLibrary($this->root);
  $effect = $library->compile('contact-preview', $source, true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect, targetCount: 2);
  $preview = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPreview($battle, $plan, $hero, $enemies,
    BattlePoseRole::ATTACK, $catalog, $this->root);

  foreach ([4 => 1, 1 => 0, 2 => 1, 3 => 0, 5 => 0] as $frame => $active) {
    $tick = $plan->getCommandFrameForAuthoredFrame('target', $frame);
    $canvas = $preview->getFrameAtIndex($tick)->canvas;
    $bodies = array_map(static fn($enemy) => graphicalCombatantImage($canvas, $enemy), $enemies);
    expect(array_filter($bodies, static fn($body) => $body->asset === 'test-sprite.png' && $body->sourceRect?->x > 0))
      ->toHaveCount($active)
      ->and(array_map(static fn($enemy) => $enemy->stats->currentHp, $enemies))->toBe([100, 100]);
    $rest = $preview->getFrameAtIndex($tick, reducedMotion: true)->canvas;
    expect(array_filter(array_map(static fn($enemy) => graphicalCombatantImage($rest, $enemy), $enemies),
      static fn($body) => $body->asset === 'test-sprite.png' && $body->sourceRect?->x > 0))->toBe([]);
  }

  $source['targetContactSequence']['presentResults'] = false;
  expect(fn() => $library->compile('invalid-contact-preview', $source, true))
    ->toThrow(InvalidArgumentException::class, 'requires contact results');
});

it('takes battle screen pacing and selection from the battle owner after another project becomes current', function () {
  [$battle] = graphicalBattleFixture();
  $create = static function (array $settings): Ichiloto\Engine\Core\Game {
    $game = graphicalBattleConfigurationScene(null)->getGame();
    $configuration = new \Ichiloto\Engine\Util\Config\PlaySettings(['ui' => ['battle' => $settings]]);
    new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'projectConfiguration')->setValue($game, $configuration);
    return $game;
  };
  $first = $create(['message_pace' => 'fast', 'selection_color' => Color::YELLOW]);
  $second = $create(['message_pace' => 'slow', 'selection_color' => Color::LIGHT_BLUE]);
  $key = \Ichiloto\Engine\Util\Config\ProjectConfig::class;
  $previous = ConfigStore::has($key) ? ConfigStore::get($key) : null;
  ConfigStore::put($key, $second->getProjectConfiguration());
  try {
    $firstScreen = graphicalBattleScene($battle, null, game: $first)->ui;
    $secondScreen = graphicalBattleScene($battle, null, game: $second)->ui;

    expect($firstScreen->getPacing()->getAnimationPace())->toBe(\Ichiloto\Engine\Battle\Enumerations\BattlePace::FAST)
      ->and($firstScreen->getSelectionColor())->toBe(Color::YELLOW)
      ->and($secondScreen->getPacing()->getAnimationPace())->toBe(\Ichiloto\Engine\Battle\Enumerations\BattlePace::SLOW)
      ->and($secondScreen->getSelectionColor())->toBe(Color::LIGHT_BLUE)
      ->and(ConfigStore::get($key))->toBe($second->getProjectConfiguration());
  } finally {
    $previous === null ? ConfigStore::remove($key) : ConfigStore::put($key, $previous);
  }
});

it('uses the supplied project’s own appearance for a conceded enemy', function () {
  [$battle, $catalog, , $enemies] = graphicalBattleFixture();
  expect($enemies[0]->concede())->toBeTrue();
  $key = \Ichiloto\Engine\Util\Config\ProjectConfig::class;
  $previous = ConfigStore::has($key) ? ConfigStore::get($key) : null;
  $dark = new PlaySettings(['ui' => ['battle' => ['defeat' => ['concededOpacity' => .3]]]]);
  $light = new PlaySettings(['ui' => ['battle' => ['defeat' => ['concededOpacity' => .8]]]]);
  ConfigStore::put($key, $light);
  try {
    $darkFrame = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root, $dark)->frame();
    $lightFrame = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root, $light)->frame();

    expect(graphicalCombatantImage($darkFrame, $enemies[0])->opacity)->toBe(.3)
      ->and(graphicalCombatantImage($lightFrame, $enemies[0])->opacity)->toBe(.8)
      ->and(graphicalCombatantImage($darkFrame, $enemies[1])->opacity)->toBe(1.0);
  } finally {
    $previous === null ? ConfigStore::remove($key) : ConfigStore::put($key, $previous);
  }
});

it('sends a horizontal beam past the field edge without redirecting the selected hit', function (bool $reduced) {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $asset = 'graphical-canvas/synthetic-320x180.png';
  $pose = new BattlerPose($asset, attachmentPoints: [
    ['cell' => 0, 'name' => 'launch', 'point' => ['x' => .5, 'y' => .2]],
  ]);
  $catalog = new BattlePresentationCatalog($catalog->arenas, $catalog->actors, $catalog->enemies,
    ui: $catalog->ui, defaultArena: $catalog->defaultArena, actorPoses: ['Hero' => new BattlePoseSet(['attack' => $pose])]);
  $source = ['fps' => 10, 'lengthFrames' => 10, 'restFrame' => 8, 'tracks' => [[
    'id' => 'ray', 'type' => 'image', 'asset' => $asset, 'anchor' => 'caster',
    'attachmentPoint' => 'launch', 'detachFrame' => 1, 'facing' => 'west',
    'pivot' => ['x' => .9, 'y' => .5],
    'flight' => ['mode' => 'beam', 'route' => 'horizontal-exit', 'tipX' => .1, 'arrivalFrame' => 8],
    'keyframes' => [['frame' => 8, 'duration' => 2]],
  ]], 'cues' => [['id' => 'hit', 'type' => 'applyEffect', 'frame' => 8]]];
  $library = new EffectTimelineLibrary($this->root);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1),
    target: $library->compile('level-ray', $source, true));
  $view = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  foreach ($enemies as $target) {
    $hits = 0;
    $playback = new BattleCommandPlayback($plan, $hero, [$target], BattlePoseRole::ATTACK,
      static function () use (&$hits): void { $hits++; }, static fn() => null);
    $view->bindCommandPosePoints($playback, $reduced, 0);
    $playback->begin();
    $playback->update(($plan->impactFrame - 1) / BattleCommandTimeline::FPS);
    $point = $playback->getDetachedPosePoint('target-ray', $hero);
    expect($playback->presentationFailure)->toBeNull()->and($hits)->toBe(0)
      ->and($point['path']->getPositionAtProgress(1))->toEqual(new Vector2(-1, $point['point']->y))
      ->and($point['fallback'] ?? null)->toBeNull();
    $playback->update(1 / BattleCommandTimeline::FPS);
    expect($hits)->toBe(1)->and($playback->targets)->toBe([$target]);
    $playback->update($playback->getDurationSeconds());
    expect($hits)->toBe(1);
  }
  foreach (['contact' => 'edge', 'fallback' => 'horizontal-exit'] as $field => $value) {
    $invalid = $source;
    $invalid['tracks'][0]['flight'][$field] = $value;
    expect(fn() => $library->compile('bad-ray', $invalid, true))->toThrow(InvalidArgumentException::class);
  }
})->with([false, true]);

it('traces the authored clock of the submitted battle drawing without advancing it', function () {
  [$battle, $catalog, $hero, $enemies] = graphicalBattleFixture();
  $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $scene = graphicalBattleScene($battle, $presentation);
  new ReflectionProperty(BattleScene::class, 'state')->setValue($scene,
    new ReflectionClass(\Ichiloto\Engine\Scenes\Battle\States\BattleRunState::class)->newInstanceWithoutConstructor());
  $effect = (new EffectTimelineLibrary($this->root))->compile('test-sample', [
    'fps' => 10, 'lengthFrames' => 6, 'restFrame' => 0, 'tracks' => [[
      'id' => 'mark', 'type' => 'image', 'asset' => 'test-sprite.png', 'anchor' => 'caster',
      'keyframes' => [['frame' => 0, 'duration' => 6]],
    ]]], true);
  $plan = new BattleCommandTimeline(new BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1), target: $effect);
  $playback = new BattleCommandPlayback($plan, $hero, $enemies, BattlePoseRole::ATTACK,
    static function (): void {}, static function (): void {});
  $scene->ui->fieldWindow->setCommandPlayback($playback);
  $playback->update(($plan->phases['target']['start'] + 24) / BattleCommandTimeline::FPS);
  $tick = $playback->session->currentFrame;
  $transport = new FakeRendererTransport();
  $capabilities = $presentation->requiredCapabilities();
  $transport->batches[] = [RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready',
    'capabilities' => $capabilities], JSON_THROW_ON_ERROR))];
  $runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: $capabilities), $transport);
  $scene->getGame()->useRendererRuntime($runtime);
  $frames = [];
  \Ichiloto\Engine\Diagnostics\LatencyTrace::configure(static function (array $row) use (&$frames): void {
    if ($row['stage'] === 'presentation.frame.queued') { $frames[] = $row; }
  });
  try {
    $runtime->start('Battle frame trace', 135, 36);
    $runtime->present($scene);
    expect($frames)->toHaveCount(1)
      ->and($frames[0]['composition'])->toMatchArray(['battle' => $battle->entryExecutionId, 'command_tick' => $tick,
        'impact_tick' => $plan->impactFrame, 'source_frame' => null, 'target_frame' => 2])
      ->and($playback->session->currentFrame)->toBe($tick);
  } finally {
    \Ichiloto\Engine\Diagnostics\LatencyTrace::configure();
    $runtime->shutdown();
  }
});
