<?php

namespace Goldnead\StatamicPayments\Contracts;

interface RefundHistory
{
    /** @return list<array{id:string,amount:int,token?:string,pending?:bool,processing?:bool,failed?:bool}> */
    public function refundsFor(string $target, bool $includeUnsettled = false): array;
}
