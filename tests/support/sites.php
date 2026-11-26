<?php

// Only the runner's temporary document root receives this multisite map.
foreach (glob(__DIR__ . '/simpletest/[0-9]*/settings.php') as $settings_file) {
  $id = basename(dirname($settings_file));
  if (ctype_digit($id)) {
    $sites['cgspace-' . $id . '.localhost'] = 'simpletest/' . $id;
  }
}
