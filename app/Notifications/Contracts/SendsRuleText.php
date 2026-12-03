<?php

namespace App\Notifications\Contracts;

/**
 * A provider with no approved templates: it sends the rule's own text (OutgoingMessage::$text), so a rule on it
 * must have one. WAHA is one.
 */
interface SendsRuleText {}
