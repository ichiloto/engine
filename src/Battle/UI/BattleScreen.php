<?php

namespace Ichiloto\Engine\Battle\UI;

use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Battle\BattlePacing;
use Ichiloto\Engine\Battle\Presentation\BattlerPose;
use Ichiloto\Engine\Battle\Presentation\BattleArtworkPreparation;
use Ichiloto\Engine\Battle\Presentation\BattlePoseRole;
use Ichiloto\Engine\Battle\UI\States\BattleScreenState;
use Ichiloto\Engine\Battle\UI\States\PlayerActionState;
use Ichiloto\Engine\Core\Interfaces\CanRender;
use Ichiloto\Engine\Core\Interfaces\CanUpdate;
use Ichiloto\Engine\Core\Rect;
use Ichiloto\Engine\Core\Time;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\Entities\Party;
use Ichiloto\Engine\Entities\Troop;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\IO\Enumerations\Color;
use Ichiloto\Engine\Rendering\Camera;
use Ichiloto\Engine\Scenes\Battle\BattleScene;
use Ichiloto\Engine\UI\Windows\BorderPacks\DefaultBorderPack;
use Ichiloto\Engine\UI\Windows\Interfaces\BorderPackInterface;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use InvalidArgumentException;
use RuntimeException;

/**
 * Class BattleScreen. Represents the battle screen.
 *
 * @package Ichiloto\Engine\Battle\UI
 */
class BattleScreen implements CanRender, CanUpdate
{
  /** Optional return-only timeout; required image resources wait for actual feedback. */
  public const float RESOURCE_PREPARATION_TIMEOUT_SECONDS = 2.0;
  private ?\Ichiloto\Engine\Rendering\Assets\AssetHoldPrefetch $actionPrefetch = null;

  /**
   * The width of the battle screen.
   */
  const int WIDTH = 135;
  /**
   * The height of the battle screen.
   */
  const int HEIGHT = 36;
  /**
   * @var Rect The dimensions of the screen.
   */
  protected(set) Rect $screenDimensions;
  /**
   * @var BattleCharacterNameWindow The character name window.
   */
  protected(set) BattleCharacterNameWindow $characterNameWindow;
  /**
   * @var BattleCharacterStatusWindow The character status window.
   */
  protected(set) BattleCharacterStatusWindow $characterStatusWindow;
  /**
   * @var BattleCommandContextWindow The command context window.
   */
  protected(set) BattleCommandContextWindow $commandContextWindow;
  /**
   * @var BattleCommandWindow The command window.
   */
  protected(set) BattleCommandWindow $commandWindow;
  /**
   * @var BattleFieldWindow The field window.
   */
  protected(set) BattleFieldWindow $fieldWindow;
  /**
   * @var BattleMessageWindow The message window for the battle screen.
   */
  protected(set) BattleMessageWindow $messageWindow;
  /**
   * @var BorderPackInterface The border pack for the battle screen.
   */
  protected(set) BorderPackInterface $borderPack;
  /**
   * @var Party The party in the battle scene.
   */
  public Party $party {
    get {
      return $this->battleScene->party ?? throw new RuntimeException('The party is not set in the battle scene.');
    }
  }
  /** @var list<CharacterInterface> */
  public array $partyBattlers { get => $this->battleScene->partyBattlers; }

  public function getBattleConfig(): ?\Ichiloto\Engine\Scenes\Battle\BattleConfig
  {
    return isset($this->battleScene) ? $this->battleScene->config : null;
  }
  /**
   * @var Troop The troop in the battle scene.
   */
  public Troop $troop {
    get {
      return $this->battleScene->troop ?? throw new RuntimeException('The troop is not set in the battle scene.');
    }
  }
  /**
   * @var BattleScreenState|null The state of the battle screen.
   */
  protected(set) ?BattleScreenState $state = null;
  /**
   * @var bool Whether the battle screen is alerting.
   */
  protected bool $isAlerting = false {
    get {
      return $this->isAlerting;
    }

    set {
      $this->isAlerting = $value;

      if ($this->isAlerting) {
        $this->alertHideTime = Time::getTime() + $this->alertDuration;
      } else {
        $this->hideMessage();
      }
    }
  }
  /**
   * @var float The duration of the message.
   */
  protected float $alertDuration = 3.0; // seconds
  /**
   * @var BattlePacing The active pacing profile.
   */
  protected BattlePacing $pacing;
  /**
   * @var Color The configured selection highlight color.
   */
  protected Color $selectionColor;
  /**
   * @var float The time to hide the message.
   */
  protected float $alertHideTime = 0;
  private ?float $pausedAt = null;

  public function pauseTiming(): void
  {
    $this->pausedAt ??= Time::getTime();
    $this->fieldWindow->pauseTiming();
  }

  /** Shift only this owner's live deadline; disposal just drops the pause marker. */
  public function resumeTiming(bool $discard = false): void
  {
    if ($this->pausedAt !== null && !$discard && $this->isAlerting) {
      $this->alertHideTime += max(0, Time::getTime() - $this->pausedAt);
    }
    $this->pausedAt = null;
    if (isset($this->fieldWindow)) { $this->fieldWindow->resumeTiming($discard); }
  }
  /**
   * @var bool Whether the info panel is visible.
   */
  protected bool $isMessageVisible = false;
  private bool $controlsVisible = false;
  /**
   * @var Camera The camera.
   */
  public Camera $camera {
    get {
      return $this->battleScene->camera;
    }
  }
  /**
   * @var CharacterInterface|null The active character.
   */
  public ?CharacterInterface $activeCharacter = null;
  protected(set) PlayerActionState $playerActionState;

  /**
   * Create a new instance of the battle screen.
   *
   * @param BattleScene $battleScene The battle scene.
   */
  public function __construct(protected BattleScene $battleScene)
  {
    $this->screenDimensions = $this->resolveScreenDimensions();
    $configuration = ProjectConfig::findForGame($battleScene->getGame());
    $borderPack = $configuration?->get('ui.menu.border', new DefaultBorderPack()) ?? new DefaultBorderPack();

    if (! $borderPack instanceof BorderPackInterface) {
      throw new InvalidArgumentException('The border pack must implement the BorderPackInterface.');
    }

    $this->borderPack = $borderPack;
    $this->pacing = BattlePacing::fromConfig($configuration);
    $this->selectionColor = $this->resolveSelectionColor(
      $configuration?->get('ui.battle.selection_color', Color::LIGHT_BLUE)
    );
    $this->alertDuration = $this->pacing->getMessageDurationSeconds();
    $this->initializeWindows();
    $this->initializeScreenStates();
  }

  /**
   * Initialize the windows for the battle screen.
   *
   * @return void
   */
  protected function initializeWindows(): void
  {
    $this->fieldWindow = new BattleFieldWindow($this);
    $game = $this->battleScene->getGame();
    $this->fieldWindow->setConditionEffects(\Ichiloto\Engine\Battle\Presentation\BattleConditionEffects::createFromConfig(
      new \Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary($game->getProjectAssetRoot()),
      ProjectConfig::findForGame($game)));
    $this->messageWindow = new BattleMessageWindow($this);
    $this->commandWindow = new BattleCommandWindow($this);
    $this->commandContextWindow = new BattleCommandContextWindow($this);
    $this->characterNameWindow = new BattleCharacterNameWindow($this);
    $this->characterStatusWindow = new BattleCharacterStatusWindow($this, $this->battleScene->camera);
  }

  /**
   * Hide the controls for the battle screen.
   *
   * @return void
   */
  public function hideControls(): void
  {
    $this->controlsVisible = false;
    $this->commandWindow->erase();
    $this->commandContextWindow->erase();
    $this->characterNameWindow->erase();
    $this->characterStatusWindow->erase();
  }

  /**
   * Show the controls for the battle screen.
   *
   * @return void
   */
  public function showControls(): void
  {
    $this->controlsVisible = true;
    $this->commandWindow->render();
    $this->commandContextWindow->render();
    $this->characterNameWindow->render();
    $this->characterStatusWindow->render();
  }

  /**
   * Set the state of the battle scene.
   *
   * @param BattleScreenState $state The state of the battle scene.
   * @return void
   */
  public function setState(BattleScreenState $state): void
  {
     $this->state?->exit();
     $this->state = $state;
     $this->state->enter();
  }

  /**
   * @inheritDoc
   */
  public function render(): void
  {
    $this->renderField();
    $this->showControls();
  }

  /**
   * @inheritDoc
   */
  public function erase(): void
  {
    $this->fieldWindow->erase();
    $this->isMessageVisible = false;
    $this->messageWindow->hide();
    $this->hideControls();
  }

  /**
   * @inheritDoc
   */
  public function update(): void
  {
    $this->fieldWindow->advancePoseTime(Time::getDeltaTime());
    $this->state?->update();

    if ($this->isAlerting) {
      if (Time::getTime() >= $this->alertHideTime) {
        $this->isAlerting = false;
      }
    }
  }

  /**
   * Show an alert message on the battle screen.
   *
   * @param string $text The text to display.
   * @return void
   */
  public function alert(string $text): void
  {
    $this->showMessage($text);
    $this->isAlerting = true;
  }

  /**
   * Shows the provided text in the info panel until it is hidden.
   *
   * @param string $text The text to display.
   * @return void
   */
  public function showMessage(string $text): void
  {
    if ($this->isAlerting) {
      $this->isAlerting = false;
    }

    $this->isMessageVisible = true;
    $this->messageWindow->setText($text);
  }

  /**
   * Hides the info panel.
   *
   * @return void
   */
  public function hideMessage(): void
  {
    if (! $this->isMessageVisible) {
      return;
    }

    Console::updateFrame(function (): void {
      $this->isMessageVisible = false;
      $this->messageWindow->hide();
      $this->recomposeField();
    });
  }

  /**
   * Returns the pacing profile for the battle screen.
   *
   * @return BattlePacing
   */
  public function getPacing(): BattlePacing
  {
    return $this->pacing;
  }

  public function usesGraphicalField(): bool
  {
    return isset($this->battleScene) && $this->battleScene->graphicalPresentation !== null;
  }

  public function getActionPose(CharacterInterface $battler, BattlePoseRole $role, ?int $animationId = null): ?BattlerPose
  {
    $presentation = isset($this->battleScene) ? $this->battleScene->graphicalPresentation : null;
    return $animationId === null ? $presentation?->getPose($battler, $role)
      : $presentation?->getAnimationPose($battler, $animationId);
  }

  public function bindCommandPosePoints(\Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback $playback): void
  {
    if (!$playback->plan->requiresGraphicalAnchorCapture() || !$this->usesGraphicalField()) { return; }
    $this->battleScene->graphicalPresentation?->bindCommandPosePoints($playback,
      \Ichiloto\Engine\UI\Accessibility::prefersReducedMotion(), $this->fieldWindow->getPoseElapsedSeconds());
  }

  /** @var list<BattlerPose> */
  private array $focusedPoses = [];
  private ?CharacterInterface $focusedActor = null;
  private bool $focusedLandingRows = false;
  private ?BattleArtworkPreparation $focusedArtwork = null;

  /** Transfer the source preparation to the committed command before travel geometry is resolved. */
  public function takeActionArtworkPreparation(CharacterInterface $actor, ?int $animationId,
    BattlePoseRole $role = BattlePoseRole::ATTACK, ActionMovement $movement = ActionMovement::STEP): ?BattleArtworkPreparation
  {
    $presentation = $this->battleScene->graphicalPresentation ?? null;
    $reducedMotion = \Ichiloto\Engine\UI\Accessibility::prefersReducedMotion();
    $poses = $presentation?->getCommandPoses($actor, $animationId, $role, $movement, $reducedMotion) ?? [];
    $landingRows = !$reducedMotion && $movement === ActionMovement::FLASH_STEP_PAST_TARGET;
    if ($this->matchesFocusedArtwork($actor, $poses, $landingRows)) {
      $artwork = $this->focusedArtwork;
      $this->focusedArtwork = null;
      $this->clearFocusedArtwork();
      return $artwork;
    }
    $this->clearFocusedArtwork();
    return $poses === [] ? null : $this->prepareSelectedArtwork($actor, $poses, $landingRows);
  }

  /** @param list<BattlerPose> $poses */
  private function matchesFocusedArtwork(CharacterInterface $actor, array $poses, bool $landingRows): bool
  {
    return $actor === $this->focusedActor && $poses === $this->focusedPoses
      && $landingRows === $this->focusedLandingRows;
  }

  /** @param list<BattlerPose> $poses */
  private function prepareSelectedArtwork(CharacterInterface $actor, array $poses, bool $landingRows): BattleArtworkPreparation
  {
    $presentation = $this->battleScene->graphicalPresentation;
    if ($landingRows) { return $presentation->prepareCommandArtwork($poses, landingActor: $actor); }
    return $this->battleScene->takeOpeningArtworkPreparation($actor, $poses)
      ?? $presentation->prepareCommandArtwork($poses);
  }

  private function clearFocusedArtwork(): void
  {
    $this->focusedArtwork?->cancel();
    $this->focusedArtwork = null;
    $this->focusedPoses = [];
    $this->focusedActor = null;
    $this->focusedLandingRows = false;
  }

  /** Called only by the semantic selection owner; no drawing path discovers or loads future actions. */
  public function prefetchActionResources(?CharacterInterface $actor, ?\Ichiloto\Engine\Battle\BattleAction $action): void
  {
    if ($actor === null || $action === null || !$this->usesGraphicalField()) { $this->releaseActionPrefetch(); return; }
    $runtime = $this->battleScene->getGame()->getRendererRuntime();
    if (!($runtime?->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::ASSET_HOLDS) ?? false)) {
      $this->releaseActionPrefetch(); return;
    }
    $effects = $this->battleScene->getBattleEffectResources();
    $reducedMotion = \Ichiloto\Engine\UI\Accessibility::prefersReducedMotion();
    $this->getActionPrefetch($runtime)->selectResources($effects->getActionSelectionKey($actor, $action, $reducedMotion),
      function () use ($effects, $actor, $action, $reducedMotion): array {
        $presentation = $this->battleScene->graphicalPresentation;
        $animation = $effects->getActionAnimationForPreparation($actor, $action);
        $poses = $presentation->getCommandPoses($actor, $animation?->id, BattlePoseRole::getForAction($action),
          $animation?->movement ?? ActionMovement::STEP, $reducedMotion);
        $landingRows = !$reducedMotion && $animation?->movement === ActionMovement::FLASH_STEP_PAST_TARGET;
        if (!$this->matchesFocusedArtwork($actor, $poses, $landingRows)) {
          $this->clearFocusedArtwork();
          if ($poses !== []) {
            $this->focusedPoses = $poses;
            $this->focusedActor = $actor;
            $this->focusedLandingRows = $landingRows;
            $this->focusedArtwork = $this->prepareSelectedArtwork($actor, $poses, $landingRows);
            $this->focusedArtwork->poll();
          }
        }
        $resources = $effects->collectActionPrefetchResources($actor, $action, $reducedMotion);
        foreach ($poses as $pose) {
          $resources = array_replace($resources, $presentation->collectActionPoseResources($actor, $pose, $reducedMotion));
        }
        return $resources;
      },
      $this->battleScene->getBattleResourceRequests());
    $this->focusedArtwork?->pollWhilePending();
  }

  private function getActionPrefetch(\Ichiloto\Engine\Rendering\Runtime\RendererRuntime $runtime): \Ichiloto\Engine\Rendering\Assets\AssetHoldPrefetch
  {
    if ($this->actionPrefetch === null || !$this->actionPrefetch->usesLeases($runtime->assetHolds)) {
      $this->releaseActionPrefetch();
      $this->actionPrefetch = new \Ichiloto\Engine\Rendering\Assets\AssetHoldPrefetch($runtime->assetHolds);
    }
    return $this->actionPrefetch;
  }

  public function releaseActionPrefetch(): void
  {
    $this->actionPrefetch?->clear();
    $this->actionPrefetch = null;
    $this->clearFocusedArtwork();
  }

  private ?\Ichiloto\Engine\Battle\Presentation\BattleCommandResourceStream $commandResourceStream = null;

  public function createCommandResourceStream(\Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback $playback,
    float $startedAt): ?\Ichiloto\Engine\Battle\Presentation\BattleCommandResourceStream
  {
    if (!$this->usesGraphicalField()) { return null; }
    $runtime = $this->battleScene->getGame()->getRendererRuntime();
    if (!($runtime?->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::ASSET_HOLDS) ?? false)) { return null; }
    $hasScaledField = $runtime->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::SCALED_CANVAS_HOLDS)
      && \Ichiloto\Engine\Battle\Presentation\BattleFieldMotion::getScaledFrames($playback, false) !== [];
    if (!$hasScaledField && !$playback->plan->requiresImagePreparation()
      && !$this->battleScene->graphicalPresentation->hasInterceptionPresentation()
      && $this->battleScene->graphicalPresentation->getPlaybackOwnedPoses($playback) === []) { return null; }
    return new \Ichiloto\Engine\Battle\Presentation\BattleCommandResourceStream($playback, $runtime->assetHolds,
      $runtime->getAssetRoot(), fn(): array => $this->collectCommandReturnResources($playback, $runtime),
      fn(): array => $this->battleScene->getBattleResourceRequests(),
      \Ichiloto\Engine\UI\Accessibility::prefersReducedMotion(...), $this->getActionPrefetch($runtime), $startedAt,
      $hasScaledField ? fn(array $scales): array => $this->battleScene->graphicalPresentation->collectScaledFieldResources($playback,
        $scales, $this->fieldWindow->getPoseElapsedSeconds(),
        $runtime->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::CANVAS_IMAGE_FLIP),
        $runtime->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::CANVAS_IMAGE_BOTTOM_FADE)) : null,
      arena: $this->battleScene->graphicalPresentation->arena);
  }

  public function setCommandResourceStream(\Ichiloto\Engine\Battle\Presentation\BattleCommandResourceStream $stream): void
  {
    if ($this->commandResourceStream !== null && $this->commandResourceStream !== $stream) {
      throw new \LogicException('The active battle command already owns its resource stream.');
    }
    $this->commandResourceStream = $stream;
  }

  public function releaseCommandResourceStream(\Ichiloto\Engine\Battle\Presentation\BattleCommandResourceStream $stream): void
  {
    if ($this->commandResourceStream === $stream) { $this->commandResourceStream = null; }
  }

  public function canPresentCommandFrame(): bool
  {
    return $this->commandResourceStream?->canPresentAt(\Ichiloto\Engine\Core\Clocks\RuntimeClock::getSeconds()) ?? true;
  }

  public function pollFormationArtwork(): bool
  {
    return isset($this->battleScene) ? $this->battleScene->pollFormationArtwork() : true;
  }

  /** The command owns these resources until disposal; Terminal and unsubscribed renderers keep their existing path. */
  public function prepareCommandResources(\Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback $playback,
    float $startedAt, float $timeoutSeconds): ?\Ichiloto\Engine\Rendering\Assets\AssetHoldPreparation
  {
    if (!$this->usesGraphicalField()) { $this->releaseActionPrefetch(); return null; }
    $hasImages = $playback->plan->requiresImagePreparation();
    if (!$hasImages && !$playback->plan->hasCinematicStages()) { $this->releaseActionPrefetch(); return null; }
    $runtime = $this->battleScene->getGame()->getRendererRuntime();
    if (!($runtime?->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::ASSET_HOLDS) ?? false)) {
      $this->releaseActionPrefetch(); return null;
    }
    if ($hasImages) {
      throw new \Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException('Image commands require their rolling resource stream.');
    }
    try {
      return $this->getActionPrefetch($runtime)->prepareResources(
        $this->collectCommandReturnResources($playback, $runtime), $startedAt, $timeoutSeconds,
        $this->battleScene->getBattleResourceRequests());
    } catch (\Throwable $failure) {
      $this->releaseActionPrefetch();
      throw $failure;
    }
  }

  /** Actual combat has resolved. Declare its current return artwork without another wait or gameplay prediction. */
  public function refreshCommandResources(\Ichiloto\Engine\Rendering\Assets\AssetHoldScope $scope,
    \Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback $playback): void
  {
    $runtime = $this->battleScene->getGame()->getRendererRuntime();
    if (!($runtime?->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::ASSET_HOLDS) ?? false)) { return; }
    $scope->mergeResources($this->collectCommandReturnResources($playback, $runtime));
  }

  /** @return array<string, \Ichiloto\Engine\Rendering\Assets\AssetHoldResource> */
  private function collectCommandReturnResources(\Ichiloto\Engine\Battle\Presentation\BattleCommandPlayback $playback,
    \Ichiloto\Engine\Rendering\Runtime\RendererRuntime $runtime): array
  {
    $presentation = $this->battleScene->graphicalPresentation;
    $reducedMotion = \Ichiloto\Engine\UI\Accessibility::prefersReducedMotion();
    $selected = [];
    foreach ($presentation->getPlaybackOwnedPoses($playback) as $pose) {
      $selected = array_replace($selected,
        $presentation->collectActionPoseResources($playback->actor, $pose, $reducedMotion, $playback));
    }
    $resources = $playback->plan->hasCinematicStages()
      ? $presentation->collectReturnResources($playback,
        $this->fieldWindow->getPoseElapsedSeconds(), $reducedMotion,
        $runtime->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::CANVAS_IMAGE_FLIP),
        $runtime->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::CANVAS_IMAGE_BOTTOM_FADE)) : [];
    return array_replace($selected, $resources);
  }

  public function measureActionRange(CharacterInterface $actor, array $targets): ?float
  {
    return $this->battleScene->graphicalPresentation?->measureActionRange($actor, $targets);
  }

  /** Resolve graphical travel once, before playback; Terminal has no graphical participant geometry. */
  public function planActionTravel(CharacterInterface $actor, array $targets, \Ichiloto\Engine\Battle\BattleAction $action,
    ?int $animationId = null, \Ichiloto\Engine\Animations\ActionMovement $movement = \Ichiloto\Engine\Animations\ActionMovement::RUN_TO_TARGET
  ): ?\Ichiloto\Engine\Battle\Presentation\BattleTravelPlan
  {
    return $this->battleScene->graphicalPresentation?->planActionTravel($actor, $targets, $action,
      $this->fieldWindow->getPoseElapsedSeconds(),
      $this->battleScene->getGame()->getRendererRuntime()?->supports(\Ichiloto\Engine\Rendering\Transport\RendererSessionConfig::CANVAS_IMAGE_FLIP) ?? false,
      $animationId, $movement);
  }

  /** Only these owned windows may supply the temporary graphical UI. */
  public function presentationWindows(): array
  {
    $windows = $this->controlsVisible
      ? [$this->commandWindow, $this->commandContextWindow, $this->characterNameWindow, $this->characterStatusWindow] : [];
    if ($this->isMessageVisible) { $windows[] = $this->messageWindow; }
    if ($this->battleScene->result !== null && $this->battleScene->resultWindow !== null) {
      $windows[] = $this->battleScene->resultWindow;
    }
    return $windows;
  }

  /**
   * Renders the battlefield and all active battlers.
   *
   * @return void
   */
  public function renderField(): void
  {
    $this->fieldWindow->render();
    $this->fieldWindow->renderParty($this->party);
    $this->fieldWindow->renderTroop($this->troop);
    $this->fieldWindow->renderTargetIndicators();
    $this->fieldWindow->renderMagicCastEffects();
    $this->fieldWindow->renderStatChangePopups();
  }

  /**
   * Refreshes the battle UI without rebuilding its state.
   *
   * @return void
   */
  public function refresh(): void
  {
    Console::updateFrame(function (): void {
      $this->fieldWindow->erase();
      $this->renderField();
      $this->showControls();
      if ($this->isMessageVisible) { $this->messageWindow->render(); }
    });
  }

  /**
   * Refreshes only the battlefield.
   *
   * @return void
   */
  public function refreshField(): void
  {
    Console::updateFrame(function (): void {
      $this->fieldWindow->erase();
      $this->recomposeField();
    });
  }

  /**
   * Re-renders the complete battlefield composition without blanking it
   * first. This is the canonical restoration boundary after battle overlays
   * and selection-layer changes.
   *
   * @return void
   */
  public function recomposeField(): void
  {
    Console::updateFrame(function (): void {
      $this->renderField();
      if ($this->isMessageVisible) { $this->messageWindow->render(); }
    });
  }

  protected function initializeScreenStates(): void
  {
    $this->playerActionState = new PlayerActionState($this);
  }

  /**
   * Recomputes the battle layout to match the current terminal size.
   *
   * @return void
   */
  public function refreshLayout(): void
  {
    $this->screenDimensions = $this->resolveScreenDimensions();
    $this->fieldWindow->setPosition($this->getWindowPosition(0, 0));
    $this->messageWindow->setPosition($this->getWindowPosition(2, 1));
    $this->commandWindow->setPosition($this->getWindowPosition(0, $this->fieldWindow->getHeight()));
    $this->commandContextWindow->setPosition($this->getWindowPosition($this->commandWindow->getWidth(), $this->fieldWindow->getHeight()));
    $this->characterNameWindow->setPosition(
      $this->getWindowPosition(
        $this->commandWindow->getWidth() + $this->commandContextWindow->getWidth(),
        $this->fieldWindow->getHeight()
      )
    );
    $this->characterStatusWindow->setPosition(
      $this->getWindowPosition(
        $this->commandWindow->getWidth() + $this->commandContextWindow->getWidth() + $this->characterNameWindow->getWidth(),
        $this->fieldWindow->getHeight()
      )
    );
  }

  /**
   * Returns the selection highlight color for battle input windows.
   *
   * @return Color The configured highlight color.
   */
  public function getSelectionColor(): Color
  {
    return $this->selectionColor;
  }

  /**
   * Applies battle-selection styling to a line of content.
   *
   * @param string $text The content line to style.
   * @param bool $blink Whether the line should blink to indicate pending input.
   * @return string The styled line.
   */
  public function styleSelectionLine(string $text, bool $blink = false): string
  {
    $prefix = ($blink && \Ichiloto\Engine\UI\Accessibility::allowsBlink()) ? "\033[5m" : '';

    return $prefix . $this->selectionColor->value . $text . Color::RESET->value;
  }

  /**
   * Resolves the configured battle selection color.
   *
   * @param mixed $configuredColor The configured color value.
   * @return Color The resolved color.
   */
  protected function resolveSelectionColor(mixed $configuredColor): Color
  {
    if ($configuredColor instanceof Color) {
      return $configuredColor;
    }

    if (is_string($configuredColor)) {
      $normalizedName = strtoupper(str_replace([' ', '-'], '_', $configuredColor));

      foreach (Color::cases() as $color) {
        if ($color->name === $normalizedName || $color->value === $configuredColor) {
          return $color;
        }
      }
    }

    return Color::LIGHT_BLUE;
  }

  /**
   * Resolves the screen-space frame used to center the battle layout.
   *
   * @return Rect The centered battle frame.
   */
  protected function resolveScreenDimensions(): Rect
  {
    $leftMargin = max(0, intdiv(get_screen_width() - self::WIDTH, 2));
    $topMargin = max(0, intdiv(get_screen_height() - self::HEIGHT, 2));

    return new Rect($leftMargin, $topMargin, self::WIDTH, self::HEIGHT);
  }

  /**
   * Returns a position relative to the centered battle frame.
   *
   * @param int $xOffset The x offset inside the battle frame.
   * @param int $yOffset The y offset inside the battle frame.
   * @return \Ichiloto\Engine\Core\Vector2 The resolved window position.
   */
  protected function getWindowPosition(int $xOffset, int $yOffset): \Ichiloto\Engine\Core\Vector2
  {
    return new \Ichiloto\Engine\Core\Vector2(
      $this->screenDimensions->getLeft() + $xOffset,
      $this->screenDimensions->getTop() + $yOffset,
    );
  }
}
