<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Battle\Presentation;

/** One command's preparation depth. A refusal takes priority over a missed deadline. */
enum BattlePictureLookahead
{
  case NEXT;
  case OUTSTANDING;
  case NEXT_TWO;
  case LIMITED;
}
