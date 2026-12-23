<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The member's list of saved pronunciations is full (Pronunciations::LIMIT). The panel shows it
 * as any other error under the word; the developer API gives it a code of its own.
 */
class PronunciationListFull extends ValidationException {}
