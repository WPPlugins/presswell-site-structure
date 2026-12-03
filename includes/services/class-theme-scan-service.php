<?php

if ( ! defined( 'ABSPATH' ) ) {
  exit;
}

if ( ! class_exists( 'PWSS_Theme_Scan_Service' ) ) {
  /**
   * Finds lines in the active theme (and its parent) that still use another plugin's
   * functions or data, for the importers' reports.
   */
  class PWSS_Theme_Scan_Service {

    /**
     * Most lines reported.
     */
    const LIMIT = 50;

    /**
     * PHP lines matching a pattern, skipping commented-out lines and dependency folders.
     *
     * @param string $pattern Regular expression.
     *
     * @return string[] `path:line` entries, relative to the themes directory.
     */
    public function find( $pattern ) {
      $roots = array_unique( [ get_stylesheet_directory(), get_template_directory() ] );
      $themes = trailingslashit( get_theme_root() );
      $found = [];

      foreach ( $roots as $root ) {
        if ( ! is_dir( $root ) ) {
          continue;
        }

        $files = new RecursiveIteratorIterator( new RecursiveCallbackFilterIterator(
          new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
          static function( $file ) {
            return ! ( $file->isDir() && in_array( $file->getFilename(), [ 'node_modules', 'vendor', '.git' ], true ) );
          }
        ) );

        foreach ( $files as $file ) {
          if ( 'php' !== strtolower( $file->getExtension() ) ) {
            continue;
          }

          // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local theme files.
          $lines = explode( "\n", (string) file_get_contents( $file->getPathname() ) );

          foreach ( $lines as $number => $line ) {
            if ( preg_match( $pattern, $line ) && ! preg_match( '#^\s*(//|\*|/\*|\#)#', $line ) ) {
              $found[] = str_replace( $themes, '', $file->getPathname() ) . ':' . ( $number + 1 );

              if ( count( $found ) >= self::LIMIT ) {
                return $found;
              }
            }
          }
        }
      }

      return $found;
    }
  }
}
