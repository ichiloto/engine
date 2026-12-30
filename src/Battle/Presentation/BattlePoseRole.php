<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Animations\ActionMovement;
use Ichiloto\Engine\Battle\BattleAction;
use Ichiloto\Engine\Battle\BattleCommandCatalog;
use Ichiloto\Engine\Battle\BattleCommandType;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\Entities\States\StateDisposition;

enum BattlePoseRole: string
{
  case IDLE = 'idle';
  case ATTACK = 'attack';
  case MOVE = 'move';
  case RETURNING = 'return';
  case WALK = 'walk';
  case WALK_RETURN = 'walk-return';
  case SKILL = 'skill';
  case MAGIC = 'magic';
  case SUMMON = 'summon';
  case PETITION = 'petition';
  case ITEM = 'item';
  case GUARD = 'guard';
  case DAMAGE = 'damage';
  case HEAL = 'heal';
  case AFFLICTED = 'afflicted';
  case ENHANCED = 'enhanced';
  case KNOCKOUT = 'knockout';
  /** An enemy that conceded the battle: it rests on screen out of the fight. */
  case CONCEDE = 'concede';

  /** These poses can appear before a command or as a reaction to an already resolving action. */
  public function usesSceneResources(): bool
  {
    return match ($this) {
      self::IDLE, self::GUARD, self::DAMAGE, self::HEAL, self::AFFLICTED, self::ENHANCED,
      self::KNOCKOUT, self::CONCEDE => true,
      self::ATTACK, self::MOVE, self::RETURNING, self::WALK, self::WALK_RETURN, self::SKILL, self::MAGIC, self::SUMMON,
      self::PETITION, self::ITEM => false,
    };
  }

  /** These resting roles first need artwork when a condition presents them. */
  public function isConditionPose(): bool
  {
    return $this === self::AFFLICTED || $this === self::ENHANCED;
  }

  public static function getForAction(?BattleAction $action): self
  {
    return match (BattleCommandCatalog::getActionType($action)) {
      BattleCommandType::ATTACK => self::ATTACK,
      BattleCommandType::MAGIC => self::MAGIC,
      BattleCommandType::SUMMON => self::SUMMON,
      BattleCommandType::ITEM => self::ITEM,
      BattleCommandType::GUARD => self::GUARD,
      BattleCommandType::SKILL, BattleCommandType::ESCAPE => self::SKILL,
    };
  }

  /** Short steps have their own artwork. Running poses belong to an admitted target route. */
  public static function getForMovement(ActionMovement $movement, ?BattleTravelPlan $travel, bool $returning = false): ?self
  {
    if ($movement === ActionMovement::RUN_TO_TARGET && !($travel?->isPossible ?? false)) { return null; }
    return self::getForDeclaredMovement($movement, $returning);
  }

  /** Focus prepares candidate movement art before the command knows its target route. */
  public static function getForDeclaredMovement(ActionMovement $movement, bool $returning = false): ?self
  {
    return match ($movement) {
      ActionMovement::STEP => $returning ? self::WALK_RETURN : self::WALK,
      ActionMovement::RUN_TO_TARGET => $returning ? self::RETURNING : self::MOVE,
      ActionMovement::STATIONARY, ActionMovement::FLASH_STEP, ActionMovement::FLASH_STEP_PAST_TARGET => null,
    };
  }

  public function isMovementPose(): bool
  {
    return match ($this) {
      self::MOVE, self::RETURNING, self::WALK, self::WALK_RETURN => true,
      default => false,
    };
  }

  public function isStepPose(): bool
  {
    return $this === self::WALK || $this === self::WALK_RETURN;
  }

  public static function getRestingRole(CharacterInterface $battler): self
  {
    return match (true) {
      $battler->isKnockedOut => self::KNOCKOUT,
      ($battler->hasConceded ?? false) => self::CONCEDE,
      ($battler->isGuarding ?? false) => self::GUARD,
      method_exists($battler, 'getStateDisposition') && $battler->getStateDisposition() === StateDisposition::HARMFUL => self::AFFLICTED,
      method_exists($battler, 'getActionBlockingState') && $battler->getActionBlockingState() !== null => self::AFFLICTED,
      method_exists($battler, 'hasNegativeStatStage') && $battler->hasNegativeStatStage() => self::AFFLICTED,
      method_exists($battler, 'getStateDisposition') && $battler->getStateDisposition() === StateDisposition::BENEFICIAL => self::ENHANCED,
      method_exists($battler, 'hasPositiveStatStage') && $battler->hasPositiveStatStage() => self::ENHANCED,
      default => self::IDLE,
    };
  }
}
