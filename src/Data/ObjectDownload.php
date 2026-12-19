<?php

// Downloads the dump from the environment's transfer bucket to a file (R90, R11), with the one-off task's own role:
// GetObject on data-moves/* is the task role's only reach there, so no URL, token or key is passed to the task. It
// hashes the file on the way. A cut stream, a dropped connection or a 5xx is resumed with Range from the bytes already
// written (the hash carries on); an answer that ignores the Range is read again from the start. The size and SHA-256
// the dump reported are optional (R15: on route B the trailer inside the copy is the integrity check): without a size
// it takes the one S3 states on the first answer. It refuses when the disk has too little room (before the first
// request when the size is known, else before the first byte is written), and when the object is not the size
// expected, grows past it, or has another SHA-256. Five cuts in a row without a byte of progress end it. AWS's own exceptions are never
// passed on (their messages name the request), only a status in words.

namespace Moonrise\Runtime\Data;

use AsyncAws\Core\Exception\Http\HttpException;
use AsyncAws\Core\Exception\Http\NetworkException;
use AsyncAws\S3\Result\GetObjectOutput;
use AsyncAws\S3\S3Client;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Moonrise\Runtime\Aws\RoleCredentials;
use Moonrise\Runtime\Data\Exceptions\DataLoadRefused;
use ReflectionClass;
use Throwable;

final class ObjectDownload
{
    /** Room kept free beside the copy, for the app's own temporary files while it loads. */
    public const int HEADROOM_BYTES = 64 * 1024 * 1024;

    private const int ATTEMPTS = 5;

    /** @var Closure(string): (float|false) */
    private readonly Closure $freeBytes;

    /** @var Closure(int): void */
    private readonly Closure $pause;

    /**
     * @param  (Closure(string): (float|false))|null  $freeBytes  free bytes in a directory (disk_free_space)
     * @param  (Closure(int): void)|null  $pause  waits this many seconds between attempts (sleep)
     */
    public function __construct(private readonly S3Client $s3, ?Closure $freeBytes = null, ?Closure $pause = null)
    {
        $this->freeBytes = $freeBytes ?? static fn (string $directory): float|false => @disk_free_space($directory);
        $this->pause = $pause ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** Signed with the task role's credentials (never an app's own AWS keys), in the environment's region. */
    public static function forTheTaskRole(Config $config): self
    {
        return new self(new S3Client(['region' => $config->get('moonrise.aws.region')], RoleCredentials::forContainer(getenv())));
    }

    /**
     * @param  int|null  $bytes  the size the dump reported, or null to take the one S3 states
     * @param  string|null  $sha256  the SHA-256 the dump reported, or null when it reported none
     * @param  (callable(int, int): void)|null  $progress  called with the bytes written so far and the bytes expected
     * @return array{int, string} the file's size and SHA-256 (lower-case hex)
     *
     * @throws DataLoadRefused
     */
    public function download(string $bucket, string $key, string $path, ?int $bytes, ?string $sha256, ?callable $progress = null): array
    {
        if ($bytes !== null) {
            $this->ensureRoom($path, $bytes);
        }

        $file = @fopen($path, 'w+b');

        if ($file === false) {
            throw new DataLoadRefused('the copy cannot be written to the task\'s disk');
        }

        try {
            $written = $this->fetch($bucket, $key, $path, $file, $bytes, $progress);
        } finally {
            fclose($file);
        }

        if ($sha256 !== null && ! hash_equals(strtolower($sha256), $written)) {
            throw new DataLoadRefused('the copy\'s SHA-256 is not the one the dump reported');
        }

        return [(int) $bytes, $written];
    }

    /**
     * @throws DataLoadRefused
     */
    private function ensureRoom(string $path, int $bytes): void
    {
        $free = ($this->freeBytes)(dirname($path));

        if ($free !== false && $free < $bytes + self::HEADROOM_BYTES) {
            throw new DataLoadRefused(sprintf('the task has too little free space for the copy: %d bytes free, %d needed', (int) $free, $bytes + self::HEADROOM_BYTES));
        }
    }

    /**
     * @param  resource  $file
     * @param  int|null  $bytes  set to the size S3 states when it comes in null
     * @param  (callable(int, int): void)|null  $progress
     * @return string the SHA-256 of what was written
     */
    private function fetch(string $bucket, string $key, string $path, mixed $file, ?int &$bytes, ?callable $progress): string
    {
        $hash = hash_init('sha256');
        $have = 0;
        $cuts = 0;

        while (true) {
            try {
                $object = $this->s3->getObject(['Bucket' => $bucket, 'Key' => $key, 'Range' => $have > 0 ? "bytes={$have}-" : null]);
                $object->resolve();
            } catch (HttpException $answered) {
                $status = $answered->getResponse()->getStatusCode();

                if ($status === 416 && $have === $bytes) {
                    break;
                }

                if ($status < 500 && $status !== 408 && $status !== 429) {
                    throw new DataLoadRefused(self::refusal($status));
                }

                $this->cut(++$cuts, $have, $bytes);

                continue;
            } catch (NetworkException) {
                $this->cut(++$cuts, $have, $bytes);

                continue;
            } catch (Throwable $unexpected) {
                throw new DataLoadRefused('the download could not start ('.(new ReflectionClass($unexpected))->getShortName().')');
            }

            if ($have > 0 && $object->getContentRange() === null) {
                // The Range was ignored: the body is the whole object again.
                ftruncate($file, 0);
                rewind($file);
                $hash = hash_init('sha256');
                $have = 0;
            }

            if ($bytes === null) {
                $bytes = self::statedSize($object);
                $this->ensureRoom($path, $bytes);
            }

            $this->checkAdvertisedSize($object, $have, $bytes);
            $before = $have;

            try {
                foreach ($object->getBody()->getChunks() as $chunk) {
                    if ($have + strlen($chunk) > $bytes) {
                        throw new DataLoadRefused("the copy in the bucket is larger than the {$bytes} bytes expected");
                    }

                    fwrite($file, $chunk);
                    hash_update($hash, $chunk);
                    $have += strlen($chunk);

                    if ($progress !== null) {
                        $progress($have, $bytes);
                    }
                }
            } catch (DataLoadRefused $refused) {
                throw $refused;
            } catch (Throwable) {
                // A cut stream: resumed below from the bytes written.
            }

            if ($have === $bytes) {
                break;
            }

            $cuts = $have > $before ? 1 : $cuts + 1;
            $this->cut($cuts, $have, $bytes);
        }

        return hash_final($hash);
    }

    /**
     * A first answer must say the whole object is the size expected; a resumed one must start where the file ends
     * and say the same total.
     */
    private function checkAdvertisedSize(GetObjectOutput $object, int $have, int $bytes): void
    {
        $range = $object->getContentRange();

        if ($range !== null) {
            if (preg_match('/^bytes (\d+)-\d+\/(\d+|\*)$/', $range, $parts) !== 1 || (int) $parts[1] !== $have) {
                throw new DataLoadRefused('the bucket resumed the download at the wrong place');
            }

            if ($parts[2] !== '*' && (int) $parts[2] !== $bytes) {
                throw new DataLoadRefused("the copy in the bucket is {$parts[2]} bytes, not the {$bytes} expected");
            }

            return;
        }

        $length = $object->getContentLength();

        if ($length !== null && $length !== $bytes) {
            throw new DataLoadRefused("the copy in the bucket is {$length} bytes, not the {$bytes} expected");
        }
    }

    /**
     * The object's whole size as S3 states it on a first answer.
     *
     * @throws DataLoadRefused when it states none
     */
    private static function statedSize(GetObjectOutput $object): int
    {
        $length = $object->getContentLength();

        if ($object->getContentRange() !== null || $length === null || $length < 1) {
            throw new DataLoadRefused('the bucket did not say how large the copy is');
        }

        return $length;
    }

    /**
     * @throws DataLoadRefused after the last attempt
     */
    private function cut(int $cuts, int $have, ?int $bytes): void
    {
        if ($cuts >= self::ATTEMPTS) {
            throw new DataLoadRefused("the download was cut {$cuts} times in a row, at {$have}".($bytes === null ? '' : " of {$bytes}").' bytes');
        }

        ($this->pause)(2 ** ($cuts - 1));
    }

    private static function refusal(int $status): string
    {
        return match ($status) {
            403 => 'the task\'s role may not read the copy (HTTP 403)',
            404 => 'the copy is not in the bucket (HTTP 404)',
            default => "the bucket answered HTTP {$status} to the download",
        };
    }
}
