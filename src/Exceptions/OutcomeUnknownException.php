<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Exceptions;

use IvoWmg\Borica\Responses\Response;
use SensitiveParameter;
use Throwable;

/**
 * An operation was sent, and then the connection failed or what came back was
 * not a verified answer: a 502 page, an empty body, a signature that does not
 * match. Nobody here knows whether the gateway carried it out. Money may have
 * moved.
 *
 * Any other BoricaException means nothing was sent.
 *
 * Never retry on this, and never with a new ORDER: ask [[Borica::status]]
 * first, with the type of the operation that failed. Except for revoking a
 * token, which has no status check: the token may still be active, so leave it
 * to a person.
 */
class OutcomeUnknownException extends BoricaException
{
    /** @param Response|null $response What came back, if anything. Not verified: for diagnosis only. */
    public function __construct(string $message, ?Throwable $previous = null, #[SensitiveParameter] public readonly ?Response $response = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
