<?php

namespace Goldnead\StatamicPayments\Contracts;

interface RefundGateway
{
    /** Resolve the provider's refundable object before showing the confirmation. */
    public function refundTarget(string $providerId): string;

    /** @return array{reference:string, completed:bool} */
    public function refund(string $target, int $amountCent, string $currency, string $token): array;
}
