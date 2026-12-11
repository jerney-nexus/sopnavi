<?php
return [
    'backend' => [
        'sopnavi/direct-publish-errors' => [
            'target' => \Sopnavi\Site\Backend\DirectPublishErrors::class,
            'after' => ['typo3/cms-backend/backend-module-validator'],
            'before' => ['typo3/cms-core/response-propagation'],
        ],
    ],
    'frontend' => [
        'sopnavi/member-access' => [
            'target' => \Sopnavi\Site\Middleware\MemberAccess::class,
            'after' => [
                'typo3/cms-frontend/authentication',
                'typo3/cms-workspaces/preview',
                'nitsan/nst3af-mcp-server',
            ],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
        'sopnavi/profile-image' => [
            'target' => \Sopnavi\Site\Middleware\ProfileImage::class,
            'after' => ['sopnavi/member-access'],
            'before' => ['typo3/cms-frontend/page-resolver'],
        ],
    ],
];
