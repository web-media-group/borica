<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Exceptions;

/**
 * The connection failed during a server-to-server call, so nobody here knows
 * whether the gateway carried it out. Money may have moved.
 *
 * Never retry on this, and never with a new ORDER: ask [[Borica::status]]
 * first, with the type of the operation that failed.
 */
class OutcomeUnknownException extends BoricaException {}
