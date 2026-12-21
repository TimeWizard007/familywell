<?php

// Storage::fake() hard-codes storage/framework/testing/disks/{disk}. Load a test-only Storage
// facade first so each PHP process (Pest parallel token or PID) gets its own directory.
spl_autoload_register(static function (string $class): void {
    if ($class === 'Illuminate\\Support\\Facades\\Storage') {
        require __DIR__.'/IsolatedStorage.php';
    }
}, true, true);

require dirname(__DIR__).'/vendor/autoload.php';
