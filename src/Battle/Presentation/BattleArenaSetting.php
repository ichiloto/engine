<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

/** The kind of environment an arena represents. */
enum BattleArenaSetting: string
{
  case OUTDOOR = 'outdoor';
  case INDOOR = 'indoor';
  case UNDERGROUND = 'underground';
}
