<?php

declare(strict_types=1);

return [

    'ffmpeg' => [
        'binaries' => env('FFMPEG_BINARIES', 'ffmpeg'),

        // Set to false to omit the default -threads option.
        'threads' => (int) env('FFMPEG_THREADS', 12),
    ],

    'ffprobe' => [
        'binaries' => env('FFPROBE_BINARIES', 'ffprobe'),
    ],

    'verify_version' => env('FFMPEG_VERIFY_VERSION', true),

    'restrict_options' => true,

    'timeout' => 3540,

    'idle_timeout' => null,

    'queue' => [
        'connection' => null,
        'queue' => null,
        'tries' => 1,
        'backoff' => 0,
        // null derives the worker timeout from the operation or process limit.
        'timeout' => null,
    ],

    'enable_events' => env('FFMPEG_ENABLE_EVENTS', true),

    'redact_credentials' => env('FFMPEG_REDACT_CREDENTIALS', true),

    'temporary_files_root' => env('FFMPEG_TEMPORARY_FILES_ROOT', sys_get_temp_dir()),

];
