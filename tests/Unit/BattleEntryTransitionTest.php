<?php

use Assegai\Collections\ItemList;
use Ichiloto\Engine\Audio\AudioManager;
use Ichiloto\Engine\Audio\Enumerations\SystemSound;
use Ichiloto\Engine\Battle\Engines\ActiveTime\ActiveTimeBattleEngine;
use Ichiloto\Engine\Battle\Enumerations\BattleEngineType;
use Ichiloto\Engine\Battle\Interfaces\BattleEngineContextInterface;
use Ichiloto\Engine\Battle\Presentation\BattleArtworkFacts;
use Ichiloto\Engine\Battle\Presentation\BattlerArtwork;
use Ichiloto\Engine\Rendering\Sprites\PngAssetBounds;
use Ichiloto\Engine\Rendering\Sprites\PngAssetFactsCache;
use Ichiloto\Engine\Core\Game;
use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Stats;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\Events\EventManager;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\IO\InputManager;
use Ichiloto\Engine\IO\InputSources\TerminalInputSource;
use Ichiloto\Engine\Rendering\Camera;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Rendering\Runtime\RendererRuntime;
use Ichiloto\Engine\Rendering\Runtime\RendererRuntimeConfig;
use Ichiloto\Engine\Rendering\ScreenTransitionCatalog;
use Ichiloto\Engine\Rendering\ScreenTransitionTreatment;
use Ichiloto\Engine\Rendering\Transport\RendererEvent;
use Ichiloto\Engine\Rendering\Transport\RendererProcessConfig;
use Ichiloto\Engine\Scenes\AbstractScene;
use Ichiloto\Engine\Scenes\Battle\BattleConfig;
use Ichiloto\Engine\Scenes\Battle\BattleLoader;
use Ichiloto\Engine\Scenes\Battle\BattleScene;
use Ichiloto\Engine\Scenes\Battle\States\BattleRunState;
use Ichiloto\Engine\Scenes\Battle\States\BattleStartState;
use Ichiloto\Engine\Scenes\Interfaces\SceneConfigurationInterface;
use Ichiloto\Engine\Scenes\Interfaces\SceneInterface;
use Ichiloto\Engine\Scenes\SceneManager;
use Ichiloto\Engine\UI\UIManager;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Config\PlaySettings;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use Tests\Support\Input\FakeRendererTransport;
use Tests\Support\Rendering\RetainedFrameState;

require_once __DIR__ . '/../Support/Input/FakeRendererTransport.php';
require_once __DIR__ . '/../Support/Rendering/RetainedFrameState.php';
require_once __DIR__ . '/../Support/Rendering/AssetWindowFeedback.php';
require_once __DIR__ . '/../Support/Rendering/GraphicalSpriteFixtures.php';
require_once __DIR__ . '/../Fixtures/Rendering/ScreenTransitions.php';

final class EntryGameFixture extends Game
{
  public function __construct()
  {
    $this->name = 'Silent entry fixture';
    $this->width = 135;
    $this->height = 36;
    $this->sceneManager = new EntrySceneManagerFixture($this);
    $this->audioManager = new class extends AudioManager {
      public function __construct() {}
      public function playSystemSound(SystemSound $sound): void {}
      public function playBackgroundMusic(string $track, bool $loop = true): void {}
      public function stopBackgroundMusic(): void {}
    };
    $this->engine = new class($this) extends ActiveTimeBattleEngine {
      public int $starts = 0;
      public int $runs = 0;
      public function start(): void { $this->starts++; parent::start(); }
      public function run(BattleEngineContextInterface $context): void { $this->runs++; }
    };
  }
  public function __destruct() {}
  public function useBattleEngineType(BattleEngineType $type): void {}
}

final class EntrySceneManagerFixture extends SceneManager
{
  public float $now = 0;
  public ?EntryBattleFixture $battleFixture = null;
  public ?BattleArtworkFacts $artworkFacts = null;
  public function __construct(Game $game)
  {
    $this->game = $game;
    $this->scenes = new ItemList(SceneInterface::class);
    $this->eventManager = EventManager::getInstance($game);
    $this->battleLoader = new class extends BattleLoader {
      public function __construct() {}
      public function newConfig(Party $party, Troop $troop, array $battleEvents, array $extraSettings = []): BattleConfig
      { return new BattleConfig($party, $troop, $battleEvents, ['firstStrike' => 'normal', ...$extraSettings]); }
    };
  }
  public function findScene(string $className): ?SceneInterface
  { return $className === BattleScene::class ? $this->battleFixture : parent::findScene($className); }
  protected function collectBattleEntryFacts(BattleConfig $config, string $assetRoot): ?BattleArtworkFacts
  { return $this->artworkFacts ?? parent::collectBattleEntryFacts($config, $assetRoot); }
  protected function getTransitionTime(): float { return $this->now; }
  public function advance(float $seconds): void { $this->now += $seconds; $this->update(); }
}

function getEntryFixtureCamera(): Camera
{
  return new class extends Camera {
    public function __construct() {}
    public function start(): void {}
    public function stop(): void {}
    public function suspend(): void {}
    public function render(): void {}
    public function update(): void {}
  };
}

class EntryFieldFixture extends AbstractScene
{
  public string $content = 'Actual field composition';
  public int $updates = 0;
  public int $stops = 0;
  public int $suspends = 0;
  public int $resumes = 0;
  public function __construct(SceneManager $manager)
  {
    parent::__construct($manager, 'Field');
    $this->camera = getEntryFixtureCamera();
  }
  public function update(): void { $this->updates++; }
  public function stop(): void { $this->stops++; parent::stop(); }
  public function suspend(): void { $this->suspends++; parent::suspend(); }
  public function resume(): void { $this->resumes++; parent::resume(); }
  public function render(): void { Console::write($this->content, 0, 0); }
}

final class EntryOtherFixture extends EntryFieldFixture {}

final class EntryBattleFixture extends BattleScene
{
  public bool $useGraphicalField = false;
  public string $compositionId = 'prepared-battle';
  public bool $failPreparation = false;
  public bool $failComposition = false;
  public int $compositions = 0;
  public bool $presentationReady = true;
  public ?string $requiredEntryAsset = null;
  public ?string $entryPresentationAsset = null;
  public int $entryPresentationsPrepared = 0;
  public function canPresentSceneFrame(): bool { return $this->presentationReady && parent::canPresentSceneFrame(); }
  public function __construct(SceneManager $manager)
  {
    parent::__construct($manager, 'Battle');
    $this->camera = getEntryFixtureCamera();
  }
  public function prepareEntryPresentation(BattleConfig $config): \Ichiloto\Engine\Scenes\Battle\BattleEntryPresentation
  {
    $this->entryPresentationsPrepared++;
    if ($this->entryPresentationAsset !== null) {
      \Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight::getContentIdentity(
        $this->getGame()->getRendererRuntime()->getAssetRoot(), $this->entryPresentationAsset);
    }
    return parent::prepareEntryPresentation($config);
  }
  public function configure(SceneConfigurationInterface $config): void
  {
    if ($this->failPreparation) { throw new RuntimeException('Incoming preparation failed.'); }
    parent::configure($config);
  }
  protected function initializeBattleSceneStates(): void
  {
    parent::initializeBattleSceneStates();
    if ($this->requiredEntryAsset !== null) {
      new ReflectionProperty(BattleScene::class, 'battleUiAssetPaths')->setValue($this, [$this->requiredEntryAsset]);
    }
    if ($this->useGraphicalField) {
      // Entry owns terminal-layer replacement even when graphical field drawing makes no Console writes.
      new ReflectionProperty(BattleScene::class, 'graphicalPresentation')->setValue($this,
        new ReflectionClass(\Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation::class)->newInstanceWithoutConstructor());
    }
  }
  public function getPresentationCanvas(): ?PresentationCanvas
  {
    if ($this->failComposition) { throw new RuntimeException('Incoming composition failed.'); }
    $this->compositions++;
    return new PresentationCanvas(1350, 720,
      [new CanvasImage($this->compositionId, 'prepared-battle.png', new CanvasRectangle(0, 0, 1350, 720))]);
  }
}

beforeEach(function () {
  $this->staticState = [];
  foreach ([Console::class, InputManager::class, ConfigStore::class, EventManager::class, UIManager::class] as $class) {
    $this->staticState[$class] = new ReflectionClass($class)->getStaticProperties();
  }
  ConfigStore::put(ProjectConfig::class, new class extends ProjectConfig {
    protected function load(): array { return ['audio' => ['music' => false, 'sfx' => false], 'accessibility' => ['reducedMotion' => false]]; }
  });
  ConfigStore::put(PlaySettings::class, new PlaySettings(['screenDimensions' => ['width' => 135, 'height' => 36]]));
  InputManager::setInputSource(new TerminalInputSource());
  Console::setTerminalOutputEnabled(false);
  Console::syncDimensions(135, 36);
  Console::clear();
  $this->root = \getTestTemporaryDirectory() . '/entry-transition-' . bin2hex(random_bytes(5));
  mkdir($this->root . '/Data/Presentation', 0777, true);
  $data = var_export(getScreenTransitionFixture(), true);
  file_put_contents($this->root . '/' . ScreenTransitionCatalog::FILE,
    '<?php return new \\Ichiloto\\Engine\\Rendering\\ScreenTransitionCatalog(['
    . "'gilded-sweep' => new \\Ichiloto\\Engine\\Rendering\\ScreenTransitionTreatment({$data})], battle: 'gilded-sweep');");
  $this->transport = new FakeRendererTransport();
  $this->transport->acknowledgeFrames = true;
  $capabilities = ['graphical_canvas', 'canvas_compositing', 'canvas_overlay', 'window_activation'];
  $this->transport->onStart = static function ($peer) use ($capabilities): void {
    $peer->batches = [[RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready', 'capabilities' => $capabilities]))]];
  };
  $this->runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $this->root,
    requiredCapabilities: $capabilities), $this->transport);
  $this->game = new EntryGameFixture();
  $this->game->bindUIManager(new class($this->game) extends UIManager {
    public function __construct(Game $game) { parent::__construct($game); }
  });
  $this->game->useRendererRuntime($this->runtime);
  $this->runtime->start('Silent fixture', 135, 36);
  $this->manager = $this->game->sceneManager;
  $this->field = new EntryFieldFixture($this->manager);
  $this->battle = $this->manager->battleFixture = new EntryBattleFixture($this->manager);
  $this->other = new EntryOtherFixture($this->manager);
  $this->manager->addScenes($this->field, $this->battle, $this->other);
  $this->manager->loadScene(EntryFieldFixture::class);
  $this->manager->render();
  $this->runtime->present($this->field);
  $this->party = new Party();
  $this->party->addMember(new Character('Entry hero', 1, new Stats(currentHp: 100)));
  $this->troop = new Troop('Entry troop');
});

afterEach(function () {
  LatencyTrace::configure();
  try { $this->manager->stop(); } finally { $this->runtime->shutdown(); }
  unlink($this->root . '/' . ScreenTransitionCatalog::FILE);
  rmdir($this->root . '/Data/Presentation'); rmdir($this->root . '/Data'); rmdir($this->root);
  foreach ($this->staticState as $class => $state) {
    foreach ($state as $name => $value) { new ReflectionProperty($class, $name)->setValue(null, $value); }
  }
});

it('retains the actual outgoing view and masks the prepared incoming battle before starting combat', function () {
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($this->manager->currentScene)->toBe($this->field)->and($this->manager->hasSceneTransition())->toBeTrue();
  $this->manager->advance(.20);
  $this->runtime->present($this->field);
  $outgoing = RetainedFrameState::getLatestFrame($this->transport->sent);
  expect($outgoing['textLayers'][0]['runs'][0]['text'])->toStartWith('Actual field composition')
    ->and($outgoing['canvas']['composites'][0]['operations'][0]['masks'])->not->toBeEmpty();
  $this->manager->advance(30);
  $this->runtime->present($this->field);
  $covered = RetainedFrameState::getLatestFrame($this->transport->sent);
  expect($covered['textLayers'])->toBe([])
    ->and($covered['canvas']['composites'][0]['operations'][0]['masks'])->toBe([])
    ->and($covered['canvas']['composites'][0]['operations'][0]['opacity'])->toBe(1.0)
    ->and($this->game->engine->starts)->toBe(0)->and($this->field->updates)->toBe(0);
  $this->manager->advance(.08);
  $this->runtime->present($this->manager->currentScene);
  $incoming = RetainedFrameState::getLatestFrame($this->transport->sent);
  expect($this->manager->currentScene)->toBe($this->battle)->and($this->battle->state)->toBeInstanceOf(BattleStartState::class)
    ->and($this->field->suspends)->toBe(1)->and($this->game->engine->starts)->toBe(0)
    ->and($incoming['textLayers'])->toBe([])->and($incoming['canvas']['images'][0]['id'])->toBe('prepared-battle')
    ->and($incoming['canvas']['composites'][0]['operations'][0]['opacity'])->toBe(1.0);
  $compositions = $this->battle->compositions;
  $this->manager->advance(.19);
  $this->runtime->present($this->battle);
  expect($this->battle->compositions)->toBe($compositions)->and($this->game->engine->runs)->toBe(0);
  $this->manager->advance(.19);
  $this->runtime->present($this->battle);
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(1)
    ->and($this->battle->state)->toBeInstanceOf(BattleRunState::class)
    ->and(RetainedFrameState::getLatestFrame($this->transport->sent)['canvas'])->not->toHaveKey('composites');
  $this->manager->returnFromBattleScene();
  expect($this->manager->currentScene)->toBe($this->field)->and($this->field->resumes)->toBe(1)->and($this->field->stops)->toBe(0);
});

it('starts combat immediately without the old terminal intro under Off or reduced motion', function (bool $reduced) {
  ConfigStore::get(ProjectConfig::class)->set($reduced ? 'accessibility.reducedMotion' : 'ui.transitions.style', $reduced ? true : 'none');
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->manager->currentScene)->toBe($this->battle)
    ->and($this->game->engine->starts)->toBe(1)->and($this->battle->state)->toBeInstanceOf(BattleRunState::class);
  $this->runtime->present($this->battle);
  expect(RetainedFrameState::getLatestFrame($this->transport->sent)['canvas'])->not->toHaveKey('composites');
})->with(['Off' => [false], 'reduced motion' => [true]]);

it('enables an authored battle handoff independently of doorway transitions', function () {
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.style', 'none');
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.battle', true);
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($this->manager->hasSceneTransition())->toBeTrue()
    ->and($this->manager->currentScene)->toBe($this->field)
    ->and($this->game->engine->starts)->toBe(0);
});

it('honours an explicit battle Off setting without disabling doorway transitions', function () {
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.style', 'wipe');
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.battle', false);
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($this->manager->hasSceneTransition())->toBeFalse()
    ->and($this->battle->state)->toBeInstanceOf(BattleRunState::class);
});

it('replaces untiled field text at battle handoff rather than importing it into the battle UI', function (string $mode, bool $graphical) {
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.style', $mode === 'off' ? 'none' : 'wipe');
  ConfigStore::get(ProjectConfig::class)->set('accessibility.reducedMotion', $mode === 'reduced');
  $this->battle->useGraphicalField = $graphical;
  Console::withLayer('map:untiled-floor', fn() => Console::write('UNTILED FIELD GLYPHS', 20, 10), -100);
  Console::replaceOverlay('persistent-notice', ['NOTICE SURVIVES'], 2, 2, 4000);
  $this->manager->loadBattleScene($this->party, $this->troop);
  if ($mode === 'normal') {
    expect(implode('', Console::snapshot()->rows))->toContain('UNTILED FIELD GLYPHS');
    $this->manager->advance(1);
    $this->manager->advance(.08);
    $this->manager->advance(.38);
  }
  expect(array_column(Console::presentationSnapshot()->textLayers, 'id'))->not->toContain('map:untiled-floor')
    ->and(implode('', Console::snapshot()->rows))->not->toContain('UNTILED FIELD GLYPHS', 'Actual field composition')
    ->and(implode('', Console::snapshot()->rows))->toContain('NOTICE SURVIVES');
})->with(['normal', 'off', 'reduced'])->with([false, true]);

it('rebuilds each encounter and releases its cover before returning to the same field', function (string $mode) {
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.style', $mode === 'off' ? 'none' : 'default');
  ConfigStore::get(ProjectConfig::class)->set('accessibility.reducedMotion', $mode === 'reduced');
  $previousUi = null;
  for ($encounter = 1; $encounter <= 3; $encounter++) {
    $this->field->content = 'Current field ' . $encounter;
    $this->battle->compositionId = 'encounter-' . $encounter;
    $this->manager->render();
    $this->runtime->present($this->field);
    $this->manager->loadBattleScene($this->party, $this->troop);
    if ($mode === 'normal') {
      expect($this->manager->currentScene)->toBe($this->field)
        ->and($this->game->engine->starts)->toBe($encounter - 1);
      $this->manager->advance(.20);
      $this->runtime->present($this->field);
      $outgoing = RetainedFrameState::getLatestFrame($this->transport->sent);
      expect($outgoing['textLayers'][0]['runs'][0]['text'])->toStartWith($this->field->content);
      $this->manager->advance(1);
      $this->runtime->present($this->field);
      $covered = RetainedFrameState::getLatestFrame($this->transport->sent);
      expect($covered['textLayers'])->toBe([])
        ->and($covered['canvas']['composites'][0]['operations'][0]['opacity'])->toBe(1.0);
      $this->manager->advance(.08);
      $this->runtime->present($this->battle);
      $incoming = RetainedFrameState::getLatestFrame($this->transport->sent);
      expect($incoming['canvas']['images'][0]['id'])->toBe($this->battle->compositionId)
        ->and($incoming['textLayers'])->toBe([])
        ->and($this->game->engine->starts)->toBe($encounter - 1);
      $this->manager->advance(.38);
    }
    $this->runtime->present($this->battle);
    $running = RetainedFrameState::getLatestFrame($this->transport->sent);
    expect($this->manager->hasSceneTransition())->toBeFalse()
      ->and($this->manager->currentScene)->toBe($this->battle)
      ->and($this->battle->state)->toBeInstanceOf(BattleRunState::class)
      ->and($this->battle->ui)->not->toBe($previousUi)
      ->and($this->battle->result)->toBeNull()
      ->and($this->battle->shouldLoadGameOver)->toBeFalse()
      ->and($this->game->engine->starts)->toBe($encounter)
      ->and($running['canvas']['images'][0]['id'])->toBe($this->battle->compositionId)
      ->and($running['canvas'])->not->toHaveKey('composites');
    $previousUi = $this->battle->ui;
    $this->battle->shouldLoadGameOver = true;
    $this->manager->returnFromBattleScene();
    $this->manager->render();
    $this->runtime->present($this->field);
    $returned = RetainedFrameState::getLatestFrame($this->transport->sent);
    expect($this->manager->currentScene)->toBe($this->field)
      ->and($this->field->resumes)->toBe($encounter)
      ->and($this->field->suspends)->toBe($encounter)
      ->and($this->field->stops)->toBe(0)
      ->and($returned)->not->toHaveKey('canvas')
      ->and($returned['textLayers'][0]['runs'][0]['text'])->toStartWith($this->field->content);
  }
})->with(['normal transition' => 'normal', 'transitions off' => 'off', 'reduced motion' => 'reduced']);

it('pauses on focus loss and resumes without charging unfocused time to the sweep', function () {
  $this->manager->loadBattleScene($this->party, $this->troop);
  $this->manager->advance(.15);
  $this->runtime->present($this->field);
  $before = RetainedFrameState::getLatestFrame($this->transport->sent)['canvas'];
  $this->transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"window_activation","active":false}')];
  $this->runtime->pump(); $this->manager->advance(100); $this->runtime->present($this->field);
  expect(RetainedFrameState::getLatestFrame($this->transport->sent)['canvas'])->toBe($before)
    ->and($this->manager->currentScene)->toBe($this->field)->and($this->field->updates)->toBe(0);
  $this->transport->batches[] = [RendererEvent::fromJson('{"protocol":2,"type":"window_activation","active":true}')];
  $this->runtime->pump(); $this->manager->advance(100); $this->runtime->present($this->field);
  expect(RetainedFrameState::getLatestFrame($this->transport->sent)['canvas'])->toBe($before);
  $this->manager->advance(.21); $this->runtime->present($this->field);
  $this->manager->advance(.08); $this->runtime->present($this->battle);
  $this->manager->advance(.38);
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(1);
});

it('cancels an abandoned entry without loading combat or leaving a renderer overlay', function () {
  $this->manager->loadBattleScene($this->party, $this->troop);
  $this->manager->advance(.15); $this->runtime->present($this->field);
  $this->manager->loadScene(EntryOtherFixture::class);
  $this->manager->render(); $this->runtime->present($this->other);
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(0)
    ->and($this->field->stops)->toBe(1)->and($this->field->suspends)->toBe(0)
    ->and(RetainedFrameState::getLatestFrame($this->transport->sent))->not->toHaveKey('canvas');
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($this->manager->hasSceneTransition())->toBeTrue();
});

it('releases transition resources on a preparation error and preserves the original failure', function () {
  $this->battle->failPreparation = true;
  $this->manager->loadBattleScene($this->party, $this->troop);
  $this->manager->advance(1); $this->runtime->present($this->field);
  expect(fn() => $this->manager->advance(.08))->toThrow(RuntimeException::class, 'Incoming preparation failed.');
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(0);
  $this->manager->loadScene(EntryOtherFixture::class);
  $this->manager->render(); $this->runtime->present($this->other);
  expect(RetainedFrameState::getLatestFrame($this->transport->sent))->not->toHaveKey('canvas');
});

it('cleans up a failure preparing the covered composition without starting combat', function () {
  $this->battle->failComposition = true;
  $this->manager->loadBattleScene($this->party, $this->troop);
  $this->manager->advance(1); $this->runtime->present($this->field);
  expect(fn() => $this->manager->advance(.08))->toThrow(RuntimeException::class, 'Incoming composition failed.');
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(0);
  $this->manager->loadScene(EntryOtherFixture::class);
  $this->manager->render(); $this->runtime->present($this->other);
  expect(RetainedFrameState::getLatestFrame($this->transport->sent))->not->toHaveKey('canvas');
});

it('carries explicit standalone world facts from battle loading to the running battle and drops them on return', function (bool $activeTime) {
  if (!$activeTime) {
    new ReflectionProperty(Game::class, 'engine')->setValue($this->game,
      new \Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\TraditionalTurnBasedBattleEngine($this->game));
  }
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.style', 'none');
  $world = new \Ichiloto\Engine\Core\GameState();
  $world->setVariable('form', 'test-form');

  $this->manager->loadBattleScene($this->party, $this->troop, extraSettings: [BattleConfig::TEST_WORLD_STATE => $world]);
  $property = new ReflectionProperty(\Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedEngine::class, 'turnStateExecutionContext');
  $context = $property->getValue($this->game->engine);
  expect($this->manager->currentScene)->toBe($this->battle)
    ->and($this->battle->config->settings)->not->toHaveKey(BattleConfig::TEST_WORLD_STATE)
    ->and($context->getGameState())->toBe($world)
    ->and($context->getGameState()->getVariable('form'))->toBe('test-form');
  $this->manager->returnFromBattleScene();
  expect($context->getGameState())->toBeNull();
  $laterWorld = new \Ichiloto\Engine\Core\GameState();
  $laterWorld->setVariable('form', 'another-form');
  $this->manager->loadBattleScene($this->party, $this->troop, extraSettings: [BattleConfig::TEST_WORLD_STATE => $laterWorld]);
  expect($property->getValue($this->game->engine)->getGameState())->toBe($laterWorld)
    ->and($context->getGameState())->toBeNull();

  $this->manager->returnFromBattleScene();
  $this->manager->loadBattleScene($this->party, $this->troop);
  expect($property->getValue($this->game->engine)->getGameState())->toBeNull();
})->with([false, true]);


it('keeps the encounter fully covered for slow readiness instead of revealing a merely started battle', function () {
  $this->battle->presentationReady = false;
  $this->manager->loadBattleScene($this->party, $this->troop);
  $this->manager->advance(1);
  $this->runtime->present($this->field);
  $covered = RetainedFrameState::getLatestFrame($this->transport->sent);
  $this->manager->advance(.08);
  $this->manager->advance(30);
  $this->runtime->present($this->battle);
  expect($this->manager->hasSceneTransition())->toBeTrue()
    ->and($this->battle->state)->toBeInstanceOf(BattleStartState::class)
    ->and($this->battle->compositions)->toBe(0)
    ->and($this->game->engine->starts)->toBe(0)->and($this->game->engine->runs)->toBe(0)
    ->and(RetainedFrameState::getLatestFrame($this->transport->sent))->toBe($covered);
  $this->battle->presentationReady = true;
  $this->manager->advance(.01);
  $this->runtime->present($this->battle);
  expect($this->game->engine->starts)->toBe(0)->and($this->battle->compositions)->toBe(1);
  $this->manager->advance(.4);
  expect($this->manager->hasSceneTransition())->toBeFalse()->and($this->game->engine->starts)->toBe(1);
});


it('owns cold sprite preparation from encounter request to graphical swap', function (bool $cover) {
  if (!function_exists('imagecreatefrompng') || !function_exists('proc_open')) {
    $this->markTestSkipped('This fixture needs the PHP PNG and worker extensions.');
  }
  ConfigStore::get(ProjectConfig::class)->set('ui.transitions.battle', $cover);
  $cache = new ReflectionClass(PngAssetBounds::class);
  $before = $cache->getStaticProperties();
  $root = createTestDirectory('battle-entry-worker');
  $sheet = $root . '/entry.png';
  $image = imagecreatetruecolor(12, 12);
  imagepng($image, $sheet);
  PngAssetBounds::setFactsCache(new PngAssetFactsCache($root . '/facts'));
  $facts = new BattleArtworkFacts($root);
  $facts->addArtwork(new BattlerArtwork('entry.png', 12, 12, 6, 12));
  $this->manager->artworkFacts = $facts;
  try {
    expect($facts->hasCurrentFacts())->toBeFalse();
    $this->manager->loadBattleScene($this->party, $this->troop);
    expect($this->manager->hasSceneTransition())->toBeTrue()
      ->and($this->manager->currentScene)->toBe($this->field)
      ->and($this->field->suspends)->toBe(0)
      ->and($this->game->engine->starts)->toBe(0);
    $deadline = hrtime(true) + 5_000_000_000;
    do {
      $this->manager->advance(1);
      usleep(10_000);
    } while ($this->manager->hasSceneTransition() && hrtime(true) < $deadline);
    expect($facts->hasCurrentFacts())->toBeTrue()
      ->and($this->manager->hasSceneTransition())->toBeFalse()
      ->and($this->manager->currentScene)->toBe($this->battle)
      ->and($this->field->suspends)->toBe(1)
      ->and($this->game->engine->starts)->toBe(1);
  } finally {
    $this->manager->stop();
    foreach (['cache', 'factsCache', 'factsCacheResolved'] as $key) {
      $cache->getProperty($key)->setValue(null, $before[$key]);
    }
  }
})->with(['cover' => [true], 'direct' => [false]]);


function startEntryAssetHoldRenderer(object $fixture): void
{
  $fixture->runtime->shutdown();
  new ReflectionProperty(Game::class, 'rendererRuntime')->setValue($fixture->game, null);
  $fixture->transport = new FakeRendererTransport();
  $fixture->transport->acknowledgeFrames = true;
  $capabilities = ['graphical_canvas', 'canvas_compositing', 'canvas_overlay', 'window_activation', 'asset_holds',
    'sprite_source_rect', 'canvas_clip_opacity', 'canvas_glyph_effects'];
  $fixture->transport->onStart = static function ($peer) use ($capabilities): void {
    $peer->batches = [[RendererEvent::fromJson(json_encode(['protocol' => 2, 'type' => 'ready',
      'capabilities' => $capabilities], JSON_THROW_ON_ERROR))]];
  };
  $fixture->runtime = new RendererRuntime(new RendererRuntimeConfig(new RendererProcessConfig(['fixture']), $fixture->root,
    requiredCapabilities: $capabilities), $fixture->transport);
  $fixture->game->useRendererRuntime($fixture->runtime);
  $fixture->runtime->start('Silent fixture', 135, 36);
  $fixture->manager->render();
  $fixture->runtime->present($fixture->field);
}

it('declares incoming battle assets on the next update and keeps the view and combat held until confirmation',
  function (bool $cover, bool $cancel) {
    $entry = [];
    LatencyTrace::configure(static function (array $record) use (&$entry): void {
      if (str_starts_with($record['stage'], 'battle.entry.')) { $entry[] = $record; }
    });
    startEntryAssetHoldRenderer($this);
    $this->battle->requiredEntryAsset = 'entry-test.png';
    ConfigStore::get(ProjectConfig::class)->set('ui.transitions.battle', $cover);
    $this->manager->loadBattleScene($this->party, $this->troop);
    if ($cover) {
      $this->manager->advance(1);
      $this->runtime->present($this->field);
      $this->manager->advance(.1);
    }
    $this->runtime->present($this->battle);
    expect($this->manager->currentScene)->toBe($this->battle)
      ->and($this->runtime->assetHolds->getDesiredRequests())->toBe([])
      ->and($this->battle->compositions)->toBe(0)
      ->and($this->game->engine->starts)->toBe(0);
    if ($cancel) {
      $this->manager->loadScene(EntryOtherFixture::class);
      $this->manager->advance(1);
      expect($this->manager->hasSceneTransition())->toBeFalse()
        ->and($this->runtime->assetHolds->getDesiredRequests())->toBe([])
        ->and($this->game->engine->starts)->toBe(0);
      expect(array_column($entry, 'stage'))->toBe(['battle.entry.configure', 'battle.entry.scene_attached']);
      return;
    }
    $this->manager->advance(.08);
    $requests = $this->runtime->assetHolds->getDesiredRequests();
    expect($requests)->toHaveCount(1)
      ->and($requests[0]->resource->asset)->toBe('entry-test.png')
      ->and($this->battle->canPresentSceneFrame())->toBeFalse()
      ->and($this->game->engine->starts)->toBe(0);
    $this->runtime->assetHolds->applyFeedback(\Ichiloto\Engine\Rendering\Assets\AssetHoldFeedback::fromArray([
      'holds' => [['id' => $requests[0]->id, 'revision' => $requests[0]->revision, 'attempt' => 1,
        'state' => 'held', 'regionBytes' => 64, 'baseBytes' => 0]],
      'holdCapacity' => createTestAssetHoldCapacity(0, 0),
    ]));
    $this->manager->advance(1);
    $this->manager->advance(1);
    expect($this->battle->state)->toBeInstanceOf(BattleRunState::class)
      ->and($this->game->engine->starts)->toBe(1);
    expect(array_column($entry, 'stage'))->toBe(['battle.entry.configure', 'battle.entry.scene_attached',
      'battle.entry.holds_declared', 'battle.entry.holds_ready', 'battle.entry.combat_released'])
      ->and(array_unique(array_column($entry, 'battle')))->toBe([$this->battle->config->entryExecutionId]);
  })->with(['covered' => [true, false], 'direct' => [false, false], 'cancelled' => [true, true]]);

it('sends the resolved arena before scene attachment and only promotes usable early holds', function (string $outcome) {
  startEntryAssetHoldRenderer($this);
  $catalog = $this->root . '/Data/Presentation/battle.php';
  $arena = $this->root . '/entry-arena.png';
  $config = <<<'PHP'
  <?php
  use Ichiloto\Engine\Battle\Presentation\{BattleArenaDefinition, BattleCanvasLayout, BattlePresentationCatalog};
  use Ichiloto\Engine\Rendering\Presentation\Canvas\{CanvasImage, CanvasRectangle};
  return new BattlePresentationCatalog([
    'default' => new BattleArenaDefinition('Default', new CanvasImage('default', 'unused.png', new CanvasRectangle(0, 0, 1350, 720)),
      variants: ['woodland' => 'woodland']),
    'woodland' => new BattleArenaDefinition('Woodland', new CanvasImage('woodland', 'entry-arena.png', new CanvasRectangle(0, 0, 1350, 720))),
  ], [], [], new BattleCanvasLayout(1350, 720), defaultArena: 'default');
  PHP;
  file_put_contents($catalog, $config);
  \Tests\Support\Rendering\writeTestPng($arena, 8, 8);
  $this->battle->requiredEntryAsset = 'entry-test.png';
  try {
    $this->manager->loadBattleScene($this->party, $this->troop, extraSettings: ['battleTerrain' => 'woodland']);
    $this->runtime->present($this->field);
    $requests = $this->runtime->assetHolds->getDesiredRequests();
    expect($requests)->toHaveCount(1)->and($requests[0]->resource->asset)->toBe('entry-arena.png')
      ->and($this->manager->currentScene)->toBe($this->field)->and($this->game->engine->starts)->toBe(0);
    $early = $requests[0];
    $operations = array_merge(...array_map(static fn($message) => $message->payload['operations'] ?? [], $this->transport->sent));
    expect($operations)->toContain($early->createPutOperation());
    replyAssetWindow($this->runtime->assetHolds, [$early], $outcome === 'refused' ? 'refused' : 'held');
    if ($outcome === 'cancelled') {
      $this->manager->loadScene(EntryOtherFixture::class);
      expect($this->runtime->assetHolds->getDesiredRequests())->toBe([])
        ->and($this->game->engine->starts)->toBe(0);
      return;
    }
    if ($outcome === 'changed') { \Tests\Support\Rendering\writeTestPng($arena, 9, 8); }
    for ($tick = 0; $tick < 6; $tick++) { $this->manager->advance(1); }
    $requests = $this->battle->getBattleResourceRequests();
    $owned = array_find($requests, static fn($request) => $request->resource->asset === 'entry-arena.png');
    expect($owned)->not->toBeNull()
      ->and($owned === $early)->toBe($outcome === 'ready')
      ->and($this->runtime->assetHolds->getDesiredRequests())->toEqual($requests)
      ->and($this->battle->canPresentSceneFrame())->toBeFalse()
      ->and($this->game->engine->starts)->toBe(0);
    replyAssetWindow($this->runtime->assetHolds, $requests);
    $this->manager->advance(1);
    $this->manager->advance(1);
    expect($this->game->engine->starts)->toBe(1);
  } finally {
    unlink($arena);
    unlink($catalog);
  }
})->with(['ready', 'refused', 'changed', 'cancelled']);


it('restages a changed presentation while the field still owns the transition', function () {
  if (!function_exists('imagecreatefrompng')) { $this->markTestSkipped('Optional GD PNG inspection is unavailable.'); }
  $catalog = $this->root . '/Data/Presentation/battle.php';
  $path = $this->root . '/entry.png';
  $replacement = $this->root . '/replacement.png';
  file_put_contents($catalog, '<?php return new \Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog([], [], []);');
  $image = imagecreatetruecolor(8, 4);
  imagepng($image, $path);
  imagesetpixel($image, 3, 2, 0x00558899);
  imagepng($image, $replacement);
  $this->battle->entryPresentationAsset = 'entry.png';
  try {
    $this->manager->loadBattleScene($this->party, $this->troop);
    $this->manager->advance(1);
    $this->manager->advance(.1);
    expect($this->battle->entryPresentationsPrepared)->toBe(1)
      ->and($this->manager->currentScene)->toBe($this->field)
      ->and($this->battle->config)->toBeNull()
      ->and($this->battle->isStarted())->toBeFalse();
    rename($replacement, $path);
    $this->manager->advance(.1);
    expect($this->manager->currentScene)->toBe($this->field)
      ->and($this->battle->entryPresentationsPrepared)->toBe(1)
      ->and($this->battle->config)->toBeNull();
    $this->manager->advance(.1);
    expect($this->battle->entryPresentationsPrepared)->toBe(2)
      ->and($this->manager->currentScene)->toBe($this->field);
    $this->manager->advance(.1);
    expect($this->manager->currentScene)->toBe($this->battle)
      ->and($this->battle->entryPresentationsPrepared)->toBe(2)
      ->and($this->battle->config->entryRulesEvaluated())->toBeTrue()
      ->and($this->battle->state)->toBeInstanceOf(BattleStartState::class);
    $this->manager->advance(1);
    expect($this->game->engine->starts)->toBe(1);
  } finally {
    foreach ([$catalog, $path, $replacement] as $file) {
      if (is_file($file)) { unlink($file); }
    }
  }
});
