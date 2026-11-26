<?php

namespace Drupal\cgspace_importer\Drush;

use Drupal\cgspace_importer\CGSpaceRequest;
use Drush\Drush;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\StreamOutput;

/**
 * Displays inventory and publication progress on the worker's forwarded stderr.
 */
final class BatchProgress {

  private static ?self $active = NULL;
  private ?ProgressBar $bar = NULL;
  private float $lastDraw = 0;
  private int $started;
  private int $fetchAtStart;
  private array $previousTimings;

  private function __construct(private readonly OutputInterface $output, private readonly string $source) {
    if ($output->isDecorated()) {
      $this->bar = new ProgressBar($output);
      $this->bar->setBarWidth(24);
    }
  }

  /**
   * The parent sees the user's terminal. Drush connects the worker to a pipe.
   */
  public static function mode(): ?string {
    if (PHP_SAPI !== 'cli' || !class_exists(Drush::class) || !Drush::hasService('output')) {
      return NULL;
    }
    $output = Drush::output();
    if ($output instanceof ConsoleOutputInterface) {
      $output = $output->getErrorOutput();
    }
    if ($output->isQuiet()) {
      return NULL;
    }
    return $output->isDecorated() && !$output->isDebug() ? 'bar' : 'log';
  }

  public static function forBatch(string $source, array $previousTimings): ?self {
    $batch = batch_get();
    $set = $batch['sets'][$batch['current_set'] ?? 0] ?? [];
    $mode = $set['cgspace_progress'] ?? NULL;
    if (PHP_SAPI !== 'cli' || $mode === NULL) {
      return NULL;
    }
    if ($source === 'collection') {
      $number = $set['total'] - $set['count'] + 1;
      $source = "collection $number/" . $set['cgspace_collections'];
    }
    $progress = self::$active ??= new self(new StreamOutput(STDERR, OutputInterface::VERBOSITY_NORMAL, $mode === 'bar'), $source);
    $progress->started = hrtime(TRUE);
    $progress->fetchAtStart = CGSpaceRequest::elapsedNanoseconds();
    $progress->previousTimings = $previousTimings;
    return $progress;
  }

  /**
   * Only persist durations. A later batch step may run in another process.
   */
  public function timings(): array {
    $elapsed = hrtime(TRUE) - $this->started;
    $fetch = CGSpaceRequest::elapsedNanoseconds() - $this->fetchAtStart;
    return [
      'fetch' => ($this->previousTimings['fetch'] ?? 0) + $fetch,
      'processing' => ($this->previousTimings['processing'] ?? 0) + ($elapsed - $fetch),
    ];
  }

  public function fetch(string $resource, int $indexed, ?int $total = NULL): void {
    // Leave the actual request on screen even when the previous page was fast.
    $this->show("Fetch $resource", $indexed, $total, $this->bar !== NULL);
  }

  public function show(string $phase, int $indexed, ?int $total = NULL, bool $force = FALSE): void {
    if ($this->shouldDraw($force)) {
      $this->draw("$phase · $this->source", 'items indexed', $indexed, $total);
    }
  }

  public function publications(int $processed, int $total): void {
    if (!$this->shouldDraw($processed === $total)) {
      return;
    }
    $times = $this->timings();
    $label = 'Fetch ' . self::duration($times['fetch']) . ' · Processing ' . self::duration($times['processing']);
    $this->draw($label, 'publications processed', $processed, $total);
    if ($processed === $total) {
      $this->close();
    }
  }

  private static function duration(int $nanoseconds): string {
    $seconds = intdiv($nanoseconds, 1_000_000_000);
    return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60);
  }

  private function shouldDraw(bool $force): bool {
    $now = microtime(TRUE);
    if (!$force && $now - $this->lastDraw < ($this->bar ? 0.2 : 30)) {
      return FALSE;
    }
    $this->lastDraw = $now;
    return TRUE;
  }

  private function draw(string $label, string $unit, int $current, ?int $total): void {
    $count = $total === NULL ? (string) $current : "$current/$total";
    if ($this->bar === NULL) {
      $this->output->writeln("$label · $count $unit");
      return;
    }
    $this->bar->setMaxSteps($total ?? 0);
    $this->bar->setFormat('[%bar%] ' . ($total > 0 ? '%percent:3s%%  ' : '') . "$count $unit\n%message%");
    $this->bar->setMessage($label);
    $this->bar->setProgress($current);
    $this->bar->display();
  }

  public function close(): void {
    if ($this->bar !== NULL) {
      $this->output->writeln('');
    }
    self::$active = NULL;
  }

}
