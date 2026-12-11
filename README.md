# DashGLPI — Dashboard Pro para GLPI 11

Dashboard avançado e independente para visualização de dados do GLPI, com interface glassmorphism, modo escuro/claro, modo TV e tema cyberpunk para inventário de ativos.

**Autor original:** Diogo Berlanda — https://github.com/diberlanda95/dashglpi
**Modificações:** João Luiz (fork)
**Licença:** GPLv3+ (ver `LICENSE`)
**Compatibilidade:** GLPI 11.0.x

> Este repositório é um fork do [dashglpi](https://github.com/diberlanda95/dashglpi) de Diogo Berlanda, com as alterações listadas em [Modificações deste fork](#modificações-deste-fork).

---

## Funcionalidades

### Visão Geral (Dashboard)
- **6 KPIs:** Total, Novos/No prazo, Atenção (SLA ≤ 1h), SLA vencido, Aguardando, Reabertos
- **5 cards de detalhe:** Em andamento, Com técnico, Tempo médio, Taxa de conclusão, Resolvidos
- **3 gráficos:** Fluxo de Criação (30 dias), Top 6 Categorias, Abertos vs Solucionados (6 meses)
- **Atividade Recente** com os 5 últimos chamados

### Monitor de SLA
- Colunas Crítico, Atenção, No Prazo e Aguardando, baseadas em `time_to_resolve` (fallback `time_to_own`)
- Countdown em tempo real; chamados Pendentes aparecem como pausados

### Ranking de Técnicos
- Pontos: 10 por chamado finalizado + 2 por chamado ativo (técnico atribuído)
- Destaque do 1º colocado

### Inventário de Ativos (Grid Cyberpunk)
- Grid de cards com estilo cyberpunk/neon
- Indicador visual de disco (barra de uso com cores por criticidade)
- Modal detalhado com: OS, CPU, RAM, Disco, Serial, Localização
- Detecção automática de ícone por tipo (desktop, laptop, servidor)

### Recursos Gerais
- **Modo Escuro/Claro** com persistência via localStorage
- **Modo TV** com fullscreen e rotação automática entre seções (15s)
- **Atualização automática** a cada 10 segundos (pausa com aba oculta)
- **Relógio** em tempo real no header
- **Notificações** de novos chamados (toast + desktop)

---

## Instalação

### Pré-requisitos
- GLPI 11.0.x instalado e funcionando
- Acesso de administrador ao GLPI

### Passos

1. Copie a pasta `dashglpi/` para o diretório de plugins do GLPI:
   ```bash
   cp -r dashglpi/ /usr/share/glpi/plugins/
   ```

2. Acesse o GLPI como administrador

3. Vá em **Configurar > Plugins**

4. Localize "Dashboard GLPI Pro" e clique em **Instalar**, depois **Ativar**

5. O dashboard aparecerá no menu **Assistência > Dashboard TI** (apenas grupos autorizados)

> **Nota:** Se o ambiente usa OPcache com `validate_timestamps=Off`, reinicie o PHP-FPM após copiar os arquivos:
> ```bash
> pkill -USR2 php-fpm
> ```

---

## Estrutura de Arquivos

```
dashglpi/
├── setup.php                  # Registro do plugin; injeta só o menu.js globalmente
├── hook.php                   # Install/uninstall; menu visível só p/ grupos autorizados
├── front/
│   └── dashboard.php          # Página standalone (view HTML, sem queries)
├── ajax/
│   └── dashboard.php          # Router JSON (4 actions) → PluginDashglpiDashboard
├── inc/
│   ├── access.class.php       # PluginDashglpiAccess::canView() — regra única de acesso
│   └── dashboard.class.php    # PluginDashglpiDashboard — todas as queries
├── public/                    # Servido em /plugins/dashglpi/ (GLPI 11)
│   ├── css/style.css
│   ├── js/script.js           # Frontend do dashboard (só na página do plugin)
│   ├── js/menu.js             # Global: abre o link do menu em nova aba
│   └── vendor/                # Bootstrap, FontAwesome, Chart.js (locais)
└── README.md
```

---

## Arquitetura

### Fluxo de Dados

```
Navegador (front/dashboard.php)
    │
    ├─ JS (script.js) ──→ AJAX GET /ajax/dashboard.php?action=...
    │                           │
    │                           └─→ PluginDashglpiDashboard (inc/)
    │                                   │
    │                                   └─→ $DB->request() (tabelas GLPI nativas)
    │
    └─ Resposta JSON ──→ Atualiza KPIs, gráficos, tabelas
```

### Design Standalone

O dashboard renderiza seu próprio HTML completo — **não usa** o header/footer do GLPI. Isso permite:
- Layout fullscreen sem interferência visual do GLPI
- Modo TV dedicado
- Tema independente (dark/light)

A autenticação é garantida via `Session::checkLoginUser()` no topo de cada arquivo PHP.

### Controle de Acesso

`PluginDashglpiAccess::canView()` é usado no menu, na página e no endpoint AJAX (403 se negado). Libera quem estiver em perfil de interface padrão **e** tiver o direito *Dashboard TI → Ler* **ou** pertencer a um grupo autorizado.

Grupos autorizados (opcional): copie `config/allowed_groups.example.php` para `config/allowed_groups.php` e informe os nomes (ou trechos) dos grupos. Esse arquivo não é versionado.

### Isolamento de CSS/JS

Globalmente o plugin injeta apenas `menu.js` (abre o link em nova aba). CSS e `script.js` são carregados somente em `front/dashboard.php`.

---

## API AJAX

Endpoint: `plugins/dashglpi/ajax/dashboard.php`

Todas as requests requerem sessão GLPI autenticada (cookie de sessão).

| Action | Método | Descrição | Resposta |
|--------|--------|-----------|----------|
| `dashboard_data` | GET | KPIs + dados dos gráficos | `{cards_top, cards_bottom, charts}` |
| `tickets_list` | GET | 200 chamados mais recentes (tabelas + Monitor SLA) | `[{id, name, status, table_status_text, category, user_name, date, deadline, sla_level, paused_remaining_sec}]` |
| `ranking_list` | GET | Ranking de técnicos (10 pts/finalizado + 2 pts/ativo) | `[{user_id, name, resolved, active, total, points}]` |
| `assets_list` | GET | Computadores (máx. 120) | `[{id, name, serial, location, model, status, os_name, cpu, ram_total, disk_total, disk_free}]` |

O front faz 1 ciclo a cada 10s (`dashboard_data` + `tickets_list` em paralelo); `ranking_list` só com a seção Ranking aberta; `assets_list` ao abrir Ativos. Polling pausa com a aba oculta.

### Exemplo de uso

```javascript
const response = await fetch('/plugins/dashglpi/ajax/dashboard.php?action=dashboard_data');
const data = await response.json();
// data.cards_top.total → total de chamados
// data.charts.trend_line → [{dia, total}, ...]
```

### Tratamento de erros

- **400** — Action inválida
- **401** — Sem sessão
- **403** — Usuário fora dos grupos autorizados
- **500** — Erro interno (detalhes em `files/_log/dashglpi.log`)

---

## Queries e Performance

- Todas as queries via `$DB->request()` em `inc/dashboard.class.php`; contagens e médias agregadas no banco.
- Todas respeitam a entidade ativa (`getEntitiesRestrictCriteria()`).
- `assets_list`: 1 query principal + queries bulk (`WHERE IN`) para SO, CPU, RAM (`glpi_items_devicememories`), disco (`glpi_items_disks`, fallback `glpi_items_deviceharddrives`).

---

## Temas e Personalização

### Variáveis CSS principais

O tema é controlado por CSS custom properties definidas em `style.css`:

| Variável | Uso |
|----------|-----|
| `--bg-body` | Fundo da página |
| `--card-bg` | Fundo dos cards |
| `--glass-bg` | Fundo glassmorphism (translúcido) |
| `--text-main` | Texto principal |
| `--text-sec` | Texto secundário |
| `--text-muted` | Texto desabilitado |
| `--border-color` | Bordas |
| `--primary` | Cor primária (azul) |
| `--success` | Verde |
| `--warning` | Amarelo |
| `--danger` | Vermelho |
| `--neon-blue` | Azul neon (cyberpunk) |
| `--neon-pink` | Rosa neon (cyberpunk) |

### Modo Claro

Ativado via classe `light-mode` no `<body>`. As variáveis são sobrescritas para tons claros.

---

## Notificações

Geradas no navegador ao detectar novos IDs em `tickets_list` (toast + notificação desktop opcional). Não persistem.

---

## Desenvolvimento

### Requisitos para desenvolvimento
- GLPI 11.0.x com acesso de administrador
- Navegador moderno (Chrome, Firefox, Edge)

### Limpeza de cache após alterações

Se o ambiente usa OPcache:
```bash
# PHP
pkill -USR2 php-fpm

# Nginx (se aplicável)
rm -rf /var/lib/nginx/cache/public/*
```

### Adicionando novos endpoints AJAX

1. Criar o método estático público em `inc/dashboard.class.php`
2. Registrar em `$routes` no `ajax/dashboard.php`
3. Chamar via `apiGet('acao')` no `script.js`

### Segurança

- Login + `PluginDashglpiAccess::canView()` em todos os entry points PHP
- `escHtml()` no JS para sanitização de output (prevenção de XSS)
- Sem exposição de informações de debug em respostas de erro
- CSRF compliant (declarado via `$PLUGIN_HOOKS['csrf_compliant']`)

---

## Modificações deste fork

Alterações feitas por **João Luiz** sobre a base original (dezembro/2026, versões 1.1.0 e 1.2.0):

- **Acesso:** regra única em `inc/access.class.php` — perfil com interface padrão **e** (direito *Dashboard TI → Ler* **ou** grupo autorizado). Perfis de interface simplificada nunca veem o plugin.
- **Direito por perfil:** nova aba *Dashboard TI* em Administração → Perfis (`inc/profile.class.php`), criada na instalação/atualização.
- **Grupos autorizados** configuráveis em `config/allowed_groups.php` (fora do Git; modelo em `config/allowed_groups.example.php`).
- **Menu:** renomeado para *Dashboard TI*, visível só para quem tem acesso.
- **Dados:** Monitor de SLA real (prazo, atenção ≤ 1h, pausados), KPIs de reabertos/com técnico, ranking por pontos (finalizados + ativos), inventário com RAM/disco/CPU reais; agregações no banco e restrição por entidade em todas as consultas.
- **Front:** um ciclo de atualização a cada 10s (sem requisições duplicadas), pausa com aba oculta, notificações de novos chamados.
- **Limpeza:** removidas cópias duplicadas (`public/vendor/vendor/`) e `TEST_REPORT.md`; `LICENSE` (GPLv3) adicionado.

