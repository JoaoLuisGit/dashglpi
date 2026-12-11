<?php

/**
 * Plugin DashGLPI - Página principal do Dashboard
 *
 * Página standalone autenticada (view). Regra de acesso: PluginDashglpiAccess.
 * Dados carregados via AJAX por public/js/script.js.
 */

require_once __DIR__ . '/../../../inc/includes.php';

// Exige usuário logado
Session::checkLoginUser();

global $CFG_GLPI;

if (!PluginDashglpiAccess::canView()) {
    Html::displayRightError();
    exit;
}

// Caminho base do plugin para o JS
$pluginRoot = htmlspecialchars((string)$CFG_GLPI['root_doc'] . '/plugins/dashglpi', ENT_QUOTES, 'UTF-8');
$centralUrl = htmlspecialchars((string)$CFG_GLPI['root_doc'] . '/front/central.php', ENT_QUOTES, 'UTF-8');
$assetVer   = PLUGIN_DASHGLPI_VERSION;

// Dados do usuário logado (para o sidebar)
$currentUser = (int)Session::getLoginUserID();
$userName    = (string)getUserName($currentUser);
$userInitials = '';

$cleanParts = preg_split('/\s+/u', trim($userName)) ?: [];
if (!empty($cleanParts)) {
    $firstInitial = mb_substr($cleanParts[0], 0, 1, 'UTF-8');
    $secondInitial = isset($cleanParts[1]) ? mb_substr($cleanParts[1], 0, 1, 'UTF-8') : '';
    $userInitials = mb_strtoupper($firstInitial . $secondInitial, 'UTF-8');
}
if ($userInitials === '') {
    $userInitials = 'U';
}

$groupBadge = 'GRUPO TI';

?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard TI</title>
    <link href="<?php echo $pluginRoot; ?>/vendor/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?php echo $pluginRoot; ?>/vendor/css/fontawesome.min.css" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link href="https://fonts.googleapis.com/css2?family=Orbitron:wght@400;700;900&family=Share+Tech+Mono&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo $pluginRoot; ?>/css/style.css?v=<?php echo $assetVer; ?>">
    <script>
        // Passa o root do plugin para o JS
        const DASHGLPI_ROOT = <?php echo json_encode((string)$CFG_GLPI['root_doc'] . '/plugins/dashglpi', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>;
    </script>
</head>
<body>
    <div class="tv-indicator">
        <i class="fas fa-tv"></i> MODO TV ATIVO
    </div>

    <button class="floating-menu-btn" onclick="toggleMenu()">
        <i class="fas fa-bars"></i>
    </button>

    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <div class="sidebar-logo">
                <i class="fas fa-terminal"></i>
            </div>
            <div class="sidebar-title">Dashboard TI</div>
            <button class="sidebar-close" onclick="toggleMenu()">
                <i class="fas fa-chevron-left"></i>
            </button>
        </div>

        <nav class="menu-nav">
            <a href="#" class="menu-link active" data-page="dashboard">
                <i class="fas fa-th-large"></i>
                <span>Visão Geral</span>
            </a>
            <a href="#" class="menu-link" data-page="sla">
                <i class="fas fa-clock"></i>
                <span>Monitor SLA</span>
            </a>
            <a href="#" class="menu-link" data-page="ranking">
                <i class="fas fa-trophy"></i>
                <span>Ranking Técnicos</span>
            </a>
            <a href="#" class="menu-link" data-page="tickets">
                <i class="fas fa-ticket-alt"></i>
                <span>Chamados</span>
            </a>
            <a href="#" class="menu-link" data-page="assets">
                <i class="fas fa-microchip"></i>
                <span>Ativos (Grid)</span>
            </a>
            <div style="flex: 1;"></div>
            <a href="<?php echo $centralUrl; ?>" class="menu-link" title="Voltar ao GLPI">
                <i class="fas fa-arrow-left"></i>
                <span>Voltar ao GLPI</span>
            </a>
        </nav>

        <div class="sidebar-footer">
            <div class="user-profile">
                <div class="user-avatar"><?php echo htmlspecialchars($userInitials, ENT_QUOTES, 'UTF-8'); ?></div>
                <div class="user-info">
                    <div class="user-name"><?php echo htmlspecialchars($userName, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="user-role"><?php echo htmlspecialchars($groupBadge, ENT_QUOTES, 'UTF-8'); ?></div>
                </div>
                <button class="theme-toggle" onclick="toggleTheme()">
                    <i class="fas fa-moon"></i>
                </button>
            </div>
        </div>
    </aside>

    <div class="notification-panel" id="notificationPanel">
        <div class="notification-header">
            <h3 class="notification-title">Notificações</h3>
            <button class="notification-clear" onclick="clearNotifications()">Limpar Tudo</button>
        </div>
        <div class="notification-list" id="notificationList">
        </div>
    </div>

    <main class="main-content" id="mainContent">
        <div class="page-section active" id="dashboardSection">
            <header class="page-header">
                <div class="page-title-wrapper">
                    <h1>Visão Geral do Serviço</h1>
                    <div class="page-subtitle">
                        <i class="fas fa-clock"></i>
                        <span>Última atualização: <span id="clock">Carregando...</span></span>
                    </div>
                </div>
                <div class="header-actions">
                    <div class="search-box">
                        <input type="text" placeholder="Busca rápida...">
                        <i class="fas fa-search"></i>
                    </div>
                    <button class="icon-btn" onclick="toggleTVMode()" title="Modo TV">
                        <i class="fas fa-tv"></i>
                    </button>
                    <button class="icon-btn" onclick="toggleNotifications()" title="Notificações">
                        <i class="fas fa-bell"></i>
                        <span class="badge-notification" id="notificationBadge" style="display:none">0</span>
                    </button>
                    <button class="icon-btn" onclick="requestNotificationPermission()" title="Ativar Notificações Desktop">
                        <i class="fas fa-desktop"></i>
                    </button>
                </div>
            </header>

            <!-- Parte Superior (6 cards) -->
            <div class="grid-kpi">
                <div class="glass-card kpi-card glow-success">
                    <div>
                        <span class="kpi-icon success"><i class="fas fa-inbox"></i></span>
                        <div class="kpi-value" id="top-total"><span class="skeleton">00</span></div>
                    </div>
                    <div class="kpi-label">Total de Chamados</div>
                </div>
                <div class="glass-card kpi-card glow-success">
                    <div>
                        <span class="kpi-icon success"><i class="fas fa-plus-circle"></i></span>
                        <div class="kpi-value" id="top-novos"><span class="skeleton">00</span></div>
                    </div>
                    <div class="kpi-label">Novos / No Prazo</div>
                </div>
                <div class="glass-card kpi-card glow-warning">
                    <div>
                        <span class="kpi-icon warning"><i class="fas fa-clock"></i></span>
                        <div class="kpi-value" id="top-sla-warning"><span class="skeleton">00</span></div>
                    </div>
                    <div class="kpi-label">Atenção</div>
                </div>
                <div class="glass-card kpi-card glow-danger">
                    <div>
                        <span class="kpi-icon danger"><i class="fas fa-exclamation-triangle"></i></span>
                        <div class="kpi-value" id="top-sla"><span class="skeleton">0</span></div>
                    </div>
                    <div class="kpi-label">SLA Vencido</div>
                </div>
                <div class="glass-card kpi-card glow-warning">
                    <div>
                        <span class="kpi-icon warning"><i class="fas fa-pause-circle"></i></span>
                        <div class="kpi-value" id="top-pendentes"><span class="skeleton">00</span></div>
                    </div>
                    <div class="kpi-label">Aguardando</div>
                </div>
                <div class="glass-card kpi-card glow-warning">
                    <div>
                        <span class="kpi-icon warning"><i class="fas fa-redo"></i></span>
                        <div class="kpi-value" id="top-reabertos"><span class="skeleton">0</span></div>
                    </div>
                    <div class="kpi-label">Reabertos</div>
                </div>
            </div>

            <!-- Parte Inferior (5 cards) -->
            <div class="grid-detail" style="grid-template-columns: repeat(5, 1fr);">
                <div class="glass-card detail-card glow-primary">
                    <div class="detail-card-header">
                        <span class="kpi-icon primary"><i class="fas fa-tasks"></i></span>
                    </div>
                    <div class="detail-value" id="bot-andamento">0</div>
                    <div class="detail-label">Em Andamento</div>
                </div>
                <div class="glass-card detail-card glow-primary">
                    <div class="detail-card-header">
                        <span class="kpi-icon primary"><i class="fas fa-user-check"></i></span>
                    </div>
                    <div class="detail-value" id="bot-com-tecnico">0</div>
                    <div class="detail-label">Com Técnico</div>
                </div>
                <div class="glass-card detail-card glow-primary">
                    <div class="detail-card-header">
                        <span class="kpi-icon primary"><i class="fas fa-hourglass-half"></i></span>
                    </div>
                    <div class="detail-value" id="top-tempo">0h</div>
                    <div class="detail-label">Tempo Médio</div>
                </div>
                <div class="glass-card detail-card glow-success">
                    <div class="detail-card-header">
                        <span class="kpi-icon success"><i class="fas fa-check-circle"></i></span>
                    </div>
                    <div class="detail-value" id="top-taxa">00%</div>
                    <div class="detail-label">Taxa de Conclusão</div>
                </div>
                <div class="glass-card detail-card glow-success">
                    <div class="detail-card-header">
                        <span class="kpi-icon success"><i class="fas fa-check-double"></i></span>
                    </div>
                    <div class="detail-value" id="bot-finalizados">0</div>
                    <div class="detail-label">Resolvidos</div>
                </div>
            </div>

            <div class="grid-charts">
                <div class="glass-card chart-card">
                    <div class="chart-header">
                        <h3 class="chart-title">Fluxo de Criação</h3>
                        <span style="font-size: 0.8rem; color: var(--text-muted);">Últimos 30 dias</span>
                    </div>
                    <div class="chart-container"><canvas id="lineChart"></canvas></div>
                </div>
                <div class="glass-card chart-card">
                    <div class="chart-header">
                        <h3 class="chart-title">Top Categorias</h3>
                    </div>
                    <div class="chart-container"><canvas id="barChart"></canvas></div>
                </div>
                <div class="glass-card chart-card" style="grid-column: span 2;">
                    <div class="chart-header">
                        <h3 class="chart-title">Abertos vs Solucionados (Últimos 6 Meses)</h3>
                    </div>
                    <div class="chart-container"><canvas id="monthlyChart"></canvas></div>
                </div>
            </div>

            <div class="glass-card table-card">
                <div class="table-header">
                    <h3 class="table-title">Atividade Recente</h3>
                    <a href="#" class="table-link" data-page="tickets">
                        Ver Todos os Chamados
                    </a>
                </div>
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Status</th>
                                <th>ID & Título</th>
                                <th>Categoria</th>
                                <th>Criado</th>
                                <th style="text-align: right;">Ação</th>
                            </tr>
                        </thead>
                        <tbody id="recent-tickets-body">
                            <tr>
                                <td colspan="5" style="text-align: center; padding: 40px;">
                                    <i class="fas fa-spinner fa-spin" style="font-size: 2rem; color: var(--text-muted);"></i>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- SLA Section (4 Colunas Independentes) -->
        <div class="page-section" id="slaSection">
            <header class="page-header">
                <div class="page-title-wrapper">
                    <h1>Monitor de SLA</h1>
                    <div class="page-subtitle">
                        <i class="fas fa-stopwatch"></i>
                        <span>Acompanhamento em tempo real</span>
                    </div>
                </div>
            </header>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 20px; align-items: start;" id="slaColumnsGrid">

                <!-- Coluna 1: Crítico -->
                <div class="glass-card" id="col-critical" style="padding: 20px; display: flex; flex-direction: column; height: 100%;">
                    <div style="text-align: center; margin-bottom: 20px;">
                        <div style="font-size: 2.2rem; margin-bottom: 10px;">
                            <i class="fas fa-exclamation-triangle" style="color: var(--danger);"></i>
                        </div>
                        <div style="font-size: 2rem; font-weight: 800; color: var(--danger); margin-bottom: 4px;" id="slaCritical">0</div>
                        <div style="font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Crítico</div>
                    </div>
                    <div class="sla-widget" id="slaListCritical" style="flex: 1;"></div>
                </div>

                <!-- Coluna 2: Atenção -->
                <div class="glass-card" id="col-warning" style="padding: 20px; display: flex; flex-direction: column; height: 100%;">
                    <div style="text-align: center; margin-bottom: 20px;">
                        <div style="font-size: 2.2rem; margin-bottom: 10px;">
                            <i class="fas fa-clock" style="color: var(--warning);"></i>
                        </div>
                        <div style="font-size: 2rem; font-weight: 800; color: var(--warning); margin-bottom: 4px;" id="slaWarning">0</div>
                        <div style="font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Atenção</div>
                    </div>
                    <div class="sla-widget" id="slaListWarning" style="flex: 1;"></div>
                </div>

                <!-- Coluna 3: No Prazo -->
                <div class="glass-card" id="col-ok" style="padding: 20px; display: flex; flex-direction: column; height: 100%;">
                    <div style="text-align: center; margin-bottom: 20px;">
                        <div style="font-size: 2.2rem; margin-bottom: 10px;">
                            <i class="fas fa-check-circle" style="color: var(--success);"></i>
                        </div>
                        <div style="font-size: 2rem; font-weight: 800; color: var(--success); margin-bottom: 4px;" id="slaOk">0</div>
                        <div style="font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">No Prazo</div>
                    </div>
                    <div class="sla-widget" id="slaListOk" style="flex: 1;"></div>
                </div>

                <!-- Coluna 4: Aguardando / Pendente -->
                <div class="glass-card" id="col-pending" style="padding: 20px; display: flex; flex-direction: column; height: 100%;">
                    <div style="text-align: center; margin-bottom: 20px;">
                        <div style="font-size: 2.2rem; margin-bottom: 10px;">
                            <i class="fas fa-pause-circle" style="color: var(--warning);"></i>
                        </div>
                        <div style="font-size: 2rem; font-weight: 800; color: var(--warning); margin-bottom: 4px;" id="slaPending">0</div>
                        <div style="font-size: 0.75rem; color: var(--text-muted); text-transform: uppercase; letter-spacing: 1px;">Aguardando</div>
                    </div>
                    <div class="sla-widget" id="slaListPending" style="flex: 1;"></div>
                </div>

            </div>
        </div>

        <!-- Ranking Section -->
        <div class="page-section" id="rankingSection">
            <header class="page-header">
                <div class="page-title-wrapper">
                    <h1>Ranking de Técnicos</h1>
                    <div class="page-subtitle">
                        <i class="fas fa-trophy"></i>
                        <span>Performance e Gamificação</span>
                    </div>
                </div>
            </header>
            <div class="row g-4">
                <div class="col-lg-8">
                    <div class="glass-card h-100">
                        <div class="chart-header">
                            <h3 class="chart-title">Líderes de Atendimento</h3>
                        </div>
                        <div id="leaderboard-container" class="leaderboard-container mt-3">
                            <div class="text-center p-5">
                                <i class="fas fa-spinner fa-spin fa-2x"></i>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-4">
                    <div class="glass-card text-center mb-4" style="border-color: var(--gold) !important;">
                        <i class="fas fa-crown fa-3x mb-3" style="color: var(--warning);"></i>
                        <h5 style="color: var(--text-main);">Técnico do Mês</h5>
                        <h2 id="top-tech-name" class="fw-bold mt-2" style="color: var(--text-main);">--</h2>
                        <p style="color: var(--text-sec); font-size: 0.85rem;">Maior pontuação acumulada</p>
                    </div>
                </div>
            </div>
        </div>

        <!-- Tickets Section -->
        <div class="page-section" id="ticketsSection">
            <header class="page-header">
                <h1>Todos os Chamados</h1>
            </header>
            <div class="glass-card table-card">
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Título</th>
                                <th>Status</th>
                                <th>Técnico</th>
                                <th>Data</th>
                            </tr>
                        </thead>
                        <tbody id="tickets-full-body"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Assets Section -->
        <div class="page-section" id="assetsSection">
            <header class="page-header">
                <div class="page-title-wrapper">
                    <h1>Inventário de Ativos</h1>
                    <div class="page-subtitle">
                        <i class="fas fa-network-wired"></i>
                        <span>Monitoramento de Hardware & Grid</span>
                    </div>
                </div>
            </header>
            <div id="assets-grid" class="assets-grid-container">
                <div class="text-center p-5">
                    <i class="fas fa-circle-notch fa-spin fa-2x"></i> Carregando grid...
                </div>
            </div>
        </div>
    </main>

    <!-- Cyberpunk Asset Modal -->
    <div id="cyber-modal" class="cyber-overlay">
        <div class="cyber-hud">
            <button class="cyber-close" onclick="closeCyberModal()">
                <i class="fas fa-times"></i>
            </button>
            <div class="cyber-header">
                <div class="cyber-id-badge">ID: <span id="modal-id">000</span></div>
                <h2 id="modal-name" class="cyber-glitch-text">ASSET_NAME</h2>
                <div class="cyber-sub" id="modal-sub">MODELO / TIPO</div>
            </div>
            <div class="cyber-grid-layout">
                <div class="cyber-col-left">
                    <div class="cyber-box">
                        <div class="cyber-label">SYSTEM STATUS</div>
                        <div class="cyber-status-text" id="modal-status">ONLINE</div>
                    </div>
                    <div class="cyber-box">
                        <div class="cyber-label">OPERATING SYSTEM</div>
                        <div class="cyber-os-display" id="modal-os">
                            <i class="fab fa-windows"></i> Windows 11
                        </div>
                    </div>
                    <div class="cyber-box">
                        <div class="cyber-label">LOCATION DATA</div>
                        <div class="cyber-loc-text" id="modal-loc">TI &gt; SERVIDOR</div>
                    </div>
                </div>
                <div class="cyber-col-right">
                    <div class="cyber-stat-row">
                        <div class="stat-label"><i class="fas fa-microchip"></i> CPU CORE</div>
                        <div class="stat-value-text" id="modal-cpu">Intel Core i7</div>
                        <div class="cyber-progress-bg">
                            <div class="cyber-progress-fill" style="width: 80%"></div>
                        </div>
                    </div>
                    <div class="cyber-stat-row">
                        <div class="stat-label"><i class="fas fa-memory"></i> MEMORY MODULE</div>
                        <div class="stat-value-text" id="modal-ram">16 GB</div>
                        <div class="cyber-progress-bg">
                            <div class="cyber-progress-fill" id="bar-ram" style="width: 40%"></div>
                        </div>
                    </div>
                    <div class="cyber-stat-row">
                        <div class="stat-label"><i class="fas fa-hdd"></i> STORAGE UNIT</div>
                        <div class="stat-value-text" id="modal-hdd">512 GB SSD</div>
                        <div class="cyber-progress-bg">
                            <div class="cyber-progress-fill" id="bar-hdd" style="width: 60%"></div>
                        </div>
                    </div>
                    <div class="cyber-stat-row">
                        <div class="stat-label"><i class="fas fa-barcode"></i> SERIAL KEY</div>
                        <div class="stat-value-text mono" id="modal-serial">CN-0X554-...</div>
                    </div>
                </div>
            </div>
            <div class="cyber-footer">
                <div class="cyber-scanline"></div>
                <span>SECURE CONNECTION ESTABLISHED // ACCESS GRANTED</span>
            </div>
        </div>
    </div>

    <script src="<?php echo $pluginRoot; ?>/vendor/js/chart.umd.min.js"></script>
    <script src="<?php echo $pluginRoot; ?>/js/script.js?v=<?php echo $assetVer; ?>"></script>
</body>
</html>