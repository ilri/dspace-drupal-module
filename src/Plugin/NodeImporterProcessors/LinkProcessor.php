<?php

namespace Drupal\cgspace_importer\Plugin\NodeImporterProcessors;

use Drupal\cgspace_importer\Attribute\NodeImporterProcessor;
use Drupal\Core\StringTranslation\TranslatableMarkup;

use Drupal\cgspace_importer\BaseProcessor;
use Drupal\cgspace_importer\NodeImporterProcessorInterface;

#[NodeImporterProcessor(
  id: 'cgspace_processor_link',
  label: new TranslatableMarkup('Link Processor'),
  description: new TranslatableMarkup('Provides Link processor for CGSpace Importer plugin'),
)]
class LinkProcessor extends BaseProcessor implements NodeImporterProcessorInterface {

  /**
   * {@inheritDoc}
   */
  public function process(string $source, string $target, array $item):array {

    $value = $this->getSourceValue($source, $item);

    if(!is_null($value)) {
      $result = [
        $target => [
          'uri' => $value
        ]
      ];

      if(isset($this->configuration['title'])) {
        $title = $this->getSourceValue($this->configuration['title'], $item);
        if ($title !== NULL) {
          $result[$target] += ['title' => $title];
        }

      }

      return $result;
    }

    return [];
  }


}
