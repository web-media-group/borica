<?php

declare(strict_types=1);

namespace IvoWmg\Borica;

/**
 * MPAY — which payment methods Borica's page shows. New in P-OM-41 v7.0.
 *
 * Optional: leave it out and the page shows everything enabled for the
 * terminal, wallets included. The bank has to enable the wallets first.
 *
 * P-OM-41 lists the four letters without explaining them. The meanings are
 * from P-OM-41-3 (BORICA Wallet) v1.0, section 3.
 */
final class Mpay
{
    /** The card form only, no wallet buttons. */
    public const CARD_ONLY = 'N';

    /** Wallets only, no card form. */
    public const WALLETS_ONLY = 'Y';

    /** Google Pay only — for a Google Pay button on your own checkout. */
    public const GOOGLE_PAY = 'G';

    /** Apple Pay only — for an Apple Pay button on your own checkout. */
    public const APPLE_PAY = 'A';

    public const ALL = [self::CARD_ONLY, self::WALLETS_ONLY, self::GOOGLE_PAY, self::APPLE_PAY];
}
