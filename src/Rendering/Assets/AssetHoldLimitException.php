<?php

declare(strict_types=1);

namespace Ichiloto\Engine\Rendering\Assets;

use InvalidArgumentException;

/** The requested lease count or encoded transaction exceeds the transport limit. */
final class AssetHoldLimitException extends InvalidArgumentException
{
}
