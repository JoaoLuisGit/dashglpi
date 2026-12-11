<?php

/**
 * Plugin DashGLPI - Controle de acesso
 *
 * Ponto único da regra "quem pode ver o dashboard":
 *   interface padrão (central) E (direito "Dashboard TI > Ler" OU grupo autorizado).
 * Usado por: hook.php (menu), front/dashboard.php (página), ajax/dashboard.php (API).
 */
class PluginDashglpiAccess
{
    /**
     * Arquivo local (fora do Git) com os nomes/trechos de grupos autorizados.
     * Modelo: config/allowed_groups.example.php
     */
    private const GROUPS_FILE = __DIR__ . '/../config/allowed_groups.php';

    private static ?bool $cache = null;

    public static function canView(): bool
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        $userId = (int) Session::getLoginUserID();
        if ($userId <= 0) {
            return false; // não cacheia: sessão pode ainda não estar pronta
        }

        // Perfil com interface simplificada (helpdesk) nunca vê o dashboard
        if (Session::getCurrentInterface() !== 'central') {
            return self::$cache = false;
        }

        if (Session::haveRight(PluginDashglpiProfile::RIGHT_NAME, READ)) {
            return self::$cache = true;
        }

        return self::$cache = self::userInAllowedGroup($userId);
    }

    private static function userInAllowedGroup(int $userId): bool
    {
        global $DB;

        $groupIds = array_filter(
            array_map('intval', (array) ($_SESSION['glpigroups'] ?? [])),
            static fn (int $id): bool => $id > 0
        );

        if (empty($groupIds)) {
            foreach ($DB->request([
                'SELECT' => ['groups_id'],
                'FROM'   => 'glpi_groups_users',
                'WHERE'  => ['users_id' => $userId],
            ]) as $row) {
                $groupIds[] = (int) $row['groups_id'];
            }
        }

        $allowedGroups = self::allowedGroups();
        if (empty($groupIds) || empty($allowedGroups)) {
            return false;
        }

        foreach ($DB->request([
            'SELECT' => ['name'],
            'FROM'   => 'glpi_groups',
            'WHERE'  => ['id' => array_values(array_unique($groupIds))],
        ]) as $grp) {
            $name = mb_strtoupper(trim((string) $grp['name']), 'UTF-8');
            foreach ($allowedGroups as $allowed) {
                if (str_contains($name, $allowed)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Nomes (ou trechos de nome) de grupos autorizados — comparação case-insensitive */
    private static function allowedGroups(): array
    {
        if (!is_readable(self::GROUPS_FILE)) {
            return [];
        }

        $groups = include self::GROUPS_FILE;
        if (!is_array($groups)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($name): string => mb_strtoupper(trim((string) $name), 'UTF-8'),
            $groups
        )));
    }
}
