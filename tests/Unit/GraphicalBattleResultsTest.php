<?php

declare(strict_types=1);

use Ichiloto\Engine\Battle\Presentation\BattleProgression;
use Ichiloto\Engine\Battle\Presentation\BattleResultsContent;
use Ichiloto\Engine\Battle\Presentation\BattleResultsPlayback;
use Ichiloto\Engine\Battle\Presentation\BattleResultsSkin;
use Ichiloto\Engine\Battle\Presentation\BattleRewards;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattleHudListSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleHudRow;
use Ichiloto\Engine\Battle\Presentation\BattleHudSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleHudStatusSnapshot;
use Ichiloto\Engine\Battle\Presentation\BattleHudStatusRow;
use Ichiloto\Engine\Battle\Presentation\BattleUiSkin;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattleHud;
use Ichiloto\Engine\Battle\Presentation\GraphicalBattleResults;
use Ichiloto\Engine\Progression\ProgressionSnapshot;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasComposite;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasCompositeOperation;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImage;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasImagePreflight;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasNineSlice;
use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasRectangle;
use Ichiloto\Engine\Rendering\Presentation\Canvas\PresentationCanvas;
use Ichiloto\Engine\Rendering\Presentation\PresentationColor;
use Ichiloto\Engine\Rendering\Presentation\SpriteSourceRect;

function resultsSkinFixture(array $portraits = [], array $icons = []): BattleResultsSkin
{
  $textures = [];
  foreach (['panel', 'quiet', 'track', 'selector', 'portrait', 'exp', 'divider', 'button'] as $role) {
    $textures[$role] = new CanvasNineSlice($role . '.png', new SpriteSourceRect(0, 0, 8, 8));
  }
  $colors = [];
  foreach (['text', 'muted', 'accent', 'positive', 'negative', 'ink'] as $role) {
    $colors[$role] = PresentationColor::rgb(230, 230, 230);
  }
  return new BattleResultsSkin($textures, $colors, $portraits, $icons);
}

function resultsGraphicalFacts(int $members = 4, int $drops = 0, bool $long = false): BattleRewards
{
  $progression = $items = [];
  foreach (range(1, $members) as $index) {
    $thresholds = [1 => 0, 2 => 100, 3 => 300];
    $name = $long ? str_repeat('Character Name ', 12) . $index : 'Hero ' . $index;
    $before = new ProgressionSnapshot('actor-' . $index, $name, 1, 0, 3, $thresholds, ['maxHp' => 100]);
    $after = new ProgressionSnapshot('actor-' . $index, $name, 2, 150, 3, $thresholds, ['maxHp' => 110]);
    $progression[] = new BattleProgression(150, $before, $after,
      [['name' => 'Cure', 'kind' => 'Magic', 'cost' => 7, 'description' => str_repeat('Healing light. ', $long ? 100 : 1)]]);
  }
  for ($i = 0; $i < $drops; $i++) {
    $items[] = ['id' => 'item-' . $i, 'name' => ($long ? str_repeat('Long item ', 20) : 'Item ') . $i,
      'description' => '', 'quantity' => $i + 1, 'received' => $i];
  }
  return new BattleRewards(150, 123, $progression, $items,
    ['Battle time' => '00:43', 'Enemies defeated' => '2'], [['title' => 'Actual seal', 'description' => 'Actual supplied reward']]);
}

function resultsBattlefield(): PresentationCanvas
{
  return new PresentationCanvas(1350, 720, [new CanvasImage('real-final-frame', 'arena.png',
    new CanvasRectangle(0, 0, 1350, 720))]);
}

function resultsFrameText(PresentationCanvas $frame): string
{
  return implode("\n", array_merge(...array_map(fn($layer) => array_column($layer->runs, 'text'), $frame->textLayers)));
}

it('retains battlefield composites and each owners overlay protection through results', function () {
  $effect = new CanvasComposite('battle-effect', 16, 16, new CanvasRectangle(900, 200, 16, 16),
    [new CanvasCompositeOperation(['type' => 'fill', 'destination' => ['x' => 0, 'y' => 0, 'width' => 16, 'height' => 16],
      'brush' => ['type' => 'solid', 'color' => PresentationColor::rgb(0, 128, 255)->toArray()], 'opacity' => 0.5])]);
  $base = new PresentationCanvas(1350, 720, composites: [$effect],
    protectedAreas: [new CanvasRectangle(900, 200, 100, 160)]);
  $playback = new BattleResultsPlayback(new BattleRewards(0, 0, []), true);
  $frame = GraphicalBattleResults::frame($base, resultsSkinFixture(), $playback);
  expect($frame->composites)->toBe([$effect])->and($frame->protectedAreas)->not->toBeNull()
    ->and($frame->getOverlayProtection())->toContain($base->getOverlayProtection()[0]);
  foreach ($frame->images as $image) {
    expect(\Ichiloto\Engine\Messaging\Notifications\Presentation\NotificationPlacement::isClear(
      $image->destination, $frame->getOverlayProtection()))->toBeFalse();
  }
});

it('keeps results portraits on the actor id while displaying a renamed actor', function () {
  $data = (require dirname(__DIR__) . '/Fixtures/Actors/FoundationHero.php')['data'];
  $original = \Ichiloto\Engine\Entities\Actors\ActorDefinition::fromArray($data)->createCharacter();
  $data['name'] = 'Hero Renamed';
  $renamed = \Ichiloto\Engine\Entities\Actors\ActorDefinition::fromArray($data)->createCharacter($original->toArray());
  $snapshot = ProgressionSnapshot::capture($renamed);
  $portrait = new CanvasNineSlice('hero-portrait.png', new SpriteSourceRect(0, 0, 96, 96));
  $skin = resultsSkinFixture(['actor.hero' => ['menu' => $portrait, 'bust' => $portrait]]);
  $playback = new BattleResultsPlayback(new BattleRewards(0, 0, [new BattleProgression(0, $snapshot, $snapshot)]), true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $playback);
  expect($snapshot->actorId)->toBe('actor.hero')->and(resultsFrameText($frame))->toContain('Hero Renamed')
    ->and(array_column($frame->images, 'asset'))->toContain('hero-portrait.png');
});

it('centers each confirmation label on its button without a list cursor', function () {
  $p = new BattleResultsPlayback(new BattleRewards(0, 0, []));
  $p->update(0.5);
  foreach (['Complete', 'Continue'] as $label) {
    $p->update(0.33);
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
    $text = array_column($frame->textLayers, null, 'id')['results-confirm-text'];
    expect($text->runs[0]->text)->toBe($label)
      ->and($text->bounds->x + $text->bounds->width / 2)->toBe(675.0)
      ->and($text->bounds->y + $text->bounds->height / 2)->toBe(684.0)
      ->and(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'results-selector-')))->toBe([]);
    $p->confirm();
  }
});

it('uses the active menu theme to size, center and color the Results button', function () {
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog('', [
    'schema' => 'ichiloto.menu/1',
    'metrics' => ['cellWidth' => 18, 'cellHeight' => 30, 'rowHeight' => 40,
      'buttonMinWidth' => 230, 'buttonMinHeight' => 48, 'buttonCellWidth' => 14, 'buttonCellHeight' => 28],
    'colors' => ['selected' => [15, 60, 100]],
  ]);
  $playback = new BattleResultsPlayback(new BattleRewards(0, 0, []), true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback, $theme);
  $layers = array_column($frame->textLayers, null, 'id');
  $button = $layers['results-confirm-selected'];
  $label = $layers['results-confirm-text'];
  expect($button->clipRect)->toEqual(new CanvasRectangle(560, 660, 230, 48))
    ->and($button->runs[0]->background)->toEqual(PresentationColor::rgb(15, 60, 100))
    ->and($label->grid->cellHeight)->toBe(28)
    ->and($label->grid->cellWidth)->toBe(14)
    ->and(\Ichiloto\Engine\UI\Presentation\MenuLayout::getButtonWidth($theme, str_repeat('A', 20), 1000))->toBe(340.0)
    ->and($label->bounds->x + $label->bounds->width / 2)->toBe(675.0)
    ->and($label->bounds->y + $label->bounds->height / 2)->toBe(684.0);
});

it('fades the complete button assembly with an empty beat and a centered incoming label', function () {
  $p = new BattleResultsPlayback(new BattleRewards(0, 0, []));
  $p->update(0.5);
  $p->confirm();
  foreach ([[0.06, 'Complete', 0.5], [0.09, null, 0.0], [0.10, 'Continue', 0.5], [0.08, 'Continue', 1.0]] as [$delta, $label, $alpha]) {
    $p->update($delta);
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
    $parts = array_filter($frame->textLayers, fn($part) => str_starts_with($part->id, 'results-confirm-'));
    expect(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'results-selector-')))->toBe([]);
    $text = array_column($frame->textLayers, null, 'id')['results-confirm-text'] ?? null;
    if ($label === null) {
      expect($parts)->toBe([])->and($text)->toBeNull();
    } else {
      expect($parts)->not->toBeEmpty();
      foreach ($parts as $part) { expect($part->opacity)->toEqualWithDelta($alpha, 0.000001); }
      expect($text->runs[0]->text)->toBe($label)
        ->and($text->opacity)->toEqualWithDelta($alpha, 0.000001)
        ->and($text->bounds->x + $text->bounds->width / 2)->toBe(675.0);
    }
    expect(resultsFrameText($frame))->toContain('VICTORY', 'REWARDS');
  }
});

it('keeps completed confirmation artwork steady without a cursor in either motion mode', function (bool $reducedMotion) {
  $p = new BattleResultsPlayback(new BattleRewards(0, 0, []), $reducedMotion);
  $p->update(10);
  $field = resultsBattlefield();
  $skin = resultsSkinFixture();
  $first = GraphicalBattleResults::frame($field, $skin, $p);
  $p->update(0.75);
  $next = GraphicalBattleResults::frame($field, $skin, $p);
  $selector = fn($frame) => array_values(array_filter($frame->images,
    fn($image) => str_starts_with($image->id, 'results-selector-')));
  $button = fn($frame) => array_values(array_filter($frame->textLayers,
    fn($part) => str_starts_with($part->id, 'results-confirm-')));
  expect($selector($first))->toBe([])->and($selector($next))->toBe([])
    ->and($button($first))->not->toBeEmpty()->toEqual($button($next))
    ->and($first->toArray())->toBe($next->toArray())
    ->and($p->confirmation())->toBe(['label' => 'Continue', 'opacity' => 1.0, 'enabled' => true]);
})->with([false, true]);

it('keeps the completed action label unchanged throughout the locked exit fade', function (string $kind) {
  $award = resultsGraphicalFacts(1)->progression[0];
  $facts = match ($kind) {
    'primary' => new BattleRewards(0, 0, []),
    'level' => new BattleRewards(150, 0, [new BattleProgression(150, $award->before, $award->after)]),
    'ability' => new BattleRewards(150, 0, [$award]),
    'special' => new BattleRewards(0, 0, [], specialRewards: [['title' => 'Seal', 'description' => 'A keepsake.']]),
  };
  $p = new BattleResultsPlayback($facts);
  while ($p->currentStage()['kind'] !== $kind) {
    $p->update(10);
    $p->confirm();
  }
  $p->update(10);
  $field = resultsBattlefield();
  $skin = resultsSkinFixture();
  $before = array_column(GraphicalBattleResults::frame($field, $skin, $p)->textLayers, null, 'id')['results-confirm-text'];
  expect($p->confirm())->toBeFalse()->and($p->isExiting())->toBeTrue();
  foreach ([0, 0.14, 0.14, 0.13] as $delta) {
    $p->update($delta);
    $frame = GraphicalBattleResults::frame($field, $skin, $p);
    $label = array_column($frame->textLayers, null, 'id')['results-confirm-text'];
    expect($label->runs[0]->text)->toBe('Continue')
      ->and($label->bounds)->toEqual($before->bounds)
      ->and($label->opacity)->toBe($p->opacity())
      ->and($p->confirm())->toBeFalse()
      ->and($p->currentStage()['kind'])->toBe($kind)
      ->and($p->rewards)->toBe($facts)
      ->and(array_filter($frame->images, fn($image) => str_starts_with($image->id, 'results-selector-')))->toBe([]);
  }
  $p->update(0.02);
  expect($p->isFinished())->toBeTrue()
    ->and(GraphicalBattleResults::frame($field, $skin, $p))->toBe($field);
})->with(['primary', 'level', 'ability', 'special']);

it('removes the outside-panel paging hint and fits all nine level-up stats on one ordinary page', function () {
  $stats = array_fill_keys(['maxHp', 'maxMp', 'attack', 'defence', 'magicAttack', 'magicDefence', 'speed', 'grace', 'evasion'], 5);
  $before = new ProgressionSnapshot('hero', 'Hero', 1, 0, 3, [1 => 0, 2 => 100, 3 => 300], $stats);
  $after = new ProgressionSnapshot('hero', 'Hero', 2, 150, 3, [1 => 0, 2 => 100, 3 => 300], $stats);
  $playback = new BattleResultsPlayback(new BattleRewards(150, 0, [new BattleProgression(150, $before, $after)]), true);
  $playback->confirm();
  $skin = resultsSkinFixture();
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $playback);
  expect($playback->pageCount())->toBe(1)->and(resultsFrameText($frame))->toContain('Evasion', "1  \u{2192}  2", "5 \u{2192} 5")
    ->not->toContain('->');
  $counter = array_column($frame->textLayers, null, 'id')['results-event-counter'];
  expect($counter->runs[0]->background)->toBeNull();

  $overflow = new BattleResultsPlayback(resultsGraphicalFacts(drops: 12), true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $overflow);
  $layers = array_column($frame->textLayers, null, 'id');
  $pages = $layers['results-items-pages'];
  expect($layers)->not->toHaveKey('results-pages')
    ->and($pages->runs[0]->background)->toBeNull()
    ->and($pages->y + $pages->grid->cellHeight)->toBeLessThan(470)
    ->and(resultsFrameText($frame))->not->toContain('Navigate to view', 'more lines', 'End of item list');
});

it('incorporates the event count into each results panel with the heading text treatment', function (string $kind) {
  $playback = new BattleResultsPlayback(resultsGraphicalFacts(1), true);
  while ($playback->currentStage()['kind'] !== $kind) {
    $playback->update(1);
    $playback->confirm();
  }
  $skin = resultsSkinFixture();
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $playback);
  $layers = array_column($frame->textLayers, null, 'id');
  $counter = $layers['results-event-counter'];
  $panel = array_column($frame->images, null, 'id')['results-event-1-1']->destination;
  $heading = $layers['results-event-line-0'];
  $count = $playback->eventCounter();

  expect($counter->runs[0]->text)->toBe($count['current'] . '/' . $count['total'])
    ->and($counter->runs[0]->background)->toBeNull()
    ->and($counter->runs[0]->foreground)->toBe($skin->colors['accent'])
    ->and($counter->grid->cellWidth)->toBe($heading->grid->cellWidth)
    ->and($counter->grid->cellHeight)->toBe($heading->grid->cellHeight)
    ->and($counter->bounds->x)->toBeGreaterThan($panel->x)
    ->and($counter->bounds->y)->toBeGreaterThan($panel->y)
    ->and($counter->bounds->x + $counter->bounds->width)->toBeLessThan($panel->x + $panel->width)
    ->and($counter->bounds->y + $counter->bounds->height)->toBeLessThanOrEqual($heading->bounds->y)
    ->and($counter->runs[0]->column + mb_strlen($counter->runs[0]->text))->toBe($counter->grid->columns);
})->with(['level', 'ability', 'special']);

it('preserves the real battlefield and approved primary geometry with independent values and neutral portraits', function () {
  $field = resultsBattlefield();
  $p = new BattleResultsPlayback(resultsGraphicalFacts(drops: 2), true);
  $frame = GraphicalBattleResults::frame($field, resultsSkinFixture(), $p);
  $images = array_column($frame->images, null, 'id');
  expect($frame->images[0])->toBe($field->images[0])
    ->and($images['results-party-1-1']->destination)->toEqual(new CanvasRectangle(52, 146, 754, 502))
    ->and($images['results-rewards-1-1']->destination)->toEqual(new CanvasRectangle(828, 146, 470, 324))
    ->and($images['results-summary-1-1']->destination)->toEqual(new CanvasRectangle(828, 484, 470, 164))
    ->and(resultsFrameText($frame))->toContain('EXP', '150', '123', 'H1', 'Retained: 0 of 1')
    ->and(count($frame->textLayers))->toBeLessThanOrEqual(64);
  foreach (['experience', 'gold'] as $key) {
    $value = array_column($frame->textLayers, null, 'id')['results-' . $key . '-value'];
    expect($value->runs[0]->column + mb_strlen($value->runs[0]->text))->toBe($value->grid->columns);
  }
});

it('omits zero EXP fills then clips full-sized strips without compressing their source art', function () {
  $p = new BattleResultsPlayback(resultsGraphicalFacts(1));
  $p->update(0.8);
  $zero = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
  expect(array_filter($zero->images, fn($image) => str_contains($image->id, '-fill')))->toBe([]);
  $p->update(2);
  $full = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
  $fill = array_values(array_filter($full->images, fn($image) => str_contains($image->id, '-fill')))[0];
  expect($fill->destination->width)->toBe(578.0)->and($fill->clipRect->width)->toBe(144.5)
    ->and($fill->sourceRect)->toEqual(new SpriteSourceRect(0, 0, 8, 8));
});

it('pages reserves, long names, item overflow and all event details within canvas limits', function () {
  $facts = resultsGraphicalFacts(8, 7, true);
  $p = new BattleResultsPlayback($facts, true);
  $all = '';
  foreach (range(0, BattleResultsContent::pageCount($p) - 1) as $_) {
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
    $all .= resultsFrameText($frame);
    expect(count($frame->textLayers))->toBeLessThanOrEqual(64);
    foreach ($frame->textLayers as $layer) {
      $layer->paintBounds->assertWithin(1350, 720);
      foreach ($layer->runs as $run) { $run->assertFits($layer->grid->columns, $layer->grid->rows); }
    }
    $p->navigate(1);
  }
  expect($all)->toContain('NAME CONTINUED', 'Retained: 6 of 7')->and($p->rewards)->toBe($facts);
  $p->confirm();
  $level = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
  expect(resultsFrameText($level))->toContain('LEVEL UP', '110');
  $p->update(0.1);
  $p->confirm();
  $descriptions = '';
  foreach (range(0, BattleResultsContent::pageCount($p) - 1) as $_) {
    $descriptions .= resultsFrameText(GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p));
    $p->navigate(1);
  }
  expect($descriptions)->toContain('Cost: 7 MP')->and(substr_count($descriptions, 'Healing light.'))->toBeGreaterThanOrEqual(100);
});

it('composes explicit special rewards without inventing rarity and clears overlay on finished exit', function () {
  $p = new BattleResultsPlayback(new BattleRewards(0, 0, [], specialRewards: [
    ['title' => 'Bronze seal', 'description' => 'A keepsake.'],
  ]), true);
  $p->confirm();
  $field = resultsBattlefield();
  $frame = GraphicalBattleResults::frame($field, resultsSkinFixture(), $p);
  expect(resultsFrameText($frame))->toContain('SPECIAL REWARD', 'Bronze seal', 'A keepsake.')
    ->not->toContain('RARE', 'LEGENDARY');
  $p->update(0.1);
  $p->confirm();
  expect(GraphicalBattleResults::frame($field, resultsSkinFixture(), $p))->toBe($field);
});

it('contains separate menu and bust artwork without enlarging a menu portrait into an event bust', function () {
  $menu = new CanvasNineSlice('menu.png', new SpriteSourceRect(0, 0, 100, 100));
  $skin = resultsSkinFixture(['actor-1' => ['menu' => $menu]]);
  $p = new BattleResultsPlayback(resultsGraphicalFacts(1), true);
  $primary = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $p);
  expect(array_filter($primary->images, fn($image) => $image->asset === 'menu.png'))->toHaveCount(1);
  $p->confirm();
  $event = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $p);
  expect(array_filter($event->images, fn($image) => $image->asset === 'menu.png'))->toBe([])
    ->and(resultsFrameText($event))->toContain('H1');
});

it('validates asset presence, source bounds, unique decoded costs and one-density roles', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-test-' . bin2hex(random_bytes(4));
  mkdir($root);
  $skin = resultsSkinFixture();
  try {
    foreach ($skin->textures as $texture) {
      file_put_contents($root . '/' . $texture->asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
    }
    $costs = GraphicalBattleResults::preflight($skin, $root);
    expect($costs)->toHaveCount(7)->and(array_sum($costs))->toBe(8 * 8 * 4 * 7);
    foreach ($skin->textures as $texture) {
      file_put_contents($root . '/' . $texture->asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 4096, 4096));
      touch($root . '/' . $texture->asset, time() + 1);
    }
    expect(fn() => GraphicalBattleResults::preflight($skin, $root))->toThrow(RuntimeException::class, '64 MiB');
    foreach ($skin->textures as $texture) {
      file_put_contents($root . '/' . $texture->asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
      touch($root . '/' . $texture->asset, time() + 2);
    }
    $portrait = new CanvasNineSlice('panel.png', new SpriteSourceRect(1, 0, 7, 8));
    $prepared = GraphicalBattleResults::prepare(resultsSkinFixture(['actor-1' => ['menu' => $portrait]]), $root);
    expect($prepared->portraits['actor-1']['menu']->source->toArray())
      ->toBe(['x' => 0, 'y' => 0, 'width' => 8, 'height' => 8]);
    unlink($root . '/exp.png');
    expect(GraphicalBattleResults::preflight($skin, $root))->not->toHaveKeys(['exp.png', 'button.png'])->toHaveCount(6);
    $textures = $skin->textures;
    $textures['exp'] = new CanvasNineSlice('exp.png', new SpriteSourceRect(0, 0, 8, 8), density: 2);
    expect(fn() => new BattleResultsSkin($textures, $skin->colors))->toThrow(InvalidArgumentException::class);
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('contains current portrait and icon images after same-path replacements without changing rewards', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-replacement-' . bin2hex(random_bytes(4));
  mkdir($root);
  $legacy = new CanvasNineSlice('actor.png', new SpriteSourceRect(0, 0, 100, 120));
  $skin = resultsSkinFixture(['actor-1' => ['menu' => $legacy, 'bust' => $legacy]], ['inventory' => $legacy]);
  $facts = resultsGraphicalFacts(1);
  $before = serialize($facts);
  try {
    foreach ($skin->textures as $texture) {
      file_put_contents($root . '/' . $texture->asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
    }
    foreach ([[40, 80], [200, 60], [100, 120]] as $revision => [$width, $height]) {
      file_put_contents($root . '/actor.png', "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', $width, $height));
      touch($root . '/actor.png', time() + $revision);
      $prepared = GraphicalBattleResults::prepare($skin, $root);
      expect($prepared->icons['inventory']->source->toArray())
        ->toBe(['x' => 0, 'y' => 0, 'width' => $width, 'height' => $height]);
      $playback = new BattleResultsPlayback($facts, true);
      foreach (['menu', 'bust'] as $family) {
        $frame = GraphicalBattleResults::frame(new PresentationCanvas(1350, 720), $prepared, $playback);
        CanvasImagePreflight::inspect($frame->images, $root);
        $image = array_values(array_filter($frame->images, fn($image) => $image->asset === 'actor.png'))[0];
        expect($image->sourceRect)->toEqual($prepared->portraits['actor-1'][$family]->source)
          ->and($image->destination->width / $image->destination->height)->toEqualWithDelta($width / $height, 0.000001);
        $playback->confirm();
      }
      expect(serialize($facts))->toBe($before)->and($skin->portraits['actor-1']['menu'])->toBe($legacy);
    }
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('renders signed 64-bit totals without truncation or overlap', function () {
  $p = new BattleResultsPlayback(new BattleRewards(PHP_INT_MAX, PHP_INT_MAX, [], [
    ['id' => 'x', 'name' => 'Elixir', 'quantity' => PHP_INT_MAX, 'description' => ''],
  ]), true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $p);
  expect(resultsFrameText($frame))->toContain((string)PHP_INT_MAX, 'x' . PHP_INT_MAX);
});

it('validates every portrait but budgets Primary pages and individual busts separately over the battlefield', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-stages-' . bin2hex(random_bytes(4));
  mkdir($root);
  $png = static function (string $name, int $width, int $height) use ($root): void {
    static $revision = 0;
    file_put_contents($root . '/' . $name, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', $width, $height));
    touch($root . '/' . $name, time() + ++$revision);
  };
  try {
    foreach (resultsSkinFixture()->textures as $texture) { $png($texture->asset, 8, 8); }
    $png('arena.png', 3072, 3072);
    $portraits = [];
    foreach (range(1, 6) as $i) {
      $png('menu-' . $i . '.png', 512, 512);
      $png('bust-' . $i . '.png', 2048, 2048);
      $portraits['actor-' . $i] = [
        'menu' => new CanvasNineSlice('menu-' . $i . '.png', new SpriteSourceRect(0, 0, 512, 512)),
        'bust' => new CanvasNineSlice('bust-' . $i . '.png', new SpriteSourceRect(0, 0, 2048, 2048)),
      ];
    }
    $skin = resultsSkinFixture($portraits);
    $costs = GraphicalBattleResults::preflight($skin, $root, resultsBattlefield()->images);
    expect(array_sum($costs))->toBeGreaterThan(67108864);

    // Unavailable optional portraits do not invalidate healthy catalog entries.
    unlink($root . '/bust-6.png');
    $available = GraphicalBattleResults::preflight($skin, $root, [], ['actor-1']);
    expect($available)->not->toHaveKey('bust-6.png')->toHaveKey('menu-6.png')->toHaveKey('bust-1.png')->toHaveCount(18);
    $png('bust-6.png', 2048, 2048);

    // These actors can share a Primary page when continued names shift the page boundary.
    foreach ([4, 5] as $i) {
      $png('menu-' . $i . '.png', 3072, 3072);
      $portraits['actor-' . $i]['menu'] = new CanvasNineSlice('menu-' . $i . '.png', new SpriteSourceRect(0, 0, 3072, 3072));
    }
    $skin = resultsSkinFixture($portraits);
    expect(fn() => GraphicalBattleResults::preflight($skin, $root))->toThrow(RuntimeException::class, '64 MiB');
    expect(GraphicalBattleResults::preflight($skin, $root, [], ['actor-1']))->toHaveCount(19);
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('keeps multiline party names separate from gains at ordinary and 64-bit widths', function () {
  foreach ([150, PHP_INT_MAX] as $gain) {
    $award = resultsGraphicalFacts(1, long: true)->progression[0];
    $facts = new BattleRewards($gain, 0, [new BattleProgression($gain, $award->before, $award->after)]);
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), new BattleResultsPlayback($facts, true));
    $layers = array_column($frame->textLayers, null, 'id');
    $name = $layers['results-party-name-0-1']->bounds;
    $number = $layers['results-party-gain-0']->bounds;
    expect($name->x + $name->width)->toBeLessThanOrEqual($number->x)
      ->and(resultsFrameText($frame))->toContain('+' . $gain);
  }
});

it('uses admitted semantic item and skill icons rather than falling back for known categories', function () {
  $icon = fn(string $name) => new CanvasNineSlice($name . '.png', new SpriteSourceRect(0, 0, 8, 8));
  $skin = resultsSkinFixture(icons: ['item' => $icon('item'), 'skill' => $icon('skill'), 'unknown' => $icon('unknown')]);
  $p = new BattleResultsPlayback(resultsGraphicalFacts(1), true);
  $assets = [];
  while (!$p->isFinished()) {
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), $skin, $p);
    array_push($assets, ...array_column($frame->images, 'asset'));
    $p->update(0.1);
    $p->confirm();
  }
  expect($assets)->toContain('skill.png', 'item.png')->not->toContain('unknown.png');
});

it('keeps healthy Results artwork above fallback panels with complete rewards and controls', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-fallback-' . bin2hex(random_bytes(4));
  mkdir($root);
  try {
    foreach (['exp.png', 'portrait.png', 'button.png'] as $asset) {
      file_put_contents($root . '/' . $asset, "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', 8, 8));
    }
    $skin = GraphicalBattleResults::prepare(resultsSkinFixture(), $root);
    $playback = new BattleResultsPlayback(resultsGraphicalFacts(), true);
    $frame = GraphicalBattleResults::frame(new PresentationCanvas(1350, 720), $skin, $playback);
    expect(array_column($frame->images, 'asset'))->toContain('exp.png', 'portrait.png')->not->toContain('button.png')
      ->and(resultsFrameText($frame))->toContain('VICTORY', 'Hero 1', 'Hero 4', '123', 'Continue');
    $layers = array_column($frame->textLayers, null, 'id');
    $images = array_column($frame->images, null, 'id');
    expect($layers['results-party-fallback']->layer)->toBeLessThan($images['results-party-0-portrait-frame-1-1']->layer)
      ->and($layers['results-party-fallback']->layer)->toBeLessThan($images['results-party-0-fill-1-1']->layer);
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    $frame = GraphicalBattleResults::frame(new PresentationCanvas(1350, 720), $skin, $playback);
    expect($frame->images)->toBe([])->and(resultsFrameText($frame))->toContain('Continue', 'Hero 4');
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('fits all-missing Results textures over a full four-member HUD without dropping either surface', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-combined-fallback-' . bin2hex(random_bytes(4));
  mkdir($root);
  try {
    $list = new BattleHudListSnapshot('Title', 'Help', array_map(
      fn($i) => new BattleHudRow($i, 'Member ' . $i, $i === 0), range(0, 3)), 0, 0, 4, 4, 1, 1);
    $hud = new BattleHudSnapshot($list, $list, $list,
      new BattleHudStatusSnapshot('', '', array_map(
        fn($i) => new BattleHudStatusRow($i, 31 + $i * 27, 200, 7 + $i * 3, 30, $i / 3), range(0, 3))),
      message: 'Battle won');
    $textures = [];
    foreach (['panel', 'quiet', 'track', 'hp', 'mp', 'atb', 'selector', 'target', 'queued'] as $role) {
      $textures[$role] = new CanvasNineSlice($role . '.png', new SpriteSourceRect(0, 0, 8, 8));
    }
    $palette = array_fill_keys(['text', 'muted', 'selected', 'focus', 'disabled', 'damage', 'healing', 'mp', 'ink'], PresentationColor::rgb(200, 200, 200));
    $arena = new BattleCanvasLayout(1350, 720, skin: new BattleUiSkin($textures, $palette), feedbackArea: new CanvasRectangle(0, 80, 1350, 452));
    $field = GraphicalBattleHud::compose($arena, $hud, 'submenu', 0, $root);
    $skin = GraphicalBattleResults::prepare(resultsSkinFixture(), $root);
    $frame = GraphicalBattleResults::frame($field, $skin, new BattleResultsPlayback(resultsGraphicalFacts(), true));
    expect($frame->images)->toBe([])->and(resultsFrameText($frame))->toContain('Continue', 'Hero 4', 'Member 0', 'Battle won', '16%', '100%');
  } finally { rmdir($root); }
});


it('preflights the actual reward cards instead of impossible sliding portrait windows', function () {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-pages-' . bin2hex(random_bytes(4));
  mkdir($root);
  $png = static fn(string $name, int $w, int $h) => file_put_contents($root . '/' . $name,
    "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', $w, $h));
  try {
    foreach (resultsSkinFixture()->textures as $texture) { $png($texture->asset, 8, 8); }
    $portraits = [];
    foreach (range(1, 6) as $i) {
      $side = in_array($i, [4, 5], true) ? 3000 : 64;
      $png('actor-' . $i . '.png', $side, $side);
      $portraits['actor-' . $i] = ['menu' => new CanvasNineSlice('actor-' . $i . '.png', new SpriteSourceRect(0, 0, $side, $side))];
    }
    $skin = resultsSkinFixture($portraits);
    expect(fn() => GraphicalBattleResults::preflight($skin, $root))->toThrow(RuntimeException::class, '64 MiB');
    expect(GraphicalBattleResults::prepare($skin, $root, [], resultsGraphicalFacts(6)))->toBeInstanceOf(BattleResultsSkin::class);
    // A continued name consumes another card, so the very same two large portraits can then share a page.
    $facts = resultsGraphicalFacts(6);
    $progression = $facts->progression;
    $award = $progression[0];
    $after = new ProgressionSnapshot($award->after->actorId, str_repeat('Long name ', 10),
      2, 150, 3, [1 => 0, 2 => 100, 3 => 300], ['maxHp' => 110]);
    $progression[0] = new BattleProgression(150, $award->before, $after);
    $continued = new BattleRewards(150, 123, $progression);
    expect(fn() => GraphicalBattleResults::prepare($skin, $root, [], $continued))->toThrow(RuntimeException::class, '64 MiB');
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
});

it('keeps five and six member graphical Results over large animation sheets on a capable session', function (int $members) {
  $root = \getTestTemporaryDirectory() . '/ichiloto-results-regions-' . bin2hex(random_bytes(4));
  mkdir($root);
  $png = static fn(string $name, int $w, int $h) => file_put_contents($root . '/' . $name,
    "\x89PNG\r\n\x1a\n\0\0\0\rIHDR" . pack('NN', $w, $h));
  try {
    foreach (resultsSkinFixture()->textures as $texture) { $png($texture->asset, 8, 8); }
    $portraits = [];
    foreach (range(1, $members) as $i) {
      $png('actor-' . $i . '.png', 1254, 1254);
      $portraits['actor-' . $i] = ['menu' => new CanvasNineSlice('actor-' . $i . '.png', new SpriteSourceRect(0, 0, 1254, 1254))];
    }
    $images = [];
    foreach (['idle.png', 'action.png'] as $name) {
      $png($name, 4096, 4096);
      $images[] = new CanvasImage($name, $name, new CanvasRectangle(0, 0, 200, 200),
        sourceRect: new SpriteSourceRect(0, 0, 800, 800));
    }
    $skin = resultsSkinFixture($portraits);
    $facts = resultsGraphicalFacts($members);
    expect(fn() => GraphicalBattleResults::prepare($skin, $root, $images, $facts))->toThrow(RuntimeException::class, '64 MiB');
    CanvasImagePreflight::runForSession(static fn(string $cap): bool => true, function () use ($skin, $images, $facts, $root): void {
      $prepared = GraphicalBattleResults::prepare($skin, $root, $images, $facts);
      $playback = new BattleResultsPlayback($facts, true);
      $playback->update(10);
      $canvas = new PresentationCanvas(1350, 720, $images);
      foreach ([0, 1] as $page) {
        if ($page > 0) { $playback->navigate(1); }
        $frame = GraphicalBattleResults::frame($canvas, $prepared, $playback);
        $budget = CanvasImagePreflight::inspect($frame->images, $root);
        expect(array_sum($budget['sources']))->toBeGreaterThan(CanvasImagePreflight::MAX_BYTES)
          ->and(array_sum($budget['regions']))->toBeLessThan(CanvasImagePreflight::MAX_BYTES)
          ->and(resultsFrameText($frame))->toContain('VICTORY', 'Hero ' . ($page ? 5 : 1));
      }
    });
  } finally {
    foreach (glob($root . '/*') ?: [] as $path) { unlink($path); }
    rmdir($root);
  }
})->with([5, 6]);


it('keeps independent page counts inside the panels whose rows continue', function () {
  $facts = resultsGraphicalFacts(6);
  $items = [];
  foreach (range(1, 9) as $i) { $items[] = ['id' => 'item-' . $i, 'name' => 'Item ' . $i, 'description' => '', 'quantity' => 1]; }
  $summary = [];
  foreach (range(1, 7) as $i) { $summary['Fact ' . $i] = (string)$i; }
  $rewards = new BattleRewards(150, 123, $facts->progression, $items, $summary);
  $playback = new BattleResultsPlayback($rewards, true);
  $panels = ['party' => [80, 198, 698, 450], 'items' => [856, 307, 414, 163], 'summary' => [856, 544, 414, 104]];
  foreach ([[1, 1, 1], [2, 2, 2], [2, 3, 3]] as $counts) {
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback);
    $layers = array_column($frame->textLayers, null, 'id');
    foreach (['party' => 2, 'items' => 3, 'summary' => 3] as $id => $total) {
      $layer = $layers['results-' . $id . '-pages'];
      [$x, $y, $w, $h] = $panels[$id];
      expect(implode('', array_column($layer->runs, 'text')))->toContain(array_shift($counts) . ' / ' . $total)
        ->and($layer->runs[0]->background)->toBeNull()
        ->and($layer->x)->toBeGreaterThanOrEqual($x)
        ->and($layer->x + $layer->bounds->width)->toBeLessThanOrEqual($x + $w)
        ->and($layer->y)->toBeGreaterThanOrEqual($y)
        ->and($layer->y + $layer->bounds->height)->toBeLessThanOrEqual($y + $h);
    }
    $playback->navigate(1);
  }
  expect($playback->scrollOffset)->toBe(2)
    ->and(BattleResultsContent::getVisiblePartyRows($playback)[0]['actor'])->toBe(4);
});

it('draws rebound controller controls through the shared glyph owner without repeating the button label', function () {
  $actionHints = \Ichiloto\Engine\IO\ActionHints::class;
  $provider = new ReflectionProperty($actionHints, 'provider');
  $previous = $provider->getValue();
  $actionHints::useProvider(new class implements \Ichiloto\Engine\IO\ActionHintProvider {
    public function controlForAction(string $action): ?\Ichiloto\Engine\IO\ControlHint {
      return new \Ichiloto\Engine\IO\ControlHint('gamepad', $action,
        match ($action) { 'action' => 'A', 'up' => 'DUp', 'down' => 'DDown', default => 'Other' });
    }
  });
  try {
    $playback = new BattleResultsPlayback(resultsGraphicalFacts(6), true);
    $hints = $playback->getActionHints();
    expect(array_column($hints, 'action'))->toBe(['action', 'up'])
      ->and($hints[1]->pairedAction)->toBe('down')
      ->and($hints[0]->control->family)->toBe('gamepad');
    $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback);
    $text = resultsFrameText($frame);
    expect($text)->toContain('DUp', 'DDown')->toContain('Pages', '1 / 2')->not->toContain('Enter', 'Navigate to view')
      ->and(substr_count($text, 'Continue'))->toBe(1);
    foreach ($frame->textLayers as $layer) {
      if (!str_starts_with($layer->id, 'results-party-pages')) { continue; }
      expect($layer->y)->toBeGreaterThanOrEqual(620)
        ->and($layer->paintBounds->y + $layer->paintBounds->height)->toBeLessThanOrEqual(638);
    }
  } finally { $provider->setValue(null, $previous); }
});


it('removes per-member qualifiers and presents empty loot quietly with the total-label typography', function () {
  $facts = resultsGraphicalFacts();
  $rewards = new BattleRewards(150, 123, $facts->progression, skillPointsPerMember: 15);
  $before = serialize($rewards);
  $playback = new BattleResultsPlayback($rewards, true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback);
  $layers = array_column($frame->textLayers, null, 'id');
  expect($layers['results-experience-label']->runs[0]->text)->toBe('EXP')
    ->and($layers['results-skill-points-label']->runs[0]->text)->toBe('SP')
    ->and($layers['results-gold-value']->runs[0]->text)->toBe('123 G')
    ->and($layers['results-items-title']->runs[0]->text)->toBe('No items')
    ->and($layers['results-items-title']->grid->cellHeight)->toBe($layers['results-experience-label']->grid->cellHeight)
    ->and($layers)->not->toHaveKey('results-items-empty')
    ->and(resultsFrameText($frame))->not->toContain('MEMBER', 'per member')
    ->and(implode("\n", \Ichiloto\Engine\Battle\Presentation\BattleResultsText::getLines($playback, 80)))
      ->toContain('EXP: 150', 'SP: 15', 'Gold: 123 G', 'No items')->not->toContain('per member', 'No item drops')
    ->and(serialize($rewards))->toBe($before);
});

it('omits graphical confirmation hints and keeps complete paging hints clear of panel frames', function () {
  $actionHints = \Ichiloto\Engine\IO\ActionHints::class;
  $provider = new ReflectionProperty($actionHints, 'provider');
  $previous = $provider->getValue();
  $actionHints::useProvider(new class implements \Ichiloto\Engine\IO\ActionHintProvider {
    public function controlForAction(string $action): ?\Ichiloto\Engine\IO\ControlHint {
      return new \Ichiloto\Engine\IO\ControlHint('keyboard', $action,
        match ($action) { 'action' => 'Space', 'up' => 'Up', 'down' => 'Down', default => 'Other' });
    }
  });
  try {
    foreach ([4, 6] as $members) {
      $facts = resultsGraphicalFacts($members);
      $items = array_map(fn($i) => ['id' => 'item-' . $i, 'name' => 'Item ' . $i, 'description' => '', 'quantity' => 1], range(1, 9));
      $playback = new BattleResultsPlayback(new BattleRewards(150, 123, $facts->progression, $items), true);
      $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback);
      expect(resultsFrameText($frame))->toContain('Continue')->not->toContain('Space');
      foreach (['party' => [80, 620, 698, 18], 'items' => [856, 438, 414, 18]] as $id => [$x, $y, $width, $height]) {
        $footer = array_values(array_filter($frame->textLayers, fn($layer) => str_starts_with($layer->id, 'results-' . $id . '-pages')));
        if ($id === 'party' && $members === 4) { expect($footer)->toBe([]); continue; }
        expect($footer)->not->toBe([]);
        $text = implode(' ', array_map(fn($layer) => implode('', array_column($layer->runs, 'text')), $footer));
        expect($text)->toContain('Up', 'Down', 'Pages', $id === 'items' ? '1 / 3' : '1 / 2')->not->toContain('Space');
        foreach ($footer as $layer) {
          expect($layer->paintBounds->x)->toBeGreaterThanOrEqual($x)
            ->and($layer->paintBounds->x + $layer->paintBounds->width)->toBeLessThanOrEqual($x + $width)
            ->and($layer->paintBounds->y)->toBeGreaterThanOrEqual($y)
            ->and($layer->paintBounds->y + $layer->paintBounds->height)->toBeLessThanOrEqual($y + $height);
        }
      }
    }
  } finally { $provider->setValue(null, $previous); }
});

it('uses the same inventory identity for reward art and terminal symbols', function () {
  $root = \Ichiloto\Engine\Tests\Support\TemporaryFixtures::createDirectory('reward-icons');
  \Tests\Support\Rendering\writeTestPng($root . '/Vial.png', 18, 24);
  $item = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Remedy', '', '🧪', 5, id: 'item.remedy');
  $rewards = new BattleRewards(0, 0, [], BattleRewards::snapshotItems([$item]));
  $playback = new BattleResultsPlayback($rewards, reducedMotion: true);
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog($root,
    ['schema' => 'ichiloto.menu/1', 'icons' => ['inventory.item.remedy' => 'Vial.png']]);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback, $theme);
  expect(array_values(array_filter($frame->images, static fn(CanvasImage $image): bool => $image->asset === 'Vial.png')))
    ->toHaveCount(1)
    ->and(array_column(BattleResultsContent::itemLines($rewards), 'name'))->toBe(['Remedy'])
    ->and(\Ichiloto\Engine\Battle\Presentation\BattleResultsText::getLines($playback, 80))->toContain('🧪 Remedy x1');
});

it('holds only the earned item pictures from the results theme across reward pages', function () {
  $root = \Ichiloto\Engine\Tests\Support\TemporaryFixtures::createDirectory('results-assets');
  foreach (['Drink', 'Sword', 'Shield'] as $name) {
    \Tests\Support\Rendering\writeTestPng($root . '/' . $name . '.png', 18, 24);
  }
  $bindings = ['weapon.sword' => 'Sword.png', 'slot.shield' => 'Shield.png'];
  $drops = [];
  foreach (range(1, 4) as $index) {
    $drops[] = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Drink ' . $index, '', 'o', 5, id: 'drink.' . $index);
    $bindings['inventory.drink.' . $index] = 'Drink.png';
  }
  $drops[] = new \Ichiloto\Engine\Entities\Inventory\Weapons\Weapon('Blade', '', '/', 5,
    equipmentType: \Ichiloto\Engine\Entities\Enumerations\WeaponType::SWORD, id: 'weapon.first');
  $theme = new \Ichiloto\Engine\UI\Presentation\MenuPresentationCatalog($root,
    ['schema' => 'ichiloto.menu/1', 'icons' => $bindings]);
  $loot = new BattleRewards(0, 0, [], BattleRewards::snapshotItems($drops));
  $skin = resultsSkinFixture();
  $paths = GraphicalBattleResults::getAssetPaths($skin, $loot, $theme);
  $playback = new BattleResultsPlayback($loot, reducedMotion: true);
  $pageAssets = static fn(): array => array_column(
    GraphicalBattleResults::frame(resultsBattlefield(), $skin, $playback, $theme)->images, 'asset');
  expect($playback->pageCount())->toBe(2)
    ->and($pageAssets())->toContain('Drink.png')->not->toContain('Sword.png');
  $playback->navigate(1);
  expect($pageAssets())->toContain('Sword.png')->not->toContain('Drink.png', 'Shield.png');
  expect(array_values(array_diff($paths, $skin->getAssetPaths([]))))->toEqualCanonicalizing(['Drink.png', 'Sword.png'])
    ->and(GraphicalBattleResults::getAssetPaths($skin, $loot, null))->toBe($skin->getAssetPaths([]))
    ->and(GraphicalBattleResults::getAssetPaths($skin, new BattleRewards(0, 0, [], []), $theme))->toBe($skin->getAssetPaths([]));
});

it('keeps the inventory symbol in terminal loot when it exceeds the graphical grid', function () {
  $symbol = "1\u{FE0F}\u{20E3}";
  $item = new \Ichiloto\Engine\Entities\Inventory\Items\Item('Token', '', $symbol, 5, id: 'item.token');
  $rewards = new BattleRewards(0, 0, [], BattleRewards::snapshotItems([$item]));
  $playback = new BattleResultsPlayback($rewards, reducedMotion: true);
  $frame = GraphicalBattleResults::frame(resultsBattlefield(), resultsSkinFixture(), $playback);
  expect(array_column($frame->textLayers, null, 'id')['results-item-icon-0']->runs[0]->text)->toBe('◇')
    ->and(\Ichiloto\Engine\Battle\Presentation\BattleResultsText::getLines($playback, 80))
    ->toContain($symbol . ' Token x1');
});
