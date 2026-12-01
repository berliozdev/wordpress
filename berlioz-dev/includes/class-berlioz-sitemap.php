<?php
/**
 * Berlioz Dev — état du sitemap XML (actions sitemap_status / sitemap_setup).
 *
 * Fournisseurs reconnus, par ordre de priorité : Yoast SEO, Rank Math,
 * All in One SEO, SEOPress, puis le sitemap natif de WordPress
 * (wp-sitemap.xml, 5.5+). Statut seulement : le connecteur n'installe ni ne
 * configure rien (sitemap_setup renvoie le même statut).
 *
 * Réponse compatible avec celle du module PrestaShop (installed, enabled,
 * id_shop, cron_url, sitemap_url, sitemap_file_exists, last_export) + provider.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Sitemap
{
    public static function setup(array $payload)
    {
        $status = self::status($payload);
        $status['setup'] = false;
        $status['note'] = 'statut seulement : aucune installation ni configuration côté WordPress';

        return $status;
    }

    public static function status(array $payload = array())
    {
        $blogId = (isset($payload['id_shop']) && (int) $payload['id_shop'] > 0) ? (int) $payload['id_shop'] : (is_multisite() ? (int) get_main_site_id() : 1);
        $switched = false;
        if (is_multisite() && $blogId !== get_current_blog_id()) {
            switch_to_blog($blogId);
            $switched = true;
        }
        try {
            $detected = self::detect();
            $home = home_url('/');
            $public = (bool) get_option('blog_public');
            $url = $detected['path'] !== null ? rtrim($home, '/') . '/' . ltrim($detected['path'], '/') : null;
            $result = array(
                'ok' => true,
                'status' => 200,
                'provider' => $detected['provider'],
                'installed' => $detected['provider'] !== null,
                'enabled' => $detected['enabled'],
                'id_shop' => $blogId,
                'cron_url' => null,
                'sitemap_url' => $url,
                'sitemap_file_exists' => is_file(Berlioz_Util::root() . '/sitemap.xml') || is_file(Berlioz_Util::root() . '/sitemap_index.xml'),
                'last_export' => null,
                'blog_public' => $public,
            );
            if (!empty($payload['check']) && $url !== null) {
                $res = wp_remote_get($url, array('timeout' => 8, 'redirection' => 3, 'sslverify' => false));
                $result['http_status'] = is_wp_error($res) ? 0 : (int) wp_remote_retrieve_response_code($res);
                $result['is_xml'] = !is_wp_error($res) && strpos((string) wp_remote_retrieve_body($res), '<?xml') !== false;
            }

            return $result;
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
    }

    /** @return array{provider: ?string, enabled: bool, path: ?string} */
    private static function detect()
    {
        if (defined('WPSEO_VERSION')) {
            $opts = get_option('wpseo');
            $enabled = !is_array($opts) || !isset($opts['enable_xml_sitemap']) || (bool) $opts['enable_xml_sitemap'];

            return array('provider' => 'yoast', 'enabled' => $enabled, 'path' => 'sitemap_index.xml');
        }
        if (defined('RANK_MATH_VERSION')) {
            $modules = (array) get_option('rank_math_modules', array());

            return array('provider' => 'rank_math', 'enabled' => in_array('sitemap', $modules, true), 'path' => 'sitemap_index.xml');
        }
        if (defined('AIOSEO_VERSION')) {
            return array('provider' => 'aioseo', 'enabled' => true, 'path' => 'sitemap.xml');
        }
        if (defined('SEOPRESS_VERSION')) {
            $opts = get_option('seopress_xml_sitemap_option_name');
            $enabled = is_array($opts) && !empty($opts['seopress_xml_sitemap_general_enable']);

            return array('provider' => 'seopress', 'enabled' => $enabled, 'path' => 'sitemaps.xml');
        }
        if (function_exists('wp_sitemaps_get_server')) {
            $server = wp_sitemaps_get_server();
            $enabled = is_object($server) && method_exists($server, 'sitemaps_enabled') ? (bool) $server->sitemaps_enabled() : false;
            $path = (get_option('permalink_structure') !== '') ? 'wp-sitemap.xml' : '?sitemap=index';

            return array('provider' => 'core', 'enabled' => $enabled, 'path' => $path);
        }

        return array('provider' => null, 'enabled' => false, 'path' => null);
    }
}
