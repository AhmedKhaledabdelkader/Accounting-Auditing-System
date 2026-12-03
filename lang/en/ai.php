<?php

// What the user is told when the AI provider fails (App\Support\Llm\ProviderException).
return [
    'retry' => 'AI provider error, please retry.',
    'rejected' => 'AI provider rejected the request: :reason',
    'missing_key' => ':provider API key is missing. Set :env in .env, then run php artisan queue:restart.',
];
