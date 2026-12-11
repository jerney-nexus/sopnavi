<?php
declare(strict_types=1);

use Sopnavi\Site\Backend\ReviewInboxController;

return [
    'sopnavi_review_inbox' => [
        'path' => '/sopnavi/review-inbox',
        'methods' => ['GET'],
        'target' => ReviewInboxController::class . '::list',
    ],
    'sopnavi_review_read' => [
        'path' => '/sopnavi/review-inbox/read',
        'methods' => ['POST'],
        'target' => ReviewInboxController::class . '::markRead',
    ],
];
