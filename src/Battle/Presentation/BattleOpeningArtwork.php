<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Battle\InherentAttack;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\UI\Accessibility;
use Ichiloto\Engine\Util\Debug;
use Throwable;

/** Speculates on ordinary attacks while their arena is being admitted. Owns at most one worker. */
final class BattleOpeningArtwork
{
  private ?CharacterInterface $actor = null;
  /** @var list<BattlerPose> */
  private array $poses = [];
  private ?BattleArtworkPreparation $preparation = null;

  /** @param list<CharacterInterface> $remaining Current front line and enemies in presentation order. */
  public function __construct(
    private readonly GraphicalBattlePresentation $presentation,
    private readonly BattleEffectResources $effects,
    private array $remaining,
  ) {}

  /** Advance one speculative source. Neither reveal nor gameplay waits for this queue. */
  public function advance(): void
  {
    if ($this->preparation !== null && !$this->preparation->poll()) { return; }
    $this->preparation = null;
    $this->poses = [];
    $this->actor = array_shift($this->remaining);
    if ($this->actor === null) { return; }
    try {
      $action = InherentAttack::createAction($this->actor);
      $animation = $this->effects->getActionAnimationForPreparation($this->actor, $action);
      $this->poses = $this->presentation->getCommandPoses(
        $this->actor, $animation?->id, BattlePoseRole::getForAction($action),
        $animation?->movement ?? ActionMovement::STEP, Accessibility::prefersReducedMotion());
      if ($this->poses !== []) {
        $this->preparation = $this->presentation->prepareCommandArtwork($this->poses);
        $this->preparation->poll();
      }
    } catch (Throwable $failure) {
      $this->cancel();
      Debug::warn('Opening attack artwork preparation unavailable: ' . $failure->getMessage());
    }
  }

  /** A real selection wins over speculation. Transfer only the exact current actor and pose set. */
  /** @param list<BattlerPose> $poses */
  public function take(CharacterInterface $actor, array $poses): ?BattleArtworkPreparation
  {
    $selected = null;
    if ($this->actor === $actor && $this->poses === $poses) {
      $selected = $this->preparation;
      $this->preparation = null;
    }
    $this->cancel();
    return $selected;
  }

  public function cancel(): void
  {
    $this->preparation?->cancel();
    $this->preparation = null;
    $this->remaining = $this->poses = [];
    $this->actor = null;
  }
}
