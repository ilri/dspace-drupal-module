<?php

namespace Drupal\cgspace_importer\Commands;

use Drupal\cgspace_importer\ImportBatch;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drush\Commands\DrushCommands;
use GuzzleHttp\ClientInterface;

/**
 * Retains the original PHP entry points for existing callers.
 */
class CGSpaceImporterCommands extends DrushCommands {

  protected ImportBatch $batch;

  public function __construct(ConfigFactoryInterface $configFactory, ClientInterface $httpClient, LoggerChannelFactoryInterface $loggerChannelFactory) {
    parent::__construct();
    $this->batch = new ImportBatch($configFactory, $loggerChannelFactory);
  }

  public function create(array $options = ['all' => FALSE]): void {
    $this->batch->create($options);
  }

  public function update(string $last_modified = '', array $options = ['all' => FALSE]): void {
    $this->batch->update($last_modified, $options);
  }

  public function delete(array $options = ['all' => FALSE]): void {
    $this->batch->delete($options);
  }

  public function configuredCollectionIds(): ?array {
    return $this->batch->configuredCollectionIds();
  }

}
