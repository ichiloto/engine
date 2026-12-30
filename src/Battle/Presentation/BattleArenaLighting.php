<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

use Ichiloto\Engine\Rendering\Presentation\Canvas\CanvasColorTransform;
use InvalidArgumentException;

/** Authored scene light: sRGB colour swatches and linear-light intensities. */
final readonly class BattleArenaLighting
{
  /**
   * @param array{tint: string, intensity: float} $ambient
   * @param array{direction: float, color: string, strength: float}|null $key
   */
  private function __construct(public array $ambient, public ?array $key) {}

  public static function fromArray(mixed $value, string $where = 'lighting'): self
  {
    if (!is_array($value) || !array_key_exists('ambient', $value)
      || array_diff(array_keys($value), ['ambient', 'key']) !== []) {
      throw new InvalidArgumentException("{$where}: expected ambient light and an optional directional key.");
    }
    $ambient = self::requireFields($value['ambient'], ['tint', 'intensity'], "{$where}.ambient");
    $key = null;
    if (array_key_exists('key', $value)) {
      $entry = self::requireFields($value['key'], ['direction', 'color', 'strength'], "{$where}.key");
      $direction = self::readNumber($entry['direction'], "{$where}.key.direction");
      if ($direction < 0 || $direction >= 360) {
        throw new InvalidArgumentException("{$where}.key.direction: expected degrees in [0, 360).");
      }
      $key = [
        'direction' => $direction,
        'color' => self::readColor($entry['color'], "{$where}.key.color"),
        'strength' => self::readIntensity($entry['strength'], "{$where}.key.strength"),
      ];
    }
    return new self([
      'tint' => self::readColor($ambient['tint'], "{$where}.ambient.tint"),
      'intensity' => self::readIntensity($ambient['intensity'], "{$where}.ambient.intensity"),
    ], $key);
  }

  /** Combine the authored lights in linear light and calibrate the display gain at white. */
  public function getActorColorTransform(): CanvasColorTransform
  {
    $light = self::getLinearSwatch($this->ambient['tint'], $this->ambient['intensity']);
    if ($this->key !== null) {
      $key = self::getLinearSwatch($this->key['color'], $this->key['strength']);
      $light = array_map(static fn(float $ambient, float $direct): float => $ambient + $direct, $light, $key);
    }
    $scale = max(1.0, ...$light);
    [$red, $green, $blue] = array_map(static function (float $value) use ($scale): float {
      $value /= $scale;
      return $value <= .0031308 ? $value * 12.92 : 1.055 * $value ** (1 / 2.4) - .055;
    }, $light);
    return new CanvasColorTransform([[$red, 0, 0], [0, $green, 0], [0, 0, $blue]], [0, 0, 0]);
  }

  /** @return list<float> */
  private static function getLinearSwatch(string $swatch, float $intensity): array
  {
    return array_map(static function (int $offset) use ($swatch, $intensity): float {
      $value = hexdec(substr($swatch, $offset, 2)) / 255;
      $linear = $value <= .04045 ? $value / 12.92 : (($value + .055) / 1.055) ** 2.4;
      return $linear * $intensity;
    }, [1, 3, 5]);
  }

  /** @param list<string> $fields */
  private static function requireFields(mixed $value, array $fields, string $where): array
  {
    if (!is_array($value) || array_diff($fields, array_keys($value)) !== []
      || array_diff(array_keys($value), $fields) !== []) {
      throw new InvalidArgumentException(sprintf('%s: expected %s.', $where, implode(', ', $fields)));
    }
    return $value;
  }

  private static function readColor(mixed $value, string $where): string
  {
    if (!is_string($value) || preg_match('/^#[0-9a-f]{6}$/iD', $value) !== 1) {
      throw new InvalidArgumentException("{$where}: expected an sRGB colour written #rrggbb.");
    }
    return strtolower($value);
  }

  private static function readIntensity(mixed $value, string $where): float
  {
    $number = self::readNumber($value, $where);
    if ($number < 0 || $number > 1) {
      throw new InvalidArgumentException("{$where}: expected a linear intensity from 0 to 1.");
    }
    return $number;
  }

  private static function readNumber(mixed $value, string $where): float
  {
    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
      throw new InvalidArgumentException("{$where}: expected a finite number.");
    }
    return (float) $value;
  }
}
