<?php

namespace App\Services\Intake;

use RuntimeException;

/** An intake cannot start or an admin action does not fit its state (message shown to the admin) */
class IntakeException extends RuntimeException {}
