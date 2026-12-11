<?php

/**
 * Plugin DashGLPI - Hook functions
 */

/**
 * Instalação/atualização — cria o direito de perfil "plugin_dashglpi_dashboard"
 */
function plugin_dashglpi_install()
{
    PluginDashglpiProfile::install();
    return true;
}

function plugin_dashglpi_uninstall()
{
    PluginDashglpiProfile::uninstall();
    return true;
}

/**
 * Adiciona o Dashboard em Assistência, apenas para quem tem acesso
 */
function plugin_dashglpi_redefine_menus($menus)
{
    global $CFG_GLPI;

    if (!PluginDashglpiAccess::canView()) {
        return $menus;
    }

    $menus['helpdesk']['content']['dashglpi'] = [
        'title' => __('Dashboard TI', 'dashglpi'),
        'page'  => $CFG_GLPI['root_doc'] . '/plugins/dashglpi/front/dashboard.php',
        'icon'  => 'ti ti-chart-dots',
    ];

    return $menus;
}
