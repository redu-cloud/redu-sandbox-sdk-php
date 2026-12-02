<?php

declare(strict_types=1);

namespace Redu\Sandbox\Internal;

use Redu\Sandbox\Http\Response;
use Redu\Sandbox\ReduException;

/**
 * Turns answers into ReduExceptions.
 *
 * @internal
 */
final class Errors
{
    /**
     * The error of a non-2xx answer. redu's envelope is read as it is; an "error" that is a bare string gets its
     * code from the status; an answer that is not JSON (the auth layer's plain-text 403, a proxy's page) gets its
     * code from the status and a sentence of ours, with a short plain text kept as the message.
     */
    public static function fromAnswer(Response $res, string $method, string $path): ReduException
    {
        $status = $res->status;
        $retryAfter = self::retryAfter($res->header('Retry-After'));
        $outer = Json::object($res->body);
        if ($outer !== null && \array_key_exists('error', $outer)) {
            $err = $outer['error'];
            if (\is_string($err)) {
                return new ReduException($status, ReduException::codeForStatus($status), $err,
                    retryAfter: $retryAfter, method: $method, path: $path);
            }
            if (Json::isObject($err)) {
                $code = isset($err['code']) && \is_string($err['code']) && $err['code'] !== '' ? $err['code'] : ReduException::codeForStatus($status);
                $message = isset($err['message']) && \is_string($err['message']) ? $err['message'] : sprintf('redu answered HTTP %d.', $status);
                $hint = isset($err['hint']) && \is_string($err['hint']) && $err['hint'] !== '' ? $err['hint'] : null;
                $details = null;
                if (\array_key_exists('details', $err)) {
                    $details = \is_array($err['details']) ? $err['details'] : ['details' => $err['details']];
                } else {
                    $rest = array_diff_key($err, ['code' => 1, 'message' => 1, 'hint' => 1]);
                    $details = $rest === [] ? null : $rest;
                }
                return new ReduException($status, $code, $message, $hint, $details, $retryAfter, method: $method, path: $path);
            }
        }
        $type = strtolower((string) $res->header('Content-Type'));
        $text = trim($res->body);
        if (!Json::valid($res->body) && str_starts_with($type, 'text/plain') && $text !== '' && \strlen($res->body) <= 200) {
            $message = $text;
        } else {
            $message = sprintf('redu answered HTTP %d without its own error body (for example a proxy\'s error page).', $status);
        }
        return new ReduException($status, ReduException::codeForStatus($status), $message, retryAfter: $retryAfter, method: $method, path: $path);
    }

    /** Retry-After in seconds: seconds (redu's limiters send seconds), or an HTTP date. */
    public static function retryAfter(?string $value): ?float
    {
        $v = trim((string) $value);
        if ($v === '') {
            return null;
        }
        if (is_numeric($v) && (float) $v >= 0) {
            return (float) $v;
        }
        $at = \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC7231, $v, new \DateTimeZone('UTC'));
        if ($at === false) {
            return null;
        }
        return (float) max(0, $at->getTimestamp() - time());
    }

    /** An answer this client does not recognise, with its JSON as details when it is JSON. */
    public static function unexpected(Response $res, string $method, string $path, string $what): ReduException
    {
        $details = Json::object($res->body);
        return new ReduException(
            $res->status, ReduException::UNEXPECTED_ANSWER,
            sprintf('redu answered HTTP %d to %s with a body this client does not recognise.', $res->status, $what),
            details: $details, method: $method, path: $path,
        );
    }

    /** An unrecognised answer that may carry a terminal's password: its body is never copied. */
    public static function noSecret(#[\SensitiveParameter] Response $res, string $method, string $path, string $what): ReduException
    {
        return new ReduException(
            $res->status, ReduException::UNEXPECTED_ANSWER,
            sprintf('redu answered HTTP %d to %s with a body this client does not recognise.', $res->status, $what),
            method: $method, path: $path,
        );
    }
}
