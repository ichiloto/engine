<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Animations\Timelines\CompiledEffectTimeline;
use Ichiloto\Engine\Animations\Timelines\EffectCadence;
use Ichiloto\Engine\Animations\Timelines\EffectPresentation;
use Ichiloto\Engine\Animations\Timelines\EffectTimelineLibrary;
use Ichiloto\Engine\Entities\Interfaces\CharacterInterface;
use Ichiloto\Engine\Entities\Character;
use Ichiloto\Engine\IO\Console\TerminalText;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use Ichiloto\Engine\Util\Debug;
use Ichiloto\Engine\Util\Interfaces\ConfigInterface;
use InvalidArgumentException;
use Throwable;

/** Project/theme references use state identity and stat role, not battler names. */
final class BattleConditionEffects
{
  private array $bindings = [];
  private array $diagnostics = [];
  private readonly BattleConditionSlots $slots;
  private readonly bool $hasInterceptionBindings;

  public static function createFromConfig(EffectTimelineLibrary $library, ?ConfigInterface $configuration = null): self
  {
    $configuration ??= ProjectConfig::findForGame();
    return new self($library, $configuration?->get('ui.battle.conditions', []) ?? []);
  }

  public function __construct(private readonly EffectTimelineLibrary $library, array $bindings = [])
  {
    $this->slots = new BattleConditionSlots();
    if (array_diff(array_keys($bindings), ['states', 'statStages', 'interceptions']) !== []) {
      throw new InvalidArgumentException('Battle condition effects accept states, statStages and interceptions.');
    }
    foreach (['states', 'statStages', 'interceptions'] as $key) {
      if (array_key_exists($key, $bindings) && !is_array($bindings[$key])) {
        throw new InvalidArgumentException('Condition binding groups must be arrays.');
      }
    }
    foreach (['states' => 'state:', 'interceptions' => 'interception:'] as $group => $prefix) {
      foreach ($bindings[$group] ?? [] as $id => $effect) {
        if (trim((string)$id) === '') {
          throw new InvalidArgumentException('State effect bindings require existing non-empty state IDs.');
        }
        $this->bind($prefix . $id, $effect);
      }
    }
    foreach ($bindings['statStages'] ?? [] as $stat => $roles) {
      if (!in_array($stat, Character::buffableStats(), true) || !is_array($roles)
        || array_diff(array_keys($roles), ['positive', 'negative']) !== []) {
        throw new InvalidArgumentException('Stat effects require a buffable stat and positive/negative roles.');
      }
      foreach ($roles as $role => $effect) { $this->bind('stat:' . $stat . ':' . $role, $effect); }
    }
    $this->hasInterceptionBindings = ($bindings['interceptions'] ?? []) !== [];
  }

  private function bind(string $key, mixed $effect): void
  {
    if (!is_string($effect)) { throw new InvalidArgumentException('Condition effects reference timeline IDs.'); }
    EffectTimelineLibrary::assertId($effect);
    $this->bindings[$key] = $effect;
  }

  public function createPlayback(CharacterInterface $battler, float $seconds, bool $useBindings = true): ?BattlerConditionEffect
  {
    if (!is_finite($seconds) || $seconds < 0) { throw new InvalidArgumentException('Condition time must be finite and non-negative.'); }
    $entries = $this->slots->assign($battler, BattlerConditions::getEntries($battler),
      static fn(array $entry): int => TerminalText::displayWidth($entry['glyph']) + 1);
    return !$battler->isFighting || $entries === [] ? null : new BattlerConditionEffect($battler, $entries, $this, $seconds, $useBindings);
  }

  public function getTimeline(string $key, bool $terminal): ?CompiledEffectTimeline
  {
    return $this->loadTimeline($key, $terminal ? EffectPresentation::TERMINAL : EffectPresentation::GRAPHICAL, loop: true);
  }

  public function getInterceptionTimeline(string $stateId, EffectPresentation $presentation): ?CompiledEffectTimeline
  {
    return $this->loadTimeline('interception:' . $stateId, $presentation, loop: false);
  }

  /** Every authored binding, including currently inactive conditions, for inspection and validation.
   * @return list<CompiledEffectTimeline>
   */
  public function getDeclaredTimelines(): array
  {
    $timelines = [];
    foreach ($this->bindings as $key => $id) {
      $timeline = $this->loadValidatedTimeline($id, EffectPresentation::GRAPHICAL, !str_starts_with($key, 'interception:'));
      $timelines[$id] = $timeline;
    }
    return array_values($timelines);
  }

  /** @param list<CharacterInterface> $battlers @return list<string> */
  public function getActiveLoopIds(array $battlers): array
  {
    if ($this->bindings === []) { return []; }
    $ids = [];
    foreach ($battlers as $battler) {
      if (!$battler->isFighting) { continue; }
      foreach (BattlerConditions::getEntries($battler) as $entry) {
        $id = $this->bindings[$entry['key']] ?? null;
        if ($id !== null) { $ids[$id] = $id; }
      }
    }
    return array_values($ids);
  }

  /** Result effects can start after resolution even when the command has no other graphics. */
  public function hasInterceptionBindings(): bool
  {
    return $this->hasInterceptionBindings;
  }

  /** Loads an authored timeline without the runtime fallback, for authoring validation. */
  public function loadInterceptionTimeline(string $id, EffectPresentation $presentation): CompiledEffectTimeline
  {
    return $this->loadValidatedTimeline($id, $presentation, loop: false);
  }

  /** Loads a persistent state or stat-stage timeline for authoring validation. */
  public function loadLoopingTimeline(string $id, EffectPresentation $presentation): CompiledEffectTimeline
  {
    return $this->loadValidatedTimeline($id, $presentation, loop: true);
  }

  /** Checks a battle-compiled timeline, including unsaved authoring data. */
  public static function validateInterceptionTimeline(CompiledEffectTimeline $timeline): void
  {
    self::validateTimeline($timeline, loop: false);
  }

  /** Checks a battle-compiled timeline for a persistent state or stat stage. */
  public static function validateLoopingTimeline(CompiledEffectTimeline $timeline): void
  {
    self::validateTimeline($timeline, loop: true);
  }

  private function loadTimeline(string $key, EffectPresentation $presentation, bool $loop): ?CompiledEffectTimeline
  {
    $id = $this->bindings[$key] ?? null;
    if ($id === null) { return null; }
    try {
      return $this->loadValidatedTimeline($id, $presentation, $loop);
    } catch (Throwable $error) {
      $this->reportFailure($id . ':' . $presentation->value, $error);
      return null;
    }
  }

  private function loadValidatedTimeline(string $id, EffectPresentation $presentation, bool $loop): CompiledEffectTimeline
  {
    $timeline = $this->library->load($id, true, $presentation);
    self::validateTimeline($timeline, $loop);
    return $timeline;
  }

  private static function validateTimeline(CompiledEffectTimeline $timeline, bool $loop): void
  {
    if ($timeline->cadence !== EffectCadence::FIXED || ($timeline->defaults['playback']['loop'] ?? false) !== $loop
      || $timeline->cueSchedule !== [] || isset($timeline->defaults['stage'])) {
      $kind = $loop ? 'Looping condition' : 'One-shot interception';
      throw new InvalidArgumentException($kind . ' effects require fixed presentation without cues or a stage.');
    }
    $anchors = $loop ? ['target', 'caster'] : ['target'];
    foreach ($timeline->playbackSegments as $segment) {
      if (!in_array($segment['layer'], ['image', 'glyph', 'text', 'tone'], true)) {
        throw new InvalidArgumentException('Condition effects accept attached image, glyph, text and tone tracks.');
      }
      foreach ($segment['drawCommands'] as $command) {
        if (!in_array($command['payload']['anchor'] ?? 'target', $anchors, true)) {
          throw new InvalidArgumentException('Condition effects must attach to their battler, not the screen.');
        }
      }
    }
    $rest = $timeline->defaults['restFrame'] ?? 0;
    if ($timeline->playbackSegments !== [] && !array_any($timeline->playbackSegments, static fn(array $segment): bool =>
      $segment['startFrame'] <= $rest && $rest <= $segment['endFrame']
        && array_any($segment['drawCommands'], static fn(array $command): bool => $command['visible'] ?? true))) {
      throw new InvalidArgumentException('A condition effect needs a visible reduced-motion restFrame.');
    }
  }

  public function reportFailure(string $key, Throwable $error): void
  {
    if (isset($this->diagnostics[$key])) { return; }
    $this->diagnostics[$key] = true;
    Debug::warn('Battle condition effect unavailable; retaining semantic badges/terminal text: ' . $key . ': ' . $error->getMessage());
  }
}
