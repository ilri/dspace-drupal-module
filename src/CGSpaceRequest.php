<?php

namespace Drupal\cgspace_importer;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A serial CGSpace GET. Retries temporary responses with a Retry-After header.
 */
final class CGSpaceRequest {

  private const TIMEOUT_SECONDS = 120;

  private static int $elapsedNanoseconds = 0;

  /**
   * Cumulative time inside the HTTP client for this process, including retries.
   */
  public static function elapsedNanoseconds(): int {
    return self::$elapsedNanoseconds;
  }

  /**
   * Drupal HTTP middleware. Each redirect uses the remaining CGSpace deadline.
   */
  public function __invoke(): callable {
    return static fn (callable $next) =>
      static function (RequestInterface $request, array $options) use ($next) {
        if (isset($options['cgspace_deadline'])) {
          $options['timeout'] = self::remainingTimeout($options);
        }
        return $next($request, $options);
      };
  }

  public static function get(ClientInterface $client, string $url, array $options = []): ResponseInterface {
    $limit = $options['timeout'] ?? self::TIMEOUT_SECONDS;
    $limit = $limit > 0 ? min($limit, self::TIMEOUT_SECONDS) : self::TIMEOUT_SECONDS;
    $deadline = hrtime(TRUE) + (int) ($limit * 1_000_000_000);
    $options['cgspace_deadline'] = $deadline;
    // Keep the retry and file error paths consistent on custom site clients.
    $options['http_errors'] = TRUE;
    for ($attempt = 0; ; $attempt++) {
      $started = hrtime(TRUE);
      try {
        $options['timeout'] = self::remainingTimeout($options);
        $response = $client->request('GET', $url, $options);
        if (hrtime(TRUE) >= $deadline) {
          throw new \UnexpectedValueException('CGSpace HTTP request timed out.');
        }
        return $response;
      }
      catch (RequestException $error) {
        $response = $error->getResponse();
        $header = trim($response?->getHeaderLine('Retry-After') ?? '');
        if ($attempt >= 2 || !in_array($response?->getStatusCode(), [429, 503], TRUE) || $header === '') {
          throw $error;
        }
        if (ctype_digit($header)) {
          $seconds = (int) $header;
        }
        else {
          $time = strtotime($header);
          if ($time === FALSE) {
            throw $error;
          }
          $seconds = max(0, $time - time());
        }
        if ($seconds >= ($deadline - hrtime(TRUE)) / 1_000_000_000) {
          throw $error;
        }
        $options['delay'] = $seconds * 1000;
      }
      finally {
        self::$elapsedNanoseconds += hrtime(TRUE) - $started;
      }
    }
  }

  private static function remainingTimeout(array $options): float {
    // The handler waits out the delay before starting its transfer timeout.
    $milliseconds = intdiv($options['cgspace_deadline'] - hrtime(TRUE), 1_000_000) - ($options['delay'] ?? 0);
    if ($milliseconds < 1) {
      throw new \UnexpectedValueException('CGSpace HTTP request timed out.');
    }
    return $milliseconds / 1000;
  }

}
