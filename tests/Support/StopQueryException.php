<?php

namespace Bayfront\BonesService\Orm\Tests\Support;

use RuntimeException;

/**
 * Thrown by test models to stop an action before its query is executed.
 */
class StopQueryException extends RuntimeException
{

}
