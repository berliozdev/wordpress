<?php
/**
 * Berlioz Dev — vidage des caches après un correctif ou une mise à jour :
 * cache objet, opcache, et extensions de cache connues si elles sont
 * présentes (WP Rocket, W3 Total Cache, LiteSpeed Cache, WP Super Cache,
 * Autoptimize, WP Fastest Cache, SiteGround Optimizer, Breeze). Chaque purge
 * est isolée et jamais fatale.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Cache
{
    /**
     * @return string[] caches effectivement vidés
     */
    public static function clear_all()
    {
        $done = array();
        $try = static function ($name, $fn) use (&$done) {
            try {
                if ($fn() !== false) {
                    $done[] = $name;
                }
            } catch (Throwable $e) {
                // Purge suivante.
            }
        };

        $try('object_cache', static function () {
            return function_exists('wp_cache_flush') ? wp_cache_flush() : false;
        });
        $try('opcache', static function () {
            return function_exists('opcache_reset') ? @opcache_reset() : false;
        });
        $try('wp_rocket', static function () {
            if (function_exists('rocket_clean_domain')) {
                rocket_clean_domain();
                if (function_exists('rocket_clean_minify')) {
                    rocket_clean_minify();
                }

                return true;
            }

            return false;
        });
        $try('w3_total_cache', static function () {
            if (function_exists('w3tc_flush_all')) {
                w3tc_flush_all();

                return true;
            }

            return false;
        });
        $try('litespeed_cache', static function () {
            if (defined('LSCWP_V') || class_exists('LiteSpeed\Core')) {
                do_action('litespeed_purge_all');

                return true;
            }

            return false;
        });
        $try('wp_super_cache', static function () {
            if (function_exists('wp_cache_clear_cache')) {
                wp_cache_clear_cache();

                return true;
            }

            return false;
        });
        $try('autoptimize', static function () {
            if (class_exists('autoptimizeCache') && method_exists('autoptimizeCache', 'clearall')) {
                autoptimizeCache::clearall();

                return true;
            }

            return false;
        });
        $try('wp_fastest_cache', static function () {
            if (isset($GLOBALS['wp_fastest_cache']) && method_exists($GLOBALS['wp_fastest_cache'], 'deleteCache')) {
                $GLOBALS['wp_fastest_cache']->deleteCache(true);

                return true;
            }

            return false;
        });
        $try('sg_optimizer', static function () {
            if (function_exists('sg_cachepress_purge_cache')) {
                sg_cachepress_purge_cache();

                return true;
            }

            return false;
        });
        $try('breeze', static function () {
            if (class_exists('Breeze_PurgeCache') && method_exists('Breeze_PurgeCache', 'breeze_cache_flush')) {
                Breeze_PurgeCache::breeze_cache_flush();

                return true;
            }

            return false;
        });

        return $done;
    }
}
