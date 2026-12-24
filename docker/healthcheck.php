<?php

// Image HEALTHCHECK for the shared FamilyWell image. Application, Reverb and scheduler
// reuse the same image, so the probe follows PID 1 instead of always hitting Octane.
// No credentials, no outbound Internet, no database query.

$cmdline = @file_get_contents('/proc/1/cmdline');
$cmdline = $cmdline === false ? '' : str_replace("\0", ' ', $cmdline);

if (str_contains($cmdline, 'reverb:start')) {
    $socket = @fsockopen('127.0.0.1', 8080, $errno, $errstr, 2);
    if ($socket === false) {
        fwrite(STDERR, "reverb listener is not ready\n");
        exit(1);
    }
    fclose($socket);
    exit(0);
}

if (str_contains($cmdline, 'schedule:work')) {
    $heartbeat = sys_get_temp_dir().'/familywell-scheduler-heartbeat';
    if (! is_file($heartbeat)) {
        fwrite(STDERR, "scheduler heartbeat is missing\n");
        exit(1);
    }
    if ((time() - (int) filemtime($heartbeat)) > 180) {
        fwrite(STDERR, "scheduler heartbeat is stale\n");
        exit(1);
    }
    exit(0);
}

$context = stream_context_create([
    'http' => [
        'timeout' => 3,
        'ignore_errors' => true,
        'header' => "Host: localhost\r\n",
    ],
]);
$body = @file_get_contents('http://127.0.0.1:8000/up', false, $context);
$status = 0;
if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $match) === 1) {
    $status = (int) $match[1];
}
if ($status !== 200) {
    fwrite(STDERR, "application /up is not ready\n");
    exit(1);
}

exit(0);
