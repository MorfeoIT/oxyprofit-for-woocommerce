<?php
/**
 * Constants PHPStan needs but the WordPress stubs do not define.
 *
 * Loaded only during static analysis, never shipped and never executed by
 * WordPress. Kept under tests/ so the build script excludes it.
 *
 * @package Oxysoft\OxyProfit
 */

declare(strict_types=1);

define( 'ABSPATH', '/wordpress/' );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'ARRAY_N', 'ARRAY_N' );
define( 'OBJECT', 'OBJECT' );
