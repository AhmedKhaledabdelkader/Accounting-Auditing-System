<?php

// The platform's protections (the tester's report: BK-16, BK-29, BK-37).
return [
    // Requests a minute to the API, per signed-in user (else per address). Over it: 429 with an Arabic message and Retry-After.
    'api_per_minute' => (int) env('API_RATE_LIMIT', 120),
    // Uploads a minute per office (trial balances, PDFs, sales lists, entries, the client's documents): the AI and the disk.
    'uploads_per_minute' => (int) env('UPLOAD_RATE_LIMIT', 30),
];
