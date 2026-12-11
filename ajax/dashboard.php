<?php

/**
 * Plugin DashGLPI - Endpoint AJAX (somente roteamento)
 *
 * GET ?action=dashboard_data | tickets_list | ranking_list | assets_list
 * A lógica de dados fica em inc/dashboard.class.php.
 */

ob_start();

require_once __DIR__ . '/../../../inc/includes.php';

function dashglpiSendJson($payload, int $statusCode = 200): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=UTF-8');
    Html::header_nocache();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

if (!Session::getLoginUserID()) {
    dashglpiSendJson(['error' => 'Sessão expirada ou utilizador não autenticado.'], 401);
}

if (!PluginDashglpiAccess::canView()) {
    dashglpiSendJson(['error' => 'Acesso negado para o seu grupo.'], 403);
}

// Libera o lock da sessão: permite as requisições paralelas do front
session_write_close();

$routes = [
    'dashboard_data' => [PluginDashglpiDashboard::class, 'getDashboardData'],
    'tickets_list'   => [PluginDashglpiDashboard::class, 'getTicketsRows'],
    'ranking_list'   => [PluginDashglpiDashboard::class, 'getRanking'],
    'assets_list'    => [PluginDashglpiDashboard::class, 'getAssetsList'],
];

$action = (string) ($_GET['action'] ?? 'dashboard_data');

if (!isset($routes[$action])) {
    dashglpiSendJson(['error' => 'Ação inválida.'], 400);
}

try {
    dashglpiSendJson(call_user_func($routes[$action]));
} catch (\Throwable $e) {
    Toolbox::logInFile('dashglpi', sprintf("[%s] %s in %s:%d\n", $action, $e->getMessage(), $e->getFile(), $e->getLine()));
    dashglpiSendJson(['error' => 'Erro interno ao processar a requisição.'], 500);
}
