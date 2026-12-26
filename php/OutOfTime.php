<?php

declare(strict_types=1);

namespace Trash;

/** The seconds of a turn are over: thrown before the node is asked again, never in the middle of a change. */
final class OutOfTime extends \RuntimeException {}
