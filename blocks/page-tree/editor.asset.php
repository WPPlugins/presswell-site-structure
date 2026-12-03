<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

// Dependencies of editor.js (written without a build step, so listed by hand).
return [
  'dependencies' => [ 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n', 'wp-data', 'wp-core-data', 'wp-server-side-render' ],
  'version' => '1.0.0',
];
