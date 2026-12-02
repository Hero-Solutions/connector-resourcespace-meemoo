<?php

namespace App\Util;

final class OffloadLock
{
    /** The scheduled and targeted commands share output files and delivery state. */
    public static function run(string $directory, callable $operation): int
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            echo 'Could not create the offload directory.' . PHP_EOL;
            return 1;
        }
        $lock = fopen($directory . '/.offload.lock', 'c');
        if ($lock === false) {
            echo 'Could not open the offload lock.' . PHP_EOL;
            return 1;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                echo 'Another offload or archive check is running.' . PHP_EOL;
                return 1;
            }
            return $operation();
        } finally {
            fclose($lock);
        }
    }
}
