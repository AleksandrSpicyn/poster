<?php

declare(strict_types=1);

namespace App\Exceptions;

use Google\Service\Exception;
use RuntimeException;
use Throwable;

final class YoutubePublicationException extends RuntimeException
{
    /** Official documented reason codes only: never persist response bodies or arbitrary strings. */
    private const array QUOTA_REASONS = [
        'uploadLimitExceeded', 'quotaExceeded', 'dailyLimitExceeded', 'rateLimitExceeded',
        'userRateLimitExceeded', 'dailyLimitExceededUnreg',
    ];

    private const array OTHER_REASONS = [
        'forbidden', 'authError', 'insufficientPermissions', 'invalidTitle', 'invalidDescription',
        'invalidCategoryId', 'invalidTags', 'invalidVideoMetadata', 'videoNotFound', 'backendError',
        'internalError', 'badRequest', 'processingFailure', 'accountClosed', 'accountSuspended',
        'youtubeSignupRequired', 'channelNotFound', 'notFound', 'invalidUploadRequest',
    ];

    public readonly bool $definitiveQuotaRejection;

    public function __construct(Throwable $failure, string $phase)
    {
        $status = $failure instanceof Exception && $failure->getCode() >= 400 && $failure->getCode() <= 599 ? $failure->getCode() : null;
        $reasons = [];

        $errors = $failure instanceof Exception ? $failure->getErrors() : null;

        if (is_array($errors)) {
            foreach ($errors as $error) {
                $reason = $error['reason'] ?? null;
                $reasons[] = in_array($reason, [...self::QUOTA_REASONS, ...self::OTHER_REASONS], true) ? $reason : 'unrecognized';
            }
        }
        $reasons = array_values(array_unique($reasons));
        $this->definitiveQuotaRejection = $phase === 'session_init' && (
            ($status === 400 && $reasons === ['uploadLimitExceeded'])
            || (in_array($status, [403, 429], true) && $reasons !== [] && array_diff($reasons, self::QUOTA_REASONS) === [])
        );
        $safePhase = in_array($phase, ['preflight', 'oauth', 'prepare_file', 'session_init', 'upload_chunks', 'save_receipt'], true) ? $phase : 'unknown';

        parent::__construct(sprintf(
            'YouTube %s; phase=%s; HTTP=%s; reason=%s.',
            $this->definitiveQuotaRejection ? 'rejected before media upload' : 'publication outcome unconfirmed',
            $safePhase,
            $status === null ? 'unknown' : (string) $status,
            $reasons === [] ? 'unknown' : implode(',', $reasons),
        ));
    }
}
