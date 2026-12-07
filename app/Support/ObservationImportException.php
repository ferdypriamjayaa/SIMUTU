<?php

namespace App\Support;

use RuntimeException;

/** An uploaded observation template cannot be imported at all; the message is shown to the user. */
class ObservationImportException extends RuntimeException {}
