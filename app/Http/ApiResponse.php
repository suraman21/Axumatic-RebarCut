<?php

declare(strict_types=1);

namespace App\Http;

use App\Auth\AuthException;
use App\Import\ImportException;
use App\Process\ProcessException;
use App\Support\ErrorCatalog;
use RuntimeException;
use Throwable;

/**
 * Turns exceptions into catalogue errors, once, for every endpoint.
 *
 * Rules (docs/API.md §1): the browser sees a code, a catalogued sentence and a
 * `detail` line an engineer can act on — never a class name, a path or a stack
 * trace. Anything unexpected is logged with a correlation id and reported as
 * E9000, so a bug cannot masquerade as a user mistake.
 */
final class ApiResponse
{
    /**
     * @param callable():array<string,mixed> $handler returns the `data` payload
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function guard(callable $handler, int $successStatus = 200): array
    {
        try {
            return Json::success($handler(), $successStatus);
        } catch (AuthException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (ImportException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (RequestException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (ProcessException $error) {
            // The engine could not start or could not be trusted. This used to
            // be swallowed by the RuntimeException branch below and reported as
            // a full disk (E4001), which sent people looking in the wrong place.
            return Json::error($error->errorCode, null, ['detail' => $error->getMessage()]);
        } catch (RuntimeException $error) {
            // Storage layer: the disk is full, unwritable or out of inodes.
            $id = Json::correlationId();
            error_log(sprintf('[%s] storage: %s in %s:%d', $id, $error->getMessage(), $error->getFile(), $error->getLine()));
            return Json::error('E4001', null, [], $id);
        }
    }

    /**
     * Same error handling for a download that is not JSON (the CSV cutting list):
     * on success `$handler` returns a complete response array, on failure the
     * caller still gets a JSON error envelope the browser can read.
     *
     * @param callable():array{status:int,headers:array<string,string>,body:string} $handler
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function guardDownload(callable $handler): array
    {
        try {
            return $handler();
        } catch (AuthException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (ImportException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (RequestException $error) {
            return Json::error($error->errorCode, null, $error->detail !== '' ? ['detail' => $error->detail] : []);
        } catch (ProcessException $error) {
            return Json::error($error->errorCode, null, ['detail' => $error->getMessage()]);
        } catch (RuntimeException $error) {
            $id = Json::correlationId();
            error_log(sprintf('[%s] storage: %s in %s:%d', $id, $error->getMessage(), $error->getFile(), $error->getLine()));
            return Json::error('E4001', null, [], $id);
        }
    }

    /** Coded error without an exception, e.g. a refused cross-site upload. */
    public static function refuse(string $code, string $detail = ''): array
    {
        return Json::error($code, null, $detail !== '' ? ['detail' => $detail] : []);
    }
}
