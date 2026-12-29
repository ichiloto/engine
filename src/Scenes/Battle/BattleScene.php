<?php

namespace Ichiloto\Engine\Scenes\Battle;

use Ichiloto\Engine\Core\Clocks\RuntimeClock;
use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\Progression\TutorialStartContext;

use Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog;
use Ichiloto\Engine\Battle\BattleResult;
use Ichiloto\Engine\Core\Interfaces\PlayActivitySourceInterface;
use Ichiloto\Engine\Core\PlayActivity;
use Ichiloto\Engine\Battle\BattleConclusion;
use Ichiloto\Engine\Battle\Events\BattleEventRunner;
use Ichiloto\Engine\Battle\Events\BattleOutcome;
use Ichiloto\Engine\Events\Interpreter\EventPresentationHostInterface;
use Ichiloto\Engine\Messaging\Storybook\StorybookDefinition;
use Ichiloto\Engine\UI\Interfaces\StorybookReadingCapacityProviderInterface;
use Ichiloto\Engine\UI\Modal\StorybookReadingCapacity;
use Ichiloto\Engine\Events\Interpreter\ModalEventPresentation;
use Ichiloto\Engine\Scenes\Battle\States\BattleEventState;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasUiAdapter;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleArtworkPreparation;
use Ichiloto\Engine\Battle\Presentation\BattleArtworkResidency;
use Ichiloto\Engine\Battle\Presentation\BattleFormationArtwork;
use Ichiloto\Engine\Battle\Presentation\BattleOpeningArtwork;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Battle\Presentation\BattlerPose;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattlePresentation;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattleHud;
use Ichiloto\Engine\Battle\Presentation\BattleHudSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleResultsSkin;
use Ichiloto\Engine\Audio\AudioManager;
use Ichiloto\Engine\Battle\Presentation\BattleResultsPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleProgression;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattleResults;
use Ichiloto\Engine\Battle\Presentation\BattlePauseSkin;
use Ichiloto\Engine\IO\InputManager;
use Ichiloto\Engine\UI\Accessibility;
use Ichiloto\Engine\UI\Modal\ModalManager;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedEngine;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\Traditional\States\PlayerActionState;
use Ichiloto\Engine\Rendering\Presentation\PresentationFallbackReport;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasProviderInterface;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Rendering\Presentation\PresentationSession;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;
use Ichiloto\Engine\Battle\Entry\BattleEntryRuleCatalog;
use Ichiloto\Engine\Battle\Entry\BattleEntryRuleRunner;
use Ichiloto\Engine\Core\GameState;
use Ichiloto\Engine\Battle\UI\BattleScreen;
use Ichiloto\Engine\Battle\UI\BattleResultWindow;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\Scenes\AbstractScene;
use Ichiloto\Engine\Scenes\Battle\States\BattleEndState;
use Ichiloto\Engine\Scenes\Battle\States\BattleDefeatState;
use Ichiloto\Engine\Scenes\Battle\States\BattlePauseState;
use Ichiloto\Engine\Scenes\Battle\States\BattleRunState;
use Ichiloto\Engine\Scenes\Battle\States\BattleSceneState;
use Ichiloto\Engine\Scenes\Battle\States\BattleStartState;
use Ichiloto\Engine\Scenes\Battle\States\BattleVictoryState;
use Ichiloto\Engine\Scenes\Interfaces\SceneConfigurationInterface;
use Ichiloto\Engine\Scenes\SceneStateContext;
use Closure;
use Override;
use Ichiloto\Engine\Util\Debug;
use RuntimeException;
use Throwable;
use Ichiloto\Engine\Rendering\Assets\AssetHoldPreparation;
use Ichiloto\Engine\Rendering\Assets\AssetHoldPrefetch;
use Ichiloto\Engine\Rendering\Presentation\SceneFrameReadinessInterface;
use Ichiloto\Engine\Rendering\Presentation\FrameSubmission;
use Ichiloto\Engine\Rendering\Presentation\SceneFrameSubmissionInterface;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use Ichiloto\Engine\Scenes\Game\GameScene;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Config\ProjectConfig;

/**
 * Represents a battle scene.
 *
 * @package Ichiloto\Engine\Scenes\Battle
 */
class BattleScene extends AbstractScene implements CanvasProviderInterface, PlayActivitySourceInterface, EventPresentationHostInterface,
  StorybookReadingCapacityProviderInterface, SceneFrameReadinessInterface, SceneFrameSubmissionInterface
{
  /** Runs the troop's event pages; null when the troop has none. */
  public private(set) ?BattleEventRunner $battleEvents = null;
  /** @var list<CharacterInterface> */
  public array $partyBattlers {
    get => $this->config?->partyRoster->battlers ?? $this->party->battlers->toArray();
  }
  public private(set) ?GraphicalBattlePresentation $graphicalPresentation = null;
  /** The menu theme whose control sets draw HUD hints, read once per asset root. */
  private ?MenuPresentationCatalog $controlsTheme = null;
  private ?string $controlsThemeRoot = null;
  public private(set) ?BattleCanvasLayout $battleUiLayout = null;
  public private(set) ?BattleResultsSkin $resultsSkin = null;
  public private(set) ?BattleResultsPlayback $resultsPlayback = null;
  public private(set) ?BattlePauseSkin $pauseSkin = null;
  private ?PresentationCanvas $resultsBattlefield = null;
  private ?AssetHoldPreparation $resultsArtwork = null;
  private ?PresentationFallbackReport $fallbackReport = null;
  /** The battle owns these leases through pause, commands and results, until stop or reconfiguration. */
  private ?AssetHoldPreparation $battleAssetPreparation = null;
  private ?BattleFormationArtwork $formationArtwork = null;
  private ?RendererTransportException $battleArtworkFailure = null;
  private bool $entryArtworkReady = false;
  private ?BattleOpeningArtwork $openingArtwork = null;
  private bool $battleResourceDeclarationQueued = false;
  private ?\Ichiloto\Engine\Battle\Presentation\BattleEffectResources $battleEffectResources = null;
  /** @var list<string> Actual skin/control bindings declared before optional render preparation. */
  private array $battleUiAssetPaths = [];

  /** Where this battle logs any part of its graphical presentation that falls back; one per configured battle. */
  public PresentationFallbackReport $presentationFallbacks {
    get => $this->graphicalPresentation?->fallbacks ?? ($this->fallbackReport ??= new PresentationFallbackReport());
  }

  public function beginResults(): void
  {
    $rewards = $this->result?->rewards;
    if ($rewards === null) { return; }
    $this->endResults();
    $layout = $this->graphicalPresentation?->layout ?? $this->battleUiLayout;
    if ($this->resultsSkin !== null && $layout !== null) {
      $field = array_values(array_filter(BattleCanvasUiAdapter::collect($this, $layout, true),
        static fn($layer) => $layer->id === 'battle-field'));
      $runtime = $this->getGame()->getRendererRuntime();
      try {
        PresentationSession::runForSession(
          fn(string $capability): bool => $runtime?->supports($capability) ?? false,
          function () use ($layout, $field, $runtime, $rewards): void {
            $battlefield = $this->graphicalPresentation?->frame()
              ?? new PresentationCanvas($layout->width, $layout->height, textLayers: $field);
            if ($runtime !== null) {
              $this->resultsSkin = GraphicalBattleResults::prepare($this->resultsSkin, $runtime->getAssetRoot(),
                $battlefield->images, $rewards);
            }
            $this->resultsBattlefield = $battlefield;
          });
      } catch (Throwable $failure) {
        $message = 'Results artwork unavailable; retaining terminal results: ' . $failure->getMessage();
        $this->presentationFallbacks->report($message, $failure);
        $this->resultsBattlefield = null;
      }
      if ($this->resultsBattlefield !== null && $runtime !== null) {
        $actors = array_map(static fn(BattleProgression $award): string => $award->after->actorId, $rewards->progression);
        $this->resultsArtwork = BattleArtworkResidency::prepareSkin($runtime,
          $this->resultsSkin->getAssetPaths($actors), $this->getBattleResourceRequests());
      }
    }
    // Only the graphical results animate their counts; the terminal projection shows final values.
    $this->resultsPlayback = new BattleResultsPlayback($rewards, Accessibility::prefersReducedMotion(),
      animatesCounts: $this->resultsBattlefield !== null,
      counterSound: AudioManager::getCurrentInstance()?->counterSound);
  }

  /** Timed battle presentation counts; completed results await idle-aware player input. */
  public function getPlayActivity(): PlayActivity
  {
    if ($this->state instanceof BattlePauseState || ModalManager::getInstance($this->getGame())->currentModal !== null
      || $this->getUI()->hasActiveModal) {
      return PlayActivity::PAUSED;
    }
    if ($this->state instanceof BattleVictoryState || $this->state instanceof BattleDefeatState) {
      if ($this->resultsPlayback !== null) {
        return $this->canPresentResultsFrame() && $this->resultsPlayback->isComplete() && !$this->resultsPlayback->isExiting()
          ? PlayActivity::PLAYING : PlayActivity::PRESENTING;
      }
      return ($this->resultWindow?->isComplete() ?? true) ? PlayActivity::PLAYING : PlayActivity::PRESENTING;
    }
    return $this->state instanceof BattleRunState ? PlayActivity::PLAYING : PlayActivity::PRESENTING;
  }

  public function endResults(): void
  {
    $this->resultsArtwork?->release();
    $this->resultsArtwork = null;
    $this->resultsPlayback?->releaseCounterTick();
    $this->resultsPlayback = null;
    $this->resultsBattlefield = null;
  }

  #[Override]
  public function stop(): void
  {
    try {
      $game = $this->getGame();
      $field = isset($game->sceneManager) ? $game->sceneManager->findScene(GameScene::class) : null;
      if ($field instanceof GameScene) {
        $field->tutorialDirector?->leaveContext(TutorialStartContext::BATTLE_COMMAND);
      }
      if (isset($game->engine) && $game->engine instanceof TurnBasedEngine && $this->ui !== null) {
        $game->engine->stopForScreen($this->ui);
      }
      $this->ui?->resumeTiming(discard: true);
      $this->startState?->exit();
      $this->battleEvents?->dispose();
      if ($this->pauseState?->hasOwnedResources()) { $this->pauseState->exit(); }
      $this->endResults();
    } finally {
      $this->releaseBattleResources();
      $this->config?->releaseContent();
      parent::stop();
    }
  }

  public function hasGraphicalResults(): bool
  {
    return $this->resultsPlayback !== null && $this->resultsSkin !== null && $this->resultsBattlefield !== null;
  }

  public function canPresentResultsFrame(): bool
  {
    return BattleArtworkResidency::pollReadiness($this->resultsArtwork, 'Results');
  }

  public function getPresentationCanvas(): ?PresentationCanvas
  {
    if ($this->state instanceof BattlePauseState) { return $this->state->canvas(); }
    if ($this->hasGraphicalResults()) {
      if (!$this->canPresentResultsFrame()) { return $this->resultsBattlefield; }
      try {
        return GraphicalBattleResults::frame($this->resultsBattlefield, $this->resultsSkin, $this->resultsPlayback,
          $this->findControlsTheme($this->getGame()->getRendererRuntime()?->getAssetRoot()));
      } catch (\InvalidArgumentException|RuntimeException $failure) {
        $this->presentationFallbacks->report('Results presentation retains terminal: ' . $failure->getMessage(), $failure);
        $this->resultsArtwork?->release();
        $this->resultsArtwork = null;
        $this->resultsPlayback->releaseCounterTick();
        $this->resultsBattlefield = null;
      }
    }
    $layout = $this->graphicalPresentation?->layout ?? $this->battleUiLayout;
    if ($layout === null) { return null; }
    $focus = null;
    if ($layout->skin !== null && $this->state instanceof BattleRunState) {
      $engine = $this->getGame()->engine;
      if ($engine instanceof TurnBasedEngine && $engine->state instanceof PlayerActionState) {
        $focus = $engine->state->getSelectionMode();
      }
    }
    $ui = BattleCanvasUiAdapter::collect($this, $layout, includeField: $this->graphicalPresentation === null);
    $hud = $this->ui === null ? null : BattleHudSnapshot::fromScreen($this->ui);
    if ($this->graphicalPresentation !== null) {
      return $this->graphicalPresentation->frame($this->ui?->fieldWindow, $ui, $hud, $focus,
        imageFlips: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_IMAGE_FLIP) ?? false,
        compositing: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_COMPOSITING) ?? false,
        maskFlips: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_IMAGE_ALPHA_FLIP) ?? false,
        imageTones: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_IMAGE_TONE) ?? false,
        imageRotation: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_IMAGE_ROTATION) ?? false,
        imageClips: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_CLIP_OPACITY) ?? false,
        coverageDabs: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_COVERAGE_DABS) ?? false,
        textureStrip: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_TEXTURE_STRIP) ?? false,
        bottomFade: $this->getGame()->getRendererRuntime()?->supports(RendererSessionConfig::CANVAS_IMAGE_BOTTOM_FADE) ?? false);
    }
    $root = $this->getGame()->getRendererRuntime()?->getAssetRoot();
    $composition = $hud === null ? null : GraphicalBattleHud::compose($layout, $hud, $focus,
      RuntimeClock::getSeconds(), $root, $this->findControlsTheme($root), $this->presentationFallbacks);
    return new PresentationCanvas($layout->width, $layout->height, $composition?->images ?? [],
      textLayers: [...$ui, ...($composition?->textLayers ?? [])]);
  }

  private function findControlsTheme(?string $root): ?MenuPresentationCatalog
  {
    if ($root !== null && $root !== $this->controlsThemeRoot) {
      $this->controlsThemeRoot = $root;
      try { $this->controlsTheme = MenuPresentationCatalog::load($root); }
      catch (\Throwable $error) { $this->controlsTheme = null; Debug::warn('Battle hints keep their text: ' . $error->getMessage()); }
    }
    return $root === null ? null : $this->controlsTheme;
  }

  /** Called when the incoming scene gains ownership. Renderer admission begins on its next update. */
  public function queueBattleResourcePreparation(): void
  {
    $this->battleResourceDeclarationQueued = $this->getGame()->getRendererRuntime()
      ?->supports(RendererSessionConfig::ASSET_HOLDS) ?? false;
  }

  private ?AssetHoldPrefetch $entryBackdropPrefetch = null;

  /** Promote the transition's exact backdrop through the scene's regular resource preparation. */
  public function prepareWithEntryBackdrop(AssetHoldPrefetch $prefetch): void
  {
    $this->entryBackdropPrefetch = $prefetch;
    try { $this->advanceBattleResourcePreparation(); }
    finally { $this->entryBackdropPrefetch = null; }
  }

  /** Transition and direct-entry updates share this one scene-owned preparation path. */
  public function advanceBattleResourcePreparation(): void
  {
    if ($this->battleResourceDeclarationQueued) { $this->prepareBattleResources(); }
    $this->openingArtwork?->advance();
  }

  /** Declare the scene-owned artwork before the first command; unsubscribed renderers retain their existing path. */
  public function prepareBattleResources(): void
  {
    $this->releaseBattleResources();
    $runtime = $this->getGame()->getRendererRuntime();
    if (!($runtime?->supports(RendererSessionConfig::ASSET_HOLDS) ?? false)) { return; }
    try {
      $additional = [];
      foreach ($this->battleUiAssetPaths as $asset) {
        $resource = new \Ichiloto\Engine\Rendering\Assets\AssetHoldResource($asset);
        $additional[$resource->getKey()] = $resource;
      }
      $effects = $this->getBattleEffectResources();
      $resources = $this->graphicalPresentation?->collectPersistentResources($additional, $effects) ?? $additional;
      if ($resources !== []) {
        $now = RuntimeClock::getSeconds();
        $prefetch = $this->entryBackdropPrefetch;
        $this->battleAssetPreparation = $prefetch?->usesLeases($runtime->assetHolds)
          ? $prefetch->prepareResources($resources, $now, null)
          : new AssetHoldPreparation($runtime->assetHolds, $resources, $now, null);
      }
      if ($this->graphicalPresentation !== null) {
        $this->formationArtwork = new BattleFormationArtwork($this->graphicalPresentation, $runtime->assetHolds);
        $this->pollFormationArtwork();
      }
      LatencyTrace::record('battle.entry.holds_declared',
        ['battle' => $this->config?->entryExecutionId, 'resources' => count($this->getBattleResourceRequests())]);
      if ($this->graphicalPresentation !== null && $effects !== null && $this->config !== null) {
        $this->openingArtwork = new BattleOpeningArtwork(
          $this->graphicalPresentation, $effects,
          [...$this->config->partyRoster->battlers, ...$this->config->troop->members->toArray()]);
      }
    } catch (\InvalidArgumentException|RuntimeException $failure) {
      $this->releaseBattleResources();
      throw $this->battleArtworkFailure = new RendererTransportException(
        'Battle resource preparation failed: ' . $failure->getMessage(), previous: $failure);
    }
  }

  /** @return list<\Ichiloto\Engine\Rendering\Assets\AssetHoldRequest> */
  public function getBattleResourceRequests(): array
  {
    return array_values(array_column([
      ...($this->battleAssetPreparation?->scope->getRequests() ?? []),
      ...($this->formationArtwork?->getRequests() ?? []),
    ], null, 'id'));
  }

  public function pollFormationArtwork(): bool
  {
    if ($this->battleArtworkFailure !== null) { throw $this->battleArtworkFailure; }
    try {
      $playback = isset($this->ui->fieldWindow) ? $this->ui->fieldWindow->getCommandPlayback() : null;
      return $this->formationArtwork?->pollReadiness($this->battleAssetPreparation?->scope->getRequests() ?? [],
        $playback) ?? true;
    } catch (\InvalidArgumentException|RuntimeException|RendererTransportException $failure) {
      $this->releaseBattleResources();
      throw $this->battleArtworkFailure = $failure instanceof RendererTransportException ? $failure
        : new RendererTransportException('Battle formation resource preparation failed: ' . $failure->getMessage(), previous: $failure);
    }
  }

  /** @param list<BattlerPose> $poses */
  public function takeOpeningArtworkPreparation(CharacterInterface $actor, array $poses,
    bool $requiresLandingRows = false): ?BattleArtworkPreparation
  {
    $opening = $this->openingArtwork;
    $this->openingArtwork = null;
    if ($requiresLandingRows) {
      $opening?->cancel();
      return null;
    }
    return $opening?->take($actor, $poses);
  }

  /** Battle-owned authored binding resolver shared by entry and semantic command focus. */
  public function getBattleEffectResources(): ?\Ichiloto\Engine\Battle\Presentation\BattleEffectResources
  {
    $runtime = $this->getGame()->getRendererRuntime();
    $content = $this->config?->getContent();
    if ($runtime === null || $content === null) { return null; }
    return $this->battleEffectResources ??= new \Ichiloto\Engine\Battle\Presentation\BattleEffectResources(
      $content->getAnimations(), new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary($content->assetRoot),
      $content->getSummons());
  }

  /** Readiness has no deadline: slow preparation never starts foreground decoding or advances combat. */
  public function pollBattleResourcePreparation(): bool
  {
    if ($this->battleResourceDeclarationQueued) { return false; }
    $preparation = $this->battleAssetPreparation;
    $formationReady = $this->pollFormationArtwork();
    try {
      if (!BattleArtworkResidency::pollReadiness($preparation, 'Battle') || !$formationReady) { return false; }
    } catch (RendererTransportException $failure) {
      $this->releaseBattleResources();
      throw $this->battleArtworkFailure = $failure;
    }
    if ($preparation === null && $this->formationArtwork === null) { return true; }
    if (!$this->entryArtworkReady) {
      $this->entryArtworkReady = true;
      LatencyTrace::record('battle.entry.holds_ready', ['battle' => $this->config?->entryExecutionId]);
    }
    return true;
  }

  /** The shared runtime retains the covered frame instead of submitting any unready battle art. */
  public function canPresentSceneFrame(): bool
  {
    if ($this->state instanceof BattlePauseState) { return $this->state->canPresentFrame(); }
    if (!$this->pollBattleResourcePreparation()) { return false; }
    return $this->canPresentResultsFrame() && (!isset($this->ui) || $this->ui->canPresentCommandFrame());
  }

  public function requestFrameSubmission(): ?FrameSubmission
  {
    if (!$this->state instanceof BattleRunState || !isset($this->ui->fieldWindow)) { return null; }
    return $this->ui->fieldWindow->getCommandPlayback()?->requestArenaSubmission();
  }

  private function releaseBattleResources(): void
  {
    $this->battleArtworkFailure = null;
    $this->battleResourceDeclarationQueued = false;
    $this->entryArtworkReady = false;
    $this->formationArtwork?->release();
    $this->formationArtwork = null;
    $this->battleAssetPreparation?->release();
    $this->battleAssetPreparation = null;
    $this->openingArtwork?->cancel();
    $this->openingArtwork = null;
    $this->battleEffectResources = null;
    if (isset($this->ui)) { $this->ui->releaseActionPrefetch(); }
  }

  /** Combat starts only after the scene owner's reveal, or immediately for Off/reduced motion. */
  public function completeGraphicalEntry(): void
  {
    if ($this->state instanceof BattleStartState && $this->getGame()->getRendererRuntime() !== null
      && $this->pollBattleResourcePreparation()) {
      LatencyTrace::record('battle.entry.combat_released', ['battle' => $this->config?->entryExecutionId]);
      $this->setState($this->runState);
    }
  }
  /**
   * @var BattleConfig|null The configuration of the scene.
   */
  protected(set) ?BattleConfig $config = null;
  /**
   * @var Party|null The party in the scene.
   */
  public ?Party $party {
    get {
      return $this->config->party ?? null;
    }
  }
  public ?Troop $troop {
    get {
      return $this->config->troop ?? null;
    }
  }
  public array $events {
    get {
      return $this->config->events ?? [];
    }
  }
  /**
   * @var BattleSceneState|null The state of the scene.
   */
  protected(set) ?BattleSceneState $state = null;
  /**
   * @var SceneStateContext|null The context of the scene state.
   */
  protected(set) ?SceneStateContext $sceneStateContext = null;

  // Battle Scene states
  /**
   * @var BattleEndState|null The end state of the scene.
   */
  protected(set) ?BattleEndState $endState = null;
  /**
   * @var BattleDefeatState|null The defeat state of the scene.
   */
  protected(set) ?BattleDefeatState $defeatState = null;
  /**
   * @var BattlePauseState|null The pause state of the scene.
   */
  protected(set) ?BattlePauseState $pauseState = null;
  /**
   * @var BattleRunState|null The run state of the scene.
   */
  protected(set) ?BattleRunState $runState = null;
  /**
   * @var BattleStartState|null The start state of the scene.
   */
  protected(set) ?BattleStartState $startState = null;
  /**
   * @var BattleEventState|null The state that runs troop event pages while the battle waits.
   */
  protected(set) ?BattleEventState $eventState = null;
  /**
   * @var BattleVictoryState|null The victory state of the scene.
   */
  protected(set) ?BattleVictoryState $victoryState = null;
  /**
   * @var BattleScreen|null The battle screen of the scene.
   */
  public ?BattleScreen $ui = null;
  /**
   * @var BattleResult|null The outcome of the current battle.
   */
  public ?BattleResult $result = null;
  /**
   * @var BattleResultWindow|null The result window shown at the end of battle.
   */
  public ?BattleResultWindow $resultWindow = null;
  /**
   * @var bool Whether the battle should transition to the game over scene.
   */
  public bool $shouldLoadGameOver = false;

  /**
   * @inheritDoc
   *
   * A battle may override the project-wide battle theme through the
   * `bgm` entry in its runtime settings (e.g. for boss encounters).
   */
  #[Override]
  public function getBackgroundMusic(): ?string
  {
    $track = $this->config->settings['bgm'] ?? null;

    if (is_string($track) && trim($track) !== '') {
      return trim($track);
    }

    return $this->getConfiguredBackgroundMusic('audio.bgm.battle');
  }

  /**
   * Returns the victory theme played while the battle results are shown.
   *
   * A battle may override the project-wide victory theme through the
   * `victory_bgm` entry in its runtime settings.
   *
   * @return string|null The victory track, or null when none is configured.
   */
  public function getVictoryMusic(): ?string
  {
    $track = $this->config->settings['victory_bgm'] ?? null;

    if (is_string($track) && trim($track) !== '') {
      return trim($track);
    }

    return $this->getConfiguredBackgroundMusic('audio.bgm.victory');
  }

  /**
   * Returns whether this battle explicitly returns to its caller on defeat.
   *
   * The default remains the existing game-over flow. Only event-authored
   * battles that pass `event_defeat_policy => continue` opt into returning a
   * defeat result to the suspended event session.
   */
  public function continuesAfterDefeat(): bool
  {
    return ($this->config?->settings['event_defeat_policy'] ?? 'game_over') === 'continue';
  }

  /**
   * Sets the state of the scene.
   *
   * @param BattleSceneState $state The state to set.
   * @return void
   */
  public function setState(BattleSceneState $state): void
  {
    $this->sceneStateContext = new SceneStateContext($this, $this->sceneStateContext);
    if (isset($this->ui)) { $this->ui->releaseActionPrefetch(); }
    $this->state?->exit();
    $this->state = $state;
    $this->state->enter();
  }

  /** Pause retains the running state and its engine context; it is not a new battle entry. */
  public function pauseBattle(): void
  {
    if (!$this->state instanceof BattleRunState || $this->pauseState === null
      || $this->getGame()->hasStopped() || $this->getGame()->sceneManager->currentScene !== $this) { return; }
    $this->ui->releaseActionPrefetch();
    $runtime = $this->getGame()->getRendererRuntime();
    $liveFrameReady = $runtime === null || $this->canPresentSceneFrame();
    $frame = $liveFrameReady ? $this->getPresentationCanvas() : null;
    $retained = !$liveFrameReady || $frame !== null
      ? $runtime?->retainSceneFrame($this, $this->pauseState, $frame) : null;
    $frame = $retained?->canvas ?? $frame;
    $this->pauseState->retainFrame($frame, $retained);
    try {
      $this->pauseState->prepareArtwork();
    } catch (\Throwable $failure) {
      $this->pauseState->exit();
      throw $failure;
    }
    $this->state->suspend();
    $this->state = $this->pauseState;
    $this->state->enter();
  }

  /**
   * Queues the troop's pages due at a battle check and pauses the battle to
   * run them. Called by the battle engine at the start of each turn and the
   * end of each battler's turn.
   *
   * @param int $turn The battle turn, 1 for the opening turn.
   * @param string $check The check's identity; each is evaluated once.
   * @return bool True when the battle paused for event pages.
   */
  public function runDueBattleEvents(int $turn, string $check): bool
  {
    if (!$this->state instanceof BattleRunState || $this->eventState === null
      || !($this->battleEvents?->queueDuePages($turn, $check) ?? false)) { return false; }
    // Like pause, event pages retain the running state and its engine context.
    $this->ui->releaseActionPrefetch();
    $this->state->suspend();
    $this->state = $this->eventState;
    $this->state->enter();
    return true;
  }

  /** Resumes the battle after its event pages, or ends it with the outcome a page asked for. */
  public function finishBattleEvents(): void
  {
    if (!$this->state instanceof BattleEventState || $this->runState === null) { return; }
    $this->state->exit();
    InputManager::resetState(true);
    $this->state = $this->runState;
    $this->state->resume();
    $outcome = $this->battleEvents?->requestedOutcome;
    if ($outcome === null || $this->party === null || $this->troop === null) { return; }
    if ($outcome === BattleOutcome::VICTORY) {
      // The battle is won outright: every enemy still fighting counts as defeated, without a knockout.
      foreach ($this->troop->members->toArray() as $enemy) { $enemy->concede(); }
    }
    (new BattleConclusion($this->getGame(), $this->party, $this->troop))->conclude($this, $outcome);
  }

  /** Event page dialogue closes over the battle, so the battle redraws. */
  public function restoreAfterEventOverlay(): void
  {
    if ($this->state instanceof BattleEventState) { Console::recomposeFrame(fn() => $this->ui?->refresh()); }
  }

  /** A book opened by a battle event reads over the battle canvas its modals compose on. */
  public function getStorybookReadingCapacity(StorybookDefinition $book): ?StorybookReadingCapacity
  {
    $layout = $this->graphicalPresentation?->layout ?? $this->battleUiLayout;
    return $this->getGame()->getRendererRuntime()?->getStorybookReadingCapacity($book, $layout?->width, $layout?->height);
  }

  public function resumeBattle(): void
  {
    if (!$this->state instanceof BattlePauseState || $this->runState === null
      || $this->state->menu === null
      || $this->getGame()->hasStopped() || $this->getGame()->sceneManager->currentScene !== $this) { return; }
    try {
      $this->state->restoreRetainedFrame();
    } finally {
      $this->state->exit();
    }
    InputManager::resetState(true);
    $this->state = $this->runState;
    $this->state->resume();
    Console::recomposeFrame(fn() => $this->ui?->refresh());
  }

  /**
   * @inheritDoc
   */
  #[Override]
  public function configure(SceneConfigurationInterface $config): void
  {
    if (! $config instanceof BattleConfig) {
      throw new RuntimeException('Invalid configuration type.');
    }

    $runtime = $this->getGame()->getRendererRuntime();
    PresentationSession::runForSession(
      fn(string $capability): bool => $runtime?->supports($capability) ?? false,
      fn() => $this->configureBattle($config));
  }

  private ?BattleEntryPresentation $preparedEntryPresentation = null;

  public function prepareEntryPresentation(BattleConfig $config): BattleEntryPresentation
  {
    $runtime = $this->getGame()->getRendererRuntime();
    return PresentationSession::runForSession(
      fn(string $capability): bool => $runtime?->supports($capability) ?? false,
      fn(): BattleEntryPresentation => $this->buildEntryPresentation($config));
  }

  /** The scene configure entry point consumes its validated presentation during the swap. */
  public function runWithEntryPresentation(BattleEntryPresentation $presentation, Closure $swap): void
  {
    if ($this->preparedEntryPresentation !== null) {
      throw new \LogicException('This battle already owns a prepared presentation.');
    }
    $this->preparedEntryPresentation = $presentation;
    try { $swap(); }
    finally { $this->preparedEntryPresentation = null; }
  }

  private function buildEntryPresentation(BattleConfig $config): BattleEntryPresentation
  {
    $presentation = null;
    $layout = null;
    $resultsSkin = null;
    $pauseSkin = null;
    $runtime = $this->getGame()->getRendererRuntime();
    $uiAssetPaths = [];
    // Terminal play never loads the optional catalog or inspects any PNG.
    // Graphical presentation is optional by contract: any failure while
    // assembling it - a stale crop, a missing texture, an undersized skin,
    // a missing capability - is logged loudly and the battle degrades to
    // the terminal presentation instead of failing to start. Presentation
    // must never change whether combat happens.
    if ($runtime !== null) {
      try {
        $catalog = BattlePresentationCatalog::load($runtime->getAssetRoot());
      if ($catalog === null && isset($config->settings['battleArena'])) {
        throw new RuntimeException('An explicit battleArena requires a battle presentation catalog.');
      }
      if ($catalog !== null) {
        $uiAssetPaths = [...($catalog->ui?->skin?->getAssetPaths() ?? []),
          ...($this->findControlsTheme($runtime->getAssetRoot())?->getControlAssetPaths() ?? [])];
        $presentation = GraphicalBattlePresentation::prepare($config, $catalog, $runtime->getAssetRoot(),
          ProjectConfig::findForGame($this->getGame()));
        $layout = $presentation?->layout ?? $catalog->ui;
        $resultsSkin = $catalog->results;
        $pauseSkin = $catalog->pause;
        if ($pauseSkin !== null) {
          try {
            if ($layout === null || $layout->width < 520 || $layout->height < 320) {
              throw new RuntimeException('The Pause skin requires a battle canvas of at least 520 by 320.');
            }
          } catch (Throwable $failure) {
            if ($runtime->supports(RendererSessionConfig::ASSET_HOLDS)) { throw $failure; }
            (new PresentationFallbackReport())->report(
              'Pause artwork unavailable; retaining the default pause menu: ' . $failure->getMessage(), $failure);
            $pauseSkin = null;
          }
        }
        try {
          if ($resultsSkin !== null && ($layout === null || $layout->width !== PresentationCanvas::DEFAULT_WIDTH || $layout->height !== PresentationCanvas::DEFAULT_HEIGHT)) {
            throw new RuntimeException(sprintf('The Results skin requires a %d by %d battle canvas.', PresentationCanvas::DEFAULT_WIDTH, PresentationCanvas::DEFAULT_HEIGHT));
          }
          if ($resultsSkin !== null) {
            foreach ([RendererSessionConfig::GRAPHICAL_CANVAS, RendererSessionConfig::SPRITE_SOURCE_RECT,
              RendererSessionConfig::CANVAS_CLIP_OPACITY, RendererSessionConfig::CANVAS_GLYPH_EFFECTS] as $capability) {
              if (!$runtime->supports($capability)) { throw new RuntimeException('Results require negotiated ' . $capability); }
            }
          }
        } catch (Throwable $failure) {
          if ($runtime->supports(RendererSessionConfig::ASSET_HOLDS)) { throw $failure; }
          $message = 'Results artwork unavailable; retaining terminal results: ' . $failure->getMessage();
          (new PresentationFallbackReport())->report($message, $failure);
          $resultsSkin = null;
        }
        if ($presentation === null && $layout !== null) {
          GraphicalBattleHud::preflight($layout, $runtime->getAssetRoot());
        }
        $capabilities = $presentation?->requiredCapabilities()
          ?? ($layout === null ? [] : [RendererSessionConfig::SPRITE_SOURCE_RECT, ...$catalog->requiredCapabilities()]);
        $capabilities = array_unique([...$capabilities, ...($resultsSkin === null ? [] :
          [RendererSessionConfig::GRAPHICAL_CANVAS, RendererSessionConfig::SPRITE_SOURCE_RECT,
            RendererSessionConfig::CANVAS_CLIP_OPACITY, RendererSessionConfig::CANVAS_GLYPH_EFFECTS])]);
        foreach ($capabilities as $capability) {
          if (!$runtime->supports($capability)) {
            throw new RuntimeException("Configured graphical battles require the negotiated {$capability} capability.");
          }
        }
      }
      } catch (Throwable $presentationFailure) {
        if ($runtime->supports(RendererSessionConfig::ASSET_HOLDS)) {
          throw new RendererTransportException('Battle presentation preparation failed: '
            . $presentationFailure->getMessage(), previous: $presentationFailure);
        }
        Debug::error(sprintf(
          'Graphical battle presentation degraded to the terminal presentation: %s',
          $presentationFailure->getMessage(),
        ));
        $presentation = null;
        $layout = null;
        $resultsSkin = null;
        $pauseSkin = null;
      }
    }
    return new BattleEntryPresentation($config, $runtime, $presentation, $layout, $resultsSkin, $pauseSkin,
      array_values(array_unique($uiAssetPaths)));
  }

  private function configureBattle(BattleConfig $config): void
  {
    $presentation = $this->preparedEntryPresentation;
    $this->preparedEntryPresentation = null;
    if ($presentation === null || $presentation->config !== $config
      || $presentation->runtime !== $this->getGame()->getRendererRuntime()) {
      $presentation = $this->buildEntryPresentation($config);
    }
    $this->fallbackReport = null;
    $this->releaseBattleResources();
    $this->graphicalPresentation = $presentation->battlefield;
    $this->battleUiAssetPaths = $presentation->assetPaths;
    $this->battleUiLayout = $presentation->layout;
    $this->resultsSkin = $presentation->results;
    $this->pauseSkin = $presentation->pause;
    if ($this->pauseState?->hasOwnedResources()) { $this->pauseState->exit(); }
    $this->endResults();

    $config->bindContent($this->getGame()->getProjectAssetRoot());
    $this->config = $config;
    $this->result = null;
    $this->resultWindow = null;
    $this->shouldLoadGameOver = false;
    $gameScene = $this->getGame()->sceneManager->findScene(GameScene::class);
    $worldState = $config->testWorldState ?? ($gameScene instanceof GameScene
      ? $gameScene->gameState : new GameState($this->getGame()->getWorldAbilities()));
    $loader = $this->getGame()->getBoundGameLoader();
    $catalog = $loader?->getBattleEntryRules() ?? (ConfigStore::has(BattleEntryRuleCatalog::class)
      ? ConfigStore::get(BattleEntryRuleCatalog::class)
      : BattleEntryRuleCatalog::empty());

    if (! $catalog instanceof BattleEntryRuleCatalog) {
      throw new RuntimeException('The configured battle-entry rule catalog is invalid.');
    }

    (new BattleEntryRuleRunner($catalog))->apply($config, $worldState);
    $this->battleEvents = $config->troop->eventPages === [] || !$gameScene instanceof GameScene ? null
      : new BattleEventRunner($config->troop, fn(): array => $this->partyBattlers, $gameScene, $config->party,
        new ModalEventPresentation($this), fn() => $this->ui?->refreshField(), $loader?->getScriptCommands());
    $this->initializeBattleSceneStates();
    try {
      $this->setState($this->startState);
    } catch (Throwable $error) {
      $config->releaseContent();
      throw $error;
    }
  }

  /**
   * @inheritDoc
   */
  public function update(): void
  {
    if ($this->getGame()->hasStopped() || $this->getGame()->sceneManager->currentScene !== $this) { return; }
    $this->advanceBattleResourcePreparation();
    if ($this->state instanceof BattlePauseState) {
      $this->state->execute($this->sceneStateContext);
      return;
    }
    parent::update();
    if ($this->getGame()->hasStopped() || $this->getGame()->sceneManager->currentScene !== $this) { return; }
    if (!$this->state) {
        throw new RuntimeException('Battle scene state is not initialized.');
    }
    $this->state->execute($this->sceneStateContext);
  }

  /**
   * Restores the active battle composition after a blocking overlay.
   *
   * Notifications and modals may cover battle cells while the scene is
   * suspended. The field scene already redraws on resume; battles must obey
   * the same lifecycle contract instead of depending on a later command or
   * ATB update to repaint only part of the UI.
   */
  #[Override]
  public function resume(): void
  {
    if ($this->getGame()->hasStopped() || $this->getGame()->sceneManager->currentScene !== $this) { return; }
    parent::resume();

    if ($this->state instanceof BattlePauseState) {
      if ($this->state->menu === null) { return; }
      Console::recomposeFrame(fn() => $this->ui?->refresh());
      $this->state->resume();
      return;
    }
    $this->state?->resume();

    if (! $this->ui || $this->state instanceof BattleStartState) {
      return;
    }

    if ($this->state instanceof BattleVictoryState || $this->state instanceof BattleDefeatState) {
      $this->ui->renderField();
      $this->ui->hideControls();
      $this->resultWindow?->render();
      return;
    }

    $this->ui->refresh();
  }

  /**
   * Forwards suspension to the active battle state.
   */
  #[Override]
  public function suspend(): void
  {
    parent::suspend();
    $this->state?->suspend();
  }

  /**
   * @inheritDoc
   */
  #[Override]
  public function onScreenResize(int $width, int $height): void
  {
    parent::onScreenResize($width, $height);

    if (! $this->ui) {
      return;
    }

    $this->ui->refreshLayout();
    $this->resultWindow?->refreshLayout();

    if ($this->state instanceof BattleStartState) {
      $this->state->refreshIntroPresentation();
      return;
    }
    Console::clear();

    if ($this->state instanceof BattleVictoryState || $this->state instanceof BattleDefeatState) {
      $this->ui->renderField();
      $this->ui->hideControls();

      if ($this->resultWindow) {
        $this->resultWindow->render();
      }
      return;
    }

    $this->ui->refresh();

    if ($this->state instanceof BattlePauseState) {
      $this->state->render();
    }
  }

  /**
   * Initializes the battle scene states.
   *
   * @return void
   */
  protected function initializeBattleSceneStates(): void
  {
    $this->sceneStateContext = new SceneStateContext($this);
    $this->endState = new BattleEndState($this->sceneStateContext);
    $this->defeatState = new BattleDefeatState($this->sceneStateContext);
    $this->pauseState = new BattlePauseState($this->sceneStateContext);
    $this->runState = new BattleRunState($this->sceneStateContext);
    $this->startState = new BattleStartState($this->sceneStateContext);
    $this->victoryState = new BattleVictoryState($this->sceneStateContext);
    $this->eventState = new BattleEventState($this->sceneStateContext);
  }
}
