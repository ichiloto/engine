<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Cutscenes\Presentation;

/** The authored source for a stage backdrop key, resolved against the active battle arena. */
enum CinematicArenaBackdropSource: string
{
  case ARENA = 'arena';
  case SETTING = 'setting';
}
