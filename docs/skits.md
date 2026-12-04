# Voice-acted skits - authoritative plan

This plan grows the engine's existing skit system into fully voice-acted,
animated party conversations in the Tales tradition: emotional bust art,
lip and eye animation, a dedicated graphical stage, and Auto, Log and Skip
playback comfort - while the terminal presentation remains complete on its
own. Skits are an **engine capability**: every game built on Ichiloto gets
this functionality. Last Legend is the reference consumer. Related docs:
[story-events.md](story-events.md), [cinematics.md](cinematics.md),
[audio.md](audio.md), [effect-animation.md](effect-animation.md).

## Principles

1. **The terminal always represents the whole skit.** The authored beats
   (speaker, text, conditions) are the authoring truth, and voice is sound,
   not pixels: voice lines play identically on every presentation. Busts,
   emotions rendered as art, and lip/eye animation are GPUI fidelity,
   invisible in the terminal by design, exactly as decoration layers and
   image tracks are.
2. **Skits are data.** The authored file format extends compatibly; every
   existing skit keeps playing unchanged. No bespoke runtime: playback,
   gating and seen-tracking stay in `SkitManager`.
3. **Presentation never gates progression.** A skit with no voice files, no
   bust art, or a failed asset plays completely as text and records
   `skit_seen` exactly as a fully voiced one does. A voice line that cannot
   play logs a note and the beat continues silent.
4. **Assets are the developer's; the engine advises.** The engine publishes
   preferred bust shapes, animation-frame conventions and voice formats,
   loads what exists, fails an asset only when missing, wrong type or
   corrupt, and renders best-effort otherwise. Authored metadata never
   restates what a file knows about itself.
5. **Preview is the runtime.** The editor previews skits through the
   engine's own playback path, as summons already do.

## Current runtime scope

- **The skit system is real and shipping.** `Field\SkitManager` loads
  `assets/Data/Skits/*.php` (id, title, optional map gate, trigger
  conditions, beats of speaker + text, optional speed), exposes
  availability through a persistent field cue, plays beats through the standard dialogue
  box through cooperative event playback, and records `skit_seen:<id>`. GPUI now composes a
  dedicated graphical stage over the same read-only playback snapshot.
- **Beats accept optional emotion and voice.** Phase 0 resolves these softly
  and plays voice through the existing dialogue box on either presentation.
- **The bust art already exists.** Each Last Legend cast member ships eight
  emotional dialogue portraits (Angry, Concerned, Determined, Happy,
  Neutral, Sad, Surprised, Thinking), some with alternate sets (e.g. a
  vampiric variant). The dialogue catalogue binds the approved ordinary
  expressions for both portrait docks and borderless skit busts.
- **Dialogue artwork is shared and replaceable.**
  `DialoguePresentationCatalog` (`Data/Presentation/dialogue.php`) binds
  stable identities, explicit display-label aliases, artwork roles,
  expression variants, a dialogue theme and skit stage emphasis. A skit's
  backdrop follows the place it plays in (see Backdrops Follow The Place).
- **Audio owns one speech line independently of SFX.** Advance interrupts
  that line; optional BGM ducking uses seek-safe backend support.
- **Shared Auto and pause/Skip playback are available.** Log,
  ambient lip/eye animation and Editor emotion/voice authoring remain
  planned; the static graphical stage is implemented.

### Shared pause controls — 3 November 2026

Andrew requested Skip, Exit and Cancel during a Skit. Exit must ask whether to
return to the title or quit the game. Cancel resumes the same conversation; Skip
completes its seen outcome once. Story cinematics retain their authored safe
finalizers. Closing a storybook retains its existing read-only behavior.

The shared clock/audio foundation is implemented: `TextBoxModal::pausePlayback()`
freezes typing and input, and `resumePlayback()` excludes suspended time from its
typing deadline and `DialoguePlayback` Auto-reading timer. Audio pause leases
preserve current player positions and ownership. The interpreter now freezes all cooperative lanes, resumes the same presentation
owner and releases the audio lease on completion or failure. Skipping the visible
Skit commits its seen outcome once and continues its enclosing script; an enclosing
cinematic keeps its own safe-skip policy. Suspended battles retain ownership.
Paused field presentation does not advance its animation clock and reports paused
active play. The field's semantic `pause` action opens the existing shared selection modal:
Skip, Exit and Cancel for a displayed Skit. Exit asks for To Title, Quit Game or
Cancel; cancelling that prompt returns to the pause menu. Cancelling the pause
resumes the same beat. Title and quit use the normal scene/game continuations and
leave the unfinished Skit unseen. The menu retains the paused session's identity,
keeps focus and input separate from playback, and repositions on resize.

Removed behavior: field prompt Skits no longer run a blocking `show_text` loop.
`playNextAvailableSkit()` starts the event-owned conversation and returns whether
it started, before completion. Seen tracking remains at completion or explicit
Skip. Its obsolete protected blocking `play`/`showBeat` hooks are removed.
Cinematics no longer skip immediately through Cancel/Back; the pause menu exposes
the authored safe Skip when available. A displayed Skit inside a cinematic skips
only that conversation. A book can pause through the same flow with Exit and
Cancel, and retains its reader's own Close action.

Queued alerts now wait for cooperative modal owners as well as the blocking modal
stack; they no longer interrupt a paused conversation. Field animation and active
play remain frozen while the menu owns input. Terminal and GPUI consume the same
selection snapshot and semantic input. In-game/native visual and audio acceptance
remain pending; root's checks use silent synthetic hosts and retained Terminal
surfaces. Last Legend's existing Escape binding supplies the pause action.
The graphical composition check at 1280×720 and 800×480 retains the same Skit
backdrop, both busts and reading snapshot under the main and exit menus, paints
menu controls above them, and restores the unchanged scene after closing. These
are shared drawing-data checks with synthetic artwork; native acceptance remains
separate.

### Story-selected Skits And Lifecycle Sounds

Field event scripts select a current Skit by its stable identity:

```php
['type' => 'play_skit', 'skit' => 'device-call'],
```

The authored Skit uses the existing speaker, voice, backdrop and beat format:

```php
return [
  'id' => 'device-call',
  'title' => 'A Call',
  'trigger' => 'script',
  'sounds' => ['open' => 'DeviceOn', 'close' => 'DeviceOff'],
  'beats' => [/* ordinary speaker/text/emotion/voice beats */],
];
```

`SkitTrigger` defines `prompt` and `script`. Existing Skits default to `prompt`;
`script` keeps a story conversation out of the optional exploration cue. Explicit
playback still checks its current map and story conditions. An unknown or gated
Skit fails with a diagnostic. An already seen Skit completes immediately so a
retried enclosing story script can continue without replaying its conversation.

`where` accepts a map ID or a list of map IDs. The skit is available on any
listed map while its `conditions` hold. Help players find a conversation
at the intended point in the story by pairing an opening event with an
inverted closing event. Use `present_actor` conditions when the speakers
must be present in the party. A skit can be offered again if the player
returns to a listed map before its story window closes and it is still unseen.
Omit `where` when a skit is appropriate on any map.

`SkitManager::beginSkitPlayback()` prepares the same current speaker, expression,
voice, participant and place bindings used by optional playback. Its
`SkitPlaybackOperation` advances on field ticks through `ModalEventPresentation`,
sharing one `DialoguePlayback` across beats. The interpreter retains presentation
ownership and waits until the last beat finishes before running later commands.
Terminal and graphical stages receive the same text and playback metadata.

`sounds.open` and `sounds.close` are optional ordinary `AudioManager` SFX
references. Opening plays once when playback starts; closing plays once on normal
completion or cancellation of an opened conversation. Game shutdown suppresses a
new closing sound. Effects mute and volume settings apply through the existing
Effects bus. Voice sequences, modal ownership and the busy state are released on
completion, interruption and presentation failure. Unfinished Skits remain unseen
and retryable; completed Skits record only the existing `skit_seen:<id>` event,
which already survives save restoration.

The shared cinematic schema exports the command's `skit` reference, trigger values,
sound cue names and completion policy for source-preserving Editor authoring and
resource pickers. Editor consumer work and project scene/audio bindings are
separate integration steps.

### Availability Cue (Decided 2026-10-06)

Timed skit-availability notifications and their announcement sound are removed.
The field shows the next playable skit's title and a live semantic `skit`
control hint in the bottom-right until it is played or its conditions stop
holding. There is no expiry timer or second availability queue. The same
`SkitManager` order, map gates, conditions and seen flags select both cue and
playback; merely showing the cue never marks a skit seen.

The cue is hidden during playback, menus, dialogue, active story/cinematic
sessions and scene transitions, then returns when field control resumes if
the skit is still available. Leaving the field removes its contribution.
GPUI uses the shared menu theme as a compact overlay on the retained world;
Terminal uses a persistent named bottom-right text overlay. No world redraw
or timed notification is needed to keep it visible. The hint follows remapping
and supports device-specific glyph roles through `ActionHints`; Triangle is
not hardcoded, and an unbound action is labelled explicitly. This essential
affordance remains visible even when optional menu input hints are disabled.

### Graphical Catalogue And Ownership

The plain PHP catalogue uses schema `ichiloto.dialogue/1`:

```php
return [
  'schema' => 'ichiloto.dialogue/1',
  'theme' => [
    'schema' => 'ichiloto.menu/1',
    // Shared palette, metrics, nine-slice frames and navigation.continue icon.
  ],
  'actors' => [
    'hero-id' => [
      'portrait' => 'Graphics/Characters/Hero/Portraits/Neutral.png',
      'bust' => 'Graphics/Characters/Hero/Portraits/Neutral.png',
      'emotions' => ['Happy' => [
        'portrait' => 'Graphics/Characters/Hero/Portraits/Happy.png',
        'bust' => 'Graphics/Characters/Hero/Portraits/Happy.png',
      ]],
    ],
  ],
  'resources' => [
    'innkeeper-art' => ['portrait' => 'Graphics/Characters/Innkeeper/Neutral.png'],
  ],
  'speakers' => ['Authored display label' => 'hero-id', 'Innkeeper' => 'innkeeper-art'],
  'skitStage' => ['inactiveScale' => 0.92, 'inactiveBrightness' => 0.60],
];
```

Paths are relative to the shared asset root. There are no hashes, frozen
dimensions or duplicated portrait crops. The same source may serve both roles;
current decoded dimensions determine contain-fit. Resolution tries the requested
expression, Neutral, then the base role. Missing optional art diagnoses and
degrades without changing text or progression. Display-label aliases bridge
existing ordinary dialogue; they are explicit author data, not directory or
display-name inference. New `show_text` callers can pass a `DialogueContext`
with stable identity and emotion. Skit contexts come from the authored beats,
registered actors and live map metadata, not a second gameplay registry.

### Backdrops Follow The Place

A skit that can play on several maps shows the backdrop of the map it plays on.
`SkitBackdrop::resolve()` asks, in order:

1. the skit's own `backdrop`, only for a skit whose content needs one setting
   wherever it plays;
2. the current map's `skitBackdrop` (map data);
3. the `skitBackdrop` of the map's region, in `Data/regions.php`
   (`RegionCatalog`, schema `ichiloto.regions/1`, keyed by the region name
   exactly as maps write it);
4. none: `SkitManager` logs a warning naming the skit and the map, and the
   stage shows the theme backing.

```php
// assets/Maps/town/square/square.data.php
'region' => 'Town', 'skitBackdrop' => 'Graphics/Skits/Town/Square.png',
// assets/Data/regions.php
return ['schema' => 'ichiloto.regions/1', 'regions' => [
  'Town' => ['skitBackdrop' => 'Graphics/Skits/Town/Streets.png'],
]];
// assets/Data/Skits/<id>.php, only when the content requires it
'backdrop' => 'Graphics/Skits/Town/Bell-Tower.png',
```

Each value is an asset-root-relative PNG path. The first record that names a
backdrop owns the choice: an unusable path is reported as that record's and is
never replaced by a later record's art, and a named file the renderer cannot
decode is reported by `DialogueScenePresentation`. A region's backdrop applies to
every map of the region that names none, interiors included, so a region binds
one only where that is true of all of them. The resolved path travels with each
beat in `DialogueContext::$backdrop`; the Terminal presentation shows no backdrop
and is unchanged.

Project format 4 retired the dialogue catalogue's `skits` key: `ichiloto
upgrade` moves each `skits.<id>.background` to that skit's `backdrop`, and the
catalogue refuses the key afterwards. A game then moves a backdrop that belongs
to a place from its skits to the map or region.

`actors` keys reference the project's registered actor IDs. `resources` holds
stable artwork identities for non-actor speakers such as NPCs; both collections
use the same role/expression records and must have distinct keys. Explicit
`speakers` aliases may select either collection. An artwork resource never
creates a gameplay actor, NPC instance, party member or collision record.

`TextBoxModal` owns pagination, typing, confirm/cancel, Auto and speech.
`DialogueSnapshot` only exposes the current page and cursor. Graphical text wraps
within a fixed three-row reading area: dialogue height no longer grows for a
fourth line or shrinks for a shorter beat, a missing portrait or a compact
viewport. Overflow continues on the next owner-managed page. Authored help uses
rows within this same area instead of increasing the panel height. Before
typing starts, the owner negotiates available columns and rows using the shared
`DialoguePageLayout`, including portrait gutters and the graphical theme. The
graphical reading width is not capped by the legacy Terminal modal default.
Its same-page Terminal fallback window grows within the screen's available
columns; Terminal-only dialogue retains its established default width. Pages
fit the terminal fallback too. Pagination never restarts the line's voice or
creates a renderer-owned page/input lifecycle.

Graphical text wraps
the complete page before revealing its prefix, so words do not shift during
typing. Named dialogue has an independent wrapping nameplate and a portrait dock
when artwork exists; narration and plain/missing-art speakers do not reserve a
portrait gutter. Display whitespace normalization applies equally to the completed
page and its owner-supplied visible prefix, including tabs and CR/CRLF paragraphs;
it never advances or changes the terminal playback cursor. Explicit top, middle
and bottom placement is preserved.
Authored help is retained above the controls, and multi-page dialogue shows its
owner's page count inside the panel rather than as floating field text.
Auto and Continue hints use semantic actions and current control labels. Log and
Skip are not displayed before their playback behavior exists.

Projects can set `dialogue-body` and `dialogue-speaker` roles in the existing
`Data/Presentation/text.php` catalogue. Optional roles ending in `-compact`
apply below 1,000 logical pixels. Each role can specify its own `lineHeight`
in logical pixels. The graphical dialogue and skit surfaces
prepare these roles through the session's text broker. A page keeps its layout
while typing and releases it on page or owner change. The modal still chooses
pages and controls timing and input. Projects and hosts without these roles
and capabilities use the existing cell text. If the measured ink cannot fit
the authored reading area, the screen retains cell text and reports the cause.

Ordinary field dialogue uses negotiated protocol-2 `canvas_overlay` plus
`graphical_canvas`, clipping and source rectangles. Its transparent root matches
the hello grid's logical pixel surface and paints above field/HUD layers.
Opening and closing it preserves the world, camera, sprites and notifications;
the terminal modal's layer is excluded only from that graphical snapshot.
Older renderers retain terminal dialogue. Unsupported or oversized dialogue
above a graphical menu also removes the opaque menu canvas, so it cannot hide
the terminal fallback. Skits use the existing exclusive canvas surface.

The skit stage cover-fits its resolved backdrop and contains
full borderless busts without mirroring. Only the dialogue nameplate names the
active speaker; the redundant above-bust names and active-marker labels were
removed following Andrew's October 1 correction. Active artwork retains full
brightness and contain-fit size. Inactive busts default to 92% of that size and
60% RGB brightness, preserving their original alpha, shared baseline and slot
centre. This is dimming, not translucency. Games may configure `skitStage`:
`inactiveScale` is finite in 0.5..1; `inactiveBrightness` is finite in 0..1.
Set `showTitlePlate` to `false` for an open graphical stage during dialogue.
The title and location remain available in the skit context. Set `compactControls`
to `true` for small Auto and Advance prompts using the current input bindings.
Both style options leave Terminal presentation to its existing layout.
The size difference provides a non-colour emphasis cue without extra labels.
The shared baseline meets the dialogue panel, with one logical pixel of overlap
behind its foreground border to avoid a raster seam. Active and inactive busts
use that same edge; the composer does not crop, mask or scan their painted content.
Source artwork must not carry empty rows beneath its intended lower cut.
Protocol-2 `canvas_image_tone` negotiates opaque-preserving image brightness;
older graphical renderers keep scaling without dimming and report that limitation.
Larger casts use stable groups of three containing the active speaker rather
than endlessly shrinking portraits. A missing backdrop uses the theme backing
with a diagnostic, not an unrelated battle arena or another place's backdrop. Shared graphical
[notifications](notifications.md) remain live above the stage at their fixed
top-right anchor; the previous safe-space deferral is removed. Ambient animation
remains a concrete later gap.

`tools/gpui-dialogue-preview.php` opens a bounded, silent renderer-only preview
from a JSON snapshot using the same composer and installed renderer. It does not
start Game or audio or read/write saves. It is composition evidence, not an
editor playback preview or proof of a complete gameplay/controller lifecycle.
Its optional `--background` takes an asset-root-relative PNG for a skit proposal;
the override lives only in that process and never writes project bindings. This
allows review of new scene artwork through the real renderer before approval.
The October 1 local acceptance pass inspected actual macOS native pixels for
Home's Mother dialogue at 1280x720 and 800x480, and a Breakfast Banter skit with
the current cast busts. A subsequent native review preview cover-fitted the
Town Center background proposal without changing project bindings. Andrew
approved that artwork on October 1 for Breakfast Banter (`breakfast-banter`)
and Still Standing (`after-the-practicum`), sharing the existing Game asset
`Graphics/Skits/HappyvilleTownCenter/Daytime.proposal-v1.png` without a copy.
The approved background was subsequently inspected through its normal Game
binding, with no preview override. Format 4 moved that binding from the two
skits to the Happyville Town Center map, where both skits play. Game's focused checks cover every beat of both
skits at 1280x720 and 800x480, including the real background and produced cast art.
Linux, Windows, mobile and full interactive native-game playback were not
exercised by this fixture pass.
Final post-integration renderer-only runs on macOS acknowledged the bound skit
at 1280x720 and portrait dialogue and a different active skit speaker at 800x480,
then shut down cleanly. These runs verify presentation acceptance and process
cleanup, not an additional pixel review or interactive gameplay coverage.

Source-art acceptance remains separate from runtime composition. The inconsistent
bust lower cuts are not repaired by renderer masks or crops; Art's rejected strip
edits left the canonical images unchanged. The coordinator's initial choice of
Kaelion's flat cut as the reference was an inference, not an accepted direction.
After that was corrected, Andrew explicitly selected straight edges on October 1:
"Proceed with the straight edges". Art corrected the sources, preserving
lower costume details, expressions and identity, rather than cropping them away
or adding renderer masks. Neither cut shape is a renderer requirement. The
completed source set returned through the coordinator before live replacement.

On October 1 Andrew approved carrying the shown Liora costume correction across
her menu portrait and eight dialogue expressions, without optional refinements.
The approved source corrections have now been installed in the normal Game
checkout: 35 dialogue images plus Liora's menu portrait. Liora's eight corrected
dialogue costumes are also the bases for her straight-edge sources; battle
artwork is unchanged. One focused Seraphis Neutral correction preserved the
original head tilt and expression before integration. All originals and raw
proposals remain together in the existing shared comparison package, with the
pre-integration files under `Before-integration`; there is no second runtime
asset tree. Copy receipts are historical provenance, not permanent artwork gates.
Game's dialogue, skit identity and main-menu checks passed 101 tests and 10,827
assertions on both PHP 8.4.21 and 8.5.10 after installation. Current-file decode,
contain-fit and memory checks also passed without freezing image bytes or sizes.
Andrew's subsequent no-gap correction required one lossless preparation:
Kaelion Neutral's 30 fully transparent bottom rows were removed, with every
retained RGBA pixel and colour metadata preserved. The other 75 bound images
were unchanged; all 76 now have no empty bottom rows. The original remains in
the same `Before-integration` directory. Those same 101 Game tests and 10,827
assertions passed again on both PHP versions after this preparation. Game
integrated the 37 corrected or prepared PNGs locally in `d91f0b3`.
The final Engine run passed 3,498 tests with 54,515 assertions and one existing
skip, using CI's 1 GiB PHP memory limit; static analysis was clean. The focused
dialogue run passed 78 tests with 814 assertions, including skinned and unskinned
panel-edge attachment at desktop and compact sizes.
The final macOS renderer-only runs acknowledged the installed sources and
closed cleanly. The attempted new native screenshot capture timed out; these
acknowledgements do not constitute a new pixel review. Earlier native pixel
checks and the platform limitations above remain the visual evidence.

## The model

### Authored schema (backward compatible)

Beats gain optional fields; everything existing remains valid:

```php
'beats' => [
  ['actor' => 'Liora', 'emotion' => 'Concerned', 'voice' => 'liora-01',
   'text' => "You keep hiding how bad it was on the road.\nYou don't have to carry it all alone, Kaelion."],
  ['actor' => 'Kaelion', 'emotion' => 'Determined', 'voice' => 'kaelion-01',
   'text' => '…'],
  ['speaker' => 'Innkeeper', 'text' => 'Breakfast is on the house.'],
],
```

- `actor` identifies who speaks by the actor's stable id, selected from the
  project's actor registry (the actor definitions are the one source of
  truth). The displayed name comes from the actor, so renames, identity
  reveals, aliases and translations never break busts, voice folders or
  animation bindings. The editor offers an actor picker; actor identity is
  never typed.
- `speaker` holds display text for speakers such as a narrator or shopkeeper.
  To stage a bust, bind the label to a stable dialogue artwork identity in
  the catalogue's Speaker Names, as for ordinary dialogue. Unbound labels
  remain text-only. A beat names either an actor or a speaker.
- Existing beats that name an actor through `speaker` migrate to `actor`.
  During the migration window a `speaker` value equal to an actor id
  resolves to that actor with a validator notice; this fallback is
  temporary.
- `emotion` names an expression in the speaker identity's dialogue set.
  Invalid or unknown values log a note and use Neutral. Omission
  is a normal legacy default and does not warn.
- `voice` names an audio asset under the game's voice tree; the engine
  uses `assets/Audio/Voice/Skits/<skit-id>/<name>.mp3` in Phase 0. The basename
  may include its `.mp3` extension. Absent means unvoiced.
- The location plate on the stage comes from the current map's data
  (name/region), never authored into the skit: metadata never restates
  what the game already knows.
- `backdrop` (on the skit, beside `title` and `where`) is optional and only
  for a skit whose content needs one particular setting; otherwise the
  backdrop follows the place (see Backdrops Follow The Place).

### Voice playback

`AudioManager` gains a speech channel: one line at a time, played when its
beat is shown, stopped when the beat is advanced past, queryable while
playing. Playing a new line stops the previous one. Optional music ducking
lowers BGM while a line plays and restores it after. Voice plays in every
presentation, terminal included - this is what makes the feature real
before any graphical work lands.

### The graphical skit stage

A dedicated full-screen presentation, canvas-emitted per frame exactly as
graphical battle and the shared menus are: contextual rendered background,
skit title header, location plate, speaker nameplate, dialogue
panel, and one bust per conversing character with the active speaker
emphasized. The stage is deliberately not tied to the shared menu theme:
it carries its own presentation data, and its contract leaves room to
grow from the Tales-like treatment toward fuller animation. PHP always
drives the content; richness is the presentation's freedom. Bust art is
bound per actor and emotion through the dialogue presentation catalog, so
ordinary field dialogue can adopt the same busts without a second
registration.

### Lip and eye animation

Ambient, engine-driven, never authored per skit: nobody keyframes a blink.

The engine is technique-flexible: a game binds each bust's animation as
whole-bust frame variants, as a fixed bust with small mouth/eye overlay
patches positioned per portrait, or as sprite-sheet rows - the animator
consumes states, not files. Last Legend uses the fixed bust with overlay
patches: the base portrait is never re-rendered, only the small regions
animate.

- **Eyes**: a randomized blink loop on every visible bust.
- **Mouth**: the active speaker's mouth cycles while their voice line is
  playing (`isRunning`) and rests when it ends; unvoiced beats flap for
  the text-typing duration instead. This is the classic Tales treatment -
  presence, not phoneme accuracy.
- **Reduced motion**: static busts; voice, text, cues and seen-tracking
  are unchanged.

This ambient animator is deliberately not the effect-timeline runtime:
timelines are authored keyframes, blinking is idle behavior. Authored skit
flourishes (a shake on a punchline, a flash) can adopt effect timelines
later without changing this plan.

### Playback comfort

Auto, Log and Skip are a dialogue-wide facility from the start, designed
against the dialogue flow itself; skits are merely the first adopter.

- **Auto**: advances a beat when its voice line has ended and its text has
  finished typing (a text-length timer when unvoiced).
- **Log**: a scrollable transcript of the lines shown so far.
- **Skip**: ends the exchange after confirmation. For skits this records
  the skit seen - they are optional conversations, so skipping is always
  safe. Surfaces with stricter skip semantics (cinematics) keep their own
  policies.

All three work identically on both presentations.

## Phases

### Phase 0 - Voice-acted skits everywhere

1. Extend the skit schema with `emotion` and `voice`; validate softly
   (unknown emotion or missing voice logs, never fails a skit).
2. Add the speech channel to `AudioManager`: play/stop/isPlaying, advance
   interrupts, optional ducking.
3. Play voice lines from `SkitManager::play()` in the existing terminal
   flow. Voice-acted skits ship here, before any graphical work.
4. Auto mode driven by voice-line end / typing completion.

#### Runtime contract

`SkitBeatPresentation` resolves emotion names against
`DialoguePresentationCatalog::actors[<actor id>]['emotions']` keys. Neutral
is always available as a fallback; Phase 0 does not draw emotional portraits.
Voice references must be basenames within their own skit directory, including
after resolving symlinks. Invalid references, missing files, unsupported
playback and failed voice processes log diagnostics and leave text playable.

Auto is a player setting, not per-conversation state: once the player
turns it on it stays on across beats, skits and ordinary dialogue until the
player turns it off, and it is exposed as an option in the Config menu. `show_text(..., playback: $playback)` forwards the
same optional state through Console and ModalManager to TextBoxModal; other
dialogue callers keep their existing manual behaviour unless they adopt it.
Authored help remains visible alongside the shared controls. The semantic
`dialogue_auto` action defaults to Space on the keyboard while a dialogue box
is open (dialogue advances on confirm, so Space is free there), and to X on
Xbox and Square on PlayStation controllers once controller support lands.
Function keys are never Auto defaults. The Space press that opens a
conversation must not also toggle Auto in the box it opens. If Space
conflicts in some context, X is the keyboard fallback (a bare Shift press
is not detectable in a terminal). The action appears in Controls and
honours explicit remapping or unbinding. Confirm still
finishes typing before a later press advances; cancelling a beat stops its
owned speech. Modal and skit cleanup also stop that speech on interruption.

Auto waits for both voice completion and completed typing on a single-page
voiced beat. Unvoiced, muted or failed-voice pages use a reading timer that
starts after typing finishes: at least one second, or text length divided by
15 characters per second, whichever is longer. These are named defaults in
`DialoguePlayback`, not project configuration keys. Wrapped beats give each
page this reading interval; intermediate pages may advance while voice plays,
but the final page also waits for voice completion. Enabling Auto starts a
fresh minimum one-second hold, even if the voice has already ended.

Missing optional presentation does not prevent completed skits being marked
seen. An interrupted or stopped game no longer marks an unfinished skit seen.
This is not the planned Skip feature, which will explicitly complete an
optional skit after confirmation.

Voice has its own player setting, independent of the sound-effects
setting: muting sound effects never mutes voice acting. `audio.voice_music_duck` optionally
sets the BGM multiplier for skit speech, defaulting to 1.0 (no ducking).
Backend limitations and ownership rules are described in [audio.md](audio.md#speech).
Editor beat emotion/voice pickers, safe authoring round trips and runtime
preview remain Phase 4 work; runtime support is not full authoring completion.

### Phase 1 - The graphical stage

1. Bind per-actor emotional busts in the dialogue presentation catalog.
2. Implement the skit stage as a canvas presentation (title, location,
   nameplate, panel, static busts, active-speaker emphasis), with its own
   presentation data rather than the shared menu theme.
3. Terminal keeps the standard dialogue flow and the persistent availability
   cue described above; the full graphical stage is separate.

The static stage and ordinary dialogue portrait docks are implemented locally.
Last Legend supplies the approved dialogue kit and existing bust expressions;
Andrew has approved the shared Town Center background for its two current skits.
Additional contextual artwork requires his acceptance before integration.
Native/platform evidence is recorded
separately from headless composition tests and artwork previews.

### Phase 2 - Life

1. The ambient animator: blink loop, voice-driven lip flap, rest states.
2. Reduced-motion behavior.

### Phase 3 - Comfort and coverage

1. Log and Skip on both presentations.
2. Optionally extend voice and busts to ordinary field dialogue and
   cinematics through the same catalog and speech channel.

### Phase 4 - Authoring in the editor

1. Skits join the schema-driven record path: beat list editing, an emotion
   picker populated from the portrait files on disk, a voice asset picker,
   and condition/gate fields.
2. Preview through the engine's own playback (voice included), as the
   summon preview already works.
3. Backdrops (implemented 2026-10-26): a map's Skit Backdrop row, the Regions
   page and a skit's optional Backdrop field, each chosen with the shared
   asset picker in the Terminal and GUI editors.

## Sequencing (decided 2026-09-22)

Phase 0 starts as early as possible: it is small and independent, and may
run alongside the already-decided Phase 0 pair (effect animation and
layered tilemaps). Phases 1 through 4 follow the current work queue, with
the graphical stage landing after the shared menu presentation work is
complete.

## Decisions already made (do not relitigate)

- Skits are voice-acted with lip and eye animation in the Tales tradition;
  the graphical stage presents title, location, nameplate, dialogue panel
  and emotional busts.
- Voice is presentation-independent and plays in the terminal.
- Bust art, emotions-as-art and lip/eye animation are graphical fidelity,
  invisible in the terminal by design.
- Missing or failed voice/bust assets degrade to text; presentation never
  gates progression or seen-tracking.
- Ambient animation is engine-driven, never authored per skit; reduced
  motion shows static busts.
- The engine serves the animation technique flexibly (whole-bust frames,
  fixed bust with overlay patches, or sprite-sheet rows); Last Legend
  uses a fixed bust with mouth/eye overlay patches.
- Lip sync is loop-while-the-line-plays; no amplitude analysis.
- The voice layout convention is
  `assets/Audio/Voice/Skits/<skit-id>/<name>`; voice lines are authored
  as mp3, the one compressed format every supported playback path
  decodes.
- Auto, Log and Skip are a dialogue-wide facility from the start; skits
  adopt it first.
- The skit stage is not tied to the shared menu theme: it owns its
  presentation data, PHP drives the content, and the presentation is free
  to grow from Tales-like toward fuller animation.
- Beats identify speakers by stable actor id selected from the actor
  registry, the one source of truth; displayed names come from the actor.
  Non-actor `speaker` labels can stage busts through explicit catalogue aliases.
  The editor never asks an author to type an actor's identity.
- The Auto key is Space on the keyboard in dialogue, X (Xbox) or Square
  (PlayStation) on controllers; never a function key. X is the keyboard
  fallback wherever Space conflicts.
- Auto persists until the player turns it off, and is a Config menu option.
- Voice has its own setting, independent of sound effects.
- Audio playback moves to a native audio component, with the command-line
  players as fallback; see [native-audio.md](native-audio.md).
