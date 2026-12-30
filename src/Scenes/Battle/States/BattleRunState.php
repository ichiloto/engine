<?php

namespace Ichiloto\Engine\Scenes\Battle\States;

use Ichiloto\Engine\Battle\Engines\ActiveTime\ActiveTimeBattleConfig;
use Ichiloto\Engine\Battle\Engines\ActiveTime\ActiveTimeBattleEngine;
use Ichiloto\Engine\Battle\Engines\BattleEngineContext;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedBattleConfig;
use Ichiloto\Engine\Battle\Engines\TurnBasedEngines\TurnBasedEngine;
use Ichiloto\Engine\Battle\Interfaces\BattleEngineContextInterface;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\IO\Input;
use Ichiloto\Engine\IO\InputManager;
use Ichiloto\Engine\Scenes\SceneStateContext;
use RuntimeException;

/**
 * Represents the battle run state.
 *
 * @package Ichiloto\Engine\Scenes\Battle\States
 */
class BattleRunState extends BattleSceneState
{
  /**
   * @var BattleEngineContextInterface|null The battle engine context.
   */
  protected ?BattleEngineContextInterface $battleEngineContext = null;
  private bool $waitingForFormation = false;

  public function suspend(): void
  {
    if ($this->engine instanceof TurnBasedEngine) { $this->engine->setBattleStateClockSuspended(true); }
    $this->ui->pauseTiming();
  }

  public function resume(): void
  {
    if ($this->waitingForFormation) { return; }
    $this->ui->resumeTiming();
    if ($this->engine instanceof TurnBasedEngine) { $this->engine->setBattleStateClockSuspended(false); }
  }

  /**
   * @inheritDoc
   */
  public function enter(): void
  {
    $characters = $this->scene->partyBattlers;
    $names = array_map(fn(CharacterInterface $character) => $character->name, $characters);
    $settings = is_array($this->scene->config?->settings ?? null) ? $this->scene->config->settings : [];
    $activeTimeSettings = is_array($settings['activeTime'] ?? null) ? $settings['activeTime'] : [];

    $this->ui->render();
    $this->ui->characterNameWindow->setNames($names);
    $this->ui->characterStatusWindow->setCharacters($characters);
    $this->ui->characterStatusWindow->clearAtbPercentages();

    $this->battleEngineContext = new BattleEngineContext(
      $this->scene->getGame(),
      $this->scene->party,
      $this->scene->troop,
      $this->ui
    );

    if ($this->engine instanceof ActiveTimeBattleEngine) {
      $this->engine->configure(new ActiveTimeBattleConfig(
        $this->scene->party,
        $this->scene->troop,
        $this->ui,
        $this->scene->events,
        strval($activeTimeSettings['mode'] ?? 'wait'),
        max(1.0, floatval($activeTimeSettings['baseFillRate'] ?? 35)),
        max(0.0, floatval($activeTimeSettings['speedFactorPercent'] ?? 100)) / 100,
        max(0.0, floatval($activeTimeSettings['openingVariance'] ?? ActiveTimeBattleConfig::DEFAULT_OPENING_VARIANCE)),
        max(0.0, floatval($activeTimeSettings['openingSpeedFactorPercent'] ?? ActiveTimeBattleConfig::DEFAULT_OPENING_SPEED_FACTOR * 100)) / 100,
        min(100, max(0, intval($settings['opening']['preemptiveChancePercent'] ?? $activeTimeSettings['surpriseAttackChancePercent'] ?? 8))),
        min(100, max(0, intval($settings['opening']['ambushChancePercent'] ?? $activeTimeSettings['backAttackChancePercent'] ?? 6))),
        $settings,
        partyRoster: $this->scene->config?->partyRoster,
      ));
    } else {
      $this->engine->configure(new TurnBasedBattleConfig(
        $this->scene->party,
        $this->scene->troop,
        $this->ui,
        $this->scene->events,
        $settings,
        partyRoster: $this->scene->config?->partyRoster,
      ));
    }

    $this->engine->start();
  }

  /**
   * @inheritDoc
   * @throws \Exception
   */
  public function execute(?SceneStateContext $context = null): void
  {
    $this->handleActions();
    if ($this->scene->getGame()->hasStopped() || $this->scene->state !== $this
      || $this->scene->getGame()->sceneManager->currentScene !== $this->scene) { return; }
    if (!$this->canAdvanceFormation()) { return; }
    $this->engine->run($this->battleEngineContext ?? throw new RuntimeException('Battle engine context is not set.'));

    if ($this->scene->getGame()->hasStopped() || $this->scene->state !== $this
      || $this->scene->getGame()->sceneManager->currentScene !== $this->scene) {
      return;
    }

    if ($this->canAdvanceFormation()) { $this->ui->update(); }
  }

  private function canAdvanceFormation(): bool
  {
    if (!$this->scene->pollFormationArtwork()) {
      if (!$this->waitingForFormation) { $this->waitingForFormation = true; $this->suspend(); }
      InputManager::resetState(true);
      return false;
    }
    if (!$this->waitingForFormation) { return true; }
    $this->waitingForFormation = false;
    $this->resume();
    InputManager::resetState(true);
    return false;
  }

  /**
   * @return void
   * @throws \Exception
   */
  protected function handleActions(): void
  {
    if (Input::isButtonDown('quit')) {
      $this->scene->getGame()->quit();
      return;
    }

    if (Input::isButtonDown('pause')) {
      $this->scene->pauseBattle();
    }
  }
}
