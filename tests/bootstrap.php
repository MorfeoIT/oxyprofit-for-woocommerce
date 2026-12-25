<?php
/**
 * PHPUnit bootstrap.
 *
 * The unit suite runs without WordPress: the Domain and Engine layers are plain
 * PHP by design, so they load through Composer's autoloader alone. The
 * integration suite loads the WordPress test library on top of this.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

$wpi_autoload = __DIR__ . '/../vendor/autoload.php';

if ( ! file_exists( $wpi_autoload ) ) {
	fwrite( STDERR, "Run 'composer install' before the test suite.\n" );
	exit( 1 );
}

require $wpi_autoload;
