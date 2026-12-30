<?php

namespace Ichiloto\Engine\Rendering;

use Ichiloto\Engine\Core\GameObject;
use Ichiloto\Engine\Animations\Field\FieldSpriteBounds;
use Ichiloto\Engine\Rendering\Presentation\PresentationCameraMotion;
use Ichiloto\Engine\Rendering\Presentation\CameraMotionEasing;
use InvalidArgumentException;
use Ichiloto\Engine\Rendering\Sprites\SpriteValidation;
use Ichiloto\Engine\Core\Interfaces\CanRender;
use Ichiloto\Engine\Core\Interfaces\CanResume;
use Ichiloto\Engine\Core\Interfaces\CanStart;
use Ichiloto\Engine\Core\Interfaces\CanUpdate;
use Ichiloto\Engine\Core\Rect;
use Ichiloto\Engine\Core\Vector2;
use Ichiloto\Engine\Exceptions\NotImplementedException;
use Ichiloto\Engine\Field\Player;
use Ichiloto\Engine\IO\Console\Console;
use Ichiloto\Engine\IO\Console\NormalizedRow;
use Ichiloto\Engine\IO\Console\TerminalCapabilities;
use Ichiloto\Engine\IO\Console\TerminalText;
use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\Scenes\Interfaces\SceneInterface;
use Ichiloto\Engine\Util\Debug;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class Camera. The camera.
 *
 * @package Ichiloto\Engine\Rendering
 */
class Camera implements CanStart, CanResume, CanRender, CanUpdate
{
  protected(set) bool $followsPlayer = true;
  private ?object $framingOwner = null;
  private ?Vector2 $framingOrigin = null;
  private int $positionRevision = 0;
  private ?int $framingPositionRevision = null;
  private static int $motionSequence = 0;
  public private(set) ?PresentationCameraMotion $presentationMotion = null;
  private ?CameraTransition $transition = null;
  /** @var array{float, float, float, float}|null Cast-safe origin interval. */
  private ?array $framingRange = null;
  public bool $hasTransition { get => $this->transition !== null; }
  public bool $isFramed { get => $this->framingOrigin !== null; }
  protected ?CameraStateSnapshot $detachedSnapshot = null;
  /** @var array<int, NormalizedRow> Current map only; discarded on source/policy changes. */
  private array $normalizedRows = [];
  /** @var array<int, list<string>> String-authored rows are formatted once, before width policy. */
  private array $stringRowSymbols = [];
  private ?bool $normalizationPolicy = null;
  private bool $retainedWorldAvailable = false;
  /**
   * @var Rect The drawable screen area.
   */
  public Rect $screen;
  /**
   * @var OutputInterface The output.
   */
  protected OutputInterface $output;
  /**
   * @var Vector2 The position of the camera.
   */
  protected Vector2 $center {
    get {
      return new Vector2(
        $this->screen->getX() / 2,
        $this->screen->getY() / 2
      );
    }

    set {
      $x = ($this->screen->getX() + $this->screen->getWidth() / 2) + $value->x;
      $y = ($this->screen->getY() + $this->screen->getHeight() / 2) + $value->y;
      $this->center = new Vector2($x, $y);
    }
  }
  /**
   * @var Vector2 The position of the camera.
   */
  public Vector2 $position {
    get {
      return $this->screen->position;
    }

    set {
      $this->transition = null;
      $this->presentationMotion = null;
      $this->positionRevision++;
      $this->screen->setX($value->x);
      $this->screen->setY($value->y);
    }
  }

  /** @var array<int, string|array<int, string>> Installed world rows or their current visual projection. */
  private array $worldRows = [];
  /** @var array<int, string|array<int, string>> Literal source rows or their parsed cell arrays. */
  public array $worldSpace {
    get => $this->worldRows;
    set {
      $this->replaceWorldRows($value);
      $this->framingOwner = null; $this->framingOrigin = null; $this->presentationMotion = null;
      $this->transition = null; $this->framingRange = null;
    }
  }

  /** Publish new glyphs for the current map without transferring ownership of its camera. */
  public function updateWorldPresentation(array $rows): void
  {
    $this->replaceWorldRows($rows, sameGeometry: true);
  }

  /** @param array<int, string|array<int, string>> $rows */
  private function replaceWorldRows(array $rows, bool $sameGeometry = false): void
  {
    // Own the rows. References supplied by callers cannot bypass render cache invalidation.
    $owned = array_map(static fn($row) => is_array($row)
      ? array_map(static fn($symbol) => $symbol, $row) : $row, $rows);
    $strings = [];
    $width = 0;
    $height = count($rows);
    foreach ($owned as $y => $row) {
      if (!is_array($row)) {
        $row = $strings[$y] = TerminalText::visibleSymbols((string)$row);
      }
      $width = max($width, count($row));
    }
    if ($sameGeometry && ($width !== $this->worldSpaceWidth || $height !== $this->worldSpaceHeight)) {
      throw new InvalidArgumentException('A world presentation update must keep the installed map dimensions.');
    }

    $this->worldRows = $owned;
    $this->worldSpaceHeight = $height;
    $this->worldSpaceWidth = $width;
    $this->normalizedRows = [];
    $this->stringRowSymbols = $strings;
    $this->normalizationPolicy = null;
    $this->retainedWorldAvailable = false;
  }
  /**
   * @var int The width of the world space.
   */
  public int $worldSpaceWidth = 0;
  /**
   * @var int The height of the world space.
   */
  public int $worldSpaceHeight = 0;

  /**
   * Camera constructor.
   *
   * @param SceneInterface $scene The scene that this camera is rendering.
   * @param int $width The width of the camera.
   * @param int $height The height of the camera.
   * @param Vector2 $position The position of the camera.
   * @param Player|null $player The player.
   */
  public function __construct(
    protected SceneInterface $scene,
    protected int $width = DEFAULT_SCREEN_WIDTH,
    protected int $height = DEFAULT_SCREEN_HEIGHT,
    Vector2 $position = new Vector2(0, 0),
    protected ?Player $player = null,
    array $worldSpace = []
  )
  {
    $this->output = new ConsoleOutput();
    $this->screen = new Rect(0, 0, $width, $height);
    $this->position = $position;

    if ($worldSpace) {
      $this->worldSpace = $worldSpace;
    } else {
      $this->worldSpace = array_fill(0, $this->screen->getHeight(), str_repeat(' ', $this->screen->getWidth()));
    }
  }

  /**
   * @inheritDoc
   */
  public function start(): void
  {
    $this->scene->getUI()->start();
  }

  /**
   * @inheritDoc
   */
  public function stop(): void
  {
    $this->scene->getUI()->stop();
  }

  /**
   * Renders the map.
   *
   * @return void
   */
  public function renderMap(): void
  {
    if ($this->retainedWorldAvailable && Console::isRetainedWorldPresentation()) { return; }
    $visible = $this->getVisibleMapBounds();
    $origin = $this->getWorldOrigin();
    Console::beginFrame();
    for ($row = 0; $visible['width'] > 0 && $row < $visible['height']; $row++) {
      $started = LatencyTrace::getTimeNow();
      $content = $this->normalizedMapRow($visible['y'] + $row)->select($visible['x'], $visible['width'], $visible['width']);
      LatencyTrace::end('terminal.select', $started);
      Console::writeNormalizedRow($content, $visible['x'] - $origin['x'], $visible['y'] + $row - $origin['y']);
    }

    Console::endFrame();
  }


  /** @return iterable<int, list<string>> Visible authored symbols, without synthetic padding. */
  public function visibleMapRows(): iterable
  {
    $visible = $this->getVisibleMapBounds();
    for ($row = 0; $visible['width'] > 0 && $row < $visible['height']; $row++) {
      $y = $visible['y'] + $row;
      $symbols = $this->worldSpace[$y] ?? [];
      if (!is_array($symbols)) { $symbols = $this->stringRowSymbols[$y]; }
      yield $y => array_values(array_slice($symbols, $visible['x'], $visible['width']));
    }
  }

  /** Signed view origins can expose empty space without creating physical map cells. */
  private function getVisibleMapBounds(): array
  {
    $origin = $this->getWorldOrigin();
    $x = max(0, $origin['x']); $y = max(0, $origin['y']);
    return ['x' => $x, 'y' => $y,
      'width' => max(0, min($this->worldSpaceWidth, $origin['x'] + $this->screen->getWidth()) - $x),
      'height' => max(0, min($this->worldSpaceHeight, $origin['y'] + $this->screen->getHeight()) - $y)];
  }

  private function normalizedMapRow(int $y): NormalizedRow
  {
    $policy = TerminalCapabilities::supportsCompositeEmoji();
    if ($this->normalizationPolicy !== $policy) {
      $this->normalizedRows = [];
      $this->normalizationPolicy = $policy;
    }
    return $this->normalizedRows[$y] ??= NormalizedRow::fromSymbols(
      array_values($this->stringRowSymbols[$y] ?? $this->worldSpace[$y] ?? [])
    );
  }

  /** Restore one logical tile through the same normalized write path as a pan. */
  public function renderBackgroundTile(int $x, int $y): void
  {
    if ($this->retainedWorldAvailable && Console::isRetainedWorldPresentation()) {
      $origin = $this->getWorldOrigin();
      Console::removeWorldCellContributions($x - $origin['x'], $y - $origin['y']);
      return;
    }
    $position = $this->getScreenSpacePosition(new Vector2($x, $y));
    if ($position->x < 0 || $position->y < 0
      || $position->x >= $this->screen->getWidth() || $position->y >= $this->screen->getHeight()) { return; }
    $row = $x >= 0 && $x < $this->worldSpaceWidth && $y >= 0 && $y < $this->worldSpaceHeight
      ? $this->normalizedMapRow($y)->select($x, 1, $this->screen->getWidth(), pad: false) : null;
    if ($row === null || $row->cells === []) { $row = NormalizedRow::fromText(' '); }
    Console::writeNormalizedRow($row, $position->x, $position->y);
  }

  /**
   * @inheritDoc
   */
  public function render(): void
  {
    foreach ($this->scene->getRootGameObjects() as $gameObject) {
      if ($gameObject->isActive && $this->canSee($gameObject)) {
        $gameObject->render();
      }
    }

    $this->scene->getUI()->render();
  }

  /**
   * @inheritDoc
   */
  public function erase(): void
  {
    foreach ($this->scene->getRootGameObjects() as $gameObject) {
      if ($gameObject->isActive && $this->canSee($gameObject)) {
        $gameObject->erase();
      }
    }

    $this->scene->getUI()->erase();
  }

  /**
   * @inheritDoc
   */
  public function resume(): void
  {
    $this->scene->getUI()->resume();
  }

  /**
   * @inheritDoc
   */
  public function suspend(): void
  {
    $this->scene->getUI()->suspend();
  }

  /**
   * @inheritDoc
   */
  public function update(): void
  {
    $this->scene->getUI()->update();
  }

  /**
   * Checks if a game object is visible.
   *
   * @param GameObject $gameObject The game object to check.
   * @return bool True if the game object is visible, false otherwise.
   */
  public function canSee(GameObject $gameObject): bool
  {
    $position = $gameObject->position;
    if ($position->x < $this->screen->getX()) {
      return false;
    }

    if ($position->x > $this->screen->getX() + $this->width - 1) {
      return false;
    }

    if ($position->y < $this->screen->getY()) {
      return false;
    }

    if ($position->y > $this->screen->getY() + $this->height - 1) {
      return false;
    }

    return true;
  }

  /**
   * Draws content on the screen.
   *
   * @param iterable|string $content The content to draw.
   * @param int $x The x-coordinate.
   * @param int $y The y-coordinate.
   */
  public function draw(iterable|string $content, int $x = 0, int $y = 0): void
  {
    if (is_string($content)) {
      $content = explode("\n", $content);
    }

    $buffer = [];

    foreach ($content as $index => $line) {
      if ($index >= $this->screen->getHeight()) {
        break;
      }
      $buffer[] = TerminalText::truncateToWidth((string)$line, $this->screen->getWidth());
    }

    $content = $buffer;

    if (is_iterable($content)) {
      foreach ($content as $index => $line) {
        $row = $y + $index;
        $row = clamp($row, 0, max(0, $this->screen->getHeight() - 1));
        $column = clamp($x, 0, max(0, $this->screen->getWidth() - 1));
        Console::write($line, $column, $row);
      }
    } else {
      $row = clamp($y, 0, max(0, $this->screen->getHeight() - 1));
      $column = clamp($x, 0, max(0, $this->screen->getWidth() - 1));
      Console::write($content, $column, $row);
    }
  }

  /**
   * Moves the camera in a specified direction.
   *
   * @param Vector2 $direction The direction to move the camera.
   */
  public function move(Vector2 $direction): void
  {
    $this->moveBy($direction->x, $direction->y);
  }

  /**
   * Moves the camera by a specified amount.
   *
   * @param int $x The x-coordinate.
   * @param int $y The y-coordinate.
   */
  public function moveBy(int $x, int $y): void
  {
    $x = $this->position->x + $x;
    $y = $this->position->y + $y;

    $this->moveTo($x, $y);
  }

  /**
   * Moves the camera to a new position.
   *
   * @param int $x The x-coordinate.
   * @param int $y The y-coordinate.
   */
  public function moveTo(int $x, int $y): void
  {
    $this->position = $this->clampPosition(new Vector2($x, $y));
  }

  public function detach(): void
  {
    $this->transition = null;
    $this->presentationMotion = null;
    if ($this->followsPlayer) {
      $this->detachedSnapshot = $this->captureState();
    }

    $this->followsPlayer = false;
  }

  public function attach(?Player $player = null): void
  {
    $this->transition = null;
    $this->presentationMotion = null;
    $this->player = $player ?? $this->player;
    $this->followsPlayer = true;

    if ($this->player !== null) {
      $this->resetPosition($this->player);
    }
  }

  public function captureState(): CameraStateSnapshot
  {
    return new CameraStateSnapshot(
      new Vector2(intval($this->position->x), intval($this->position->y)),
      $this->followsPlayer,
    );
  }

  public function restoreState(CameraStateSnapshot $snapshot): void
  {
    $this->followsPlayer = $snapshot->followsPlayer;
    $this->position = $this->clampPosition($snapshot->position);
  }

  public function restorePrevious(): void
  {
    if ($this->detachedSnapshot !== null) {
      $snapshot = $this->detachedSnapshot;
      $this->detachedSnapshot = null;
      $this->restoreState($snapshot);
      return;
    }

    $this->attach();
  }

  public function focusOn(Vector2 $worldPosition): void
  {
    $this->position = $this->positionForFocus($worldPosition);
  }

  public function positionForFocus(Vector2 $worldPosition): Vector2
  {
    return $this->clampPosition(new Vector2(
      intval($worldPosition->x) - $this->getHorizontalFocusPosition(),
      intval($worldPosition->y) - $this->getVerticalFocusPosition(),
    ));
  }

  public function clampPosition(Vector2 $position): Vector2
  {
    return new Vector2(
      clamp(intval($position->x), 0, max(0, $this->worldSpaceWidth - $this->screen->getWidth())),
      clamp(intval($position->y), 0, max(0, $this->worldSpaceHeight - $this->screen->getHeight())),
    );
  }

  /**
   * Gets the screen space position of a world space position.
   *
   * @param Vector2 $worldSpacePosition The world space position.
   * @return Vector2 The screen space position.
   */
  public function getScreenSpacePosition(Vector2 $worldSpacePosition): Vector2
  {
    $offset = $this->getRenderOffset();
    return new Vector2($worldSpacePosition->x - $this->screen->getX() + $offset->x,
      $worldSpacePosition->y - $this->screen->getY() + $offset->y);
  }

  /** Signed logical-cell origin; retained world projection needs no per-cell vectors. */
  public function getWorldOrigin(): array
  {
    if ($this->framingOrigin !== null) { return ['x' => (int)$this->framingOrigin->x, 'y' => (int)$this->framingOrigin->y]; }
    return $this->getUnframedWorldOrigin();
  }

  private function getUnframedWorldOrigin(): array
  {
    $position = $this->transition?->targetPosition ?? $this->position;
    return [
      'x' => (int)$position->x - intdiv(max(0, (int)$this->screen->getWidth() - $this->worldSpaceWidth), 2),
      'y' => (int)$position->y - intdiv(max(0, (int)$this->screen->getHeight() - $this->worldSpaceHeight), 2),
    ];
  }

  public function ownsTransition(object $owner): bool { return $this->transition?->owner === $owner; }

  /** The destination projects all graphical layers while PHP keeps sampling logical camera state. */
  public function beginTransition(object $owner, Vector2 $targetPosition, float $seconds,
    CameraMotionEasing $easing = CameraMotionEasing::LINEAR): void
  {
    if (!is_finite($targetPosition->x) || !is_finite($targetPosition->y)) {
      throw new InvalidArgumentException('A camera destination must be finite.');
    }
    $transition = new CameraTransition($owner, $this->clampPosition($targetPosition), $seconds, $easing);
    $before = $this->getWorldOrigin();
    $this->transition = $transition;
    $this->positionRevision++;
    $this->reframeTransition();
    $this->updatePresentationMotion($before, $seconds, $easing, forceNew: true);
  }

  public function updateTransition(object $owner, Vector2 $logicalPosition, float $remainingSeconds): bool
  {
    $transition = $this->transition;
    if ($transition === null || $transition->owner !== $owner) { return false; }
    if (!is_finite($logicalPosition->x) || !is_finite($logicalPosition->y)) {
      throw new InvalidArgumentException('A camera sample must be finite.');
    }
    $transition->setRemainingSeconds($remainingSeconds);
    $position = $this->clampPosition($logicalPosition);
    $this->screen->setX($position->x); $this->screen->setY($position->y);
    return true;
  }

  public function endTransition(object $owner, bool $snap = false): void
  {
    if (!$this->ownsTransition($owner)) { return; }
    $before = $this->getWorldOrigin();
    $this->transition = null;
    $this->reframeTransition();
    if ($snap || $before !== $this->getWorldOrigin()) { $this->presentationMotion = null; }
  }

  private function reframeTransition(): void
  {
    if ($this->framingOrigin === null || $this->framingRange === null) { return; }
    [$minX, $maxX, $minY, $maxY] = $this->framingRange;
    $origin = $this->getUnframedWorldOrigin();
    $this->framingOrigin = new Vector2(clamp($origin['x'], $minX, $maxX), clamp($origin['y'], $minY, $maxY));
  }

  /** Fit current drawn bounds into a logical-cell safe area, preserving camera/gameplay ownership. */
  public function frameBounds(object $owner, FieldSpriteBounds $subjects, FieldSpriteBounds $safeArea,
    float $motionSeconds = 0.0, CameraMotionEasing $easing = CameraMotionEasing::SMOOTHSTEP,
    ?FieldSpriteBounds $visibleArea = null): bool
  {
    return $this->frameBoundsInAreas($owner, $subjects, [$safeArea], $motionSeconds, $easing, $visibleArea);
  }

  /** @param list<FieldSpriteBounds> $safeAreas In order of presentation preference. */
  public function frameBoundsInAreas(object $owner, FieldSpriteBounds $subjects, array $safeAreas,
    float $motionSeconds = 0.0, CameraMotionEasing $easing = CameraMotionEasing::SMOOTHSTEP,
    ?FieldSpriteBounds $visibleArea = null): bool
  {
    $this->assertMotionSeconds($motionSeconds);
    $visibleArea ??= new FieldSpriteBounds(0, 0, $this->screen->getWidth(), $this->screen->getHeight());
    $this->assertFramingBounds($subjects);
    $this->assertFramingBounds($visibleArea);
    $range = null;
    foreach ($safeAreas as $area) {
      $this->assertFramingBounds($area);
      if ($area->left < $visibleArea->left || $area->top < $visibleArea->top
        || $area->right > $visibleArea->right || $area->bottom > $visibleArea->bottom) {
        throw new InvalidArgumentException('The camera safe area must fit its current viewport.');
      }
      $minX = ceil($subjects->right - $area->right); $maxX = floor($subjects->left - $area->left);
      $minY = ceil($subjects->bottom - $area->bottom); $maxY = floor($subjects->top - $area->top);
      if ($minX <= $maxX && $minY <= $maxY) {
        $range = [$minX, $maxX, $minY, $maxY];
        break;
      }
    }
    if ($range === null) { $this->clearFraming($owner); return false; }
    $before = $this->getWorldOrigin();
    $authoredMovement = $this->framingPositionRevision !== null
      && $this->framingPositionRevision !== $this->positionRevision;
    $origin = $this->framingOwner === $owner && $this->framingOrigin !== null
      && $this->framingPositionRevision === $this->positionRevision
        ? $this->getWorldOrigin() : $this->getUnframedWorldOrigin();
    [$minX, $maxX, $minY, $maxY] = $range;
    $x = clamp($origin['x'], $minX, $maxX); $y = clamp($origin['y'], $minY, $maxY);
    SpriteValidation::validateSigned32BitRange($x); SpriteValidation::validateSigned32BitRange($y);
    $this->framingOrigin = new Vector2($x, $y);
    $this->framingRange = $range;
    $this->framingOwner = $owner;
    $this->framingPositionRevision = $this->positionRevision;
    $this->updatePresentationMotion($before, $this->transition?->remainingSeconds ?? ($authoredMovement ? 0.0 : $motionSeconds),
      $this->transition?->easing ?? $easing, keepTiming: $this->transition !== null);
    return true;
  }

  private function assertFramingBounds(FieldSpriteBounds $bounds): void
  {
    foreach ([$bounds->left, $bounds->top, $bounds->right, $bounds->bottom] as $value) {
      if (!is_finite($value)) { throw new InvalidArgumentException('Camera framing bounds must be finite.'); }
    }
    if ($bounds->right <= $bounds->left || $bounds->bottom <= $bounds->top) {
      throw new InvalidArgumentException('Camera framing bounds need positive extents.');
    }
  }

  /** Keep the current shot without constraining a subsequent authored camera move. */
  public function holdFraming(object $owner): void
  {
    if ($this->framingOwner !== $owner) { return; }
    $this->framingRange = null;
    if ($this->framingPositionRevision !== $this->positionRevision) { $this->clearFraming($owner); }
  }

  /** Closing an older overlay never releases a newer owner's view. */
  public function clearFraming(object $owner, float $motionSeconds = 0.0,
    CameraMotionEasing $easing = CameraMotionEasing::SMOOTHSTEP): void
  {
    $this->assertMotionSeconds($motionSeconds);
    if ($this->framingOwner !== $owner) { return; }
    $before = $this->getWorldOrigin();
    $this->framingOrigin = null; $this->framingOwner = null;
    $this->framingRange = null;
    $this->framingPositionRevision = null;
    $this->updatePresentationMotion($before, $this->transition?->remainingSeconds ?? $motionSeconds,
      $this->transition?->easing ?? $easing, keepTiming: $this->transition !== null);
  }

  private function assertMotionSeconds(float $seconds): void
  {
    if (!is_finite($seconds) || $seconds < 0.0 || $seconds > PresentationCameraMotion::MAX_SECONDS) {
      throw new InvalidArgumentException('Camera motion duration must be finite and from zero to 60 seconds.');
    }
  }

  /** The renderer retains a descriptor until it is replaced or explicitly removed. */
  private function updatePresentationMotion(array $before, float $seconds, CameraMotionEasing $easing,
    bool $keepTiming = false, bool $forceNew = false): void
  {
    if ($seconds === 0.0) { $this->presentationMotion = null; return; }
    $current = $this->presentationMotion;
    if (!$forceNew && $before === $this->getWorldOrigin()
      && ($current === null || $keepTiming || ($current->seconds === $seconds && $current->easing === $easing))) { return; }
    if (self::$motionSequence === PHP_INT_MAX) { throw new \OverflowException('Camera transition ID sequence exhausted.'); }
    $this->presentationMotion = new PresentationCameraMotion('camera-motion-' . ++self::$motionSequence, $seconds, $easing);
  }

  /** Map installation/provider validates this before bypassing terminal map drawing. */
  public function setRetainedWorldAvailable(bool $available): void
  {
    $this->retainedWorldAvailable = $available;
  }

  /**
   * Gets the world space position of a screen space position.
   *
   * @param Vector2 $screenSpacePosition The screen space position.
   * @return Vector2 The world space position.
   */
  public function getWorldSpacePosition(Vector2 $screenSpacePosition): Vector2
  {
    $renderOffset = $this->getRenderOffset();

    return new Vector2(
      $screenSpacePosition->x - $renderOffset->x + $this->screen->getX(),
      $screenSpacePosition->y - $renderOffset->y + $this->screen->getY(),
    );
  }

  /**
   * Renders content on the screen.
   *
   * @param array $output The output to render.
   * @param Vector2 $worldSpacePosition The world space position.
   */
  public function renderOnScreen(array $output, Vector2 $worldSpacePosition): void
  {
    $screenSpacePosition = $this->getScreenSpacePosition($worldSpacePosition);

    // Routed through Console so the cell buffer stays a faithful picture of
    // the screen. Writing sprites straight to the terminal used to leave the
    // buffer unaware of them, which made "this row is unchanged" an unsafe
    // conclusion and left sprite trails behind the player.
    foreach (array_values($output) as $rowIndex => $row) {
      Console::write(
        TerminalText::stabilize((string) $row),
        (int) $screenSpacePosition->x,
        (int) $screenSpacePosition->y + $rowIndex
      );
    }
  }

  /**
   * Renders output directly at the provided screen-space position.
   *
   * This is useful for overlays such as wide player sprites whose terminal
   * cell width should not alter the camera's world-space bookkeeping.
   *
   * @param string[]|string $output The output to render.
   * @param Vector2 $screenSpacePosition The zero-based screen-space position.
   * @return void
   */
  public function renderAtScreenPosition(array|string $output, Vector2 $screenSpacePosition): void
  {
    $rows = is_array($output) ? $output : [$output];

    foreach (array_values($rows) as $rowIndex => $row) {
      Console::write(
        TerminalText::stabilize((string) $row),
        (int) $screenSpacePosition->x,
        (int) $screenSpacePosition->y + $rowIndex
      );
    }
  }

  /**
   * Resets the position of the camera.
   *
   * @param Player $player
   * @return void
   */
  public function resetPosition(Player $player): void
  {
    if ($this->transition !== null) { $this->transition = null; $this->presentationMotion = null; }
    $before = $this->getWorldOrigin();
    $x = 0;
    $y = 0;
    $maxX = max(0, $this->worldSpaceWidth - $this->screen->getWidth());
    $maxY = max(0, $this->worldSpaceHeight - $this->screen->getHeight());

    if ($this->worldSpaceWidth > $this->screen->getWidth()) {
      $x = clamp(intval($player->position->x) - $this->getHorizontalFocusPosition(), 0, $maxX);
    }

    if ($this->worldSpaceHeight > $this->screen->getHeight()) {
      $y = clamp(intval($player->position->y) - $this->getVerticalFocusPosition(), 0, $maxY);
    }

    $this->screen->setX($x);
    $this->screen->setY($y);
    if ($before !== $this->getWorldOrigin()) { $this->presentationMotion = null; }
  }

  /**
   * Scrolls the view to a world position, as far as the map's edge allows. The camera owns its presentation motion:
   * a scroll ends any transition and retires a motion declared for the origin it leaves, so a retained renderer never
   * sees one motion id carry two origins.
   *
   * @return bool True if the view moved.
   */
  public function scrollTo(int $x, int $y): bool
  {
    $position = $this->clampPosition(new Vector2($x, $y));
    if ($position->x === $this->position->x && $position->y === $this->position->y) {
      return false;
    }
    $this->transition = null;
    $before = $this->getWorldOrigin();
    $this->screen->setX($position->x);
    $this->screen->setY($position->y);
    if ($before !== $this->getWorldOrigin()) { $this->presentationMotion = null; }
    return true;
  }

  /**
   * Resizes the camera viewport to match the current screen size.
   *
   * @param int $width The new viewport width.
   * @param int $height The new viewport height.
   * @return void
   */
  public function resizeViewport(int $width, int $height): void
  {
    $this->framingOwner = null; $this->framingOrigin = null; $this->presentationMotion = null;
    $this->transition = null; $this->framingRange = null;
    $this->width = max(1, $width);
    $this->height = max(1, $height);
    $this->screen->setWidth($this->width);
    $this->screen->setHeight($this->height);

    $maxX = max(0, $this->worldSpaceWidth - $this->screen->getWidth());
    $maxY = max(0, $this->worldSpaceHeight - $this->screen->getHeight());

    $this->screen->setX(clamp($this->screen->getX(), 0, $maxX));
    $this->screen->setY(clamp($this->screen->getY(), 0, $maxY));
  }

  /**
   * Returns the horizontal focus column used to keep the player centered.
   *
   * @return int The focus column.
   */
  public function getHorizontalFocusPosition(): int
  {
    return intdiv(max(0, $this->screen->getWidth() - 1), 2);
  }

  /**
   * Returns the vertical focus row used to keep the player centered.
   *
   * @return int The focus row.
   */
  public function getVerticalFocusPosition(): int
  {
    return intdiv(max(0, $this->screen->getHeight() - 1), 2);
  }

  /**
   * Returns the viewport render offset used to center smaller maps.
   *
   * The camera position remains in world space so that scrolling logic does
   * not change. Only the on-screen render origin is adjusted.
   *
   * @return Vector2 The render offset.
   */
  protected function getRenderOffset(): Vector2
  {
    if ($this->framingOrigin === null && $this->transition === null) {
      return new Vector2(intdiv(max(0, (int)$this->screen->getWidth() - $this->worldSpaceWidth), 2),
        intdiv(max(0, (int)$this->screen->getHeight() - $this->worldSpaceHeight), 2));
    }
    $origin = $this->getWorldOrigin();
    return new Vector2($this->screen->getX() - $origin['x'], $this->screen->getY() - $origin['y']);
  }

  /**
   * Returns the width of the world currently visible in the viewport.
   *
   * @return int The visible world width.
   */
  protected function getVisibleWorldWidth(): int
  {
    return min($this->screen->getWidth(), max(0, $this->worldSpaceWidth - $this->screen->getX()));
  }

  /**
   * Returns the height of the world currently visible in the viewport.
   *
   * @return int The visible world height.
   */
  protected function getVisibleWorldHeight(): int
  {
    return min($this->screen->getHeight(), max(0, $this->worldSpaceHeight - $this->screen->getY()));
  }
}
