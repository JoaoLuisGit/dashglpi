<?php

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QuerySubQuery;

/**
 * Plugin DashGLPI - Camada de dados do dashboard
 *
 * Única fonte de dados do plugin (o ajax/dashboard.php só roteia).
 * - Agregações feitas no banco (COUNT/AVG/GROUP BY), sem varrer tabelas em PHP.
 * - Todas as consultas respeitam as entidades ativas do usuário.
 */
class PluginDashglpiDashboard
{
    // Status de Ticket (CommonITILObject)
    private const ST_NEW     = 1;
    private const ST_WAITING = 4;
    private const ST_DONE    = [5, 6];       // Solucionado, Fechado
    private const ST_OFF_SLA = [4, 5, 6];    // Pendente não corre SLA; finalizados não contam

    private const ACTOR_TECH = 2;            // glpi_tickets_users.type = atribuído

    private const SLA_WARNING_SEC = 3600;    // "Atenção": vence em até 1h

    private const TICKETS_LIMIT = 200;
    private const ASSETS_LIMIT  = 120;
    private const TOP_CATEGORIES = 6;

    private const STATUS_LABELS = [
        1 => 'Novo',
        2 => 'Em processamento (atribuído)',
        3 => 'Em processamento (planeado)',
        4 => 'Pendente',
        5 => 'Solucionado',
        6 => 'Fechado',
    ];

    // =====================================================================
    // KPIs + gráficos  (action=dashboard_data)
    // =====================================================================

    public static function getDashboardData(): array
    {
        $now       = date('Y-m-d H:i:s');
        $warnLimit = date('Y-m-d H:i:s', time() + self::SLA_WARNING_SEC);
        $inSla     = ['NOT' => ['glpi_tickets.status' => self::ST_OFF_SLA]];

        $total       = self::countTickets([]);
        $finalizados = self::countTickets(['glpi_tickets.status' => self::ST_DONE]);
        $pendentes   = self::countTickets(['glpi_tickets.status' => self::ST_WAITING]);
        $andamento   = self::countTickets([
            'NOT' => ['glpi_tickets.status' => array_merge([self::ST_NEW], self::ST_OFF_SLA)],
        ]);

        $slaExpired = self::countTickets([
            $inSla,
            ['glpi_tickets.time_to_resolve' => ['<=', $now]],
        ]);
        $slaWarning = self::countTickets([
            $inSla,
            ['glpi_tickets.time_to_resolve' => ['>', $now]],
            ['glpi_tickets.time_to_resolve' => ['<=', $warnLimit]],
        ]);
        $novosNoPrazo = self::countTickets([
            'glpi_tickets.status' => self::ST_NEW,
            'OR' => [
                ['glpi_tickets.time_to_resolve' => null],
                ['glpi_tickets.time_to_resolve' => ['>', $warnLimit]],
            ],
        ]);
        $reabertos = self::countTickets([
            $inSla,
            ['glpi_tickets.id' => self::reopenedTicketsSubQuery()],
        ]);

        $taxa = $total > 0 ? (int) round(($finalizados / $total) * 100) : 0;

        return [
            'cards_top' => [
                'total'          => $total,
                'novos_no_prazo' => $novosNoPrazo,
                'sla_warning'    => $slaWarning,
                'sla'            => $slaExpired,
                'pendentes'      => $pendentes,
                'reabertos'      => $reabertos,
            ],
            'cards_bottom' => [
                'andamento'   => $andamento,
                'com_tecnico' => self::countActiveWithTechnician(),
                'tempo_medio' => self::avgResolutionHours(),
                'taxa'        => $taxa,
                'finalizados' => $finalizados,
            ],
            'charts' => [
                'trend_line'     => self::trendLast30Days(),
                'cat_bar'        => self::topCategories(),
                'monthly_opened' => self::monthlySeries('date', false),
                'monthly_solved' => self::monthlySeries('solvedate', true),
            ],
        ];
    }

    // =====================================================================
    // Lista de chamados  (action=tickets_list) — tabelas + Monitor SLA
    // =====================================================================

    public static function getTicketsRows(): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => [
                'glpi_tickets.id',
                'glpi_tickets.name',
                'glpi_tickets.status',
                'glpi_tickets.date',
                'glpi_tickets.solvedate',
                'glpi_tickets.time_to_resolve',
                'glpi_tickets.time_to_own',
                'glpi_itilcategories.name AS category',
            ],
            'FROM'      => 'glpi_tickets',
            'LEFT JOIN' => [
                'glpi_itilcategories' => [
                    'ON' => ['glpi_itilcategories' => 'id', 'glpi_tickets' => 'itilcategories_id'],
                ],
            ],
            'WHERE' => self::ticketWhere([]),
            'ORDER' => ['glpi_tickets.date DESC', 'glpi_tickets.id DESC'],
            'LIMIT' => self::TICKETS_LIMIT,
        ]);

        $raw = [];
        foreach ($iterator as $row) {
            $raw[(int) $row['id']] = $row;
        }
        if (empty($raw)) {
            return [];
        }

        $techByTicket = self::firstTechnicianByTicket(array_keys($raw));
        $nowTs = time();
        $rows  = [];

        foreach ($raw as $id => $t) {
            $status     = (int) $t['status'];
            $deadlineTs = self::toTs($t['time_to_resolve'] ?? null) ?: self::toTs($t['time_to_own'] ?? null);
            $createdTs  = self::toTs($t['date'] ?? null);
            $title      = (string) ($t['name'] ?? '') !== '' ? (string) $t['name'] : 'Sem título';

            $rows[] = [
                'id'                   => $id,
                'ticket'               => '#' . $id,
                'name'                 => $title,
                'title'                => $title,
                'status'               => $status,
                'table_status_text'    => self::STATUS_LABELS[$status] ?? 'Outro',
                'category'             => (string) ($t['category'] ?? '') ?: 'Sem categoria',
                'user_name'            => $techByTicket[$id] ?? '-',
                'date'                 => $createdTs > 0 ? date('d/m/Y H:i', $createdTs) : '',
                'raw_date'             => (string) ($t['date'] ?? ''),
                'solvedate'            => (string) ($t['solvedate'] ?? ''),
                'deadline'             => $deadlineTs > 0 ? $deadlineTs * 1000 : 0,
                'sla_level'            => self::slaLevel($status, $deadlineTs, $nowTs),
                'paused_remaining_sec' => ($status === self::ST_WAITING && $deadlineTs > $nowTs) ? $deadlineTs - $nowTs : 0,
            ];
        }

        return $rows;
    }

    // =====================================================================
    // Ranking de técnicos  (action=ranking_list)
    // Pontos: 10 por chamado finalizado + 2 por chamado ativo
    // =====================================================================

    public static function getRanking(): array
    {
        global $DB;

        $done = implode(',', self::ST_DONE);

        $iterator = $DB->request([
            'SELECT' => [
                'tu.users_id',
                'u.name',
                'u.firstname',
                'u.realname',
                new QueryExpression('COUNT(DISTINCT `t`.`id`) AS `total`'),
                new QueryExpression("COUNT(DISTINCT CASE WHEN `t`.`status` IN ($done) THEN `t`.`id` END) AS `resolved`"),
            ],
            'FROM'       => 'glpi_tickets_users AS tu',
            'INNER JOIN' => [
                'glpi_tickets AS t' => ['ON' => ['t' => 'id', 'tu' => 'tickets_id']],
                'glpi_users AS u'   => ['ON' => ['u' => 'id', 'tu' => 'users_id']],
            ],
            'WHERE' => array_merge(
                ['tu.type' => self::ACTOR_TECH, 't.is_deleted' => 0],
                getEntitiesRestrictCriteria('t')
            ),
            'GROUPBY' => ['tu.users_id', 'u.name', 'u.firstname', 'u.realname'],
        ]);

        $ranking = [];
        foreach ($iterator as $row) {
            $resolved = (int) $row['resolved'];
            $total    = (int) $row['total'];
            $active   = $total - $resolved;
            $uid      = (int) $row['users_id'];

            $ranking[] = [
                'user_id'  => $uid,
                'name'     => self::userDisplayName($row) ?: ('Técnico #' . $uid),
                'resolved' => $resolved,
                'active'   => $active,
                'total'    => $total,
                'points'   => ($resolved * 10) + ($active * 2),
            ];
        }

        usort($ranking, static fn (array $a, array $b): int =>
            [$b['points'], $b['resolved']] <=> [$a['points'], $a['resolved']]);

        return $ranking;
    }

    // =====================================================================
    // Inventário de computadores  (action=assets_list)
    // 1 query principal + 5 queries bulk (WHERE IN), independente do volume
    // =====================================================================

    public static function getAssetsList(): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => [
                'c.id',
                'c.name',
                'c.serial',
                'loc.completename AS location',
                'cm.name AS model',
                'st.name AS status',
            ],
            'FROM'      => 'glpi_computers AS c',
            'LEFT JOIN' => [
                'glpi_locations AS loc'     => ['ON' => ['loc' => 'id', 'c' => 'locations_id']],
                'glpi_computermodels AS cm' => ['ON' => ['cm' => 'id', 'c' => 'computermodels_id']],
                'glpi_states AS st'         => ['ON' => ['st' => 'id', 'c' => 'states_id']],
            ],
            'WHERE' => array_merge(
                ['c.is_deleted' => 0, 'c.is_template' => 0],
                getEntitiesRestrictCriteria('c')
            ),
            'ORDER' => ['c.name ASC'],
            'LIMIT' => self::ASSETS_LIMIT,
        ]);

        $assets = [];
        foreach ($iterator as $row) {
            $assets[(int) $row['id']] = $row;
        }
        if (empty($assets)) {
            return [];
        }

        $ids  = array_keys($assets);
        $os   = self::assetsOs($ids);
        $cpu  = self::assetsCpu($ids);
        $ram  = self::assetsRam($ids);
        $disk = self::assetsDisk($ids);

        $result = [];
        foreach ($assets as $id => $a) {
            $result[] = [
                'id'         => $id,
                'name'       => (string) ($a['name'] ?? '') ?: 'Sem nome',
                'model'      => (string) ($a['model'] ?? '') ?: 'Computador',
                'status'     => (string) ($a['status'] ?? '') ?: 'Online',
                'location'   => (string) ($a['location'] ?? '') ?: 'Sem localização',
                'os_name'    => $os[$id] ?? 'Não informado',
                'cpu'        => $cpu[$id] ?? 'Processador',
                'ram_total'  => $ram[$id] ?? 0,
                'disk_total' => $disk[$id]['total'] ?? 0,
                'disk_free'  => $disk[$id]['free'] ?? 0,
                'serial'     => (string) ($a['serial'] ?? '') ?: 'N/A',
            ];
        }

        return $result;
    }

    // =====================================================================
    // Helpers — tickets
    // =====================================================================

    /** WHERE base: não excluído + entidades ativas + condições extras */
    private static function ticketWhere(array $extra): array
    {
        return array_merge(
            ['glpi_tickets.is_deleted' => 0],
            $extra,
            getEntitiesRestrictCriteria('glpi_tickets')
        );
    }

    private static function countTickets(array $extra): int
    {
        global $DB;

        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => 'glpi_tickets',
            'WHERE' => self::ticketWhere($extra),
        ])->current();

        return (int) ($row['cpt'] ?? 0);
    }

    /** Chamados que já saíram de Solucionado/Fechado para outro status (histórico) */
    private static function reopenedTicketsSubQuery(): QuerySubQuery
    {
        $done = array_map('strval', self::ST_DONE);

        return new QuerySubQuery([
            'SELECT'   => 'items_id',
            'DISTINCT' => true,
            'FROM'     => 'glpi_logs',
            'WHERE'    => [
                'itemtype'         => 'Ticket',
                'id_search_option' => 12, // status
                'old_value'        => $done,
                'NOT'              => ['new_value' => $done],
            ],
        ]);
    }

    /** Ativos (não finalizados, inclui Pendente) com ao menos um técnico atribuído */
    private static function countActiveWithTechnician(): int
    {
        global $DB;

        $row = $DB->request([
            'SELECT'     => [new QueryExpression('COUNT(DISTINCT `glpi_tickets`.`id`) AS `cpt`')],
            'FROM'       => 'glpi_tickets',
            'INNER JOIN' => [
                'glpi_tickets_users' => [
                    'ON' => ['glpi_tickets_users' => 'tickets_id', 'glpi_tickets' => 'id'],
                ],
            ],
            'WHERE' => self::ticketWhere([
                'glpi_tickets_users.type' => self::ACTOR_TECH,
                'NOT' => ['glpi_tickets.status' => self::ST_DONE],
            ]),
        ])->current();

        return (int) ($row['cpt'] ?? 0);
    }

    /** Tempo médio (h) entre abertura e solução dos chamados finalizados */
    private static function avgResolutionHours(): float
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => [
                new QueryExpression('AVG(TIMESTAMPDIFF(SECOND, `glpi_tickets`.`date`, `glpi_tickets`.`solvedate`)) AS `avg_sec`'),
            ],
            'FROM'  => 'glpi_tickets',
            'WHERE' => self::ticketWhere([
                'glpi_tickets.status' => self::ST_DONE,
                'NOT' => ['glpi_tickets.solvedate' => null],
                new QueryExpression('`glpi_tickets`.`solvedate` >= `glpi_tickets`.`date`'),
            ]),
        ])->current();

        return round(((float) ($row['avg_sec'] ?? 0)) / 3600, 1);
    }

    /** Chamados criados por dia, últimos 30 dias (dias sem chamado = 0) */
    private static function trendLast30Days(): array
    {
        global $DB;

        $series = [];
        for ($i = 29; $i >= 0; $i--) {
            $ts = strtotime("today -{$i} days");
            $series[date('Y-m-d', $ts)] = ['dia' => date('d/m', $ts), 'total' => 0];
        }

        $iterator = $DB->request([
            'SELECT' => [
                new QueryExpression('DATE(`glpi_tickets`.`date`) AS `day`'),
                new QueryExpression('COUNT(*) AS `total`'),
            ],
            'FROM'    => 'glpi_tickets',
            'WHERE'   => self::ticketWhere([
                'glpi_tickets.date' => ['>=', array_key_first($series) . ' 00:00:00'],
            ]),
            'GROUPBY' => ['day'],
        ]);

        foreach ($iterator as $row) {
            if (isset($series[$row['day']])) {
                $series[$row['day']]['total'] = (int) $row['total'];
            }
        }

        return array_values($series);
    }

    /** Contagem mensal dos últimos 6 meses por coluna de data (date|solvedate) */
    private static function monthlySeries(string $column, bool $onlyDone): array
    {
        global $DB;

        $series = [];
        $firstOfMonth = strtotime(date('Y-m-01'));
        for ($i = 5; $i >= 0; $i--) {
            $ym = date('Y-m', strtotime("-{$i} months", $firstOfMonth));
            $series[$ym] = ['mes_ano' => $ym, 'total' => 0];
        }

        $col   = "glpi_tickets.$column";
        $extra = [$col => ['>=', array_key_first($series) . '-01 00:00:00']];
        if ($onlyDone) {
            $extra['glpi_tickets.status'] = self::ST_DONE;
        }

        $iterator = $DB->request([
            'SELECT' => [
                new QueryExpression("DATE_FORMAT(`glpi_tickets`.`$column`, '%Y-%m') AS `ym`"),
                new QueryExpression('COUNT(*) AS `total`'),
            ],
            'FROM'    => 'glpi_tickets',
            'WHERE'   => self::ticketWhere($extra),
            'GROUPBY' => ['ym'],
        ]);

        foreach ($iterator as $row) {
            if (isset($series[$row['ym']])) {
                $series[$row['ym']]['total'] = (int) $row['total'];
            }
        }

        return array_values($series);
    }

    private static function topCategories(): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => [
                'glpi_itilcategories.id',
                'glpi_itilcategories.name',
                new QueryExpression('COUNT(`glpi_tickets`.`id`) AS `total`'),
            ],
            'FROM'       => 'glpi_tickets',
            'INNER JOIN' => [
                'glpi_itilcategories' => [
                    'ON' => ['glpi_itilcategories' => 'id', 'glpi_tickets' => 'itilcategories_id'],
                ],
            ],
            'WHERE'   => self::ticketWhere([]),
            'GROUPBY' => ['glpi_itilcategories.id', 'glpi_itilcategories.name'],
            'ORDER'   => ['total DESC'],
            'LIMIT'   => self::TOP_CATEGORIES,
        ]);

        $data = [];
        foreach ($iterator as $row) {
            $data[] = [
                'nome'  => (string) ($row['name'] ?? '') ?: ('Categoria #' . $row['id']),
                'total' => (int) $row['total'],
            ];
        }
        return $data;
    }

    /** Primeiro técnico atribuído de cada chamado: [ticket_id => nome] */
    private static function firstTechnicianByTicket(array $ticketIds): array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT'     => ['tu.tickets_id', 'u.name', 'u.firstname', 'u.realname'],
            'FROM'       => 'glpi_tickets_users AS tu',
            'INNER JOIN' => [
                'glpi_users AS u' => ['ON' => ['u' => 'id', 'tu' => 'users_id']],
            ],
            'WHERE' => ['tu.tickets_id' => $ticketIds, 'tu.type' => self::ACTOR_TECH],
            'ORDER' => ['tu.id ASC'],
        ]);

        $map = [];
        foreach ($iterator as $row) {
            $tid = (int) $row['tickets_id'];
            if (!isset($map[$tid])) {
                $map[$tid] = self::userDisplayName($row) ?: '-';
            }
        }
        return $map;
    }

    private static function slaLevel(int $status, int $deadlineTs, int $nowTs): string
    {
        if ($status === self::ST_WAITING) {
            return 'pending';
        }
        if (in_array($status, self::ST_DONE, true)) {
            return 'closed';
        }
        if ($deadlineTs > 0) {
            $remaining = $deadlineTs - $nowTs;
            if ($remaining <= 0) {
                return 'critical';
            }
            if ($remaining <= self::SLA_WARNING_SEC) {
                return 'warning';
            }
        }
        return 'ok';
    }

    // =====================================================================
    // Helpers — ativos (bulk por lista de IDs)
    // =====================================================================

    /** [computer_id => nome do SO] (primeiro encontrado) */
    private static function assetsOs(array $ids): array
    {
        global $DB;

        $map = [];
        foreach ($DB->request([
            'SELECT'     => ['ios.items_id', 'os.name'],
            'FROM'       => 'glpi_items_operatingsystems AS ios',
            'INNER JOIN' => [
                'glpi_operatingsystems AS os' => ['ON' => ['os' => 'id', 'ios' => 'operatingsystems_id']],
            ],
            'WHERE' => ['ios.items_id' => $ids, 'ios.itemtype' => 'Computer', 'ios.is_deleted' => 0],
        ]) as $row) {
            $map[(int) $row['items_id']] ??= (string) $row['name'];
        }
        return $map;
    }

    /** [computer_id => designação da CPU] (primeira encontrada) */
    private static function assetsCpu(array $ids): array
    {
        global $DB;

        $map = [];
        foreach ($DB->request([
            'SELECT'     => ['idp.items_id', 'dp.designation'],
            'FROM'       => 'glpi_items_deviceprocessors AS idp',
            'INNER JOIN' => [
                'glpi_deviceprocessors AS dp' => ['ON' => ['dp' => 'id', 'idp' => 'deviceprocessors_id']],
            ],
            'WHERE' => ['idp.items_id' => $ids, 'idp.itemtype' => 'Computer', 'idp.is_deleted' => 0],
        ]) as $row) {
            if ((string) $row['designation'] !== '') {
                $map[(int) $row['items_id']] ??= (string) $row['designation'];
            }
        }
        return $map;
    }

    /** [computer_id => RAM total em MB] */
    private static function assetsRam(array $ids): array
    {
        global $DB;

        $map = [];
        foreach ($DB->request([
            'SELECT'  => ['items_id', new QueryExpression('SUM(`size`) AS `total`')],
            'FROM'    => 'glpi_items_devicememories',
            'WHERE'   => ['items_id' => $ids, 'itemtype' => 'Computer', 'is_deleted' => 0],
            'GROUPBY' => ['items_id'],
        ]) as $row) {
            $map[(int) $row['items_id']] = (int) $row['total'];
        }
        return $map;
    }

    /**
     * [computer_id => ['total' => MB, 'free' => MB]]
     * Fonte: volumes (glpi_items_disks). Sem volume → capacidade dos HDs (livre = 0).
     */
    private static function assetsDisk(array $ids): array
    {
        global $DB;

        $map = [];
        foreach ($DB->request([
            'SELECT' => [
                'items_id',
                new QueryExpression('SUM(`totalsize`) AS `total`'),
                new QueryExpression('SUM(LEAST(GREATEST(`freesize`, 0), `totalsize`)) AS `free`'),
            ],
            'FROM'    => 'glpi_items_disks',
            'WHERE'   => [
                'items_id'   => $ids,
                'itemtype'   => 'Computer',
                'is_deleted' => 0,
                'totalsize'  => ['>', 0],
            ],
            'GROUPBY' => ['items_id'],
        ]) as $row) {
            $map[(int) $row['items_id']] = ['total' => (float) $row['total'], 'free' => (float) $row['free']];
        }

        $missing = array_values(array_diff($ids, array_keys($map)));
        if (!empty($missing)) {
            foreach ($DB->request([
                'SELECT'  => ['items_id', new QueryExpression('SUM(`capacity`) AS `total`')],
                'FROM'    => 'glpi_items_deviceharddrives',
                'WHERE'   => [
                    'items_id'   => $missing,
                    'itemtype'   => 'Computer',
                    'is_deleted' => 0,
                    'capacity'   => ['>', 0],
                ],
                'GROUPBY' => ['items_id'],
            ]) as $row) {
                $map[(int) $row['items_id']] = ['total' => (float) $row['total'], 'free' => 0.0];
            }
        }

        return $map;
    }

    // =====================================================================
    // Helpers — genéricos
    // =====================================================================

    private static function userDisplayName(array $row): string
    {
        $full = trim((string) ($row['firstname'] ?? '') . ' ' . (string) ($row['realname'] ?? ''));
        return $full !== '' ? $full : trim((string) ($row['name'] ?? ''));
    }

    private static function toTs($value): int
    {
        $str = trim((string) $value);
        if ($str === '' || str_starts_with($str, '0000-00-00')) {
            return 0;
        }
        $ts = strtotime($str);
        return $ts !== false && $ts > 0 ? $ts : 0;
    }
}
