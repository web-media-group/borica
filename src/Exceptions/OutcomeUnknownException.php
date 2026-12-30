<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Exceptions;

/**
 * A server-to-server call was sent, and then the connection failed or the
 * answer could not be verified. Nobody here knows whether the gateway carried
 * it out. Money may have moved.
 *
 * Any other BoricaException means nothing was sent.
 *
 * Never retry on this, and never with a new ORDER: ask [[Borica::status]]
 * first, with the type of the operation that failed.
 */
class OutcomeUnknownException extends BoricaException {}
