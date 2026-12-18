<?php

return [
    'pixverse_entry' => env('PIXVERSE_ENTRY', 'C:/Program Files/nodejs/node_modules/pixverse/dist/index.js'),
    'openai_key' => env('OPENAI_API_KEY'),
    'prompt_model' => env('STUDIO_PROMPT_MODEL', 'gpt-4.1-mini'),
    // US dollars per 1M tokens, used to estimate what each card cost. Check https://openai.com/api/pricing when they change.
    'openai_prices' => [
        'gpt-4.1-mini' => ['input' => 0.40, 'cached' => 0.10, 'output' => 1.60],
        'gpt-4.1-nano' => ['input' => 0.10, 'cached' => 0.025, 'output' => 0.40],
        'gpt-4.1' => ['input' => 2.00, 'cached' => 0.50, 'output' => 8.00],
        'gpt-4o-mini' => ['input' => 0.15, 'cached' => 0.075, 'output' => 0.60],
        'gpt-4o' => ['input' => 2.50, 'cached' => 1.25, 'output' => 10.00],
    ],
    'image_model' => env('PIXVERSE_IMAGE_MODEL', 'gpt-image-2.5-sunburst'),
    'image_quality' => env('PIXVERSE_IMAGE_QUALITY', '1080p'),
    'relax_mode' => (bool) env('PIXVERSE_RELAX_MODE', true),
    'video_model' => env('PIXVERSE_VIDEO_MODEL', 'v6'),
    'quality' => env('PIXVERSE_VIDEO_QUALITY', '720p'),
    'seconds' => (int) env('PIXVERSE_VIDEO_SECONDS', 5),
    // Longest wait, in seconds, for a free PixVerse generation slot before a job gives up.
    'slot_wait' => (int) env('PIXVERSE_SLOT_WAIT', 1800),
    'growup' => (string) env('PIXVERSE_GROWUP_TEMPLATE', '335104003407232'),
    'wave' => env('PIXVERSE_WAVE_TEMPLATE'),
];
