<?php

declare(strict_types=1);

namespace App\Services\Lending;

use Doctrine\DBAL\Exception;

final class LendingConflict extends \RuntimeException
{
    public static function protectsStock(\Throwable $exception): bool
    {
        do {
            if ($exception instanceof Exception) {
                $message = $exception->getMessage();
                if (str_contains($message, 'partdb_lending_active_stock')
                    || str_contains($message, 'lending_active_lot_fk')
                    || str_contains($message, 'lending_active_part_fk')) {
                    return true;
                }
            }
        } while (($exception = $exception->getPrevious()) !== null);

        return false;
    }
}
