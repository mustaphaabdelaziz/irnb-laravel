<?php

namespace App\Services\Transfer;

use RuntimeException;

/** A copy or import that stopped; the message is meant for the person running it. */
class TransferException extends RuntimeException {}
