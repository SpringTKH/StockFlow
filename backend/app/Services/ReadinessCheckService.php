<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

class ReadinessCheckService
{
    public function isReady(): bool
    {
        return $this->isDatabaseReady() && $this->isProductImageStorageReady();
    }

    public function isDatabaseReady(): bool
    {
        try {
            $result = DB::select('SELECT 1');

            return $result !== [];
        } catch (Throwable) {
            return false;
        }
    }

    public function isProductImageStorageReady(): bool
    {
        try {
            $root = config('filesystems.disks.product_images.root');

            if (! is_string($root) || trim($root) === '') {
                return false;
            }

            if (! is_dir($root) || ! is_writable($root)) {
                return false;
            }

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
