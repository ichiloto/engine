<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Field\Reachability;

/** Walking access to authored map exits from one origin and one resolved cast. */
enum NpcEgressStatus: string
{
  case NO_INITIAL_EXIT = 'no_initial_exit';
  case CLEAR = 'clear';
  case CAN_BLOCK_EXIT = 'can_block_exit';
  case SEARCH_LIMIT = 'search_limit';
}
