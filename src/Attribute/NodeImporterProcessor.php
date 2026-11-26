<?php

namespace Drupal\cgspace_importer\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Describes a CGSpace field processor.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
class NodeImporterProcessor extends Plugin {

  public function __construct(
    string $id,
    public readonly TranslatableMarkup $label,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly ?string $api = NULL,
    ?string $deriver = NULL,
  ) {
    parent::__construct($id, $deriver);
  }

}
