<?php
/**
 * Berlioz Dev — opérations d'administration rejouées sur le site réel
 * (action backoffice_op), catalogue fermé :
 *
 *  - deactivate_plugin / activate_plugin {plugin: <slug>, network?: bool, blog_id?: int}
 *  - lock_user {user_id | login} : rôles retirés sur tous les sites,
 *    super-admin révoqué, sessions détruites ; rôles d'avant gardés pour
 *    unlock_user (annulation)
 *  - unlock_user {user_id}
 *  - destroy_sessions {user_id}
 *  - set_option {name, value, blog_id?} sur liste blanche :
 *    users_can_register, default_role, blog_public
 *  - clear_cache
 *  - core_upgrade_probe / core_upgrade_run / core_upgrade_status (alias des
 *    actions du même nom)
 *
 * Chaque opération qui change un état renvoie un descripteur `undo` (op +
 * params inverses) pour que la plateforme annule les opérations déjà
 * appliquées si une suivante échoue. Jamais les extensions de paiement,
 * jamais WooCommerce lui-même, jamais le connecteur.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Backoffice
{
    const BLOCKED_FRAGMENTS = array(
        'payment', 'paypal', 'stripe', 'axepta', 'payplug', 'adyen', 'monetico', 'systempay',
        'payzen', 'hipay', 'alma', 'mollie', 'klarna', 'square', 'braintree', 'lyra', 'sumup', 'gateway',
    );
    const BLOCKED_EXACT = array('berlioz-dev', 'woocommerce');

    const OPTION_WHITELIST = array('users_can_register', 'default_role', 'blog_public');

    const META_LOCKED_ROLES = 'berlioz_dev_locked_roles';

    public static function run(array $payload)
    {
        $op = isset($payload['op']) ? (string) $payload['op'] : '';
        $params = (isset($payload['params']) && is_array($payload['params'])) ? $payload['params'] : array();
        Berlioz_Inventory::load_admin_includes();

        switch ($op) {
            case 'deactivate_plugin':
                return self::toggle_plugin($params, false);
            case 'activate_plugin':
                return self::toggle_plugin($params, true);
            case 'lock_user':
                return self::lock_user($params);
            case 'unlock_user':
                return self::unlock_user($params);
            case 'destroy_sessions':
                return self::destroy_sessions($params);
            case 'set_option':
                return self::set_option($params);
            case 'clear_cache':
                return array('ok' => true, 'status' => 200, 'cleared' => Berlioz_Cache::clear_all());
            case 'core_upgrade_probe':
            case 'core_upgrade_precheck':
            case 'core_upgrade_run':
            case 'core_upgrade_status':
                return Berlioz_Core_Upgrade::run($op, $params);
            default:
                return array('ok' => false, 'status' => 400, 'error' => 'unknown_backoffice_op', 'op' => $op);
        }
    }

    public static function is_blocked_plugin($slug)
    {
        $lower = strtolower((string) $slug);
        if (in_array($lower, self::BLOCKED_EXACT, true)) {
            return true;
        }
        foreach (self::BLOCKED_FRAGMENTS as $fragment) {
            if (strpos($lower, $fragment) !== false) {
                return true;
            }
        }

        return false;
    }

    private static function plugin_file($slug)
    {
        foreach (get_plugins() as $file => $data) {
            if (Berlioz_Inventory::plugin_slug($file) === $slug) {
                return $file;
            }
        }

        return null;
    }

    private static function toggle_plugin(array $params, $enable)
    {
        $slug = isset($params['plugin']) ? (string) $params['plugin'] : (isset($params['module']) ? (string) $params['module'] : '');
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{0,99}$/i', $slug)) {
            return array('ok' => false, 'status' => 400, 'error' => 'invalid_plugin');
        }
        if (self::is_blocked_plugin($slug)) {
            return array('ok' => false, 'status' => 403, 'error' => 'blocked_plugin');
        }
        $file = self::plugin_file($slug);
        if ($file === null) {
            return array('ok' => false, 'status' => 404, 'error' => 'plugin_not_installed');
        }
        $network = is_multisite() && !empty($params['network']);
        $blogId = isset($params['blog_id']) ? (int) $params['blog_id'] : 0;
        $switched = false;
        if (is_multisite() && !$network && $blogId > 0 && $blogId !== get_current_blog_id()) {
            switch_to_blog($blogId);
            $switched = true;
        }
        try {
            $wasActive = $network ? is_plugin_active_for_network($file) : is_plugin_active($file);
            if ($wasActive === $enable) {
                return array('ok' => true, 'status' => 200, 'plugin' => $slug, 'was_active' => $wasActive, 'now_active' => $wasActive, 'noop' => true);
            }
            if ($enable) {
                // Activation complète (hook d'activation compris) : l'extension
                // étant inactive, son code n'est pas encore chargé ici.
                $result = activate_plugin($file, '', $network, false);
                if (is_wp_error($result)) {
                    return array('ok' => false, 'status' => 500, 'error' => 'enable_failed', 'message' => $result->get_error_message());
                }
            } else {
                deactivate_plugins($file, false, $network);
            }
            $nowActive = $network ? is_plugin_active_for_network($file) : is_plugin_active($file);
        } finally {
            if ($switched) {
                restore_current_blog();
            }
        }
        if ($nowActive !== $enable) {
            return array('ok' => false, 'status' => 500, 'error' => $enable ? 'enable_failed' : 'disable_failed');
        }
        Berlioz_Cache::clear_all();
        $undoParams = array('plugin' => $slug);
        if ($network) {
            $undoParams['network'] = true;
        }
        if ($blogId > 0) {
            $undoParams['blog_id'] = $blogId;
        }

        return array(
            'ok' => true, 'status' => 200, 'plugin' => $slug,
            'was_active' => $wasActive, 'now_active' => $enable,
            'undo' => array('op' => $enable ? 'deactivate_plugin' : 'activate_plugin', 'params' => $undoParams),
        );
    }

    private static function find_user(array $params)
    {
        if (!empty($params['user_id'])) {
            return get_user_by('id', (int) $params['user_id']);
        }
        if (!empty($params['login'])) {
            return get_user_by('login', (string) $params['login']);
        }

        return false;
    }

    /** Administrateurs restants hors $exceptId (garde-fou : jamais le dernier). */
    private static function other_admins_count($exceptId)
    {
        $count = 0;
        foreach (get_users(array('role' => 'administrator', 'fields' => 'ID', 'number' => 50)) as $id) {
            if ((int) $id !== (int) $exceptId) {
                ++$count;
            }
        }
        if (is_multisite()) {
            foreach ((array) get_super_admins() as $login) {
                $u = get_user_by('login', $login);
                if ($u && (int) $u->ID !== (int) $exceptId) {
                    ++$count;
                }
            }
        }

        return $count;
    }

    private static function lock_user(array $params)
    {
        $user = self::find_user($params);
        if (!$user) {
            return array('ok' => false, 'status' => 404, 'error' => 'user_not_found');
        }
        if (self::other_admins_count($user->ID) === 0) {
            return array('ok' => false, 'status' => 409, 'error' => 'last_admin');
        }
        $previous = array('sites' => array(), 'super_admin' => false);
        $siteIds = is_multisite() ? array_keys(get_blogs_of_user($user->ID)) : array(get_current_blog_id());
        foreach ($siteIds as $blogId) {
            $switched = is_multisite() && (int) $blogId !== get_current_blog_id();
            if ($switched) {
                switch_to_blog($blogId);
            }
            $u = new WP_User($user->ID);
            $previous['sites'][(int) $blogId] = array_values((array) $u->roles);
            $u->set_role('');
            if ($switched) {
                restore_current_blog();
            }
        }
        if (is_multisite() && is_super_admin($user->ID)) {
            $previous['super_admin'] = true;
            revoke_super_admin($user->ID);
        }
        if (!get_user_meta($user->ID, self::META_LOCKED_ROLES, true)) {
            update_user_meta($user->ID, self::META_LOCKED_ROLES, $previous);
        }
        WP_Session_Tokens::get_instance($user->ID)->destroy_all();

        return array(
            'ok' => true, 'status' => 200, 'user_id' => (int) $user->ID,
            'previous_roles' => $previous['sites'], 'super_admin_revoked' => $previous['super_admin'],
            'sessions_destroyed' => true,
            'undo' => array('op' => 'unlock_user', 'params' => array('user_id' => (int) $user->ID)),
        );
    }

    private static function unlock_user(array $params)
    {
        $user = self::find_user($params);
        if (!$user) {
            return array('ok' => false, 'status' => 404, 'error' => 'user_not_found');
        }
        $previous = get_user_meta($user->ID, self::META_LOCKED_ROLES, true);
        if (!is_array($previous) || empty($previous['sites'])) {
            return array('ok' => false, 'status' => 409, 'error' => 'not_locked');
        }
        foreach ($previous['sites'] as $blogId => $roles) {
            $switched = is_multisite() && (int) $blogId !== get_current_blog_id();
            if ($switched) {
                switch_to_blog((int) $blogId);
            }
            $u = new WP_User($user->ID);
            $u->set_role('');
            foreach ((array) $roles as $role) {
                $u->add_role($role);
            }
            if ($switched) {
                restore_current_blog();
            }
        }
        if (!empty($previous['super_admin']) && is_multisite()) {
            grant_super_admin($user->ID);
        }
        delete_user_meta($user->ID, self::META_LOCKED_ROLES);

        return array('ok' => true, 'status' => 200, 'user_id' => (int) $user->ID, 'restored_roles' => $previous['sites']);
    }

    private static function destroy_sessions(array $params)
    {
        $user = self::find_user($params);
        if (!$user) {
            return array('ok' => false, 'status' => 404, 'error' => 'user_not_found');
        }
        WP_Session_Tokens::get_instance($user->ID)->destroy_all();

        return array('ok' => true, 'status' => 200, 'user_id' => (int) $user->ID, 'sessions_destroyed' => true);
    }

    private static function set_option(array $params)
    {
        $name = isset($params['name']) ? (string) $params['name'] : '';
        if (!in_array($name, self::OPTION_WHITELIST, true)) {
            return array('ok' => false, 'status' => 403, 'error' => 'option_not_allowed');
        }
        if (!array_key_exists('value', $params)) {
            return array('ok' => false, 'status' => 400, 'error' => 'missing_value');
        }
        $value = $params['value'];
        if ($name === 'default_role') {
            $role = get_role((string) $value);
            if (!$role || $role->has_cap('manage_options') || $role->has_cap('edit_others_posts') || $role->has_cap('manage_woocommerce')) {
                return array('ok' => false, 'status' => 400, 'error' => 'invalid_role');
            }
            $value = (string) $value;
        } else {
            $value = (string) ((int) (bool) $value);
        }
        $blogId = isset($params['blog_id']) ? (int) $params['blog_id'] : 0;
        $switched = false;
        if (is_multisite() && $blogId > 0 && $blogId !== get_current_blog_id()) {
            switch_to_blog($blogId);
            $switched = true;
        }
        $previous = get_option($name);
        update_option($name, $value);
        $now = get_option($name);
        if ($switched) {
            restore_current_blog();
        }
        $undo = array('name' => $name, 'value' => $previous);
        if ($blogId > 0) {
            $undo['blog_id'] = $blogId;
        }

        return array(
            'ok' => (string) $now === (string) $value, 'status' => 200, 'name' => $name,
            'previous' => $previous, 'value' => $now,
            'undo' => array('op' => 'set_option', 'params' => $undo),
        );
    }
}
