<?php

namespace Drupal\cgspace_extension_test\Plugin\NodeImporterProcessors;

use Drupal\cgspace_importer\BaseProcessor;

/**
 * @NodeImporterProcessor(
 *   id = "cgspace_processor_consumer",
 *   label = @Translation("Consumer")
 * )
 */
class Consumer extends BaseProcessor {

  public function process(string $source, string $target, array $item): array {
    return [$target => $this->pluginDefinition['title_prefix'] . $item[$source]];
  }

}
