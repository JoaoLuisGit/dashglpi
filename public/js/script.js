/**
 * DashGLPI - Frontend do dashboard (carregado só em front/dashboard.php)
 *
 * Fluxo: refreshAll() a cada 10s
 *   ├─ dashboard_data → KPIs + gráficos
 *   ├─ tickets_list   → tabelas, Monitor SLA, notificações (1 request para os 3)
 *   └─ ranking_list   → só quando a seção Ranking está visível
 * assets_list → ao abrir a seção Ativos.
 */

// ==================== CONFIG / STATE ====================
const PLUGIN_ROOT = (typeof DASHGLPI_ROOT !== 'undefined') ? DASHGLPI_ROOT : '';
const API_URL = PLUGIN_ROOT + '/ajax/dashboard.php';
const REFRESH_MS = 10000;
const TV_ROTATE_MS = 15000;
const TV_PAGES = ['dashboard', 'sla', 'ranking', 'assets'];

let lineChart, barChart, monthlyChart;
let tvMode = false;
let tvRotationInterval = null;
let knownTicketIds = null;
let dynamicNotifications = [];
let assetsDataGlobal = [];
let lastDashboardData = null;
let refreshing = false;

// ==================== INIT ====================
document.addEventListener('DOMContentLoaded', () => {
    initTheme();
    initCharts();
    bindNavigation();
    renderNotifications(dynamicNotifications);

    refreshAll();
    updateClock();

    setInterval(refreshAll, REFRESH_MS);
    setInterval(updateClock, 1000);
    setInterval(updateSLACountdowns, 1000);
});

// ==================== API ====================
async function apiGet(action) {
    const response = await fetch(API_URL + '?action=' + encodeURIComponent(action), {
        credentials: 'same-origin',
        cache: 'no-store',
    });
    if (!response.ok) {
        throw new Error(action + ': HTTP ' + response.status);
    }
    return response.json();
}

async function refreshAll() {
    if (refreshing || document.hidden) return;
    refreshing = true;
    try {
        const [dashboard, tickets] = await Promise.all([
            apiGet('dashboard_data'),
            apiGet('tickets_list'),
        ]);

        if (dashboard && dashboard.cards_top) {
            lastDashboardData = dashboard;
            renderDashboard(dashboard);
        }
        if (Array.isArray(tickets)) {
            checkNewTicketsForNotification(tickets);
            renderTicketTables(tickets);
            renderSLAList(tickets);
            updateSLASummary(tickets);
        }
        if (isSectionActive('ranking')) {
            renderLeaderboard();
        }
    } catch (error) {
        console.error('DashGLPI refresh:', error);
    } finally {
        refreshing = false;
    }
}

// ==================== THEME ====================
function initTheme() {
    document.body.classList.toggle('light-mode', localStorage.getItem('glpi-theme') === 'light');
    updateThemeIcon();
}

function toggleTheme() {
    document.body.classList.toggle('light-mode');
    localStorage.setItem('glpi-theme', document.body.classList.contains('light-mode') ? 'light' : 'dark');
    updateThemeIcon();

    destroyCharts();
    initCharts();
    if (lastDashboardData) renderDashboard(lastDashboardData);
}

function updateThemeIcon() {
    const icon = document.querySelector('.theme-toggle i');
    if (icon) {
        icon.className = document.body.classList.contains('light-mode') ? 'fas fa-sun' : 'fas fa-moon';
    }
}

// ==================== NAVIGATION ====================
function bindNavigation() {
    document.querySelectorAll('[data-page]').forEach(el => {
        el.addEventListener('click', e => {
            e.preventDefault();
            showPage(el.dataset.page);
        });
    });
}

function isSectionActive(pageId) {
    const section = document.getElementById(pageId + 'Section');
    return !!section && section.classList.contains('active');
}

function showPage(pageId) {
    document.querySelectorAll('.page-section').forEach(s => s.classList.remove('active'));
    document.getElementById(pageId + 'Section')?.classList.add('active');

    document.querySelectorAll('.menu-link').forEach(link => {
        link.classList.toggle('active', link.dataset.page === pageId);
    });

    if (pageId === 'ranking') renderLeaderboard();
    if (pageId === 'assets') loadFullAssets();

    setTimeout(resizeCharts, 150);
}

function toggleMenu() {
    const sidebar = document.getElementById('sidebar');
    const mainContent = document.getElementById('mainContent');
    if (!sidebar || !mainContent) return;

    sidebar.classList.toggle('collapsed');
    mainContent.classList.toggle('expanded');
    document.body.classList.toggle('menu-closed', sidebar.classList.contains('collapsed'));

    setTimeout(resizeCharts, 350);
}

// ==================== CLOCK ====================
function updateClock() {
    const clockEl = document.getElementById('clock');
    if (!clockEl) return;
    const now = new Date();
    clockEl.textContent = now.toLocaleDateString('pt-BR') + ' ' + now.toLocaleTimeString('pt-BR');
}

// ==================== TV MODE ====================
function toggleTVMode() {
    tvMode = !tvMode;
    document.body.classList.toggle('tv-mode', tvMode);

    if (tvMode) {
        document.documentElement.requestFullscreen?.().catch(() => {});
        startTVRotation();
    } else {
        if (document.fullscreenElement) document.exitFullscreen?.().catch(() => {});
        clearInterval(tvRotationInterval);
    }
}

function startTVRotation() {
    clearInterval(tvRotationInterval);
    let index = 0;
    tvRotationInterval = setInterval(() => {
        index = (index + 1) % TV_PAGES.length;
        showPage(TV_PAGES[index]);
    }, TV_ROTATE_MS);
}

// ==================== DASHBOARD (KPIs + CHARTS) ====================
function renderDashboard(data) {
    const top = data.cards_top || {};
    const bot = data.cards_bottom || {};

    setVal('top-total', top.total ?? 0);
    setVal('top-novos', top.novos_no_prazo ?? 0);
    setVal('top-sla-warning', top.sla_warning ?? 0);
    setVal('top-sla', top.sla ?? 0);
    setVal('top-pendentes', top.pendentes ?? 0);
    setVal('top-reabertos', top.reabertos ?? 0);

    setVal('bot-andamento', bot.andamento ?? 0);
    setVal('bot-com-tecnico', bot.com_tecnico ?? 0);
    setVal('top-tempo', (bot.tempo_medio ?? 0) + 'h');
    setVal('top-taxa', (bot.taxa ?? 0) + '%');
    setVal('bot-finalizados', bot.finalizados ?? 0);

    const charts = data.charts || {};

    if (lineChart && Array.isArray(charts.trend_line)) {
        lineChart.data.labels = charts.trend_line.map(x => x.dia);
        lineChart.data.datasets[0].data = charts.trend_line.map(x => x.total);
        lineChart.update('none');
    }

    if (barChart && Array.isArray(charts.cat_bar)) {
        barChart.data.labels = charts.cat_bar.map(x => x.nome);
        barChart.data.datasets[0].data = charts.cat_bar.map(x => x.total);
        barChart.update('none');
    }

    if (monthlyChart && charts.monthly_opened && charts.monthly_solved) {
        const m = processMonthlyData(charts.monthly_opened, charts.monthly_solved);
        monthlyChart.data.labels = m.labels;
        monthlyChart.data.datasets[0].data = m.opened;
        monthlyChart.data.datasets[1].data = m.solved;
        monthlyChart.update('none');
    }
}

function processMonthlyData(openedData, solvedData) {
    const labels = [], opened = [], solved = [];
    const today = new Date();

    for (let i = 5; i >= 0; i--) {
        const d = new Date(today.getFullYear(), today.getMonth() - i, 1);
        const month = String(d.getMonth() + 1).padStart(2, '0');
        const key = `${d.getFullYear()}-${month}`;

        labels.push(`${month}/${String(d.getFullYear()).substring(2)}`);
        opened.push(parseInt(openedData.find(x => x.mes_ano === key)?.total, 10) || 0);
        solved.push(parseInt(solvedData.find(x => x.mes_ano === key)?.total, 10) || 0);
    }
    return { labels, opened, solved };
}

function setVal(id, value) {
    const el = document.getElementById(id);
    if (el) {
        el.textContent = value;
        el.classList.remove('skeleton');
    }
}

function resizeCharts() {
    [lineChart, barChart, monthlyChart].forEach(c => c && c.resize());
}

function destroyCharts() {
    [lineChart, barChart, monthlyChart].forEach(c => c && c.destroy());
    lineChart = barChart = monthlyChart = null;
}

// ==================== CHARTS ====================
function initCharts() {
    const isLight = document.body.classList.contains('light-mode');
    Chart.defaults.font.family = "'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif";
    Chart.defaults.color = isLight ? '#94a3b8' : 'rgba(255, 255, 255, 0.3)';

    const gridColor = isLight ? 'rgba(0, 0, 0, 0.05)' : 'rgba(255, 255, 255, 0.05)';
    const primaryColor = '#3b82f6';

    // 1. Line Chart (Fluxo)
    const lineCtx = document.getElementById('lineChart');
    if (lineCtx) {
        const lineCtx2d = lineCtx.getContext('2d');
        const lineGradient = lineCtx2d.createLinearGradient(0, 0, 0, 300);
        lineGradient.addColorStop(0, 'rgba(59, 130, 246, 0.3)');
        lineGradient.addColorStop(1, 'rgba(59, 130, 246, 0)');

        lineChart = new Chart(lineCtx2d, {
            type: 'line',
            data: {
                labels: [],
                datasets: [{
                    label: 'Chamados',
                    data: [],
                    borderColor: primaryColor,
                    backgroundColor: lineGradient,
                    fill: true,
                    tension: 0.4,
                    borderWidth: 3,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    pointBackgroundColor: primaryColor,
                    pointBorderColor: '#fff',
                    pointBorderWidth: 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { grid: { display: false }, ticks: { color: Chart.defaults.color } },
                    y: { beginAtZero: true, border: { display: false }, grid: { color: gridColor }, ticks: { color: Chart.defaults.color } }
                }
            }
        });
    }

    // 2. Bar Chart (Categorias)
    const barCtx = document.getElementById('barChart');
    if (barCtx) {
        barChart = new Chart(barCtx.getContext('2d'), {
            type: 'bar',
            data: {
                labels: [],
                datasets: [{
                    label: 'Quantidade',
                    data: [],
                    backgroundColor: primaryColor,
                    borderRadius: 8,
                    barThickness: 24
                }]
            },
            options: {
                indexAxis: 'y',
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: {
                    x: { beginAtZero: true, grid: { display: false }, ticks: { color: Chart.defaults.color } },
                    y: { grid: { display: false }, ticks: { color: Chart.defaults.color, autoSkip: false } }
                }
            }
        });
    }

    // 3. Monthly Chart (Comparativo)
    const monthlyCtx = document.getElementById('monthlyChart');
    if (monthlyCtx) {
        monthlyChart = new Chart(monthlyCtx.getContext('2d'), {
            type: 'bar',
            data: {
                labels: [],
                datasets: [
                    {
                        label: 'Abertos',
                        data: [],
                        backgroundColor: 'rgba(59, 130, 246, 0.8)',
                        borderRadius: 4,
                        barPercentage: 0.6,
                        categoryPercentage: 0.8
                    },
                    {
                        label: 'Solucionados',
                        data: [],
                        backgroundColor: 'rgba(34, 197, 94, 0.8)',
                        borderRadius: 4,
                        barPercentage: 0.6,
                        categoryPercentage: 0.8
                    }
                ]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: {
                    mode: 'index',
                    intersect: false,
                },
                plugins: {
                    legend: {
                        display: true,
                        labels: { color: Chart.defaults.color }
                    },
                    tooltip: {
                        backgroundColor: isLight ? 'rgba(255, 255, 255, 0.95)' : 'rgba(0, 0, 0, 0.8)',
                        titleColor: isLight ? '#0f172a' : '#ffffff',
                        bodyColor: isLight ? '#64748b' : 'rgba(255, 255, 255, 0.7)',
                        borderColor: isLight ? 'rgba(0, 0, 0, 0.1)' : 'rgba(255, 255, 255, 0.1)',
                        borderWidth: 1
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: Chart.defaults.color }
                    },
                    y: {
                        beginAtZero: true,
                        grid: { color: gridColor },
                        ticks: { color: Chart.defaults.color }
                    }
                }
            }
        });
    }
}

// ==================== TICKET TABLES ====================
function renderTicketTables(tickets) {
    const empty = '<tr><td colspan="5" style="text-align: center; padding: 40px; color: var(--text-muted);">Nenhum chamado encontrado</td></tr>';

    const recentBody = document.getElementById('recent-tickets-body');
    if (recentBody) {
        recentBody.innerHTML = tickets.length === 0 ? empty : tickets.slice(0, 5).map(ticket => `
            <tr>
                <td>
                    <div class="table-status-icon ${getStatusClass(ticket.status)}">
                        <i class="fas ${getStatusIcon(ticket.status)}"></i>
                    </div>
                </td>
                <td>
                    <div class="table-ticket-info">
                        <div class="table-ticket-title">${escHtml(ticket.name)}</div>
                        <div class="table-ticket-id">#${parseInt(ticket.id, 10) || 0}</div>
                    </div>
                </td>
                <td><span class="table-badge">${escHtml(ticket.category || 'Sem categoria')}</span></td>
                <td><span class="table-date">${escHtml(ticket.date)}</span></td>
                <td style="text-align: right;">
                    <button class="table-action"><i class="fas fa-chevron-right"></i></button>
                </td>
            </tr>
        `).join('');
    }

    const fullBody = document.getElementById('tickets-full-body');
    if (fullBody) {
        fullBody.innerHTML = tickets.length === 0 ? empty : tickets.map(ticket => `
            <tr>
                <td><strong>#${parseInt(ticket.id, 10) || 0}</strong></td>
                <td>${escHtml(ticket.name)}</td>
                <td>
                    <span class="table-badge" style="background: ${getStatusBg(ticket.status)}; color: ${getStatusColor(ticket.status)}; border: none;">
                        ${escHtml(ticket.table_status_text || 'Outro')}
                    </span>
                </td>
                <td>${escHtml(ticket.user_name || '-')}</td>
                <td>${escHtml(ticket.date)}</td>
            </tr>
        `).join('');
    }
}

// ==================== CYBERPUNK ASSETS & MODAL ====================
async function loadFullAssets() {
    const gridContainer = document.getElementById('assets-grid');
    if (!gridContainer) return;

    try {
        const data = await apiGet('assets_list');
        assetsDataGlobal = Array.isArray(data) ? data : [];

        if (assetsDataGlobal.length === 0) {
            gridContainer.innerHTML = '<div class="text-center p-5 text-muted">Nenhum ativo encontrado no sistema.</div>';
            return;
        }

        gridContainer.innerHTML = assetsDataGlobal.map((asset, index) => {
            const name = (asset.name || '').toLowerCase();
            const model = (asset.model || '').toLowerCase();

            let typeIcon = 'fa-desktop';
            if (name.includes('srv') || name.includes('server')) typeIcon = 'fa-server';
            if (name.includes('nb') || name.includes('laptop') || model.includes('latitude')) typeIcon = 'fa-laptop';

            const statusColor = (asset.status === 'Em manutenção') ? '#ffee00' : '#00f3ff';

            let diskHtml = '';
            const diskTotal = parseFloat(asset.disk_total) || 0;
            const diskFree = parseFloat(asset.disk_free) || 0;

            if (diskTotal > 0) {
                const used = Math.max(0, diskTotal - diskFree);
                const percent = Math.min((used / diskTotal) * 100, 100).toFixed(0);
                const freeGB = (diskFree / 1024).toFixed(0);
                const totalGB = (diskTotal / 1024).toFixed(0);

                let barColor = 'var(--neon-blue)';
                if (percent > 80) barColor = 'var(--warning)';
                if (percent > 90) barColor = 'var(--danger)';

                diskHtml = `
                    <div style="margin-top: 10px;">
                        <div style="display: flex; justify-content: space-between; font-size: 0.7rem; color: rgba(255,255,255,0.7); font-family: 'Share Tech Mono';">
                            <span>STORAGE (${freeGB}G / ${totalGB}G)</span>
                            <span>${percent}%</span>
                        </div>
                        <div style="width: 100%; height: 4px; background: rgba(255,255,255,0.1); margin-top: 2px;">
                            <div style="width: ${percent}%; height: 100%; background: ${barColor}; box-shadow: 0 0 5px ${barColor};"></div>
                        </div>
                    </div>
                `;
            } else {
                diskHtml = `<div style="margin-top: 10px; font-size: 0.7rem; color: rgba(255,255,255,0.3); font-family: 'Share Tech Mono';">NO DISK DATA</div>`;
            }

            return `
                <div class="asset-card-cyber" onclick="openCyberModal(${index})">
                    <div style="display: flex; justify-content: space-between; align-items: flex-start;">
                        <div>
                            <div class="cyber-card-title">${escHtml(asset.name)}</div>
                            <div class="cyber-card-meta">
                                <i class="fas ${typeIcon}"></i> ${escHtml(asset.model || 'Unknown Unit')}
                            </div>
                        </div>
                        <div style="width: 10px; height: 10px; background: ${statusColor}; border-radius: 50%; box-shadow: 0 0 8px ${statusColor};"></div>
                    </div>

                    ${diskHtml}

                    <div style="margin-top: 10px; font-family: 'Share Tech Mono'; font-size: 0.7rem; color: rgba(255,255,255,0.5); text-align: right;">
                        :: CLICK DETALHES ::
                    </div>
                </div>
            `;
        }).join('');

    } catch (error) {
        console.error('Error loading assets:', error);
        gridContainer.innerHTML = '<div class="text-center p-5 text-danger">Erro ao carregar lista de ativos.</div>';
    }
}

function openCyberModal(index) {
    const asset = assetsDataGlobal[index];
    if (!asset) return;

    document.getElementById('modal-id').innerText = (asset.id || '0').toString().padStart(3, '0');
    document.getElementById('modal-name').innerText = asset.name || 'UNKNOWN';
    document.getElementById('modal-sub').innerText = (asset.model || 'GENERIC HARDWARE').toUpperCase();
    document.getElementById('modal-status').innerText = (asset.status || 'ONLINE').toUpperCase();
    document.getElementById('modal-loc').innerText = (asset.location || 'UNKNOWN SECTOR').toUpperCase();

    const osName = (asset.os_name || 'NO OS DETECTED');
    let osIcon = 'fa-microchip';
    if (osName.toLowerCase().includes('windows')) osIcon = 'fa-windows';
    if (osName.toLowerCase().includes('linux')) osIcon = 'fa-linux';
    if (osName.toLowerCase().includes('apple') || osName.toLowerCase().includes('mac')) osIcon = 'fa-apple';
    document.getElementById('modal-os').innerHTML = `<i class="fab ${osIcon}"></i> ${escHtml(osName)}`;

    const cpuName = (asset.cpu || 'Generic Processor').replace(/Intel|AMD|Core|Ryzen/gi, '').trim();
    document.getElementById('modal-cpu').innerText = cpuName.substring(0, 20);
    document.getElementById('modal-serial').innerText = asset.serial || 'NO-SERIAL-KEY';

    const diskTotalMB = parseFloat(asset.disk_total) || 0;
    const diskFreeMB = parseFloat(asset.disk_free) || 0;
    const diskUsedMB = Math.max(0, diskTotalMB - diskFreeMB);

    let hddLabel = 'SEM DADOS DE DISCO';
    let hddPercent = 0;

    if (diskTotalMB > 0) {
        const totalGB = (diskTotalMB / 1024).toFixed(0);
        const freeGB = (diskFreeMB / 1024).toFixed(0);

        hddLabel = `${freeGB} GB LIVRES / ${totalGB} GB TOTAL`;
        hddPercent = Math.min(100, (diskUsedMB / diskTotalMB) * 100);
    }

    const ramVal = asset.ram_total ? (parseInt(asset.ram_total, 10) / 1024).toFixed(0) : 0;
    document.getElementById('modal-ram').innerText = ramVal > 0 ? ramVal + ' GB INSTALADO' : 'N/A';
    document.getElementById('modal-hdd').innerText = hddLabel;

    const ramPercent = Math.min((ramVal / 32) * 100, 100) || 10;

    const modal = document.getElementById('cyber-modal');
    modal.classList.add('active');

    setTimeout(() => {
        document.getElementById('bar-ram').style.width = ramPercent + '%';

        const hddBar = document.getElementById('bar-hdd');
        hddBar.style.width = hddPercent + '%';

        if (hddPercent > 90) {
            hddBar.style.background = 'var(--danger)';
            hddBar.style.boxShadow = '0 0 10px var(--danger)';
        } else {
            hddBar.style.background = 'linear-gradient(90deg, var(--neon-blue), var(--neon-pink))';
            hddBar.style.boxShadow = '0 0 10px var(--neon-blue)';
        }
    }, 100);
}

function closeCyberModal() {
    const modal = document.getElementById('cyber-modal');
    modal.classList.remove('active');

    document.getElementById('bar-ram').style.width = '0%';
    document.getElementById('bar-hdd').style.width = '0%';
}

document.addEventListener('click', (e) => {
    if (e.target.id === 'cyber-modal') {
        closeCyberModal();
    }
});

// ==================== SLA MONITOR ====================
// Dados vêm do mesmo tickets_list do refreshAll(); countdown local a cada 1s.
function renderSingleSLAList(containerId, items) {
    const container = document.getElementById(containerId);
    if (!container) return;

    if (items.length === 0) {
        container.innerHTML = '<div style="text-align: center; padding: 20px; color: var(--text-muted); font-size: 0.8rem; background: var(--card-bg); border-radius: 12px;">Nenhum chamado</div>';
        return;
    }

    container.innerHTML = items.map(item => {
        const deadline = parseInt(item.deadline, 10) || 0;
        const slaState = item.sla_level || 'ok';
        const isPaused = (parseInt(item.status, 10) === 4 || slaState === 'pending');

        let initialText = isPaused ? 'PAUSADO' : 'VENCIDO';

        if (isPaused) {
            const pausedSec = parseInt(item.paused_remaining_sec, 10) || 0;
            if (pausedSec > 0) {
                const hours = Math.floor(pausedSec / 3600);
                const minutes = Math.floor((pausedSec % 3600) / 60);
                initialText = `${hours}h ${String(minutes).padStart(2, '0')}m (Pausado)`;
            }
        } else {
            const now = Date.now();
            const diff = deadline - now;
            if (deadline > 0 && diff > 0) {
                const hours = Math.floor(diff / 3600000);
                const minutes = Math.floor((diff % 3600000) / 60000);
                initialText = `${hours}h ${String(minutes).padStart(2, '0')}m`;
            }
        }

        const iconClass = isPaused
            ? 'fa-pause-circle'
            : (slaState === 'critical' ? 'fa-exclamation-triangle' : slaState === 'warning' ? 'fa-clock' : 'fa-check-circle');

        return `
            <div class="sla-item ${slaState}" style="margin-bottom: 10px;">
                <div class="sla-icon-item ${slaState}">
                    <i class="fas ${iconClass}"></i>
                </div>
                <div class="sla-info">
                    <div class="sla-title">${escHtml(item.title)}</div>
                    <div class="sla-subtitle">Chamado ${escHtml(item.ticket)}</div>
                </div>
                <div class="sla-countdown">
                    <div class="sla-time ${slaState}" data-deadline="${deadline}" data-status="${item.status}">${initialText}</div>
                    <div class="sla-label">${isPaused ? 'Pendente' : 'Restante'}</div>
                </div>
            </div>
        `;
    }).join('');
}

function renderSLAList(items) {
    const now = Date.now();
    const isActiveTicket = i => ![5, 6].includes(parseInt(i.status, 10));

    const criticalItems = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        (i.sla_level === 'critical' || (parseInt(i.deadline, 10) > 0 && parseInt(i.deadline, 10) <= now))
    );

    const warningItems = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        !criticalItems.includes(i) &&
        i.sla_level === 'warning'
    );

    const pendingItems = items.filter(i =>
        isActiveTicket(i) &&
        (i.sla_level === 'pending' || parseInt(i.status, 10) === 4)
    );

    const okItems = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        !criticalItems.includes(i) &&
        !warningItems.includes(i)
    );

    renderSingleSLAList('slaListCritical', criticalItems);
    renderSingleSLAList('slaListWarning', warningItems);
    renderSingleSLAList('slaListOk', okItems);
    renderSingleSLAList('slaListPending', pendingItems);

    toggleColumnVisibility('col-critical', criticalItems.length);
    toggleColumnVisibility('col-warning', warningItems.length);
    toggleColumnVisibility('col-ok', okItems.length);
    toggleColumnVisibility('col-pending', pendingItems.length);
}

function toggleColumnVisibility(columnId, count) {
    const col = document.getElementById(columnId);
    if (!col) return;

    if (count === 0) {
        col.style.display = 'none';
    } else {
        col.style.display = 'flex';
    }
}

function updateSLASummary(items) {
    const now = Date.now();
    const isActiveTicket = i => ![5, 6].includes(parseInt(i.status, 10));

    const critical = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        (i.sla_level === 'critical' || (parseInt(i.deadline, 10) > 0 && parseInt(i.deadline, 10) <= now))
    ).length;

    const warning = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        i.sla_level === 'warning' &&
        !(parseInt(i.deadline, 10) > 0 && parseInt(i.deadline, 10) <= now)
    ).length;

    const pending = items.filter(i =>
        isActiveTicket(i) &&
        (i.sla_level === 'pending' || parseInt(i.status, 10) === 4)
    ).length;

    const ok = items.filter(i =>
        isActiveTicket(i) &&
        parseInt(i.status, 10) !== 4 &&
        i.sla_level !== 'warning' &&
        i.sla_level !== 'critical' &&
        !(parseInt(i.deadline, 10) > 0 && parseInt(i.deadline, 10) <= now)
    ).length;

    setVal('slaCritical', critical);
    setVal('slaWarning', warning);
    setVal('slaOk', ok);
    setVal('slaPending', pending);
}

function updateSLACountdowns() {
    document.querySelectorAll('.sla-time[data-deadline]').forEach(el => {
        if (el.getAttribute('data-status') === '4') {
            return;
        }

        const deadline = parseInt(el.getAttribute('data-deadline'), 10);
        if (!deadline || isNaN(deadline) || deadline <= 0) {
            return;
        }

        const now = Date.now();
        const diff = deadline - now;

        if (diff <= 0) {
            if (el.textContent !== 'VENCIDO') {
                el.textContent = 'VENCIDO';
                el.closest('.sla-item')?.classList.add('critical');
            }
            return;
        }

        const hours = Math.floor(diff / 3600000);
        const minutes = Math.floor((diff % 3600000) / 60000);
        const newText = `${hours}h ${String(minutes).padStart(2, '0')}m`;

        if (el.textContent !== newText) {
            el.textContent = newText;
        }
    });
}

// ==================== RANKING DE TÉCNICOS ====================
async function renderLeaderboard() {
    const container = document.getElementById('leaderboard-container');
    const topTechEl = document.getElementById('top-tech-name');
    if (!container) return;

    try {
        const ranking = await apiGet('ranking_list');

        if (!Array.isArray(ranking) || ranking.length === 0) {
            container.innerHTML = '<div style="text-align: center; padding: 30px; color: var(--text-muted);">Nenhum atendimento atribuído a técnicos encontrado.</div>';
            if (topTechEl) topTechEl.textContent = '--';
            return;
        }

        if (topTechEl) {
            topTechEl.textContent = ranking[0].name || '--';
        }

        const maxPoints = Math.max(...ranking.map(r => parseInt(r.points, 10) || 0), 1);

        container.innerHTML = ranking.map((tech, index) => {
            const pos = index + 1;
            const badgeColor = pos === 1 ? '#f59e0b' : (pos === 2 ? '#94a3b8' : (pos === 3 ? '#d97706' : '#3b82f6'));
            const pct = Math.min(Math.round(((parseInt(tech.points, 10) || 0) / maxPoints) * 100), 100);

            return `
                <div style="display: flex; align-items: center; gap: 14px; padding: 14px 16px; margin-bottom: 10px; border-radius: 12px; background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.07);">
                    <div style="width: 34px; height: 34px; border-radius: 50%; background: ${badgeColor}22; color: ${badgeColor}; font-weight: 800; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                        #${pos}
                    </div>
                    <div style="flex: 1; min-width: 0;">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; gap: 8px;">
                            <strong style="color: var(--text-main); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">${escHtml(tech.name)}</strong>
                            <span style="font-size: 0.85rem; font-weight: 700; color: ${badgeColor}; white-space: nowrap;">${parseInt(tech.points, 10) || 0} pts</span>
                        </div>
                        <div style="width: 100%; height: 6px; background: rgba(255,255,255,0.08); border-radius: 999px; overflow: hidden; margin-bottom: 6px;">
                            <div style="width: ${pct}%; height: 100%; background: ${badgeColor}; border-radius: 999px;"></div>
                        </div>
                        <div style="font-size: 0.78rem; color: var(--text-muted); display: flex; gap: 14px;">
                            <span>Resolvidos: <strong style="color: var(--success);">${parseInt(tech.resolved, 10) || 0}</strong></span>
                            <span>Ativos: <strong style="color: var(--primary);">${parseInt(tech.active, 10) || 0}</strong></span>
                            <span>Total: <strong>${parseInt(tech.total, 10) || 0}</strong></span>
                        </div>
                    </div>
                </div>
            `;
        }).join('');
    } catch (error) {
        console.error('Erro ao carregar ranking de técnicos:', error);
        container.innerHTML = '<div style="text-align: center; padding: 30px; color: var(--danger);">Erro ao carregar ranking de técnicos.</div>';
    }
}

// ==================== NOTIFICATIONS ====================
function requestNotificationPermission() {
    if (!('Notification' in window)) {
        showFullscreenToast('Este navegador não suporta notificações desktop.');
        return;
    }

    if (Notification.permission === 'granted') {
        showFullscreenToast('Notificações desktop já estão ativas.');
        return;
    }

    Notification.requestPermission().then(permission => {
        if (permission === 'granted') {
            showFullscreenToast('Notificações desktop ativadas com sucesso.');
        } else {
            showFullscreenToast('Permissão de notificação não concedida.');
        }
    }).catch(() => {});
}

function showFullscreenToast(message) {
    let toast = document.getElementById('dashglpi-fullscreen-toast');
    if (!toast) {
        toast = document.createElement('div');
        toast.id = 'dashglpi-fullscreen-toast';
        toast.style.cssText = [
            'position: fixed',
            'bottom: 24px',
            'right: 24px',
            'z-index: 2147483647',
            'background: #1e293b',
            'color: #f8fafc',
            'border: 1px solid #3b82f6',
            'border-left: 5px solid #3b82f6',
            'border-radius: 10px',
            'padding: 14px 18px',
            'box-shadow: 0 10px 25px rgba(0, 0, 0, 0.5)',
            'font-family: Inter, sans-serif',
            'font-size: 0.9rem',
            'max-width: 380px',
            'display: none'
        ].join(';');
        document.body.appendChild(toast);
    }

    toast.textContent = message;
    toast.style.display = 'block';

    clearTimeout(toast._hideTimer);
    toast._hideTimer = setTimeout(() => {
        toast.style.display = 'none';
    }, 8000);
}

function checkNewTicketsForNotification(tickets) {
    if (!Array.isArray(tickets)) return;

    const currentIds = tickets
        .map(t => parseInt(t.id, 10))
        .filter(id => !Number.isNaN(id));

    if (knownTicketIds === null) {
        knownTicketIds = new Set(currentIds);
        return;
    }

    const newTickets = tickets.filter(t => {
        const id = parseInt(t.id, 10);
        return !Number.isNaN(id) && !knownTicketIds.has(id);
    });

    if (newTickets.length > 0) {
        newTickets.forEach(ticket => {
            const id = parseInt(ticket.id, 10);
            knownTicketIds.add(id);

            const title = ticket.name || ticket.title || 'Sem título';
            const text = `Novo chamado #${id}: ${title}`;

            dynamicNotifications.unshift({
                id: Date.now() + id,
                type: 'info',
                text,
                time: 'Agora',
                unread: true
            });

            showFullscreenToast(text);

            if ('Notification' in window && Notification.permission === 'granted') {
                try {
                    new Notification('Dashboard TI', { body: text });
                } catch (_) {}
            }
        });

        renderNotifications(dynamicNotifications);
    }
}

function renderNotifications(list) {
    const listEl = document.getElementById('notificationList');
    const badgeEl = document.getElementById('notificationBadge');

    const unreadCount = Array.isArray(list)
        ? list.filter(item => item.unread).length
        : 0;

    if (badgeEl) {
        badgeEl.textContent = unreadCount;
        badgeEl.style.display = unreadCount > 0 ? 'flex' : 'none';
    }

    if (!listEl) return;

    if (!Array.isArray(list) || list.length === 0) {
        listEl.innerHTML = '<div style="text-align: center; padding: 20px; color: var(--text-muted); font-size: 0.85rem;">Nenhuma notificação</div>';
        return;
    }

    listEl.innerHTML = list.map(item => {
        const iconMap = {
            danger: 'fa-exclamation-circle',
            success: 'fa-check-circle',
            warning: 'fa-exclamation-triangle',
            info: 'fa-bell'
        };
        const iconClass = iconMap[item.type] || 'fa-bell';
        const unreadClass = item.unread ? 'unread' : '';

        return `
            <div class="notification-item ${unreadClass}">
                <div class="notification-item-header">
                    <div class="notification-icon ${escHtml(item.type || 'info')}">
                        <i class="fas ${iconClass}"></i>
                    </div>
                    <div class="notification-content">
                        <div class="notification-text">${escHtml(item.text)}</div>
                        <div class="notification-time">${escHtml(item.time || 'Agora')}</div>
                    </div>
                </div>
            </div>
        `;
    }).join('');
}

function toggleNotifications() {
    const panel = document.getElementById('notificationPanel');
    if (!panel) return;
    const isOpening = !panel.classList.contains('show');
    panel.classList.toggle('show');

    if (isOpening && dynamicNotifications.some(item => item.unread)) {
        dynamicNotifications = dynamicNotifications.map(item => ({ ...item, unread: false }));
        renderNotifications(dynamicNotifications);
    }
}

function clearNotifications() {
    dynamicNotifications = [];
    renderNotifications([]);
}

// ==================== HELPERS ====================
function escHtml(str) {
    const d = document.createElement('div');
    d.textContent = str ?? '';
    return d.innerHTML;
}

function getStatusClass(status) {
    const s = parseInt(status, 10);
    if (s === 5 || s === 6) return 'success';
    return 'primary';
}

function getStatusIcon(status) {
    const s = parseInt(status, 10);
    if (s === 5) return 'fa-check-circle';
    if (s === 6) return 'fa-lock';
    if (s === 4) return 'fa-pause-circle';
    if (s === 2) return 'fa-spinner';
    return 'fa-folder-open';
}

function getStatusBg(status) {
    const s = parseInt(status, 10);
    if (s === 5 || s === 6) return 'rgba(34, 197, 94, 0.15)';
    if (s === 4) return 'rgba(245, 158, 11, 0.15)';
    if (s === 2) return 'rgba(59, 130, 246, 0.15)';
    return 'rgba(148, 163, 184, 0.15)';
}

function getStatusColor(status) {
    const s = parseInt(status, 10);
    if (s === 5 || s === 6) return 'var(--success)';
    if (s === 4) return 'var(--warning)';
    if (s === 2) return 'var(--primary)';
    return 'var(--text-sec)';
}