<?php

declare(strict_types=1);

namespace App\Modules\Personal;

use App\Core\BusinessRuleException;
use App\Core\Database;
use App\Core\ForbiddenException;
use App\Core\NotFoundException;
use App\Core\ValidationException;
use App\Models\Principal;
use App\Services\AccessControl;

/**
 * Persönliche Komfortfunktionen interner Benutzer: Favoriten (Merkliste) und gespeicherte Ansichten (Filter).
 * Beides gehört dem einzelnen Benutzer, ist mandantengebunden und gibt nie mehr preis, als der Benutzer ohnehin sehen darf:
 * Favoriten werden nur über sichtbare Verträge aufgelistet, gespeicherte Ansichten sind reine Filtereinstellungen.
 */
final class PersonalService
{
    public const MAX_VIEWS = 20;
    /** Zulässige Filterschlüssel einer gespeicherten Ansicht (entspricht der Vertragsliste). */
    public const FILTER_KEYS = ['q', 'status', 'tag', 'sort', 'fav', 'contract_type_id', 'department_id', 'owner_user_id', 'counterparty_id', 'end_from', 'end_to', 'value_min', 'value_max', 'start_from', 'start_to'];

    public function __construct(private readonly Database $db, private readonly AccessControl $ac)
    {
    }

    /** Schaltet den Favoritenstatus um. @return bool neuer Zustand (true = Favorit) */
    public function toggleFavorite(Principal $p, int $contractId): bool
    {
        $this->internal($p);
        $c = $this->ac->contract($p, $contractId, 'view');
        $tid = (int) $c['tenant_id'];
        $exists = $this->db->value('SELECT 1 FROM contract_favorites WHERE user_id = ? AND contract_id = ?', [$p->userId, $contractId]);
        if ($exists !== null) {
            $this->db->run('DELETE FROM contract_favorites WHERE user_id = ? AND contract_id = ?', [$p->userId, $contractId]);
            return false;
        }
        $this->db->run('INSERT IGNORE INTO contract_favorites (user_id, tenant_id, contract_id) VALUES (?,?,?)', [$p->userId, $tid, $contractId]);
        return true;
    }

    public function isFavorite(Principal $p, int $contractId): bool
    {
        return $this->db->value('SELECT 1 FROM contract_favorites WHERE user_id = ? AND contract_id = ?', [$p->userId, $contractId]) !== null;
    }

    /** Favoriten, die der Benutzer noch sehen darf. @return list<array<string,mixed>> */
    public function favorites(Principal $p, int $limit = 8): array
    {
        $this->internal($p);
        [$vis, $vp] = $this->ac->visibleContractsSql($p, 'c');
        return $this->db->all(
            "SELECT c.id, c.contract_number, c.title, c.status FROM contract_favorites f JOIN contracts c ON c.id = f.contract_id AND c.tenant_id = f.tenant_id
              WHERE f.user_id = ? AND f.tenant_id = ? AND ({$vis}) ORDER BY f.created_at DESC LIMIT " . max(1, min(50, $limit)),
            [$p->userId, (int) $p->tenantId, ...$vp],
        );
    }

    // ------------------------------------------------------------------ gespeicherte Ansichten

    /** @return list<array{id:int,name:string,filter:array<string,string>}> */
    public function views(Principal $p): array
    {
        $this->internal($p);
        $out = [];
        foreach ($this->db->all('SELECT id, name, filter_json FROM saved_views WHERE user_id = ? AND tenant_id = ? ORDER BY name', [$p->userId, (int) $p->tenantId]) as $r) {
            $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'filter' => self::cleanFilter((array) json_decode((string) $r['filter_json'], true))];
        }
        return $out;
    }

    /** @param array<string,mixed> $filter */
    public function saveView(Principal $p, string $name, array $filter): int
    {
        $this->internal($p);
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new ValidationException(['name' => 'Bitte einen Namen (höchstens 80 Zeichen) für die Ansicht angeben.']);
        }
        $clean = self::cleanFilter($filter);
        if (array_diff_key($clean, ['sort' => 1]) === []) {
            throw new ValidationException(['name' => 'Es sind keine Filter oder Suchbegriffe gesetzt, die gespeichert werden könnten.']);
        }
        $tid = (int) $p->tenantId;
        if ((int) $this->db->value('SELECT COUNT(*) FROM saved_views WHERE user_id = ? AND tenant_id = ?', [$p->userId, $tid]) >= self::MAX_VIEWS
            && $this->db->value('SELECT 1 FROM saved_views WHERE user_id = ? AND tenant_id = ? AND name = ?', [$p->userId, $tid, $name]) === null) {
            throw new BusinessRuleException('Es können höchstens ' . self::MAX_VIEWS . ' Ansichten gespeichert werden. Bitte zuerst eine löschen.');
        }
        $json = json_encode($clean, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->db->run(
            'INSERT INTO saved_views (tenant_id, user_id, name, filter_json) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE filter_json = VALUES(filter_json), id = LAST_INSERT_ID(id)',
            [$tid, $p->userId, $name, $json],
        );
        return $this->db->lastId();
    }

    public function deleteView(Principal $p, int $viewId): void
    {
        $this->internal($p);
        $n = $this->db->run('DELETE FROM saved_views WHERE id = ? AND user_id = ? AND tenant_id = ?', [$viewId, $p->userId, (int) $p->tenantId])->rowCount();
        if ($n === 0) {
            throw new NotFoundException();
        }
    }

    /**
     * Beschränkt Filter auf bekannte Schlüssel und kurze Zeichenfolgen.
     * @param array<mixed> $f @return array<string,string>
     */
    public static function cleanFilter(array $f): array
    {
        $out = [];
        foreach (self::FILTER_KEYS as $k) {
            if (!isset($f[$k]) || is_array($f[$k])) {
                continue;
            }
            $v = trim((string) $f[$k]);
            if ($v !== '' && $v !== '0' && mb_strlen($v) <= 200) {
                $out[$k] = $v;
            }
        }
        return $out;
    }

    private function internal(Principal $p): void
    {
        if ($p->isExternal() || $p->tenantId === null) {
            throw new ForbiddenException();
        }
    }
}
