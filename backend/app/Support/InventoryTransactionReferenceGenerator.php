<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Closure;

final class InventoryTransactionReferenceGenerator
{
    /**
     * @var (Closure(CarbonInterface): string)|null
     */
    private ?Closure $generator;

    /**
     * @param  (Closure(CarbonInterface): string)|null  $generator
     */
    public function __construct(?Closure $generator = null)
    {
        $this->generator = $generator;
    }

    public function generate(CarbonInterface $timestamp): string
    {
        if ($this->generator !== null) {
            return ($this->generator)($timestamp);
        }

        $utcDate = $timestamp->copy()->utc()->format('Ymd');
        $suffix = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        return "INV-{$utcDate}-{$suffix}";
    }
}
