<?php

namespace Goldnead\StatamicPayments\Support;

use InvalidArgumentException;

/**
 * Quoted by the shop for this basket and zone. Never hydrate from request
 * values. Collection still has a line, even when it costs nothing.
 */
final readonly class Shipping
{
    public const MAX_CENT = 4_294_967_295;

    public const PREFIX = 'shipping:';

    public function __construct(
        public string $method,
        public string $label,
        public int $amountCent,
        public bool $requiresAddress = true,
    ) {
        if (trim($method) === '' || mb_strlen($this->product()) > 191
            || trim($label) === '' || mb_strlen($label) > 191 || $amountCent < 0 || $amountCent > self::MAX_CENT) {
            throw new InvalidArgumentException('statamic-payments: Invalid shipping quote.');
        }
    }

    /** Separate from merchandise in the unique (payment_id, product) index. */
    public function product(): string
    {
        return self::PREFIX.$this->method;
    }
}
