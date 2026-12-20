<?php
declare(strict_types=1);

namespace Stapleport\CubeCart;

use RuntimeException;

final class Quote
{
    public static function fetch(string $currency, string $total): array
    {
        if ($currency !== 'USD' || !preg_match('/^(0|[1-9][0-9]{0,13})\.[0-9]{2}$/D', $total) || $total === '0.00') {
            throw new RuntimeException('Invalid amount');
        }
        return ['amount'=>$total,'label'=>$total.' USD · CubeCart'];
    }
}
