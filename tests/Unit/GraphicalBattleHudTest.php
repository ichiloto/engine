<?php

declare(strict_types=1);

use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleHudListSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleHudRow;
use Ichiloto\Engine\Battle\Presentation\BattleHudSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleHudStatusRow;
use Ichiloto\Engine\Battle\Presentation\BattleHudStatusSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleUiSkin;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattleHud;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\PresentationColor;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Config\PlaySettings;
use Ichiloto\Engine\Util\Config\ProjectConfig;
use Ichiloto\Engine\UI\Presentation\MenuDirection;
use Ichiloto\Engine\UI\Presentation\MenuIconRegistry;

function hudTestSkin(?MenuIconRegistry $icons = null): BattleUiSkin
{
  $textures = [];
  foreach (['panel', 'quiet', 'track', 'hp', 'mp', 'atb', 'selector', 'target', 'queued'] as $role) {
    $textures[$role] = new CanvasNineSlice($role . '.png', new SpriteSourceRect(0, 0, 8, 8));
  }
  $colors = [];
  foreach (['text', 'muted', 'selected', 'focus', 'disabled', 'damage', 'healing', 'mp', 'ink'] as $role) {
    $colors[$role] = PresentationColor::rgb(200, 200, 200);
  }
  return new BattleUiSkin($textures, $colors, icons: $icons);
}

function getHudTestLayout(?MenuIconRegistry $icons = null): BattleCanvasLayout
{
  return new BattleCanvasLayout(1350, 720,
    skin: hudTestSkin($icons),
    feedbackArea: new CanvasRectangle(0, 80, 1350, 452));
}

it('contains replaceable theme command icons and aligns labels independently of legacy abbreviations', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-hud-icons-' . bin2hex(random_bytes(4));
  mkdir($root);
  $hud = new BattleHudSnapshot(context: new BattleHudListSnapshot('Attack', '', [
    new BattleHudRow(0, 'Attack', true, iconRole: 'command.attack'),
    new BattleHudRow(1, 'Custom strike (4 MP)', false, iconRole: 'command.skill'),
  ], 0, 0, 4, 2, 1, 1));
  try {
    foreach (['first.png', 'second.png'] as $asset) {
      file_put_contents($root . '/' . $asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 32, 16));
      $arena = getHudTestLayout(new MenuIconRegistry($root, ['command.attack' => $asset, 'command.skill' => $asset]));
      $frame = GraphicalBattleHud::compose($arena, $hud, 'submenu', 0, $root);
      expect(GraphicalBattleHud::preflight($arena, $root))->toBe([$asset => 32 * 16 * 4]);
      $icons = array_values(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'hud-submenu-icon-')));
      expect($icons)->toHaveCount(2)
        ->and($icons[0]->asset)->toBe($asset)
        ->and($icons[0]->destination->width)->toBe(16.0)
        ->and($icons[0]->destination->height)->toBe(8.0)
        ->and($icons[0]->destination->x)->toBe(180.0);
      $text = array_column($frame->textLayers, null, 'id');
      expect($icons[0]->layer)->toBeGreaterThan($text['hud-submenu-highlight']->layer);
      $labels = $text['hud-submenu-rows'];
      expect($labels->x)->toBe(204.0)
        ->and(array_column($labels->runs, 'text'))->toBe(['Attack', 'Custom strike (4 MP)']);
    }
    unlink($root . '/first.png');
    $arena = getHudTestLayout(new MenuIconRegistry($root, ['command.attack' => 'first.png',
      'command.skill' => 'second.png', 'unknown' => 'second.png']));
    $frame = GraphicalBattleHud::compose($arena, $hud, 'submenu', 0, $root);
    expect(GraphicalBattleHud::preflight($arena, $root))->toBe(['second.png' => 32 * 16 * 4])
      ->and(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'hud-submenu-icon-')))->toBe([])
      ->and(array_column($frame->textLayers, null, 'id')['hud-submenu-rows']->x)->toBe(180.0);
    file_put_contents($root . '/first.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 16, 32));
    $repaired = GraphicalBattleHud::compose($arena, $hud, 'submenu', 0, $root);
    $icon = array_values(array_filter($repaired->images, fn($image) => str_starts_with($image->id, 'hud-submenu-icon-')))[0];
    expect($icon->destination->width)->toBe(8.0)->and($icon->destination->height)->toBe(16.0);
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

function hudTestList(string $title, array $labels, int $selected = 0, string $help = ''): BattleHudListSnapshot
{
  return new BattleHudListSnapshot($title, $help, array_map(fn($index) => new BattleHudRow($index, $labels[$index], $index === $selected),
    array_keys($labels)), $selected, 0, 4, count($labels), 1, 1);
}

it('marks the tutorial command without moving the active command cursor', function () {
  $hud = new BattleHudSnapshot(
    commands: new BattleHudListSnapshot('Command', '', [
      new BattleHudRow(0, 'Attack', true),
      new BattleHudRow(1, 'Summon', false, tutorialTarget: true),
    ], 0, 0, 4, 2, 1, 1),
    context: new BattleHudListSnapshot('', '', [], -1, 0, 4, 0, 1, 1, 'Choose Summon.'),
  );
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'command', 0);
  $layers = array_column($frame->textLayers, null, 'id');
  expect($layers['hud-command-tutorial-1']->runs[0]->text)->toBe('!')
    ->and($layers['hud-submenu-empty']->runs[0]->text)->toBe('Choose Summon.')
    ->and($hud->commands->activeIndex)->toBe(0)
    ->and($hud->commands->rows[1]->selected)->toBeFalse();
});

it('preserves command context name and resource rows without terminal borders', function () {
  $hud = new BattleHudSnapshot(hudTestList('Command 1/2', ['Attack', 'Skill', 'Magic', 'Item'], help: 'i:Info'),
    hudTestList('Magic', ['Cure  3 MP'], help: 'enter:Select i:Info c:Back'),
    hudTestList('Name', ['Hero', 'Oracle', 'Strider', 'Sentinel']),
    new BattleHudStatusSnapshot('', '', array_map(fn($index) => new BattleHudStatusRow($index, 1234 + $index, 2000, 19, 30, 0.5), range(0, 3))));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0);
  $layers = array_column($frame->textLayers, null, 'id');
  expect($layers['hud-command-title']->runs[0]->text)->toBe('Command 1/2')
    ->and($layers['hud-submenu-rows']->runs[0]->text)->toBe('Cure  3 MP')
    ->and($layers['hud-submenu-help']->runs[0]->text)->toBe('enter:Select i:Info c:Back');
  foreach (range(0, 3) as $index) {
    $baseline = fn($id) => $layers[$id]->y + $layers[$id]->runs[$index]->row * $layers[$id]->grid->cellHeight;
    expect($baseline('hud-names-rows'))->toBe($baseline('hud-hp-rows'))
      ->and($baseline('hud-hp-rows'))->toBe($baseline('hud-mp-rows'));
  }
  $cursors = array_values(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'hud-cursor')));
  expect($cursors)->toHaveCount(1)->and($cursors[0]->destination->x)->toBe(156.0)
    ->and(count($frame->textLayers))->toBeLessThanOrEqual(64);
});

it('moves only the input-owned cursor and keeps persistent selection stationary', function () {
  $hud = new BattleHudSnapshot(hudTestList('Command', ['Attack']), hudTestList('Attack', ['Strike']), hudTestList('Name', ['Hero']));
  $first = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'command', 0);
  $second = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'command', 0.6);
  expect($first->textLayers)->toEqual($second->textLayers);
  $moving = [];
  foreach ($first->images as $index => $image) {
    if ($image->destination != $second->images[$index]->destination) { $moving[] = $image->id; }
  }
  expect($moving)->toBe(['hud-cursor-1-1'])
    ->and(GraphicalBattleHud::cursorOffset(0.6, false))->toBe(4.0)
    ->and(GraphicalBattleHud::cursorOffset(0.6, true))->toBe(0.0);
  $target = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'target', 0.6);
  expect(array_filter($target->images, fn($image) => str_starts_with($image->id, 'hud-cursor')))->toBe([]);
});

it('labels the player-facing gauge Time without changing its ATB value or texture role', function () {
  $hud = new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '', [new BattleHudStatusRow(0, 100, 100, 7, 10, .5)]));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0);
  $layers = array_column($frame->textLayers, null, 'id');
  expect($layers['hud-stats-Time']->runs[0]->text)->toBe('Time')->and($layers)->not->toHaveKey('hud-stats-ATB')
    ->and(array_filter($frame->images, static fn($image) => str_contains($image->id, 'atb')))->not->toBeEmpty();
});

it('shows the opted-in AP balance alongside HP, MP and Time without adding an unused column', function () {
  $layout = getHudTestLayout();
  $with = GraphicalBattleHud::compose($layout, new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '', [
    new BattleHudStatusRow(0, 90, 100, 27, 30, .7, 36),
  ], 4)), 'command', 0);
  $without = GraphicalBattleHud::compose($layout, new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '', [
    new BattleHudStatusRow(0, 90, 100, 27, 30, .7),
  ], 4)), 'command', 0);
  $optIn = array_column($with->textLayers, null, 'id');
  $legacy = array_column($without->textLayers, null, 'id');
  expect(array_column($optIn['hud-ap-rows']->runs, 'text'))->toBe(['36'])
    ->and(array_column($optIn['hud-stats-AP']->runs, 'text'))->toBe(['AP'])
    ->and($optIn['hud-ap-rows']->x)->toBeGreaterThan($optIn['hud-mp-rows']->x)
    ->and($legacy)->not->toHaveKey('hud-ap-rows');
});

it('omits zero fills and absent ATB while values update immediately', function () {
  $snapshot = fn(int $hp) => new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '', [new BattleHudStatusRow(0, $hp, 100, 7, 10)]));
  $empty = GraphicalBattleHud::compose(getHudTestLayout(), $snapshot(0), null, 0);
  $full = GraphicalBattleHud::compose(getHudTestLayout(), $snapshot(100), null, 0);
  expect(array_filter($empty->images, fn($image) => str_starts_with($image->id, 'hp-fill-')))->toBe([])
    ->and(array_filter($full->images, fn($image) => str_starts_with($image->id, 'atb-')))->toBe([]);
  $values = array_column($full->textLayers, null, 'id');
  expect($values['hud-hp-rows']->runs[0]->text)->toBe('100')->and($values)->not->toHaveKey('hud-stats-Time');
});

it('honors reduced motion without dropping highlights or changing author preferences', function () {
  $previous = new ReflectionClass(ConfigStore::class)->getStaticProperties();
  try {
    ConfigStore::put(ProjectConfig::class, new PlaySettings(['accessibility' => ['reducedMotion' => true]]));
    $hud = new BattleHudSnapshot(hudTestList('Command', ['Attack']));
    expect(GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'command', 0)->toArray())
      ->toBe(GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'command', 0.6)->toArray());
  } finally {
    foreach ($previous as $name => $value) { new ReflectionProperty(ConfigStore::class, $name)->setValue(null, $value); }
  }
});

it('keeps blank context visible and removes all hidden windows on replacement', function () {
  $context = hudTestList('', [], -1);
  expect(GraphicalBattleHud::compose(getHudTestLayout(), new BattleHudSnapshot(context: $context), null, 0)->images)->toHaveCount(1);
  $empty = GraphicalBattleHud::compose(getHudTestLayout(), new BattleHudSnapshot(), null, 0);
  expect($empty->images)->toBe([])->and($empty->textLayers)->toBe([]);
});

it('projects multiline messages inside the existing grown window without changing their source', function () {
  $source = "First line\nSecond line";
  $hud = new BattleHudSnapshot(message: $source, messageRows: 2);
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0);
  $message = array_column($frame->textLayers, null, 'id')['hud-message'];
  expect($hud->message)->toBe($source)
    ->and(array_column($message->runs, 'text'))->toBe(['First line', 'Second line'])
    ->and(array_column($message->runs, 'row'))->toBe([0, 1])
    ->and($message->grid->rows)->toBe(2)
    ->and($frame->images[0]->destination->height)->toBe(80.0);
});

it('bounds visible text before transport while retaining long authored labels in snapshots', function () {
  $source = str_repeat('Long action ', 200) . '99 MP';
  $hud = new BattleHudSnapshot(context: hudTestList('Magic', [$source]), message: str_repeat('m', 2000));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0);
  expect($hud->context->rows[0]->label)->toBe($source);
  foreach ($frame->textLayers as $layer) {
    $layer->bounds->assertWithin(1350, 720);
    foreach ($layer->runs as $run) { $run->assertFits($layer->grid->columns, $layer->grid->rows); }
  }
});

it('leaves canvas layer capacity for simultaneous results with four full HUD rows', function () {
  $list = hudTestList('Title', ['First', 'Second', 'Third', 'Fourth'], help: 'Help');
  $hud = new BattleHudSnapshot($list, $list, $list, new BattleHudStatusSnapshot('', '',
    array_map(fn($i) => new BattleHudStatusRow($i, 1234, 2000, 19, 30, 0.5), range(0, 3))));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0);
  expect($frame->textLayers)->toHaveCount(17);
  $columns = array_column($frame->textLayers, null, 'id');
  foreach (['names', 'command', 'submenu', 'hp', 'mp'] as $role) {
    expect($columns['hud-' . $role . '-rows']->runs)->toHaveCount(4);
  }
});

it('marks invalid maxima with a dash instead of inventing a full or empty resource percentage', function () {
  $hud = new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '',
    array_map(fn($i) => new BattleHudStatusRow($i, 10, 0, 7, -1), range(0, 3))));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0);
  $columns = array_column($frame->textLayers, null, 'id');
  expect(array_column($columns['hud-hp-rows']->runs, 'text'))->toBe(array_fill(0, 4, '10'))
    ->and(array_column($columns['hud-mp-rows']->runs, 'text'))->toBe(array_fill(0, 4, '7'))
    ->and(array_column($columns['hud-hp-unknown']->runs, 'text'))->toBe(array_fill(0, 4, '-'))
    ->and(array_column($columns['hud-mp-unknown']->runs, 'text'))->toBe(array_fill(0, 4, '-'))
    ->and(array_filter($frame->images, fn($image) => preg_match('/^(hp|mp)-fill-/', $image->id)))->toBe([]);
});

it('right aligns resource values at stable right edges as digits grow and shrink', function () {
  $previous = null;
  foreach ([[9, 10, 999, 10000], [10, 9, 1000, 9999]] as $values) {
    $hud = new BattleHudSnapshot(status: new BattleHudStatusSnapshot('', '',
      array_map(fn($index) => new BattleHudStatusRow($index, $values[$index], 10000, $values[3 - $index], 10000, 0.5), range(0, 3))));
    $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0);
    $layers = array_column($frame->textLayers, null, 'id');
    foreach (['hp', 'mp'] as $resource) {
      $layer = $layers['hud-' . $resource . '-rows'];
      foreach ($layer->runs as $run) {
        expect($run->column + strlen($run->text))->toBe($layer->grid->columns);
      }
      if ($previous !== null) {
        expect($layer->x)->toBe($previous[$resource]->x)->and($layer->grid)->toEqual($previous[$resource]->grid);
      }
    }
    $previous = ['hp' => $layers['hud-hp-rows'], 'mp' => $layers['hud-mp-rows']];
  }
});

it('retains healthy HUD artwork and themed gauges when optional textures disappear and return', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-hud-fallback-' . bin2hex(random_bytes(4));
  mkdir($root);
  $arena = getHudTestLayout();
  $hud = new BattleHudSnapshot(hudTestList('Command', ['Attack']), status: new BattleHudStatusSnapshot('', '',
    [new BattleHudStatusRow(0, 50, 100, 7, 10, 0.5)]));
  try {
    file_put_contents($root . '/panel.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
    expect(GraphicalBattleHud::preflight($arena, $root))->toHaveCount(1);
    $frame = GraphicalBattleHud::compose($arena, $hud, 'command', 0, $root);
    expect(array_unique(array_column($frame->images, 'asset')))->toBe(['panel.png']);
    $layers = array_column($frame->textLayers, null, 'id');
    expect($layers)->toHaveKeys(['hud-command-rows', 'hud-hp-rows', 'hud-hp-unknown', 'hud-cursor-fallback'])
      ->and($layers['hud-hp-unknown']->runs[0]->text)->toBe('50%')
      ->and($layers['hud-hp-unknown']->runs[0]->background)->toBe($arena->skin->colors['ink']);
    file_put_contents($root . '/hp.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
    $repaired = GraphicalBattleHud::compose($arena, $hud, 'command', 0, $root);
    expect(array_column($repaired->images, 'asset'))->toContain('hp.png')
      ->and(array_column($repaired->textLayers, 'id'))->not->toContain('hud-hp-unknown');
    unlink($root . '/panel.png');
    $missingPanel = GraphicalBattleHud::compose($arena, $hud, 'command', 0, $root);
    expect(array_column($missingPanel->textLayers, null, 'id')['hud-command-rows']->runs[0]->background)->toBe($arena->skin->colors['ink']);
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('keeps the combined battlefield and healthy HUD image budget strict', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-hud-budget-' . bin2hex(random_bytes(4));
  mkdir($root);
  try {
    foreach (['panel.png', 'arena.png'] as $asset) {
      file_put_contents($root . '/' . $asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 3072, 3072));
    }
    expect(fn() => GraphicalBattleHud::preflight(getHudTestLayout(), $root,
      [new CanvasImage('arena', 'arena.png', new CanvasRectangle(0, 0, 1350, 720))]))->toThrow(RuntimeException::class, '64 MiB');
    $icons = new MenuIconRegistry($root, ['command.attack' => 'arena.png']);
    expect(fn() => GraphicalBattleHud::preflight(getHudTestLayout($icons), $root))
      ->toThrow(RuntimeException::class, '64 MiB');
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('draws a panel\'s control hints as keycaps from the menu theme and keeps its text without one', function () {
  $hints = [new \Ichiloto\Engine\IO\ActionHint('battle_info', 'Info', \Ichiloto\Engine\IO\ControlHint::keyboard(\Ichiloto\Engine\IO\Enumerations\KeyCode::I)),
    new \Ichiloto\Engine\IO\ActionHint('battle_back', 'Back', \Ichiloto\Engine\IO\ControlHint::keyboard(\Ichiloto\Engine\IO\Enumerations\KeyCode::C))];
  $list = new BattleHudListSnapshot('Magic', '[I] Info  [C] Back', [new BattleHudRow(0, 'Cure', true)], 0, 0, 4, 1, 1, 1, hints: $hints);
  $hud = new BattleHudSnapshot(context: $list);
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog(\getTestTemporaryDirectory(), ['schema' => 'ichiloto.menu/1']);
  $keys = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0, null, $theme);
  $layers = array_column($keys->textLayers, null, 'id');
  $help = array_values(array_filter($keys->textLayers, fn($layer) => str_starts_with($layer->id, 'hud-submenu-help')));
  $names = array_merge(...array_map(fn($layer) => array_column(array_filter($layer->runs, fn($run) => $run->foreground !== null), 'text'), $help));
  expect($names)->toBe(['I', ' Info', 'C', ' Back'])
    ->and(array_filter($help, fn($layer) => $layer->grid->cellWidth === 1))->not->toBeEmpty()
    // Keys sit with the panel's other text, above its frame.
    ->and(min(array_column($help, 'layer')))->toBeGreaterThanOrEqual(array_column($keys->textLayers, null, 'id')['hud-submenu-rows']->layer);
  $text = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0);
  expect(array_column($text->textLayers, null, 'id')['hud-submenu-help']->runs[0]->text)->toBe('[I] Info  [C] Back');
});

function hudOutcomeHints(): array
{
  return [new \Ichiloto\Engine\IO\ActionHint('action', 'Continue',
    \Ichiloto\Engine\IO\ControlHint::keyboard(\Ichiloto\Engine\IO\Enumerations\KeyCode::SPACE))];
}

/** @return list<string> Every glyph run the canvas draws, in layer order. */
function hudOutcomeTexts(\Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas $canvas, string $prefix = ''): array
{
  $texts = [];
  foreach ($canvas->textLayers as $layer) {
    if (!str_starts_with($layer->id, $prefix)) { continue; }
    foreach ($layer->runs as $run) {
      if ($run->foreground !== null && trim($run->text) !== '') { $texts[] = trim($run->text); }
    }
  }
  return $texts;
}

it('draws every battle result in a themed panel above the battlefield with its controls as keys alone', function (int $width, int $height, int $cellWidth, int $cellHeight) {
  $logs = \getTestTemporaryDirectory() . '/ichiloto-hud-outcome-' . bin2hex(random_bytes(4));
  \Ichiloto\Engine\Util\Debug::configure(['log_directory' => $logs]);
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog(\getTestTemporaryDirectory(), ['schema' => 'ichiloto.menu/1']);
  $arena = new BattleCanvasLayout($width, $height, $cellWidth, $cellHeight, skin: hudTestSkin(),
    feedbackArea: new CanvasRectangle(0, $height / 9, $width, $height * 0.63));
  $results = [
    'escape' => new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Escaped', ['The party slipped away!'], hudOutcomeHints()),
    'defeat' => new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Defeat', ['The party has been wiped out.'], hudOutcomeHints()),
    'paged' => new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Victory - Rewards',
      ['EXP: 120', 'Gold: 40 G', 'Item drops: Potion', 'Kaelion: Level 4!', 'Kaelion learned: Cleave', 'Nivira: Level 3!'],
      [...hudOutcomeHints(), new \Ichiloto\Engine\IO\ActionHint('up', 'Page 1/2',
        \Ichiloto\Engine\IO\ControlHint::keyboard(\Ichiloto\Engine\IO\Enumerations\KeyCode::UP),
        \Ichiloto\Engine\IO\ControlHint::keyboard(\Ichiloto\Engine\IO\Enumerations\KeyCode::DOWN), 'down')], 0, 2),
  ];
  foreach ($results as $kind => $outcome) {
    $frame = GraphicalBattleHud::compose($arena, new BattleHudSnapshot(outcome: $outcome), null, 0, null, $theme);
    $panel = array_values(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'hud-outcome')));
    $left = min(array_map(fn($image) => $image->destination->x, $panel));
    $bottom = max(array_map(fn($image) => $image->destination->y + $image->destination->height, $panel));
    $texts = hudOutcomeTexts($frame);
    expect($panel)->not->toBeEmpty()
      // The theme's framed panel, never the quiet message band or a Terminal border.
      ->and(array_unique(array_map(fn($image) => $image->asset, $panel)))->toBe(['panel.png'])
      ->and($texts)->toContain($outcome->title, ...$outcome->lines)
      ->and(implode('', $texts))->not->toContain('Continue')->not->toContain('Page 1/2')->not->toContain('[')
      ->and(hudOutcomeTexts($frame, 'hud-outcome-keys'))->toEqualCanonicalizing($kind === 'paged' ? ['↑', '↓', 'Space'] : ['Space'])
      // Centred in the band above the battlefield, clear of the party's HUD rows below it.
      ->and(abs($left + ($width - 2 * $left) / 2 - $width / 2))->toBeLessThan(1)
      ->and($bottom)->toBeLessThanOrEqual($arena->getHudTop())
      ->and(count($frame->textLayers))->toBeLessThanOrEqual(\Ichiloto\Engine\Rendering\Presentation\StyledPresentationFrame::MAX_TEXT_LAYERS);
    $title = array_column($frame->textLayers, null, 'id')['hud-outcome-title'];
    expect($title->runs[0]->foreground)->toEqual(hudTestSkin()->colors['focus']);
    if ($kind === 'paged') { expect($texts)->toContain('1 / 2'); }
  }
  expect(file_exists($logs . '/warning.log'))->toBeFalse();
})->with([[1350, 720, 10, 20], [1920, 1080, 14, 30], [945, 540, 7, 15]]);

it('stacks a battle result below a visible battle message instead of covering either', function () {
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog(\getTestTemporaryDirectory(), ['schema' => 'ichiloto.menu/1']);
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), new BattleHudSnapshot(message: 'Could not escape!',
    outcome: new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Defeat', ['The party has been wiped out.'], hudOutcomeHints())),
    null, 0, null, $theme);
  $bounds = fn(string $prefix) => array_values(array_map(fn($image) => $image->destination,
    array_filter($frame->images, fn($image) => str_starts_with($image->id, $prefix))));
  $message = max(array_map(fn($rect) => $rect->y + $rect->height, $bounds('hud-message')));
  $outcome = min(array_map(fn($rect) => $rect->y, $bounds('hud-outcome')));
  expect($outcome)->toBeGreaterThan($message)->and(hudOutcomeTexts($frame))->toContain('Could not escape!', 'Defeat');
});

it('reports a battle result whose keys read as text because the project has no menu theme', function () {
  $logs = \getTestTemporaryDirectory() . '/ichiloto-hud-outcome-' . bin2hex(random_bytes(4));
  \Ichiloto\Engine\Util\Debug::configure(['log_directory' => $logs]);
  $fallbacks = new \Ichiloto\Engine\Rendering\Presentation\PresentationFallbackReport();
  $hud = new BattleHudSnapshot(outcome: new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Escaped',
    ['The party slipped away!'], hudOutcomeHints()));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0, null, null, $fallbacks);
  GraphicalBattleHud::compose(getHudTestLayout(), $hud, null, 0, null, null, $fallbacks);
  // Still the key alone, and the fallback is logged once for its owner, not on every frame.
  expect(hudOutcomeTexts($frame, 'hud-outcome-keys'))->toBe(['[Space]'])
    ->and($fallbacks->getReportedMessages())->toHaveCount(1)
    ->and(substr_count(file_get_contents($logs . '/warning.log'), 'Battle result controls read as text'))->toBe(1);
});

it('rejects a battle result the canvas cannot hold instead of truncating it', function () {
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog(\getTestTemporaryDirectory(), ['schema' => 'ichiloto.menu/1']);
  $long = new \Ichiloto\Engine\Battle\Presentation\BattleOutcomeSnapshot('Victory', [str_repeat('x', 140)], hudOutcomeHints());
  expect(fn() => GraphicalBattleHud::compose(getHudTestLayout(), new BattleHudSnapshot(outcome: $long), null, 0, null, $theme))
    ->toThrow(RuntimeException::class, 'its window must wrap it');
});


it('fits the held technique beside a right affordance while keeping party panels fixed', function (): void {
  $compose = static fn(string $label) => GraphicalBattleHud::compose(getHudTestLayout(), new BattleHudSnapshot(
    commands: new BattleHudListSnapshot('Command', '', [new BattleHudRow(0, $label, true, hasAlternative: true)],
      0, 0, 4, 1, 1, 1, preferredColumns: 26),
    context: hudTestList('Attack', []), names: hudTestList('Name', ['Synthetic actor']),
    status: new BattleHudStatusSnapshot('', '', [new BattleHudStatusRow(0, 9, 100, 0, 30)])), 'command', 0);
  $ordinary = $compose('Attack'); $special = $compose('Long technique name');
  foreach ([$ordinary, $special] as $frame) {
    $layers = array_column($frame->textLayers, null, 'id');
    expect($layers['hud-command-alternative-0']->runs[0]->text)->toBe(MenuDirection::RIGHT->getGlyph(chevron: true))
      ->and($layers['hud-submenu-title']->x)->toBe(276.0)
      ->and($layers['hud-names-title']->x)->toBe(776.0);
    foreach ($layers['hud-command-rows']->runs as $run) {
      expect($run->text)->toBeIn(['Attack', 'Long technique name']);
    }
  }
  $a = array_column($ordinary->textLayers, null, 'id'); $b = array_column($special->textLayers, null, 'id');
  expect($a['hud-names-rows'])->toEqual($b['hud-names-rows'])->and($a['hud-hp-rows'])->toEqual($b['hud-hp-rows']);
});

it('signals a held alternative with the theme navigation chevron, row sized, static and apart from the cursor', function (): void {
  $root = \getTestTemporaryDirectory() . '/ichiloto-hud-chevron-' . bin2hex(random_bytes(4));
  mkdir($root);
  $hud = new BattleHudSnapshot(commands: new BattleHudListSnapshot('Command', '', [
    new BattleHudRow(0, 'Attack', true, hasAlternative: true), new BattleHudRow(1, 'Defend', false),
  ], 0, 0, 4, 2, 1, 1, preferredColumns: 26));
  $find = static fn(array $items, string $prefix): array => array_values(array_filter($items,
    static fn($item): bool => str_starts_with($item->id, $prefix)));
  try {
    file_put_contents($root . '/next.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 32, 32));
    $arena = getHudTestLayout(new MenuIconRegistry($root, ['navigation.next' => 'next.png']));
    $pitch = $arena->uiGrid;
    $rowY = $arena->getHudTop() + $pitch->cellHeight;
    $frame = GraphicalBattleHud::compose($arena, $hud, 'command', 0, $root);
    $chevrons = $find($frame->images, 'hud-command-alternative-');
    $highlight = array_column($frame->textLayers, null, 'id')['hud-command-highlight'];
    expect($chevrons)->toHaveCount(1)
      ->and($chevrons[0]->id)->toStartWith('hud-command-alternative-0')
      ->and($chevrons[0]->asset)->toBe('next.png')
      ->and($chevrons[0]->destination->width)->toEqual($pitch->cellHeight)
      ->and($chevrons[0]->destination->height)->toEqual($pitch->cellHeight)
      ->and($chevrons[0]->destination->y + $chevrons[0]->destination->height / 2)->toEqual($rowY + $pitch->cellHeight / 2)
      ->and($chevrons[0]->layer)->toBeGreaterThan($highlight->layer)
      ->and($find($frame->textLayers, 'hud-command-alternative-'))->toBe([])
      ->and(GraphicalBattleHud::preflight($arena, $root))->toBe(['next.png' => 32 * 32 * 4]);
    // Only the list cursor oscillates; the chevron holds still and never borrows the selector's artwork.
    $later = GraphicalBattleHud::compose($arena, $hud, 'command', 0.6, $root);
    expect($find($later->images, 'hud-command-alternative-'))->toEqual($chevrons)
      ->and(array_filter([...$frame->images, ...$later->images], static fn($image): bool =>
        str_starts_with($image->id, 'hud-command-alternative-') && $image->asset === 'selector.png'))->toBe([]);

    // Without the artwork, the shared chevron glyph fills the same square in the focus colour.
    unlink($root . '/next.png');
    foreach ([0, 0.6] as $now) {
      $fallback = GraphicalBattleHud::compose($arena, $hud, 'command', $now, $root);
      $glyphs = $find($fallback->textLayers, 'hud-command-alternative-');
      expect($find($fallback->images, 'hud-command-alternative-'))->toBe([])
        ->and($glyphs)->toHaveCount(1)
        ->and($glyphs[0]->id)->toBe('hud-command-alternative-0')
        ->and($glyphs[0]->runs[0]->text)->toBe(MenuDirection::RIGHT->getGlyph(chevron: true))
        ->and($glyphs[0]->runs[0]->foreground)->toEqual($arena->skin->colors['focus'])
        ->and([$glyphs[0]->grid->cellWidth, $glyphs[0]->grid->cellHeight])->toBe([$pitch->cellHeight, $pitch->cellHeight])
        ->and($glyphs[0]->x)->toEqual($chevrons[0]->destination->x)
        ->and($glyphs[0]->y)->toEqual($rowY);
    }
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('draws item-specific theme artwork and the authored symbol in one aligned battle item list', function () {
  $root = \Ichiloto\Engine\Tests\Support\TemporaryFixtures::createDirectory('battle-item-icons');
  \Tests\Support\Rendering\writeTestPng($root . '/Vial.png', 18, 24);
  $vial = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Remedy', '', '🧪', 5, id: 'item.remedy');
  $token = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Token', '', '◇', 5, id: 'item.token');
  $icons = new MenuIconRegistry($root, ['inventory.item.remedy' => 'Vial.png']);
  $hud = new BattleHudSnapshot(context: new BattleHudListSnapshot('Items', '', [
    new BattleHudRow(0, 'Remedy x1', true,
      inventoryIcon: \Ichiloto\Engine\Entities\Inventory\InventoryIcon::fromItem($vial)),
    new BattleHudRow(1, 'Token x1', false,
      inventoryIcon: \Ichiloto\Engine\Entities\Inventory\InventoryIcon::fromItem($token)),
  ], 0, 0, 4, 2, 1, 1));
  $frame = GraphicalBattleHud::compose(getHudTestLayout($icons), $hud, 'submenu', 0, $root);
  expect(array_values(array_filter($frame->images, static fn(CanvasImage $image): bool => $image->asset === 'Vial.png')))
    ->toHaveCount(1)
    ->and(array_column($frame->textLayers, null, 'id')['hud-submenu-icon-1']->runs[0]->text)->toBe('◇')
    ->and(array_column($frame->textLayers, null, 'id')['hud-submenu-rows']->x)->toBe(204.0);
});

it('never cuts an inventory symbol in the middle of a grapheme in the battle grid', function () {
  $item = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Token', '', "1\u{FE0F}\u{20E3}", 5, id: 'item.token');
  $row = new BattleHudRow(0, 'Token x1', true,
    inventoryIcon: \Ichiloto\Engine\Entities\Inventory\InventoryIcon::fromItem($item));
  $hud = new BattleHudSnapshot(context: new BattleHudListSnapshot('Items', '', [$row], 0, 0, 4, 1, 1, 1));
  $frame = GraphicalBattleHud::compose(getHudTestLayout(), $hud, 'submenu', 0);
  expect(array_column($frame->textLayers, null, 'id')['hud-submenu-icon-0']->runs[0]->text)->toBe('◇');
});
