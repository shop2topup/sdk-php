<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

use Shop2Topup\Shop2TopupException;

/**
 * Keeps the whole catalogue lists (SDK_CONTRACT.md §10.21): the API allows 2 calls a minute per list, so every
 * filter and search is done on one kept copy.
 *
 * A PHP page forgets everything when it ends, so the copy is also a file in a folder only this user can open.
 * The file holds the API's answer (products and this account's prices), never the API key. When the folder
 * cannot be used the copy lives in memory only, and nothing fails.
 *
 * @phpstan-type Answer array{body: array<string, mixed>, text: string, status: int}
 * @phpstan-type Kept array{at: float, nextTry: float, answer: Answer}
 *
 * @internal
 */
final class CatalogCache
{
    /** An old list is still served this long when loading a new one fails. */
    private const OLD_LIST = 3600.0;
    /** While an old list is served, how long until the next try to load a new one. */
    private const TRY_AGAIN = 60.0;

    /** @var array<string, Kept> */
    private array $kept = [];

    /** @param string|null $dir folder for the files; null = a private folder in the system's temp folder */
    public function __construct(
        private readonly Http $http,
        private readonly float $keep,
        private readonly ?string $dir
    ) {
    }

    /**
     * @param array<string, scalar|null>  $query
     * @param callable(Answer): mixed     $check throws when the answer does not have the documented shape
     *
     * @return Answer
     * @throws Shop2TopupException
     */
    public function get(string $path, array $query, callable $check): array
    {
        $url = $this->http->url($path, $query);
        $kept = $this->kept[$url] ?? null;
        if ($kept !== null && $this->serve($kept)) {
            return $kept['answer'];
        }

        $file = $this->file($url);
        $kept = $this->newest($kept, $file);
        if ($kept !== null && $this->serve($kept)) {
            return ($this->kept[$url] = $kept)['answer'];
        }
        $old = $kept !== null && $this->usable($kept) ? $kept : null;

        // One page loads at a time. With an old list at hand the others serve it; without one they wait.
        $lock = $file === null ? null : self::quiet(static fn () => fopen($file . '.lock', 'c'));
        if (is_resource($lock)) {
            $mine = flock($lock, $old === null ? LOCK_EX : LOCK_EX | LOCK_NB);
            if (!$mine && $old !== null) {
                fclose($lock);
                return $old['answer'];
            }
            $kept = $this->newest($kept, $file); // another page may have loaded it meanwhile
            if ($kept !== null && $this->serve($kept)) {
                fclose($lock);
                return ($this->kept[$url] = $kept)['answer'];
            }
        }
        try {
            return $this->reload($url, $path, $query, $check, $old, $file);
        } finally {
            if (is_resource($lock)) {
                fclose($lock); // also releases it
            }
        }
    }

    /**
     * @param array<string, scalar|null> $query
     * @param callable(Answer): mixed    $check
     * @param Kept|null                  $old
     *
     * @return Answer
     */
    private function reload(string $url, string $path, array $query, callable $check, ?array $old, ?string $file): array
    {
        try {
            // With an old list at hand: one attempt, so nobody waits for retries.
            $answer = $this->http->request('GET', $path, $query, maxRetries: $old !== null ? 0 : null);
            $check($answer);
            $kept = ['at' => $this->http->now(), 'nextTry' => 0.0, 'answer' => $answer];
        } catch (Shop2TopupException $e) {
            // Busy, down or unreachable: the old list is better than nothing. A refusal of the key or the account is not hidden.
            if ($old === null || ($e->getStatus() !== 429 && !Http::isUncertain($e))) {
                unset($this->kept[$url]);
                if ($file !== null) {
                    self::quiet(static fn () => is_file($file) && unlink($file));
                }
                throw $e;
            }
            $kept = ['nextTry' => $this->http->now() + self::TRY_AGAIN] + $old;
        }
        $this->kept[$url] = $kept;
        if ($file !== null) {
            self::write($file, $kept);
        }
        return $kept['answer'];
    }

    /** @param Kept $kept */
    private function serve(array $kept): bool
    {
        $now = $this->http->now();
        $age = $now - $kept['at'];
        return $age >= 0 && ($age < $this->keep || ($age < self::OLD_LIST && $now < $kept['nextTry']));
    }

    /** @param Kept $kept */
    private function usable(array $kept): bool
    {
        $age = $this->http->now() - $kept['at'];
        return $age >= 0 && $age < self::OLD_LIST;
    }

    /**
     * @param Kept|null $kept
     * @return Kept|null the copy in memory or the one in the file, whichever is newer
     */
    private function newest(?array $kept, ?string $file): ?array
    {
        $read = $file === null ? null : self::read($file);
        if ($read === null || ($kept !== null && [$kept['at'], $kept['nextTry']] >= [$read['at'], $read['nextTry']])) {
            return $kept;
        }
        return $read;
    }

    /** The file of one list of one account, or null when no private folder can be used. */
    private function file(string $url): ?string
    {
        $dir = $this->dir ?? self::privateDir();
        if ($dir === null || (!is_dir($dir) && self::quiet(static fn () => mkdir($dir, 0700, true)) !== true && !is_dir($dir))) {
            return null;
        }
        return rtrim($dir, '/\\') . '/' . $this->http->fingerprint($url) . '.list';
    }

    /** A folder in the system's temp folder that belongs to this user and that nobody else can write. */
    private static function privateDir(): ?string
    {
        $uid = self::uid();
        if ($uid === null) {
            return null;
        }
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/shop2topup-sdk-' . $uid;
        self::quiet(static fn () => is_dir($dir) || mkdir($dir, 0700));
        $stat = self::quiet(static fn () => lstat($dir));
        if (!is_array($stat) || ($stat['mode'] & 0170000) !== 0040000) {
            return null; // missing, or a link somebody else put there
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            return $dir; // Windows: the temp folder is already the user's own
        }
        return $stat['uid'] === $uid && ($stat['mode'] & 0022) === 0 ? $dir : null;
    }

    /** The user this PHP process runs as: the owner of a file it has just made (the posix extension is optional). */
    private static function uid(): ?int
    {
        static $uid = null;
        if ($uid === null) {
            $stat = self::quiet(static fn () => ($f = tmpfile()) === false ? false : fstat($f));
            $uid = is_array($stat) ? $stat['uid'] : null;
        }
        return $uid;
    }

    /** @return Kept|null */
    private static function read(string $file): ?array
    {
        $text = self::quiet(static function () use ($file): string|false {
            $stat = is_file($file) ? lstat($file) : false;
            // Only a plain file made by this user: never one somebody else put in a shared folder.
            return $stat !== false && ($stat['mode'] & 0170000) === 0100000 && $stat['uid'] === self::uid() ? file_get_contents($file) : false;
        });
        if (!is_string($text) || ($nl = strpos($text, "\n")) === false) {
            return null;
        }
        $head = json_decode(substr($text, 0, $nl), true);
        $body = substr($text, $nl + 1);
        if (!is_array($head) || ($head['v'] ?? null) !== 1 || !is_numeric($head['at'] ?? null) || !is_numeric($head['nextTry'] ?? null)
            || ($head['size'] ?? null) !== strlen($body)) {
            return null;
        }
        [$parsed, $decoded] = Json::decode($body);
        if (!$parsed || !Json::isRecord($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return ['at' => (float) $head['at'], 'nextTry' => (float) $head['nextTry'], 'answer' => ['body' => $decoded, 'text' => $body, 'status' => 200]];
    }

    /** @param Kept $kept */
    private static function write(string $file, array $kept): void
    {
        self::quiet(static function () use ($file, $kept): bool {
            $body = $kept['answer']['text'];
            $head = json_encode(['v' => 1, 'at' => $kept['at'], 'nextTry' => $kept['nextTry'], 'size' => strlen($body)], JSON_THROW_ON_ERROR);
            $new = tempnam(dirname($file), 'new'); // mode 0600; renamed, so a page never reads half a file
            if ($new === false) {
                return false;
            }
            if (file_put_contents($new, $head . "\n" . $body) === false || !rename($new, $file)) {
                unlink($new);
                return false;
            }
            return true;
        });
    }

    /**
     * Runs a file operation without warnings: a problem with the folder only means "no file".
     *
     * @template T
     * @param callable(): T $do
     * @return T|null
     */
    private static function quiet(callable $do): mixed
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $do();
        } catch (\Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
    }
}
