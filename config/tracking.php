<?php

return [
    // Public tracking links: /track/{tracking_token}. The older links used the order ULID;
    // keep them working until this is switched off (ULIDs made in the same millisecond are
    // near-sequential, so they are guessable).
    'allow_ulid_links' => (bool) env('TRACKING_ALLOW_ULID_LINKS', true),
];
