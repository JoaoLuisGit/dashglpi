<?php

/**
 * Plugin DashGLPI - Dashboard avançado para GLPI
 *
 * @author  Diogo Berlanda (autor original)
 * @author  João Luiz (modificações)
 * @license GPLv3+
 */

define('PLUGIN_DASHGLPI_VERSION', '1.2.0');
define('PLUGIN_DASHGLPI_MIN_GLPI_VERSION', '11.0.0');
define('PLUGIN_DASHGLPI_MAX_GLPI_VERSION', '11.0.99');

function plugin_version_dashglpi()
{
    return [
        'name'         => 'Dashboard GLPI Pro',
        'version'      => PLUGIN_DASHGLPI_VERSION,
        'author'       => 'Diogo Berlanda, João Luis',
        'license'      => 'GPLv3+',
        'homepage'     => 'https://github.com/diberlanda95/dashglpi',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_DASHGLPI_MIN_GLPI_VERSION,
                'max' => PLUGIN_DASHGLPI_MAX_GLPI_VERSION,
            ],
        ],
    ];
}

/**
 * Registra hooks. Globalmente carrega apenas o menu.js (leve);
 * o script do dashboard é carregado só em front/dashboard.php.
 */
function plugin_init_dashglpi()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['dashglpi'] = true;

    // Aba "Dashboard TI" em Administração > Perfis
    Plugin::registerClass(PluginDashglpiProfile::class, ['addtabon' => Profile::class]);

    if (!Session::getLoginUserID()) {
        return;
    }

    $PLUGIN_HOOKS['redefine_menus']['dashglpi'] = 'plugin_dashglpi_redefine_menus';

    // GLPI 11 serve public/ na raiz do plugin: public/js/menu.js -> /plugins/dashglpi/js/menu.js
    $menuJs  = __DIR__ . '/public/js/menu.js';
    $version = file_exists($menuJs) ? filemtime($menuJs) : PLUGIN_DASHGLPI_VERSION;
    $PLUGIN_HOOKS['add_javascript']['dashglpi'] = 'js/menu.js?v=' . $version;
}

function plugin_dashglpi_check_prerequisites()
{
    return true;
}

function plugin_dashglpi_check_config()
{
    return true;
}
