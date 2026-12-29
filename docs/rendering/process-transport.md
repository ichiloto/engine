# Renderer process transport

`Rendering\Transport` owns a single direct child and versioned NDJSON over its
stdin/stdout pipes. Ichiloto
remains the PHP game engine. An external renderer
owns presentation and keyboard reporting only, not gameplay, timing, bindings,
scenes, camera transforms, or simulation. No background PHP thread is needed.

The transport is a low-level component. [RendererRuntime](runtime.md) connects
it to the Game loop through one shared client for input, lifecycle and retained
presentation. Terminal remains the default. The native renderer accepts retained
V2 frames, not V1 or stateless V2 full-frame payloads. Reference encoders are not
a compatibility fallback. See [retained presentation](presentation.md) for operations.

## Usage and ownership

```php
use Ichiloto\Engine\Rendering\Transport\ProcessRendererTransport;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererProtocolVersion;
use Ichiloto\Engine\Rendering\Transport\RendererProcessConfig;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;

$transport = new ProcessRendererTransport(new RendererProcessConfig(
  command: [$rendererExecutable], // argv, not a shell command
));
try {
  $transport->start(new RendererSessionConfig('My renderer session', $assetRoot,
    protocol: RendererProtocolVersion::V2));
  foreach ($transport->pollEvents() as $event) {
    // Typed ready/key/error/close_requested data. The caller owns policy.
  }
} finally {
  $transport->shutdown();
}
```

The session requires an absolute existing readable asset directory (canonicalized
before hello), a UTF-8 title, and supported positive geometry in
`RendererGridConfig`. Defaults are 80x24 cells at 16x24 logical pixels. The process
command is injected as an argv list using `proc_open()`, without a shell; pass the
renderer executable directly rather than a launcher that leaves descendants.
The transport deliberately supports POSIX process pipes (Linux/WSL and macOS).
Native Windows anonymous-pipe selection is not supported; startup fails explicitly.
No extension beyond normal PHP process/stream support is required.

This is a PHP transport limitation, not a GPUI window-platform restriction:
PHP documents that [`stream_select()` fails on `proc_open()` descriptors on
Windows](https://www.php.net/manual/en/function.stream-select.php#refsect1-function.stream-select-notes).
Removing the startup guard would leave a broken I/O loop. Native Windows needs
a transport that preserves bounded, nonblocking reads/writes and cleanup on that
platform. WSL/WSLg runs the POSIX path with Linux PHP and a Linux renderer; it does
not require the native Windows pipe implementation. Platform support here does
not assert that a particular native build has been exercised on every platform.

## Lifecycle

`RendererMessage`, `RendererEvent` and `RendererSessionConfig` retain their
`RendererProtocolVersion`. Low-level messages and sessions default to `V1` for
reference compatibility; `RendererRuntimeConfig` requires `V2` and rejects V1.
Select `protocol: RendererProtocolVersion::V2` on a low-level session talking to
the current native renderer. Encoding uses each message's version, not a global
constant. No new retained-presentation capability flag is required.

Hello fixes the session version. Application sends, ready, keys, errors, close
and shutdown must match it. Mixed outbound versions are rejected before enqueue;
mixed inbound versions fail the connection. During v2 startup only, a v1 ERROR
before ready is accepted as a pre-session hello rejection and fails startup with
its diagnostic. V1 keys before ready and all v1 events after v2 ready remain
illegal, including an error received in the same read as ready.

`NEW -> STARTING -> RUNNING -> STOPPING -> STOPPED` is the normal path. Startup
launches the child, configures all three pipes as nonblocking, sends one hello,
and services I/O until ready or the configured timeout (default 15 seconds).
One deadline starts before process creation. It allows for the operating system
to load a new executable as well as the renderer opening its first window.
An explicit startup timeout replaces the entire budget. Output from the child
does not extend it. A successful handshake returns immediately.
Ready remains available as a typed event; keys received alongside it are preserved.
An error during this handshake, invalid protocol, or early exit fails startup
and performs bounded cleanup. `start()` cannot be called twice in a live session.

Runtime I/O/protocol failures enter `FAILED`. Termination advances with subsequent
polls, without waiting for the TERM grace period inside a game-loop poll. Already
parsed events are returned before the failure is thrown; stderr is drained before
the final exception. Keep polling until failure is reported, or call explicit
`shutdown()` to complete cleanup. A successfully cleaned session can be restarted
after `shutdown()` resets it to `STOPPED`.

`isRunning()` queries the OS process only. It is **not** a substitute for pumping:
the last event and stderr bytes can still be in pipes after the child exits.
Use `getState()`, poll events, and always shut down the handle. A native
`close_requested` is returned to PHP, prevents new sends to that closing peer,
and permits its clean exit; it never decides to quit the PHP game.

## Pumping and bounds

`send(RendererMessage)` validates/encodes a versioned envelope, then queues one
complete JSON line. It does not promise that the renderer has read/applied it.
`trySend(RendererMessage): bool` performs the same validation without waiting:
`true` means the entire line was accepted; `false` means temporary outbound
capacity pressure and leaves the queue unchanged. Retain that message and retry
after servicing I/O. Invalid data, a mismatched protocol, an oversized line or a
dead peer still throws; these are not a `false` capacity result. The strict
`send()` API continues to throw when capacity is exhausted.

Both methods and `getPendingWriteBytes(): int` are part of
`RendererTransportInterface`; custom transports implement them too. The shared
`RendererClient` forwards the nonblocking admission and pending-byte APIs.
Pending bytes measure only PHP's unwritten queue, not receiver acceptance or
presentation. A zero count is not an ACK.

Hello/shutdown belong to the lifecycle and cannot be sent manually. Application
payloads remain opaque to this transport; Presenter owns retained operations and
generation sequencing.

`pollEvents()` services one bounded I/O pass and returns a list of typed events.
Its default wait is zero. Tools may use a finite optional wait of up to one second.
`stream_select()` and monotonic `hrtime()` deadlines avoid busy waiting.
Each pipe has its own byte budget so a noisy stderr cannot starve stdout or writes.
Outgoing partial writes retain their exact remainder and ordering. Partial stdout
lines remain buffered, coalesced lines are all parsed, and whitespace-only lines
are ignored. EOF with an unfinished JSON line is a protocol violation.

Defaults in `RendererProcessConfig`:

| Limit | Default |
| --- | --- |
| Work per pipe per poll | 64 KiB |
| Outbound queue | 8 MiB |
| NDJSON line, including newline | 4 MiB |
| Pending events | 1024 events and 8 MiB encoded data |
| Diagnostic stderr tail | 16 KiB |

Limits and timeouts are injectable and validated. A full outbound buffer declines
the new message without changing previously queued bytes (`trySend()` returns
false; `send()` throws). The retained producer additionally uses a 1 MiB pending
high-water mark, bounded 32-packet/32-pass work and acknowledgement windows and at
most two unacknowledged complete frames,
rather than treating the transport's 8 MiB capacity as an upload target. Its
[resumable upload budget](presentation.md#nonblocking-upload-and-coalescing) keeps
a valid slow reader from causing a whole-map queue overflow. Incoming overflow,
malformed JSON, missing fields, unsupported versions/types, and duplicate ready
are fatal protocol errors, never silently dropped data. A child exit with unwritten
bytes is a failure. Key strings are protocol data, with no `KeyCode` or action mapping.

## Project Text Queries

Protocol 2 optionally negotiates `text_layout`, `text_block_layout`, `canvas_labels`,
`canvas_label_instances`, `canvas_text_180`, `world_canvas` and `canvas_viewport_fit`.
Their presence does not make them mandatory for existing
sessions. The Engine's typed text query path requires advertised `text_layout`;
it never substitutes installed machine fonts or terminal grid text for a
missing project face or unsupported capability.

`RendererClient` and `RendererRuntime` expose
`requestTextPreparation(TextSpec): ?RendererTextPreparationRequest` and
`releaseTextPreparation(RendererTextPreparationRequest): void`. Supply a
resolved whole label, locale, logical-pixel size, foreground, optional glyph
effects and an ordered list of `FontReference` values. Font references are safe
asset-root-relative paths with an explicit collection face, not image hashes
or installed font names. With `text_block_layout`, a spec can supply an optional
`wrapWidth` and `lineHeight` in logical pixels. The renderer shapes the block
and wraps words, with cluster breaks for overlong words. Renderer owns
decoding and shaping; the DTO does not
open font files. A request returns immediately: `null` means the outbound line
was not admitted under backpressure, so retry on a later update. A ticket's
`getResult()` performs no I/O and returns `null` while pending, then an immutable
`TextMeasurement` containing the opaque session layout ID and `TextMetrics`.
Preparation refusal throws `RendererTextPreparationException` with the actual
resource diagnostic when reading the ticket; it does not fail the connection.

The normal broker pump correlates strict `text_prepared`,
`text_prepare_failed` and `text_released` replies. It validates the entire batch
before admission and keeps input, lifecycle and retained acknowledgement queues
intact. Queries never increment retained generations or emit a `FRAME`.
Reserved query fields on unrelated events are now rejected rather than ignored;
all established event fields and low-level protocol-1 compatibility remain.
Metrics include advance, baseline, line bounds, nullable ink bounds and effect-expanded
paint bounds. Signed finite bearings are not canvas-placement rectangles;
nonnegative extents are bounded at 16,384 logical pixels.

A canvas label can reveal a prepared layout through the negotiated
`canvas_text_reveal` capability. Supply a source UTF-8 byte count as
`visibleBytes`. The renderer keeps the measured positions and paints only
complete shaped clusters within that prefix. The label can change its prefix
without a new preparation request.

At most 64 tickets/cleanup slots may be outstanding. Release unused pending or
prepared tickets. Cancelling pending work keeps its slot until the reply arrives
and safely releases any late result. Shared cached handles remain live until
their final owner releases them; cleanup waits for unresolved replies which
could share a handle. Write backpressure retains bounded cleanup for a later
pump, without spinning. A refused ticket owns no layout and can be discarded.
Window close, fatal transport failure, shutdown and restart retire live
ownership. Request identities remain distinct across restarts, and foreign or
stale replies/tickets are rejected. Layout IDs are never saved or authored
resource identities.

This implements typed measurement and lifetime support, not the Engine's
world-canvas/label frame producer or font-role/map-sign authoring. Advertising
the drawing capabilities does not manufacture those consumers. Whole-label
shaping, project-font admission and native painting remain Renderer-owned.

`CanvasLabel` may place the same measurement upright or with `rotation: 180`.
The optional wire field is omitted for upright labels; other angles are refused.
Half-turn placement requires negotiated `canvas_text_180` together with
`graphical_canvas`, `canvas_labels` and `text_layout`. Unsupported presentation
is refused before retained state changes, in screen, overlay and world-canvas
paths. Rotation belongs to placement, not the text/font specification or saved
identity. The logical measured line box supplies its pivot; reflected paint
bearings include antialiasing and asymmetric glyph effects. Clips stay in canvas
space and opacity applies to the complete label. Clipping or invisibility never
excuses paint outside the surface. Overlay composition preserves orientation.
Legacy grid text and Terminal are unchanged.

Half-turn support does not itself establish full card-table acceptance.

`canvas_label_instances` separately negotiates bounded reuse of measured
layouts: at most 1,024 label placements across all canvas roots, alongside the
unchanged 64 canvas grid-layer pool. The old coupling of placements to grid
layers is removed only with this capability. Without it, the complete candidate
still admits at most 64 grid layers and labels combined, including screen
overlays and world groups; rejection precedes retained-state mutation. The
capability requires protocol 2, `graphical_canvas`, `canvas_labels` and
`text_layout`. Label IDs remain independent, so replacement, selection,
orientation, removal, ordering and overlay protection do not modify the shared
measurement.

Prepare each distinct `TextSpec` once for its owner's lifetime, then use the
same immutable measurement at all required positions. Native raster preparation
already batches unique layout/density/orientation keys across canvas roots.
Neither a new placement nor a moved one creates a distinct text query or raster
key; density and orientation still distinguish their raster variants. The query
owner still permits 64 tickets/cleanup slots; font, layout, raster-memory, cold
work, scalar/run, retained-entity and transport bounds are unchanged. The
1,024-placement structural allowance is not permission to inflate those pools
or prepare one layout per occurrence. Full-table acceptance additionally
requires actual cold/warm raster, density and retained-generation qualification;
shrinking or omitting cards, baking labels or unmeasured limit increases are
not valid substitutes.

## Retained frame feedback

The V2 event stream includes:

```json
{"protocol":2,"type":"frame_ack","generation":1,"frame":1,"presented":true}
{"protocol":2,"type":"frame_rejected","generation":2,"expectedGeneration":1,"message":"base generation mismatch","resyncRequired":true}
{"protocol":2,"type":"resized"}
```

Each accepted packet advances generation. `presented: false` acknowledges staged
state; `presented: true` acknowledges its atomic promotion to the visible state,
not physical monitor scanout. The shared client coalesces ACKs into the latest
staging and presentation progress: at most two pending slots, one per `presented`
value, rather than one event per chunk. `drainFrameAcknowledgements()` drains only
those slots without I/O or consuming input/lifecycle events. `drainEvents()`
returns ordered lifecycle events followed by the coalesced ACKs. Runtime forwards
them to `RendererPresentation::acknowledge()`; keys remain in the input queue.

Uploads target 32 KiB chunks and remain within the 4 MiB line limit. Intermediate
packets use `present: false`; only the final `present: true` publishes the complete
candidate. If an update only adds or removes asset holds, every packet uses
`present: false`. The renderer commits those requests on arrival and keeps the
current picture on screen. The final acknowledgement completes the update.
A reset always presents its final packet, even when it contains only holds.
The receiver checks its text-layer and label limits on every staged
packet, so a transaction sends its removals before its additions: no staged packet
holds both the old screen's layers and the new one's, which together could exceed
a limit neither screen does. Native validation failures keep the prior visible state and request
resynchronization. Non-reset packets require the current `baseGeneration`;
reset packets ignore a mismatched base but still require a newer generation.
See [atomic staging and limits](presentation.md#retained-operations-and-generations).

Runtime logs rejected packets from the current delivery window and requests one
reset per drained batch, rebased above the local generation and the highest
`expectedGeneration` reported for those packets. Resize and rejection in the
same drain share one invalidation. Delayed rejections of abandoned or already
presented generations do not trigger another reset.

If pending delivery makes neither partial-write nor ACK progress for
`RetainedPresentation::ACK_TIMEOUT_SECONDS` (2.0 seconds), the next present
requests a reset even when content is unchanged or the pipe cannot accept the
first packet. Recovery still obeys queue capacity and leaves partially written
lines intact. An actual send failure propagates as a transport error.

Removed indefinite reset retries. The first rejection or delivery timeout starts
a recovery period on the monotonic clock. A displayed frame from the current
window clears it. If another rejection or timeout arrives after one full
acknowledgement interval without a displayed frame, the sender reports a
protocol error and the game uses its existing failure cleanup. A staging ACK
or an old ACK cannot clear the recovery period. A replacement that is making
write or acknowledgement progress can finish, including a multi-packet world.

A native `resized` event requests one resend on the next present, not a logical
grid resize. Explicit `RendererRuntime::restart()` cleans up the old peer and
starts a new presentation session from generation 0 without restarting gameplay.
Runtime does not automatically restart a crashed child. Malformed feedback and
transport/protocol failures remain errors; Runtime also treats native `error`
events as failures rather than confusing them with recoverable frame rejection.
Wire size and successful pipe delivery do not establish native resource
acceptance. See the separate [internal world source budget](presentation.md#internal-world-source-budget)
and its retained-text fallback.

## Reading battle frame traces

With latency tracing enabled, match a queued presentation to the renderer's
frame callbacks by `frame` within one renderer session. Use `generation` for
transport acknowledgements. In a battle, group queued frames by
`composition.drawing_frame`. Each group begins with a drawing update and
includes any asset holds or releases that carry that drawing forward unchanged.
Look for the first `paint_end` in the group. A replacement before paint may
still carry the same drawing. Paint completion measures CPU work and cannot
establish when a monitor displayed the result.

During active command playback, the drawing records `command_tick` and the
scheduled `impact_tick` on the command clock. The `source_frame` and
`target_frame` fields identify the authored effect frames at that tick. A lane
outside its active interval has a null frame. These fields remain local to the
trace. They do not change the wire format or control battle timing.

## Asset hold feedback

Battle entry declares resources before its first incoming frame and services hold
feedback through the same shared client. `SceneFrameReadinessInterface` gates frame
composition while resource-only transactions preserve the last complete scene.
The entry barrier has no deadline; an explicit refusal raises the existing
renderer-session error with asset/reason detail, without advancing combat or adding
another error UI. Scene stop/reconfigure releases its own leases. This differs from
the command consumer's separately documented finite preparation policy.

`asset_holds` is a protocol 2 event subscription. A host must explicitly include
it in hello `requiredCapabilities`; advertising it alone never changes the event
stream. The isolated pipeline candidate's shared GPUI registration includes that
requirement, so ordinary graphical launch subscribes through the same handshake.
A peer without an eligible worker refuses startup; Terminal/custom-runtime
contracts remain explicit. Normal installed Game/Engine remain unchanged.

Retained put/remove operations use kind `asset_hold`. A put carries a positive
revision up to 9007199254740991, an asset-relative UTF-8 path of at most 4096
bytes, optional `sourceRect`, `base`, boolean `reread`, and paired `drawSize`/`canvas`.
Drawing extents are positive finite logical units up to16384. Canvas dimensions
are integers1..16384 with native|contain fitting, supplied before incoming art.
The declared geometry belongs to immutable preparation identity and transaction
byte accounting; invalid pairs use invalid_draw_size/invalid_canvas.
Omitted crop means
the whole image; explicit null is invalid. Base operations use the same canvas
semantics. The existing 256-byte retained id, frame-operation, line and queue
bounds apply, with at most 1024 unique final leases. The shared fixture is
`tests/Fixtures/Renderer/asset-holds-wire-fixture.json`.

Committing `frame_ack` replies may carry paired `holds` and `holdCapacity`
fields. Asynchronous transitions arrive as `asset_holds` events. Each status
correlates immutable `(id, revision, attempt)` and reports pending, held,
refused, or ended/changed. Candidate fixture5 replaces separate region/base
capacity stores with one `holdCapacity` object: integer `bytes`, `limitBytes`,
`count`, `limitCount` and `owners`. Owners are exactly `held`, `foreground`,
`staging`, `cache`, each with nonnegative integer bytes/count; only staging also
has positive `limitBytes`. Aggregate bytes/count equal checked four-owner sums;
integer overflow, missing/unknown fields, wrong types and the old two-store shape
are refused before lease state changes. Usage above a newly lowered limit is a
valid observation and grants no new allocation. Per-lease `regionBytes` and
`baseBytes` remain observations of that request and cannot be summed as global
usage when representations are shared. No production numeric ceiling is selected
by the fixture's synthetic32MiB example. Shared-channel revision7 sealing and
paired native qualification remain open.
Schema and capability errors reject a batch; an unavailable or over-budget
resource is an explicit status, never a fabricated ready result.

The shared client validates the complete incoming batch before committing it.
It charges every resource reply's complete wire size and event count, applies
statuses in wire order, then keeps compact ACK progress in its existing two
slots. A later ACK without statuses cannot discard an earlier refusal. Old
revisions, attempts and delayed pending snapshots cannot overwrite current
completion. Asset events are consumed by the registry; gameplay input and
ordinary lifecycle events retain their separate queues.

The native transaction contract validates and collapses all hold operations to
the final desired set before admission. Net releases precede new reservations.
Staged reset chunks preserve the previously committed holds and jobs; only a
valid presenting reset chunk commits the complete replacement. Partial reset
ACKs carry no hold fields. Rejection or abandonment preserves the old set.

Renderer worker implementation, single-flight claims, true reread invalidation,
first-paint tracing and total memory overlap require native qualification. The
Engine wire tests establish sender and broker behavior only.

## Diagnostics and shutdown

Stderr is drained separately into a bounded tail. It cannot contaminate the
stdout JSON parser. `getDiagnostics()` and transport exceptions expose this tail;
exceptions also carry the available exit code and a bounded offending-line excerpt.
Renderer `error` events are surfaced to their caller; Runtime routes them to its
normal failure handling. Recoverable frame rejection uses `frame_rejected`.

Explicit shutdown queues the protocol shutdown after pending messages, flushes
them, closes stdin, and continues draining output until exit. After native close,
it drains that already-closing peer instead of sending another command. The default
graceful timeout is 3 seconds, longer than GPUI's 2-second output-drain deadline.
Failure to stop escalates to TERM then KILL, each with a default 250 ms deadline.
`proc_close()` is called only after observed exit, avoiding an unbounded wait on a
live child. Errors include diagnostic stderr and exit status. Repeated cleanup is
safe; destruction is best-effort and never throws. An OS refusing to reap a killed
child is reported, not hidden behind an infinite wait.

PHP's POSIX proc pipes are file-descriptor streams whose writes go directly to the
descriptor, not buffered stdio. They do not require `stream_set_write_buffer()`;
that unsupported setter must not be treated as a launch failure. See PHP's
[stream implementation](https://github.com/php/php-src/blob/PHP-8.4/main/streams/plain_wrapper.c).

## Tests and real renderer smoke

Automated tests use a deterministic PHP peer, not Rust, a desktop, or a sibling repo:

```sh
composer test -- --filter=RendererTransport
composer analyse
```

After building the reference renderer with `cargo build --locked`, run:

```sh
php tools/gpui-transport-smoke.php \
  --renderer=/absolute/path/to/gpui-renderer \
  --asset-root=/absolute/existing/assets
```

This completes hello/ready and graceful shutdown without sending a frame. For native
keyboard/window checks, add `--duration=60`. A blank focused native grid is expected.
Press keys in that window to see PHP-parsed JSON events on the tool's stdout.
Enter in the **launching terminal** requests graceful shutdown; Enter/q/Escape in
the **native window** are only key data. The duration deadline also requests shutdown.
Use the native close button to exercise `close_requested`. Lifecycle diagnostics go
to the tool's stderr. Paths are supplied explicitly; no game or renderer checkout
path is hardcoded into the transport or smoke tool.

When sharing a connection with input, use the [shared client](input-sources.md)
rather than independently consuming this transport's events. See
[runtime ownership](runtime.md), [styled row extraction](styled-presentation.md)
and [retained world rows](tile-batches.md) for the higher-level contracts.


#### Composite pixel sources

Protocol2 may advertise `canvas_source_pixels` as an optional drawing feature. It requires `graphical_canvas` and `canvas_compositing`; `sprite_source_rect` alone does not enable it. Composite `image` operations and `image_alpha` masks accept mutually exclusive normalized `source` or pixel-valued `sourcePixels` rectangles. Pixel origins must be finite and nonnegative, extents finite and positive, and the rectangle must fit the current decoded image. Fractional values are supported. Unsupported sessions must reject the field through the same negotiated-feature boundary; senders must not send it before negotiation. Whole-image omission remains supported.


#### Hold revision 6 transaction and event bounds

The recovered candidate asset-hold fixture is version5; the shared-channel copy
remains version4 pending the joint revision7 seal. A whole reset, including staged
chunks and discarded churn, carries at most4096 hold operations and4194304 bytes
of canonical typed-operation JSON. Exceeding either bound rejects that
transaction with `asset_hold transaction_limit` and preserves committed holds
and the visible scene. The Engine checks that its complete desired set can be
replayed within this bound before ownership changes or direct retained sends.

Waiting native events coalesce to the newest status of each current lease;
feedback carries at most1024 entries and optional refusal messages at most1024
UTF-8 bytes. The Engine preserves newer attempts while ignoring delayed older
snapshots. Native delivery runs outside resource, cache and event-state locks.
A backend without an eligible worker refuses a hello requiring asset_holds
before ready. Normal Game configuration remains unsubscribed.

The native parser’s recoverable nonfinite-field rejection remains an integration
gate. Its current arbitrary-precision envelope trial changed existing fractional
and signed-zero semantics. The shared header/raw-payload owner correction must
preserve those cases and return recoverable frame_rejected for an overflowing
hold base; no ordinary fatal error may stand in for that result.
