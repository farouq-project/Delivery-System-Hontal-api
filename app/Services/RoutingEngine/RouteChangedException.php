<?php

namespace App\Services\RoutingEngine;

/** A driver's stop list changed since it was read (or a change cannot be undone): nothing was written */
class RouteChangedException extends \RuntimeException {}
