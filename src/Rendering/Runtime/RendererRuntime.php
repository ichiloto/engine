<?php

namespace Ichiloto\Engine\Rendering\Runtime;

use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\IO\InputManager;
use Ichiloto\Engine\Messaging\Dialogue\Presentation\DialogueContext;
use Ichiloto\Engine\Messaging\Dialogue\Presentation\DialoguePageLayout;
use Ichiloto\Engine\Messaging\Storybook\StorybookDefinition;
use Ichiloto\Engine\UI\Modal\StorybookReadingCapacity;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Messaging\Notifications\NotificationManager;
use Ichiloto\Engine\IO\InputSources\InputSourceInterface;
use Ichiloto\Engine\IO\InputSources\RendererInputSource;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasOverlayProviderInterface;
use Ichiloto\Engine\Rendering\Presentation\SceneFrameComposer;
use Ichiloto\Engine\Rendering\Presentation\SceneFrameReadinessInterface;
use Ichiloto\Engine\Rendering\Presentation\SceneFrameSubmissionInterface;
use Ichiloto\Engine\Rendering\Presentation\PresentationWorld;
use Ichiloto\Engine\Rendering\Presentation\RendererPresentation;
use Ichiloto\Engine\Rendering\Presentation\RetainedFrame;
use Ichiloto\Engine\Rendering\ScreenTransitionPhase;
use Ichiloto\Engine\Rendering\ScreenTransitionTreatment;
use Ichiloto\Engine\Rendering\RendererClient;
use Ichiloto\Engine\Rendering\Presentation\Text\TextSpec;
use Ichiloto\Engine\Rendering\Text\RendererTextPreparationRequest;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererEventType;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use Ichiloto\Engine\Rendering\Transport\Interfaces\RendererTransportInterface;
use Ichiloto\Engine\Rendering\Transport\ProcessRendererTransport;
use Ichiloto\Engine\Rendering\Transport\RendererGridConfig;
use Ichiloto\Engine\Rendering\Sprites\PngAssetPreflight;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;
use Ichiloto\Engine\Scenes\Battle\BattleScene;
use Ichiloto\Engine\Scenes\Battle\States\BattleRunState;
use Ichiloto\Engine\Scenes\Interfaces\SceneInterface;
use LogicException;
use Throwable;
use WeakReference;
use Ichiloto\Engine\Rendering\Assets\AssetHoldLeases;
use Ichiloto\Engine\Util\Debug;

/** Owns one explicit session; PHP Game owns simulation and frame cadence. */
final class RendererRuntime implements \Ichiloto\Engine\Rendering\Text\TextPreparationProviderInterface
{
  private readonly RendererTransportInterface $transport;
  private readonly RendererClient $client;
  private readonly RendererInputSource $input;
  private readonly SceneFrameComposer $frameComposer;
  private ?InputSourceInterface $previousInput = null;
  private ?RendererPresentation $presentation = null;
  private ?RendererSessionConfig $session = null;
  private ?NotificationManager $notificationManager = null;
  private bool $started = false;
  private bool $closed = false;
  private bool $closeRequested = false;
  private bool $resetText = true;
  private ?string $lastFrameRejection = null;
  private int $repeatedFrameRejections = 0;
  private ?ScreenTransitionTreatment $handoffTreatment = null;
  private ?RetainedFrame $handoffFrame = null;
  private bool $handoffOwnsOutgoingFrame = false;
  private ?RetainedFrame $sceneFrame = null;
  /** @var WeakReference<SceneInterface>|null */
  private ?WeakReference $sceneFrameSource = null;
  private readonly object $handoffAssetOwner;
  private ScreenTransitionPhase $handoffPhase = ScreenTransitionPhase::GATHER;
  private float $handoffProgress = 0;
  public private(set) bool $windowActive = true;
  /** The world of the newest frame the renderer window has shown; null before one, or without a session. */
  public ?PresentationWorld $presentedWorld { get => $this->presentation?->presentedWorld; }
  public private(set) ?RendererGridConfig $grid = null;
  public AssetHoldLeases $assetHolds { get => $this->client->assetHolds; }

  public function __construct(private readonly RendererRuntimeConfig $config, ?RendererTransportInterface $transport = null)
  {
    $this->transport = $transport ?? new ProcessRendererTransport($config->process);
    $this->client = new RendererClient($this->transport);
    $this->input = new RendererInputSource($this->client);
    $this->frameComposer = new SceneFrameComposer($config->assetRoot);
    $this->handoffAssetOwner = new \stdClass();
  }

  /** @param string|null $icon The game's application icon, relative to the asset root. */
  public function start(string $title, int $columns, int $rows, ?string $icon = null): void
  {
    if ($this->started || $this->closed) {
      throw new LogicException('A RendererRuntime owns exactly one session.');
    }
    $grid = new RendererGridConfig($columns, $rows, $this->config->cellWidth, $this->config->cellHeight);
    $this->grid = $grid;
    $session = new RendererSessionConfig($title, $this->config->assetRoot, $grid, $this->config->protocol,
      $this->config->requiredCapabilities, $icon);
    $this->session = $session;
    $this->started = true;
    try {
      $this->client->start($session);
      $this->presentation = new RendererPresentation($this->client, $grid, $this->pump(...));
      $this->previousInput = InputManager::getInputSource();
      InputManager::setInputSource($this->input);
      Console::setLayerTracking(true);
      Console::setRetainedWorldPresentation(true);
      $this->pump();
    } catch (Throwable $error) {
      try { $this->shutdown(); } catch (Throwable) { /* Preserve the startup failure. */ }
      throw $error;
    }
  }

  /** Restart the native surface without replacing gameplay, Console or desired presentation. */
  public function restart(): void
  {
    if (!$this->started || $this->closed || $this->session === null) {
      throw new LogicException('Renderer restart requires an active runtime.');
    }
    $this->flushFrameRejectionWarnings();
    try { $this->client->shutdown(); }
    catch (RendererTransportException $error) {
      if ($this->client->isRunning()) { throw $error; }
      Debug::warn('Renderer restart recovered a stopped peer: ' . $error->getMessage());
    }
    finally {
      $this->client->drainEvents();
      $this->client->resetKeys();
      // The new surface has seen no presses; nothing may stay held from the old one.
      if (InputManager::getInputSource() === $this->input) { InputManager::resetState(); }
      $this->presentation?->invalidate(newSession: true);
      $this->sceneFrameSource = null;
      $this->resetText = true;
      $this->closeRequested = false;
      $this->windowActive = true;
    }
    $this->client->start($this->session);
    $this->pump();
  }

  public function pump(): void
  {
    $this->serviceTraffic();
  }

  /** Feed a staged world from idle frame time, using the same ordered event consumer and write limits. */
  public function serviceWorldDeliveryUntil(int $deadline): void
  {
    while ($this->presentation?->hasPendingWorldDelivery() === true && $deadline - hrtime(true) >= 1_000_000) {
      $this->pump();
      if ($deadline - hrtime(true) < 1_000_000 || !$this->presentation->hasPendingWorldDelivery()) { return; }
      if (!$this->presentation->continueWorldUpload($deadline)) {
        $wait = min(2_000_000, $deadline - hrtime(true));
        if ($wait > 0) { $this->serviceTraffic($wait / 1_000_000_000); }
      }
    }
  }

  private function serviceTraffic(float $waitSeconds = 0.0): void
  {
    if ($this->closeRequested) {
      throw new RendererWindowClosed('Renderer window closed.');
    }
    if (!$this->started || $this->closed) {
      return;
    }
    if ($waitSeconds > 0.0) {
      $this->client->waitForTraffic($waitSeconds);
    } else {
      $this->client->pump();
    }
    $resized = false;
    $expectedGeneration = null;
    $rejection = null;
    foreach ($this->client->drainEvents() as $event) {
      if ($event->type === RendererEventType::CLOSE_REQUESTED) {
        $this->closeRequested = true;
      } elseif ($event->type === RendererEventType::WINDOW_ACTIVATION) {
        $this->windowActive = $event->active ?? throw new LogicException('Window activation lacks its validated state.');
      } elseif ($event->type === RendererEventType::FRAME_REJECTED) {
        LatencyTrace::record('presentation.frame.rejected', ['generation' => $event->generation,
          'expected_generation' => $event->expectedGeneration, 'resync_required' => $event->resyncRequired,
          'message' => $event->message]);
        if ($this->presentation?->isAwaitingGeneration($event->generation) !== true) { continue; }
        $this->recordFrameRejectionWarning($event->message);
        $rejection ??= $event->message ?? throw new LogicException('Frame rejection lacks its validated reason.');
        $expectedGeneration = max($expectedGeneration ?? 0, $event->expectedGeneration ?? 0);
      } elseif ($event->type === RendererEventType::RESIZED) {
        $resized = true;
      } elseif ($event->type === RendererEventType::FRAME_ACK) {
        $this->presentation?->acknowledge($event->generation, $event->presented);
        if ($event->presented === true) { $this->flushFrameRejectionWarnings(); }
        LatencyTrace::record('presentation.frame.acknowledged', ['generation' => $event->generation,
          'frame' => $event->frame, 'presented' => $event->presented]);
      } elseif ($event->type === RendererEventType::ERROR) {
        throw new RendererTransportException('Renderer error: ' . $event->message,
          $this->transport->getDiagnostics(), $this->transport->getExitCode());
      }
    }
    if ($this->closeRequested) {
      throw new RendererWindowClosed('Renderer window closed.');
    }
    if ($rejection !== null) {
      $this->presentation?->recoverDelivery($rejection, $expectedGeneration ?? 0);
      $this->resetText = true;
    } elseif ($resized) {
      $this->presentation?->invalidate();
      $this->resetText = true;
    }
  }

  /** Coalesce diagnostic writes only; every rejection still drives trace and retained-state recovery. */
  private function recordFrameRejectionWarning(?string $message): void
  {
    if ($this->lastFrameRejection !== null && $this->lastFrameRejection === $message) {
      $this->repeatedFrameRejections++;
      return;
    }
    $this->flushFrameRejectionWarnings();
    Debug::warn('Renderer rejected a presentation update: ' . $message . '. Retained state will be resynchronized.');
    $this->lastFrameRejection = $message;
  }

  private function flushFrameRejectionWarnings(): void
  {
    if ($this->repeatedFrameRejections > 0) {
      Debug::warn('Renderer presentation rejection repeated ' . $this->repeatedFrameRejections
        . ' additional times: ' . $this->lastFrameRejection . '.');
    }
    $this->lastFrameRejection = null;
    $this->repeatedFrameRejections = 0;
  }

  public function getTextPreparationSession(): ?object
  {
    return $this->started && !$this->closed && !$this->closeRequested ? $this->client->getTextPreparationSession() : null;
  }

  /** Uses the same session broker as input and retained frames; no synchronous wait or extra event consumer. */
  public function requestTextPreparation(TextSpec $spec): ?RendererTextPreparationRequest
  {
    if (!$this->started || $this->closed || $this->closeRequested) {
      throw new LogicException('Project text preparation requires an active renderer runtime.');
    }
    return $this->client->requestTextPreparation($spec);
  }

  public function releaseTextPreparation(RendererTextPreparationRequest $request): void
  {
    $this->client->releaseTextPreparation($request);
  }

  public function present(?SceneInterface $scene, ?NotificationManager $notifications = null): bool
  {
    return \Ichiloto\Engine\Rendering\Presentation\PresentationSession::runForSession(
      $this->supports(...),
      // Readiness and composition describe one frame, even if a sheet is replaced between them.
      fn() => PngAssetPreflight::runWithSnapshot(fn() => $this->presentSession($scene, $notifications)));
  }

  private function presentSession(?SceneInterface $scene, ?NotificationManager $notifications): bool
  {
    if ($notifications !== null) { $this->setNotificationManager($notifications); }
    $notifications ??= $this->notificationManager;
    $started = LatencyTrace::getTimeNow();
    LatencyTrace::record('presentation.begin', ['scene' => $scene === null ? null : $scene::class]);
    $this->pump();
    if ($this->presentation === null || $this->closed) {
      throw new LogicException('Renderer presentation requires an active session.');
    }
    $ready = !($scene instanceof SceneFrameReadinessInterface) || $scene->canPresentSceneFrame();
    // A ready frame also carries its leases. Use spare capacity to start work
    // early, keeping the last available slot for the new drawing.
    $assetChanged = (!$ready || $this->presentation->canPreloadBeforeFrame())
      && $this->presentation->presentAssetHolds();
    if ($assetChanged) { $this->pump(); }
    if (!$ready) {
      LatencyTrace::end('presentation.end', $started, ['changed' => $assetChanged]);
      return $assetChanged;
    }
    if ($scene instanceof CanvasOverlayProviderInterface && $this->supports(RendererSessionConfig::CANVAS_OVERLAY)) {
      $overlayStarted = LatencyTrace::getTimeNow();
      $scene->renderPresentationOverlay();
      LatencyTrace::end('presentation.overlay', $overlayStarted);
    }
    if ($this->handoffTreatment !== null && $this->handoffFrame !== null) {
      $changed = $this->presentHandoffFrame($notifications, $this->sceneFrameSource?->get()) || $assetChanged;
      if ($changed) { $this->pump(); }
      LatencyTrace::end('presentation.end', $started, ['changed' => $changed]);
      return $changed;
    }
    try {
      $compositionStarted = LatencyTrace::beginSpan();
      $composition = $this->frameComposer->composeFrame($scene, $this->grid, $this->supports(...),
        fn(array $excluded, array $worldLayers) => Console::getRetainedPresentationChanges($excluded, $this->resetText, $worldLayers),
        $notifications, refreshOverlay: false, textPreparation: $this);
      LatencyTrace::endSpan('presentation.compose', $compositionStarted);
      $this->resetText = $composition->snapshot === null;
      $prepareStarted = LatencyTrace::getTimeNow();
      $frame = $composition->prepareFrame($this->presentation);
      LatencyTrace::end('presentation.prepare', $prepareStarted);
      $submitStarted = LatencyTrace::getTimeNow();
      if ($this->handoffTreatment !== null) {
        $this->assetHolds->borrowRequests($this->handoffAssetOwner, $frame->getReferencedAssetHolds());
        $this->handoffFrame = $frame;
        $changed = $this->presentHandoffFrame($notifications, $scene);
      } else {
        $submission = $scene instanceof SceneFrameSubmissionInterface ? $scene->requestFrameSubmission() : null;
        $changed = $this->presentation->presentFrame($frame, $composition->screenOverlay,
          $this->getBattleFrameTrace($scene), $submission);
      }
      $this->sceneFrame = $frame;
      if ($this->sceneFrameSource?->get() !== $scene) {
        $this->sceneFrameSource = $scene === null ? null : WeakReference::create($scene);
      }
      LatencyTrace::end('presentation.submit', $submitStarted);
      $changed = $changed || $assetChanged;
    } catch (Throwable $error) {
      $this->resetText = true;
      throw $error;
    }
    if ($changed) {
      // Begin delivery at the presentation boundary, not after Game/Timers sleep.
      // This is one bounded zero-wait pass; partial writes retain their remainder.
      $this->pump();
    }
    LatencyTrace::end('presentation.end', $started, ['changed' => $changed]);
    return $changed;
  }

  /** Freeze a ready canvas for an overlay, or retain this scene's last safe frame during a wait. */
  public function retainSceneFrame(SceneInterface $scene, object $owner, ?PresentationCanvas $readyCanvas = null): ?RetainedFrame
  {
    if ($this->closed || $this->presentation === null) { return null; }
    $frame = $readyCanvas !== null ? $this->presentation->prepareCanvas($readyCanvas)
      : ($this->sceneFrameSource?->get() === $scene ? $this->sceneFrame : null);
    if ($frame?->canvas === null || $frame->canvasIsOverlay) { return null; }
    $this->assetHolds->borrowRequests($owner, $frame->getReferencedAssetHolds());
    return $frame;
  }

  /** Remove an overlay over a retained frame even when the live scene still awaits resources. */
  public function restoreSceneFrame(SceneInterface $scene, RetainedFrame $frame): void
  {
    if ($this->closed || $this->presentation === null || $this->sceneFrameSource?->get() !== $scene
      || $frame->canvas === null || $frame->canvasIsOverlay) { return; }
    $overlay = $this->notificationManager?->composePresentation(null, $frame->canvas->width, $frame->canvas->height);
    $this->presentation->presentFrame($frame, $overlay);
    $this->sceneFrame = $frame;
    $this->resetText = true;
    $this->pump();
  }

  /** PHP's scene owner controls timing. This renderer only retains and paints the composition. */
  public function beginScreenHandoff(ScreenTransitionTreatment $treatment): void
  {
    if ($this->presentation === null || $this->closed || $this->handoffTreatment !== null) {
      throw new LogicException('A screen handoff requires one active, unowned renderer session.');
    }
    foreach ([RendererSessionConfig::GRAPHICAL_CANVAS, RendererSessionConfig::CANVAS_COMPOSITING,
      RendererSessionConfig::CANVAS_OVERLAY] as $capability) {
      if (!$this->supports($capability)) { throw new LogicException('A screen handoff requires ' . $capability); }
    }
    $frame = $this->sceneFrame ?? $this->presentation->captureFrame();
    $this->assetHolds->borrowRequests($this->handoffAssetOwner, $frame->getReferencedAssetHolds());
    $this->handoffFrame = $frame;
    $this->handoffTreatment = $treatment;
    $this->handoffOwnsOutgoingFrame = true;
    $this->handoffPhase = ScreenTransitionPhase::GATHER;
    $this->handoffProgress = 0;
  }

  public function setScreenHandoffPhase(ScreenTransitionPhase $phase, float $progress): void
  {
    if ($this->handoffTreatment === null) { throw new LogicException('No screen handoff owns the renderer.'); }
    $this->handoffPhase = $phase;
    $this->handoffProgress = $progress;
  }

  /** The next presentation captures the prepared incoming scene under the same full cover. */
  public function replaceScreenHandoff(): void
  {
    if ($this->handoffTreatment === null || $this->handoffPhase !== ScreenTransitionPhase::HOLD) {
      throw new LogicException('Only a fully covered screen handoff may replace its scene.');
    }
    $this->handoffFrame = null;
    $this->handoffOwnsOutgoingFrame = false;
    $this->assetHolds->releaseOwner($this->handoffAssetOwner);
    $this->resetText = true;
  }

  public function endScreenHandoff(): void
  {
    $this->handoffTreatment = null;
    $this->handoffFrame = null;
    $this->handoffOwnsOutgoingFrame = false;
    $this->assetHolds->releaseOwner($this->handoffAssetOwner);
    $this->resetText = true;
  }

  /** @return array<string, scalar|null> */
  private function getBattleFrameTrace(?SceneInterface $scene): array
  {
    if (!LatencyTrace::enabled() || !$scene instanceof BattleScene || $scene->graphicalPresentation === null
      || $scene->config === null) { return []; }
    $trace = ['battle' => $scene->config->entryExecutionId,
      'handoff' => $this->handoffTreatment === null ? null : $this->handoffPhase->value,
      'combat' => $scene->state instanceof BattleRunState];
    if (!$trace['combat'] || $this->handoffTreatment !== null || !isset($scene->ui->fieldWindow)) { return $trace; }
    $playback = $scene->ui->fieldWindow->getCommandPlayback();
    if ($playback === null) { return $trace; }
    $tick = $playback->session->currentFrame;
    $frames = $playback->plan->getAuthoredFramesAtCommandFrame($tick);
    return $trace + [
      'command_tick' => $tick,
      'impact_tick' => $playback->plan->impactFrame,
      'source_frame' => $frames['source'],
      'target_frame' => $frames['target'],
    ];
  }

  private function presentHandoffFrame(?NotificationManager $notifications, ?SceneInterface $source): bool
  {
    $frame = $this->handoffFrame ?? throw new LogicException('The handoff composition is not prepared.');
    $width = $frame->canvas?->width ?? $this->grid->columns * $this->grid->cellWidth;
    $height = $frame->canvas?->height ?? $this->grid->rows * $this->grid->cellHeight;
    // Capture only the scene. Notices remain live above the cover throughout the handoff.
    $cover = $this->handoffTreatment->compose($this->handoffPhase, $this->handoffProgress, $width, $height);
    if ($this->handoffOwnsOutgoingFrame && $this->handoffPhase === ScreenTransitionPhase::HOLD
      && $cover->getReferencedWorldIds() === []) {
      // The opaque cover owns the picture now. Remove the old world and its
      // lease borrow before the incoming scene tries to admit its artwork.
      $frame = $this->presentation->prepareCanvas(new PresentationCanvas($width, $height,
        viewportFit: $frame->canvas?->viewportFit ?? $cover->viewportFit));
      $this->handoffFrame = $frame;
      $this->handoffOwnsOutgoingFrame = false;
      $this->assetHolds->releaseOwner($this->handoffAssetOwner);
    }
    $overlay = $notifications?->composePresentation($cover, $width, $height) ?? $cover;
    return $this->presentation->presentFrame($frame, $overlay, $this->getBattleFrameTrace($source));
  }

  /** Negotiate pages before typing begins; the renderer never advances dialogue. */
  public function getDialoguePageLayout(string $speaker, DialogueContext $context, string $help): ?DialoguePageLayout
  {
    if ($this->grid === null || !$this->supports(RendererSessionConfig::GRAPHICAL_CANVAS)) { return null; }
    // Pages must fit both the field viewport and the standard opaque menu canvas.
    $width = min($this->grid->columns * $this->grid->cellWidth,
      PresentationCanvas::DEFAULT_WIDTH);
    return $this->frameComposer->getDialoguePageLayout($speaker, $context, $help, $width);
  }

  /**
   * Negotiate a storybook's prose area before the shared reader opens; the renderer never pages narration.
   * A host passes the logical surface its modals compose over (a battle's arena canvas); the field grid otherwise.
   * Null when no themed graphical projection draws the reader, so the Terminal reader alone sets capacity.
   */
  public function getStorybookReadingCapacity(StorybookDefinition $book, ?int $width = null, ?int $height = null): ?StorybookReadingCapacity
  {
    if ($this->grid === null || !$this->supports(RendererSessionConfig::GRAPHICAL_CANVAS)
      || !$this->supports(RendererSessionConfig::CANVAS_CLIP_OPACITY) || !$this->supports(RendererSessionConfig::SPRITE_SOURCE_RECT)) {
      return null;
    }
    return $this->frameComposer->getStorybookReadingCapacity($book, $width ?? $this->grid->columns * $this->grid->cellWidth,
      $height ?? $this->grid->rows * $this->grid->cellHeight);
  }

  public function shutdown(): ?int
  {
    if ($this->closed) {
      return $this->transport->getExitCode();
    }
    $this->flushFrameRejectionWarnings();
    $this->closed = true;
    $this->endScreenHandoff();
    $this->presentation?->releaseAssetHolds();
    if (!$this->started) {
      return null;
    }
    if ($this->previousInput !== null) {
      if (InputManager::getInputSource() === $this->input) {
        InputManager::setInputSource($this->previousInput);
      }
      Console::setLayerTracking(false);
      Console::setRetainedWorldPresentation(false);
    }
    return $this->client->shutdown();
  }

  public function getAssetRoot(): string { return $this->config->assetRoot; }

  /** Attach the game-owned queue once; scene and transition callers need not forward it. */
  public function setNotificationManager(NotificationManager $notifications): void
  {
    $this->notificationManager = $notifications;
  }

  public function supports(string $capability): bool { return $this->client->supports($capability); }
}
