<?php

namespace Drupal\cgspace_importer\Plugin\NodeImporterProcessors;

use Drupal\cgspace_importer\Attribute\NodeImporterProcessor;
use Drupal\Core\StringTranslation\TranslatableMarkup;

use Drupal\cgspace_importer\BaseProcessor;
use Drupal\cgspace_importer\NodeImporterProcessorInterface;

#[NodeImporterProcessor(
  id: 'cgspace_processor_default',
  label: new TranslatableMarkup('Default Processor'),
  description: new TranslatableMarkup('Provides default processor for CGSpace Importer plugin'),
)]
class DefaultProcessor extends BaseProcessor implements NodeImporterProcessorInterface {

  /**
   * {@inheritDoc}
   */
  public function process(string $source, string $target, array $item):array {

    $value = $this->getSourceValue($source, $item);

    if(!is_null($value)) {
      return [$target => $value];
    }

    return [];
  }


}
