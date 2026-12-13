# Effect animation and authoring - authoritative plan

This plan unifies the engine's animation systems into one timeline model for
magic, skill, item and field effects, gives that model a graphical (GPUI)
presentation alongside its terminal one, and builds the authoring tooling in
the editor. It feeds the integration roadmap's G2 (battler animation and 
combat feedback) and G3 (graphical summon presentation) gates rather than 
replacing them. Related plans: [layered-tilemaps.md](layered-tilemaps.md); related contracts:
[summons.md](summons.md), [cinematics.md](cinematics.md),
[rendering/sprite-sheets.md](rendering/sprite-sheets.md).

The [fixed G2 acceptance checklist](rendering/integration-roadmap.md#g2-acceptance-checklist)
is the current verification record. Dated implementation reports below are
historical evidence, not a second list of pending decisions. Completed sequence,
counter and authoring checks are not reopened by their earlier partial reports.
Current-major compatibility support and separately scoped field/summon work do
not add new G2 release gates.

## Principles

1. **Useful independent presentations.** Terminal glyphs and graphical assets
   are presentations, not each other's identities. Both consume one logical
   timeline and retain readable results. Graphical imagery may be richer
   without changing terminal glyphs, gameplay, collision or saves.
2. **One playback model.** The summon timeline (fps, tracks, keyframes, cues,
   compiled segments, a non-blocking session that separates elapsed time and
   cue traversal from rendering) is the engine's single effect-animation
   runtime. Spectacles are data, never bespoke runtimes.
3. **Presentation never changes combat identity or outcomes.** An effect that
   cannot render, on any presentation, still applies its gameplay result at
   its authored moment. Reduced motion always has a counterpart: result,
   final frame, cues, no motion.
4. **Assets are the developer's; the engine advises.** Timelines may reference
   images (sprite sheets, single stills). The engine publishes preferred
   shapes and dimensions, loads what exists, fails an asset only when
   missing, wrong type or corrupt, and renders best-effort otherwise.
   Authored metadata never restates what a file knows about itself.
5. **Preview is the runtime.** The editor previews through the engine's own
   playback session, as the summon preview already does. Anything the preview
   fires, battle fires; anything battle honors, the preview shows.
   Battle preview callers pass their canvas support through both `getFrameAtIndex()`
   and `getFrameAtTime()`: `imageFlips`, `maskFlips`, `imageTones`, `imageClips`,
   `bottomFade`, and the existing rotation, coverage-dab, texture-strip and
   compositing flags. Use the same negotiated/session feature list as the host
   canvas. The shared battle composer diagnoses unsupported authored features
   and preserves the existing base-battle/Terminal behavior. Legacy omitted
   arguments retain their previous values for API compatibility.

## Baseline audit (2026-09-20)

This records the behavior that motivated the phases below. The Phase 0 runtime
contract follows the phase list.

Two authored animation systems exist, plus one orphan:

- **Cell-frame animations** (`assets/Data/animations.php`): id, name, anchor
  position (center/head/feet/screen), frames of positioned single glyphs,
  cues (sound, flash). Played by a blocking `AnimationPlayer` squeezed into a
  fixed fraction of the battle turn. Bound to skills by name equality with a
  two-animation fallback; skills carry no animation reference. The shipping
  game has exactly two entries.
- **Summon timelines** (`assets/Cutscenes/Summons/<id>/`): formatVersion,
  authored fps, lengthFrames, typed tracks (glyph/text/flash/shake) of
  keyframes (frame, duration, position, multi-line ASCII content, assetId,
  colour, visibility, zIndex, blendMode, easing, payload), cues, a compiler
  producing sorted playback segments with a source hash, and
  `SummonPlaybackSession` for non-blocking traversal. The editor authors and
  previews these end to end through the engine session.
- **Battle-entry frames** (`Graphics/Animations/battle-transition.txt`):
  a separate frame-file path used only by `BattleStartState`.

Defects the plan corrects (with their locations):

1. No GPUI path for any battle animation or summon: five
   `usesGraphicalField()` early-returns in `BattleFieldWindow` silently drop
   them. The one precedent for motion reaching GPUI is
   `GraphicalBattleFeedback`: PHP re-emits per-frame canvas state.
2. `effectTiming` is validated, authored and previewed but inert in battle:
   `ActionExecutionState::playSummonCutscene()` omits the player's `$onCue`
   callback, so damage always lands after playback regardless of mode.
3. Flash cues (`flashColor`, `flashDurationFrames`) have no consumer
   anywhere; they are authored in both shipping animations and editable in
   the editor.
4. Skills and items carry no animation reference; binding is name equality.
5. Compiled `zIndex` and `clearBeforeDraw` are ignored by the terminal
   renderer; `blendMode` and `easing` are stored and never consumed.
6. Reduced motion is honored at fifteen sites but not by the two loudest
   motion sources: action animations and summon cutscenes.
7. Animation and summon libraries re-read their files inside the turn loop.
8. Timeline positions are absolute coordinates against a ~133x28 terminal,
   blocking resolution independence.
9. Orphan asset: `assets/Data/Animations/explosion01/` has no loader.

## The unified model: effect timelines

One authored format, the summon timeline generalized:

- **Library**: `assets/Animations/<id>/<id>.timeline.php` (+ optional
  `<id>.data.php` for identity/metadata), compiled and cached exactly as
  summons are today. Summon timelines remain where they are; they become
  consumers of the same model rather than a special case.
- **Tracks**: the existing types, made honest - `glyph` (multi-line terminal
  content), `text`, `flash` (screen or target flash with
  colour and duration; terminal renders a brief foreground-colour pulse, GPUI a
  sprite-alpha-masked tint, or a deliberate full-screen wash), `shake`, and new `image` (an asset path
  with optional sprite-sheet frame progression; GPUI-only fidelity, invisible
  in the terminal by design, like decoration layers).
- **Anchored coordinates** replace absolute ones: every keyframe position is
  an offset from an authored anchor - `target`, `caster`, `screen`, or a
  named slot - resolved at play time by the presentation (terminal battler
  positions, or GPUI shared-layout party slots and troop-owned enemy placements).
  Background scenes never own formation geometry. This fixes resolution dependence
  for both presentations at once. Existing absolute summon timelines keep
  playing through a compatibility anchor (`screen` at the legacy offset)
  until migrated. On the field, `cell` (a map cell) and `object` (a field
  character or object, followed as it moves) are anchors too; see
  [Field effects](#field-effects).
- **Playback**: `once` (cue-driven; the session ends after its last frame)
  or `loop` (an ambient effect that repeats until its owner ends it). Both
  are the same session; looping is a mode, not a second runtime. A loop may
  restart from a later frame (`loopFrom`), so the frames before it play
  once as an opening, as a balloon pops open and then idles.
- **Cues**: the existing vocabulary (`applyEffect`, `playSound`,
  `showMessage`, `flash`, `shake`), all honored at runtime.
- **References, not names**: skills, items and (later) states carry an
  explicit animation id, selected in the editor through a reference picker,
  never typed. Name-matching remains only as a deprecation-period fallback.

## Field effects

### First Field Slice (Local Implementation, October 2026)

The summon compiler and playhead now delegate to shared
`Animations/Timelines/EffectTimelineCompiler` and `EffectPlaybackSession`.
Summon source, cache format, Editor inspection and playback APIs remain
compatible. This is the field subset of Phase 1 items 1 and 6 and Phase 2
item 4, not completion of those phases.

`Animations/<id>/<id>.timeline.php` returns `fps` (1..120),
`lengthFrames`, `playback` (`once` or `loop`), optional zero-based
`restFrame` (default 0), and a list of `tracks`. Image tracks have a
stable `id`, `type => image`, optional asset-root-relative PNG `asset` default, optional
`sheet => ['columns' => 8, 'rows' => 1]`, optional
`cells => ['width' => 2, 'height' => 2]` for its visual size in 48-pixel
field cells, `depth => behind|front`, and `keyframes`. A keyframe names its
zero-based `frame`, optional `duration` (default 1), `sourceFrame` (row-major
sheet index, default 0), optional asset-root-relative PNG `asset` selecting
that keyframe's source file, and optional cell offset `position => ['x' => 0,
'y' => 0]`. Optional `fit => contain` preserves the current source-frame aspect
ratio inside the authored cells box; omission or `fit => stretch` preserves
existing independent width/height sizing. Containment uses the frame crop, not
the complete atlas, and retains the drawing anchor. Field transport rounds the
fitted dimensions once to whole pixels; this never changes ground occupancy.
Battle screen and legacy-screen tracks fit inside the available canvas before
applying their pivot and edge clipping. Caster, target and target-group tracks
retain their authored size through fit, binding scale, pivot and direction;
viewport clipping removes offscreen pixels without shrinking that footprint.
The former viewport-size clamp is removed from these subject-owned tracks.
Image dimensions come from the current file. Overlapping
keyframes, invalid crops and missing rest frames are rejected. Field timelines
also accept `glyph` and `text` tracks with the shared keyframe schema described
under the battle runtime below, plus presentation-only `playSound` cues.
Independent terminal/graphical sequences and per-track capability selection
apply to field playback too; unselected image and edge PNGs are not terminal
dependencies. The shared segment composition filters capabilities before
depth ordering and `clearBeforeDraw`, without clearing another session's art.

The same per-keyframe image source contract applies to field, battle, summon
and standalone cinematic-stage tracks. A track may use a single sheet, separate
PNG frames, or a mixture. Each keyframe selects its explicit `asset` or the
track's default; it never inherits an earlier keyframe's override. Without a
track default, every keyframe must name a file. Declared defaults and overrides
are validated even when another file is selected later. `sourceFrame` remains
the cell index within the selected file, using the track's shared `sheet` grid.
Each file must divide into that grid; current file dimensions determine the
crop and fit. Track identity, placement, depth and timing remain stable across
file changes. Separate frames use one image track with multiple keyframes and
retain the 32-track and 10,000-keyframe bounds. For example:

```php
['id' => 'motion', 'type' => 'image', 'keyframes' => [
    ['frame' => 0, 'duration' => 2, 'asset' => 'Graphics/Effects/start.png'],
    ['frame' => 2, 'duration' => 2, 'asset' => 'Graphics/Effects/follow.png'],
]]
```

GUI authoring must select these files through the shared asset picker and
preserve their root-relative references on source round trips. Runtime
admission does not establish completion of that Editor workflow.

A map may declare `fieldEffects` as a list of `id`, `effect` (timeline id),
and `anchor => ['cell' => ['x' => 3, 'y' => 5]]` or
`anchor => ['object' => '<stable field sprite id>']`. Object anchors follow
the player's, NPC's or staged actor's presentation and end on removal.
Installed maps own all sessions and clear them on transfer, map clear and
shutdown. IDs remain stable across frame changes. PHP selects the frame;
the renderer receives ordinary retained sprites with source rectangles.

A non-connected tileset piece may name `effect => '<timeline id>'`. Its
nonzero graphical tiles identify stamped instances, including repeated save
points, independently of terminal glyphs and collision. The effect is
bottom-centred on the footprint's last row. No nonzero graphical tiles means
the declaration is refused; legacy glyph-only sites use explicit map effects.

Behind tracks use the shared ground-effect band, characters keep their
existing row order, and front tracks remain below above-character tile layers.
Guidance effects (the action prompt, event and NPC cues and waymarks) draw in
the field guidance band instead, over every map layer and character: what they
draw behind their marks with the cue plates, the rest over them
(`PresentationLayerPolicy::FIELD_GUIDANCE`).
Reduced-motion field playback holds the authored rest frame. Loops stay still;
once effects retire after their authored lifetime. This follows Andrew's
October field brief and does not change summons' final-frame policy.
Missing art or capabilities keep the
original terminal glyph or static tile and log a diagnostic, not a gameplay
failure.

`Data/Presentation/field.php` owns `cues`, keyed by terminal color, each with
an `effect` id (the upright cue mark), an optional `plate` image drawn behind
that colour's marks, and optional `pointer` images keyed by
eight compass directions. Each pointer names an asset-relative PNG and an
optional clockwise `quarterTurns` (0..3); a straight and a diagonal image with
quarter turns cover all eight. An edge marker is composed, never baked: the
upright mark (with the cue plate) sits inside the view and only the pointer
turns, on the outward side. Older `edges`, which rotated a mark baked into
one image, are refused with a message to split them. These pinned sprites are
excluded from camera follow. Quarter-turn support is an optional renderer
drawing capability, not a native effect clock. Pointers belong to objective
waymarks: the binding whose colour matches the game's `waymarks.color` draws
waymark marks and their edge markers (see
[Waymarks](quests.md#waymarks-where-an-objective-sends-the-player)). Cues
themselves always stay at their authored cells. An event's explicit `cue.kind`
(`story` or `route`) remains authored classification; since 20 October 2026 a
story cue no longer draws its own edge arrow, because quest objectives own
off-screen guidance. Color never implies kind.
A binding without all eight usable pointer images (or a renderer that cannot
rotate them) leaves waymarks as terminal glyphs and logs a note once.

`cueStyle` keeps every cue mark readable on any ground, as each game chooses:

```php
'cueStyle' => [
  'bob' => ['height' => 3, 'seconds' => 1.2],     // logical pixels and seconds; held still under reduced motion; drawn at display rate by a sprite_bob renderer
  'pointerSpacing' => ['x' => 24, 'y' => 30],     // logical pixels from an edge mark's centre to its pointer
  'overlap' => ['opacity' => 0.4, 'seconds' => 0.2], // opacity while the player's sprite overlaps a mark, and its fade; 1 keeps marks opaque
  'terminal' => ['background' => 'black', 'bold' => true],
],
```

The mark's outline is part of its artwork and each colour names its own
plate, so new art drops in by changing the cue binding's effect, plate or
pointer data only. In the Terminal every cue glyph (event
cues, waymark marks and edge arrows) takes the style's background cell and
bold. Engine defaults: no bob, pointer spacing 24 across and 30 up or down (a tall mark needs more), opacity
0.4 under the player with a 0.2 second fade, and a black, bold Terminal cell.

Guidance is UI: no mark ever moves to make way for the player or any other
field sprite. While the player's sprite overlaps a mark (its plate, mark or
edge pointer), the whole mark eases to the overlap opacity, and back once the
player moves off, so the player shows beneath it. A renderer advertising
`sprite_fade` draws the fade at display rate; reduced motion switches without
the fade, and other renderers keep marks opaque. Guidance the player carries,
the action prompt, never fades. In the Terminal a glyph keeps its cell; where
the player stands on it, the player shows and the glyph returns when the
player moves on.

The initial field subset did not include battle playback; its current shared
runtime and outstanding acceptance are recorded below. Still outstanding for
the field: flash/shake tracks and message cues, general authored-record
retirement, connected-piece effects and fractional layer offsets for piece effect anchors.
Claude owns
source-preserving Editor cue-kind, map-effect, piece-effect and binding
authoring/validation; that validation/binding work has landed. Standalone
timeline authoring and preview are integrated on local Editor develop `9fd749f`,
using the committed directional Engine contract described below. This does not
complete the remaining field presentation features.

The cinematic `field_animation` consumer now accepts an explicit `effect` id
alongside its unchanged `target` shape. Timelines own their fps; mixing that
reference with legacy `animation`/`id` or `secondsPerFrame` is refused by shared
runtime/authoring validation. Existing numeric/name Animation records compile
into this field session without changing their exact frame duration, colours,
offsets, blank frames or last-frame hold. One-shot commands reject loops;
map-owned ambient sessions retain loop ownership.

Set `plane => 'aboveCover'` on a cinematic field effect or staged actor to
draw its graphical image above the active dim. The default `field` plane
draws with the map. The stage plane uses the subject's current cell, while
Terminal glyphs keep their field layers. See [cinematic presentation commands](cinematics.md#existing-presentation-commands)
for layering, renderer support and authoring constraints.

Last Legend's Listening Stone rite now references `field-healing-aura`:
25 fps, 18 ticks, three ticks per original frame, preserving its full 0.72
seconds independently of battle healing. No authored legacy `field_animation`
commands remain in that Game tree. Numeric records remain for battle/default
and compatibility consumers; this is not format retirement. Editor's effect
picker and source-preserving field references are locally integrated, including
exclusive legacy/timeline fields and shared loading/loop validation. Andrew
has authorized standalone timeline editing/preview; it is integrated on local
Editor develop `9fd749f` against Engine `7db56dc`.

The old manager-wide animation slot and reduced-motion effect skip are removed.
Each command has an independently owned session; finishing a timed overlay no
longer clears sibling effects or transition covers. Map and cinematic effects
are published through ordinary field sprite providers and retained text layers.
Cancellation, failure and host cleanup pause and remove owned sessions so they
cannot reappear or emit later sounds. Reduced-motion once effects hold their
rest art until their logical lifetime ends, preserving sound cue traversal.

The field is a consumer of the same timelines, not a separate effect system.
Effects there either play once, as a cinematic's `field_animation` does
today, or live with the map:

- **Map-owned ambient effects**: a save point's energy, torch and brazier
  flames, water sparkle, magic circles, and the planned graphical cues (the
  blue and yellow `!` markers and their screen-edge arrows, see the roadmap's
  graphical cues entry). They are declared in map data at a cell, or by a
  tileset piece, so stamping a save point piece brings its effect with it.
  They start when the map is shown and end with it: a transfer, a map clear
  or shutdown removes them, as layered geometry is cleared today.
- **Object-attached effects**: an aura, glow or status effect anchored to a
  field character or object, following it as it moves and ending when it
  leaves or is removed.
- **The action prompt**: while the player can act (an event offers an action, or
  the player faces a talkable NPC, beside it or across a counter), the game's bound effect
  (`actionPrompt` in `Data/Presentation/field.php`, beside the cue bindings)
  draws over the player, offset by its keyframes into the cell above, in
  place of the prompt glyph. It opens once each time the player comes to be
  able to act and idles while that lasts. Last Legend binds an RPG Maker
  balloon icon in RPG Maker's `Balloon.png` layout, which would also suit a
  show-balloon command for cinematics and events (not built). Without a
  usable binding, or on a renderer that cannot draw effects, the glyph
  remains.
- **Depth around characters**: each image track draws either behind the
  characters on the effect's cell (a light pool, a rune ring) or in front of
  them (rising motes, sparks), through the existing presentation layer
  policy. A character standing in an effect is drawn between its two
  layers.
- **Terminal truth**: an ambient effect decorates a glyph the map already
  shows (the save point's `?`, a torch's glyph), so that glyph is its
  terminal presentation; its timeline may add glyph or colour tracks, such
  as a flickering torch colour, but need not. Like decoration layers,
  graphical effects never change collision, events or saves.
- **Reduced motion**: both looping and once field effects show their rest
  frame (the first unless authored otherwise) without motion. Once effects
  retire after their authored lifetime. Summons keep their existing final-frame
  policy; the field policy follows Andrew's October field-effects brief.
- **Boundaries**: terrain that animates per tile (RPG Maker's A1 water and
  waterfalls) stays tile animation on `TileAnimation`'s counter, cheap
  across whole maps; objects and magical or lighting effects are field
  effects. Character and object sheets animate through the character walk
  animation (including standing in place), not effect timelines.
- **One slot becomes many**: the field presentation manager's single
  animation slot gives way to any number of sessions, each with a stable
  entity identity, so a cinematic's effect and a map's ambient effects play
  together.

## Battle command presentation sequence

The local G2 runtime implements the shared session work in Phases 1 and 2 below.
The October 16 correction makes callouts project-authored through each skill's
invocation message and shared command templates. Blank text removes the banner
and reading hold; %2 shows the action name, while %1 adds the actor where authored.
The $1/$2 spelling is also supported. Last Legend authors silent basic attacks and
name-only other actions; other games retain their own wording. Counters read their
skill's message, and summon action tokens retain authored move names. The shared
runner applies this in graphical and Terminal battles with the same impact,
costs and result feedback.
Production artwork bindings are locally integrated;
the fixed checklist records completed native command/result checks and the
unobserved live Terminal and walking-triggered entry checks. Those limitations
are recorded without another delivery-blocking inspection loop under Andrew's
October 6 shipping instruction. Last Legend's record and
field-consumer migrations are complete; retiring the current-major compatibility
reader is not a G2 requirement.
Existing pose artwork alone does not implement this sequence.

Once a confirmed command actually begins execution, present it in this order:

1. Step the acting battler forward from its default formation position.
2. Select the command's presentation pose, such as Attack, Casting Magic or
   Using Item, through explicit project-owned role bindings.
3. Display the project's authored action callout when nonblank. A blank template
   omits the banner and reading hold. Existing actor highlights and effects
   identify who acts. Last Legend chooses action names and silent basic attacks.
4. Play source effects, such as a caster's magic preparation.
5. Play target effects, such as hit sparks, at the action's impact cues.
6. Present each recipient's actual result: damage reaction pose/animation,
   damage tint and shake, healing tint/aura, or the appropriate miss, block,
   resistance, status or knockout feedback. Colour is not the only result cue.
7. Finish command feedback and release action-owned transient effects.
8. Step back to the default formation position and select the resulting
   resting state, respecting guard, affliction, enhancement and knockout rather than
   unconditionally forcing an idle pose.

Apply the same lifecycle to party and enemy actors, basic attacks, skills,
items and summons. Selection or target preview never starts execution. The
ordered stages may contain authored overlapping tracks; they are not eight
unconditional delays. Multi-target and multi-hit reactions follow the actual
combat result and its cues, not independently repeated action resolution.

Recipient identity is owned by each action's scope, not by its presentation.
Player selection, enemy AI and queued execution now share `BattleTargetPolicy`
for side, alive/dead/any status and one/all/random counts. Execution revalidates
the confirmed recipients without crossing sides or widening one recipient to
all opponents; valid random recipients retain their identities. Explicit item
scopes are preserved, with recovery compatibility only for default-NONE items.
The living-only execution filter, all-opponents fallback and AI self-target
fallback are removed. With no eligible recipient, the turn is consumed without
starting presentation or charging a command cost. Synthetic real-caller tests
cover revival and group healing in both battle engines, terminal/graphical and
normal/reduced modes, including pause, exactly-once impact/cost and cleanup.
Those CPU checks do not replace native visual acceptance.

HP and MP feedback belongs to the actual effect application, not to the net
change across an entire command. The shared skill executor and item action
record clamped resource losses and restorations separately for each recipient,
including the caster when a drain restores them. Command MP cost is excluded
from those effect results. Opposed effects remain visible even when the final
resource value is unchanged; typed HP hit results retain their internal drain,
critical and elemental outcomes. Both battle engines, terminal and graphical
presentations, and reduced motion use this same result contract. The command
runner captures only a result produced by its own resolution, so a reused
action that cannot execute does not replay historical damage, healing or
reactions. Gameplay amounts, scope and cost rules are unchanged.

HP damage feedback shows the full resolved damage, including overkill, rather
than the target's remaining HP. `CombatTargetResult::getResolvedHpDamage()`
sums actual hit loss plus overkill without counting the same resource
measurement twice. It uses measured loss when no typed HP hits exist. The
shared formatter consumes this value for both engines and renderers; it does
not use raw magnitude before defence, Critical, guard or elemental resolution.
Healing and MP feedback remain actual resource changes. Drain, defeat checks
and simulation statistics continue to consume actual HP loss, not overkill.
Queued attack, physical/magic skill, item, drain, repeated-hit and group-action
regressions preserve costs, reaction roles and cleanup in normal/reduced modes.

October 3 combined Engine verification after exact trigger-cell integration:
4,264 tests passed, one skipped, 86,800 assertions; full PHPStan passed.
The targeted selection, AI, command-execution and graphical-presentation run
passed 305 tests with 5,677 assertions. These results include the preserved
local UI work; they are not an isolated clean-commit or non-macOS native run.

State duration and damage ticks belong to the affected battler's own turn end,
including a consumed turn when sleep or another state prevents an action.
They do not tick after somebody else's command or once for the whole round.
Turn-end damage uses the same result/reaction lane without inventing an attack
or moving the battler forward. Damage numbers, knockout and cleanup finish
before victory or defeat resolution, including missing art and reduced motion.
The tick is recorded once before presentation, so a redraw failure or pause
cannot apply it again.

PHP owns sequence timing and exactly-once gameplay resolution at the authored
effect cue. Rendering, dropped frames and unavailable artwork never determine
damage, costs, targeting or completion. Reuse the shared playback session and
existing pacing controls, with named/configurable timings and slot-relative
motion rather than project-specific coordinates or another blocking loop.

Pose roles reference replaceable assets by stable actor identity, not inferred
filenames or display names. Single-pose images are a valid first treatment;
animated poses and layered attachments must fit the same lifecycle. Keep the
battle-art contract separate from the field's 48-pixel character sheets.
Missing optional poses use the existing available battler representation with
diagnostics; they do not cancel the command. Games supply pose choices, palette
and effects while Engine owns reusable sequencing and safe cleanup.
Unregistered non-idle roles are diagnosed once per battler and role instead of
silently looking like finished state artwork. A valid knockout pose is shown
at normal opacity with its authored ground anchor; only the base standing-art
fallback is dimmed. Revival selects the current resting role on the next frame,
without a renderer-owned health or revival state.

Graphical battles omit KO captions and KO result text: the fallen pose identifies
the state. This removal applies to themed and unthemed presentation, normal and
reduced motion, attacks, counters and own-turn state ticks. The shared graphical
feedback projection filters the typed KO role without parsing localized text or
mutating the original results. Terminal KO feedback, damage numbers, gameplay
state, reaction duration and the hold before victory/defeat remain unchanged.

Terminal uses a deliberately simpler presentation: one step forward, an optional
authored callout, small anchored source/target glyph effects and foreground colour,
readable results, then one step back. It does not animate battle character poses
or interpolate their movement. Graphical recoil, shaking effects, fullscreen
flashes, summon title cards and fades are removed from the terminal command
presenter, not from graphical presentation or the shared logical cue lane.
Concurrent terminal pulses cover every distinct caster/target instance in one
foreground-only overlay, not just the first recipient or last segment. The
shared live-buffer read can exclude that overlay during atomic composition;
completed-frame snapshot gates remain intact. Glyph effects are drawn before
the pulse reads its underlay, so they are not replaced by old battler text.
Styled gaps and whole wide glyphs are preserved, unchanged redraws emit no
terminal output, and changing/cancelling the command removes its pulse. Screen
pulses and invisible commands remain suppressed by this simpler presenter.
Reduced motion
suppresses translation, shake and flashing while preserving pose/state changes,
messages, logical cues and outcomes. On failure, interruption or battle exit,
release only the action's visual state and restore surviving battlers' valid
formation/resting state without replaying gameplay. Respect existing pause and
legal-skip policies; presentation does not grant a new right to skip a command.

Acceptance covers both battle engines, party and enemy actions, source/target
effects, damage/healing/miss/KO, multi-hit and multi-target actions, counters,
self-targeting, missing/replaced assets, reduced motion, pause and cleanup.
Verify cue order and exactly-once results through real callers as well as the
visible step/pose/feedback/return sequence. Share editor reference pickers and
source-preserving role bindings; do not require every game to write drawing code.

Andrew approved explicit opt-in counterattacks on October 5. Actor/enemy,
state and learned nonmagic-ability records may declare
`'counterAttack' => ['skill' => 'Catalogue Skill Name']`; null/omitted remains
off. `CounterAttackRule` validates the same project-bound skill catalog used
by runtime and Editor: a battle-usable basic/special action for one living
opponent, without summon or required-weapon conditions. Summon eligibility
comes from that project's authored cutscenes, not a battle-global registry or
the current working directory. No Last Legend counters are enabled by default.

`CounterAttackResolver` uses typed landed physical-damage results and active
combatant identity. Each distinct living, action-capable recipient can respond
once, after the original attacker's complete return. Innate, applied-state and
stable-name-ordered learned-ability rules select the first affordable response.
Life, membership, the granting rule, action blocking and resource affordability
are rechecked before execution and at impact. Both battle engines enqueue the
response through the ordinary command timeline, including poses, results,
reactions and return; response results never create counter chains. A counter
does not consume the responder's normal turn/gauge, clear guarding or tick its
state durations. Cancellation, exceptions and scene exit clear owned response
work. Simulation uses the same resolver and isolated battler clones, preserving
caller HP/MP, stat stages, guarding and live state durations on success/failure.
Synthetic normal/reduced/terminal, multi-hit/target, KO, affordability, invalid
catalog, cancellation and cleanup checks pass. Continuous native counter checks
are complete in normal and reduced motion for both engines, including original
return before response, lethal fallen art and cleanup. No rates or balance
defaults were invented.

### Local Battle Runtime (October 2026)

`ActionExecutionState` starts a `BattleCommandRunner` instead of running a
blocking effect loop. Both Traditional and ATB advance its
`BattleCommandPlayback` from the PHP battle update. `BattleCommandTimeline`
owns advance, announcement, source, target, reaction, return and finish on
one 120 fps cue lane. Effects retain their declared timing authority;
summons retain their cue/frame/end impact policy, title and fade phases.
Effect intervals use the same half-open boundary conversion for their start
and end. At rates that do not divide 120, the first command tick at or after
the authored boundary owns the new frame; adjacent frames cannot overlap or
duplicate a retained entity. Impact and sound cues never fire before that
boundary. Cue durations use their absolute end boundary, not a separately
rounded duration added to a rounded start. Reduced-motion rest inspection uses
the same conversion. All rates from 1 to 120 fps are covered, with actual
48 fps source/target sheet composition, multiple recipients and reduced motion.
Crossed cues execute once even when an update crosses several phases.
Rendering and inspection never resolve combat. Pausing freezes this playhead;
stopping before impact abandons the command without executing it. Presentation
failures are diagnosed separately from gameplay failures.
Scene teardown stops only the engine owned by that scene's battle screen and
disposes its command; an obsolete screen cannot cancel a newer battle.
The command retains the players started by its authored `playSound` cues
until it finishes. Discarding the command stops those players. Normal
completion lets their one-shot tails finish under the Effects bus.

The existing numeric animation record may add `sourceEffect` and `targetEffect`
timeline identities. Skills/items still reference that record by `animationId`.
Timelines are loaded once per battle context from
`Animations/<id>/<id>.timeline.php`. The active presentation owns the source
and target artwork lengths, capture, and authored cue timing. Graphical command
setup no longer loads or waits for a separate Terminal target timeline.
Terminal battles load the Terminal timeline directly. Meaningful legacy cells
remain available when the selected presentation has no authored content.
Explicit target impact cues keep their authored time. Without one, impact uses
the selected target phase's completion boundary. Rendering and preview
inspection never fire gameplay cues or resolve combat.

Animation records may set `targetImpactSeconds` to make the combat resolution
delay shared across presentations. The delay starts at the command's target
phase, independent of the effect frame rate. The phase stays open through that
boundary if the artwork finishes first. The selected artwork keeps its authored
clock and cues. Remove any existing target `effectTiming` or `applyEffect` cue
before assigning the impact to the animation record. Summons keep their own
impact contract. Existing animation records without the field continue to use
the selected effect's cue or end.

Legacy cell-frame records are imported into the shared playhead without
rewriting their source. Timeline-only numeric bindings no longer manufacture an
empty one-frame compatibility delay. Authored blank multi-frame holds, populated
cells and cue-only compatibility records remain. `AnimationPlaybackSession` now delegates traversal to
`EffectPlaybackSession`; its separate accumulation loop is removed. The
one-based compatibility API retains exact consumer-owned frame durations,
including 0.12 seconds, blank frame slots and the final frame's full hold.
Delayed updates still deliver every entered frame to existing cue hosts,
while pause and cancellation use the shared playhead. Blocking preview hosts
remain available, but no longer own a second traversal clock. This is clock
unification, not authored-format retirement. Field glyph/text/image playback
now uses the same session with independent ownership and sound cues, but its
flash/shake/message tracks remain outstanding. The numeric records are not
retired yet. Terminal battle entry now
uses the shared session as described below; graphical entry still needs silent
native acceptance. The previously orphaned explosion has migrated to a shared
timeline, retaining its original source files and remaining unbound to combat.

Battle timelines use the field image-track schema above, with an optional
`anchor => caster|target|screen`. Their default anchor is the source caster or
each target, depending on the stage. Battle loading additionally permits
glyph, text, flash and shake tracks, `cues`, and `effectTiming`. Non-image
keyframes accept `frame`, `duration`, integer cell-offset `position`,
`content`, `assetId`, `color`, `visible`, `zIndex` and `payload`. Cues use
`id`, `frame`, `type` and `payload`; impact timing names `end`, `frame`, or
`cue` with its `cueId`. Field loading continues to refuse gameplay cues.
Overlapping keyframes within a track are refused. Both battle presentations
apply segment depth ordering and `clearBeforeDraw` before drawing.
Named-slot anchors are still future work.

An attached battle image with `depth => subject-front` draws immediately
after its caster or each selected target in battler ground order. Nearer
battler bodies can cover the image. Screen, stage, target-group and detached
images use their existing depth options. The default `front` draws above the
battler layer and `behind` draws below it.

Battle image tracks also accept `attachment => center|head|ground` and
`pivot => ['x' => .5, 'y' => .5]`, both at track level, not per keyframe.
`EffectImageAttachment::cases()` is the shared authoring option inventory.
Omission preserves the image-centre pivot and current artwork-centre attachment.
The pivot is a finite normalized point in the selected sheet cell (0..1 on
each axis), independent of the PNG's current resolution. `ground` attaches
that point to the subject's stable ground pivot, following actual advance,
recoil and shake, rather than the current posed rectangle or its transparency.
`head` uses the top centre of the battler's drawn body (below). Explicit attachment is refused
on screen anchors; the image pivot remains usable there. Mirroring reflects
the pivot too. Viewport boundaries crop source pixels at unchanged density
instead of translating the image away from its attachment.

For an effect that follows a particular point on a pose, add
`attachmentPoints` to that battler pose. Each entry selects the source cell,
names the point and sets normalized coordinates in the full cell:

```php
'attachmentPoints' => [
  ['cell' => 0, 'name' => 'charge', 'point' => ['x' => .24, 'y' => .38]],
  ['cell' => 1, 'name' => 'charge', 'point' => ['x' => .41, 'y' => .36]],
],
```

Use `attachmentPoint => charge` on a battle image track with a caster or
target anchor. Each frame projects the point from the current pose cell
through its drawn placement, scale and mirror. A held or repeated source
cell retains its point. Give any used reduced-motion rest cell its own
point. A visible track whose current cell lacks the name reports a
presentation error and omits that image. The effect's own pivot and
offset still apply. Terminal uses the existing paired glyph or text lane.

An attached battle image track can set `detachFrame` to hold its projected
anchor and facing from that authored frame onward. The command captures the
point before resolving combat on the same tick, including when one update
crosses both cues. Subsequent image cells, offsets and fades stay on the
effect's own timeline. Preview and live playback use the same capture path.
Reduced motion captures from the configured pose rest cell. Cancellation
clears the captured placement with the rest of the command presentation.

A caster image with `detachFrame` can add `flight => ['arrivalFrame' => 24]`.
At release, the command captures a path from the named caster point through
the centres of the selected recipients in targeting order. The image moves at
constant speed along that path until arrival. A wake image with the same release
and arrival frames can set `holdFrame` within that interval. It follows the
flight to that sample, then stays there as its image cells advance. Use multiple
tracks for wake layers held at different positions. In reduced motion, the rest
image holds the arrival or wake sample from release onward. Graphical flight
does not dispatch gameplay cues. Author a separate Terminal glyph or text
lane and use the existing impact cue for resolution.

Declare the drawn direction with `facing => 'east'` or `'west'` on a
directional flight image. The compositor preserves its source aspect ratio
and mirrors it for the current path leg. A renderer with
`canvas_image_rotation` also turns it to the leg's angle around the image
pivot. The heading changes at the recipient waypoints. A held wake retains
the heading of its sampled leg. A rotation at the viewport edge uses the
full crop and a screen-space mask when `canvas_clip_opacity` is available.

To send a shot straight across the screen, set `flight.route` to
`horizontal-exit`. The effect leaves the arena at its release height, toward
the selected side. Use target-anchored flashes and reactions to show who was
hit. Selection order and damage timing stay with the command. Omit `contact`
and `fallback` for this route. Both projectiles and beams support it.

For a piercing shot, set `flight.route => 'straight'`. The release projects
one ray through painted pixels in each selected recipient’s displayed crop,
following the targeting order. Engine traces the current crop, mirror and clip
at release, using the renderer’s whole-degree headings. If the projected
formation has no shared drawable ray, the presentation reports that geometry
and the action still uses its existing combat cue. To give the flight a
horizontal exit instead, set `flight.fallback => 'horizontal-exit'`. The
ray then leaves the arena toward the selected recipients' captured physical
ground extent, at the release height. Self-only or tied columns retain the
subject's formation facing. Party identity and artwork bounds do not choose
the exit. `BattleStraightShot::planRoute()` takes an explicit horizontal
facing and reports the selected path,
whether it used the exit and the order of the supplied recipients.

For a fixed, once-playing graphical target effect, set the optional
`fallbackHitSpacingFrames` to 1 through `fps` authored frames. Declare
one horizontal-exit flight whose arrival owns the impact. A staged sequence
may capture and advance that flight while the cinematic owns the view; the
impact must occur at or after arena restoration. This removes the earlier
requirement to delay release until restoration, so the return can coincide
with the first hit. The live arena stays hidden until its authored return.
When the flight exits,
target-anchored hit tracks, reactions and popups play nearest first using
the captured visible body centres. Equal distances keep the resolved order.
Combat resolves once in its original order. A direct ray keeps one shared
hit. Preview hosts pass the resolved `targetCount` when constructing
`BattleCommandTimeline` so it reserves the same reaction time as live play.

A straight captured image can use `flight.mode => 'beam'`. Declare its rear
`pivot`, `facing`, and `flight.tipX` ahead of that pivot in the source's facing.
The shared route is captured at `detachFrame`. At `arrivalFrame`, one complete
beam spans the measured rear-to-tip reach along that captured ray; its source
proportions, crop, authored flips and glow overhang are preserved. Replacing the
file reads its current cell dimensions. Cells do not resize the captured reach.

Beam mode retains a horizontal-exit ray at contact and during the timeline's
reduced-motion hold. Normal visibility comes from image keyframes; reduced
motion follows the timeline's safe-sample policy. Cancellation and completion
release the drawing. Target selection, contact cues and the single logical
command resolution retain their own clocks. Beam mode has no travel hold,
distance-based flight clock or staggered fallback timing. Omitted mode keeps
ordinary projectile presentation, including its existing travel and fallback
visibility. A renderer unable to rotate or clip an authored beam reports that
capability gap instead of drawing a different ray. Use the independent Terminal
presentation for its glyph/text drawing.

A target effect can author an advancing graphical contact front:

```php
'targetContactSequence' => [
  'firstFrame' => 20, 'lastFrame' => 28, 'direction' => 'west',
  'tracks' => ['splash', 'contact-flash'],
],
```

Use fixed once playback and select graphical target image, flash or shake
tracks. Their keys use the first contact's clock; leave enough sequence length
for the last contact's delay. At `firstFrame`, the shared host captures every
selected body's visible bounds. An east/west front reaches their facing edges
in geometric order across `firstFrame` through `lastFrame`. Equal edges contact
together; one recipient contacts at `firstFrame`. Ground depth and equal names
do not change identity or select additional targets. This capture is independent
of effect-start target-group anchors. A stage must restore before the first
contact.

By default contact tracks use this clock and combat feedback uses its usual
impact. Set `presentResults => true` in the sequence to present each selected
recipient's aggregate result, reaction pose and visible HP change at its
captured contact. The first contact must coincide with the logical impact, and
all contacts must fit before the command returns. This mode and individual
hit feedback cannot share a target effect. Combat still resolves once in its
original order, and Terminal uses its own presentation.

For a shared earlier snapshot, author `targetCaptureFrame` on the graphical
target timeline. It must be within a fixed once-playing sequence and at or
before the first contact. The host captures selected bodies and ground points
once on that frame, even while a cinematic covers the arena. Contact order uses
that snapshot without recapturing at impact. Ground images can use
`anchorLifetime => 'target-capture'` on `target-group` for the whole group or on
`target` for each captured recipient's own ground point. Their keys start at or
after the capture. A planted contact image retains that point through recoil.
Image tracks without that lifetime continue to follow their existing anchors.
A detached release on the capture frame reuses the same
projected poses for route geometry. Ordinary effects and flat/paired summon
sources preserve this field through their shared authoring boundary. Terminal
content has its own source and never requires the graphical snapshot or files.
Omitting the field preserves first-contact capture. Cancellation releases the
snapshot; pure preview sampling does not resolve combat.

The graphical host stores a `BattleEffectAnchorSnapshot` at this same boundary,
with caster ground and the selected group as separate owned data. Playback's
`getCapturedAnchorSnapshot('snapshot')` exposes that context; its
`getCasterGround()` returns a defensive copy. Effect-start captures use their
existing lane key. `getCapturedTargetGroup()` retains its selected-group API.
New host providers use `bindAnchorSnapshotCapture()`; existing target-only
providers retain `bindTargetGroupCapture()` and expose their available group.
The source point adds no recipient identity or outcome. Ground-lane endpoint
selection is available through `getGroundSpanEndpoint()`.

A captured graphical ground image can span that source ground to the farthest
selected ground X, at the group's ground-origin depth. One selected target uses
its actual ground point. Opposite equally far endpoints are ambiguous and
produce a presentation diagnostic. Author a measured rear `pivot` and a distinct
normalized source tip:

```php
'anchor' => 'target-group', 'attachment' => 'ground',
'anchorLifetime' => 'target-capture', 'fit' => 'contain',
'pivot' => ['x' => .9, 'y' => .5],
'groundSpan' => ['tip' => ['x' => .1, 'y' => .5]],
```

Set `anchor => 'target'` on that track to compose one rigid span per captured
recipient, from the same caster ground to that recipient's own ground point.
This variant uses each selected identity and its saved depth. Movement after
capture does not change the endpoints. `target-group` retains the single span
described above. To start at a specific point in the caster's artwork, set
`groundSpan.casterPoint` to a named attachment on the caster's pose cell at
capture. The shared pose projection applies the same current cell, placement
and reflection as the battle image. The snapshot holds the projected point
through later pose changes. An absent declared point is a presentation error
in both preview and playback. Existing spans start at the captured caster
ground when the field is omitted.

A graphical recipient span can reveal toward each contact using
`groundSpan.reveal`. Set `startFrame` on the authored target clock and
before the first contact. Each recipient has its own end frame from the
shared contact schedule. The reveal track has its own keyframes and stays
outside the list of staggered contact tracks. Its keys can make the reveal
visible after `startFrame`, so a cut can open on a partially revealed span.
The target snapshot supplies the contact schedule at capture. The first
contact track and combat impact keep their original clocks.

`featherPixels` sets the optional edge feather in canvas pixels from 0 to
256. `beforeContactOpacity` sets opacity from 0 to 1 during the reveal. Their
defaults are 0 and 1. The shared clip plane passes through the advancing
point with its normal along the captured ground ray. The whole source is
visible at contact. A reduced-motion drawing selected by the existing motion
variants and hold samples uses the full span. Authors can provide dedicated
reduced-motion drawings through those variants. Clip coverage leaves the
image transform and texel positions fixed. A partial reveal requires
`canvas_texture_strip_clip` alongside `canvas_texture_strip`, and preview
reports when the canvas has no clip capability.

The enclosing battle timeline requires fixed once playback and an explicit
`targetCaptureFrame`. Keys begin at or after capture and own visibility and
explicit image flips. Their positions must remain zero. Do not author `cells`,
`span`, `flight`, `detachFrame`, `contactRail`, `attachmentPoint`, `facing` or
`toward` on this track: the two measured endpoints own its projection. The
binding must use scale 1; another scale reports a diagnostic because a uniform
image cannot retain both captured endpoints under an additional size change.

The complete current source cell uses one uniform scale and a rigid rotation,
including its padding and thickness. Two straight, zero-offset texture-strip
knots express the floating-point axis through the existing canvas primitive.
The arena clips the complete image without shrinking it to fit. Generic texture
geometry and composite work limits apply; invalid geometry, missing captured
caster placement, or missing compositing/texture-strip capability produce a
presentation diagnostic. Legacy target-only capture cannot invent a caster
point. These failures preserve the command's single combat resolution. Pause,
reduced-motion sampling, cancellation and completion retain their existing
clocks and cleanup. The Terminal presentation owns its independent glyph lane.

Compilation and compiled array export retain `groundSpan.tip`; the original
source descriptor remains unchanged. Editor open/save and graphical controls
must preserve this field through their shared source-preserving services before
claiming authoring support.

For example, `targetCaptureFrame => 19` with equal first/last contact frames20
captures under the film, then contacts every selected identity simultaneously
at20. Final Game bindings and Editor controls remain separate consumer work.

The contact sequence refuses range/flight clocks and projectile fallback
spacing on the same effect, with an authoring diagnostic.

Set `intervalFrames` instead of `direction` for equal spacing. The captured
caster and selected ground points determine nearest-first order. Selection
order breaks equal distances. For example, first frame 30, last frame 36
and interval 2 give four recipients frames 30, 32, 34 and 36. A smaller
group uses the corresponding prefix. Reserve enough time in the contact
window and its track tail for every supported formation. A larger group
reports a presentation diagnostic and combat keeps its original resolution.

Only the referenced tracks use the per-recipient sample clock. Other tracks,
the command's single impact, actual outcomes, costs and reactions keep their
existing clocks. Terminal content is independently compiled. Reduced motion
uses authored held drawings and clears on each recipient's contact clock,
bounded by the target lane. A timeline without an explicit sampling plan
holds each contact track's first drawing during its real visibility intervals.
Inspection and scrubbing never dispatch damage. Ordinary effects and summons
use this same descriptor. Flat summon source round trips preserve it. Editor
pickers and final Game bindings remain separate consumer work.

A directional straight image can also set `flight.tipX` to a normalized source X along its
pivot row. The rear pivot stays at the release point on the first flight frame.
The tip reaches the final contact at `arrivalFrame`. When space is tight, the
image scales uniformly so the tip still has at least its own reach in which to
travel. This leaves the release pivot, the contact point and the action clock
fixed. Use the same straight
route and arrival timing on separate wake tracks. A wake samples the route at
its own hold frame. Keep contact and combat timing aligned in the action review.

For one selected recipient, set `flight.route => 'cubic'` and supply a
`flight.curve` with `launchProgress`, `launchOffsetY`, `arrivalProgress`,
and `arrivalOffsetY`. The route begins at the named release point and ends
at the selected body's visible centre. The progress values locate the two
controls along the horizontal launch-to-contact span in order, from 0 to 1.
The Y offsets move them from the launch and arrival heights respectively,
as signed fractions of the battle canvas height between −1 and 1. Negative
offsets bend upward. The route is sampled by distance and provides the
flight heading. Keep the existing `arrivalFrame`, hold samples and combat
cues. Inspect actual formations to check clearance and contact.

A graphical battle track with `type => trail` uses a named caster
`attachmentPoint`, `detachFrame` and the same `flight.route` and
`flight.arrivalFrame` as a detached image. The track needs no PNG.
Set `fadeEndFrame` to its exclusive end. The head holds at contact during
the fade. Range timing may move the launch while keeping arrival and fade
end fixed. A rest frame inside the track holds one representative sample.
Terminal effects retain their own tracks and the impact cue stays on the
command clock.

A cubic trail can set `flight.bystanderClearance` to 0–64 logical pixels.
At release the Engine projects the active unselected battlers' visible
bounds. It tests the authored curve against those bounds expanded by the
largest dab radius and the authored clearance. When needed it shifts
both controls vertically by the smallest viable amount within the arena.
The caster point, selected contact, launch and impact frames stay fixed.
If that cubic family has no clear path, the preview reports a diagnostic
and the other effect tracks still play.

The track's `profile` uses logical-pixel `length` and `spacing` for
arc-length sampling. `startRadius` and `endRadius` specify tail and head
radii, interpolated by normalized position raised to `radiusPower`.
`startOpacity`, `endOpacity` and `opacityPower` work the same way.
`fadeLengthRatio` is the fraction of full tail length at the end of the
fade. The `brush` declares `falloff`, `alphaSteps`, `minimumAlpha`,
and ordered colour `bands` with `until` radius fraction and a canvas
colour descriptor. At most 128 dabs are admitted. The graphical preview
takes `coverageDabs: true` when its canvas host supports the operation.
A renderer lacking the optional operation still draws the other battle
effect tracks.

**Moving weapon connection.** A once-playing graphical battle track with
`type => 'tether'` links the caster's current `grip` pose point to the moving
head. An optional `guide` point takes over progressively as the keyframe's
`guideWeight` goes from 0 to 1. `guideGripLift` and `guideHandLift` set the
two vertical offsets on that first span. `guideGripOffset` and
`guideHandOffset` offset those controls toward the selected target, in
logical pixels. A separate track can draw a wake.

Use `head` and `links` PNGs. The head faces east at zero rotation, with
`headPivot` marking its connection point. The link image contains two
equal-width cells, alternated at constant arc-length intervals. Use
`headHeight`, `linkHeight` and `linkSpacing` in logical pixels on the
720-pixel reference canvas. The destination canvas scales all three together.
The effect accepts at most 256 visible link positions per sample.

Each keyframe supplies `frame`, optional `duration`, `x`, `y`,
`targetWeight`, `rotation` and `lift`. Positive X points toward the
selected target. The offsets are measured from the caster's current ground
point at weight 0 and from the selected body's centre at weight 1.
`rotation` is the head's angle in degrees. The main span's two control
points rise by `lift`. `curveFirstProgress` and `curveSecondProgress`
position them along the span in order from 0 to 1, with defaults of one
third and two thirds. Optional `approach` places the final control along
the head heading as a fraction of the span. `depth` selects behind
or front for the head, and `linkDepth` inherits it when omitted. The
head and chain follow the authored curves while crossing behind
bystanders. The head also passes behind its target outside the strike
sample. At impact the head must reach the selected target while clearing
other battlers. `clearance` adds a margin around bodies for those checks.
The head uses rotated visible bounds when PNG pixel inspection is available.

Set `poseClock => 'target'` on a fixed, once-playing target effect to
start the caster pose at target frame 0. Use the same cadence for the pose
and effect, and set `poseSyncFrame` to the pose's synchronization entry.
The default announcement clock remains available for other effects.
Flash-step entry and exit cells keep their movement phases when the main
pose uses the target clock.

A geometry failure is reported through presentation diagnostics. Damage and
status still resolve on the ordinary command clock. Reduced motion holds the
authored rest sample, and Terminal uses its independent effect tracks. The
Editor exposes the same track, pose clock and sample fields through its
graphical effect records and production battle preview.

A windowless capacity probe at Iron Verdict's two review reaches drew 87 and
109 rotated images with two synthetic crops. A later isolated replay used the
15-cell review atlas and an exact technical crop of the flail head, with
synthetic links and head offsets adapted from the proof. At both review
formations the head contacted on frame 88 only, with no detected bystander
overlap. The production Game binding and combined visual review are separate.

A fixed, once-playing graphical target can set `rangeTiming.minDistance`
and a list of `rangeTiming.keys` with `frame` and `at` entries. The command
selects the alternate clock once from the caster-to-target ground separation
as a share of the battle canvas diagonal. It uses the same measurement in
battle and the Editor preview. At or above the threshold, the graphical
tracks and caster's action pose use the alternate clock. Commands without one
projected recipient use the authored clock.

Each key maps an interior authored frame to its interior far-range frame.
The lane boundaries, all cues, explicit impact and every flight arrival
are fixed. The mapping interpolates between keys and must stay strictly
ordered. Start the lane early enough to fit the earliest windup or launch.
Graphical image and tone tracks, and explicitly graphical glyph, flash or
shake tracks, can use this clock. Shared Terminal tracks retain their timing.
A cubic flight may supply `flight.farCurve` with the same control fields as
`curve` to shape the alternate route. Use the same authored arrival cues
and pose sheet for both ranges, and inspect both projected target choices
before integration.

For constant-speed travel, a fixed, once-playing graphical target effect can
set `flightTiming`, with a caster-attached projectile image track ID in
`track` and `speed` in arena widths per second (0.05 to 20). Set the
track's arrival to the effect's impact cue or frame. Author any wake on the
same path and release/arrival frames. At release, the command measures the
captured path. The projectile, wake, arrival effects and combat resolution
use that clock. Windup and the caster's recovery retain their authored pace.
The same timeline drives the Editor's scrubber. Use one of `flightTiming`
or `rangeTiming` per effect. Terminal and graphical capture failure use the
authored command clock.

The target effect can declare `poseSyncFrame` to align the action pose's
existing `impactFrame` playback entry to a particular frame of that effect.
Use this when the key represents release and the effect hits later. The
target effect's cadence maps both times onto the command clock. The existing
`applyEffect` cue or `effectTiming` still owns combat resolution. Recovery
starts at the synchronized pose entry and retains its authored duration.
Omitting `poseSyncFrame` aligns the pose entry to the start of the target
phase, as before. Reduced motion still uses the pose's rest cell.

Battle image tracks can use `anchor => target-group` to draw one image for
the command's exact selected recipients. Current visible bodies and stable
projected ground anchors supply the geometry; equal names remain separate
identities and duplicate references are collected once. Center/head attachment
uses the combined body bounds. Ground attachment uses the midpoint across the
selected ground points at their nearest depth. `BattleEffectTargetGroup`
retains every identity/ground point plus the left/right/far/near envelope for
depth-aware consumers; it never selects targets or resolves combat.

For one area composition covering those recipients, add `span => true`,
`attachment => ground` and `fit => contain`. The image's authored cells define
its minimum size; it grows uniformly to cover the ground-point spread plus the
current visible-body reach around their actual pivots. Aspect ratio, normalized
image pivot, offsets, sheet crop and front/behind layering remain intact.
Different recipient depths remain in the geometry; the image ground origin is
the nearest edge, rather than an invented flat row or the first target.
`span => false` retains fixed image sizing. The span option is refused on
individual, screen and stage tracks or with stretch fit. Viewport clipping
retains source density and the anchored origin. A missing selected ground/body
is a reported presentation failure; combat remains command-owned. Paired
Terminal tracks retain their existing independent content and admission.

For a captured target group, `contactRail => ['left' => .3, 'right' => .7,
'ridgeY' => .45, 'referenceHeight' => .5]` fits a continuous image strip
through the selected bodies. Use `anchorLifetime => 'effect-start'` with
`anchor => 'target-group'` and `attachment => 'ground'`. The four
measurements are normalized coordinates within one source cell. Left and
right bracket the painted contact ridge, ridgeY gives its vertical position,
and referenceHeight is the source fraction used for the fitted thickness.
Use the same registration on cooperating layers to preserve their alignment.
The fit uses the captured bodies through row movement and leaves impact timing
with the command. Renderers with `canvas_texture_strip` draw the bent strip.
Other graphical renderers use the track's existing rigid image presentation,
including its authored `span` when present.

Last Legend's approved blue preparation and green healing sheets use their
ring centres as pivots and `ground` attachment on caster and target respectively.
No art or terminal sequence was changed. Field image tracks now accept the same
finite normalized `pivot` point, with bottom-centre `{x:.5,y:1}` when omitted.
The selected image point meets the target cell's ground anchor after fit/crop,
movement and camera projection. Gameplay cell positions, collision and ground-Y
ordering stay independent of that image point. Field tracks still refuse battle
`attachment` and `facing` semantics. Fractional gameplay cell offsets are not a
substitute for image placement.

Protocol 2 negotiates field sprite pivots through optional `sprite_pivot`.
Supported renderers receive the point with the sprite; older renderers keep
bottom-centre placement with a once-per-session diagnostic for other pivots.
Omitted points retain existing wire data. The GUI's shared image picker edits
the authored point through source-preserving records and undo; field and battle
defaults differ without being written into the source.

Battle sequences may declare `cadence => fixed|battle_phase`, independently
in each presentation variant. Omission means `fixed`: authored fps/defaultSpeed
continues to own timing. `battle_phase` spreads the sequence's `lengthFrames`
over the consumer's source `BattleTurnTimings::actionAnimation` or target
`effectAnimation` budget, honoring defaultSpeed. Battle pacing already applies
the selected battle speed. The existing compatibility floor for a zero budget
is 0.01 seconds for the complete beat, not a new fixed frame rate. This choice
is valid only for battle, once-only playback; field loading and loops refuse it.
Paced source omits `fps`; supplying it is refused because it would introduce a
second, irrelevant timing authority. The compiled nominal rate is internal,
not an authored rate. Fixed source still requires its explicit `fps`.
`EffectCadence::cases()` supplies constrained authoring choices.
`EffectPlaybackTiming::createForBattlePhase` supplies the owning phase budget.
Standalone `EffectPlaybackSession` inspection of a paced sequence must supply
positive `phaseDurationSeconds`; absent timing is refused, not inferred from
fps. Preview speed scales that supplied budget without rewriting the source.
`BattlePacing::fromBattleUiConfig` and `getAnimationPace` share project pacing
resolution with standalone Editor previews without mutating global configuration.
Glyph tracks anchored to `target` default to its centre, preserving legacy
centre offsets without embedding legacy geometry in the new source.

Battle image and glyph tracks may declare `facing => east|west`: the direction
for which their art, glyphs and horizontal offsets were authored. Playback
mirrors a directional track toward each actual recipient using current caster
and recipient ground placement, including command advance, recoil and shake.
The posed-battler presenter supplies those ground anchors explicitly: transparent
padding, asymmetric pose canvases and extended weapons cannot decide facing.
Rectangle-only hosts retain their rectangle-centre placement contract and
bottom-centre ground point. Image attachment is independent of direction;
legacy glyph anchors retain their current artwork head, centre or feet geometry.
Caster-anchored tracks face the first distinct target;
self-targets and coincident horizontal positions preserve authored orientation.
Screen anchors and non-directional track types refuse `facing`. Radial impacts,
healing and other undirected effects omit it. No actor-name or artwork-path
inference is involved. Terminal playback mirrors its small glyph strokes and
offsets, not graphical poses or full-screen flourishes.

A directional track may also declare `toward => recipient|opponents` (track level,
battle only, with `facing`; `EffectFacingTarget::cases()` lists it for authoring).
`recipient`, the default, is the turn described above. `opponents` turns the track
toward the anchored battler's opponents whatever side its caster stands on: a ward
raised in front of its recipient faces that recipient's enemies when an ally casts
it from either side or the battler casts it on itself. Graphical playback resolves
the direction from that subject's ground to the opposing formation's ground extent.
A target group uses its whole ground origin. A detached effect retains the direction
captured at release. Membership selects the opposing participants; it never determines
which side of the canvas they occupy. Terminal retains its established fixed lanes
through `BattleEffectDirection::getOpponentsSign`. A subject without known formation
geometry keeps the authored track orientation.

Battler source drawings retain their existing party-west/troop-east convention.
Their displayed orientation is resolved separately: a stationary active actor faces
the selected ground extent, excluding itself; duplicate selections and selection
order do not change it. Empty, self-only and equal-column selections retain the
opponents-facing direction. Other participants face the opposing ground extent.
A planned route retains its own facing during advance, action and return, including
reduced motion, which suppresses displacement. Mirroring reflects the source around
its physical foot and projects named pose points from that same image. A host without
required image-flip support reports the unsupported formation explicitly.

Battle image keyframes additionally accept boolean `flipX` and `flipY`. These
mirror the selected source cell, not the entire sheet or its destination. The
automatic horizontal mirror combines with the authored `flipX` (two mirrors
cancel), allowing a second slash to reverse the first while both adapt to the
attack direction. Frame order, holds, crop selection and combat cues do not
change. Field tracks currently reject these fields rather than silently
ignoring unsupported transforms. GPUI negotiates `canvas_image_flip` under
protocol v2 with `graphical_canvas`; its bounded image-variant cache preserves
alpha and shares brightness preparation. A backend without that capability
diagnoses and omits only an unsupported mirrored image, retaining the
battlefield, poses, command/result feedback and combat lifecycle.

An effect identity may instead contain only `presentations`, with complete
`terminal` and `graphical` sequences, each using the same schema above. Each
owns its fps, length, rest frame, tracks and presentation cues; sequences are
not nested or merged. The action consumer selects by graphical capability,
not renderer brand. This preserves existing terminal cadence when graphical
art needs a different duration. Compilation caches each selection separately.
An image-only effect without terminal tracks or cues leaves the numeric
terminal presentation in place rather than extending it to the image's length.
The selected sequence still uses the same command lifecycle and resolves
combat once; presentation selection cannot change costs or outcomes.

Tracks may declare `presentation` as `all` (default), `terminal`, or
`graphical`. This survives summon track round trips and common compilation.
Filter before depth/clear composition, not by hiding all glyphs when any image
exists: narrative and unrelated text remain useful independent tracks.
Only terminal-applicable glyph/text tracks replace a numeric terminal fallback.
Images are inherently graphical and unselected PNGs are not dependencies of
terminal compilation. Invalid selected graphical resources remain diagnosed;
authoring validation must check both sequences rather than hiding invalid art.
Image rest validity is sequence-wide: at least one image must cover its rest
frame, while later independent tracks may be dormant. A second slash therefore
does not need fake early frames to satisfy reduced motion.

`Data/Presentation/battle.php` may supply `actorPoses` keyed by stable actor
identity and `enemyPoses` keyed by the existing enemy identity. Each set maps
`idle`, `attack`, `skill`, `magic`, `summon`, `petition`, `item`, `guard`, `damage`, `heal`,
`afflicted`, `enhanced` or `knockout` to a typed `BattlerPose`: asset-relative PNG `asset`,
sheet `columns`/`rows`, ordered `frames`, `fps`, `loop`, `restFrame` and
normalized `pivotX`/`pivotY`, collected in a `BattlePoseSet`. Omitted roles use
the existing available battler art.
Editable projects instead declare `Data/Presentation/battlers.php` as literal
data shared by actors and enemies. `BattlerBindings` validates explicit
identities, base `artwork`, named `poses`, normalized `pivot` values, animated
sheet intent and the same `scale` profiles/reference described below. It
constructs the existing typed values, not a second sizing model. Image paths
are asset-root relative and dimensions are read from current files. Code-owned
and data-owned bindings for one identity, or two scale-reference owners, are
refused instead of silently overriding each other. `BattlePresentationCatalog::load`
combines them; `loadCode` performs the same path/type validation but lets Editor
bind proposed unsaved data before preview/save. Last Legend has moved all eight
actors, fifteen enemies and eighty party roles into this file, with a one-off
value-equivalence check confirming unchanged artwork, pivots, scale and UI.
This mechanical migration does not accept or integrate pending art revisions.
`BattleCommandCatalog::getActionType` is the shared semantic owner used by
command selection and pose playback. An authored summon's linked action selects
`summon`, regardless of its display label. A separately authored `petition`
pose may be stored for a future distinct delayed command; current summon
playback never selects it by renaming Summon or inspecting an actor's name.
No command, capability or unlock is granted by any pose binding.

Use `actionPoses` in a battler's binding to associate a once-playing pose
with the numeric ID of a battle animation. The Editor offers the animation
and image from their project pickers. The association belongs to that
battler, so the same animation can use different sheets for different
battlers and other animations retain their normal role poses. The entry
uses the existing pose fields and requires `loop => false` and an
`impactFrame` playback entry. Flash-step action poses may also set
`guardFrame` to an atlas cell held during both stationary guard phases.
The ordinary resting pose takes over when the command ends or is cancelled.

For a travelling action, `arrivalPoses` associates each angle band with its
main `frames`, registered `reach`, and optional ground `pivot`. The
direction is measured once from the visible Guard centre for Flash Step
(or the resting body centre) to the target's registered strike point. With
no registered point, it uses the approaching edge at the target's visible
mid-height. Angles are in degrees, with forward positive on the horizontal
axis and canvas-up negative on the vertical axis. Each entry supplies
`minAngle` and `maxAngle`; bands are ordered and contiguous from −180 to
+180, including the lower bound and including +180 in the final band.
The same chosen entry supplies the drawn cells, landing reach and recovery
duration. Entry, exit and Guard cells keep their own sequences, and
reduced motion draws the base rest cell. An action uses either angle bands
or the existing `farPose` distance binding.

The command clock aligns that entry with the target effect's `poseSyncFrame`
or the start of the target phase. Entry zero starts the pose at the anchor,
including on the first restored battlefield frame after a source cut-in.
An earlier pose sequence can use a positive impact entry. After the pose's
last playback entry, the battler returns to its normal resting role while
remaining effects finish. The same binding supplies release attachments,
travel reach and the Editor battle preview. Reduced motion samples the pose
rest cell. With a target pose clock, the rest cell holds through command
impact. Interruption and persistent battle reactions take precedence over
the bound pose.

Persistent pose priority is knockout, guard, afflicted, enhanced, then idle.
All harmful states count, including poison that does not block actions, and
negative stat stages count as affliction. Beneficial states and positive stat
stages count as enhancement; mixed harmful/beneficial status stays afflicted.
State definitions may declare `disposition` as `harmful`, `beneficial` or
`neutral`; existing definitions retain their harmful/affliction meaning when
omitted. Names, descriptions and HP formulas are not classifiers. Cures, expiry,
revival and battle cleanup reselect from current combat state without a cached
renderer-owned status. Editor must expose the disposition as a constrained
choice and preserve it in safe round trips.
### Battlefield Condition Badges And Effects

Current state/stat-stage identity stays on each battler. Badge bindings and
geometry belong to the theme in `Data/Presentation/battle.php`; optional animated
effect bindings remain in `config.php`. Neither is another gameplay state
catalog, per-character drawing code or saved artwork. Persistent graphical
condition badges and optional animated effects are independent consumers of
`BattlerConditions::getEntries`; `HasStates` and `HasStatStages` remain the only
gameplay owners. Missing animation must never turn a buff into white field text
or hide its identity, polarity or magnitude.

The battle skin's existing `MenuIconRegistry` accepts dedicated semantic keys:

```php
'status.stat.attack.positive' => 'Icons/attack-up.png',
'status.stat.attack.negative' => 'Icons/attack-down.png',
'status.state.poison' => 'Icons/poison.png',
'status.state.stun' => 'Icons/stun.png',
```

All seven stat identities (`attack`, `defence`, `magicAttack`, `magicDefence`,
`speed`, `grace`, `evasion`) have independent `positive` and `negative` keys.
States use `status.state.<State::id>`, never display names, glyphs or directories;
poison and stun therefore retain their dedicated identity after a rename.
Pending states use the separate `status.state.<State::id>.pending` role.
`BattlerConditions::listStateIconRoles()` supplies both roles for each project
state so the Editor can offer them before an image is bound.
Procedural badges include an up/down arrow (or neutral marker); dedicated
positive/negative artwork owns its own polarity treatment. A readable signed
stage number remains outside every stat icon. State polarity comes from authored
`StateDisposition`, not a name or formula. Stat footers show only the signed
stage (for example `+2` or `-3`), leaving the pictogram to identify the stat.
State artwork has no redundant footer; procedural states retain PSN/STN for
poison/stun, or a compact authored name for other states.
The existing Info action retains full condition names and descriptions.

Icons are optional asset-root-relative bindings. Exact keys are required;
the registry's unrelated `unknown` icon is never used for a known condition.
Current PNG dimensions are contained inside the icon viewport, with no authored
hash, duplicated size, stretched icon or gameplay identity change. Missing or
invalid bound art is diagnosed through shared preflight and replaced by a
procedural pictogram, not accepted as production artwork. Unbound art has a
useful default: distinct sword, shield, wand, ward, boot, sparkle and eye
pictograms, plus poison skull and stun stars, on opaque framed badges. Bound
semantic art is a complete icon, including its own frame and color-independent
polarity symbol; the Engine does not paint a second frame or arrow over it.
Signed magnitude remains visible beneath the artwork, never over its symbol.
Color is supplementary, not the only distinction. Procedural drawing uses
existing canvas background spans, needs no composite capability or raster cache,
and batches primitive fills and footer font lattices to respect the existing
canvas layer budget.

`BattleUiSkin::conditionBadges` defaults to `BattleConditionBadgeStyle(pixelSize: 2,
gap: 4, maxColumns: 3, headGap: 4)`: a restrained 32px-square icon, not a half-width
pictogram slot. Artwork is contained across the full 32px viewport without
extra Engine decoration. The procedural pictogram has a 28px content area
inside its 32px frame, with its polarity marker in the upper corner.
The opaque signed-stage footer sits below the icon in a separate 12px row;
the default stack cell is therefore 32px wide by 44px high. State art needs no
footer, but shares this cell geometry so stacks remain aligned and protected.
Nine concurrent conditions therefore form a compact 3x3 stack, without
shrinking the individual icons to fit.
Footer cells are at least 6px wide and 12px high rather than shrinking the font
along with the procedural pixels. Each tile is 16 logical pixels square at the
configured pixel size; pixel size supports 2..8, gap 0..32, columns 1..8 and head
gap 0..64 pixels.
The project catalogue loads typed PHP objects directly, including the trailing
named `conditionBadges: new BattleConditionBadgeStyle(...)` argument on its
`BattleUiSkin`; it is not an array-only or constructor-only setting. Palette
comes from the skin's existing text/ink/healing/damage/focus roles. Badge groups
build to the right of the reserved overhead cursor slot, then wrap upward at the
configured column limit. They stay attached to the presented combatant instance.
Their actual bounds protect them from notification and feedback overlays.
`BattleHeadAttachmentLayout` reserves every supported cursor motion envelope,
including while selection is absent, before placing badges. Each semantic slot has
a home cell in the head rows; a badge never covers a cursor envelope, another badge
or its own battler, while another battler's body may stand behind it, as battlers
stand behind one another. A badge whose home is taken keeps its last place beside
the head while that stays free and returns home once it frees, so it never drifts
away from its battler. Adding or curing a condition never recenters or renumbers
the remaining badges. Edge fallbacks use the nearest separate free cells.
Insufficient space is an explicit error.

#### One anchor: the drawn body

Every battle overlay attaches to the battler's drawn body: the visible pixels of
the artwork it draws this frame, after crop, scale, mirroring, surface clip and
command advance, recoil or shake. The target cursor, condition badges, target
names, result popups and effect `head`/`center`/`feet` attachments all read it;
`ground` attachment and contact shadows use the ground pivot. Production canvases
carry transparent padding that differs per pose (a crouched afflicted pose leaves
far more empty canvas above the head than idle), so the whole image rectangle is
never an overlay anchor. `PngAssetBounds` reads the visible extent from the current
PNG, keyed by a content hash, so replaced artwork needs no duplicated metadata.
When GD or the pixels are unavailable, overlays fall back to the image rectangle
with a logged diagnostic. Formation clearance diagnostics place the cursor on
the same body. Names and popups take a place beside their own body first, over a
neighbour's body when only that keeps them beside it, and otherwise the nearest
free place, never the first free place found across the field.
These are battlefield badges, not extra icons in the cramped status HUD.

### Show Gameplay Instead Of Narrating It

Andrew's October 13, 2026 direction removes redundant action narration from
Last Legend's presentation: "Even in battle I hate the \"Kaelion uses Attack\"".
This supersedes the previous requirement to announce every command or item
through the message surface. His October 16 clarification retains other games'
customization. The Engine reads authored templates; Last Legend supplies blank
basic attacks and name-only other actions. Blank callouts omit their cue and
reading hold; phase inspection retains a zero-length boundary.
Show source action, target effects, damage/healing and condition changes through
the existing shared presentation in both battle engines. Missing or unclear
feedback is a presentation gap to correct, not permission to substitute prose.

Preserve genuine character dialogue, optional help and inspection, decisions,
confirmations, concise result labels and actionable errors. Terminal and
reduced-motion presentations must likewise show a useful board and outcomes
without compulsory narrative interruptions. Acceptance must verify that removing
the routine narration preserves action identity, timing and visible outcomes,
including group/multi-hit commands and lower-capability presentations. This is
Last Legend's production direction. The Engine's authored-callout contract has
focused automated coverage of both battle engines and graphical/Terminal
presentation, including silence and custom actor/action text.
This does not claim new native playtest coverage or expand the Deckers slice.

### Independent status badges and target cursor

Andrew's October 18 direction gives the head area one owner with separate slots
for the cursor and conditions. This removes centered, count-dependent badge
placement. It supersedes the earlier proposed two centered rows. Selecting or
deselecting a battler preserves its badge positions and spacing; adding or
curing a condition preserves every surviving slot. Gameplay conditions remain
owned by the existing condition model.

`BattleTargetCursor::getPlacementOptions` exposes its complete above/left/right
motion envelopes. The attachment owner reserves them independently of current
selection, so badges cannot conceal the cursor in any supported orientation.
The cursor retains its configured preference and existing edge/modal behavior.
`BattleConditionBadgeStyle::headGap` controls the gap from the head/cursor slot;
cursor size/gap and badge size/spacing remain separate theme settings.

Terminal conditions use the same semantic slot allocator. Their text builds on
one head row to the right, reserving actual terminal cell widths and spacing;
curing another condition does not shift a surviving entry. Terminal placement
uses cells and never consumes graphical pixel settings. There is no new save
state or condition store. Shared layout owns the space allocation and viewport
constraints for every battler. Unrelated list and button navigation conventions
are unchanged.

Acceptance covers selection changes with unchanged conditions, rightward head
rows, stable surviving slots after additions/cures, the full condition set, allies
and enemies, pose/scale changes, multiple targeting commands, compact viewports
and reduced motion. Compare before/after selection bounds to prove the cursor
does not move status icons. Preserve useful Terminal presentation and report
native/platform coverage accurately. Coordinate Game/theme and any Editor/GUI
work through Claude; the shared runtime placement correction belongs to Engine.

Badges project live state on every frame, including reduced-motion and
lower-capability frames. Optional animation gaps, missing variants, failures,
pause-clock phase and pose changes do not control badge visibility. Cure, expiry,
zero-stage reset, KO, revival and reserve replacement use current gameplay and
roster identity; no second status store or renderer-owned expiry timer exists.
KO badges are not drawn and no KO label is restored. Authored artwork remains
separate Art work, not generated or admitted by this Engine implementation.

Optional animation bindings remain:

```php
'ui' => ['battle' => ['conditions' => [
  'states' => ['state-id' => 'state-aura'],
  'interceptions' => ['state-id' => 'state-contact'],
  'statStages' => ['speed' => ['positive' => 'speed-up', 'negative' => 'speed-down']],
]]],
```

State keys are existing authored `State::id` values, independent of display name;
stat keys are `HasStatStages::buffableStats()` and roles are positive/negative.
Effect values use the existing `EffectTimelineLibrary` stable IDs and
`Animations/<id>/<id>.timeline.php` resources. Unknown configuration keys,
invalid groups/roles and unsafe timeline references are refused by the shared
binding boundary. Editor/GUI must select states, stat roles and timelines from
their catalogs, preserve unrelated source and refuse unsupported edits before
writing. This Engine slice does not implement those editors or admit assets.

A condition timeline uses fixed authored fps, `playback => 'loop'`, optional
`loopFrom`, a visible static `restFrame`, and battler-attached image/glyph/text/tone
tracks. Existing target/caster anchors refer to the affected battler, with image
head/center/feet/ground attachments and pivots unchanged. Screen/stage anchors,
flash, shake and all cues (including audio and applyEffect) are rejected for
persistent conditions. This prevents repeated gameplay/audio and flashing at
rest. Multiple conditions compose independently, including clear-before-draw
inside each condition, rather than erasing another condition's layers.

An interception timeline uses the same state IDs and resource references. It is
a fixed, non-looping effect with a visible reduced-motion rest frame and tracks
attached to the target. The intercepted attack carries the consumed state ID
in its resolved target result. The effect starts on that target at the miss,
plays on the command clock, and clears before any queued response starts.
Graphical and Terminal tracks use their own presentation variant. A missing
binding leaves the ordinary miss and counter intact.

An optional `tone` track changes the current battler image's intrinsic
brightness. It retains crop, placement, opacity, clip, mirroring and draw order;
replacing a pose or PNG needs no baked shadow copy. Each keyframe has `frame`,
optional `duration`/`visible`, and an explicit brightness multiplier:

```php
['id' => 'shade', 'type' => 'tone', 'anchor' => 'target', 'presentation' => 'graphical',
 'keyframes' => [['frame' => 0, 'duration' => 24, 'payload' => [
   'brightness' => .15,
 ]]]]
```

Brightness is a finite number in0..1. Tone tracks accept target/caster anchors
and no content, asset, offset or screen fields. They multiply the image's
existing brightness through the shared CanvasImage contract and add no source
assets or raster composite surfaces. Overlapping state/command tones multiply
by stable combatant instance identity. The current condition clock and rest
frame govern sampling; Terminal keeps its authored glyph/text or semantic label.
Removal/interception/expiry/KO follows the real state, including the prepared
counter's inactive-lease cleanup after commands. Presentation never mutates the
lease or cures a state. A backend without canvas_image_tone reports the missing
presentation and keeps the normal image, badges and gameplay.

Separately, composited flashes that use mirrored image-alpha masks require
negotiated canvas_image_alpha_flip plus compositing. The mask carries optional
boolean flipX/flipY within its selected crop; false flags are omitted. A backend
without that capability reports the unsupported mirrored flash and keeps poses,
feedback and gameplay. Intrinsic tone tracks use the existing brightness feature
and preserve mirroring without that extra raster-mask capability.

The field's existing pause-aware pose clock supplies elapsed time. Conditions
join its current loop phase when applied; sampling does not restart a private
clock on application or redraw. Sampling uses
`EffectPlaybackTiming` and bounded modulo arithmetic, not frame-by-frame loop
traversal, restaging or a renderer timer. Reduced motion samples only the authored
rest frame. Removal, expiry, KO and stage reset immediately re-project current
gameplay; no renderer-owned condition cache must be synchronized. Owned discard
releases the field binding without curing persistent gameplay states.

Terminal and graphical variants use the existing `presentations` contract and
compile independently. Terminal never loads an unselected graphical PNG. Omitted
bindings, missing variants or diagnosed invalid art retain useful terminal
state glyph/name or signed stat-stage text. Graphical animation-owned white-text
fallbacks are removed; static semantic badges remain independently visible.
Explicit gaps in an otherwise valid authored loop remain animation gaps, never
badge gaps. No status-panel icon is added. Missing graphical resources are
diagnosed, not treated as completed production art. PNG dimensions/crops are read
through the existing shared asset preflight, not duplicated in state definitions.
Atomic and rapid in-place same-path replacements use the same shared freshness
check: current 24-byte header plus filesystem facts. Colliding inode, encoded
size and second-resolution timestamps cannot retain old dimensions. This
bounded internal cache check is not an authored asset identity or import hash;
compressed-pixel validation remains the native decoder's responsibility.

Info exposes current authored names/descriptions and signed stat stages through
the existing battle selection action. These contracts and the bounded enemy
defeat ceremony are independent of G3; headless API acceptance is not native
visual/audio or production-art acceptance. See
[graphical-battle-g1.md](rendering/graphical-battle-g1.md#battlefield-conditions-and-enemy-defeat).

The catalog's `ui` owns shared canvas dimensions, the party formation and
feedback safe area; each troop enemy's `graphicalPlacement` owns its stage
place, and the arena's ground decides where both stand
([staging](rendering/graphical-battle-g1.md#arena-ground-and-staging)). Arena scenes
own only a display name, background and optional skin. Effects follow the
actual combatant instance, not an arena-side troop override; see the
[formation contract and ownership audit](rendering/graphical-battle-g1.md#troop-owned-graphical-formation).
The catalog may declare one `BattleScale(referenceActorId, referenceHeight,
actors, enemies)`. Identity-keyed `BattlerScale(relativeSize, sourceSpan,
horizontal: false)` profiles express a body unit relative to that reference.
For Last Legend, Kaelion's approved standing body is the unit. Party profiles
use standing height; creatures may use shoulder height, torso length or wingspan.
Formation slots own position, movement space and optional perspective depth,
not the underlying body proportions in reference mode.
The reference remains valid when its actor is absent from the active party.

`sourceSpan` is an authored normalized calibration of that standing/body unit
against the artwork frame's height (or width with `horizontal: true`). It is
not the selected pose's opaque height: weapons, hair, shadows, lying bodies and
transparent padding never automatically redefine anatomy. Rendering reads the
current PNG/cell dimensions and uniformly scales both axes so the calibrated
unit occupies `referenceHeight * relativeSize` canvas units. A resolution-only
replacement therefore needs no copied dimensions, hash or profile update.
Pose frames with a different source composition/density may explicitly declare
`BattlerPose::scaleSpan`; cropped frames may require a span greater than one.
Changing source anatomy still requires an Art correction, not nonuniform scaling.
Artists retain ground pivots and consistent body proportions across poses.

`BattlerSlot::displayScale` defaults to 1.0 and uniformly applies authored
slot depth exactly once after that calibration, preserving the ground point.
The displayed body unit is `referenceHeight * relativeSize * displayScale`.
This belongs to the current slot, not a character profile: reordering the party
or explicitly replacing a frontline member carries the treatment to the new
occupant. Base art, every static/animated pose and formation previews share the
placement path; legacy width/contain placements use the same last depth step.
`placeAtScale` receives pre-slot pixel density. Missing pixels still retain the
unscaled name anchor. Ground-attached effects use the unchanged authored ground
point plus actual movement, never a depth-scaled transparent image edge.
The October 5 front-party-slot treatment is authored as 1.05 in Last Legend;
the Engine does not infer a front slot or bake in that game's 5% choice.

Reference catalogs require a profile for every registered battler and reject
competing `BattlePoseSet::displayWidth` registrations. They do not silently
shrink invalid placements into formation boxes. Catalogs without `scale` retain
legacy base `displayWidth`/contain behavior for compatibility; Last Legend has
removed those individual-width authorities, including empty enemy pose sets.
This same reference contract applies to resting/command roles, animated cells,
base-only degradation, previews and reduced motion. Gameplay, terminal geometry,
target identity and effect timing do not depend on it. Unregistered or unusable optional roles
retain available registered resting/idle artwork, preserving its scale and
pivot, before falling back to base artwork with diagnostics. Damage and heal
may use that resting image with actual-result tint/recoil when reaction art
has not been supplied; afflicted and enhanced are not reaction-art aliases.
Only a true knockout image is shown at full opacity for a defeated actor.
Dimensions and source crops come from the current file, not an art receipt
or frozen production hash. Missing/invalid optional art is diagnosed and
does not alter command outcomes.

Unavailable base pixels have no source calibration. The shared
`BattleFormationLayout::getBasePlacement` receives null and retains only a
1x1 name-fallback anchor; it never scales that anchor against a real image's
body profile or legacy display width. A valid pose-only image still uses its
real profile, or contain/display-width fit in an uncalibrated catalog. Runtime
and Editor preview use this same path. File loss/replacement remains local to
the artwork and does not freeze availability or corrupt combat state.
The name-only footprint stays within the canvas even at an edge anchor;
authored ground coordinates remain unchanged. Selection and queued feedback
use text when pixels are absent, rather than attaching image-based cursors or
focus textures to that one-pixel metadata footprint.

`BattleCanvasLayout` may explicitly supply `battlerArea`, `enemyArea` and
`partyArea`; none is inferred from canvas halves or repurposed from the feedback
region. Party and enemy regions can be authored on either side. Cursor checks
respect both the common field and the battler's side region.
`BattleFormationLayout::getClearanceDiagnostics(assetRoot)` reports member-order
party/enemy diagnostics through shared `BattleFormationClearance`. The check
reads current visible pixel envelopes, respects crops/flips/clips, checks
field/side containment, pairwise overlap and cursor clearance, and never moves,
clamps or resizes artwork. Runtime preparation logs the same diagnostics once
when regions are authored; authoring/validation can expose them before play.
`PngAssetBounds` uses optional GD PNG inspection with a bounded cache invalidated
by current content, not an import-integrity identity gate. Multi-crop consumers use
`getVisibleBoundsForImages()` to group drawings by source asset under one content
snapshot. Uncached cells share one decoded PNG for that asset; it is released
before the next asset, and only compact crop facts remain cached. Travel-envelope
inspection uses this batch path, so a new sheet is decoded once for its cells.
Visible bounds, solid lower-edge facts and replacement checks retain their exact
pixel rules. Missing/corrupt art
and unavailable inspection support are explicit diagnostics, not a falsely
successful pixel check. GD is not a new required runtime dependency; native
decoding remains rendering authority. Regions and warnings are graphical only
and never change terminal geometry, collision, gameplay or saves.

Ordinary target travel uses the standing body and its existing ground footing
for the continuous ground route. Movement-art validation replaces the former
flat union of every Move and Return drawing: `BattleTravelPoseBounds` checks
only the playback entry selected at each displayed 120 Hz route position.
Move uses its authored cadence; a non-looping Return without an impact entry
uses the command's rounded return duration. Repeated holds remain distinct
playback entries, and short fitted trips check the entries actually displayed.
Move entry and Return exit stand at home; Move exit and Return entry stand at
contact. Each transition retains its own visible pixel extent. A later hop
peak therefore does not become the actor's height before take-off.

The adapter reads the current pose's crops, placement, facing and existing
surface/elevation treatment. No artwork size, authored ground coordinate,
strike point, arena, speed or combat outcome changes to make a route pass.
The pure bounds check finds unsafe tick intervals along each straight route
segment and matches them to the pose clock; its work does not grow once per
elapsed command tick on a long trip. A real visibility failure keeps the
structured `outside-arena` result. The current planner chooses its ground
route before this visual guard; it does not search alternative time-dependent
routes after a guard failure. Flash-step's bound-action entry/exit transit
contract remains separate from the ordinary Move/Return roles. Runtime and
Editor inspection share `GraphicalBattlePresentation::planActionTravel`.

`GraphicalBattleEffects` presents current image/glyph/text segments through
retained canvas layers, follows combatant-instance bounds and draws a screen
track once. Translation, recoil and authored shake are bounded and suppressed
under reduced motion. Reduced motion holds the effect's rest frame and keeps
actual-result feedback. Battler flash and damage/healing tints are masked to
the alpha of the current displayed pose and source frame through the shared
`CanvasImageTint` composer. The former rectangular battler washes are removed;
only deliberate full-screen fades/flashes cover the arena. Invisible or missing
battler art never receives a stand-in rectangle. Screen-scope tracks draw once
even when the command has several targets. Current PNG dimensions normalize
the crop, so replacement art does not leave a frozen mask. Tint overlays keep
the pose's motion, clipping and opacity and disappear with the command.
Concurrent flash/reaction tints share one surface across opaque subjects at
the same depth, with each subject's current alpha crop, placement and clip
retained. This removes per-recipient opaque raster allocation, which exceeded
the eight-surface limit in larger multi-target commands. Faded subjects remain
separate so overlapping tint layers preserve group-opacity semantics. Combined
raster and operation budgets still apply unchanged to the complete frame;
overlay protection covers subject bounds, not transparent gaps in the union.
The mandatory graphical-battle compositing requirement is removed. Canvas,
source rectangles and clip/opacity remain required, as do glyph effects for a
skinned UI. Negotiated compositing is optional for battler tints: unsupported
or over-budget tinting is diagnosed and omitted without dropping valid poses,
effect images, result feedback or gameplay. The protocol still refuses
unnegotiated composite packets; screen handoffs retain their own compositing
requirement.
The complete frame checks the shared image/region and canvas collection
budgets, including UI, battlers and effects together. An unusable optional
pose/effect composition is diagnosed and omitted for that frame, retaining
the base battlefield and combat feedback. An invalid base frame still fails
clearly. This is not a total-resident CPU/GPU-memory guarantee.

Terminal battlers and effect/popup anchors share the same presented position:
the fixed advanced slot throughout command execution, then the formation slot
at return. Glyph/text tracks and target foreground-colour pulses inspect the
same lane; image tracks remain graphical-only. Command shake, fullscreen flash,
summon title cards and fades are removed from terminal command drawing. Controls
and the announcement remain visible during summon phases. Standalone legacy
summon preview helpers remain available pending their migration.
The shared `Console::updateFrame` composes partial screen changes atomically,
preserves unrelated cells and overlays, and emits only final differences. Battle
updates, field refreshes and message removal use that boundary so erase/redraw
does not expose a blank battlefield or resend unchanged frames. Sparse graphical
text composition keeps the same partial-update ownership. Action cleanup owns
feedback, message, focus, flash, shake and temporarily hidden graphical controls,
not combat state.

Graphical battle entry's initial resource barrier waits without a deadline behind
the covered outgoing transition. The arena, participant/reserve/action bindings,
contact-effect layers and skin/control owners declare their resources before first
battle composition. Slow preparation does not start combat or consume any command
frames. An explicit resource refusal uses the existing renderer-session error path;
there is no foreground-on-failure entry path or added retry/cancel UI. The shared
command readiness timeout remains a separate policy. Exact master-pixel bounds and
lower-edge facts persist in a disposable user cache; native display-size copies and
device scaling belong to the renderer. The isolated candidate's native integration
and timing qualification remain open.

Terminal battle entry also imports the existing frame-file art into the shared
`EffectPlaybackSession`, retaining its normal 0.2-second duration. The blocking
intro waits, separate frame counter and physical per-frame screen clears are
removed. An owned transition overlay replaces only changed cells; completion
removes that cover and composes the incoming battle atomically. Suspension
pauses the session, resume excludes suspended time, resize redraws the same
frame, and exit/stop releases only the entry's overlay. Reduced motion removes
the intro's stepping and holds the final authored frame until the next update
hands off to combat. No graphical transition treatment is changed by this
compatibility import. Slow updates inspect the current frame rather than
blocking to replay visual frames that have already elapsed.

Headless tests cover real Traditional/ATB callers, party/enemy commands,
pause, pre-impact shutdown, healing/damage, exact high-rate cue boundaries,
multi-target instance identity, source/target/screen image anchors, replaceable
and missing sheets, reduced-motion rest art, audio precedence and invalid
definition boundaries. Actual multi-hit/multi-target skills, misses, knockout
and self-targeted guard commands retain exact costs and typed results. Combined
image/region and text-layer overflow keeps the base frame without repeating
impact. Those original headless checks alone did not establish native pixels,
total-resident resource budgets, complete Editor source-preserving authoring
or Linux/Windows support. They are not the current completion state.
The fixed G2 checklist now records completed native command/effect/counter
sequences, real-scene victory/defeat ordering and source-preserving authoring
checks. Native normal/reduced real-scene runs also show victory/level-up pages
and graphical Game Over; the intermediate defeat message's terminal styling is
a separate shared UI coverage gap. Live Terminal and ordinary walking-triggered
entry observations remain explicit testing limitations, not claimed passes or
an indefinite delivery-blocking loop. Total-resident resource
budgets and non-macOS qualification are not established by those checks.
Andrew's 2 October KO screenshot exposed a missing end-to-end Game pose library,
not a KO-only defect. Andrew has approved all seven standing replacements;
Game now binds all eight approved ten-role sets through explicit actor-role
bindings in the canonical checkout. All 72 action/state poses and eight Idle
images are present; comparison originals remain preserved. Game owns these
bindings, not renderer filename inference. All-role
Engine regressions cover Traditional and ATB action selection, actual stat-stage
changes, harmful/beneficial/neutral states, revival and registered-scale fallback.
The complete macOS headless suite passes 3,993 tests with one skipped (84,165
assertions); static analysis reports no errors. These are not native pixel tests.
Real command regressions inspect separate source art followed by two full target
sheet passes, exact two-hit outcomes, single MP cost and return cleanup in both
battle engines and reduced motion. Compatibility coverage also retains longer
terminal strokes when graphical target art ends earlier, without moving an
explicit impact cue or adding a second resolution.
The current timing/track-focused regressions pass 288 tests / 26,140 assertions.
The shared `EffectPlaybackTiming` now owns authored fps/defaultSpeed pacing for
standalone and command playback, including duration, half-open image boundaries,
cues and terminal fallback sampling. Independent summon transition/title timing
is unchanged. Reduced motion inspects original rest segments even when fast
playback skips that frame, without seeking the cue playhead or moving impact.
Synthetic image and real summon-compiler coverage verifies this parity; ordinary
timeline source playback remains once/loop, not a new speed-authoring schema.
The first-party legacy PNG delivery
uses the established native approval, provenance and image checks, not the
unrelated Game Development Studio catalog-vendoring workflow. No applicable
integrity or authorization gate may be bypassed. Approved effect wiring is now
integrated locally and its normal/reduced native sequence checks are complete;
shared-folder delivery alone was not its acceptance.
The trusted Game pose-preview factory accepts an explicit stable-actor selection
for bounded inspection of an active complete set. Its omitted/null selection
retains the all-eight acceptance gate, and the Engine driver refuses empty,
duplicate, oversized or unacknowledged selections. Game reports the default
all-eight CPU preview passing 3,301 frames in each motion policy: 80 roles,
40 resting views, advance/return, one resolution per inspected command and
unchanged combat baselines. All 377 artwork cases passed before removing
frozen registration-number assertions under Andrew's mutable-content test rule.
Game's broader pose/command/preview coverage passed 542 tests / 59,278 assertions;
its full pose snapshot suite passed 1,778 tests / 849,095 assertions. These results
precede final effect wiring and are not its effect-integrated acceptance run.
Native previews for the complete accepted set have since closed cleanly,
and the fixed checklist records native observation of all 80 roles, 40 resting
views and eight complete attacks. That current static-art acceptance is not a
claim of future animated character artwork or remaining entry/results checks.
The Last Legend graphical integration fixture advertises optional compositing
and checks the remaining mandatory capabilities explicitly. Engine coverage
now exercises real Traditional/ATB scenes with and without compositing in
normal and reduced motion: missing tint support retains the graphical battle,
poses, actual-result feedback and exactly-once outcomes, with a diagnostic.
This corrects the former whole-battle fallback requirement; it does not weaken
the composite protocol gate, screen-handoff requirements or resource budgets.

## Phases

### Phase 0 - Make what exists honest

No new formats; the authored data that already exists starts meaning what it
says.

1. Fire summon cues in battle: pass the cue callback, honor `effectTiming`
   (`end`/`cue`/`frame`), land the gameplay effect at its authored moment.
   Preview and runtime stop disagreeing.
2. Implement flash cues in the terminal (target/screen recolour pulse for
   the authored duration) so the two shipping animations' cues render.
3. Honor reduced motion in both players: skip to the final frame, fire every
   cue in order, apply the effect, no motion.
4. Honor compiled `zIndex` and `clearBeforeDraw` in the terminal summon draw.
5. Cache animation and summon libraries for the battle's lifetime; stop
   re-reading files per action.
6. Add the explicit animation reference to skills and items (engine schema +
   editor picker). Runtime name-based selection has since been removed in
   favor of semantic role defaults; migration diagnostics are not runtime fallback.

#### Phase 0 runtime contract

The live action state now consumes Phase 0 through `BattleCommandRunner` and
the shared command session described above, not through `AnimationPlayer` or
`SummonCutscenePlayer`. The unused protected blocking battle methods
`resolvePresentedAction`, `playActionAnimation`, `playSummonCutscene`,
`displaySummonTitleCard` and `playSummonTransition` are removed. Standalone
preview players remain available and use the shared effect traversal.

`effectTiming.mode` selects exactly one gameplay resolution: `cue` fires when
the named `cueId` is crossed; `frame` (also accepted as `explicit_frame`) fires
at the start of that frame; `end` fires after the last frame and before the
outgoing transition. Frame-zero cues are delivered once. Presentation cues are
separate from combat resolution; `applyEffect` does not override a different
authored timing mode. Render failures, including renderer type errors, are
diagnosed without stopping the logical cue clock or losing the command. The
removed blocking path's renderer-type-error abort policy is not retained in
live combat. Gameplay failures propagate without retry; failing cleanup cannot
replace the original gameplay exception. Missing explicit ids and malformed
optional assets are diagnosed without suppressing gameplay.

Logical command retirement is independent of output success. Normal completion,
cancellation and failures detach playback after Console's atomic frame either
succeeds or rolls back, so rollback cannot resurrect a retired command's flash.
The field releases owned state before any erase writes; cleanup continues through
individual presentation errors. Non-painting overlay removal retires only the
command's overlay without using a failed or handed-back terminal sink. Ordinary
overlay updates retain atomic repaint and rollback. An obsolete command never
clears presentation owned by its replacement.

Reduced motion holds the authored rest frame for the complete effect stage,
while logical cues retain their authored times. A legacy cell import defaults
to its final frame. Flash, shake, translation, summon title and fade motion are
suppressed by the presenter rather than changing combat timing. Fresh action-
state checks exercise cue/frame/end timing in graphical and terminal modes,
rest-frame holds, renderer failure and cleanup: 37 passed / 245 assertions.

Terminal cell-animation flashes now recolour foreground glyphs for
`flashDurationFrames`; coloured background washes, including coloured empty
cells, are removed. The underlying field returns when the pulse ends. The
command presenter additionally omits fullscreen pulses. Standalone legacy
terminal summon segments draw in compiled
`zIndex` order, and `clearBeforeDraw` removes lower queued art before the
current segment draws. Graphical effect drawing remains a later phase; PHP cue
traversal and combat resolution continue even when that presenter draws no
effect art.

Animation and summon definitions, including compiled summon timelines, stay
stable for one battle. The scene releases the battle cache when it stops or
fails to enter; a later battle reads current assets. Editor/default library
instances continue to load live data. Malformed entries are warned about and
skipped individually, so valid neighbouring assets remain usable.

#### Explicit references

`Skill` (including Basic, Magic and Special) and `Item` accept an optional
`animationId: ?int`, identifying the numeric id in `Data/animations.php`.
The Editor's Animation picker displays the name and id, stores the id, and
supports clearing it. Skill Ctrl+G follows the explicit id even after a rename.
Saved inventory instances resolve the current item definition's animation;
the artwork binding is not frozen into a save.

The same bindings accept an optional `animationScale` (0.25 to 4.0, default
1.0): how large the animation's target effect plays, as a multiple of the size
its timeline authors. One timeline serves every grade of a spell; Freeze I and
Blizzard bind the same animation at different scales. The scale applies to the
target lane's image tracks only: cell boxes and cell offsets grow or shrink
together, so each image keeps its pivot on its anchor or ground point. The
caster (source) effect, glyph and text tracks, and the terminal presentation
keep their authored size, because terminal glyphs cannot be resized without
distortion. Records omit the default. The Editor edits it as Effect Scale beside
the Animation picker, and its battle effect preview plays each binding at its
scale. Role-selected attacks play their effect as authored.

A null skill reference uses an explicitly declared semantic animation default,
not its display name. `ActionAnimationResolver::getSupportedRoles()` supplies
the closed role list for validation and Editor selectors: `attack`, `skill`,
`restorative`, `buff`, `debuff`, `attack-unarmed`, and `attack-<type>` for every `WeaponType`.
Both AttackAction and BasicSkill without an explicit id use the actor's current
equipped weapon type, otherwise the actor's authored `attackStyle`, otherwise
`attack-unarmed`. Actor data may declare `attackStyle` as a `WeaponType` or its
string value (case-insensitive); invalid values are rejected with source context.
This describes the character's basic weapon, not an inventory item or a stat
bonus. It is rebuilt from current actor data when loading saves, never serialized
as mutable state. Equipping a different weapon type overrides it; removing that
upgrade restores the base style. Unclassified equipped weapons and non-equipment
creatures use neutral `attack`, not an inferred blade. No class/name inference.
Restorative magic uses the `restorative` role; enhancement (`buff`) and affliction
(`debuff`) magic use their own roles, so an unbound buff no longer borrows the healing
look and an unbound debuff no longer borrows the generic skill strike (removed
October 21, 2026: buff magic previously defaulted to `restorative`, debuff magic to
`skill`). Other skills retain the generic-skill default. Explicit
skill/item ids remain authoritative. Missing or duplicate role bindings are
diagnosed and omit only that effect; they never silently substitute a slash.

Runtime and Editor inspection now share `ActionAnimationResolver::resolveForAction`
and `findEffectBindings`. The latter receives actual candidate commands on the
ordinary animation route and returns their source/target effect bindings; resolved
summons retain their own choreography. No match means unbound, not necessarily
field-only. `AnimationLibrary::createFromAnimations` accepts an explicit snapshot
of unsaved records without reading another running project's assets. Editor
battle-effect previews keep the selected animation's paired effects, action pose,
target policy and pacing, and use the production command's authored-frame mapping
for seek and tab changes. They grant no abilities and execute no combat or audio.

#### Temporary Cinematic Stage (Local G3 Foundation, October 6)

Graphical summons may own a temporary presentation space rather than stretching
an effect around a battler. It is not a map, combatant, target or global camera.
`CinematicStage` validates the space; `CinematicStageFrame` projects all layers
and attachments through one camera; `CinematicStagePresentation` composes retained
images/covers through existing canvas primitives. Production battle and seekable
preview consume the same frame. Claude's local Editor/GUI stage authoring is
implemented; native authoring and battle acceptance remain open.

In a paired timeline, `stage` belongs only to `presentations.graphical`. The
Terminal sequence retains its own timing, glyphs and contact cue and acquires
no graphical assets. A legacy single sequence may contain `stage`; Terminal
does not parse or draw it. New authoring should use the paired shape. The shared
timeline-field schema includes `restFrame`, `presentations` and `stage`, so new
fields are not accidentally written to the definition data file.
Editor consumers read `SummonCutsceneDefinition::PAIRED_TIMELINE_FIELDS` for
the paired wrapper and `CinematicStage::EASINGS` for camera/cover options;
validation and authoring must not maintain competing vocabularies.

Stage fields use one shape each, with defaults only when a field is absent:

| Field | Contract |
| --- | --- |
| `canvas` | Required `{width, height}` integer stage units, each 1..4096. |
| `startFrame`, `restoreFrame` | Required integers with `0 <= startFrame < restoreFrame <= lengthFrames`. Stage replacement covers `[startFrame, restoreFrame)` and must include `restFrame`. Set `restoreFrame` to `lengthFrames` to keep the stage active through the final drawable frame. |
| `background` | Optional `black`, `white` or `#RRGGBB`; absent means black. |
| `subjects` | Optional list, absent means empty, at most 32 records: `{id, position:{x,y}, size:{width,height}, pivot?, attachments?}`. Size is a registered presentation box, not duplicate PNG dimensions. |
| Subject `pivot` | Normalized `{x,y}` in 0..1; absent means `{x:.5,y:1}`. |
| Subject `attachments` | Optional list of at most 32 unique `{id,x,y}` normalized points in that same registered cell; absent means empty. Use existing image-point pickers for ground/chest anchors. |
| `camera` | Required ordered key list, first key at frame 0: `{id, frame, focus:{x,y}, zoom, easing?}`. Zoom is .125..4. |
| `covers` | Optional ordered key list, absent means none: `{id,frame,color,opacity,easing?}`. Opacity is 0..1. Nonempty covers start at frame 0 and end at `lengthFrames-1` with opacity 0. |

Camera/cover lists allow at most 10,000 keys, unique stable IDs and strictly
increasing frames. Optional easing defaults to `linear`; `hold` and `smoothstep`
are also supported. The outgoing key owns interpolation. Cover color changes at
the next key; opacity interpolates. Points in stage units are finite numbers in
-32768..32768; presentation sizes are 1..4096. Explicit null is not absence.

Stage image tracks reuse `asset`, `sheet`, `fit`, normalized `pivot`, flips and
keyframe crops. Set `anchor: stage` and a `placement` map. Placement has optional
`position:{x,y}` (absent means zero offset), `subject` and `attachment` references,
and `size:{width,height}`. Without a subject, size is required; with one, absent
size inherits its registered box. An attachment requires its subject. References
must use selectors, not typed names. Named points remain stable across body poses.
Track `zIndex` defaults to 0 and is bounded to -500..500. Keyframe `position`
defaults to zero and means stage-unit offset; `opacity` defaults to 1. Ordinary
battler `cells`, `attachment` and `facing` are not stage geometry. The image pivot
retains its existing absent center default. Read current PNG dimensions at draw
time; replacing supported art does not change stage identity or require hashes.

The existing sequence `restFrame` is also the reduced-motion stage view, not a
second frame setting. For summons its absent default remains the final sequence
frame; stage authors must select a rest frame inside the active interval with
image coverage. Reduced motion holds that view and its camera, suppresses covers,
and restores at the same logical boundary. The stage requires fixed cadence.

Stage covers replace the legacy summon-in/title/out presentation phases for
stage-owned summons only; ordinary summons keep them. Nonzero legacy transitions
with stage covers are rejected as conflicting ownership, not silently ignored.
On restoration the original arena, formation and current battler state return;
foreground image tracks may continue for their independently authored duration
over that live arena, and the white cover can continue fading. This permits a
cut from a close cinematic view to side-profile battle at release without
baking the current arena/enemies into artwork or erasing the beam on the cut.
End the scenery track at restoration, author the release view and camera for
that shot, and retain only the intended foreground layers. Reduced motion
returns directly to the arena without those continuing stage layers.
Combat resolves once at its authored cue,
but graphical damage/reaction feedback starts after the target sequence clears.
Terminal feedback keeps its own ordinary cue timing. Cleanup/cancellation release
the stage without mutating the world camera or replaying combat. Notifications
retain their higher application-owned priority above stage images and covers.

#### Caller-Owned Rest Stages (Local G4 Foundation, October 7)

`EffectTimelineLibrary::loadStage` and `compileStage` admit standalone graphical
stages independently of battle/summon profiles. They require fixed, once-only
playback, stage-image tracks, no cues and a safe reduced-motion rest frame.
Standalone cover-only stages may have an empty track list. Field/battle image
admission retains its existing nonempty-track rule. Image-bearing stages still
require image content at their reduced-motion rest frame.
`CinematicStageSession` takes an explicit asset root and consumer duration;
`advanceTo` accepts monotonic elapsed time, while `getCanvas` is read-only.
Backward preview seek requires a fresh session or pure stage projection.

An explicit `stage.background => null` makes the stage an overlay on the current
scene. Omission retains its existing opaque black background. Authored cover
keys still own colour, opacity and the transparent final frame; reduced motion
retains its existing cover suppression. Cover-only overlays allocate a shared
one-pixel composite fill and need no generated image or duplicate field canvas.

The shared field command `play_stage` selects a `stage_timeline` and explicit
nonnegative `seconds`. It runs cooperatively in sequence/parallel lanes and
releases only its own session. Zero seconds completes immediately. Terminal
keeps the same authored duration without inspecting graphical artwork. Active
map/generation cleanup cancels the owned graphical session. Editors use the
existing stage timeline selector, preserve explicit null backgrounds and permit
cover-only sources through the shared validator. Audio and gameplay stay in
the surrounding ordinary commands; standalone stages carry no cues.

An inn may select a stable timeline ID through `InnOffer::presentation`; absent
or null uses the optional `graphics.inn.presentation` project setting. The
shared asset picker must select references, not infer filenames or duplicate
artwork metadata. Timelines remain `Animations/<id>/<id>.timeline.php`.

`PartyStageSelection` also admits a project-owned descriptor with a required,
explicit treatment. The shared project default can serve every inn:

```php
// Intentional single-leader shot, not a complete-party montage.
['treatment' => 'leader', 'leaders' => [
  'actor-id' => 'leader-rest-stage',
  'another-actor-id' => 'another-leader-rest-stage',
]]

// Optional exact-membership scenes, only for the compositions actually authored.
['treatment' => 'party', 'parties' => [
  ['actors' => ['actor-id', 'another-actor-id'], 'timeline' => 'pair-rest-stage'],
]]
```

The API is `new PartyStageSelection(string $treatment, array $leaders = [],
array $parties = [])`, `fromArray(array): self`, `toArray(): array` and
`selectTimeline(Party): ?string`; constants `LEADER` and `PARTY` name the two
treatments. `toArray` returns `treatment`, `leaders` and `parties`, with the
unused binding collection empty. `getTimelineIds(): list<string>` enumerates all
distinct bound stage identities without a live party for reference validation.
`InnOffer::fromData` accepts these descriptors
or the readonly selection object, as does `InnRestPresentation` for the project
default. Unknown keys/treatments, mixed nonempty binding sets, invalid IDs,
repeated actors/compositions and oversized collections are refused. Collections
are bounded to 1024 leaders, compositions and actors per composition.

Only current `Party::leader->actorId` selects a leader shot. Exact scenes match
the entire current `Party::members` set, including reserves, independent of
ordering, battle slots, display names or artwork. No bound leader/exact lineup
means no optional stage with a diagnostic; it never substitutes a different
guest. Removed from the interrupted draft: implicit exact-party-to-leader
fallback. Leader treatment must be an intentional Game-authored choice. It
requires only per-actor shots, not a combinatorial scene library. Exact scenes
are optional explicitly authored compositions, not a requirement to cover every
possible lineup. Game owns all timeline, subject/role and art bindings and must
depict only the selected leader or declared party. Legacy string references
retain their previous caller-selected stage semantics, without inferred guests.

Selection refreshes against the actual party during the rest. A changed lineup
or leader replaces only this rest's handle and seeks to the current elapsed
time on the same full caller duration. Reordering an exact lineup retains its
handle. Unavailable selections can acquire a later valid binding; a missing
timeline is attempted once per selected identity, without per-frame retries or
repeated warnings. Monotonic finite progress is enforced even during graphical
absence. Cleanup goes through the originating presentation manager once per
owned handle, preserves sibling stages/covers and never restarts gameplay time.

The generic `inn` command declares optional `presentation` through
`ScriptCommandReference::STAGE_TIMELINE` (`stage_timeline`). Project commands
can reuse the same resource kind without acquiring summon semantics. Editor's
Sleep-event and project-default pickers admit stage timelines, preserve an
unset key's absence and support clear/undo/source round trips. The corresponding
script-command reference-category mapping and actual Game artwork binding remain
outstanding; the Engine declaration requires no release before local integration.

The registered `inn` command and any project-declared `STAGE_TIMELINE` reference
accept the same descriptor through shared `ScriptCommandField` validation, as
well as scalar/null values and the validated selection object. Invalid
descriptors report the command field path; other resource reference kinds retain
their existing scalar validation. Nested cinematic commands use that same
contract. No gameplay or Terminal behavior is introduced by reference validation.

Structured authoring is a separate, outstanding contract. Existing Editor config
validation and scalar reference paths do not safely author descriptors;
configuration leaf flattening
must not turn actor/timeline bindings into ordinary text or allow a scalar edit
to overwrite a descriptor. The Editor owner must preserve the source structure,
validate through `PartyStageSelection`, enumerate `leaders` values and
`parties[].timeline` as stage references and `parties[].actors` as actor references,
and use shared resource pickers with clear/undo/source round trips. Unsupported
source edits must be refused before writing, not flattened. Richer authoring
belongs to the GUI; no graphical TUI controls are required. Runtime support and
DTO round trips are not claims that those Editor capabilities are complete.

`InnStay` owns payment, recovery, audio, wake and the existing five Terminal Z
beats. Its waiting callbacks advance the graphical stage over exactly that
existing rest duration; a blocked gameplay update cannot freeze it. The
presentation manager owns independent handles and composes them through the
existing overlay path. Releasing one rest preserves sibling stages and parent
covers. Transfer, same-map teardown or shutdown invalidates the originating
handle and prevents stale recovery/wake. Removed behavior: interrupted stays no
longer restore originating music over the destination scene. Already accepted
payment remains debited; interruption does not report a completed recovery.
Invalid optional assets/capabilities retain Terminal presentation with diagnostics.

Earlier foundation receipts were 44 inn tests / 523 assertions, 875 related
regressions / 136,789 assertions and 90 optional-command/lifecycle tests / 615
assertions. After explicit party treatment and registered-union implementation,
the focused selection, inn, sleep/scene audio, stage and command-registry run
passes 233 tests / 1,442 assertions; focused changed-source PHPStan at level 2
reports no errors. All fixtures/analysis data are on secondary-drive scratch.
The whole-Engine 6,538 / 440,122 receipt predates these edits and was not rerun.
These checks are not Editor source-round-trip completion, artwork acceptance,
native visual proof or Linux/WSLg validation. Sleep proposals remain unadmitted
until approval is established.

The compiler version is 3. Invalid optional artwork/capability failures produce
diagnostics while preserving gameplay; they are not claims that the cinematic
was shown. Path-specific validation identifies stable subject/camera/cover rows
and image-placement/keyframe fields for the existing Editor record panes.
Paired and flat summon sequences both normalize glyph positions and cues
through the existing summon DTOs before shared compilation; separating a source
preserves its authored `[x,y]` positions without an Editor-side rewrite. Only
the selected sequence is normalized/validated, so the Terminal path never
parses an unselected graphical image sequence.
Typed image-keyframe reads and construction no longer truncate fractional
stage offsets or drop opacity/atlas-flip fields. `fromImageArray` preserves
image values, while the legacy glyph/text `fromArray` keeps integer cell
normalization. Tracks initialize image storage before adding typed frames;
raw source remains uncoerced until shared validation. Synthetic read/edit/add
checks include zero, partial and full opacity and compile through the stage
boundary. A read-only round trip of Art's proposed D'jin sequence also produces
identical runtime segments, defaults and cues without admitting any assets.

October 6 actual-engine checks cover staged summons in Traditional and ATB,
Graphical and Terminal, normal and reduced motion, and lethal/nonlethal casts.
A lethal outcome does not end execution before the restoration, whiteout and
recipient-feedback intervals finish. Graphical feedback begins after the
sequence clears; the Terminal sequence retains its independent contact timing
without a PNG. Pause freezes the presentation before contact. Interruption
before contact spends nothing; interruption afterward preserves completed
combat without replaying costs, damage or pending feedback. These are headless
production-engine checks, not native D'jin motion acceptance. The queued-command
suite passes 150 tests / 3,039 assertions. A fresh full Engine Unit run covering
these cases and the latest stage/parser/vocabulary/image-record changes passes
5,940 tests / 390,822 assertions with one existing skip. The four focused
summon/stage/real-engine suites pass 239 tests / 3,325 assertions; scoped source
static analysis is clean.

Command ownership is independent of the skill catalogue and artwork. Actor
and enemy definitions may select `attackSkill` by catalogue reference: it must
be a battle-usable `BasicSkill`. The actor's current definition owns that
inherent attack, including after restoring an old save; it is not mutable save
data. Absence uses the Engine's built-in `AttackAction`, not an arbitrary
catalogue entry or a name-based guess. `Battle\InherentAttack` builds that
action for every path that makes a battler simply attack: an enemy with no
usable action pattern, and the battle simulator and its previews. Additional attacks must be learned BasicSkills.
The Skill menu contains only learned, battle-usable special abilities; summon
actions stay in Summon/Petition, and spells in Magic. Defining a skill never
grants it to actors. Enemy action patterns and explicit sandbox loadouts retain
their own grants. The old all-catalogue Attack and empty-book Skill grants have
been removed for both terminal and graphical battle menus.

Last Legend removes the universal Blade Slash id from generic Attack. It binds
sword, dagger and axe attacks to id 3 Blade Slash; staff, flail, glove, unarmed,
neutral attack and generic skill to id 1 PhysicalImpact; restorative to id 2.
The blade's two presentations declare west-facing source art. Dual Slash has
two independently timed strokes; the second graphical stroke reverses the
first with `flipX`, matching the existing crossing terminal strokes. Enemy
Burn explicitly uses its existing fire effect, not a physical attack default.
Unused thrust, ranged, lash, claw and wand weapon roles remain unbound art
gaps, not aliases to the sword. No formulas, hit counts or availability change.
This is default presentation, not inference of a specific named attack's art;
Last Legend explicitly binds battle-capable named skills and effect-bearing
restorative items to distinct shared glyph timelines. These
separate single and dual strokes, magic preparation, magic burst, Burn and
healing. They do not change action formulas, hit counts, costs or availability.
Andrew has accepted BladeSlash, PhysicalImpact, MagicPreparation, Burn,
Healing and the separately reviewed MagicBurst target-impact sheet. All six
are locally integrated into independent graphical sequences, retaining original
terminal cadence. Game reports 73 effect tests / 4,475 assertions and full
`test:ci` at 1,807 passed / 852,747 assertions (battle simulations excluded),
with lint of 443 files and validation at zero errors / 30 existing warnings.
Silent native acceptance remains G2 work; these CPU checks are not a claim
that the final artwork has been reviewed in the native runtime.

October 3 acceptance checks against live Engine `5cdaf1f`: the full Engine
suite passed 4,167 tests with one skip and 84,998 assertions; full PHPStan
passed. Disposable production-presenter previews exercised all eight actors'
80 role views, 40 resting views and eight exactly-once inspection sequences,
returning to formation in normal and reduced-motion modes. Both silent macOS
native runs closed cleanly, with 745 and 602 presented acknowledgements.
The six-effect normal native run covered 80 image-frame views and closed with
680 presented acknowledgements; the reduced-motion native run held nine authored
rest segments and closed with 387 presented acknowledgements. Both CPU modes
also passed. These fixtures count presentation beats, not real combat
outcomes. Acknowledgements are not visual or timing acceptance: the inspection
tool selected an existing Game window rather than the separate preview. No
user session was closed or altered to obtain a screenshot. Native visual
acceptance, actual encounter acceptance and non-macOS platforms remain open.

After exact trigger-cell integration and the shared targeting correction,
the October 3 Game CI run after the Home fixture correction has 1,841 passes
and one failure across 1,842 tests, with 833,992 assertions, excluding battle
simulations. The
reachability failure reports three inaccessible NPCs in Apthia's Garden Route
Control, Happyville's inn and its shop. Do not weaken reachability to hide
these; the counter/service decision remains with Andrew. The two Home tests
now use frozen historical-save fixtures and current-content invariants, not
immutable live-content fingerprints or fixed transfer coordinates. No current
map was reverted to satisfy them.
The prior validation run reported zero errors and 45 warnings; validation was
not rerun for this CI result. These results supersede the earlier Game totals
above, not the accepted-art review.

After direction-aware weapon bindings, the October 3 Engine suite passed
4,284 tests with one skip and 86,934 assertions, with PHPStan clean. GPUI's
headless macOS suite passed 196 tests with four existing ignored native/platform
checks. Full Game CI passed 1,846 of 1,847 tests (834,029 assertions); the sole
failure remains the three unreachable NPCs above, with no new warnings.
Synthetic checks cover every weapon role, explicit skill overrides, missing
role diagnostics, independently oriented recipients, two complete strokes,
reduced-motion rest, exactly-once resolution and retained flip replacement.
The verified local native package is installed with its predecessor backed up
by the normal Console installer. Both CPU effect inspections pass, covering
80 image-frame views normally and nine reduced-motion rest segments. A silent
normal macOS native inspection closed cleanly with 696 presented acknowledgements;
the reduced-motion inspection closed cleanly with 438. Both verified muted
music/SFX, presentation cleanup and unchanged isolated combat state.
The Mac was locked, preventing visual inspection; acknowledgements still are
not native visual acceptance, actual encounter acceptance or non-macOS coverage.

The queued-command regression pass exercises the actual Traditional and
ATB action states with disposable authored resources, rather than manually
changing HP in an inspection callback. Its 128 combinations cover sword,
staff, flail, glove, unarmed and an explicitly bound double slash overriding
the weapon default, plus enemy neutral-default and explicit double-slash
commands; both attack directions; terminal/graphical presentation;
and normal/reduced motion. Source and target tracks, directional crops/glyphs,
both visible strokes in normal motion, pause before impact, actual one/two-hit
damage, one MP charge, reaction and return/cleanup all pass. The six-file
regression group passes 348 tests with 85,339 assertions and no warnings.
The updated full Engine suite, including base-attack-style regressions, passes
4,468 tests with one existing skip and 174,833 assertions, using CI's 1 GB PHP
memory limit; full PHPStan passes (single-process mode where sandbox loopback
prevents worker startup).
This follows correction of a nondeterministic critical-hit test and an existing expectation of the
old rounded legacy duration; neither test was removed or renamed. Subsequent
shared Party/Troop fixture extraction passes the targeting/preview group with
179 tests and 87,855 assertions. The earlier local run at 128 MB exhausted its
memory allowance and is not counted as a pass.
This strengthens real-caller CPU evidence; it does not replace a native
visual playtest of an actual encounter or complete Editor authoring. The
native preview driver now queues real commands through both production
engines, with an owned cleanup callback that restores fixture state and fails
the driver on cleanup failure. Its supplied Party/Troop seam lets Game test
current actors, equipment, commands and troop formation without duplicating
combat setup or manually simulating results. The Game-owned actual-content
fixture can be inspected through `tools/gpui-battle-preview.php --inspect`.
Inspection starts paused; stdin accepts `play`, `pause`, `step SECONDS` and
`quit`. The configured simulation duration is still bounded to 1..60 seconds;
the owned native window also accepts Space to play/pause, Right to step one
second, Down to step one tenth of a second, and Escape to quit unsuccessfully.
These are developer-inspector controls, not gameplay bindings. They use the
same PHP-owned clock and allow native observation without stdin round trips.
Inspection has a separate thirty-minute wall limit and owns window cleanup.
Steps traverse every simulation frame, while paused redraws retain the existing
canvas without calling the fixture again. Only reaching the full configured
duration runs verification; quit, incomplete closed input and wall expiry are
failures, not acceptance. This test-driver clock does not change battle timing
or move gameplay into rendering. Held native pixels prove the inspected states,
not uninterrupted animation cadence. The Game-owned actual-content
fixture is now ready and independently verified on CPU: twelve queued
commands cover both engines, weapon attack, an MP skill, offensive magic,
enemy attack/party knockout, inventory-backed revival and healing. That initial
fixture manually equipped a starter sword; it did not test the empty upgrade
slots of the normal new-game party. The October 3 slash report exposed the
missing distinction between a character's basic weapon and stat-bearing
equipment. The shared actor-owned `attackStyle` contract above removes the
assumption that an empty upgrade slot always means unarmed. Game now authors
the four established base styles without granting items or bonuses. Read-only
loading of both a new game and the latest autosave confirms sword/dagger
slash and staff/flail impact selection, with empty equipment preserved. The
Game-owned queued fixture now removes its artificial sword loadout in the
Traditional case and tests a different-type equipped override in ATB. Both
normal and reduced-motion CPU runs pass all twelve commands in 54.58 seconds;
the Game binding, equipment/save and acceptance regressions pass 109 tests
with 27,550 assertions. Menu command data and an
authored graphical troop supply the data; combat outcomes are never simulated
by the preview. Costs, actual outcomes, effect assets, reaction roles, return
and cleanup passed in the initial fixture. A fully muted 60-second macOS native run completed the same
commands and closed cleanly, but the locked Mac prevented pixel inspection.
No user game, save, audio preference or lock setting was changed. This is
real-command verification, not native visual acceptance or a complete campaign
encounter playtest. Game reports 1,855 CI passes and the same one reachability
failure; its three new acceptance tests pass. Battle simulations remain excluded.

Fresh October 3 checks after the blocking-path removal and equipment type-icon
changes: full live Engine suite 4,538 passed / one skipped / 176,247 assertions;
full Engine static analysis reports no errors. Both normal and reduced-motion
current-content CPU previews verify
all twelve queued commands; the reduced run completes them in 54.58 seconds.
The normal muted 60-second macOS native run closes cleanly with the same command
verification, but selecting its exact preview app timed out after bundle-id
selection found multiple installed copies. No pixels were inspected in that run,
and no further acknowledgement-only launches were repeated. No test window is
left open; no game settings or saves were written. Native visual and ordinary
encounter acceptance, non-macOS qualification and authored-format retirement
remain outstanding.

The shared weapon-role API is committed locally as `bf2f0d6` under Andrew's
scoped approval. Editor's role picker is integrated on local develop
`27703f6`. Its standalone effect timeline authoring, including sequence
preservation and directional preview, is integrated on local Editor develop
`9fd749f` against the committed Engine contract. Claude reports 1,433 Editor
tests passed, 55 skipped and clean static analysis. Andrew approved the
second scoped local-only commit on October 3: "Regarding the two decisions,
both recommended steps are approved." The eight-file compiler/direction/canvas-
flip contract and its tests are committed on Engine develop as `7db56dc`;
51 focused tests pass. Untyped orientation payloads are no longer accepted:
facing belongs to the typed track and image flips to typed keyframes. That
one-time commit approval is consumed; it does not authorize committing other
G2 work. Nothing is pushed or published.
The actor base-attack-style contract remains uncommitted in the live Engine.
Claude's source-preserving Actor Attack Style selector (`b17aaaf`) is now
integrated on local Editor develop `ab2dd9c`, together with the equipment
type-icon schema. It does not wait on an Engine commit or release. Attack Style
is an optional actor field, not graphical authoring in the TUI; equipment
permissions and gameplay values remain independent. Equipment-specific icons
are no longer editable in the database: weapons/armor retain their old icon as
read-only legacy data and consumables retain editable icons. Read-only rows
keep their field key so GUI identity consumers can still name them; edit
services still refuse writes. Claude reports 1,447 Editor tests passed and 55
skipped against the live Engine, with no attack-style, icon or shadow validation
issue and no Game writes. The coordinator verified those integrated commits
and a clean Editor checkout; this is not a native Editor playtest or permission
to publish.
On resumption at 08:55 CAT, the Mac was available again, but the inspection
tool selected Andrew's running Last Legend battle rather than a separate
preview. A read-only screenshot visibly confirms the current three active
party standing replacements and their ground shadows in that battle. It does
not verify other poses, command effects or the complete sequence. No controls
were pressed and no user game session was closed or changed. The separate
silent previews have already closed themselves; their remaining visual check
requires the inspection tool to select the preview instead of the user game.

Art's source shadow audit inspected all 112 current battle PNGs at registered
display size, or an explicitly labelled reference size for unbound art. It
replaced 97 locally: all 80 party role images, Aeryn's Victory image and 16
enemy images. The other 15 retain readable existing shadows. The weak party
source shadow layer was retuned and recomposited once under the same body;
KO contact shadows were registered to the lying figure rather than its weapon.
Originals and editable shadow layers are preserved in Game's existing shared
`Graphics/Comparison/BattleShadowAudit-20261003/` tree. No bindings, pivots,
canvas dimensions, maps or gameplay changed, and rejected historical costumes
were not restored. Four glyph-only summons have no graphical battler raster
to audit. The coordinator verified all 112 current PNG dimensions and delivery
receipts, all 97 preserved originals, and the production-presenter CPU fixture's
80 role views, 40 resting views and eight exactly-once inspection sequences
after replacement. These are source/raster and CPU checks, not native visual
acceptance of the revised shadows. The corrected art remains uncommitted.

Andrew watched the October 3 muted queued-command native run and surfaced
inconsistent battler proportions, so visual acceptance remains open. On his
explicit approval, the existing Art producer audited 112 current battle PNGs,
preserving accepted designs, opaque chest coverage and the repaired shadows.
Game's catalog carries provisional per-identity display widths for all eight
bound actors and twelve bound creature/human-enemy source identities. These
offline Art proposals were applied before native visual acceptance; they are
not accepted canonical heights or proof of consistent party anatomy. Andrew's
October 3 screenshots showed tiny bats and inconsistent party poses. The
coordinator removed Regular Bat's erroneous 65px whole-image override,
restoring authored encounter containment sizing without changing formations.
Art rechecked all 80 party roles: Kaelion KO has an approximately 20% longer
collar-to-belt proxy than Idle but nearly the same facial scale. Its body volume
cannot be faithfully corrected by a verified uniform resize. Attack's compact
lunge is not evidence of an independent renderer scale change. The new
technical package supplies evidence, preserved originals and zero ready
replacements; its 0.90 KO diagnostic must not enter runtime. Andrew clarified
on October 4 that his existing instructions already authorize source-proportion
corrections, including repaint where uniform resizing is insufficient. The
coordinator's repeated permission request was unnecessary and is withdrawn.
The existing Art owner is producing the needed party corrections using each
approved Idle as authority, without costume/weapon/identity redesign, starting
with Kaelion KO. Replacements and comparisons are not yet delivered.
Equal renderer pixel scale cannot repair inconsistent source anatomy, and
uniform resizing must not disguise incompatible anatomical ratios. The initial
package supplied one correction, Aeryn's skill pose: uniform 0.85 scaling around
its existing ground pivot, including its repaired shadow. The other 111 PNGs
were unchanged; before-images and receipts are preserved in the Art package.
Regular Bat's pivot now uses its projected ground shadow instead of its flying
body. No troop formation or terminal geometry was changed. Unbound creature
size proposals were not added to encounters. Aeryn's unbound Victory image
has conflicting face/torso proportions and a low neckline inconsistent with
Andrew's coverage rule. It is rejected design material, not costume authority,
and needs a separate author-directed correction using her covered Idle design;
it is not one of the ten current runtime roles. Andrew authorized the separate
corrective proposal on October 3: "Yes, produce the corrected proposal".
Art delivered an inspected 800x800 transparent corrective proposal, with
same-source-scale Idle/Victory comparisons and preserved generated masters,
in its isolated `aeryn-victory-corrected-proposal-20261003` package. The
coordinator checked its costume coverage, anatomy comparison, dimensions
and transfer receipt. It awaits Andrew's review; the rejected unused source
is unchanged and no new battle role, runtime replacement or publication is
authorized by producing the proposal.
The October 3 change removed independent per-pose contain/full-width fitting.
The October 4 reference-scale contract above supersedes its individual base
width registrations: all registered party and creature profiles now share
Kaelion's standing reference. Poses/cells use normalized body-unit calibration
and their own ground pivots, not their selected silhouette or formation extent.
The Game inspection fixture and placement checks consume the same catalog scale.
Synthetic coverage checks reference presence/absence, different formation boxes,
animated cell calibration, normal/reduced motion and resolution replacements.
All roles need coherent source anatomy; uniform rendering cannot repair it.
The following October 3 counts are historical evidence, not a full-suite claim
for the later reference-scale change.
The focused Engine checks pass 166 tests/2,791 assertions; the full live Engine
suite passes 4,552 tests, one skipped/177,009 assertions. Current Game
presentation and queued-command checks pass 494 tests/86,993 assertions;
focused static analysis is clean. Visible-overlap checks read the current
image's alpha extent; they no longer treat transparent canvas padding as a
UI collision or freeze authored bat formation coordinates. Alpha measurements
never drive anatomical scale, gameplay collision or runtime fitting.
The calibrated muted macOS queued preview completed all twelve commands in
54.67 seconds, with 960 presented-frame acknowledgements, and closed cleanly.
The screen-inspection tool timed out, so this is execution evidence, not native
visual acceptance. Fresh visual and actual-encounter acceptance remain open;
Linux/WSLg were not tested. Nothing in this correction changes terminal
geometry, collision, gameplay, saves or the accepted costume designs.

The subsequent multi-target tint correction passes 228 focused Engine tests /
6,917 assertions and the full live Engine suite: 4,572 passed, one skipped /
177,230 assertions. Full PHPStan passes using its sequential debug mode after
the sandbox refused the parallel worker's loopback socket. The Game owner
updated only the two affected presentation test files and verified 494 battle
tests / 87,377 assertions; this is not full Game CI. Ten native CPU compositor
tests pass, with two intentionally ignored by that run. The existing ignored
packet-replay test was then run explicitly and passed with an Engine-composed
twelve-subject tint packet: one surface, 24 operations, current alpha crops,
per-subject clips and transparent gaps. Its offscreen raster was inspected;
no game window or audio was launched. This verifies packet/raster compatibility,
not campaign visual acceptance or Windows/Linux/WSLg behavior. The remaining
visual checks and Phases 0-2 migrations are still open. Nothing was staged,
committed or published in this correction.

After Andrew reported "The Mac is unlocked. Proceed", two further fully muted
60-second macOS previews completed and closed cleanly. The real queued fixture
verified twelve commands across Traditional/ATB with 919 native presented-frame
acknowledgements; the six-effect inspection fixture verified 80 image-frame
views with 877 acknowledgements. Exact-app selection initially found the silent
preview window, but screenshots timed out; a second exact-app selection also
timed out. Unlocking did not resolve the inspection-service failure. Neither
run establishes native visual or campaign acceptance; no user session was
closed, and game settings/saves were not written.

The follow-up terminal correction removes first-recipient-only pulse handling,
concurrent-pulse overwriting and use of completed snapshots inside atomic battle
composition. Ten new synthetic cases cover tracked/untracked live underlay
reads, simultaneous recipients, retained redraws, pause/resume, cancellation,
reduced motion, a full shared overlay budget, current glyph ordering and wide
Unicode boundaries. Fresh focused Console/battle checks pass 294 tests / 22,389
assertions; full live Engine passes 4,582 tests, one existing skip / 177,329
assertions. Full sequential PHPStan reports no errors. The current ten Game
battle/presentation test files pass 686 tests / 107,449 assertions; this is not
full Game CI. No graphical animation flair was added to terminal battles, and
no gameplay, geometry, art, bindings or resource limits changed. Visual/campaign
acceptance, remaining migrations and non-macOS qualification remain open.
Nothing was staged, committed or published in this follow-up.

The subsequent motion/direction correction honors shake keyframe visibility
without suppressing impact cues, and removes pose-canvas centres as the source
of graphical attack facing. Fifteen red-first synthetic cases cover caster,
target and screen shakes, independent presentation selection, paused/reduced
playback, asymmetric animated poses on either side and authored second-stroke
mirrors. Fresh checks pass 462 focused tests / 29,853 assertions; full Engine
passes 4,597 tests, one existing skip / 178,094 assertions. Full sequential
PHPStan is clean and the ten Game battle files pass 686 tests / 107,449
assertions. No art, formation, gameplay or terminal geometry changed. Native
visual acceptance and the migration/permission gaps above remain open; nothing
was staged, committed or published.

Current verification (4 October, after shared ground attachment and pose frame
boundaries): full Engine passes 5,123 tests, one existing skip / 350,990 assertions.
Animated poses now use the timeline's stateless half-open boundary calculation,
so floating-point rounding does not leave them on a previous cell at an exact
playhead boundary. Synthetic checks cover all supported rates (1-120 fps) against
independent integer expectations, including samples before the boundary, looping,
final holds and reduced-motion rest cells. Authored cadence and session traversal
are unchanged. Ten focused pose/effect/terminal/field/summon files pass 938 tests /
207,003 assertions, and full sequential source analysis is clean.
Four focused Game battle files pass 550 tests / 71,407
assertions, including authored sheet frames, normalized pivots, independent
subject ground points and unchanged exactly-once outcomes/cleanup. Sixteen
real queued-command cases additionally hold lethal own-turn poison and KO before
resolution in both battle engines and both presentation/motion policies.
Full Game CI now completes after migrating the simulator subclass
to the shared roster contract: 1,856 passed, one failed / 856,042 assertions,
simulations excluded. Its remaining current-content reachability check reports
the Garden Route Controller, Happyville Innkeeper and Happyville Shopkeeper
cannot be spoken to, the same outstanding trio reported before this G2 slice.
The Game owner confirms the shared counter lookup works, but Game maps no glyph
to COUNTER, leaving its counter boxes solid. Their content authoring/decision
remains separate; no positions are restored or checks weakened. Full Game CI
is not green.
Normal and reduced
CPU queued fixtures each finish twelve real Traditional/ATB commands, three
defeats, exact costs/outcomes and cleanup at 52.95 seconds after removing the
empty compatibility delay. Before that timing change, fresh muted native runs
completed twelve commands in both policies with 884/404 presented-frame
acknowledgements; those acknowledgements do not establish pixel cadence.
Inspected pixels include Seraphis's real queued ATB knockout and the supplied
single slash. A corrected temporary helper selects exact command track IDs,
not shared PNG paths, to hold unchanged production canvases: the first dual
stroke and Drazek's attack pose were captured, as was Burn with Liora's casting
pose in the preceding held run. Later captures timed out. The second mirrored
stroke, continuous effect cadence, complete pose sequence and ordinary field
encounter entry remain unaccepted. Held pixels are not runtime timing evidence.
Previews are muted, auto-close, and never write game saves/settings. No claim of
Linux/WSLg or Windows validation follows from these macOS checks.

After the ground-attachment correction, desktop inventory and a read-only
screenshot of Andrew's running game became available again. No controls were
sent to that game. A default-sandbox native attempt failed desktop-service
initialization before ready; it is not a successful preview. Two subsequent
fully muted, disposable macOS command runs completed all twelve commands and
closed cleanly, with 964/962 presented-frame acknowledgements. The inspector
selected the user game instead of the raw preview; selecting a temporary test
app identity pointing to the same binary then hung and returned no pixels.
The ring placement, continuous cadence and ordinary handoff remain visually
unaccepted. The temporary wrapper is removed after its renderer has closed;
there is no copied runtime or installed-game change. No further
acknowledgement-only run is planned.

Three synthetic entry cases each repeat three encounter/return cycles under
normal transitions, transitions off and reduced motion. They protect fresh
battle/result state, reveal before combat updates, owned transition cleanup
and resuming the same field composition. The entry suite passes 10 tests / 207
assertions; this is not native or real Game encounter acceptance. Separate
independent Game CPU runs now drive actual field input through EncounterManager,
SceneManager, BattleScene and menus without assigning results or replacing the
outgoing field composition. Normal motion completes two actual encounters in
58.69 seconds / 1,775 frames, reduced motion in 35.63 seconds / 1,161 frames.
Each battle returns the same GameScene and cell, with zero saves written and
unchanged player settings. Maps, routes and troops come from current authored
data rather than pinned layouts. Without a renderer both runs use a direct cut;
they do not establish native pixels or graphical handoff timing. No-PTY runs
emitted terminal-size probe warnings on stderr, recorded separately from their
passing lifecycle checks.

`tools/gpui-scene-preview.php` is the shared real-scene driver. Its trusted
factory accepts the asset root, reduced-motion flag and optional subject IDs,
and returns a Game, RendererGridConfig, start/advance/isComplete/verify/dispose
callbacks, declared capabilities and an optional `realtime` policy. It attaches
the production RendererRuntime before starting any scene, presents the actual
scene/world and notifications, and leaves focus/transition policy with Game.
Effective ProjectConfig and PlaySettings music/sfx mute and zero master volume
are required before process creation and every step. Sessions are bounded to
1..300 seconds, close automatically, and report success only after scene,
runtime and isolated fixture cleanup all succeed. Fixtures using the production
wall clock declare `realtime => true` for CPU runs as well. The Game factory
owns temporary saves, a no-backend audio manager, refusal of project-config
writes, its own Game autoload registration and restoration of process state.
With a renderer it additionally requires negotiated capabilities, actual battle
canvases and handoff activity appropriate to the effective transition setting.
Native startup uses Game's logical viewport after runtime attachment rather than
the fixture's earlier terminal grid. The optional fourth factory argument is
`project`, `on` or `off`: `--transitions` requests this isolated policy and the
fixture must acknowledge it before any scene/native launch. Default project mode
does not require legacy three-argument fixtures to implement a new option.
Driver and related runtime/entry checks pass 113 tests / 779 assertions;
four Game configuration-isolation checks pass / 31 assertions. Scoped sequential
driver/fixture static analysis is clean.

Use `php tools/gpui-scene-preview.php --asset-root=PATH --fixture=PHP
--subjects=field-encounter --duration=180 --transitions=on --no-launch` for the Game CPU fixture;
use `--transitions=off` to check direct cuts, or `--reduced-motion` with on to
check the accessibility policy. Omitting transitions preserves the project's
effective preference. For native verification omit
`--no-launch` and supply `--renderer=PATH` to the installed executable. Never
launch before effective mute verification, or substitute a fake outgoing canvas.
The canvas-only battle preview uses a separate client and cannot capture the
real field handoff. The corrected CPU fixture completed two real encounters;
three silent macOS native runs completed six victories in total and returned to
the same field/cell. On observed 20 handoff frames per battle; off and reduced
motion observed zero, and every battle presented a graphical canvas. Saves and
settings remained unchanged; the owned previews closed cleanly. These functional
results do not prove pixel appearance or complete pose/effect-sequence acceptance:
CUA app selection timed out during the off run. No locked-Mac diagnosis follows
from that timeout. The ring correction still has no new native pixel acceptance.

Andrew removed the acting marker on October 4: the command's step forward and
action pose already identify who acts. Shared graphical composition no longer
draws an underline, a textured marker or an "Acting" fallback label in either
skinned or primitive presentation. The obsolete `acting` BattleUiSkin role and
Game binding are removed, not replaced by another indicator. Existing artwork
files are preserved. Ten red-first cases cover both sides, skins, motion policies,
advance/return and missing artwork; target selection and combat identity remain.
Focused removal/regression verification passes 547 Engine tests /32,896
assertions and 96 Game graphical-battle/results tests /40,850 assertions.
Analysis of the changed renderer and skin is clean. These are headless checks;
no new native visual acceptance, full Game CI pass or publication is claimed.

The 4 October 10:15-10:17 screenshots reopen battle contact-shadow acceptance:
Drazek's rear sole still visibly separates from its shadow, and Andrew reports
the same problem across other battlers. Art has both exact examples and the
full-set correction. Protected body pixels, pivots and scale are necessary
preservation checks, not proof of convincing contact. The runtime draws this
idle's entire PNG without a crop; each intended grounded sole needs visible
source contact at its own screen-space depth, not a universal lowest-foot line.
That historical shadow package was superseded by the completed October 5
revision, which Andrew approved and Game integrated. Live sequence inspection
remains separate from artwork approval and headless contact checks.

Desktop app selection responded again during this turn. The current native
source was built and installed through Console's verified source updater;
the real queued-command CPU preflight and muted 60-second native run passed.
Both native screenshot calls failed with `timeoutReached`, so the complete
sequence remains visually unaccepted. The disposable preview closed cleanly;
no further acknowledgement-only launch is planned. No user game, save or normal
audio settings were changed, and no publishing action occurred.

Runtime skill-name and hardcoded animation-name selection are removed. Legacy
items without a binding retain their existing no-animation behavior. A missing explicit id
reports a warning and never substitutes a default. No presentation reference
prevents the item's or skill's gameplay effect. Claude owns Editor role
round trips, pickers and duplicate-role/reference validation; its old
name-candidate diagnostic helper remains for migration only and must be
updated, not treated as runtime authority.

### Compatibility Policy (Approved October 5, 2026)

Andrew approved retaining the existing cell-animation compatibility reader in
the current major version, documenting deprecation and migration now, and
removing that reader only in the next major version. His exact answer was
"Approve that compatibility policy". The deprecated part is the cell-based
authoring format, not numeric animation identities or role/effect bindings.
New effects use the shared timeline; supported existing projects continue to
load their authored cells through that same playback session.

Reader removal belongs to a deliberate next-major migration, not G2 acceptance.
Last Legend's current records and field consumer have already migrated. Other
projects are not automatically rewritten, and native conversion usability
still needs acceptance. No release date is set, and this policy grants no
commit, push, branch, tag or release permission.

Migration uses the existing shared converter and transactional Editor workflow:

1. Inventory each numeric record's battle and field consumers. Preserve their
   actual timing, offsets, colours, sound cues, flash policy and rest treatment;
   consumers with different contracts need distinct timelines.
2. Select the actual cadence, explicit fixed rate where applicable, tick
   multiplier and rest frame. Review the complete proposed sources before
   confirming; do not infer a rate from a helper default.
3. Apply the held source-preserving conversion plan. Numeric IDs, unknown data
   and source comments remain; stale files or changed choices invalidate the
   plan before writing. Use the existing grouped undo/redo transaction.
4. Repoint field consumers explicitly through their effect picker; conversion
   inventories them but does not silently change their references.
5. Save and reopen, then verify battle and field consumers in terminal,
   graphical and reduced-motion presentations. Reader removal must not strand
   supported projects or change their gameplay.

### Phase 1 - One runtime

1. Generalize the summon compiler/session into the effect-timeline library
   (`assets/Animations/`), with anchored coordinates.
2. Replace the blocking `AnimationPlayer` path with a non-blocking session
   driven from the battle update loop; turn pacing waits on session
   completion or the effect cue instead of squeezing frames into a fixed
   turn slice. Authored fps is honored everywhere, as summons already do.
3. Migrate the two cell-frame animations to timelines (a cell frame is a
   one-glyph content grid); retain the compatibility reader in the current
   major and remove it only in the next major under the approved policy above,
   not as a G2 gate. The editor migrates its bespoke animation database to
   the schema-driven record path the summons already use.
   Game's current read-only audit identifies two consumers of Healing Aura:
   its accepted battle-healing target timeline and the Listening Stone
   cinematic's six original cell frames at an explicit 0.12 seconds per frame.
   Hit Spark's battle rate is derived from turn pacing, not an authored
   constant. Preserve those consumer contracts during migration; do not replace
   the cinematic with the battle timeline or invent 10 fps from a helper default.
   The field consumer now accepts explicit timeline identities and preserves
   numeric/name Animation compatibility. Its glyph/text/image tracks, sound
   cues and independently owned sessions retain exact colours/offsets,
   pause/cancellation and an authored reduced-motion rest treatment. Migrate
   the authored records before retiring their format. The cinematic cadence is
   representable exactly
   as 25 fps with three ticks per original frame, without changing the battle
   healing timeline's six frames at 10 fps. Last Legend's sole authored field
   consumer has now migrated to the distinct `field-healing-aura` timeline at
   that exact cadence, verified through real event and cinematic callers in
   terminal/graphical and normal/reduced modes (41 targeted tests, 3,300
   assertions). Its legacy name/timing fields were removed; numeric records
   remain. Battle-only `cadence => battle_phase` and explicit standalone preview
   budgets now establish timing ownership for paced compatibility effects.
   The runtime also loads the matching authored terminal sequence when GPUI
   selects an image-only target. Game's Hit Spark now declares independent
   terminal and graphical timelines: its terminal timeline is battle-paced,
   omits fps and preserves the five original cell states and flash. Both
   Hit Spark and Healing Aura have removed their legacy record cells/cues;
   their numeric records now only bind roles and effect timelines. Healing
   Aura's accepted fixed-rate terminal treatment remains unchanged, with no
   added flash. Both numeric IDs and role/effect bindings remain. All seven
   current numeric animations load with no legacy presentation, and their
   declared effects compile for both terminal and graphical presentation.
   This finishes Last Legend's record migration, not retirement of the reader
   still needed by other supported projects. Historical field-equivalence tests
   now read a labelled, frozen six-cell fixture, not mutable live animation
   records. Independent
   affected Game verification passes 187 tests / 50,717 assertions.
   Constrained Editor authoring, source-preserving round trips and preview
   pacing are integrated on local Editor develop `57e21b1`, tested against the
   shared live Engine tree. Andrew rejected delaying development on another
   repository's commit or release. The timing-API commit request is withdrawn
   as a dependency gate; no Engine commit or publication is implied. Format
   retirement is deliberately deferred to the next major, not unfinished G2 work.
   The standalone compatibility traversal now uses `EffectPlaybackSession` with an exact
   frame-duration override instead of rounding that duration to integer fps.
   This removes the legacy clock and field reduced-motion skip while leaving
   the current-major compatibility reader supported. Its removal requires
   deliberate existing-project migration in the next major.
   Editor's animation-record migration is now integrated on local develop
   `a152ac5`: animations use the shared record schema, effect pickers and
   supported role list. The bespoke `ProjectAnimationDatabase`, terminal
   frame-grid painter and frame/cue preview workflow were removed, not merely
   hidden. Legacy frames/cues remain preserved and read-only; numeric IDs,
   effect references, unknown fields and interior source comments survive edits,
   with no invented frame rate. New effect authoring uses timelines. The
   coordinator's bounded second review found numeric allocation and
   duplicate-record role-uniqueness gaps. Editor corrected both in `a0c6d7a`:
   numeric creation/copy uses the next maximum ID, including IDs retired in
   the session; structural creation/copy omits exclusive members already held
   by another record, rather than duplicating runtime role ownership. The
   independent gap probe and eight role/round-trip tests pass (51 assertions).
   Removing the Engine compatibility importer in the current major would break
   supported projects and violate the approved policy, not complete G2.
   Numeric battle imports now project their consumer-owned frame duration
   through `EffectPlaybackTiming` onto the 120 FPS command lane, removing
   whole-number FPS rounding. Cells, blank slots, sound cues and flash tails
   retain half-open boundaries, with at most one output tick of quantization.
   New authored effect fps/defaultSpeed and Editor source format are unchanged.
   Existing-project conversion now has a pure shared source API:
   `LegacyAnimationMigration::getTimelineData(id, animation, cadence,
   ticksPerFrame, restFrame, fps, includeFlash)`. Callers must select the actual
   consumer cadence; fixed timing requires an explicit rate, battle-phase
   timing omits it. An integer tick multiplier preserves exact intervals such
   as 0.12 seconds (three ticks at 25 fps). The rest frame is an explicit
   zero-based original frame, including any flash tail. Original cell paint
   order, moving offsets, colours, blank frames, sounds and overlapping flash
   tails survive conversion. Field callers explicitly omit flashes, preserving
   their existing consumer policy. Oversized or invalid conversions fail
   before writes rather than discarding source data. The converter neither
   rewrites files nor chooses record references: transactional, source-preserving
   migration and undo belong to the Editor/application service, including
   distinguishing consumers that need different timelines for one old record.
   Fourteen synthetic conversion tests pass; 513 related runtime tests / 115,299
   assertions pass on each of PHP 8.4 and 8.5, with scoped source analysis clean.
   No compatibility reader was removed, no existing project was automatically
   rewritten, and no release/deprecation date is inferred from these checks.
   Editor `b06ef53` now exposes terminal conversion choices and complete
   proposed-file review through shared scrolling. Exact held-plan writes,
   stale-file refusal, changed-choice invalidation and grouped undo pass
   independent checks. Editor `e6591e1` also corrects shared wrapping when source
   indentation exceeds a narrow pane; all non-whitespace source content stays
   visible without changing the held source bytes. The affected checks now pass
   42 tests / 345 assertions at three terminal sizes. Native interactive
   usability remains open. The approved compatibility policy settles the
   deprecation/removal boundary; G2 does not wait for a future release.
4. Fold the battle-entry frame file into a timeline played by the same
   session. Local graphical entry now uses the shared retained outgoing
   composition and cover/readiness/handoff/reveal lifecycle, not translated
   text frames. Terminal frame-file compatibility now compiles the existing
   text into that same playback session; its manual blocking clock and
   clear/redraw loop are removed. Forty focused tests cover the text import,
   actual entry lifecycle, retained presentation and existing graphical
   handoff, including captured terminal output in both tracking modes.
   Silent native visual acceptance remains pending. See
   [the current boundary and acceptance](rendering/graphical-battle-g1.md#graphical-entry-handoff).
5. Migrate `assets/Data/Animations/explosion01/` (previously orphaned): each
   of its text files is one frame, becoming one glyph-track keyframe of a
   timeline. Game's source/history audit confirms seven orphaned frames, but
   no authored frame rate or durations. The coordinator has requested a
   once-only 10 fps treatment (0.7 seconds), which Andrew approved on October 3
   together with the scoped local directional contract commit. Game owns the
   conversion and delivered `Animations/explosion01/explosion01.timeline.php`
   locally, uncommitted and unbound to combat. Independent shared-library and
   session checks pass for battle/field and terminal/graphical: all seven
   source frames match byte-for-byte, blank rows and duplicate frame slots are
   preserved, the final frame holds fully, and completion is exactly 0.7 seconds
   without looping. Rest frame 3 shows the full burst. The originals are unchanged.
6. Run the session on the field too: cinematic `field_animation` plays
   through it, and maps start and end their ambient effects (declared at
   cells or by tileset pieces) with the map, with `loop` playback and the
   `cell` and `object` anchors.

### Phase 2 - GPUI parity (feeds gates G2/G3)

1. A presentation adapter maps a playing session to the existing retained
   canvas contract: glyph/text tracks become `CanvasTextLayer` runs, image
   tracks become `CanvasImage`s with pose or sprite-sheet `sourceRect`
   progression, and shake becomes a bounded destination offset on affected
   entities (zero under reduced motion). Keep stable entity IDs and emit
   changed state through retained updates; remove action-owned entities on
   completion. Do not revive the old stateless transport. Flash/tint/aura
   treatments use available compositing with a readable lower-capability
   fallback, not an assumed native image-tint operation or rectangle draw
   primitive. Respect negotiated capabilities and composite/resource limits
   across multi-target effects. PHP drives time and cues; the native renderer
   does not infer poses, motion or combat outcomes.
2. Remove the five `usesGraphicalField()` early-returns by routing terminal
   and GPUI through the same session with two presenters.
3. Summons must render graphically through the identical path. The October 6
   G3 audit found that the earlier summon DTO/compiler dropped image-track
   fields; common playback alone did not establish image parity. Summon tracks
   now pass through EffectTimelineValidator, retaining image geometry,
   battler/screen anchors, pivots, direction and rest coverage, while keeping
   legacy glyph/text behavior. BattleCommandPreview consumes real playback
   and production graphical/Terminal composition without combat or audio
   side effects. GUI consumption, moving-art acceptance and integrated D'jin
   battle observation remain in the [G3 checklist](rendering/integration-roadmap.md#g3-acceptance-checklist).
4. Field effects present through the same adapter as sprites in the field's
   retained world, behind or in front of characters by track, starting with
   the walk-on save point and the graphical cues.

### Phase 3 - Authoring in the editor

The summon timeline surface generalizes into the animation editor:

Current boundary, October 6: items 1 and 5, flash/cue fields, independent
presentation sequences, direction fields and shared preview controls are
implemented. Items 2 and 3 and per-track mute/solo in item 4 remain planned:
the current terminal preview uses relative caster/target markers, not real
arena silhouettes, and glyph content is edited as keyframe data rather than
through an onion-skinned painter. The legacy cell-frame painter was removed
during record migration; it is not completion of item 2. G2's original roadmap
scope is Phases 0-2 plus the battle command lifecycle; its completed record
does not claim all authoring enhancements in this later phase are delivered.

1. Effect timelines join the Cutscenes-style authoring path: track list,
   keyframe fields, cue lane, and the existing preview session controls
   (play/pause/step/seek/boundaries/speed/loop) - all already built for
   summons and reused, not duplicated.
2. Frame painting uses the canvas the editor already has: modal Paint mode,
   the brush colour system, and the character map author each keyframe's
   glyph content in place, with onion-skin ghosts of the previous and next
   keyframes and the existing target silhouette for anchor preview.
3. A battle-context preview stage: battler silhouettes at real arena
   anchors, so an effect is authored against the geometry it will play on.
4. Cue authoring gains the pieces Phase 0 made real: flash parameters,
   effect timing against the cue lane, per-track mute/solo for isolating a
   layer while authoring.
5. Extend the Phase 0 skill/item reference picker and Ctrl+G navigation to
   the unified timeline library.

### Phase 4 - The rich 2D editor (direction, scoped separately)

The long-term destination is a graphical authoring surface for the 2D
presentation. The staged route that reuses what exists:

1. First, a **GPUI preview window from within the TUI editor**: the editor
   launches the installed renderer exactly as the game does and presents the
   playing timeline through the Phase 2 adapter. Authoring stays in the TUI;
   the artist sees the true graphical result live. This is dogfooding the
   engine's own renderer protocol, and it is small once Phase 2 exists.
2. Then, informed by that experience, the graphical editing surface itself -
   selection, dragging keyframe positions on the canvas, scrubbing with
   rendered frames. Its scope, toolkit and relationship to the TUI editor
   (which remains the always-available surface) are decided when Phase 4 is
   scoped, not preempted here.

## Implementation dependencies

This plan's Phase 0 and the layered-tilemaps Phase 0 run simultaneously.
After both Phase 0s, the layered-tilemaps implementation proceeds first;
this plan's Phases 1-4 follow it.

## Technical constraints

- The summon timeline model is the single effect-animation runtime;
  spectacles are data, not bespoke runtimes.
- Every effect has a terminal presentation as its authoring truth; image
  tracks are GPUI-only fidelity, mirroring decoration layers.
- Coordinates are anchor-relative, never absolute terminal positions.
- References are selected, never typed; name-binding is a deprecated
  fallback.
- Preview goes through the engine's own session: preview/runtime parity is
  a structural property, not a testing goal.
- Reduced motion, skip, and no-render paths always apply the gameplay
  result; presentation never changes combat identity or outcomes.
- New effect authoring uses timelines. The deprecated cell-frame format keeps
  its supported compatibility reader throughout the current major; removal
  follows deliberate migration only in the next major, not as a G2 gate.
- Flash is a brief foreground-colour pulse of the target in terminal commands,
  and sprite-alpha-masked battler tint (or an explicitly authored full-screen
  wash) in GPUI, for the authored duration. Never a rectangular battler wash.
- The G2 and G3 roadmap gates take this plan as their scoped brief.
- `explosion01` migrates into the timeline library: each text file is one
  frame.
- Field effects are timelines anchored to cells or objects, never a second
  animation system: map-owned ambient effects loop with the map, object
  effects follow their owner, and each image track draws behind or in front
  of characters.
- Per-tile terrain animation (A1) stays on the tile animation counter;
  character and object sheets animate through the character walk animation.


### Action pose impact alignment

A non-looping `BattlerPose` may declare `impactFrame`, a zero-based index into
its `frames` playback list, including repeated cells used for holds. For example,
`frames: [0, 1, 1, 2, 2, 3], fps: 20, loop: false, impactFrame: 3` anchors
source cell 2 at the command's target-phase start. Plain battler bindings use
that same `impactFrame` integer field. Looping poses and indices outside the
playback list are rejected.

The shared command playhead supplies elapsed time from announcement start and
the target boundary. Anticipation runs at the authored fps, then holds the entry
immediately before impact while a long announcement finishes. If the available
lead-in is shorter than the authored anticipation, only anticipation is compressed
to fit. Impact, held entries and recovery continue at the authored fps. A zero-index
impact holds `restFrame` before the boundary. Anchored action recovery remains
visible while the actor returns to its slot. Command completion waits for the
selected pose's full post-impact playback, including its final held entry.
Movement, announcement, effect and damage cues keep their original timings;
only the finish interval extends when the configured pace is too short. Pausing
freezes that recovery, and cancellation or actual reaction poses retain ownership. Reduced motion shows `restFrame`.
Unanchored poses and Terminal presentation retain their existing clocks.

The action's numeric Animation binding may select `sourceEffectAnchor: 'target'`
(`SourceEffectAnchor::TARGET` in PHP). Its `sourceEffect` then starts on this
same target boundary and stays attached to the caster. Its authored frames,
sound/flash cues, playback speed and source-track identity remain intact. The
source phase keeps the configured anticipation budget; the target presentation
lifetime accommodates the overlapping caster effect. Damage still follows the
target effect's existing `effectTiming`, cue or original target-end policy;
an overlapping caster effect does not move that resolution cue. For a hit at
target start, author the target effect's existing frame-0 impact policy.
For a staged target, `effectTiming => ['mode' => 'arena', 'frame' => N]`
returns controls at the stage's exclusive restore boundary and resolves at
the authored frame `N`, at or after that boundary. Put the arena hit imagery
on the target tracks and let the actual selected battlers supply their
placement. Summon cinematic definitions use the same mode through their
existing effect timing. Paired Terminal effects can use their own timing.
`sourceEffectAnchor: 'source'` is the compatibility default and is omitted when
serializing unchanged animation data. The target anchor supports battlefield
tracks; a source cinematic stage requires its existing sequential source lane.

Editor follow-up: expose the optional impact playback-entry selector with its
non-looping validation, and the Source/Target source-effect anchor selector,
through existing source-preserving save, undo and previews. Graphical pose previews
must supply the actual command target boundary, using
`BattleCommandPlayback::getPoseImpactSeconds`; static sheet inspection keeps its
ordinary fps clock. No game-specific offset or per-render timer is needed.


Command preview hosts pass their selected `BattlerPose` as the optional
`BattleCommandTimeline::actionPose` argument, just as the production runner reads
it from the active battle presentation. `actionPoseEndFrame` is its exclusive
recovery boundary; `BattlerPose::getRecoverySeconds()` includes all playback
entries from impact to the final hold. Results-only and unanchored poses add no
recovery interval. Terminal-only hosts supply no graphical pose.

## Recorded per-hit battle feedback

A graphical target effect can author `hitFeedbackFrames`, an increasing list of
frames on that effect's own clock, for example `[4, 8, 12, 16]`. The first frame
must coincide with its existing single `effectTiming` impact; all beats must fit
before command return and after any cinematic battlefield restoration. Fixed,
once-playing effects retain their cadence. Flat and paired summon timelines
preserve the same field in the graphical sequence. Editor controls remain the
GUI Editor's responsibility; source round trips retain the authored data.

Combat and costs resolve once. Each actual `CombatHitResult` supplies one number
and a reaction restart at its corresponding beat, using its recorded pre/post HP.
Graphical HP, knockout visibility, opacity and ground contact sample that same
immutable history. The real combatant keeps final gameplay HP throughout. Hits
after a fatal result have no invented numbers; all authored visual contacts keep
playing, and enemy defeat treatment begins at return. Target instances stay
separate even when their displayed names match. Aggregate MP/secondary feedback
belongs to the first recorded beat; command costs are never replayed.

Reduced graphical motion retains these feedback beats. Terminal keeps its
independent aggregate presentation and has no dependency on graphical beat or
image data. Pure recorded-hit inspection and pose sampling deliver no cues or
combat. Cancellation releases pending feedback. A result with more recorded
hits than authored beats records a presentation error and shows the complete
aggregate, preserving the outcome; the malformed schedule must be corrected.
The result formatter can consume the fifth optional `CombatHitResult` argument
to format historical HP feedback. Existing unscheduled feedback keeps its
current behaviour.


### Authored whole-field motion

A fixed, once-playing graphical battle timeline may include a `field-motion`
track. Each keyframe declares a held logical-pixel offset, independent of troop
slots, actor dimensions and terminal cells:

```php
[
  'id' => 'impact-shake',
  'type' => 'field-motion',
  'presentation' => 'graphical',
  'keyframes' => [
    ['frame' => 151, 'duration' => 1, 'payload' => ['x' => -10.25, 'y' => 3.5, 'scale' => 1.025]],
    ['frame' => 152, 'duration' => 1, 'payload' => ['x' => 7.0, 'y' => -2.0, 'scale' => 1.02]],
    ['frame' => 153, 'duration' => 1, 'payload' => ['x' => 0.0, 'y' => 0.0]],
  ],
]
```

Samples are ordered and nonoverlapping. `duration` defaults to one frame;
`visible: false` disables a sample. Gaps and completion release this track's
transform. Zero is an explicit active sample. Multiple active motion tracks add
their offsets; explicit scale factors multiply about the neutral battlefield
centre. An omitted scale means1at that sample, with no previous-value carry.
Scale is finite, positive and at most8; the combined transform obeys that same
bound. Offsets must be finite within the existing canvas coordinate limit. The translated surface must also fit that coordinate contract; an
unrepresentable transform is diagnosed and leaves a static field. Normal source
track round trips may include the neutral `zIndex: 0`; motion has no visual
z-order of its own.

The command's PHP playhead samples these offsets before visual clearing. Pause,
resume, reverse-order preview inspection and cancellation use the same timeline.
Motion never changes captured target geometry, world/save positions, skill
costs, target membership or combat outcomes. The complete arena, battlers,
shadows, attached effects and field feedback share one rigid canvas group;
command/HUD controls remain in screen space. Reduced motion suppresses this
track. Existing legacy per-battler `shake` behaviour is preserved.

An optional `payload.scale` explicitly authors uniform scale about the logical
battlefield centre; translation follows it. It changes the camera drawing,
never a battler's source-art proportions or physical placement. Background,
battlers, shadows, effects and field colour share the transform. This adds
`CanvasGroup.scale` through the shared contract in `rendering/integration-roadmap.md`.

Before admitting the transform, the host checks actual backdrop and child
coverage for every viewport corner. An uncovered offset/scale is refused with
a presentation diagnostic and the neutral field. The host no longer displays
uncovered field translations. It does not compute an implicit cover scale or
clamp motion. An author can choose a scale that covers the declared offsets;
full precision must cover, including subpixel edges. Existing drawing/region
limits stay in force. No artwork crop or repaint is implied.

The graphical host needs `canvas_groups`; without it the command reports a
presentation diagnostic and retains the static battlefield. Nonidentity scale
additionally requires `canvas_group_scale` and `canvas_region_budget`; missing
support is diagnosed. Scale changes alone preserve prepared child regions and
retained HUD state. Terminal compilation
excludes this graphical track and keeps its own presentation. Native/Editor
canvas-group painting and visual authoring remain separately qualified work;
PHP source/runtime checks do not establish those ports. Authored per-battler
recoil uses the mechanism below; field-colour source/clock and the remaining
shared rendering dependency are described next.


### Authored field colour

The PHP host composes one complete palette state per active frame through
shared canvas groups. Editor and native consumer qualification is separate
from this Engine implementation.

A `field-color` track belongs to a fixed once-playing battle target timeline.
It is graphical and can use the existing `motion` selection (`all`, `normal`,
`reduced`). Each held key has the same strict ordered frame/duration/visibility
contract as motion. Payloads explicitly supply `field`, `battlers` and `effects`.
Each field/battler value is an admitted `CanvasColorTransform` descriptor or
`null`, which means original colour. `effects` is a bounded list of
`['track' => <stable image/glyph/text/trail/tether ID>, 'transform' => <descriptor
or null>]`. The ID selects a drawing track in this same graphical sequence;
list entries preserve numeric-looking IDs without PHP array-key coercion.
Unknown, duplicate or non-drawing references are refused. Gameplay targets,
world positions, HUD and author text remain separate data.

The state is complete: effects not selected retain their existing colour.
Explicit neutral states remain distinguishable from a gap. No overlapping
visible state may own the same frame in the same accessibility mode, including
across separate control tracks. Source-effect lanes cannot take this ownership.
The command prefixes selected drawing IDs with the same lane identity as their
image commands, without inventing a battler anchor for field controls.

`BattleFieldColor::getState()` derives the state from the actual paused command
clock before visual clears. Gaps, completion, cancellation and results-only
commands release it. Reduced motion uses the track's explicit motion selection
on that same clock. Sampling has no drawing, damage, cue or save side effect.
Flat and paired summon source round trips retain these structured frames before
legacy keyframe coercion; malformed source remains available to strict shared
validation. No game-specific palette values are built into the Engine.

The arena owns `field`; battler bodies, echoes, shadows, contact surfaces and
selection artwork own `battlers`. Authored effect producers report their logical
track identity explicitly. `BattleCommandTimeline::getCinematicTrackIdAtFrame()`
maps an original stage track to the same command-lane identity used by palette
selections, preserving the stage image's existing render ID. Names, HP, condition
badges, queued markers and command/HUD UI retain their original colours.
Unselected authored effects and generated transition/title/tint effects retain
their original colours too. The stage cover and background are separate from
the battlefield arena and retain their own paint.

Consecutive equal treatments share groups in the original global paint order.
A body/effect/outline sequence keeps that order and uses the original body once;
qualified indicator paths associate its later stroke across groups. Clips,
geometry, opacity and child colour remain owned by the original drawings.
Whole-field movement wraps this composition once and relocates qualified paths.
Ordinary screen UI layers retain their original root objects through palette
changes and release. UI sharing a paint layer with the field joins a neutral
group to preserve exact equal-layer order. Text batching preserves every source
owner and combines only matching treatments and field/screen placement.

Applied treatment needs `canvas_groups`, `canvas_group_color` and
`canvas_region_budget`; a split marker association additionally needs
`canvas_indicator_image_path`. Explicit neutral states require no new drawing
capability. The complete tree shares existing group, depth and resource budgets;
unsupported capabilities or excessive composition report a presentation failure
and preserve the existing base-battle fallback. The host adds no palette-specific
native operation, artwork identity, hidden body copy or gameplay outcome.

### Authored battler motion

A graphical fixed-once battle track can move the caster or every selected target
in exact logical pixels:

```php
[
  'id' => 'recoil',
  'type' => 'battler-motion',
  'anchor' => 'target',
  'space' => 'canvas',
  'keyframes' => [
    ['frame' => 0, 'duration' => 2, 'payload' => ['x' => 10, 'y' => 0]],
    ['frame' => 2, 'duration' => 2, 'payload' => ['x' => 0, 'y' => 0]],
  ],
]
```

`anchor` is required: `caster` or `target`. `space` defaults to `canvas`;
`opponents` makes positive X point towards the actual opposing formation's ground
extent, including reversed formations, with Y still pointing down. This direction is
independent of the actor's selected-ally facing and the source-art convention. Every selected target moves once by instance identity. Several
active tracks add. Presentation is graphical; when supplied it must be
`graphical`. The field-motion interval, finite-coordinate, visibility and
neutral `zIndex: 0` rules also apply.

An active sample, including zero, replaces automatic damage recoil. Explicit
legacy shake remains additive. Gaps return recoil ownership to ordinary result
feedback. Reduced motion suppresses authored displacement. Pose cell, scale,
source dimensions and named points are retained; the viewport clips paint
without clamping or stretching the body. Ground attachments and shadows follow.
Wholly offscreen bodies and command echoes are removed from paint while their
logical geometry remains available to captures. Hit tints retain the actual
visible mirrored source interval; aquatic surface treatment keeps its own
boundary. No combat state or field/save position is changed.

The host needs `canvas_image_rotation` and `canvas_clip_opacity` for full-source
clipped image placement. Missing support reports a diagnostic and retains the
ordinary battlefield. These requirements are independent of whole-field motion.
The Editor's preview must advertise these actual capabilities in its session
scope. Source preservation, GUI authoring and native inspection retain their
own verification requirements.

`EffectTrackType` is the Engine's native enum of track identities. Both Editors
can read `getSupportedValues(forBattle: true, forSummon: false)` and each case's
`requiresGraphicalPresentation()` instead of duplicating the accepted list.

### Timed reduced-motion pictures

A fixed-once graphical timeline can declare held drawings and explicit clears
on its original authored clock. This twelve-frame example holds source frame 1,
then frame 5, then clears:

```php
'reducedMotionSamples' => [
  ['frame' => 0, 'duration' => 4, 'sourceFrame' => 1],
  ['frame' => 4, 'duration' => 4, 'sourceFrame' => 5],
  ['frame' => 8, 'duration' => 4, 'sourceFrame' => null],
],
```

Samples must cover the entire timeline, starting at zero, with contiguous,
nonoverlapping positive durations. `sourceFrame` is a valid authored frame or an
explicit null clear. Holds select drawings and camera samples without seeking
the playback session, firing future cues, changing impact time or shortening the
sequence. The actual stage interval still restores the arena at its authored
boundary. Explicit stage clears remove the picture and its replacement-layer
exclusions together. Standalone stages, field effects, battle source/target and
result-effect lanes, and timed summons share this selection.

A track may set `motion` to `normal`, `reduced` or `all` (the default).
Motion-specific tracks are graphical; their default presentation is graphical
and an explicit broader presentation is rejected. An unused variant is removed
before clear/depth composition. This allows separately drawn reduced-motion
lances and flashes, with individually authored fade frames, while retaining
shared film stills. Field and battler displacement cannot be reduced-only
tracks. Their existing reduced-motion suppression remains in effect.

Terminal keeps its independent timeline and rest selection; graphical sample
plans are omitted from its compiled defaults. Legacy sources without a sample
plan retain their existing rest-frame behavior. The shared summon source model
preserves both sample plans and track motion scopes. For paired presentations,
the plan belongs inside the graphical presentation. Editor controls for these
fields must use the same contract and source-preserving services.

### One captured Terminal glyph lane

For a level Terminal streak, set `route` to `horizontal-exit` on the
`glyph-lane` track. It extends along the release row to the arena edge.

Battle-only `glyph-lane` draws one head and a tiled shaft across a selected group.
It compiles only for Terminal presentation, requires fixed once playback and an
explicit root `targetCaptureFrame`, and has no PNG, canvas, stage or graphical
capture dependency. It shares the logical command clock and cleanup with graphical effects. Its
`commandCaptureTerminalLane` cue and compiled `terminalLaneCaptureFrame` select
separate Terminal-cell geometry; graphical captures retain their own provider.

```php
'targetCaptureFrame' => 1,
// … inside tracks:
[
  'id' => 'lane', 'type' => 'glyph-lane', 'presentation' => 'terminal',
  'facing' => 'west',
  'keyframes' => [[
    'frame' => 2, 'duration' => 3, 'color' => 'cyan',
    'payload' => ['head' => [' /', '<=', ' \\'],
                  'shaft' => ['--', '==', '--']],
  ]],
],
```

`facing` describes the source drawing. The shared renderer mirrors the drawing
when the captured recipient group is east of the caster, using the ordinary
opponent-facing side only for an equal-column tie. The single head reaches the
far selected centre column, at the midpoint of the selected top/bottom centre
rows. A sloped shaft joins that point to the captured caster centre, repeating
only the shaft tile. This endpoint uses every unique selected instance. It
never repeats the complete arrow per recipient or picks a display name/first
target as the lane. Physical selection and combat impact remain unchanged.

Samples follow capture in ordered nonoverlapping intervals. Head and shaft have
the same odd row count, one to nine rows; each stencil has equal row widths in
one to32Terminalcells. Rows are printable UTF-8 without controls or embedded ANSI.
Wide glyphs keep their complete cell spans. An optional numeric `payload.reach`
holds the drawn tip at that fraction of the captured path for the sample. Use
`0` to draw nothing and `1` to draw the full path. Omitting it draws the full
path. Successive held samples can advance the tip toward each captured ground
contact. The same captured geometry supplies the shaft, clipping and occlusion.
The reach changes only drawing. Optional named `color`, boolean
`visible` and neutral `zIndex => 0` are supported. Hidden samples and gaps clear
the drawing. Reduced motion retains the existing static-rest rule and gates it
by the track's live visibility, so a later rest sample cannot appear early or
survive an authored clear. It does not alter impact or snapshot timing.

The live field binds the capture before command playback begins. Windowless
callers use `TerminalBattlePresentation::bindCommandCapture()` before begin/update;
`BattleCommandPreview` does this automatically. A coarse update still captures
the authored pose frame before impact. `getCapturedTerminalLane()` exposes an
immutable `TerminalBattleLaneSnapshot`, containing only integer cell coordinates
and selected instance IDs. Graphical `getCapturedTargetGroup()` remains separate.
Cancel releases the capture and provider; redraw and reverse preview do not
resolve combat or recapture from a later drawing. Missing capture records a
presentation diagnostic while the ordinary battle and logical impact continue.

Paint is clipped to the field interior without shifting it into view. Unselected
battler rectangles, including the caster, occlude the lane. Omitted cells remain
transparent; the effect never erases or falsely flashes another body's glyphs.
Contiguous visible cells share draw runs, and a clipped/occluded wide glyph is
omitted whole. The same pure renderer serves the live field and windowless
presentation. A project supplies replaceable stencils and its final reviewed
Terminal source; this capability does not install a Last Legend timeline.


### Staggered Terminal target contacts

A fixed, once-playing battle target timeline can stage its own contact glyphs
and lanes per selected recipient. In a paired source the declaration belongs
inside `presentations.terminal`:

```php
'terminalTargetContacts' => [
  'intervalFrames' => 2,
  'tracks' => ['fissure', 'eruption'],
],
```

Use existing Terminal `glyph-lane` tracks for the individual ground paths and
Terminal `glyph` tracks anchored to targets for the eruption drawings.
Use separate, unlisted tracks for a banner or other drawings that play once.
The first recipient plays the listed tracks at their authored frames. Each
successive recipient starts that same sequence one interval later. The first
track can start before the first eruption to give that recipient an approach.

The Terminal field captures caster and recipient ground points once. Specify
`targetCaptureFrame` by the first listed key when a glyph lane needs it.
A glyph-only sequence can omit it and capture at the first listed key. Selected
instances are ordered by ground-cell distance from the caster, with selection
order breaking equal distances. Each fissure starts at the captured caster foot
and ends at its recipient foot. Glyph offsets use the captured recipient foot
as their origin. Reduced motion holds the nearest visible rest drawing for each
track and uses its contact clock for visibility.

The authored target phase runs at least as long as its last delayed drawing.
The logical impact stays at its existing command tick and executes once.
The Terminal live field and battle preview use the same capture and sampling.
Source effects, screen-anchored glyphs, and field or looping effects cannot
use recipient contacts. Graphical target contact ordering and timing have an
independent contract.

### Ground-span authoring contract and direction

EffectGroundSpan::exportContract owns field names, required track values, conflicting fields, source orientation options and the selected-placement inspection API. Authoring tools read this export. Ownership failures identify the exact conflicting or required field before generic image validation.

To keep a ground trail level, set `groundSpan.orientation` to `horizontal`.
It uses the start height and the horizontal extent of the captured target.
The endpoints need distinct horizontal positions.

An omitted orientation retains the qualified rigid rotation. Explicit groundSpan.orientation = upright permits a horizontal source reflection and chooses the rigid projection whose source-cell top points upward. Source rear and tip still land exactly on the two captured anchors under one uniform scale. Authored vertical flips remain explicit. The complete source image is never deformed. If neither allowed rigid orientation can put the source top above its bottom, inspection reports the incompatible geometry; no fallback changes the art or endpoints. createProjection returns geometry and effective flips together; compose consumes both.

BattleCommandPreview::getGroundSpanDiagnostics inspects the selected actor/troop/targets at the actual authored capture through the production pose/ground provider, without painting or applying game/audio outcomes. It reports opposite tied endpoints before raster preview. Re-run it for changed selections or sources; it does not claim to validate every future target subset. Both time and index preview methods now accept compositing independently of textureStrip and forward it to the shared graphical host.


### Authored body tint ownership and flash strength

A `flash` keyframe accepts `payload.strength`, a finite number in 0..1. Omission retains the existing graphical 0.22 strength. Zero draws no flash. Graphical caster/target flashes retain image-alpha masks; screen flashes remain deliberate washes. Terminal zero suppresses the pulse, while positive strengths retain its foreground-colour pulse. Reduced motion suppresses flashes.

For a held, selected-body treatment, use a graphical `battler-tint` track in a fixed once battle timeline. Its required `anchor` is `caster` or `target`. Each strict held keyframe requires `payload.color` as a shared typed PresentationColor descriptor and `payload.strength` in 0..1. For example, white is `['kind' => 'rgb', 'r' => 255, 'g' => 255, 'b' => 255]`. The track owns only those combatant identities for that visible interval. It replaces their automatic DAMAGE/HEAL colour contribution, including an explicit zero-strength hold. It preserves reaction poses, HP, numbers, outcomes, other battlers and separately authored flash pulses. Outside the interval, automatic reaction colour resumes. Hidden keys, cancellation and completion release the owner; rendering and reverse preview do not mutate it. Overlapping owners are refused. Reduced motion omits this treatment and retains ordinary colour. This track removes automatic reaction tint only during its authored ownership interval; legacy flashes continue to add to ordinary feedback.


### Owned effect image preparation

`EffectImageSource` owns an image track's asset path, sheet grid and cell. Both battle and cinematic drawing resolve its rectangle from current PNG dimensions; compiled `frameWidth` and `frameHeight` never become replacement-art requirements. `CompiledEffectTimeline::getImageSources()` enumerates all visible selected graphical keyframes without seeking playback or firing cues. Identical descriptors share a preparation.

`BattleEffectResources` uses `ActionAnimationResolver` and the linked summon library for one concrete action. Scene entry retains inherent attacks/hits and configured condition/stat/interception bindings. This removes eager scene preparation of every learned spell, item, dormant crisis variant and enemy pattern. Battler pose cells and UI remain independently declared by their existing owners. Future action effects enter the working set through current semantic focus or required command preparation.

`PlayerActionState` drives focus preparation for both traditional and active-time battles. It selects the actual Attack or held crisis alternative, or the highlighted submenu/target action. A category does not load its whole book. Unaffordable, blocked, targetless and waiting selections release optional intent. No rendering path discovers future actions. `AssetHoldPrefetch` collects once per semantic choice and shares exact live scene requests. Refused or unsupported speculation releases its slots and is not automatically retried until selection changes or is explicitly cleared. On confirmation, command preparation drops competing speculation before admission and promotes matching requests without duplicate IDs or a second wait. Selection changes, cancellation, pause, events, roster changes, reconfiguration and stop retire optional ownership; scene and command scopes remain independent.

Variable target and cinematic placements retain their selected source cells at original resolution. Battler and arena return preparation uses the same display-size/canvas descriptors as drawing, including future cells of the selected pose. It reuses scene residency rather than requesting a second full-size master. Native budget and atlas qualification for complete action working sets remains required.

Battle entry holds its scene-owned declarations before combat starts. Each selected command also declares its actual compiled image cells, covering a newly granted action or a summon whose own cutscene route supplied the timeline. Required image preparation waits for readiness without a deadline and fails explicitly before entry cues or combat if refused, cancelled or unsupported. This removes foreground-decoding fallback after failed required-image preparation. The existing finite policy remains for optional return-only retention with no image effect. Command resources release on disposal; the scene keeps its independent entry leases until battle end. A wait update contributes no elapsed time to the command's first frame.

This candidate is uninstalled. Complete native resource and budget qualification still includes these additional effect cells and command lifetimes; earlier cohort sizes and recordings cover the earlier source checkpoint.
