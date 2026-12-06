<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Broadcaster
    |--------------------------------------------------------------------------
    |
    | This option controls the default broadcaster that will be used by the
    | framework when an event needs to be broadcast. You may set this to
    | any of the connections defined in the "connections" array below.
    |
    | Supported: "pusher", "ably", "redis", "log", "null"
    |
    */

    'default' => env('BROADCAST_DRIVER', 'reverb'),

    /*
    |--------------------------------------------------------------------------
    | Broadcast Connections
    |--------------------------------------------------------------------------
    |
    | Here you may define all of the broadcast connections that will be used
    | to broadcast events to other systems or over websockets. Samples of
    | each available type of connection are provided inside this array.
    |
    */

    'connections' => [

        'pusher' => [
            'driver' => 'pusher',
            'key' => env('PUSHER_APP_KEY'),
            'secret' => env('PUSHER_APP_SECRET'),
            'app_id' => env('PUSHER_APP_ID'),
            'options' => [
                'cluster' => env('PUSHER_APP_CLUSTER'),
                'useTLS' => true,
            ],
            'client_options' => [
                // Guzzle client options: https://docs.guzzlephp.org/en/stable/request-options.html
            ],
        ],

        'reverb' => [
            'driver' => 'reverb',
            'key' => env('REVERB_APP_KEY'),
            'secret' => env('REVERB_APP_SECRET'),
            'app_id' => env('REVERB_APP_ID'),
            // Where this server sends its updates. On a live server the
            // browser reaches Reverb through the public domain (REVERB_HOST),
            // but the app should call it directly on the same machine: set
            // REVERB_PUBLISH_HOST=127.0.0.1, REVERB_PUBLISH_PORT to the port
            // Reverb listens on (REVERB_SERVER_PORT) and REVERB_PUBLISH_SCHEME=http.
            'options' => [
                'host' => env('REVERB_PUBLISH_HOST', env('REVERB_HOST', '127.0.0.1')),
                'port' => env('REVERB_PUBLISH_PORT', env('REVERB_PORT', 8080)),
                'scheme' => env('REVERB_PUBLISH_SCHEME', env('REVERB_SCHEME', 'http')),
                'useTLS' => env('REVERB_PUBLISH_SCHEME', env('REVERB_SCHEME', 'http')) === 'https',
            ],
            // A slow or unreachable Reverb must not hold a worker for long.
            'client_options' => [
                'connect_timeout' => (float) env('REVERB_PUBLISH_CONNECT_TIMEOUT', 1),
                'timeout' => (float) env('REVERB_PUBLISH_TIMEOUT', 3),
            ],
        ],

        'ably' => [
            'driver' => 'ably',
            'key' => env('ABLY_KEY'),
        ],

        'redis' => [
            'driver' => 'redis',
            'connection' => 'default',
        ],

        'log' => [
            'driver' => 'log',
        ],

        'null' => [
            'driver' => 'null',
        ],

    ],

]; 