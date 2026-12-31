<?php

declare(strict_types=1);

namespace App\Domains\WhatsApp\Exceptions;

use App\Domains\WhatsApp\WhatsAppPhoneNumber;
use Illuminate\Http\Client\Response;
use RuntimeException;
use Throwable;

/**
 * A failed Meta request, classified so callers know whether another attempt is safe.
 */
final class WhatsAppApiException extends RuntimeException
{
    /** Meta did not accept the request and says it can be tried again later. */
    private const RETRYABLE_CODES = [2, 4, 80007, 130429, 131000, 131016, 131048, 131056, 131057, 133004];

    private const AUTHENTICATION_CODES = [0, 3, 10, 190, 131005];

    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly bool $retryable = false,
        public readonly bool $outcomeUnknown = false,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function unavailable(string $message): self
    {
        return new self($message, 'channel_unavailable');
    }

    /**
     * @param  bool  $mayHaveSent  Whether the request could have delivered a message.
     */
    public static function fromConnectionFailure(Throwable $exception, bool $mayHaveSent): self
    {
        return new self(
            'Meta did not respond in time.',
            'network_timeout',
            retryable: ! $mayHaveSent,
            outcomeUnknown: $mayHaveSent,
            previous: $exception,
        );
    }

    /**
     * @param  bool  $mayHaveSent  Whether the request could have delivered a message.
     */
    public static function fromResponse(Response $response, bool $mayHaveSent): self
    {
        $error = $response->json('error');
        $status = $response->status();

        if (! is_array($error) || ! is_numeric($error['code'] ?? null)) {
            $serverError = $status >= 500;

            return new self(
                'Meta returned HTTP '.$status.' without details.',
                'http_'.$status,
                retryable: $status === 429 || ($serverError && ! $mayHaveSent),
                outcomeUnknown: $serverError && $mayHaveSent,
            );
        }

        $code = (int) $error['code'];
        $details = $error['error_data']['details'] ?? $error['message'] ?? 'Meta rejected the request.';
        $message = WhatsAppPhoneNumber::redact(is_string($details) ? $details : 'Meta rejected the request.');

        // Code 1 is "invalid request or possible server error", so a 5xx leaves the outcome open.
        if ($code === 1 && $status >= 500) {
            return new self($message, 'meta_1', retryable: ! $mayHaveSent, outcomeUnknown: $mayHaveSent);
        }

        if (in_array($code, self::AUTHENTICATION_CODES, true) || ($code >= 200 && $code <= 299)) {
            return new self('Meta rejected the access token or its permissions.', 'meta_'.$code);
        }

        return new self($message, 'meta_'.$code, retryable: in_array($code, self::RETRYABLE_CODES, true));
    }
}
