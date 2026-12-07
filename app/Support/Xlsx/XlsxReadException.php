<?php

namespace App\Support\Xlsx;

use RuntimeException;

/** An uploaded workbook cannot be read; the message is shown to the user. */
class XlsxReadException extends RuntimeException {}
