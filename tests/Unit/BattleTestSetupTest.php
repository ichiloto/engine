<?php

use Ichiloto\Engine\Entities\Inventory\Items\Item;
use Ichiloto\Engine\Entities\Inventory\Weapons\Weapon;
use Ichiloto\Engine\Entities\Actors\ActorDefinition;
use Ichiloto\Engine\Scenes\Arena\BattleTestMember;
use Ichiloto\Engine\Scenes\Arena\BattleTestSetup;
use Ichiloto\Engine\Scenes\Arena\ProjectBattleTest;
use Ichiloto\Engine\Util\Config\ConfigStore;
use Ichiloto\Engine\Util\Stores\ActorStore;
use Ichiloto\Engine\Util\Stores\EnemyStore;
use Ichiloto\Engine\Util\Stores\ItemStore;
use Ichiloto\Engine\Battle\BattleCommandCatalog;
use Ichiloto\Engine\Battle\BattleCommandType;
use Ichiloto\Engine\Battle\Presentation\BattleArenaBindings;
use Ichiloto\Engine\Battle\Presentation\BattleCanvasLayout;
use Ichiloto\Engine\Battle\Presentation\BattlePresentationCatalog;
use Ichiloto\Engine\Scenes\Arena\BattleTestLoadoutCatalog;
use Ichiloto\Engine\Entities\Skills\SkillCatalog;
use Ichiloto\Engine\Cutscenes\Summons\SummonCutsceneLibrary;

function battleTestActor(string $id, int $currentExp = 0): ActorDefinition
{
  return ActorDefinition::fromArray(['id' => $id, 'name' => ucfirst($id), 'currentExp' => $currentExp, 'stats' => [
    'currentHp' => 40, 'currentMp' => 10, 'currentAp' => 3, 'totalHp' => 100, 'totalMp' => 20, 'totalAp' => 3,
    'attack' => 8, 'defence' => 7, 'magicAttack' => 6, 'magicDefence' => 5, 'speed' => 4, 'grace' => 3, 'evasion' => 2,
  ]]);
}

beforeEach(function () {
  $this->originalDirectory = getcwd();
  $this->originalConfig = new ReflectionProperty(ConfigStore::class, 'store')->getValue();
  $this->root = \getTestTemporaryDirectory() . '/' . uniqid('ichiloto-battle-test-', true);
  mkdir($this->root . '/assets/Data', 0777, true);
  file_put_contents($this->root . '/assets/Data/items.php', <<<'ITEMS'
  <?php
  use Ichiloto\Engine\Entities\Inventory\Items\Item;
  use Ichiloto\Engine\Entities\Inventory\Weapons\Weapon;
  return [
    new Item('Potion', '', '', 10, id: 'item.potion'),
    new Item('Ether', '', '', 20, id: 'item.ether'),
    new Weapon('Sword', '', '/', 50, id: 'equipment.sword'),
  ];
  ITEMS);
  chdir($this->root);
  $this->items = new ItemStore();
  $this->actors = new ActorStore(definitions: [battleTestActor('hero'), battleTestActor('veteran', 100000)]);
});

afterEach(function () {
  chdir($this->originalDirectory);
  new ReflectionProperty(ConfigStore::class, 'store')->setValue(null, $this->originalConfig);
  $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
  rmdir($this->root);
});

it('preserves the battle test terrain through a preset and resolves its arena variant', function () {
  $arena = BattleArenaBindings::getFromArray(['arenas' => [
    'arena.region' => ['name' => 'Region', 'background' => ['image' => 'Graphics/Region.png'],
      'variants' => ['woodland' => 'arena.woodland']],
    'arena.woodland' => ['name' => 'Woodland', 'background' => ['image' => 'Graphics/Woodland.png']],
  ]]);
  $catalog = (new BattlePresentationCatalog([], [], [], ui: new BattleCanvasLayout(1350, 720)))->bindArenas($arena);
  $settings = ['arena' => 'arena.region', 'terrain' => 'woodland'];
  $expected = ['battleArena' => 'arena.region', 'battleTerrain' => 'woodland'];
  foreach ([$settings, [...$settings, 'members' => [['actor' => 'hero', 'level' => 1]]]] as $entry) {
    $test = ProjectBattleTest::fromArray($entry);
    $setup = $test->createSetup($this->actors, ['hero'], 3);
    $edited = $setup->withArena('arena.region')->withMember(1, new BattleTestMember('veteran', 1))
      ->withMember(1, null)->withBattleSize(2)->withInventory([])->withFirstStrike(null);
    expect($test->toArray()['terrain'])->toBe('woodland')
      ->and($edited->getBattleSettings())->toBe($expected)
      ->and($catalog->getArenaForSettings($edited->getBattleSettings())->name)->toBe('Woodland')
      ->and($catalog->getArenaForSettings($edited->withTerrain(null)->getBattleSettings())->name)->toBe('Region');
  }
  expect(fn() => ProjectBattleTest::fromArray(['terrain' => 'Deep Woods']))->toThrow(InvalidArgumentException::class, 'terrain')
    ->and(fn() => ProjectBattleTest::fromArray(['members' => [['actor' => 'hero', 'level' => 1]], 'terrain' => 1]))
    ->toThrow(InvalidArgumentException::class, 'terrain');
});

function writeBattleLoadoutSources(string $root): void
{
  writeSkillRecords(
    $root,
    new \Ichiloto\Engine\Entities\Skills\SpecialSkill('Test Strike', '', '', 2, 0),
    new \Ichiloto\Engine\Entities\Skills\SpecialSkill('Test Call', '', '', 4, 0, effects: [new \Ichiloto\Engine\Entities\Effects\SkillEffects\HPDamageSkillEffect('12', variance: 0)]),
    new \Ichiloto\Engine\Entities\Skills\SpecialSkill('Test Open Call', '', '', 4, 0),
    new \Ichiloto\Engine\Entities\Skills\MagicSkill('Test Flame', '', '', 3, 0),
    new \Ichiloto\Engine\Entities\Skills\MagicSkill('Test Travel', '', '', 0, 0, occasion: \Ichiloto\Engine\Entities\Enumerations\Occasion::MENU_SCREEN),
  );
  foreach (['test-call', 'open-call', 'broken-call'] as $id) {
    $directory = $root . '/assets/Cutscenes/Summons/' . $id;
    mkdir($directory, 0777, true);
    $data = ['id' => $id, 'name' => ucfirst($id), 'linkedActionId' => match ($id) {
      'broken-call' => 'Missing action', 'open-call' => 'Test Open Call', default => 'Test Call',
    },
      'availability' => ['conditions' => [['type' => 'event', 'name' => 'unearned_story_unlock']]]];
    if ($id === 'test-call') {
      $data['wielders'] = ['mode' => 'characters', 'characters' => ['Hero'], 'tenancy' => 'exclusive'];
    }
    file_put_contents($directory . '/' . $id . '.data.php', '<?php return ' . var_export($data, true) . ';');
    file_put_contents($directory . '/' . $id . '.timeline.php', "<?php return ['fps' => 12, 'lengthFrames' => 2, 'tracks' => [], 'cues' => []];");
  }
}

it('grants isolated battle commands, abilities and spells without modifying actor definitions', function () {
  writeBattleLoadoutSources($this->root);
  $member = new BattleTestMember('hero', 1, commands: [BattleCommandType::SKILL, BattleCommandType::MAGIC],
    skills: ['Test Strike', 'Test Flame']);
  $setup = new BattleTestSetup([$member]);
  $party = $setup->createParty($this->actors, $this->items);
  $hero = $party->leader;
  expect(array_column(BattleCommandCatalog::buildCommands($hero, $party), 'name'))->toBe(['Skill', 'Magic'])
    ->and(array_column(BattleCommandCatalog::buildOptions($hero, $party, 'Skill'), 'label'))->toBe(['Test Strike (2 MP)'])
    ->and(array_column(BattleCommandCatalog::buildOptions($hero, $party, 'Magic'), 'label'))->toBe(['Test Flame (3 MP)'])
    ->and(BattleCommandCatalog::buildOptions($hero, $party, 'Attack'))->toBe([])
    ->and($this->actors->require('hero', 'test')->createCharacter()->battleCommandLoadout)->toBeNull()
    ->and($this->actors->require('hero', 'test')->createCharacter()->spellbook->getLearnedSpells())->toBe([])
    ->and($setup->createParty($this->actors, $this->items)->leader)->not->toBe($hero)
    ->and(BattleTestSetup::getFromParty($party)->members[0]->skills)->toBe($member->skills);
});

it('makes an explicitly selected gated summon usable at menu and resolution with normal cost and effect', function () {
  writeBattleLoadoutSources($this->root);
  // One action per summon, as authored projects require.
  unlink($this->root . '/assets/Cutscenes/Summons/open-call/open-call.data.php');
  $party = new BattleTestSetup([new BattleTestMember('hero', 1, summons: ['test-call'])])->createParty($this->actors, $this->items);
  $hero = $party->leader;
  $option = BattleCommandCatalog::buildOptions($hero, $party, 'Summon')[0];
  expect($hero->hasSummon('test-call'))->toBeTrue()
    ->and($option->type)->toBe(BattleCommandType::SUMMON)
    ->and(BattleCommandCatalog::canUseSummonAction($hero, $party, 'Test Call'))->toBeTrue()
    ->and(new SummonCutsceneLibrary()->loadCompiledOrCompileByLinkedActionId('Test Call'))->not->toBeNull();
  $target = battleTestActor('target')->createCharacter();
  $before = $hero->stats->currentMp;
  $option->action->execute($hero, [$target]);
  expect($hero->stats->currentMp)->toBe($before - 4)
    ->and($option->action->lastResult)->not->toBeNull()
    ->and($target->stats->currentHp)->toBeLessThan(40);
  $hero->unassignSummon('test-call');
  expect(BattleCommandCatalog::canUseSummonAction($hero, $party, 'Test Call'))->toBeFalse()
    ->and(BattleCommandCatalog::buildOptions($hero, $party, 'Summon'))->toBe([]);
});

it('does not leak sandbox story access into ordinary parties or restored characters', function () {
  writeBattleLoadoutSources($this->root);
  unlink($this->root . '/assets/Cutscenes/Summons/open-call/open-call.data.php');
  $party = new BattleTestSetup([new BattleTestMember('hero', 1, summons: ['test-call'])])->createParty($this->actors, $this->items);
  $restored = unserialize(serialize($party->leader));
  $ordinary = new \Ichiloto\Engine\Entities\Party();
  $ordinary->addMember($restored);
  expect($party->leader->toArray())->not->toHaveKey('battleCommandLoadout')
    ->and($restored->battleCommandLoadout)->toBeNull()
    ->and(BattleCommandCatalog::canUseSummonAction($restored, $ordinary, 'Test Call'))->toBeFalse()
    ->and(BattleCommandCatalog::buildOptions($restored, $ordinary, 'Summon'))->toBe([])
    ->and(new BattleTestSetup([new BattleTestMember('hero', 1)])->createParty($this->actors, $this->items)->leader->summons)->toBe([]);
  $party->leader->__unserialize($party->leader->__serialize());
  expect($party->leader->battleCommandLoadout)->toBeNull();
});

it('refuses unknown, field-only or wrongly routed skills and ineligible, unlinked or exclusive summons', function () {
  writeBattleLoadoutSources($this->root);
  $setup = new BattleTestSetup([
    new BattleTestMember('hero', 1, skills: ['Missing', 'Test Travel', 'Test Call'], summons: ['missing', 'broken-call', 'test-call']),
    new BattleTestMember('veteran', 1, summons: ['test-call']),
  ]);
  $problems = $setup->getProblems($this->actors, $this->items);
  expect(implode('\n', $problems))->toContain('no skill Missing', 'Test Travel cannot be used in battle', 'select its summon instead',
    'no summon missing', 'no valid linked action', 'not eligible', 'choose one holder')
    ->and(fn() => $setup->createParty($this->actors, $this->items))->toThrow(InvalidArgumentException::class);
});

it('preserves loadouts on level and equipment changes and clears them when the actor changes', function () {
  $member = new BattleTestMember('hero', 1, commands: [BattleCommandType::SUMMON], skills: ['Test Strike'], summons: ['test-call']);
  $changed = $member->withLevel(4)->withEquipment('Weapon', 'equipment.sword');
  expect([$changed->commands, $changed->skills, $changed->summons])->toBe([$member->commands, $member->skills, $member->summons])
    ->and([$changed->withActor('veteran')->commands, $changed->withActor('veteran')->skills, $changed->withActor('veteran')->summons])->toBe([null, [], []])
    ->and(fn() => new BattleTestMember('hero', 1, commands: []))->toThrow(InvalidArgumentException::class)
    ->and(fn() => new BattleTestMember('hero', 1, skills: ['A', 'A']))->toThrow(InvalidArgumentException::class)
    ->and(fn() => new BattleTestMember('hero', 1, summons: ['']))->toThrow(InvalidArgumentException::class);
});

it('offers real battle resources independently of story gates and excludes invalid choices', function () {
  writeBattleLoadoutSources($this->root);
  $catalog = BattleTestLoadoutCatalog::getProjectCatalog();
  expect(array_column($catalog->getSkillChoices(false), 'id'))->toBe(['Test Strike'])
    ->and(array_column($catalog->getSkillChoices(true), 'id'))->toBe(['Test Flame'])
    ->and(array_column($catalog->getSummonChoices($this->actors->require('hero', 'test')->createCharacter()), 'id'))->toBe(['open-call', 'test-call'])
    ->and(array_column($catalog->getSummonChoices($this->actors->require('veteran', 'test')->createCharacter()), 'id'))->toBe(['open-call']);
});

it('retains MP affordability and command restrictions for explicitly available summons', function () {
  writeBattleLoadoutSources($this->root);
  $party = new BattleTestSetup([new BattleTestMember('hero', 1, summons: ['test-call'])])->createParty($this->actors, $this->items);
  $hero = $party->leader;
  $option = BattleCommandCatalog::buildOptions($hero, $party, 'Summon')[0];
  $target = battleTestActor('target')->createCharacter();
  $hero->stats->currentMp = 3;
  $option->action->execute($hero, [$target]);
  expect($hero->stats->currentMp)->toBe(3)->and($target->stats->currentHp)->toBe(40);
  $hero->battleCommandLoadout = new \Ichiloto\Engine\Battle\BattleCommandLoadout([BattleCommandType::ATTACK], ['test-call']);
  expect(BattleCommandCatalog::buildOptions($hero, $party, 'Summon'))->toBe([])
    ->and(BattleCommandCatalog::canUseSummonAction($hero, $party, 'Test Call'))->toBeFalse();
});

it('refuses ambiguous summon action identities instead of granting the wrong cutscene', function () {
  writeBattleLoadoutSources($this->root);
  $file = $this->root . '/assets/Cutscenes/Summons/open-call/open-call.data.php';
  $data = require $file;
  $data['linkedActionId'] = 'Test Call';
  file_put_contents($file, '<?php return ' . var_export($data, true) . ';');
  $setup = new BattleTestSetup([new BattleTestMember('hero', 1, summons: ['test-call'])]);
  expect(implode('\n', $setup->getProblems($this->actors, $this->items)))->toContain('action must be unambiguous');
});

it('builds each member at its chosen level, below its starting level too, with health full', function () {
  $party = new BattleTestSetup([new BattleTestMember('hero', 10), new BattleTestMember('veteran', 1)])
    ->createParty($this->actors, $this->items);
  [$hero, $veteran] = $party->members->toArray();

  expect($hero->level)->toBe(10)
    ->and($veteran->level)->toBe(1)
    ->and($hero->stats->currentHp)->toBe($hero->stats->totalHp)
    ->and($hero->stats->currentMp)->toBe($hero->stats->totalMp);
});

it('equips what fits a slot', function () {
  $member = new BattleTestMember('hero', 1, ['Weapon' => 'equipment.sword', 'Body' => null]);
  $hero = new BattleTestSetup([$member])->createParty($this->actors, $this->items)->members->toArray()[0];
  $equipped = array_column(array_map(static fn($slot): array => ['slot' => $slot->name, 'item' => $slot->equipment?->id], $hero->equipment), 'item', 'slot');

  expect($equipped['Weapon'])->toBe('equipment.sword')
    ->and($equipped['Body'])->toBeNull();
});

it('names every problem with a setup and refuses to build it, rather than leaving parts out', function () {
  $setup = new BattleTestSetup([
    new BattleTestMember('hero', 1, ['Body' => 'equipment.sword', 'Head' => 'item.potion', 'Cape' => null, 'Weapon' => 'equipment.missing']),
    new BattleTestMember('ghost', 1),
    new BattleTestMember('veteran', 500),
  ]);

  expect($setup->getProblems($this->actors, $this->items))->toBe([
    'Member 1 (hero): Sword does not go in the Body slot.',
    'Member 1 (hero): Potion is not equipment.',
    'Member 1 (hero): has no Cape slot (its slots: Weapon, Shield, Head, Body, Accessory).',
    'Member 1 (hero): the project has no item equipment.missing.',
    'Member 2 (ghost): the project has no such actor.',
    'Member 3 (veteran): level 500 is beyond its highest, 100.',
  ])->and(fn() => $setup->createParty($this->actors, $this->items))
    ->toThrow(InvalidArgumentException::class, 'Member 2 (ghost): the project has no such actor.')
    ->and(new BattleTestSetup([new BattleTestMember('hero', 3)])->getProblems($this->actors, $this->items))->toBe([]);
});

it('sets up the starting party, each actor at its authored level and equipment', function () {
  file_put_contents($this->root . '/assets/Data/system.php', "<?php return ['title' => 'Test', 'currency' => [], 'startingPositions' => ['player' => []],
    'startingParty' => ['veteran', 'hero']];");
  $setup = BattleTestSetup::getFromStartingParty($this->actors);

  expect(array_map(static fn(BattleTestMember $member): array => [$member->actorId, $member->level], $setup->members))
    ->toBe([['veteran', $this->actors->get('veteran')->createCharacter()->level], ['hero', 1]])
    ->and($setup->members[1]->equipment)->toBe(['Weapon' => null, 'Shield' => null, 'Head' => null, 'Body' => null, 'Accessory' => null]);
});

it('stocks 99 of every item that is not equipment, as RPG Maker\'s Battle Test does', function () {
  $party = new BattleTestSetup([new BattleTestMember('hero', 1)])->createParty($this->actors, $this->items);

  expect(array_column($party->inventory->all->toArray(), 'quantity', 'id'))
    ->toBe(['item.potion' => BattleTestSetup::ITEM_QUANTITY, 'item.ether' => BattleTestSetup::ITEM_QUANTITY]);
});

it('builds a fresh party every time, so one battle never carries into the next', function () {
  $setup = new BattleTestSetup([new BattleTestMember('hero', 5)]);
  $first = $setup->createParty($this->actors, $this->items);
  $first->members->toArray()[0]->addExperience(1000000);
  $first->members->toArray()[0]->stats->currentHp = 0;
  $second = $setup->createParty($this->actors, $this->items)->members->toArray()[0];

  expect($second)->not->toBe($first->members->toArray()[0])
    ->and($second->level)->toBe(5)
    ->and($second->stats->currentHp)->toBe($second->stats->totalHp);
});

it('reads a setup from a party and changes members within one to four', function () {
  $party = new BattleTestSetup([new BattleTestMember('hero', 7, ['Weapon' => 'equipment.sword'])])->createParty($this->actors, $this->items);
  $setup = BattleTestSetup::getFromParty($party);

  expect($setup->members[0]->actorId)->toBe('hero')
    ->and($setup->members[0]->level)->toBe(7)
    ->and($setup->members[0]->equipment['Weapon'])->toBe('equipment.sword')
    // The last member stays; a fifth is not added.
    ->and($setup->withMember(0, null)->members)->toHaveCount(1);
  $full = $setup;
  foreach (range(1, BattleTestSetup::MAX_MEMBERS + 1) as $index) {
    $full = $full->withMember($index, new BattleTestMember('veteran', 3));
  }
  expect($full->members)->toHaveCount(BattleTestSetup::MAX_MEMBERS)
    ->and($full->withMember(0, null)->members[0]->actorId)->toBe('veteran')
    ->and($full->members[0]->withActor('veteran')->equipment)->toBe([])
    ->and(fn() => new BattleTestSetup([]))->toThrow(InvalidArgumentException::class);
});

it('fights every battle with a fresh party and troop, so a beaten troop and a levelled party do not carry over', function () {
  mkdir($this->root . '/assets/Graphics/Enemies', 0777, true);
  file_put_contents($this->root . '/assets/Graphics/Enemies/rat.txt', "r\n");
  $rat = new Ichiloto\Engine\Entities\Enemies\Enemy('Rat', 1, new Ichiloto\Engine\Entities\Stats(currentHp: 30, totalHp: 30), 'rat',
    new Ichiloto\Engine\Battle\BattleRewards(50, 5, []), []);
  $enemies = (new ReflectionClass(Ichiloto\Engine\Util\Stores\EnemyStore::class))->newInstanceWithoutConstructor();
  new ReflectionProperty(Ichiloto\Engine\Util\Stores\EnemyStore::class, 'enemies')->setValue($enemies, ['Rat' => $rat]);
  ConfigStore::put(Ichiloto\Engine\Util\Stores\EnemyStore::class, $enemies);
  ConfigStore::put(ActorStore::class, $this->actors);
  ConfigStore::put(ItemStore::class, $this->items);

  $battles = [];
  $manager = $this->getStubBuilder(Ichiloto\Engine\Scenes\SceneManager::class)->disableOriginalConstructor()
    ->onlyMethods(['loadBattleScene'])->getStub();
  $manager->method('loadBattleScene')->willReturnCallback(function ($party, $troop) use (&$battles): void {
    // What the fight starts with, before the battle changes it.
    $battles[] = [$party, $troop, $troop->members->toArray()[0]->stats->currentHp, $party->members->toArray()[0]->level];
    // The battle beats the troop and levels the party.
    foreach ($troop->members->toArray() as $enemy) { $enemy->stats->currentHp = 0; }
    $party->members->toArray()[0]->addExperience(1000000);
  });
  // Neither the constructor nor the destructor runs, so no game starts and the console is left alone.
  $game = new class extends Ichiloto\Engine\Core\Game {
    public function __construct() {}
    public function __destruct() {}
  };
  new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'sceneManager')->setValue($game, $manager);
  $game->bindGameLoader(createTestGameLoader($game, $this->actors, $this->items, $this->root . '/assets', $enemies));
  $scene = new class($game) extends Ichiloto\Engine\Scenes\Arena\ArenaScene {
    public function __construct(private Ichiloto\Engine\Core\Game $testGame) {}
    public function getGame(): Ichiloto\Engine\Core\Game { return $this->testGame; }
  };
  new ReflectionProperty(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'troopData')
    ->setValue($scene, [['name' => 'Rats', 'enemies' => [['enemy' => 'Rat', 'position' => [1, 1]]]]]);
  new ReflectionProperty(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'editor')->setValue($scene,
    new Ichiloto\Engine\Scenes\Arena\ArenaSetupEditor(new BattleTestSetup([new BattleTestMember('hero', 3)]), 1, ['hero'],
      static fn() => [], static fn() => [], static fn() => 99));
  $fight = new ReflectionMethod(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'fight');

  $fight->invoke($scene, 0);
  $fight->invoke($scene, 0);

  [[$firstParty, $firstTroop], [$secondParty, $secondTroop, $secondHp, $secondLevel]] = $battles;
  expect($secondTroop)->not->toBe($firstTroop)
    ->and($secondTroop->members->toArray()[0])->not->toBe($firstTroop->members->toArray()[0])
    ->and($secondHp)->toBe(30)
    ->and($secondParty)->not->toBe($firstParty)
    ->and($secondLevel)->toBe(3);
});

it('fights in the chosen arena, as a battle setting, and in the default without one', function () {
  $setup = new BattleTestSetup([new BattleTestMember('hero', 3)]);

  expect($setup->getBattleSettings())->toBe([])
    ->and($setup->withArena('arena.lake')->getBattleSettings())->toBe(['battleArena' => 'arena.lake'])
    ->and($setup->withArena('arena.lake')->withMember(1, new BattleTestMember('hero', 1))->arena)->toBe('arena.lake')
    ->and($setup->withArena('arena.lake')->withMember(1, new BattleTestMember('hero', 1))->withMember(1, null)->arena)->toBe('arena.lake')
    ->and($setup->withArena('arena.lake')->withArena('')->arena)->toBeNull();

  mkdir($this->root . '/assets/Graphics/Enemies', 0777, true);
  file_put_contents($this->root . '/assets/Graphics/Enemies/rat.txt', "r\n");
  $rat = new Ichiloto\Engine\Entities\Enemies\Enemy('Rat', 1, new Ichiloto\Engine\Entities\Stats(currentHp: 30, totalHp: 30), 'rat',
    new Ichiloto\Engine\Battle\BattleRewards(50, 5, []), []);
  $enemies = (new ReflectionClass(Ichiloto\Engine\Util\Stores\EnemyStore::class))->newInstanceWithoutConstructor();
  new ReflectionProperty(Ichiloto\Engine\Util\Stores\EnemyStore::class, 'enemies')->setValue($enemies, ['Rat' => $rat]);
  ConfigStore::put(Ichiloto\Engine\Util\Stores\EnemyStore::class, $enemies);
  ConfigStore::put(ActorStore::class, $this->actors);
  ConfigStore::put(ItemStore::class, $this->items);

  $settings = [];
  $manager = $this->getStubBuilder(Ichiloto\Engine\Scenes\SceneManager::class)->disableOriginalConstructor()
    ->onlyMethods(['loadBattleScene'])->getStub();
  $manager->method('loadBattleScene')->willReturnCallback(function ($party, $troop, array $events = [], array $extraSettings = []) use (&$settings): void {
    $settings[] = $extraSettings;
  });
  $game = new class extends Ichiloto\Engine\Core\Game {
    public function __construct() {}
    public function __destruct() {}
  };
  new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'sceneManager')->setValue($game, $manager);
  $game->bindGameLoader(createTestGameLoader($game, $this->actors, $this->items, $this->root . '/assets', $enemies));
  $scene = new class($game) extends Ichiloto\Engine\Scenes\Arena\ArenaScene {
    public function __construct(private Ichiloto\Engine\Core\Game $testGame) {}
    public function getGame(): Ichiloto\Engine\Core\Game { return $this->testGame; }
  };
  new ReflectionProperty(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'troopData')
    ->setValue($scene, [['name' => 'Rats', 'enemies' => [['enemy' => 'Rat', 'position' => [1, 1]]]]]);
  $fight = new ReflectionMethod(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'fight');

  foreach ([$setup, $setup->withArena('arena.lake')] as $fighting) {
    new ReflectionProperty(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'editor')->setValue($scene,
      new Ichiloto\Engine\Scenes\Arena\ArenaSetupEditor($fighting, 1, ['hero'], static fn() => [], static fn() => [], static fn() => 99));
    $fight->invoke($scene, 0);
  }

  expect($settings)->toBe([[], ['battleArena' => 'arena.lake']]);
});

it('writes a member and a setup as project data and reads them back exactly, leaving defaults out', function () {
  $member = new BattleTestMember('hero', 7, ['Weapon' => 'equipment.sword', 'Shield' => null],
    [BattleCommandType::ATTACK, BattleCommandType::MAGIC], ['Test Flame'], ['test-call']);
  $setup = new BattleTestSetup([$member, new BattleTestMember('veteran', 2)], 'arena.lake');

  expect($member->toArray())->toBe(['actor' => 'hero', 'level' => 7, 'equipment' => ['Weapon' => 'equipment.sword', 'Shield' => null],
      'commands' => ['attack', 'magic'], 'skills' => ['Test Flame'], 'summons' => ['test-call']])
    ->and(new BattleTestMember('veteran', 2)->toArray())->toBe(['actor' => 'veteran', 'level' => 2])
    ->and(BattleTestMember::fromArray($member->toArray()))->toEqual($member)
    ->and($setup->toArray()['arena'])->toBe('arena.lake')
    ->and(BattleTestSetup::fromArray($setup->toArray()))->toEqual($setup)
    ->and(new BattleTestSetup([new BattleTestMember('hero', 1)])->toArray())->toBe(['members' => [['actor' => 'hero', 'level' => 1]]]);
});

it('refuses malformed members and setups instead of ignoring what it does not understand', function (array $data, string $message) {
  expect(fn() => isset($data['members']) || isset($data['party']) ? BattleTestSetup::fromArray($data) : BattleTestMember::fromArray($data))
    ->toThrow(InvalidArgumentException::class, $message);
})->with([
  'unknown member field' => [['actor' => 'hero', 'level' => 1, 'class' => 'x'], 'has no class'],
  'missing level' => [['actor' => 'hero'], 'whole-number level'],
  'equipment not by slot' => [['actor' => 'hero', 'level' => 1, 'equipment' => ['equipment.sword']], 'slot names'],
  'unknown command' => [['actor' => 'hero', 'level' => 1, 'commands' => ['dance']], 'command types'],
  'unknown setup field' => [['members' => [['actor' => 'hero', 'level' => 1]], 'party' => []], 'has no party'],
  'members not a list' => [['members' => ['hero' => ['actor' => 'hero', 'level' => 1]]], 'list of members'],
  'no members' => [['members' => []], '1 to 8 members'],
]);

it('takes a project\'s battle test from system data, the starting party when it keeps none, and never swaps a bad one', function () {
  $system = static fn(?array $battleTest): string => "<?php return " . var_export(['title' => 'Test', 'currency' => [],
    'startingPositions' => ['player' => []], 'startingParty' => ['veteran'],
    ...($battleTest === null ? [] : [Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::SYSTEM_KEY => $battleTest])], true) . ';';
  $path = $this->root . '/assets/Data/system.php';

  file_put_contents($path, $system(null));
  $absent = Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::loadFromProject();
  expect($absent->troop)->toBeNull()
    ->and(array_column($absent->createSetup($this->actors)->members, 'actorId'))->toBe(['veteran']);

  file_put_contents($path, $system(['troop' => 'Rats', 'arena' => 'arena.lake']));
  $arenaOnly = Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::loadFromProject();
  expect($arenaOnly->troop)->toBe('Rats')
    ->and(array_column($arenaOnly->createSetup($this->actors)->members, 'actorId'))->toBe(['veteran'])
    ->and($arenaOnly->createSetup($this->actors)->arena)->toBe('arena.lake')
    ->and($arenaOnly->toArray())->toBe(['troop' => 'Rats', 'arena' => 'arena.lake']);

  $kept = ['troop' => 'Rats', 'members' => [['actor' => 'hero', 'level' => 4]], 'arena' => 'arena.lake'];
  file_put_contents($path, $system($kept));
  $explicit = Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::loadFromProject();
  expect(array_column($explicit->createSetup($this->actors)->members, 'actorId'))->toBe(['hero'])
    ->and($explicit->createSetup($this->actors)->arena)->toBe('arena.lake')
    ->and($explicit->toArray())->toBe($kept);

  // A party that names a missing actor is the author's to fix: it is reported, not replaced by the starting party.
  file_put_contents($path, $system(['members' => [['actor' => 'nobody', 'level' => 1]]]));
  expect(Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::loadFromProject()->createSetup($this->actors)
      ->getProblems($this->actors, $this->items))->toBe(['Member 1 (nobody): the project has no such actor.']);

  file_put_contents($path, $system(['members' => 'hero']));
  expect(fn() => Ichiloto\Engine\Scenes\Arena\ProjectBattleTest::loadFromProject())->toThrow(InvalidArgumentException::class, 'list of members');
});

it('uses the selected project for battle preflight, the arena list, and the ensuing fight', function () {
  writeBattleLoadoutSources($this->root);
  file_put_contents($this->root . '/assets/Data/states.php', '<?php return [["id" => "charged", "name" => "Charged"]];');
  file_put_contents($this->root . '/assets/Data/system.php', "<?php return " . var_export(['title' => 'Test', 'currency' => [],
    'startingPositions' => ['player' => []], 'startingParty' => ['veteran'],
    'battle' => ['partySize' => 2, 'actionPoints' => ['basicAttackGain' => 8]],
    'battleTest' => ['troop' => 'bats', 'members' => [['actor' => 'hero', 'level' => 4,
      'states' => ['charged'], 'skills' => ['Test Strike']]], 'inventory' => [['item' => 'item.potion', 'quantity' => 3]]]], true) . ';');
  mkdir($this->root . '/assets/Graphics/Enemies', 0777, true);
  file_put_contents($this->root . '/assets/Graphics/Enemies/bat.txt', "b\n");
  $bat = new Ichiloto\Engine\Entities\Enemies\Enemy('Bat', 1, new Ichiloto\Engine\Entities\Stats(currentHp: 11, totalHp: 11),
    'bat', new Ichiloto\Engine\Battle\BattleRewards(0, 0, []), []);
  $enemies = new class extends EnemyStore { public function __construct() {} };
  $enemies->set('Bat', $bat);
  $troop = ['name' => 'Bats', 'enemies' => [['enemy' => 'Bat', 'position' => [2, 1]]]];
  file_put_contents($this->root . '/assets/Data/troops.php',
    '<?php return ' . var_export([['name' => 'Empty', 'enemies' => []], $troop], true) . ';');
  $game = new class extends Ichiloto\Engine\Core\Game {
    public function __construct() { $this->options = []; }
    public function __destruct() {}
  };
  $game->bindGameLoader(createTestGameLoader($game, $this->actors, $this->items, $this->root . '/assets', $enemies));
  $battle = null;
  $manager = new class($game, $battle) extends Ichiloto\Engine\Scenes\SceneManager {
    public function __construct(private Ichiloto\Engine\Core\Game $owner, private mixed &$battle) {}
    public function loadBattleScene(Ichiloto\Engine\Entities\Party $party, Ichiloto\Engine\Entities\Troop $troop,
      array $events = [], array $extraSettings = []): void
    {
      $this->battle = $this->owner->getBattleLoader()->newConfig($party, $troop, $events, $extraSettings);
    }
  };
  new ReflectionProperty(Ichiloto\Engine\Core\Game::class, 'sceneManager')->setValue($game, $manager);
  $foreign = $this->root . '/foreign';
  mkdir($foreign . '/assets/Data', 0777, true);
  file_put_contents($foreign . '/assets/Data/system.php',
    '<?php return ["title" => "Other", "startingParty" => ["unknown"], "battle" => ["partySize" => 8]];');
  file_put_contents($foreign . '/assets/Data/troops.php', '<?php return [["name" => "Foreign", "enemies" => []]];');
  file_put_contents($foreign . '/assets/Data/items.php', '<?php return [new Ichiloto\Engine\Entities\Inventory\Items\Item("Foreign", "", "", 1)];');
  chdir($foreign);
  ConfigStore::put(ActorStore::class, new ActorStore(definitions: []));
  ConfigStore::put(ItemStore::class, new ItemStore());
  ConfigStore::put(EnemyStore::class, new class extends EnemyStore { public function __construct() {} });
  $preset = ProjectBattleTest::fromSystemData(require $this->root . '/assets/Data/system.php');
  expect(Ichiloto\Engine\Core\GameLaunchPreflight::validate($game, new Ichiloto\Engine\Core\GameLaunchContext(battleTest: $preset)))
    ->toBeNull();
  $scene = new class($game) extends Ichiloto\Engine\Scenes\Arena\ArenaScene {
    public function __construct(private Ichiloto\Engine\Core\Game $testGame) {}
    public function getGame(): Ichiloto\Engine\Core\Game { return $this->testGame; }
  };
  new ReflectionMethod(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'loadTroops')->invoke($scene);
  $editor = new ReflectionMethod(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'createEditor')->invoke($scene);
  new ReflectionProperty(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'editor')->setValue($scene, $editor);
  $selected = new ReflectionMethod(Ichiloto\Engine\Scenes\Arena\ArenaScene::class, 'selectTroopByName')->invoke($scene, 'bats');

  expect(array_column($editor->setup->members, 'actorId'))->toBe(['hero'])
    ->and($editor->setup->members[0]->level)->toBe(4)
    ->and($selected)->toBeTrue()
    ->and($editor->troopIndex)->toBe(1)
    ->and($editor->focus)->toBe(Ichiloto\Engine\Scenes\Arena\ArenaSetupEditor::TROOPS)
    ->and($battle)->toBeNull();
  expect($scene->fightByName('Bats'))->toBeTrue()
    ->and($battle?->party->battleSize)->toBe(2)
    ->and($battle->party->leader->hasState('charged'))->toBeTrue()
    ->and($battle->party->leader->battleCommandLoadout?->additionalSkills)->toContain('Test Strike')
    ->and($battle->party->inventory->all->toArray()[0]->quantity)->toBe(3)
    ->and($battle->troop->members->toArray()[0]->stats->currentHp)->toBe(11)
    ->and($battle->settings['actionPoints'])->toBe(['basicAttackGain' => 8]);
});

it('offers each member only what the setup would accept, the same choices for the arena and the editors', function () {
  writeBattleLoadoutSources($this->root);
  $choices = new Ichiloto\Engine\Scenes\Arena\BattleTestChoices($this->actors, $this->items, BattleTestLoadoutCatalog::getProjectCatalog());
  $setup = new BattleTestSetup([new BattleTestMember('hero', 1, summons: ['test-call']), new BattleTestMember('hero', 1)]);

  expect($choices->getSlotNames('hero'))->toBe(['Weapon', 'Shield', 'Head', 'Body', 'Accessory'])
    ->and($choices->getEquipmentChoices('hero', 'Weapon'))->toBe([['id' => null, 'name' => '(None)'], ['id' => 'equipment.sword', 'name' => 'Sword']])
    ->and($choices->getEquipmentChoices('hero', 'Shield'))->toBe([['id' => null, 'name' => '(None)']])
    ->and($choices->getMaxLevel('hero'))->toBe($this->actors->get('hero')->createCharacter()->maxLevel)
    ->and(array_column($choices->getLoadoutChoices($setup, 0, 'commands'), 'id'))
    ->toBe([null, ...array_column(BattleCommandType::cases(), 'value')])
    ->and(array_column($choices->getLoadoutChoices($setup, 0, 'magic'), 'id'))->toContain('Test Flame')
    // The first member holds the exclusive summon, so the second is never offered it.
    ->and(array_column($choices->getLoadoutChoices($setup, 0, 'summons'), 'id'))->toContain('test-call')
    ->and(array_column($choices->getLoadoutChoices($setup, 1, 'summons'), 'id'))->not->toContain('test-call')
    ->and($choices->getLoadoutChoices($setup, 5, 'skills'))->toBe([]);
});

it('sets up the starting party an editor passes as it stands, the same way as the saved one', function () {
  $test = new Ichiloto\Engine\Scenes\Arena\ProjectBattleTest(arena: 'arena.lake');

  expect(array_column($test->createSetup($this->actors, ['hero', 'veteran'])->members, 'actorId'))->toBe(['hero', 'veteran'])
    ->and($test->createSetup($this->actors, ['hero'])->arena)->toBe('arena.lake')
    ->and(fn() => $test->createSetup($this->actors, []))->toThrow(InvalidArgumentException::class, 'no starting party');
});


it('round trips an eight-member battle test and preserves its capacity across arena changes', function () {
  $entry = ['members' => array_map(fn($n) => ['actor' => 'actor.' . $n, 'level' => 1], range(1, 8)), 'battleSize' => 8];
  $project = ProjectBattleTest::fromArray($entry);
  expect($project->toArray())->toEqual($entry)
    ->and($project->createSetup($this->actors, ['hero'], 3)->battleSize)->toBe(8)
    ->and($project->setup->withArena('synthetic')->battleSize)->toBe(8)
    ->and($project->setup->withMember(0, $project->setup->members[1])->battleSize)->toBe(8);
});

it('keeps an explicitly selected three and inherits the project size only when omitted', function () {
  file_put_contents($this->root . '/assets/Data/system.php', "<?php return ['title' => 'Test', 'currency' => [],
    'startingPositions' => ['player' => []], 'startingParty' => ['hero'], 'battle' => ['partySize' => 8]];");
  $entry = ['members' => [['actor' => 'hero', 'level' => 1], ['actor' => 'veteran', 'level' => 1]]];
  $explicit = ProjectBattleTest::fromArray([...$entry, 'battleSize' => 3]);
  $inherited = ProjectBattleTest::fromArray($entry);

  expect($explicit->toArray()['battleSize'] ?? null)->toBe(3)
    ->and($explicit->createSetup($this->actors, ['hero'], 8)->battleSize)->toBe(3)
    ->and($inherited->toArray())->toBe($entry)
    ->and($inherited->setup->withArena('synthetic')->withInventory([])->withMember(1, null)->toArray())->not->toHaveKey('battleSize')
    ->and($inherited->createSetup($this->actors, ['hero'], 1)->battleSize)->toBe(1)
    ->and($inherited->createSetup($this->actors)->createParty($this->actors, $this->items)->battleSize)->toBe(8)
    ->and($inherited->createSetup($this->actors, ['hero'])->battleSize)->toBe(8)
    ->and((new ProjectBattleTest())->createSetup($this->actors, ['hero'])->battleSize)->toBe(8)
    ->and((new ProjectBattleTest())->createSetup($this->actors, battleSize: 1)->battleSize)->toBe(1);
});

it('applies a frontline override to the current starting party through the battle launch contract', function () {
  file_put_contents($this->root . '/assets/Data/system.php', "<?php return ['title' => 'Test', 'currency' => [],
    'startingPositions' => ['player' => []], 'startingParty' => ['hero', 'veteran'], 'battle' => ['partySize' => 3]];");
  $entry = ['battleSize' => 1, 'firstStrike' => 'troop', 'inventory' => []];
  $launch = \Ichiloto\Engine\Core\GameLaunchContext::fromArray(['battleTest' => $entry]);
  $preset = $launch->battleTest;
  $setup = $preset->createSetup($this->actors);
  $party = $setup->createParty($this->actors, $this->items);

  expect($preset->toArray())->toEqual($entry)
    ->and($party->battleSize)->toBe(1)
    ->and($party->battlers->count())->toBe(1)
    ->and(array_map(static fn(BattleTestMember $member): string => $member->actorId, $setup->members))->toBe(['hero', 'veteran'])
    ->and($preset->createSetup($this->actors, ['veteran'], 8)->members[0]->actorId)->toBe('veteran')
    ->and($preset->getBattleSize(8))->toBe(1)
    ->and($setup->getBattleSettings()['firstStrike'])->toBe('troop')
    ->and($setup->inventory)->toBe([]);

  foreach ([0, 9, '3', 1.5, true] as $invalid) {
    expect(fn() => ProjectBattleTest::fromArray(['battleSize' => $invalid]))
      ->toThrow(InvalidArgumentException::class, 'frontline')
      ->and(fn() => ProjectBattleTest::fromArray(['members' => [['actor' => 'hero', 'level' => 1]], 'battleSize' => $invalid]))
      ->toThrow(InvalidArgumentException::class, 'frontline');
  }
});
