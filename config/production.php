<?php

declare(strict_types=1);

return [
    'mcp_semantic_review' => (bool) env('POSTER_MCP_SEMANTIC_REVIEW', false),
    'mcp_token_sha256' => env('POSTER_MCP_TOKEN_SHA256'),
    'mcp_read_token_sha256' => env('POSTER_MCP_READ_TOKEN_SHA256'),
    'mcp_draft_enabled' => (bool) env('POSTER_MCP_DRAFT_WRITE', false),
    'mcp_review_enabled' => (bool) env('POSTER_MCP_REVIEW_WRITE', false),
    'mcp_submit_enabled' => (bool) env('POSTER_MCP_GENERATION_SUBMIT', false),
    'mcp_read_project_id' => filter_var(env('POSTER_MCP_READ_PROJECT_ID'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
    'schedule_enabled' => (bool) env('CONTENT_SCHEDULE_ENABLED', false),
    'schedule_cron' => env('CONTENT_SCHEDULE_CRON', '0 9 * * *'),
    'schedule_timezone' => env('CONTENT_SCHEDULE_TIMEZONE', 'Asia/Bangkok'),
    'release_cron' => env('EPISODE_RELEASE_CRON', '0 19 * * 0,2,5'),
    'release_timezone' => env('EPISODE_RELEASE_TIMEZONE', 'Europe/Moscow'),
    'release_window_minutes' => (int) env('EPISODE_RELEASE_WINDOW_MINUTES', 30),
    'run_timeout_minutes' => 180,
    'character_settle_seconds' => 120,
    'frame_count' => 6,
];
