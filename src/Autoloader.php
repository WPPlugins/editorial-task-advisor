<?php
namespace MARR\Rebuild;
if (!defined('ABSPATH')) { exit; }
final class Autoloader {
    /** Preserve the physical installed-contract readiness expected by the domain resources. */
    public static function primeInstalledContracts($root) {
        $map = require $root . 'resources/classmap.php';
        foreach (array_unique(array_values($map)) as $relative) {
            $path = $root . $relative;
            if (is_file($path)) { require_once $path; }
        }
    }
    public static function register($root) {
        $map = require $root . 'resources/classmap.php';
        $prefix = 'MARR\\Rebuild\\';
        spl_autoload_register(static function ($class) use ($root, $map, $prefix) {
            if (isset($map[$class])) { $file = $root . $map[$class]; }
            elseif (strncmp($class, $prefix, strlen($prefix)) === 0 && preg_match('/\\A[A-Za-z0-9_\\\\]+\\z/D', $class)) { $file = $root . 'src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php'; }
            else { return; }
            // Premium resources intentionally do not exist in Free packages.
            if (is_file($file)) { require_once $file; }
        });
    }
}
