<?php

use Ichiloto\Engine\Battle\Presentation\BattleArenaDefinition;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleFormationLayout;
use Ichiloto\Engine\Battle\Presentation\BattlePoseSet;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattleScale;
use Ichiloto\Engine\Battle\Presentation\BattlerArtwork;
use Ichiloto\Engine\Battle\Presentation\BattlerPose;
use Ichiloto\Engine\Battle\Presentation\BattlerScale;
use Ichiloto\Engine\Battle\Presentation\BattleGround;
use Ichiloto\Engine\Battle\Presentation\BattleStageSlot;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Enemies\Enemy;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Stats;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Scenes\Battle\BattleConfig;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Config\PlaySettings;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use Ichiloto\Engine\Util\Debug;

require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';

/** A synthetic place standing at a canvas height on this file's ground, which reaches the canvas's bottom edge. */
function formationSlot(float $x, float $y, float $width, float $height, float $displayScale = 1.0): BattleStageSlot
{
  return getStageSlot($x, $y, $width, $height, $displayScale, groundBottom: 720);
}

beforeEach(function () {
  $this->statics = [];
  foreach ([Debug::class, ConfigStore::class] as $class) {
    $this->statics[$class] = new ReflectionClass($class)->getStaticProperties();
  }
  $this->root = \getTestTemporaryDirectory() . '/ichiloto-formation-' . bin2hex(random_bytes(6));
  mkdir($this->root);
  Debug::configure(['log_directory' => $this->root . '/logs']);
  foreach (['arena' => [240, 120], 'hero' => [100, 200], 'idle' => [200, 200], 'enemy' => [160, 100]] as $id => $size) {
    \Tests\Support\Rendering\writeTestPng($this->root . '/' . $id . '.png', ...$size);
  }
  $this->slot = formationSlot(300, 350, 200, 230);
  // Ground to the canvas's bottom edge, so synthetic places keep their canvas heights anywhere on it.
  $this->layout = new BattleCanvasLayout(1350, 720, ground: new BattleGround(bottom: 720),
    partySlots: [formationSlot(1000, 300, 200, 230), formationSlot(1150, 500, 200, 230)]);
  $this->arena = new BattleArenaDefinition('A synthetic scene',
    new CanvasImage('arena', 'arena.png', new CanvasRectangle(0, 0, 1350, 720)));
  $this->art = new BattlerArtwork('hero.png', 100, 200, 50, 190);
  $this->enemyArt = new BattlerArtwork('enemy.png', 160, 100, 80, 90);
  $this->poses = new BattlePoseSet(['idle' => new BattlerPose('idle.png', columns: 2,
    frames: [1, 0], restFrame: 0, pivotX: .25, pivotY: .9)]);
  $this->scale = new BattleScale('Hero', 150, ['Hero' => new BattlerScale(1, .75)],
    ['Creature' => new BattlerScale(.25, .5, horizontal: true)]);
  $this->catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art],
    ['Creature' => $this->enemyArt], ui: $this->layout, actorPoses: ['Hero' => $this->poses],
    defaultArena: 'scene', scale: $this->scale);
});

afterEach(function () {
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
  rmdir($this->root);
  foreach ($this->statics as $class => $properties) {
    foreach ($properties as $name => $value) { new ReflectionProperty($class, $name)->setValue(null, $value); }
  }
});

it('shares idle placement with battles without constructing a battle for the preview', function (bool $reduced) {
  ConfigStore::put(ProjectConfig::class, new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  $preview = BattleFormationLayout::compose($this->catalog, 'scene',
    [['enemyId' => 'Creature', 'slot' => $this->slot]], ['Hero'], $this->root, reducedMotion: $reduced);
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $party->addMember($hero);
  $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
  foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
    'position' => new Vector2(1, 1)] as $key => $value) {
    new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
  }
  $battle = new BattleConfig($party, new Troop('Synthetic', [$enemy], graphicalFormation: [$this->slot]));
  $frame = GraphicalBattlePresentation::prepare($battle, $this->catalog, $this->root)->frame();
  foreach ([[$preview->party[0], $hero], [$preview->enemies[0], $enemy]] as [$placed, $battler]) {
    $image = array_find($frame->images, static fn($image) => $image->id === 'combatant-' . spl_object_id($battler));
    expect($image->asset)->toBe($placed->image->asset)
      ->and($image->destination)->toEqual($placed->image->destination)
      ->and($image->sourceRect)->toEqual($placed->image->sourceRect)
      ->and($image->flipX)->toBe($placed->image->flipX)
      ->and($placed->ground)->toEqual(new Vector2($placed->slot->x, $placed->slot->y));
  }
  expect($preview->layout)->toBe($this->layout)->and($preview->backgrounds)->toBe([$this->arena->background])
    ->and($preview->arenaChoices)->toBe(['scene' => 'A synthetic scene']);
})->with([false, true]);

it('keeps repeated enemy identities distinct and exposes calibrated body axes independently of slot limits', function () {
  $second = formationSlot(500, 450, 50, 60);
  $preview = BattleFormationLayout::compose($this->catalog, null,
    [['enemyId' => 'Creature', 'slot' => $this->slot], ['enemyId' => 'Creature', 'slot' => $second]], ['Hero'], $this->root);
  expect($preview->enemies)->toHaveCount(2)
    ->and($preview->enemies[0]->image->id)->not->toBe($preview->enemies[1]->image->id)
    ->and($preview->enemies[0]->bounds->width)->toBe($preview->enemies[1]->bounds->width)
    ->and($preview->enemies[0]->bodySpan)->toBe(37.5)->and($preview->enemies[0]->horizontal)->toBeTrue()
    ->and($preview->party[0]->bodySpan)->toBe(150.0)->and($preview->party[0]->horizontal)->toBeFalse();
});

it('names overlapping preview members without renumbering slots whose optional artwork is missing', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Optional visible-pixel diagnostics require GD.'); }
  $preview = BattleFormationLayout::compose($this->catalog, null, [
    ['enemyId' => 'Missing', 'slot' => formationSlot(100, 100, 200, 230)],
    ['enemyId' => 'Creature', 'slot' => $this->slot],
    ['enemyId' => 'Creature', 'slot' => $this->slot],
  ], ['Hero'], $this->root);
  $before = serialize($preview);
  $issues = $preview->getClearanceDiagnostics($this->root);
  expect($issues['enemies'][1])->toBe(['Stands on the same ground as battler Creature (enemy member 3).'])
    ->and($issues['enemies'][2])->toBe(['Stands on the same ground as battler Creature (enemy member 2).'])
    ->and($issues['enemies'][0])->not->toBeEmpty()->and(serialize($preview))->toBe($before);
});

it('logs formation conflicts with live display names and distinct member ordinals rather than image ids', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Optional visible-pixel diagnostics require GD.'); }
  $layout = new BattleCanvasLayout(1350, 720, partySlots: $this->layout->partySlots,
    battlerArea: new CanvasRectangle(0, 0, 1350, 720), ground: $this->layout->ground);
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art],
    ['Creature' => $this->enemyArt], ui: $layout, actorPoses: ['Hero' => $this->poses],
    defaultArena: 'scene', scale: $this->scale);
  $party = new Party();
  $party->addMember(new Character('Display hero', 1, new Stats(currentHp: 100, totalHp: 100), actorId: 'Hero'));
  $enemies = [];
  for ($index = 0; $index < 2; $index++) {
    $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
    foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
      'position' => new Vector2(1, 1), 'imagePath' => 'synthetic.txt',
      'rewards' => new \Ichiloto\Engine\Battle\BattleRewards(0, 0, [])] as $key => $value) {
      new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
    }
    $enemies[] = $enemy;
  }
  // On the party of one's own ground: the formation's front slot.
  $overlap = formationSlot(1150, 500, 200, 230);
  $battle = new BattleConfig($party, new Troop('Synthetic', $enemies, graphicalFormation: [$overlap, $overlap]));
  $before = serialize($battle);
  GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
  $warnings = file_get_contents($this->root . '/logs/warning.log');
  expect($warnings)->toContain('Battle formation Display hero (party slot 1)',
    'Battle formation Creature (enemy member 1)', 'Battle formation Creature (enemy member 2)',
    'same ground as battler Display hero (party slot 1)', 'same ground as battler Creature (enemy member 2)')
    ->not->toContain('combatant-')->and(serialize($battle))->toBe($before);
});

it('shares slot-owned depth across runtime, previews and every role regardless of which actor occupies it',
  function (bool $scaled, bool $poseOnly, bool $reduced) {
    ConfigStore::put(ProjectConfig::class, new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
    \Tests\Support\Rendering\writeTestPng($this->root . '/wide.png', 300, 200);
    \Tests\Support\Rendering\writeTestPng($this->root . '/lying.png', 220, 80);
    $roles = [];
    foreach (\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::cases() as $role) {
      $roles[$role->value] = match ($role) {
        \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::IDLE => $this->poses->roles['idle'],
        \Ichiloto\Engine\Battle\Presentation\BattlePoseRole::KNOCKOUT => new BattlerPose('lying.png', pivotY: .75, scaleSpan: 1.875),
        default => new BattlerPose('wide.png', loop: !$role->isStepPose(), pivotX: .6, pivotY: .9),
      };
    }
    $set = new BattlePoseSet($roles);
    $ids = ['Hero', 'Second', 'Third'];
    $sets = array_fill_keys($ids, $set);
    $layout = new BattleCanvasLayout(1350, 720, ground: new BattleGround(bottom: 720), partySlots: [
      formationSlot(900, 300, 200, 230), formationSlot(1100, 450, 200, 230),
      formationSlot(900, 550, 200, 230, displayScale: 1.05),
    ]);
    $scale = $scaled ? new BattleScale('Hero', 150, array_fill_keys($ids, new BattlerScale(1, .75))) : null;
    if ($poseOnly) { unlink($this->root . '/hero.png'); }
    $catalog = new BattlePresentationCatalog(['scene' => $this->arena], $poseOnly ? ['Hero' => $this->art] : array_fill_keys($ids, $this->art), [],
      ui: $layout, defaultArena: 'scene', actorPoses: $sets, scale: $scale);
    foreach ([$ids, ['Third', 'Hero', 'Second']] as $order) {
      $party = new Party();
      foreach ($order as $id) { $party->addMember(new Character($id, 1, new Stats(currentHp: 100, totalHp: 100))); }
      $battle = new BattleConfig($party, new Troop('Synthetic', []));
      $presentation = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root);
      $preview = BattleFormationLayout::compose($catalog, null, [], $order, $this->root, reducedMotion: $reduced);
      $before = serialize($battle);
      foreach ($party->members as $index => $actor) {
        $slot = $presentation->getSlot($actor);
        expect($preview->party[$index]->ground)->toEqual(new Vector2($slot->x, $slot->y))
          ->and($preview->party[$index]->bodySpan)->toBe($scaled ? 150 * $slot->displayScale : null);
        $idleImage = array_find($presentation->frame()->images,
          static fn($image) => $image->id === 'combatant-' . spl_object_id($actor));
        expect($idleImage->destination)->toEqual($preview->party[$index]->image->destination)
          ->and($idleImage->sourceRect)->toEqual($preview->party[$index]->image->sourceRect);
        foreach (\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::cases() as $role) {
          $playback = new \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback(
            new \Ichiloto\Engine\Battle\Presentation\BattleCommandTimeline(new \Ichiloto\Engine\Battle\BattleTurnTimings(.1, .1, .1, .1, .1, .1, .1)),
            $actor, [], $role, static fn() => throw new RuntimeException('Render inspection must not execute combat.'), static fn() => null);
          new ReflectionProperty($playback, 'phase')->setValue($playback, 'source');
          $field = new class extends \Ichiloto\Engine\Battle\UI\BattleFieldWindow {
            public function __construct() {}
            public function getSelectedBattlers(): array { return []; }
            public function getFocusedBattlers(): array { return []; }
            public function getQueuedBattlers(): array { return []; }
          };
          $field->setCommandPlayback($playback);
          $image = array_find($presentation->frame($field)->images,
            static fn($image) => $image->id === 'combatant-' . spl_object_id($actor));
          $art = $roles[$role->value]->getArtwork($this->root, 0, $reduced);
          $density = ($scaled ? 1.0 : 1.15) * $slot->displayScale;
          expect($image->destination->width / $art->width)->toEqualWithDelta($density, .000001)
            ->and($image->destination->height / $art->height)->toEqualWithDelta($density, .000001)
            ->and($image->destination->x + $art->pivotX * $density)->toEqualWithDelta($slot->x, .000001)
            ->and($image->destination->y + $art->pivotY * $density)->toEqualWithDelta($slot->y, .000001)
            ->and($image->asset)->toBe($art->asset);
        }
      }
      expect(serialize($battle))->toBe($before);
    }
  })->with([[true, false], [true, true], [false, false]])->with([false, true]);

it('shares calibrated pose-only artwork with runtime when the optional base registration is absent', function (bool $party) {
  $profile = new BattlerScale(.5, .75);
  $scale = new BattleScale('Hero', 150,
    ['Hero' => new BattlerScale(1, .75), ...($party ? ['Other' => $profile] : [])],
    ['Creature' => new BattlerScale(.25, .5, horizontal: true), ...($party ? [] : ['Other' => $profile])]);
  $poses = ['Other' => $this->poses];
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art],
    ['Creature' => $this->enemyArt], ui: $this->layout, defaultArena: 'scene', scale: $scale,
    actorPoses: $party ? $poses : [], enemyPoses: $party ? [] : $poses);
  $hero = new Character($party ? 'Other' : 'Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $members = new Party();
  $members->addMember($hero);
  $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
  foreach (['name' => $party ? 'Creature' : 'Other', 'level' => 1,
    'stats' => new Stats(currentHp: 100, totalHp: 100), 'position' => new Vector2(1, 1)] as $key => $value) {
    new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
  }
  $battle = new BattleConfig($members, new Troop('Synthetic', [$enemy], graphicalFormation: [$this->slot]));
  $preview = BattleFormationLayout::compose($catalog, null,
    [['enemyId' => $enemy->name, 'slot' => $this->slot]], [$hero->actorId], $this->root);
  $placed = $party ? $preview->party[0] : $preview->enemies[0];
  $battler = $party ? $hero : $enemy;
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $image = array_find($canvas->images, static fn($image) => $image->id === 'combatant-' . spl_object_id($battler));
  expect($image->asset)->toBe('idle.png')->and($placed->image->asset)->toBe($image->asset)
    ->and($image->destination)->toEqual($placed->image->destination)
    ->and($image->sourceRect)->toEqual($placed->image->sourceRect)
    ->and($image->destination->height * $profile->sourceSpan)->toEqualWithDelta(75, .000001)
    ->and($placed->bodySpan)->toBe(75.0)->and($battler->stats->currentHp)->toBe(100);
})->with([false, true]);

it('reads replacement PNG dimensions while preserving the authored ground anchor and body unit', function () {
  $before = BattleFormationLayout::compose($this->catalog, null, [], ['Hero'], $this->root)->party[0];
  \Tests\Support\Rendering\writeTestPng($this->root . '/idle.png', 400, 400);
  $after = BattleFormationLayout::compose($this->catalog, null, [], ['Hero'], $this->root)->party[0];
  expect($after->image->sourceRect->width)->toBe(200)->and($after->image->sourceRect->height)->toBe(400)
    ->and($after->bounds)->toEqual($before->bounds)->and($after->ground)->toEqual($before->ground)
    ->and($after->bodySpan)->toBe($before->bodySpan);
});

it('diagnoses unavailable optional idle art and retains the same base placement as runtime', function (bool $missing) {
  if ($missing) { unlink($this->root . '/idle.png'); }
  else { \Tests\Support\Rendering\writeTestPng($this->root . '/idle.png', 201, 200); }
  $member = BattleFormationLayout::compose($this->catalog, null, [], ['Hero'], $this->root)->party[0];
  expect($member->image->asset)->toBe('hero.png')->and($member->diagnostics)->not->toBeEmpty()
    ->and($member->bounds)->toEqual($member->slot->placeAtScale($this->art, 1));
})->with([false, true]);

it('keeps missing-art identities and ground/body metadata without generating substitute artwork', function () {
  unlink($this->root . '/hero.png');
  unlink($this->root . '/idle.png');
  $preview = BattleFormationLayout::compose($this->catalog, null,
    [['enemyId' => 'Unregistered', 'slot' => $this->slot]], ['Hero'], $this->root);
  expect($preview->party[0]->image)->toBeNull()->and($preview->party[0]->bodySpan)->toBe(150.0)
    ->and($preview->enemies[0]->id)->toBe('Unregistered')->and($preview->enemies[0]->image)->toBeNull()
    ->and($preview->enemies[0]->ground)->toEqual(new Vector2(300, 350))
    ->and($preview->enemies[0]->bodySpan)->toBeNull()->and($preview->enemies[0]->diagnostics)->not->toBeEmpty();
});

it('never calibrates absent pixels against a body profile or legacy display width', function (bool $registered, bool $scaled) {
  unlink($this->root . '/enemy.png');
  $slot = formationSlot(30, 40, 100, 60);
  $scale = $scaled ? new BattleScale('Hero', 150, ['Hero' => new BattlerScale(1, .75)],
    ['Creature' => new BattlerScale(.6, .01, horizontal: true)]) : null;
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art],
    $registered ? ['Creature' => $this->enemyArt] : [], ui: $this->layout,
    enemyPoses: ['Creature' => new BattlePoseSet([], $scaled ? null : 2000)], defaultArena: 'scene', scale: $scale);
  $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
  foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
    'position' => new Vector2(1, 1)] as $key => $value) {
    new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
  }
  $battle = new BattleConfig(new Party(), new Troop('Synthetic', [$enemy], graphicalFormation: [$slot]));
  $preview = BattleFormationLayout::compose($catalog, null,
    [['enemyId' => 'Creature', 'slot' => $slot]], [], $this->root)->enemies[0];
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  expect($preview->bounds)->toEqual($preview->slot->placeAtScale(BattleFormationLayout::getUnavailableArtwork(), 1))
    ->and($preview->image)->toBeNull()->and($preview->ground)->toEqual(new Vector2(30, 40))
    ->and($preview->bodySpan)->toBe($scaled ? 90.0 : null)
    ->and(array_filter($canvas->images, static fn($image) => str_starts_with($image->id, 'combatant-')))->toBeEmpty()
    ->and(serialize($canvas->textLayers))->toContain('Creature')->and($enemy->stats->currentHp)->toBe(100);
})->with([[false, false], [false, true], [true, false], [true, true]]);

it('fits uncalibrated pose-only pixels rather than borrowing the name fallback scale', function (?float $width) {
  $poses = new BattlePoseSet($this->poses->roles, $width);
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], [], [], ui: $this->layout,
    actorPoses: ['Hero' => $poses], defaultArena: 'scene');
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $party->addMember($hero);
  $battle = new BattleConfig($party, new Troop('Synthetic', []));
  $preview = BattleFormationLayout::compose($catalog, null, [], ['Hero'], $this->root)->party[0];
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $image = array_find($canvas->images, static fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  $idle = $poses->getPose(\Ichiloto\Engine\Battle\Presentation\BattlePoseRole::IDLE)->getArtwork($this->root, 0, false);
  expect($preview->bounds)->toEqual($preview->slot->place($idle, $width))
    ->and($image->destination)->toEqual($preview->bounds)->and($image->asset)->toBe('idle.png');
})->with([null, 80.0]);

it('keeps absent-art names usable at canvas edges without changing the authored anchor', function (int $x, int $y) {
  $slot = formationSlot($x, $y, 100, 60);
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], [],
    ui: $this->layout, defaultArena: 'scene', scale: $this->scale);
  $preview = BattleFormationLayout::compose($catalog, null,
    [['enemyId' => 'Creature', 'slot' => $slot]], [], $this->root)->enemies[0];
  $preview->bounds->assertWithin($this->layout->width, $this->layout->height);
  expect($preview->bounds->width)->toBe(1.0)->and($preview->bounds->height)->toBe(1.0)
    ->and($preview->ground)->toEqual(new Vector2($x, $y))->and($preview->image)->toBeNull();
})->with([[0, 0], [1350, 0], [0, 720], [1350, 720]]);

it('keeps missing-art targets selectable at canvas edges without attaching a cursor to absent pixels', function (int $x, int $y) {
  $textures = [];
  foreach (['panel', 'quiet', 'track', 'hp', 'mp', 'atb', 'selector', 'target', 'queued'] as $role) {
    $textures[$role] = new \Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice('enemy.png',
      new \Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect(0, 0, 10, 10));
  }
  $colors = [];
  foreach (['text', 'muted', 'selected', 'focus', 'disabled', 'damage', 'healing', 'mp', 'ink'] as $role) {
    $colors[$role] = \Ichiloto\Engine\Rendering\Presentation\PresentationColor::rgb(200, 200, 200);
  }
  $cursor = new \Ichiloto\Engine\Battle\Presentation\BattleTargetCursor(
    array_fill_keys(['above', 'left', 'right'], $textures['target']));
  $skin = new \Ichiloto\Engine\Battle\Presentation\BattleUiSkin($textures, $colors, $cursor);
  $layout = new BattleCanvasLayout(1350, 720, skin: $skin, feedbackArea: new CanvasRectangle(0, 80, 1350, 452),
    ground: new BattleGround(bottom: 720));
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], [],
    ui: $layout, defaultArena: 'scene', scale: $this->scale);
  $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
  foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
    'position' => new Vector2(1, 1)] as $key => $value) {
    new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
  }
  $field = new class($enemy) extends \Ichiloto\Engine\Battle\UI\BattleFieldWindow {
    public function __construct(private Enemy $target) {}
    public function getSelectedBattlers(): array { return [$this->target]; }
    public function getFocusedBattlers(): array { return [$this->target]; }
    public function getQueuedBattlers(): array { return [$this->target]; }
  };
  $battle = new BattleConfig(new Party(), new Troop('Synthetic', [$enemy],
    graphicalFormation: [formationSlot($x, $y, 100, 60)]));
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame($field, focus: 'target');
  expect(serialize($canvas->textLayers))->toContain('Creature', 'Queued')
    ->and(array_filter($canvas->images, static fn($image) => str_starts_with($image->id, 'target-cursor-')))->toBeEmpty()
    ->and($enemy->stats->currentHp)->toBe(100);
})->with([[0, 0], [1350, 0], [0, 720], [1350, 720]]);

it('can lose and regain registered pixels during a battle without freezing their availability', function () {
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], [],
    ui: $this->layout, defaultArena: 'scene', scale: $this->scale);
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $party->addMember($hero);
  $presentation = GraphicalBattlePresentation::prepare(new BattleConfig($party, new Troop('Synthetic', [])),
    $catalog, $this->root);
  $getImage = static fn($canvas) => array_find($canvas->images,
    static fn($image) => $image->id === 'combatant-' . spl_object_id($hero));
  $before = $getImage($presentation->frame());
  unlink($this->root . '/hero.png');
  expect($getImage($presentation->frame()))->toBeNull();
  \Tests\Support\Rendering\writeTestPng($this->root . '/hero.png', 100, 200);
  expect($getImage($presentation->frame()))->toEqual($before)->and($hero->stats->currentHp)->toBe(100);
});

it('uses existing contain fit when a legacy registered width cannot fit the canvas', function () {
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], [],
    ui: $this->layout, actorPoses: ['Hero' => new BattlePoseSet([], 2000)], defaultArena: 'scene');
  $member = BattleFormationLayout::compose($catalog, null, [], ['Hero'], $this->root)->party[0];
  expect($member->bounds)->toEqual($member->slot->place($this->art))
    ->and($member->diagnostics)->not->toBeEmpty()->and($member->bodySpan)->toBeNull();
});

it('shares generated party positions between previews and battles at every supported frontline size', function (int $count) {
  $party = new Party();
  $party->setBattleSize($count);
  for ($index = 0; $index < Party::MAX_BATTLE_SIZE; $index++) {
    $party->addMember(new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100)));
  }
  $preview = BattleFormationLayout::compose($this->catalog, null, [], array_fill(0, $count, 'Hero'), $this->root);
  $battle = new BattleConfig($party, new Troop('Synthetic', []));
  $presentation = GraphicalBattlePresentation::prepare($battle, $this->catalog, $this->root);
  expect($preview->party)->toHaveCount($count)
    ->and($presentation->getStaging()->party)->toEqual($preview->staging->party)
    ->and($party->battlers)->toHaveCount($count);
  $images = array_column($presentation->frame(reducedMotion: true)->images, null, 'id');
  foreach ($battle->partyRoster->battlers as $index => $actor) {
    $image = $images['combatant-' . spl_object_id($actor)];
    expect($image->destination)->toEqual($preview->party[$index]->image->destination);
  }
})->with(range(1, Party::MAX_BATTLE_SIZE));

it('stages a promoted reserve wave using its own lineup', function (int $initialCount, int $reserveCount) {
  $party = new Party();
  $party->setBattleSize($initialCount);
  for ($index = 0; $index < $initialCount; $index++) {
    $party->addMember(new Character('Hero', 1, new Stats(currentHp: 1, totalHp: 100)));
  }
  $reserves = [];
  for ($index = 0; $index < $reserveCount; $index++) {
    $reserves[] = $actor = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
    $party->addMember($actor);
  }
  $battle = new BattleConfig($party, new Troop('Synthetic', []), settings: ['reservePolicy' => 'replace_after_wipeout']);
  $presentation = GraphicalBattlePresentation::prepare($battle, $this->catalog, $this->root);
  expect($presentation->getStaging()->party)->toHaveCount($initialCount);
  foreach ($battle->partyRoster->battlers as $actor) { $actor->stats->currentHp = 0; }
  expect($battle->partyRoster->promoteReservesAfterWipeout())->toBeTrue();
  $preview = BattleFormationLayout::compose($this->catalog, null, [], array_fill(0, $reserveCount, 'Hero'), $this->root);
  expect($presentation->getStaging()->party)->toEqual($preview->staging->party);
  $images = array_column($presentation->frame(reducedMotion: true)->images, null, 'id');
  foreach ($reserves as $index => $reserve) {
    expect($images['combatant-' . spl_object_id($reserve)]->destination)->toEqual($preview->party[$index]->image->destination);
  }
})->with([[4, 2], [2, 1]]);

it('rejects unknown arenas and invalid formation entries', function () {
  expect(fn() => BattleFormationLayout::compose($this->catalog, 'missing', [], [], $this->root))
    ->toThrow(RuntimeException::class)
    ->and(fn() => BattleFormationLayout::compose($this->catalog, null, [['enemyId' => 'Creature', 'slot' => []]], [], $this->root))
    ->toThrow(InvalidArgumentException::class);
});

it('can preview a plain canvas without choosing or writing an arena into a troop', function () {
  $catalog = new BattlePresentationCatalog([], ['Hero' => $this->art], [], ui: $this->layout);
  $before = array_map('file_get_contents', glob($this->root . '/*.png'));
  $preview = BattleFormationLayout::compose($catalog, null, [], ['Hero'], $this->root);
  expect($preview->arena)->toBeNull()->and($preview->backgrounds)->toBe([])
    ->and($preview->arenaChoices)->toBe([])->and($preview->party[0]->image)->not->toBeNull()
    ->and(array_map('file_get_contents', glob($this->root . '/*.png')))->toBe($before);
});

it('composes the canvas the battle draws at rest: the cropped background, then each battler back to front', function () {
  // A background cropped from a larger sheet, as an arena may declare one, and a party drawn from a pose sheet.
  $arena = new BattleArenaDefinition('A cropped scene', new CanvasImage('arena', 'arena.png', new CanvasRectangle(0, 0, 1350, 720),
    sourceRect: new \Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect(20, 10, 200, 100)));
  // A theme that draws contact shadows under battlers' feet.
  $layout = new BattleCanvasLayout(1350, 720, ground: new BattleGround(bottom: 720), partySlots: $this->layout->partySlots,
    shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(\Ichiloto\Engine\Rendering\Presentation\PresentationColor::rgb(0, 0, 0)));
  $catalog = new BattlePresentationCatalog(['scene' => $arena], ['Hero' => $this->art], ['Creature' => $this->enemyArt],
    ui: $layout, actorPoses: ['Hero' => $this->poses], defaultArena: 'scene', scale: $this->scale);
  // The second member stands further back than the first, so the battle draws it first.
  $near = formationSlot(300, 600, 200, 230);
  $far = formationSlot(500, 420, 200, 230);
  $preview = BattleFormationLayout::compose($catalog, 'scene',
    [['enemyId' => 'Creature', 'slot' => $near], ['enemyId' => 'Creature', 'slot' => $far]], ['Hero'], $this->root);
  $party = new Party();
  $party->addMember(new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100)));
  $enemies = [];
  foreach ([0, 1] as $index) {
    $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
    foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
      'position' => new Vector2(1, 1)] as $key => $value) {
      new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
    }
    $enemies[] = $enemy;
  }
  $battle = new BattleConfig($party, new Troop('Synthetic', $enemies, graphicalFormation: [$near, $far]));
  $frame = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame();
  $describe = static fn(array $images): array => array_map(static fn(CanvasImage $image): array => [$image->asset,
    $image->destination, $image->sourceRect, $image->flipX, $image->flipY, $image->opacity], $images);

  $canvas = $preview->composeCanvas();
  $contacts = static fn(array $composites): array => array_map(static fn($composite): array => [$composite->destination,
    $composite->layer, $composite->operations], $composites);
  expect($describe($canvas->images))->toEqual($describe($frame->images))
    // Where each battler meets the ground, a shadow here, is drawn as the battle draws it.
    ->and($contacts($canvas->composites))->toEqual($contacts($frame->composites))
    ->and($canvas->composites)->not->toBe([])
    ->and($canvas->images[0]->sourceRect)->toEqual($arena->background->sourceRect)
    ->and(array_map(static fn(CanvasImage $image): string => $image->id, $canvas->images))->toBe(['arena', 'enemy-1', 'party-0', 'enemy-0'])
    ->and([$canvas->width, $canvas->height])->toBe([1350, 720]);
});

it('keeps uniform battler size across foot rows in runtime and preview frames', function (bool $reduced) {
  ConfigStore::put(ProjectConfig::class, new PlaySettings(['accessibility' => ['reducedMotion' => $reduced]]));
  $slots = [formationSlot(200, 350, 200, 230), formationSlot(400, 600, 200, 230)];
  $preview = BattleFormationLayout::compose($this->catalog, 'scene',
    array_map(static fn($slot): array => ['enemyId' => 'Creature', 'slot' => $slot], $slots), ['Hero'], $this->root,
    reducedMotion: $reduced);
  expect($preview->enemies[0]->bounds->height)->toEqual($preview->enemies[1]->bounds->height)
    ->and($preview->enemies[0]->bounds->width)->toEqual($preview->enemies[1]->bounds->width);
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $party->addMember($hero);
  $enemies = [];
  foreach ($slots as $index => $_) {
    $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
    foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
      'position' => new Vector2($index, 0), 'imagePath' => 'synthetic.txt',
      'rewards' => new \Ichiloto\Engine\Battle\BattleRewards(0, 0, [])] as $key => $value) {
      new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value);
    }
    $enemies[] = $enemy;
  }
  $battle = new BattleConfig($party, new Troop('Synthetic uniform formation', $enemies, graphicalFormation: $slots));
  $before = serialize($battle);
  $presentation = GraphicalBattlePresentation::prepare($battle, $this->catalog, $this->root);
  $frame = $presentation->frame();
  foreach ($enemies as $index => $enemy) {
    $image = array_find($frame->images, static fn($image): bool => $image->id === 'combatant-' . spl_object_id($enemy));
    expect($image->destination)->toEqual($preview->enemies[$index]->image->destination)
      ->and($presentation->getSlot($enemy)->displayScale)->toBe(1.0);
  }
  expect(serialize($battle))->toBe($before);
})->with([false, true]);


it('keeps a raised preview pose whole and carries its viewport clip into a scaled menu frame', function () {
  $grounding = new \Ichiloto\Engine\Battle\Presentation\BattlerGrounding(elevation: 3.0);
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], [],
    ui: $this->layout, actorPoses: ['Hero' => $this->poses], defaultArena: 'scene', scale:
    new BattleScale('Hero', 150, ['Hero' => new BattlerScale(1, .75)]), actorGrounding: ['Hero' => $grounding]);
  $preview = BattleFormationLayout::compose($catalog, null, [], ['Hero'], $this->root);
  $body = $preview->party[0];
  $image = $body->image;
  expect($image)->not->toBeNull()->and($body->bounds->y)->toBeLessThan(0)
    ->and($image->destination)->toEqual($body->bounds)->and($image->asset)->toBe('idle.png')
    ->and($image->sourceRect->width)->toBe(100)->and($image->sourceRect->height)->toBe(200)
    ->and($image->rotation)->toBe(0)->and($body->diagnostics)->toBe([])
    ->and($body->ground)->toEqual(new Vector2($body->slot->x, $body->slot->y));
  $frame = new CanvasRectangle(10, 30, 675, 360);
  $paint = array_find($preview->composeInto($frame)['images'], static fn(CanvasImage $image): bool => $image->id === 'stage-party-0');
  expect($paint->destination->x)->toBe($frame->x + $body->bounds->x * .5)
    ->and($paint->destination->y)->toBe($frame->y + $body->bounds->y * .5)
    ->and($paint->destination->height)->toBe($body->bounds->height * .5)
    ->and($paint->sourceRect)->toBe($image->sourceRect)->and($paint->rotation)->toBe($image->rotation)
    ->and($paint->pivot)->toBe($image->pivot)->and($paint->clipRect->y)->toBe($frame->y)
    ->and($paint->clipRect->height)->toBe($image->clipRect->height * .5);
  new \Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas(700, 400, [$paint]);
});


it('keeps independently visible ground contacts when a raised or submerged body paints outside the viewport', function (float $elevation, string $kind, bool $reduced) {
  $contact = \Ichiloto\Engine\Battle\Presentation\BattlerContact::from($kind);
  $layout = new BattleCanvasLayout(1350, 720, ground: new BattleGround(bottom: 720), partySlots: $this->layout->partySlots,
    shadow: new \Ichiloto\Engine\Battle\Presentation\BattlerShadowStyle(
      \Ichiloto\Engine\Rendering\Presentation\PresentationColor::rgb(0, 0, 0), hoverFade: 0.0));
  $catalog = new BattlePresentationCatalog(['scene' => $this->arena], ['Hero' => $this->art], ['Creature' => $this->enemyArt],
    ui: $layout, actorPoses: ['Hero' => $this->poses], defaultArena: 'scene', scale: $this->scale,
    actorGrounding: ['Hero' => new \Ichiloto\Engine\Battle\Presentation\BattlerGrounding(elevation: $elevation, contact: $contact)]);
  $preview = BattleFormationLayout::compose($catalog, null, [['enemyId' => 'Creature', 'slot' => $this->slot]],
    ['Hero'], $this->root, reducedMotion: $reduced);
  $body = $preview->party[0];
  expect($body->image)->toBeNull()->and($body->contactComposites)->not->toBeEmpty()
    ->and($body->diagnostics)->toBe([]);
  foreach ($body->contactComposites as $surface) {
    expect($preview->composeCanvas()->composites)->toContain($surface);
    $surface->destination->assertWithin(1350, 720);
  }
  $party = new Party();
  $hero = new Character('Hero', 1, new Stats(currentHp: 100, totalHp: 100));
  $party->addMember($hero);
  $enemy = new ReflectionClass(Enemy::class)->newInstanceWithoutConstructor();
  foreach (['name' => 'Creature', 'level' => 1, 'stats' => new Stats(currentHp: 100, totalHp: 100),
    'position' => new Vector2(1, 1)] as $key => $value) { new ReflectionProperty(Enemy::class, $key)->setValue($enemy, $value); }
  $battle = new BattleConfig($party, new Troop('Synthetic', [$enemy], graphicalFormation: [$this->slot]));
  $snapshot = static fn(): string => serialize([$hero->stats, $enemy->stats, $enemy->position, $battle->settings, $battle->partyRoster->battlers]);
  $before = $snapshot();
  $canvas = GraphicalBattlePresentation::prepare($battle, $catalog, $this->root)->frame(reducedMotion: $reduced);
  $id = spl_object_id($hero);
  expect(array_find($canvas->images, static fn(CanvasImage $image): bool => $image->id === 'combatant-' . $id))->toBeNull();
  $runtimeContacts = array_values(array_filter($canvas->composites,
    static fn($composite): bool => str_starts_with($composite->id, 'contact-' . $id)));
  expect(array_map(static fn($composite): array => [$composite->destination, $composite->operations, $composite->opacity], $runtimeContacts))
    ->toEqual(array_map(static fn($composite): array => [$composite->destination, $composite->operations, $composite->opacity], $body->contactComposites))
    ->and($snapshot())->toBe($before);
})->with([[4.0, 'shadow'], [-4.0, 'ripple']])->with([false, true]);
