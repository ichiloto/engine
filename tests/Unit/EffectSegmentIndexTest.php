<?php

declare(strict_types=1);

use Ichiloto\Engine\Animations\Timelines\{CompiledEffectTimeline, EffectPlaybackSession, EffectSegmentIndex};

it('selects inclusive overlapping segments in authored order across rewinds, gaps and sparse holds', function () {
  $segments = [
    40 => ['startFrame' => 6, 'endFrame' => 6, 'id' => 'top'],
    10 => ['startFrame' => 1, 'endFrame' => 6, 'id' => 'body'],
    26 => ['startFrame' => 6, 'endFrame' => 9, 'id' => 'clear', 'clearBeforeDraw' => true],
    11 => ['startFrame' => 3, 'endFrame' => 5, 'id' => 'glint'],
    88 => ['startFrame' => 20, 'endFrame' => PHP_INT_MAX, 'id' => 'tail'],
  ];
  $index = new EffectSegmentIndex($segments);
  foreach ([6, 6, 7, 1, 3, 0, 9, 10, 20, PHP_INT_MAX, 19, 2, 5, 6, 8, 3, 0] as $frame) {
    $expected = array_values(array_filter($segments,
      static fn(array $s): bool => $s['startFrame'] <= $frame && $frame <= $s['endFrame']));
    expect($index->getActiveSegmentsAt($frame))->toBe($expected);
  }
});

it('keeps inspection independent of traversal and follows replacement drawings in a live timeline', function () {
  $timeline = new CompiledEffectTimeline('inspection', '', fps: 12,
    playbackSegments: [['startFrame' => 1, 'endFrame' => 3, 'id' => 'old']],
    cueSchedule: [['frame' => 2, 'type' => 'hit']], defaults: ['lengthFrames' => 5]);
  $session = new EffectPlaybackSession($timeline);
  $session->seek(1);
  $preview = clone $session;
  $preview->seek(4);
  expect($preview->getActiveSegments())->toBeEmpty()
    ->and($session->getActiveSegments())->toBe($timeline->playbackSegments)
    ->and($session->getActiveSegments(4))->toBeEmpty()
    ->and($session->currentFrame)->toBe(1);
  $timeline->playbackSegments[0] = ['startFrame' => 2, 'endFrame' => 4, 'id' => 'new'];
  expect($session->getActiveSegments())->toBeEmpty()
    ->and($preview->getActiveSegments())->toBe($timeline->playbackSegments)
    ->and($session->update(1 / 12)->crossedCues)->toBe($timeline->cueSchedule)
    ->and($session->getActiveSegments())->toBe($timeline->playbackSegments)
    ->and($preview->currentFrame)->toBe(4);
});

it('keeps each effect layer in authored order while inspecting and replacing segments', function () {
  $tone = \Ichiloto\Engine\Animations\Timelines\EffectTrackType::TONE;
  $segments = [
    7 => ['layer' => 'tone', 'startFrame' => 2, 'endFrame' => 4],
    2 => ['layer' => 'image', 'startFrame' => 0, 'endFrame' => 3],
    4 => ['layer' => 'tone', 'startFrame' => 0, 'endFrame' => 1],
  ];
  $timeline = new CompiledEffectTimeline('check', 'v1', playbackSegments: $segments, defaults: ['lengthFrames' => 5]);
  $session = new EffectPlaybackSession($timeline);
  $sample = clone $session;
  $sample->seek(4);
  expect($sample->getActiveSegments())->toBe([$segments[7]])
    ->and($sample->getLayerSegments($tone))->toBe([$segments[7], $segments[4]]);
  $timeline->playbackSegments = [$segments[2]];
  expect($session->getLayerSegments($tone))->toBe([])
    ->and($sample->getActiveSegments())->toBe([])
    ->and($sample->getLayerSegments($tone))->toBe([])
    ->and($session->currentFrame)->toBe(0)
    ->and($sample->currentFrame)->toBe(4);
});
