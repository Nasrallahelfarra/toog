<?php

namespace App\Services\Studio\Chat;

use RuntimeException;

/**
 * An action of the assistant that could not start; the message is written
 * for the designer, in their language.
 */
class ChatActionException extends RuntimeException {}
