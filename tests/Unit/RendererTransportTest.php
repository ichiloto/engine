<?php

use Ichiloto\Engine\Diagnostics\LatencyTrace;
use Ichiloto\Engine\Rendering\Presentation\StyledPresentationFrame;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererEventType;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererMessageType;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererProtocolVersion;
use Ichiloto\Engine\Rendering\Transport\Enumerations\RendererTransportState;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererProcessExitedException;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererProtocolException;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererStartupException;
use Ichiloto\Engine\Rendering\Transport\Exceptions\RendererTransportException;
use Ichiloto\Engine\Rendering\Transport\Internal\RendererWriteBuffer;
use Ichiloto\Engine\Rendering\Transport\ProcessRendererTransport;
use Ichiloto\Engine\Rendering\Transport\RendererEvent;
use Ichiloto\Engine\Rendering\Transport\RendererGridConfig;
use Ichiloto\Engine\Rendering\Transport\RendererMessage;
use Ichiloto\Engine\Rendering\Transport\RendererProcessConfig;
use Ichiloto\Engine\Rendering\Transport\RendererSessionConfig;

/** Test-owned handles are explicitly cleaned even if an assertion fails. */
final class RendererTransportTestHandles
{
  public static array $transports = [];
}

trait RendererTransportTestCleanup
{
  // Stop capture writers before Pest's shared directory teardown.
  #[\PHPUnit\Framework\Attributes\After(1)]
  public function shutdownTestTransports(): void
  {
    foreach (RendererTransportTestHandles::$transports as $transport) {
      try { $transport->shutdown(); } catch (Throwable) { }
    }
    RendererTransportTestHandles::$transports = [];
    LatencyTrace::configure();
  }
}

uses(RendererTransportTestCleanup::class);

beforeEach(function () {
  LatencyTrace::configure();
});

function makeS2Transport(string $scenario = 'normal', array $overrides = [], ?string $capture = null): ProcessRendererTransport
{
  $command = [PHP_BINARY, __DIR__ . '/../Fixtures/Renderer/renderer-stub.php', $scenario];
  if ($capture !== null) { $command[] = $capture; }
  // Use the runtime startup budget unless the test is exercising a specific startup deadline.
  $transport = new ProcessRendererTransport(new RendererProcessConfig(...array_replace([
    'command' => $command, 'shutdownTimeout' => 0.5, 'terminationTimeout' => 0.1,
  ], $overrides)));
  RendererTransportTestHandles::$transports[] = $transport;
  return $transport;
}

function s2Session(): RendererSessionConfig
{
  return new RendererSessionConfig('Transport test', \getTestTemporaryDirectory());
}

it('uses v2 for hello ready frame key error and shutdown on the same transport', function () {
  $capture = createTestDirectory('renderer-v2-') . '/capture.ndjson';
  $transport = makeS2Transport('v2_events', capture: $capture);
  $transport->start(new RendererSessionConfig('V2', \getTestTemporaryDirectory(), protocol: RendererProtocolVersion::V2));
  $transport->send(new StyledPresentationFrame(1)->toRendererMessage());
  $events = s2Await($transport, fn($events) => count($events) === 3);
  expect(array_column($events, 'type'))->toBe([RendererEventType::READY, RendererEventType::KEY,
    RendererEventType::ERROR]);
  foreach ($events as $event) { expect($event->protocol)->toBe(RendererProtocolVersion::V2); }
  expect($events[1]->key)->toBe('up')->and($events[2]->message)->toBe('recoverable');
  $transport->shutdown();
  $messages = array_map(fn($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($capture, FILE_IGNORE_NEW_LINES));
  expect(array_column($messages, 'protocol'))->toBe([2, 2, 2])
    ->and(array_column($messages, 'type'))->toBe(['hello', 'frame', 'shutdown'])
    ->and($messages[1]['textLayers'])->toBe([])
    ->and($transport->getDiagnostics())->toContain('graceful shutdown');
});

it('receives v2 native close and drains the peer without an unnecessary shutdown message', function () {
  $transport = makeS2Transport('close_wait');
  $transport->start(new RendererSessionConfig('V2 close', \getTestTemporaryDirectory(), protocol: RendererProtocolVersion::V2));
  $transport->pollEvents();
  $transport->send(new StyledPresentationFrame(1)->toRendererMessage());
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->type)->toBe(RendererEventType::CLOSE_REQUESTED)
    ->and($events[0]->protocol)->toBe(RendererProtocolVersion::V2)
    ->and($transport->shutdown())->toBe(0);
});

it('rejects mixed application sends without consuming outbound capacity', function ($version) {
  $transport = makeS2Transport();
  $transport->start(new RendererSessionConfig('Mixed', \getTestTemporaryDirectory(), protocol: $version));
  $other = $version === RendererProtocolVersion::V1 ? RendererProtocolVersion::V2 : RendererProtocolVersion::V1;
  expect(fn() => $transport->send(new RendererMessage(RendererMessageType::FRAME, [], $other)))
    ->toThrow(RendererProtocolException::class);
  expect($transport->getPendingWriteBytes())->toBe(0)->and($transport->isRunning())->toBeTrue();
})->with([RendererProtocolVersion::V1, RendererProtocolVersion::V2]);

it('rejects mixed events after ready in either session version', function ($version) {
  $transport = makeS2Transport('mixed');
  $transport->start(new RendererSessionConfig('Mixed', \getTestTemporaryDirectory(), protocol: $version));
  $transport->pollEvents();
  $transport->send(new RendererMessage(RendererMessageType::FRAME, [], $version));
  expect(fn() => s2Await($transport, fn() => false))->toThrow(RendererProtocolException::class);
})->with([RendererProtocolVersion::V1, RendererProtocolVersion::V2]);

it('accepts only the pre-session v1 error exception during v2 startup', function ($scenario, $message) {
  $transport = makeS2Transport($scenario);
  expect(fn() => $transport->start(new RendererSessionConfig('V2', \getTestTemporaryDirectory(), protocol: RendererProtocolVersion::V2)))
    ->toThrow(RendererStartupException::class, $message);
  expect($transport->isRunning())->toBeFalse();
})->with([
  ['startup_error', 'hello rejected'], ['pre_session_error', 'hello rejected'],
  ['pre_session_key', 'protocol'], ['ready_mixed', 'protocol'],
]);

function s2ApplicationMessage(string $token = 'test', string $data = '', RendererProtocolVersion $protocol = RendererProtocolVersion::V1): RendererMessage
{
  // Opaque test payloads exercise byte transport, not graphics/frame generation.
  return new RendererMessage(RendererMessageType::FRAME, ['token' => $token, 'data' => $data], $protocol);
}

function s2Await(ProcessRendererTransport $transport, callable $done): array
{
  $events = [];
  $deadline = hrtime(true) + 2_000_000_000;
  do {
    array_push($events, ...$transport->pollEvents(0.01));
    if ($done($events)) { return $events; }
  } while (hrtime(true) < $deadline);
  throw new RuntimeException('Test event deadline exceeded.');
}

function getS2StartupRecords(array $records): array
{
  return array_values(array_filter($records, static fn($record) => str_starts_with($record['stage'], 'transport.startup.')));
}

it('traces bounded startup milestones without consuming events or changing restart and shutdown', function ($scenario, $protocol, $budget) {
  $this->records = [];
  $this->traceTime = 1_000_000_000;
  LatencyTrace::configure(function (array $record): void { $this->records[] = $record; },
    function (): int { return $this->traceTime += 1_000_000; });
  $session = new RendererSessionConfig('Private startup title', \getTestTemporaryDirectory(), protocol: $protocol);
  $transport = makeS2Transport($scenario, ['ioBudgetBytes' => $budget]);
  $startupTimeout = new RendererProcessConfig([PHP_BINARY])->startupTimeout;
  $helloBytes = strlen($session->hello()->encode());
  for ($attempt = 0; $attempt < 2; $attempt++) {
    $transport->start($session);
    expect($transport->getState())->toBe(RendererTransportState::RUNNING)->and($transport->isRunning())->toBeTrue();
    $records = array_slice(getS2StartupRecords($this->records), $attempt * 5);
    expect(array_column($records, 'stage'))->toBe([
      'transport.startup.begin', 'transport.startup.child.launched', 'transport.startup.hello.queued',
      'transport.startup.hello.pipe_drained', 'transport.startup.ready.accepted',
    ])->and($records[0]['timeout_seconds'])->toBe($startupTimeout)->and($records[0]['protocol'])->toBe($protocol->value);
    expect($records[1]['child_pid'])->toBeGreaterThan(0)->and($records[1]['child_running'])->toBeTrue()
      ->and($records[1]['state'])->toBe(RendererTransportState::STARTING->name)
      ->and($records[1]['child_exit_code'])->toBe(-1)->and($records[1]['child_signaled'])->toBeFalse()
      ->and($records[1]['stdout_bytes'])->toBe(0)->and($records[1]['diagnostic_bytes'])->toBe(0);
    expect($records[2]['bytes'])->toBe($helloBytes)->and($records[2]['pending_bytes'])->toBe($helloBytes)
      ->and($records[3]['bytes'])->toBe($helloBytes)->and($records[3]['pending_bytes'])->toBe(0)
      ->and($records[4]['protocol'])->toBe($protocol->value)->and($transport->getPendingWriteBytes())->toBe(0);
    foreach ($records as $index => $record) {
      if ($index > 0) { expect($record['at_ns'])->toBeGreaterThan($records[$index - 1]['at_ns']); }
    }
    $encoded = json_encode($records, JSON_THROW_ON_ERROR);
    expect($encoded)->not->toContain($session->title, 'assetRoot', 'command', 'environment', 'received');
    expect($encoded)->not->toContain(json_encode($session->assetRoot, JSON_THROW_ON_ERROR));
    $events = s2Await($transport, fn($events) => count($events) === ($scenario === 'ready_key' ? 2 : 1));
    expect(array_column($events, 'type'))->toBe($scenario === 'ready_key'
      ? [RendererEventType::READY, RendererEventType::KEY] : [RendererEventType::READY]);
    if ($scenario === 'ready_key') { expect($events[1]->key)->toBe('W'); }
    expect($transport->shutdown())->toBe(0)->and($transport->shutdown())->toBe(0)
      ->and($transport->getState())->toBe(RendererTransportState::STOPPED);
    expect(getS2StartupRecords($this->records))->toHaveCount(($attempt + 1) * 5);
  }
})->with([
  ['normal', RendererProtocolVersion::V1, 65536],
  ['ready_key', RendererProtocolVersion::V2, 11],
  ['chunked', RendererProtocolVersion::V2, 11],
]);

it('records startup failure evidence before cleanup changes child state or exit status', function ($scenario, $diagnostic, $stdout, $running, $exitCode, bool $delayChild = false, bool $delayLaunchObservation = false) {
  $this->records = [];
  $this->traceTime = 1_000_000_000;
  $overrides = ['startupTimeout' => $scenario === 'startup_timeout' ? 0.15 : 1.0, 'diagnosticBufferBytes' => 8];
  if ($delayChild) {
    // Delay peer initialization without changing the transport's real deadline or process ownership.
    $overrides['command'] = [PHP_BINARY, '-r', 'usleep(500000); $argv = array_slice($argv, 1); require $argv[0];',
      __DIR__ . '/../Fixtures/Renderer/renderer-stub.php', $scenario];
  }
  $transport = makeS2Transport($scenario, $overrides);
  $beforeCleanup = null;
  LatencyTrace::configure(function (array $record) use ($transport, &$beforeCleanup, $delayLaunchObservation): void {
    $this->records[] = $record;
    if ($delayLaunchObservation && $record['stage'] === 'transport.startup.child.launched') {
      // Consume the existing startup budget before any I/O, deterministically exercising queued HELLO.
      usleep(200000);
    }
    if ($record['stage'] === 'transport.startup.failed') {
      $beforeCleanup = [
        'state' => $transport->getState(),
        'signal' => new ReflectionProperty($transport, 'terminationSignal')->getValue($transport),
        'stdin_open' => isset(new ReflectionProperty($transport, 'pipes')->getValue($transport)[0]),
      ];
    }
  }, function (): int { return $this->traceTime += 1_000_000; });
  $started = hrtime(true);
  try {
    $transport->start(s2Session());
    test()->fail('Expected startup failure');
  } catch (RendererStartupException $error) {
    expect($error->exitCode)->toBe($exitCode)->and($error->diagnostics)->toBe(substr($diagnostic, -8));
    expect($error->getMessage())->toContain($scenario === 'startup_timeout' ? 'Timed out' :
      ($scenario === 'early_exit' ? 'process exited' : 'rejected startup'));
  }
  expect((hrtime(true) - $started) / 1e9)->toBeLessThan(1.5);
  $records = getS2StartupRecords($this->records);
  $stages = array_column($records, 'stage');
  expect(array_slice($stages, 0, 3))->toBe([
    'transport.startup.begin', 'transport.startup.child.launched', 'transport.startup.hello.queued',
  ])->and(end($stages))->toBe('transport.startup.failed');
  $helloBytes = strlen(s2Session()->hello()->encode());
  $pendingHelloBytes = $helloBytes;
  expect($records[0]['timeout_seconds'])->toBe($overrides['startupTimeout'])
    ->and($records[2]['bytes'])->toBe($helloBytes)->and($records[2]['pending_bytes'])->toBe($helloBytes);
  foreach ($this->records as $record) {
    if ($record['stage'] !== 'transport.drain') { continue; }
    expect($record['written_bytes'])->toBeGreaterThanOrEqual(0)->toBeLessThanOrEqual($pendingHelloBytes);
    $pendingHelloBytes -= $record['written_bytes'];
    expect($record['pending_bytes'])->toBe($pendingHelloBytes);
  }
  $failure = end($records);
  expect($failure['pending_bytes'])->toBe($pendingHelloBytes);
  if ($scenario === 'startup_timeout') {
    expect($error->reason)->toContain($pendingHelloBytes > 0 ? 'hello still queued' : 'no ready reply');
  }
  if ($delayLaunchObservation) { expect($pendingHelloBytes)->toBe($helloBytes); }
  if ($running) {
    expect($stages)->toBe([
      'transport.startup.begin', 'transport.startup.child.launched', 'transport.startup.hello.queued',
      ...($scenario !== 'startup_timeout' || $pendingHelloBytes === 0 ? ['transport.startup.hello.pipe_drained'] : []),
      ...($scenario === 'ready_error' ? ['transport.startup.ready.accepted'] : []),
      'transport.startup.failed',
    ]);
  }
  expect($failure['state'])->toBe(RendererTransportState::STARTING->name)
    ->and($failure['child_pid'])->toBe($records[1]['child_pid'])
    ->and($failure['child_running'])->toBe($running)->and($failure['child_signaled'])->toBeFalse()
    ->and($failure['child_exit_code'])->toBe($running ? -1 : $exitCode)
    ->and($failure['exit_code'])->toBe($running ? null : $exitCode)
    ->and($failure['stdout_bytes'])->toBe(strlen($stdout))->and($failure['stdout_buffer_bytes'])->toBe(0)
    ->and($failure['diagnostic_bytes'])->toBe(strlen($diagnostic))
    ->and($failure['diagnostic_buffer_bytes'])->toBe(min(8, strlen($diagnostic)));
  expect($beforeCleanup)->toBe(['state' => RendererTransportState::STARTING, 'signal' => 0, 'stdin_open' => $running]);
  if ($running && $scenario !== 'startup_timeout') { expect($failure['pending_bytes'])->toBe(0); }
  expect(json_encode($records, JSON_THROW_ON_ERROR))->not->toContain(...array_filter([
    $diagnostic, 'hello rejected', 'startup frame rejected', 'command', 'assetRoot', 'environment',
  ]));
  expect($failure['at_ns'])->toBeGreaterThan($records[count($records) - 2]['at_ns'])
    ->and($transport->getState())->toBe(RendererTransportState::FAILED)
    ->and($transport->getExitCode())->toBe($exitCode)->and($transport->isRunning())->toBeFalse()
    ->and(new ReflectionProperty($transport, 'process')->getValue($transport))->toBeNull()
    ->and(new ReflectionProperty($transport, 'pipes')->getValue($transport))->toBe([]);
  expect(array_count_values($stages)['transport.startup.failed'])->toBe(1);
  $transport->shutdown(); $transport->shutdown();
})->with([
  ['startup_timeout', '', '', true, 143],
  'startup_timeout with 500ms delayed child' => ['startup_timeout', '', '', true, 143, true],
  'startup_timeout before HELLO drain' => ['startup_timeout', '', '', true, 143, false, true],
  ['startup_error', 'startup diagnostic', "{\"protocol\":1,\"type\":\"error\",\"message\":\"hello rejected\"}\n", true, 143],
  ['ready_error', '', "{\"protocol\":1,\"type\":\"ready\"}\n{\"protocol\":1,\"type\":\"error\",\"message\":\"startup frame rejected\"}\n", true, 143],
  ['early_exit', 'early startup failure', '', false, 23],
]);

it('leaves startup observations and the diagnostic clock unused when tracing is disabled', function ($scenario) {
  LatencyTrace::configure(null, fn() => throw new LogicException('Disabled trace clock must not be read.'));
  $transport = makeS2Transport($scenario, ['startupTimeout' => $scenario === 'startup_timeout' ? 0.15 : 1.0]);
  if ($scenario === 'normal') {
    $transport->start(s2Session());
    expect($transport->pollEvents()[0]->type)->toBe(RendererEventType::READY);
    expect($transport->shutdown())->toBe(0);
  } else {
    expect(fn() => $transport->start(s2Session()))->toThrow(RendererStartupException::class);
    expect($transport->getState())->toBe(RendererTransportState::FAILED)
      ->and($transport->getExitCode())->toBe($scenario === 'early_exit' ? 23 : 143);
    if ($scenario === 'startup_timeout') { expect($transport->getDiagnostics())->toBe(''); }
  }
  expect(new ReflectionProperty($transport, 'startupStatus')->getValue($transport))->toBeNull()
    ->and(new ReflectionProperty($transport, 'startupHelloBytes')->getValue($transport))->toBeNull()
    ->and(new ReflectionProperty($transport, 'startupStdoutBytes')->getValue($transport))->toBe(0)
    ->and(new ReflectionProperty($transport, 'startupDiagnosticBytes')->getValue($transport))->toBe(0)
    ->and($transport->isRunning())->toBeFalse();
})->with(['normal', 'startup_timeout', 'startup_error', 'early_exit']);

it('starts a direct child, validates hello, and releases it on idempotent shutdown', function () {
  $capture = createTestDirectory('renderer argv space-') . '/capture.ndjson';
  $transport = makeS2Transport(capture: $capture);
  expect($transport->isRunning())->toBeFalse();
  $transport->start(s2Session());
  expect($transport->isRunning())->toBeTrue()->and($transport->getState())->toBe(RendererTransportState::RUNNING);
  expect($transport->pollEvents()[0]->type)->toBe(RendererEventType::READY);
  expect($transport->shutdown())->toBe(0)->and($transport->shutdown())->toBe(0)
    ->and($transport->isRunning())->toBeFalse()->and($transport->getState())->toBe(RendererTransportState::STOPPED);
  $lines = explode("\n", trim(file_get_contents($capture)));
  expect($lines)->toHaveCount(2);
  expect(json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR))->toBe([
    'protocol' => 1, 'type' => 'hello', 'title' => 'Transport test',
    'assetRoot' => realpath(\getTestTemporaryDirectory()),
    'grid' => ['columns' => 80, 'rows' => 24, 'cellWidth' => 16, 'cellHeight' => 24],
  ])->and(json_decode($lines[1], true, flags: JSON_THROW_ON_ERROR))->toBe(['protocol' => 1, 'type' => 'shutdown']);
  expect($transport->getDiagnostics())->toContain('graceful shutdown');
  $transport->start(s2Session());
  expect($transport->isRunning())->toBeTrue();
});

it('rejects send before start, double start, and manual lifecycle messages', function () {
  $transport = makeS2Transport();
  expect(fn() => $transport->send(s2ApplicationMessage()))->toThrow(RendererTransportException::class);
  $transport->start(s2Session());
  expect(fn() => $transport->start(s2Session()))->toThrow(RendererTransportException::class);
  foreach ([RendererMessageType::HELLO, RendererMessageType::SHUTDOWN] as $type) {
    expect(fn() => $transport->send(new RendererMessage($type)))->toThrow(RendererTransportException::class);
  }
});

it('keeps the original deadline through the final startup I/O pass', function () {
  $transport = makeS2Transport('normal', ['startupTimeout' => 0.5]);
  LatencyTrace::configure(static function (array $record): void {
    if ($record['stage'] === 'transport.startup.ready.accepted') {
      usleep(550000);
    }
  });
  expect(fn() => $transport->start(s2Session()))
    ->toThrow(RendererStartupException::class, 'ready received but startup did not finish');
  expect($transport->isRunning())->toBeFalse();
});

it('preserves ready and key delivered in one startup read', function () {
  $transport = makeS2Transport('ready_key');
  $transport->start(s2Session());
  $events = s2Await($transport, fn($events) => count($events) === 2);
  expect(array_column($events, 'type'))->toBe([RendererEventType::READY, RendererEventType::KEY])
    ->and($events[1]->key)->toBe('W');
});

it('surfaces typed events in order and ignores blank lines without action policy', function () {
  $transport = makeS2Transport('all_events');
  $transport->start(s2Session());
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => count($events) === 4);
  expect(array_column($events, 'type'))->toBe([RendererEventType::READY, RendererEventType::KEY,
    RendererEventType::ERROR, RendererEventType::CLOSE_REQUESTED]);
  expect($events[1]->key)->toBe('up')->and($events[2]->message)->toBe('recoverable')
    ->and($transport->isRunning())->toBeTrue();
});

it('rejects startup errors, timeouts, and early exit with diagnostics and released resources', function ($scenario, $diagnostic) {
  $transport = makeS2Transport($scenario, ['startupTimeout' => $scenario === 'startup_timeout' ? 0.15 : 1.0]);
  $start = hrtime(true);
  try {
    $transport->start(s2Session());
    test()->fail('Expected startup failure');
  } catch (RendererStartupException $error) {
    if ($scenario === 'startup_timeout') {
      expect($error->diagnostics)->toBe('')->and($error->getMessage())->toContain('Timed out');
    } else {
      expect($error->diagnostics)->toContain($diagnostic)->and($error->getMessage())->toContain($diagnostic);
    }
  }
  expect((hrtime(true) - $start) / 1e9)->toBeLessThan(1.5)
    ->and($transport->isRunning())->toBeFalse()->and($transport->getState())->toBe(RendererTransportState::FAILED);
  $transport->shutdown(); $transport->shutdown();
})->with([
  ['startup_error', 'startup diagnostic'], ['startup_timeout', ''], ['early_exit', 'early startup failure'],
]);

it('reports an unavailable executable as a startup failure', function () {
  $transport = makeS2Transport(overrides: ['command' => ['/nonexistent/ichiloto-renderer']]);
  expect(fn() => $transport->start(s2Session()))->toThrow(RendererStartupException::class);
  expect($transport->isRunning())->toBeFalse();
});

it('buffers chunked handshake and key lines until complete', function () {
  $transport = makeS2Transport('chunked', ['ioBudgetBytes' => 11]);
  $transport->start(s2Session());
  expect($transport->pollEvents()[0]->type)->toBe(RendererEventType::READY);
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->key)->toBe('W');
});

it('rejects protocol violations after startup and permits repeated cleanup', function ($scenario) {
  $transport = makeS2Transport($scenario, ['maxLineBytes' => 1024]);
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  expect(fn() => s2Await($transport, fn() => false))->toThrow(RendererProtocolException::class);
  expect($transport->isRunning())->toBeFalse();
  $transport->shutdown(); $transport->shutdown();
})->with(['malformed', 'nul_line', 'unsupported', 'unknown', 'missing_key', 'duplicate_ready', 'oversized']);

it('rejects a truncated EOF line and collects the final stderr tail before throwing', function () {
  $transport = makeS2Transport('incomplete', ['diagnosticBufferBytes' => 128, 'ioBudgetBytes' => 1024]);
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  try {
    s2Await($transport, fn() => false);
    test()->fail('Expected incomplete line violation');
  } catch (RendererProtocolException $error) {
    expect($error->getMessage())->toContain('incomplete NDJSON')->and($error->diagnostics)->toEndWith('FINAL-TAIL');
  }
});

it('surfaces the final complete event before a nonzero exit exception with final diagnostics', function () {
  $transport = makeS2Transport('nonzero', ['diagnosticBufferBytes' => 128, 'ioBudgetBytes' => 1024]);
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->key)->toBe('last-key');
  try {
    s2Await($transport, fn() => false);
    test()->fail('Expected exit failure');
  } catch (RendererProcessExitedException $error) {
    expect($error->exitCode)->toBe(7)->and($error->diagnostics)->toEndWith('FINAL-TAIL');
  }
});

it('detects an unexpected clean child exit', function () {
  $transport = makeS2Transport('exit');
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  expect(fn() => s2Await($transport, fn() => false))->toThrow(RendererProcessExitedException::class);
  expect($transport->getExitCode())->toBe(0)->and($transport->isRunning())->toBeFalse();
});

it('preserves close_requested at process exit without deciding that PHP should quit', function () {
  $transport = makeS2Transport('close_exit');
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => $transport->getState() === RendererTransportState::STOPPED);
  expect(array_column($events, 'type'))->toBe([RendererEventType::CLOSE_REQUESTED])
    ->and($transport->shutdown())->toBe(0)->and($transport->pollEvents())->toBe([]);
});

it('drains heavy stderr fairly into a bounded diagnostic tail', function () {
  $transport = makeS2Transport('stderr_flood', ['diagnosticBufferBytes' => 64]);
  $transport->start(s2Session()); $transport->pollEvents();
  expect(strlen($transport->getDiagnostics()))->toBe(64)->and($transport->getDiagnostics())->toEndWith('STARTUP-TAIL');
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->key)->toBe('after-stderr')->and(strlen($transport->getDiagnostics()))->toBe(64)
    ->and($transport->getDiagnostics())->toEndWith('RUNTIME-TAIL');
});

it('writes large queued messages through real pipe backpressure without losing bytes or order', function ($protocol) {
  $transport = makeS2Transport('slow_reader');
  $transport->start(new RendererSessionConfig('Backpressure', \getTestTemporaryDirectory(), protocol: $protocol));
  $transport->pollEvents();
  $data = str_repeat("alpha\nbeta", 150000);
  $transport->send(s2ApplicationMessage('first', $data, $protocol));
  $transport->send(s2ApplicationMessage('second', $data, $protocol));
  $transport->pollEvents();
  expect($transport->getPendingWriteBytes())->toBeGreaterThan(0);
  $events = s2Await($transport, fn($events) => count($events) === 2);
  expect(array_column($events, 'key'))->toBe(['first:' . hash('sha256', $data), 'second:' . hash('sha256', $data)])
    ->and($transport->getPendingWriteBytes())->toBe(0);
})->with([RendererProtocolVersion::V1, RendererProtocolVersion::V2]);

it('reports a full outbound queue without changing already accepted bytes', function () {
  $transport = makeS2Transport(overrides: ['maxLineBytes' => 1024, 'maxOutboundBytes' => 1024]);
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage('first', str_repeat('x', 700)));
  $pending = $transport->getPendingWriteBytes();
  expect($transport->trySend(s2ApplicationMessage('second', str_repeat('y', 700))))->toBeFalse()
    ->and($transport->getPendingWriteBytes())->toBe($pending)->and($transport->isRunning())->toBeTrue();
  expect(fn() => $transport->send(s2ApplicationMessage('second', str_repeat('y', 700))))->toThrow(RendererTransportException::class);
  expect($transport->getPendingWriteBytes())->toBe($pending);
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->key)->toStartWith('first:');
  expect($transport->trySend(s2ApplicationMessage('second', str_repeat('y', 700))))->toBeTrue();
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->key)->toStartWith('second:');
});

it('rejects unencodable and overlarge outbound messages before queuing', function () {
  $transport = makeS2Transport(overrides: ['maxLineBytes' => 1024]);
  $transport->start(s2Session()); $transport->pollEvents();
  expect(fn() => $transport->send(new RendererMessage(RendererMessageType::FRAME, ['invalid' => INF])))
    ->toThrow(RendererProtocolException::class);
  expect(fn() => $transport->send(s2ApplicationMessage(data: str_repeat('x', 2000))))->toThrow(RendererTransportException::class);
  expect($transport->getPendingWriteBytes())->toBe(0)->and($transport->isRunning())->toBeTrue();
});

it('bounds pending events and reports overflow instead of silently dropping', function () {
  $transport = makeS2Transport('event_flood', ['maxPendingEvents' => 2]);
  $transport->start(s2Session()); $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  expect(fn() => s2Await($transport, fn() => false))->toThrow(RendererProtocolException::class);
  expect($transport->isRunning())->toBeFalse();
});

it('forces bounded cleanup when shutdown is ignored or stdin is not consumed', function ($scenario) {
  $transport = makeS2Transport($scenario, ['shutdownTimeout' => 0.12, 'terminationTimeout' => 0.06]);
  $transport->start(s2Session()); $transport->pollEvents();
  if ($scenario === 'never_read') { $transport->send(s2ApplicationMessage(data: str_repeat('x', 1000000))); }
  $started = hrtime(true);
  expect(fn() => $transport->shutdown())->toThrow(RendererTransportException::class, 'shutdown timed out');
  expect((hrtime(true) - $started) / 1e9)->toBeLessThan(1.5)->and($transport->isRunning())->toBeFalse();
  $transport->shutdown(); $transport->shutdown();
})->with(['ignore_shutdown', 'never_read']);

it('reports nonzero shutdown while keeping further shutdown calls idempotent', function () {
  $transport = makeS2Transport('shutdown_nonzero');
  $transport->start(s2Session()); $transport->pollEvents();
  expect(fn() => $transport->shutdown())->toThrow(RendererProcessExitedException::class);
  expect($transport->getExitCode())->toBe(17)->and($transport->shutdown())->toBe(17);
});

it('rejects negative or nonfinite waits and configuration deadlines', function ($value) {
  expect(fn() => new RendererProcessConfig([PHP_BINARY], startupTimeout: $value))->toThrow(InvalidArgumentException::class);
  expect(fn() => makeS2Transport()->pollEvents($value))->toThrow(InvalidArgumentException::class);
})->with([-1.0, INF, NAN]);

it('validates process argv and session geometry at the boundary', function () {
  foreach ([[], [''], [PHP_BINARY, "bad\0arg"]] as $command) {
    expect(fn() => new RendererProcessConfig($command))->toThrow(InvalidArgumentException::class);
  }
  foreach ([0, -1, 513] as $columns) {
    expect(fn() => new RendererGridConfig(columns: $columns))->toThrow(InvalidArgumentException::class);
  }
  expect(fn() => new RendererSessionConfig("bad\ntitle", \getTestTemporaryDirectory()))->toThrow(InvalidArgumentException::class);
  expect(fn() => new RendererSessionConfig('test', 'relative/path'))->toThrow(InvalidArgumentException::class);
  expect(fn() => new RendererSessionConfig('test', __FILE__))->toThrow(InvalidArgumentException::class);
  expect(fn() => new RendererMessage(RendererMessageType::FRAME, ['protocol' => 2]))->toThrow(InvalidArgumentException::class);
});

it('rejects invalid event envelopes and required field types', function ($line) {
  expect(fn() => RendererEvent::fromJson($line))->toThrow(RendererProtocolException::class);
})->with([
  'garbage', '[]', '{"type":"ready"}', '{"protocol":"1","type":"ready"}',
  '{"protocol":1,"type":"unknown"}', '{"protocol":1,"type":"key","key":3}',
  '{"protocol":1,"type":"error"}', '{"protocol":1,"type":"error","message":false}',
]);

it('preserves the exact remainder across zero and short writes', function () {
  $buffer = new RendererWriteBuffer(100);
  $buffer->append("one\n"); $buffer->append("two\n");
  $buffer->flush(fn() => 0, 100);
  expect($buffer->pendingBytes())->toBe(8);
  $received = '';
  $buffer->flush(function ($chunk) use (&$received) { $received .= substr($chunk, 0, 2); return min(2, strlen($chunk)); }, 3);
  expect($received)->toBe('one')->and($buffer->pendingBytes())->toBe(5);
  $buffer->flush(function ($chunk) use (&$received) { $received .= $chunk; return strlen($chunk); }, 100);
  expect($received)->toBe("one\ntwo\n")->and($buffer->pendingBytes())->toBe(0);
});

it('reports failed writes without consuming their pending bytes', function () {
  $buffer = new RendererWriteBuffer(10); $buffer->append("test\n");
  expect(fn() => $buffer->flush(fn() => false, 10))->toThrow(RendererTransportException::class);
  expect($buffer->pendingBytes())->toBe(5);
});

it('fails startup when ready and error arrive in the same handshake batch', function () {
  $transport = makeS2Transport('ready_error');
  expect(fn() => $transport->start(s2Session()))->toThrow(RendererStartupException::class, 'startup frame rejected');
  expect($transport->isRunning())->toBeFalse();
});

it('bounds event memory as well as event count', function () {
  $transport = makeS2Transport('event_flood', ['maxPendingEventBytes' => 128]);
  $transport->start(s2Session());
  $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  expect(fn() => s2Await($transport, fn() => false))->toThrow(RendererProtocolException::class, 'event limit');
});

it('does not block a runtime poll on TERM grace when a malformed peer resists cleanup', function () {
  $transport = makeS2Transport('malformed_stubborn', ['terminationTimeout' => 0.3]);
  $transport->start(s2Session());
  $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  $deadline = hrtime(true) + 2_000_000_000;
  $failed = false;
  do {
    $start = hrtime(true);
    try {
      $transport->pollEvents(0.01);
    } catch (RendererProtocolException) {
      $failed = true;
    }
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(0.2);
  } while (! $failed && hrtime(true) < $deadline);
  expect($failed)->toBeTrue()->and($transport->isRunning())->toBeFalse();
});

it('drains a native-close style exit without sending shutdown to a closing peer', function () {
  $capture = createTestDirectory('renderer-close-') . '/capture.ndjson';
  $transport = makeS2Transport('close_wait', capture: $capture);
  $transport->start(s2Session());
  $transport->pollEvents();
  $transport->send(s2ApplicationMessage());
  $events = s2Await($transport, fn($events) => count($events) === 1);
  expect($events[0]->type)->toBe(RendererEventType::CLOSE_REQUESTED);
  expect(fn() => $transport->send(s2ApplicationMessage()))->toThrow(RendererTransportException::class);
  expect($transport->shutdown())->toBe(0);
  expect(file_get_contents($capture))->not->toContain('"type":"shutdown"');
});

it('performs best-effort destructor cleanup without leaving the child running', function () {
  $transport = makeS2Transport();
  $transport->start(s2Session());
  $process = new ReflectionProperty($transport, 'process')->getValue($transport);
  RendererTransportTestHandles::$transports = [];
  unset($transport);
  expect(is_resource($process))->toBeFalse();
});

it('flushes a full application queue before shutdown and retains the final reply', function () {
  $transport = makeS2Transport(overrides: ['maxLineBytes' => 1024, 'maxOutboundBytes' => 1024]);
  $transport->start(s2Session());
  $transport->pollEvents();
  $data = str_repeat('x', 1024 - strlen(s2ApplicationMessage('queued')->encode()));
  $transport->send(s2ApplicationMessage('queued', $data));
  expect($transport->getPendingWriteBytes())->toBe(1024);
  expect($transport->shutdown())->toBe(0);
  expect($transport->pollEvents()[0]->key)->toBe('queued:' . hash('sha256', $data));
});

it('reports unsent bytes and exit diagnostics when the child exits under backpressure', function () {
  $transport = makeS2Transport('exit_pending');
  $transport->start(s2Session());
  $transport->pollEvents();
  $transport->send(s2ApplicationMessage(data: str_repeat('x', 1000000)));
  try {
    s2Await($transport, fn() => false);
    test()->fail('Expected failed pending output');
  } catch (RendererTransportException $error) {
    expect($error->getMessage())->toContain('pending')->and($error->exitCode)->toBe(7)
      ->and($error->diagnostics)->toContain('without reading');
  }
  expect($transport->getPendingWriteBytes())->toBeGreaterThan(0)->and($transport->isRunning())->toBeFalse();
});
