<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Field;

use Ichiloto\Engine\Field\Enumerations\SkitTrigger;
use InvalidArgumentException;

/** Shared authored playback fields for runtime and source-preserving editors. */
final readonly class SkitPlaybackDefinition
{
    /**
     * @param array<string, string> $sounds
     * @param list<string> $mapIds
     */
    private function __construct(public SkitTrigger $trigger, public array $sounds, public array $mapIds) {}

    /** @param array<array-key, mixed> $skit */
    public static function fromArray(array $skit, string $context = 'Skit'): self
    {
        $trigger = $skit['trigger'] ?? SkitTrigger::PROMPT->value;
        $trigger = is_string($trigger) ? SkitTrigger::tryFrom($trigger) : null;
        if ($trigger === null) {
            throw new InvalidArgumentException(sprintf('%s trigger must be one of %s.', $context,
                implode(', ', array_column(SkitTrigger::cases(), 'value'))));
        }
        return new self($trigger, SkitPlaybackPlan::readSounds($skit['sounds'] ?? [], $context),
            self::readMapIds($skit['where'] ?? null, $context));
    }

    public function allowsMap(string $mapId): bool
    {
        return $this->mapIds === [] || in_array(strtolower($mapId), $this->mapIds, true);
    }

    /** @return list<string> */
    private static function readMapIds(mixed $where, string $context): array
    {
        if ($where === null || (is_string($where) && trim($where) === '')) { return []; }
        $maps = is_string($where) ? [$where] : $where;
        if (!is_array($maps) || !array_is_list($maps)) {
            throw new InvalidArgumentException("{$context} where must name a map or a list of maps.");
        }
        $ids = [];
        foreach ($maps as $map) {
            if (!is_string($map) || trim($map) === '') {
                throw new InvalidArgumentException("{$context} where requires non-empty map IDs.");
            }
            $ids[] = strtolower(trim($map));
        }
        return array_values(array_unique($ids));
    }
}
